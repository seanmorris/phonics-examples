<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;

/** The second car in a local match. Both drivers use the same ground, chassis and contact solver. */
final class DeliveryMatch
{
	public const TO_WIN = 3;
	public readonly Car $car;
	public readonly CarLamps $lamps;
	public readonly CarContact $contact;
	public DeliveryDriver $driver;
	public bool $carrying = false;
	public int $delivered = 0;
	public array $before = [], $now = [];
	private ?array $intercept = null;
	private float $nextIntercept = 0.;

	public function __construct()
	{
		$this->car = new Car;
		$this->driver = new DeliveryDriver;
		$this->lamps = new CarLamps;
		$this->contact = new CarContact;
	}

	public function stage(array $player, Landscape $land, float $water, array $posts): bool
	{
		$yaw = $player['yaw'];
		foreach([[5.,0.],[-5.,0.],[0.,-6.],[0.,6.],[8.,-4.],[-8.,-4.]] as [$side,$ahead]) {
			$x = $player['x'] + cos($yaw)*$side + sin($yaw)*$ahead;
			$z = $player['z'] - sin($yaw)*$side + cos($yaw)*$ahead;
			$site = $this->car->checkedSite($land,$water,$x,$z,$yaw,$posts);
			if($site === null) continue;
			$this->car->spawn($site,$land,$water);
			$this->now = $this->before = $this->car->state();
			return true;
		}
		return false;
	}

	/** Pursue the moving carrier. Reuse a surveyed approach until the interception point moves materially. */
	public function chase(array $player, Landscape $land, float $time): array
	{
		$range = hypot($player['x']-$this->now['x'],$player['z']-$this->now['z']);
		$lead = min(1.2,$range/max(15.,abs($this->now['speed'])+10.));
		$heading = $player['yaw']-$player['drift'];
		$bound = $land->recipe()['worldSize']/2-6.;
		$x = max(-$bound,min($bound,$player['x']+sin($heading)*$lead*$player['speed']));
		$z = max(-$bound,min($bound,$player['z']+cos($heading)*$lead*$player['speed']));
		if($this->intercept === null || ($time >= $this->nextIntercept
			&& hypot($x-$this->intercept['x'],$z-$this->intercept['z']) > min(120.,max(3.,.14*$range)))) {
			$this->intercept = ['kind'=>'rival','x'=>$x,'z'=>$z,'y'=>$land->height($x,$z)];
			$this->nextIntercept = $time + min(1.5,max(.18,$range/500.));
		}
		return $this->intercept;
	}

	/** Close the last few car lengths on a clear line, including a carrier directly behind the rival. */
	private function interceptControls(array $goal, Landscape $land, float $water): ?array
	{
		$p = $this->now;
		$dx = $goal['x']-$p['x']; $dz = $goal['z']-$p['z']; $range = hypot($dx,$dz);
		if($range > 45. || $p['motion'] !== 'driving' || $p['roadHold'] > 0.) return null;
		$n = max(1,(int)ceil($range/6.));
		$sideX = $dz/max(1.,$range); $sideZ = -$dx/max(1.,$range);
		foreach([-1.,1.] as $side) {
			$x = $p['x']+$side*$sideX; $z = $p['z']+$side*$sideZ;
			$last = $land->height($x,$z);
			for($i=1;$i<=$n;$i++) {
				$height = $land->height($x+$dx*$i/$n,$z+$dz*$i/$n);
				if($height < $water+.15 || abs($height-$last) > .48*$range/$n+.1) return null;
				$last = $height;
			}
		}
		$angle = atan2($dx,$dz)-$p['yaw'];
		$error = atan2(sin($angle),cos($angle));
		$reverse = abs($error)>2.2 && $range<18. && abs($p['speed'])<12.;
		$steer = max(-1.,min(1.,-2.4*sin($error)));
		$brake = !$reverse && abs($error)>1. && $p['speed']>14.;
		return [$reverse || $brake ? -1. : 1.,$steer,$brake && abs($error)>1.4,
			!$reverse && abs($error)<.3 && $p['speed']>5. && $range>12.];
	}

	public function drive(?PickupSearch $planner, ?array $goal, float $dt, Landscape $land, float $water, array $posts): bool
	{
		$this->before = $this->now;
		if(($goal['kind'] ?? null) !== 'rival') $this->intercept = null;
		$direct = ($goal['kind'] ?? null) === 'rival' ? $this->interceptControls($goal,$land,$water) : null;
		[$pedal,$steer,$brake,$boost] = $direct ?? ($planner !== null
			? $this->driver->controls($planner,$land,$this->before,$goal,$dt)
			: [0.,0.,true,false]);
		$ok = $this->car->step($dt,$pedal,$steer,$land,$water,$brake,$posts,$boost);
		if(!$ok || $this->car->tumbleRecoveryDue($dt,$land,true)) {
			$site = $this->car->shoreSite($land,$water,$posts);
			if($site !== null) {
				$this->car->recoverToRoad($site,$land,$water,!$ok);
				$this->driver = new DeliveryDriver;
			} elseif(!$ok) return false;
		}
		$this->now = $this->car->state();
		return true;
	}

	public function pose(float $alpha): ?array
	{
		if(!$this->now) return null;
		return CarChase::rivalPose($this->before,$this->now,$alpha) + ['lamps'=>$this->lamps->view($alpha)];
	}

	private const RECORDED = ['speed','drift','nitrous','tireSqueal','rpm','engineLoad'];

	public function recordedMotion(): ?string
	{
		if(!$this->now) return null;
		$values = array_map(fn($key) => $this->now[$key],self::RECORDED);
		return base64_encode(pack('g*',...$values,...$this->contact->motion(),...$this->car->motion()));
	}

	public function resume(array $pose, string $motion, Landscape $land, float $water): void
	{
		$values = array_values(unpack('g*',base64_decode($motion,true)));
		$pose += array_combine(self::RECORDED,array_splice($values,0,count(self::RECORDED)));
		$this->contact->resume(array_splice($values,0,4));
		$this->car->resume($pose,$values,$land,$water);
		$this->lamps->resume($pose['lamps']);
		$this->before = $this->now = $this->car->state();
	}

	public function status(int $playerScore): array
	{
		$winner = $playerScore >= self::TO_WIN ? 'player' : ($this->delivered >= self::TO_WIN ? 'cpu' : null);
		return ['cpuScore'=>$this->delivered,'cpuCarrying'=>$this->carrying,'goal'=>self::TO_WIN,'winner'=>$winner];
	}
}
