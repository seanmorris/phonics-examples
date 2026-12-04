<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;

/**
 * A local standing-start opponent. The race system scores its motion just as it scores the human car.
 *
 * A race may have several. The first is built with its own driver, which plans the racing line. The rest are built
 * from the first and share that plan, each with its own place on the road.
 */
final class CircuitDuel
{
	/** Meters between the rows of a starting grid, and how far each side of the road's middle a car stands. */
	private const ROW = 9., LANE = 2.25;
	public readonly Car $car;
	public readonly Race $race;
	public readonly RacerMotion $motion;
	public readonly CircuitDriver $driver;
	public readonly CarLamps $lamps;
	public float $green;
	private bool $retired = false;
	private array $before = [], $now = [], $segments = [];
	private bool $parked = false;
	private CarContact $contact;
	private float $nextComparison = 0.;
	private int $place = 1;
	/** The segment this rival was nearest when its place was last compared, or -1 before that. */
	private int $stationHint = -1;
	/** The rivals on one grid share the player's last projection onto their circuit. */
	private array $playerStation = [];

	/**
	 * @param self|null $template A rival already in this race. The new one drives its planned line instead of
	 *        planning the lap again, which is most of the work of setting a rival up.
	 */
	public function __construct(Circuit $circuit, Course $course, Landscape $land, string $difficulty, ?self $template = null)
	{
		$this->car = new Car;
		$this->race = new Race;
		$this->motion = new RacerMotion('car');
		$this->driver = $template ? clone $template->driver : new CircuitDriver($circuit,$course,$land,$difficulty);
		$this->lamps = new CarLamps;
		if($template) {
			$this->segments = $template->segments;
			$this->playerStation =& $template->playerStation;
			return;
		}
		foreach($circuit->points as $i => [$x,$z]) {
			[$nextX,$nextZ] = $circuit->points[($i+1)%count($circuit->points)];
			$dx = $nextX-$x; $dz = $nextZ-$z;
			$this->segments[] = [$x,$z,$dx,$dz,1./max(1e-9,$dx*$dx+$dz*$dz)];
		}
	}

	/** Find two supported lanes on the same row before moving either car. */
	public static function grid(Car $car, Circuit $circuit, Course $course, Landscape $land, float $water, float $aspect): ?array
	{
		$gate = $course->start();
		if($gate === null) return null;
		$yaw = $gate['yaw']; $s = sin($yaw); $c = cos($yaw);
		$size = $course->measure($gate);
		$room = $size['window']['halfWidth'] - Car::BODY_HALF_WIDTH;
		if($room < 1.35) return null;
		$posts = $course->posts();
		// Leave enough room for the chase camera to see the whole banner. Follow the incoming pavement
		// and try closer rows if a bend, water, or the edge of the map prevents a two-car start.
		$back = min($circuit->length * .2, max(32., $size['extent']['halfWidth'] * 2.2 / max(.25,$aspect), $size['extent']['top'] * 3.5));
		$rows = $circuit->stations(array_map(fn($distance) => $circuit->length - $distance,
			[$back, .75*$back, .5*$back, 12., 8., 4.]));
		// An abrupt corner or an offset gantry can leave every upstream tangent facing away from the line.
		foreach([14.,8.,4.,2.] as $backstop) $rows[] = [$gate['x']-$backstop*$s,$gate['z']-$backstop*$c,$yaw];
		foreach($rows as [$x,$z,$heading]) {
			$toX = $gate['x']-$x; $toZ = $gate['z']-$z;
			if($toX*$s + $toZ*$c <= 1. || $toX*sin($heading)+$toZ*cos($heading) < .85*hypot($toX,$toZ)) continue;
			$dx = cos($heading); $dz = -sin($heading);
			foreach([min(2.25,$room),1.35] as $side) {
				$left = $car->checkedSite($land,$water,$x-$side*$dx,$z-$side*$dz,$heading,$posts);
				$right = $car->checkedSite($land,$water,$x+$side*$dx,$z+$side*$dz,$heading,$posts);
				if($left && $right) return [$left,$right];
			}
		}
		return null;
	}

