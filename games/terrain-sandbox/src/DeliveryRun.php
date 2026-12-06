<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Camera;
use TerrainPhonics\Landscape;

/** Delivery scoring, possession and the active pickup search. */
final class DeliveryRun
{
	public const HEIGHT = 108.0;
	public const RADIUS = 18.0;
	public const MIN_LEG = 1609.344; // One statute mile, measured from the depot.
	public const MAX_LEG = 5600.;
	public const PUFF_COUNT = 36, PUFFS_PER_SECOND = 4;
	private const PICKUP_RADIUS = 6.0;
	public const DROP_RADIUS = 12.0;
	private const JUMP_CLEARANCE = 8.0;
	public const COLORS = ['pickup'=>'#caff18', 'drop'=>'#ff3528', 'blue'=>'#348aff', 'checkpoint'=>'#ffcc54'];

	public bool $carrying = false;
	public int $delivered = 0;
	/** Last local possession or delivery event on the simulation clock. */
	public ?array $notice = null;
	public ?array $depot = null, $blueDepot = null;
	private ?DeliveryArena $arena = null;
	private ?array $pickup = null;
	private array $collectedSmoke = [];
	public ?DeliveryDriver $driver = null;
	public ?DeliveryMatch $match = null;
	private ?PickupSearch $planner = null;
	private ?\Generator $search = null;
	private bool $parked = true;
	private float $phase;
	private ?array $waitingAt = null;

	public function __construct(public readonly bool $twoGoals=false)
	{
		$this->phase = random_int(0, 65535) * (2*M_PI/65536);
	}

	public function target(): ?array
	{
		if($this->match?->carrying) {
			$p = $this->match->now;
			if(!$p) return null;
			return ['kind'=>'rival','color'=>self::COLORS['pickup'],'x'=>$p['x'],'y'=>$p['y'],'z'=>$p['z']];
		}
		return $this->carrying ? $this->depot : $this->pickup;
	}

	/** Human and CPU share one package run, including pickups collected before a handover. */
	public function driverControls(Landscape $land, float $water, array $car, float $dt=1/60,?AirPatrol $patrol=null): ?array
	{
		if($this->driver === null) return null;
		if($this->depot === null || $this->depot['y'] < $water+.12) return [0.,0.,true,false];
		$this->planner ??= new PickupSearch($land,$water,$this->depot);
		return $this->driver->controls($this->planner,$land,$car,$this->target(),$dt,patrolSteer:$patrol?->driftSteer(false,$car) ?? 0);
	}

	/** Clear only the cargo on the car actually struck. Normal placement starts the next box. */
	public function destroyCargo(bool $rival,float $time): bool
	{
		if(!($rival ? $this->match?->carrying : $this->carrying)) return false;
		if($rival) $this->match->carrying=false;
		else $this->carrying=false;
		$this->notice=['kind'=>'destroyed','at'=>$time];
		return true;
	}

	public function searchPending(): bool { return $this->search !== null; }

	/** Run a bounded slice. Only the simulation may publish the result against the current car position. */
	public function advanceSearch(float $budgetMs): bool
	{
		if($this->search === null) return false;
		$deadline = hrtime(true) + 1e6*($this->parked ? $budgetMs : min(.9,$budgetMs));
		for($i=0; $i<128 && $this->search->valid() && hrtime(true)<$deadline; $i++) $this->search->next();
		return $this->search->valid();
	}

	public static function resume(array $state,array $sites): self
	{
		$run=new self($state['twoGoals'] ?? false);
		$run->delivered=$state['delivered']; $run->carrying=$state['carrying'];
		foreach($sites as $p) {
			if($p['kind']==='drop') {
				if(($p['team'] ?? null)==='blue') $run->blueDepot=$p;
				else $run->depot=$p;
			}
			if($p['kind']==='pickup') $run->pickup=$p;
		}
		if(isset($state['match'])) {
			$run->match=new DeliveryMatch;
			$run->match->delivered=$state['match']['cpuScore'];
			$run->match->carrying=$state['match']['cpuCarrying'];
		}
		return $run;
	}

	/** Active delivery sites shown on the map. */
	public function sites(): array
	{
		if($this->depot === null) return [];
		return array_values(array_filter([$this->depot,$this->blueDepot,$this->pickup]));
	}

	/** Airborne smoke stays at each collection site until its last puff reaches the top. */
	public function beacons(float $time): array
	{
		$beacons = $this->sites();
		$cycle = (int)floor($time * self::PUFFS_PER_SECOND);
		foreach($this->collectedSmoke as $i => [$site, $lastEmission])
		{
			$count = self::PUFF_COUNT - ($cycle - $lastEmission);
			if($count > 0) $beacons[] = ['kind'=>'smoke','puffs'=>$count] + $site;
			else unset($this->collectedSmoke[$i]);
		}
		return $beacons;
	}

