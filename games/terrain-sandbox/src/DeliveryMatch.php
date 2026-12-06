<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;

/** The second car in a local match. Both drivers use the same ground, chassis and contact solver. */
final class DeliveryMatch
{
	use DriverControls;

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
	private ?array $looseBox = null, $outboundTarget = null;
	private float $nextDecision = 0.;
	private bool $holdLane = false;
	private ?array $contactPoint = null;

	public function __construct()
	{
		$this->car = new Car;
		$this->resetDriver();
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

	public function resetDriver(): void
	{
		$this->driver = new DeliveryDriver(competitive:true);
		$this->resetSlide();
		$this->intercept = $this->contactPoint = $this->looseBox = $this->outboundTarget = null;
		$this->holdLane = false;
	}

	/** Race to a loose box, chase its carrier, or take it home. */
	public function objective(array $player, ?array $box, array $depot, bool $playerCarrying,
		Landscape $land, float $water, float $time, ?array $tumbleVelocity=null): ?array
	{
		$this->holdLane = $playerCarrying && $this->imminentBlock($player,$depot);
		if($playerCarrying) {
			$this->looseBox = $this->outboundTarget = null;
			return $this->chase($player,$depot,$land,$water,$time,$tumbleVelocity);
		}
		$this->contactPoint = $this->intercept = null;
		if($box === null || $this->carrying) {
			$this->looseBox = $this->outboundTarget = null;
			return $this->carrying ? $depot : null;
		}
		if($this->looseBox !== $box || $time >= $this->nextDecision) {
			$this->looseBox = $box;
			$this->nextDecision = $time+.5;
			$this->outboundTarget = $this->raceOrIntercept($player,$box,$depot,$land,$water);
		}
		return $this->outboundTarget;
	}

	private function raceOrIntercept(array $player,array $box,array $depot,Landscape $land,float $water): array
	{
		$dx=$box['x']-$player['x']; $dz=$box['z']-$player['z']; $range=hypot($dx,$dz);
		$heading=$player['yaw']-$player['drift'];
		$closing=$player['speed']*($dx*sin($heading)+$dz*cos($heading))/max(1.,$range);
		if($closing<10. && $range>75.) return $box;
		$pickupTime=self::arrival($range,max(0.,$closing));
		$p=$this->now; $speed=max(0.,$p['speed']);
		$toBox=hypot($box['x']-$p['x'],$box['z']-$p['z']);
		if(self::arrival($toBox,$speed)<$pickupTime+6. || $toBox<100.) return $box;

		// Meet them on the first part of their return. Each candidate must take us toward the box.
		$hx=$depot['x']-$box['x']; $hz=$depot['z']-$box['z']; $leg=hypot($hx,$hz);
		$best=$box;
		for($i=1;$i<=8;$i++) {
			$f=$i/20.; $x=$box['x']+$f*$hx; $z=$box['z']+$f*$hz;
			$run=hypot($x-$p['x'],$z-$p['z']);
			if($run<100. || $f*$leg+.25*$run>$toBox || ($x-$p['x'])*($box['x']-$p['x'])+($z-$p['z'])*($box['z']-$p['z'])<=0.) break;
			$y=$land->height($x,$z);
			if($y<=$water+.4) continue;
			$best=['kind'=>'rival','x'=>$x,'z'=>$z,'y'=>$y];
			if(self::arrival($run,$speed)<=$pickupTime+self::arrival($f*$leg,20.)) break;
		}
		return $this->driver->routeFailed() ? $box : $best;
	}

	/** Stay put only if the carrier is about to hit us before scoring and turning to chase would miss it. */
	private function imminentBlock(array $player,array $depot): bool
	{
		$p=$this->now; $speed=$player['speed'];
		if($p['motion']!=='driving' || $player['motion']!=='driving' || abs($p['speed'])>2. || $speed<20. || hypot($p['x']-$depot['x'],$p['z']-$depot['z'])>60.) return false;
		$a=$player['yaw']-$player['drift']; $ux=sin($a); $uz=cos($a);
		$dx=$p['x']-$player['x']; $dz=$p['z']-$player['z'];
		$along=$dx*$ux+$dz*$uz; $eta=$along/$speed;
		if($eta<=0. || $eta>1.5 || abs($dx*$uz-$dz*$ux)>Car::BODY_HALF_WIDTH) return false;
		$hx=$depot['x']-$player['x']; $hz=$depot['z']-$player['z'];
		$across=$hx*$uz-$hz*$ux; $radius=DeliveryRun::DROP_RADIUS;
		if(abs($across)>$radius || $along>=$hx*$ux+$hz*$uz-sqrt($radius**2-$across**2)) return false;
		// A stationary car facing away would spend the entire available window turning around.
		return sin($p['yaw'])*$ux+cos($p['yaw'])*$uz>.5;
	}

	/** Estimated seconds including acceleration from the current speed to racing pace. */
	private static function arrival(float $distance, float $speed): float
	{
		$pace=max(80.,$speed);
		$ramp=($pace*$pace-$speed*$speed)/16.;
		if($distance<$ramp) return (sqrt($speed*$speed+16.*$distance)-$speed)/8.;
		return ($pace-$speed)/8.+($distance-$ramp)/$pace;
	}

	private static function interceptTime(float $dx,float $dz,float $vx,float $vz,float $speed): float
	{
		// A faster carrier can enter and leave our reach within one pass. Bracket its closest
		// approach first; extrapolating by our ETA alone can make us turn away from it.
		$velocity2=$vx*$vx+$vz*$vz;
		$closest=$velocity2>1. ? max(0.,min(6.,-($dx*$vx+$dz*$vz)/$velocity2)) : 0.;
		$lo=0.; $hi=$closest;
		if(self::arrival(hypot($dx+$hi*$vx,$dz+$hi*$vz),$speed)>$hi) { $lo=$hi; $hi=6.; }
		if(self::arrival(hypot($dx+$hi*$vx,$dz+$hi*$vz),$speed)<=$hi) {
			for($i=0;$i<9;$i++) {
				$mid=.5*($lo+$hi);
				if(self::arrival(hypot($dx+$mid*$vx,$dz+$mid*$vz),$speed)<=$mid) $hi=$mid;
				else $lo=$mid;
			}
			return $hi;
		}
		return $closest>0. ? $closest : min(2.,hypot($dx,$dz)/max(15.,$speed));
	}

	/** Lead the carrier along its direction of travel, including during a drift. */
	private function chase(array $player, array $depot, Landscape $land, float $water, float $time, ?array $tumbleVelocity): array
	{
		$dx = $player['x']-$this->now['x']; $dz = $player['z']-$this->now['z'];
		$range = hypot($dx,$dz);
		$heading = $player['yaw']-$player['drift'];
		[$vx,$vz]=$tumbleVelocity ?? [sin($heading)*$player['speed'],cos($heading)*$player['speed']];
		$carrierSpeed=$tumbleVelocity===null ? abs($player['speed']) : hypot($vx,$vz);
		$speed = max(0.,$this->now['speed']);
		$lead = $range < 350. ? self::interceptTime($dx,$dz,$vx,$vz,$speed)
			: min(12.,self::arrival($range,$speed));
		// On a head-on pass we must drive out to meet them. Crossing traffic needs its full lateral lead.
		$closing = -($dx*$vx+$dz*$vz)/max(1.,$range);
		if($closing>.7*$carrierSpeed) $lead = min($lead,.6*$range/max(1.,$carrierSpeed));
		// Once the cars are on intersecting courses, aim where their actual velocities
		// bring them abreast. An acceleration-only ETA can jump far beyond a fast pass.
		if($range<350. && $speed>5.) {
			$heading=$this->now['yaw']-$this->now['drift'];
			$rx=$vx-$speed*sin($heading); $rz=$vz-$speed*cos($heading);
			$pass=-($dx*$rx+$dz*$rz)/max(1.,$rx*$rx+$rz*$rz);
			if($pass>0. && $pass<3. && hypot($dx+$rx*$pass,$dz+$rz*$pass)<max(8.,.25*$range)) $lead=$pass;
		}
		if($tumbleVelocity!==null) $lead=min($lead,1.);
		$this->contactPoint = ['x'=>$player['x']+$vx*$lead,'z'=>$player['z']+$vz*$lead];
		if($tumbleVelocity!==null) $this->contactPoint['tumbleSpeed']=$carrierSpeed;

		// Close steering follows every tick. Give a longer terrain survey time to build and reuse its route.
		if($this->intercept !== null && $time < $this->nextIntercept) return $this->intercept;
		$this->nextIntercept = $time+max(.2,min(1.2,$range/400.));
		$bound = $land->recipe()['worldSize']/2-6.;
		$x = max(-$bound,min($bound,$this->contactPoint['x']));
		$z = max(-$bound,min($bound,$this->contactPoint['z']));
		// On a homeward straight, cut across to the return lane. Keep the meeting point
		// upfield and give the route survey a stable goal as the carrier steers over bumps.
		$hx=$depot['x']-$player['x']; $hz=$depot['z']-$player['z']; $home=hypot($hx,$hz);
		if($range>350. && $home>80. && $vx*$hx+$vz*$hz>.75*$home*$carrierSpeed) {
			$ahead=min(.85*$home,$lead*$carrierSpeed);
			$x=$player['x']+$ahead*$hx/$home; $z=$player['z']+$ahead*$hz/$home;
		}
		$y = $land->height($x,$z);
		$failed = $this->driver->routeFailed();
		if($y <= $water+.15 || $failed) {
			$x = $player['x']; $z = $player['z']; $y = $land->height($x,$z);
		}
		if($this->intercept === null || $failed
			|| hypot($x-$this->intercept['x'],$z-$this->intercept['z']) > max(6.,.25*$range))
			$this->intercept = ['kind'=>'rival','x'=>$x,'z'=>$z,'y'=>$y];
		return $this->intercept;
	}

	/** Take a direct line across open ground, handing obstructions back to the route planner. */
	private function interceptControls(array $goal, Landscape $land, float $water, float $dt): ?array
	{
		$p = $this->now;
		$dx = $goal['x']-$p['x']; $dz = $goal['z']-$p['z']; $range = hypot($dx,$dz);
		if($range > 650. || $p['motion'] !== 'driving' || $p['roadHold'] > 0.) return null;
		// Keep both tire tracks at six-meter resolution on the approach. Space the distant
		// probes farther apart to keep the same 45-sample budget per track at full chase range.
		$n=max(1,min(45,(int)ceil($range/6.)));
		$nearSteps=min(25,$n);
		$nearStep=min(6.,$range/$n);
		$farStep=($range-$nearSteps*$nearStep)/max(1,$n-$nearSteps);
		$ux=$dx/max(.001,$range); $uz=$dz/max(.001,$range);
		foreach([-1.,1.] as $side) {
			$x = $p['x']+$side*$uz; $z = $p['z']-$side*$ux;
			$last = $land->height($x,$z);
			for($i=1;$i<=$n;$i++) {
				$step=$i<=$nearSteps ? $nearStep : $farStep;
				$x+=$ux*$step; $z+=$uz*$step;
				$height = $land->height($x,$z);
				if($height < $water+.15 || abs($height-$last) > .48*$step+.1) return null;
				$last = $height;
			}
		}
		$angle = atan2($dx,$dz)-$p['yaw'];
		$error = atan2(sin($angle),cos($angle));
		$reverse = abs($error)>2.2 && $range<32. && abs($p['speed'])<10.;
		$look = max(2.5,min($range,5.+.42*abs($p['speed'])));
		$wheel = atan2(2.*Car::WHEELBASE*sin($error),$look);
		$steer = max(-1.,min(1.,-$wheel/Car::steeringLimit($p['speed'])));
		if(abs($error)>1.4 && !$reverse) $steer=$error>0. ? -1. : 1.;
		// Leave braking room to hit a rolling or stranded car on the ground.
		if(isset($goal['tumbleSpeed']) && $p['speed']>0. && $p['speed']**2>($goal['tumbleSpeed']+18.)**2+1.4*Car::SERVICE_BRAKE*$range)
			return [-1.,$steer,false,false];
		$pathError=self::angle($error+$p['drift']);
		$slide=$this->slideControls($p,$dt,$steer,$pathError,$pathError,Car::TOP_SPEED_MPH*Car::MPS_PER_MPH,
			$p['wheelContacts']>=3 && $range>6.,20.);
		if($slide!==null) return $slide;
		$brake = !$reverse && abs($error)>1. && $p['speed']>14.;
		return [$reverse || $brake ? -1. : 1.,$steer,$brake && abs($error)>1.4,
			!$reverse && abs($error)<.3 && $p['speed']>5. && $range>12.];
	}

	public function drive(?PickupSearch $planner, ?array $goal, float $dt, Landscape $land, float $water, array $posts, ?array $challenger=null, int $patrolSteer=0): bool
	{
		$this->before = $this->now;
		$direct = null;
		if($goal!==null && $this->contactPoint!==null)
			$direct = $this->holdLane ? [0.,0.,true,false] : $this->interceptControls($this->contactPoint,$land,$water,$dt);
		if($direct===null || $this->holdLane) $this->resetSlide();
		[$pedal,$steer,$brake,$boost] = $direct ?? ($planner !== null
			? $this->driver->controls($planner,$land,$this->before,$goal,$dt,$challenger,$patrolSteer)
			: [0.,0.,true,false]);
		$ok = $this->car->step($dt,$pedal,$steer,$land,$water,$brake,$posts,$boost);
		if(!$ok || $this->car->tumbleRecoveryDue($dt,$land,true)) {
			$site = $this->car->shoreSite($land,$water,$posts);
			if($site !== null) {
				$this->car->recoverToRoad($site,$land,$water,!$ok);
				$this->resetDriver();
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