	/**
	 * Find places for more rivals on the grid: two to a row, in rows ahead of the first row as far as the start
	 * line leaves room, then in rows behind it.
	 * @param array $from The site of a car on the first row, from grid().
	 * @param int $count How many places are wanted.
	 * @return list<array> Up to that many sites, nearest the first row first. Fewer where the road gives no dry, clear place.
	 */
	public function rows(Car $car, Landscape $land, float $water, array $from, int $count): array
	{
		$circuit = $this->driver->circuit;
		$posts = $this->driver->course->posts();
		// How far round the lap the first row stands. The lap begins and ends at the start line.
		$base = 0.; $walked = 0.; $best = INF;
		foreach($this->segments as [$ax,$az,$dx,$dz,$inverse]) {
			$t = max(0.,min(1.,(($from[0]-$ax)*$dx+($from[1]-$az)*$dz)*$inverse));
			$error = ($ax+$t*$dx-$from[0])**2 + ($az+$t*$dz-$from[1])**2;
			$length = hypot($dx,$dz);
			if($error < $best) { $best = $error; $base = $walked+$t*$length; }
			$walked += $length;
		}
		// A row ahead keeps a car's length and a little more short of the line.
		$room = $circuit->length-$base;
		$ahead = $room < $circuit->length/2 ? max(0,(int)floor(($room-7.)/self::ROW)) : 0;
		$distances = [];
		for($row = 1; count($distances) < 2*$count+4 && $row <= 40; $row++) {
			if($row <= $ahead) { $distances[] = $base+$row*self::ROW; continue; }
			$back = $base-($row-$ahead)*self::ROW;
			$distances[] = $back < 0 ? $back+$circuit->length : $back;
		}
		// stations() takes its distances in rising order.
		$order = $distances; sort($order);
		$found = array_combine(array_map('strval',$order),$circuit->stations($order) + array_fill(0,count($order),null));
		$sites = [];
		foreach($distances as $distance) {
			$station = $found[(string)$distance] ?? null;
			if($station === null) continue;
			[$x,$z,$heading] = $station;
			$dx = cos($heading); $dz = -sin($heading);
			foreach([-self::LANE,self::LANE] as $side) {
				$site = $car->checkedSite($land,$water,$x+$side*$dx,$z+$side*$dz,$heading,$posts);
				if($site) $sites[] = $site;
				if(count($sites) === $count) return $sites;
			}
		}
		return $sites;
	}

	public function stage(array $site, Landscape $land, float $water, float $now): void
	{
		$this->car->spawn($site,$land,$water);
		$this->driver->restart($site[0],$site[1]);
		$this->race->reset();
		$this->motion->take();
		$this->lamps->reset();
		$this->now = $this->before = $this->car->state();
		$this->retired = $this->parked = false;
		$this->contact = new CarContact;
		$this->nextComparison = $this->green = $now + 3.;
		$this->place = 1;
		$this->stationHint = -1;
		$this->playerStation = [];
	}

	public function holding(float $now): bool { return $now + 1e-8 < $this->green; }

	public function drive(float $dt, Landscape $land, float $water, bool $lights): bool
	{
		if($this->retired) return false;
		$this->before = $this->now;
		if($this->parked) return $this->lamps->step($dt,false,false,$lights);
		[$gas,$steer,$brake,$boost] = $this->driver->controls($this->before,$dt,$this->race->state === 'finished');
		$course = $this->driver->course;
		$ok = $this->car->step($dt,$gas,$steer,$land,$water,$brake,$course->posts(),$boost);
		$rescue = $ok && $this->car->tumbleRecoveryDue($dt,$land,$this->race->state !== 'finished',$this->driver->circuit,$course);
		if(!$ok || $rescue) {
			if($this->race->state === 'finished') { $this->parked = true; return true; }
			$site = RoadRecovery::site($this->car,$land,$water,$course,$this->race,$this->driver->circuit,!$ok,$rescue);
			if($site !== null) {
				$this->car->recoverToRoad($site,$land,$water,!$ok);
				$this->driver->restart($site[0],$site[1]);
			} elseif(!$ok) { $this->retired = true; return true; }
		}
		$this->now = $this->car->state();
		$this->motion->publish($this->before,$this->now,!$ok);
		$relocated = $this->before['recoveries'] !== $this->now['recoveries'];
		if($relocated) {
			$this->before = $this->now;
			$this->stationHint = -1;
		}
		$this->parked = $this->race->state === 'finished' && abs($this->now['speed']) < .01 && $this->now['motion'] === 'driving';
		return $this->lamps->step($dt,$this->now['braking'],$this->now['reversing'],$lights) || $relocated || $this->now !== $this->before;
	}