	public function refit(Landscape $land, float $water): ?string
	{
		$this->search = null;
		$this->arena = null;
		$this->pickup = null;
		$this->waitingAt = null;
		if($this->depot === null) return null;
		if($this->driver !== null) $this->driver = new DeliveryDriver;
		if($this->match !== null) $this->match->resetDriver();
		$this->depot['y'] = $land->height($this->depot['x'],$this->depot['z']);
		if($this->blueDepot !== null) $this->blueDepot['y']=$land->height($this->blueDepot['x'],$this->blueDepot['z']);
		$this->planner = $this->planner?->refitted($land,$water,$this->blueDepot ?? $this->depot);
		if($this->depot['y'] < $water+.12 || ($this->blueDepot !== null && $this->blueDepot['y'] < $water+.12)) return 'The depot is flooded. Lower the water to resume deliveries.';
		return $this->match?->carrying ? 'CPU has the box. Hit its car to steal it!' : ($this->carrying ? 'Return to the red depot.' : 'Finding a package site…');
	}

	/** Frustum culling for rendering the box and its smoke column. */
	public static function beaconInView(array $site, Camera $camera, float $aspect): bool
	{
		$r = self::RADIUS + ($site['kind'] === 'drop' ? 4. : 0.);
		return Camera::inView($camera->clipPlanes(max(1,(int)ceil(4096*$aspect)),4096), $camera->position,
			['x'=>$site['x']-$r,'z'=>$site['z']-$r,'size'=>2*$r], $site['y']-2, $site['y']+self::HEIGHT+$r);
	}

	public function step(Landscape $land, float $water, array $from, array $to, float $time): ?string
	{
		if($this->depot === null)
		{
			if($to['motion'] !== 'driving') return null;
			$this->depot = ['x'=>$to['x'],'z'=>$to['z'],'y'=>$land->height($to['x'],$to['z']),
				'kind'=>'drop','color'=>self::COLORS['drop']];
		}
		if($this->depot['y'] < $water+.12) return null;
		$target = $this->target();
		if($target === null)
		{
			$this->parked = abs($to['speed']) < .25;
			if($this->search === null)
			{
				$retry = $this->waitingAt !== null;
				if($retry)
				{
					[$x,$y,$z] = $this->waitingAt;
					if(hypot($to['x']-$x,$to['z']-$z) < 4 && abs($to['y']-$y)<1) return null;
				}
				$this->waitingAt = [$to['x'],$to['y'],$to['z']];
				$this->planner ??= new PickupSearch($land,$water,$this->depot);
				$this->search = $this->planner->find($to,$this->phase);
				if($retry) return 'Searching for a reachable pickup…';
			}
			if($this->advanceSearch(2.5)) return null;
			$site = $this->search->getReturn();
			$this->search = null;
			$this->phase += 1.79;
			if($site === null) return 'No reachable pickup behind terrain at least one mile from the depot. Drive on or reshape the terrain to search again.';
			$this->waitingAt = null;
			// The driver may have crested the ridge while the route was being checked.
			if(!PickupCover::blocks($land,$to,$site,$site['cover'])
				|| (isset($site['plumeCover']) && !PickupCover::hidesPlume($land,$to,$site,$site['plumeCover']))
				|| hypot($site['x']-$to['x'],$site['z']-$to['z']) > self::MAX_LEG)
				return null;
			unset($site['cover'],$site['plumeCover']);
			$this->planner->placed($site);
			$this->pickup = $site;
			return 'Drive close to the box under the lime smoke.';
		}

		if(self::siteEntry($from,$to,$target,$this->carrying ? self::DROP_RADIUS : self::PICKUP_RADIUS) === null) return null;
		$this->notice = ['kind'=>$this->carrying ? 'delivered' : 'acquired','at'=>$time];
		if($this->carrying) $this->delivered++;
		else $this->collectedSmoke[] = [$this->pickup, (int)floor($time * self::PUFFS_PER_SECOND)];
		$this->carrying = !$this->carrying;
		$this->pickup = null;
		return $this->carrying ? 'Box collected. Return to the red depot.' : 'Delivered! Finding the next box…';
	}