	public function collide(Car $player,array $before,array $after,float $dt,Landscape $land,float $water): bool
	{
		if($this->retired) return false;
		$changed = $this->contact->step($player,$before,$after,$this->car,$this->before,$this->now,
			$dt,$land,$water,$this->driver->course->posts());
		if($this->contact->rubbingFollower($after,$this->now) === 1) $this->driver->giveRoom($this->now,$after);
		if(!$changed) return false;
		$this->parked = false;
		$this->now = $this->car->state();
		$this->motion->publish($this->before,$this->now);
		return true;
	}

	/**
	 * Keep this rival and another apart, as collide() keeps a rival and the player apart.
	 * @param CarContact $pair The contact kept for this pair of rivals from one step to the next.
	 * @return bool Whether either car was moved.
	 */
	public function touch(self $other, CarContact $pair, float $dt, Landscape $land, float $water): bool
	{
		if($this->retired || $other->retired) return false;
		$changed = $pair->step($this->car,$this->before,$this->now,$other->car,$other->before,$other->now,
			$dt,$land,$water,$this->driver->course->posts());
		// After sustained rubbing the car behind lifts and takes another line.
		$follower = $pair->rubbingFollower($this->now,$other->now);
		if($follower === 0) $this->driver->giveRoom($this->now,$other->now);
		elseif($follower === 1) $other->driver->giveRoom($other->now,$this->now);
		if(!$changed) return false;
		foreach([$this,$other] as $rival) {
			$rival->parked = false;
			$rival->now = $rival->car->state();
			$rival->motion->publish($rival->before,$rival->now);
		}
		return true;
	}

	public function pose(float $alpha): array
	{
		$p = $this->now;
		if($alpha < 1.) {
			foreach(['x','y','z','steering','yaw','pitch','roll','wheelSpin','rearWheelSpin'] as $key) {
				$a = $this->before[$key]; $delta = $p[$key]-$a;
				if(in_array($key,['yaw','pitch','roll','wheelSpin','rearWheelSpin'],true)) $delta = atan2(sin($delta),cos($delta));
				$p[$key] = $a + $alpha*$delta;
			}
			foreach($p['wheelTravel'] as $i=>$travel) {
				$from = $this->before['wheelTravel'][$i];
				$p['wheelTravel'][$i] = $from + $alpha*($travel-$from);
			}
		}
		return $p + ['lamps'=>$this->lamps->view($alpha)];
	}

	/** Completed gates take precedence over distance along the circuit between them. */
	private static function passed(Race $race): array
	{
		$split = $race->lastCrossing('car');
		if(!$split) return [$race->state === 'idle' ? 0 : 1,0];
		return $split['role'] === 'start' ? [$split['lap']+1,0] : [$split['lap'],$split['number']];
	}