	private function placeNeutralBox(Car $player, array $to, Landscape $land,float $water,array $posts): ?string
	{
		if($this->depot === null) {
			if($to['motion'] !== 'driving') return null;
			$this->depot=['kind'=>'drop','x'=>$to['x'],'z'=>$to['z'],'y'=>$land->height($to['x'],$to['z']),'color'=>self::COLORS['drop']];
		}
		if($this->depot['y']<$water+.12 || ($this->blueDepot!==null && $this->blueDepot['y']<$water+.12)) return null;

		$this->arena ??= new DeliveryArena($land,$water,$this->depot);
		$this->parked = abs($to['speed'])<.25;
		$this->search ??= $this->arena->find($this->blueDepot,$this->phase,$this->match->car,$posts);
		if($this->advanceSearch(2.5)) return null;
		$result=$this->search->getReturn();
		$this->search=null;
		if(!$result) throw new \RuntimeException('No balanced two-goal field on this ground. Try a wider stretch of dry terrain.');
		[$this->blueDepot,$this->pickup]=$result;
		$this->phase+=2.39996323;

		if(!$this->match->now) {
			$grid=[];
			foreach([[$this->depot,$player],[$this->blueDepot,$this->match->car]] as [$home,$car]) {
				$yaw=atan2($this->pickup['x']-$home['x'],$this->pickup['z']-$home['z']);
				$site=$car->checkedSite($land,$water,$home['x'],$home['z'],$yaw,$posts);
				if(!$site) throw new \RuntimeException('No safe starting grid at the delivery goals.');
				$grid[]=[$car,$site];
			}
			foreach($grid as [$car,$site]) $car->spawn($site,$land,$water);
			$this->match->before=$this->match->now=$this->match->car->state();
		}
		return 'Race to the lime box. Deliver to your red goal.';
	}

	/** Advance the rival, then resolve pickups, impacts and deliveries in order within this tick. */
	public function compete(Car $player, array $from, array $to, Landscape $land, float $water,
		array $posts, float $dt, float $time, bool $lights, ?AirPatrol $patrol=null): ?string
	{
		$match = $this->match;
		$message = null;
		$open = $this->delivered < DeliveryMatch::TO_WIN && $match->delivered < DeliveryMatch::TO_WIN;
		$needsBox = $open && !$this->carrying && !$match->carrying && $this->pickup === null;
		if($this->twoGoals) {
			$staging = !$match->now;
			if($needsBox) $message = $this->placeNeutralBox($player,$to,$land,$water,$posts);
			// Placement moves both cars to their own grids. A teleport must never sweep through a pickup.
			if($staging) return $message;
		} else {
			if(!$match->now && !$match->stage($from,$land,$water,$posts))
				throw new \RuntimeException('No safe spot for both cars. Start the delivery match on wider ground.');
			if($needsBox) $message = $this->step($land,$water,$from,$to,$time);
		}
		$active = $open && $this->depot !== null && $this->depot['y'] >= $water+.12
			&& ($this->blueDepot===null || $this->blueDepot['y']>=$water+.12);
		$goal = null;
		if($active) {
			$this->planner ??= new PickupSearch($land,$water,$this->blueDepot ?? $this->depot);
			$tumbleVelocity=null;
			// Aim the final approach at the chassis's actual slide. A bounce is too brief
			// to project its instantaneous sideways velocity across a distant route.
			if($this->carrying && in_array($to['motion'],['tumbling','overturned'],true) && $dt>0.
				&& $from['recoveries']===$to['recoveries'] && hypot($to['x']-$match->now['x'],$to['z']-$match->now['z'])<=250.)
				$tumbleVelocity=[($to['x']-$from['x'])/$dt,($to['z']-$from['z'])/$dt];
			$goal = $match->objective($to,$this->pickup,$match->carrying ? ($this->blueDepot ?? $this->depot) : $this->depot,$this->carrying,$land,$water,$time,$tumbleVelocity);
		}
		if(!$match->drive($this->planner,$goal,$dt,$land,$water,$posts,$match->carrying ? $to : null,$patrol?->driftSteer(true,$match->now) ?? 0))
			throw new \RuntimeException('The CPU lost its last driveable ground. Delivery match ended.');

		$before = [$from,$match->before];
		$after = [$to,$match->now];
		$since = 0.;
		$steal = function(float $at) use ($active,$before,$after,$time,&$message,&$since,$match): ?int {
			if(!$active) return null;
			$message = $this->scoreThrough($before,$after,0.,$at,$time) ?? $message;
			$since = $at;
			if(!$this->carrying && !$match->carrying) return null;
			$this->carrying = !$this->carrying;
			$match->carrying = !$this->carrying;
			$this->notice = ['kind'=>$this->carrying ? 'stolen' : 'lost','at'=>$time];
			$message = $this->carrying ? 'You stole the box! Return to the red depot.' : 'CPU stole the box! Chase it down.';
			return $this->carrying ? 0 : 1;
		};
		$changed = $match->contact->step($player,$from,$to,$match->car,$before[1],$after[1],$dt,$land,$water,$posts,$steal);
		if($changed) $match->now = $match->car->state();
		if($active) $message = $this->scoreThrough($before,$after,$since,1.,$time) ?? $message;
		// Let the impact play out. If it put the stripped driver in a roll, get them back into the chase.
		$noticeAge=$this->notice===null ? 0. : $time-$this->notice['at'];
		if($noticeAge>=1.5 && $noticeAge<1.75) {
			if($this->notice['kind']==='lost' && $match->carrying) $player->recoverAfterSteal($match->now,$land,$water,$posts);
			elseif($this->notice['kind']==='stolen' && $this->carrying && $match->car->recoverAfterSteal($player->state(),$land,$water,$posts)) {
				$match->resetDriver();
				$match->now=$match->car->state();
			}
		}
		if($match->before['recoveries'] !== $match->now['recoveries']) $match->before = $match->now;
		$match->lamps->step($dt,$match->now['braking'],$match->now['reversing'],$lights);
		return $message;
	}