	/**
	 * Find a position's station, looking first at the few segments round the one it was nearest last time.
	 * Between comparisons a car moves under a segment's length, so the nearest segment is nearly always among
	 * them. When the nearest found lies at the edge of that stretch, or more than 20 meters off, or nothing is known
	 * yet, every segment is searched. Where two parts of the track pass close together this follows the part the
	 * car has been driving on, as a search of the whole track would not.
	 * @param array $pose The car's state.
	 * @param int $hint The segment it was nearest last time, or -1; updated to the nearest now.
	 * @return float Segment index plus the fraction along it.
	 */
	private function stationNear(array $pose, int &$hint): float
	{
		$count = count($this->segments);
		if($hint >= 0 && $hint < $count && $count > 16) {
			$best = INF; $at = 0.; $nearest = -1; $offset = 0;
			for($k = -4; $k <= 4; $k++) {
				$i = ($hint + $k + $count) % $count;
				[$ax,$az,$dx,$dz,$inverseLengthSquared] = $this->segments[$i];
				$x = $pose['x']-$ax; $z = $pose['z']-$az;
				$t = max(0.,min(1.,($x*$dx+$z*$dz)*$inverseLengthSquared));
				$error = ($x-$t*$dx)**2+($z-$t*$dz)**2;
				if($error < $best) { $best = $error; $at = $i+$t; $nearest = $i; $offset = $k; }
			}
			if($best < 400. && abs($offset) < 4) { $hint = $nearest; return $at; }
		}
		$at = $this->station($pose);
		$hint = ((int)floor($at)) % max(1,$count);
		return $at;
	}

	/** On a directed polyline, segment index plus fraction orders positions without computing arc lengths. */
	private function station(array $pose): float
	{
		$best = INF; $at = 0.;
		foreach($this->segments as $i=>[$ax,$az,$dx,$dz,$inverseLengthSquared]) {
			$x = $pose['x']-$ax; $z = $pose['z']-$az;
			$t = max(0.,min(1.,($x*$dx+$z*$dz)*$inverseLengthSquared));
			$error = ($x-$t*$dx)**2+($z-$t*$dz)**2;
			if($error < $best) { $best = $error; $at = $i+$t; }
		}
		return $at;
	}

	private function playerStation(array $pose): float
	{
		$last = $this->playerStation;
		$continuous = ($last['recoveries'] ?? null) === $pose['recoveries'];
		if($continuous && $last['x'] === $pose['x'] && $last['z'] === $pose['z']) return $last['station'];

		$hint = $continuous ? $last['hint'] : -1;
		$station = $this->stationNear($pose,$hint);
		$this->playerStation = ['x'=>$pose['x'],'z'=>$pose['z'],'recoveries'=>$pose['recoveries'],'station'=>$station,'hint'=>$hint];
		return $station;
	}

	public function standing(Race $human, Car $car, float $now): array
	{
		$player = $human->state === 'finished' ? $human->lastCrossing('car')['at']-$this->green : null;
		$cpu = $this->race->state === 'finished' ? $this->race->lastCrossing('car')['at']-$this->green : null;
		$countdown = $this->holding($now) ? (int)ceil($this->green-$now-1e-8) : 0;
		$winner = null;
		if($player !== null || $cpu !== null || $this->retired) {
			$winner = $player !== null && $cpu !== null && abs($player-$cpu)<1e-8 ? 'tie'
				: ($this->retired || ($player ?? INF)<($cpu ?? INF) ? 'player' : 'cpu');
			$this->place = $winner === 'cpu' ? 2 : 1;
		} elseif(!$countdown && $now >= $this->nextComparison) {
			$a = self::passed($human); $b = self::passed($this->race);
			$ahead = $a <=> $b;
			if($ahead === 0) {
				$pose = $car->state();
				if($human->state === 'idle') {
					$yaw = $this->driver->course->start()['yaw'];
					$ahead = ($pose['x']-$this->now['x'])*sin($yaw) + ($pose['z']-$this->now['z'])*cos($yaw);
				} else {
					$ahead = $this->playerStation($pose)-$this->stationNear($this->now,$this->stationHint);
				}
			}
			$this->place = $ahead < -1e-6 ? 2 : 1;
			$this->nextComparison = $now + .20;
		}
		return ['difficulty'=>$this->driver->difficulty,'countdown'=>$countdown,'place'=>$this->place,'winner'=>$winner,'playerTime'=>$player,'cpuTime'=>$cpu,'cpuDnf'=>$this->retired];
	}
}