	private function scoreThrough(array $before, array $after, float $start, float $end, float $time): ?string
	{
		$match = $this->match;
		if($this->pickup !== null) {
			$entries = [];
			foreach($before as $i=>$pose)
				$entries[] = self::siteEntry($pose,$after[$i],$this->pickup,self::PICKUP_RADIUS,$start,$end);
			[$player,$cpu] = $entries;
			if($player === null && $cpu === null) return null;
			// Alternate priority in the exceptional case of exactly simultaneous arrivals.
			$this->carrying = $cpu === null || ($player !== null && ($player < $cpu
				|| ($player === $cpu && ($this->delivered+$match->delivered)%2 === 0)));
			$match->carrying = !$this->carrying;
			if($this->carrying) $this->notice = ['kind'=>'acquired','at'=>$time];
			$this->collectedSmoke[] = [$this->pickup,(int)floor($time*self::PUFFS_PER_SECOND)];
			$this->pickup = null;
			return $this->carrying ? 'You have the box. Return to the red depot!' : 'CPU has the box. Hit its car to steal it!';
		}
		if(!$this->carrying && !$match->carrying) return null;
		$i = $this->carrying ? 0 : 1;
		$home=$i===1 ? ($this->blueDepot ?? $this->depot) : $this->depot;
		if(self::siteEntry($before[$i],$after[$i],$home,self::DROP_RADIUS,$start,$end) === null) return null;
		$this->carrying = $match->carrying = false;
		if($i === 0) {
			$this->notice = ['kind'=>'delivered','at'=>$time];
			return ++$this->delivered === DeliveryMatch::TO_WIN ? 'Final package delivered.' : 'You delivered! Finding the next box…';
		}
		return ++$match->delivered === DeliveryMatch::TO_WIN ? 'CPU wins the delivery match.' : 'CPU delivered. Finding the next box…';
	}

	/** First time inside both the scoring circle and its vertical window on this part of a continuous move. */
	private static function siteEntry(array $from, array $to, array $site, float $radius, float $enter=0., float $exit=1.): ?float
	{
		if($from['recoveries'] !== $to['recoveries'] || ($to['roadHold'] ?? 0.) > 0.) return null;
		$bottom = $site['y']-3.; $top = $site['y']+self::JUMP_CLEARANCE;
		if(min($from['y'],$to['y']) > $top || max($from['y'],$to['y']) < $bottom) return null;
		$dy = $to['y']-$from['y'];
		if($dy != 0.) {
			$a = ($bottom-$from['y'])/$dy; $b = ($top-$from['y'])/$dy;
			$enter = max($enter,min($a,$b)); $exit = min($exit,max($a,$b));
		}
		$x = $from['x']-$site['x']; $z = $from['z']-$site['z'];
		$dx = $to['x']-$from['x']; $dz = $to['z']-$from['z'];
		$length = $dx*$dx+$dz*$dz;
		$outside = $x*$x+$z*$z-$radius*$radius;
		if($length > 0.) {
			$dot = $x*$dx+$z*$dz;
			$disc = $dot*$dot-$length*$outside;
			if($disc < 0.) return null;
			$root = sqrt($disc);
			$enter = max($enter,(-$dot-$root)/$length);
			$exit = min($exit,(-$dot+$root)/$length);
		} elseif($outside > 0.) return null;
		return $enter <= $exit ? $enter : null;
	}
}
