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
	private ?array $contactPoint = null;
	private ?array $contestedBox = null, $cutoff = null;
	private float $nextDecision = 0., $turnDeadline = 0.;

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
		$this->intercept = $this->contactPoint = $this->cutoff = $this->contestedBox = null;
	}

	/** Race a winnable box. If the other car has a decisive lead, meet it on the way back. */
	public function objective(array $player, ?array $box, array $depot, bool $playerCarrying,
		Landscape $land, float $water, float $time): ?array
	{
		if($this->cutoff!==null && $this->driver->routeFailed()) {
			$this->cutoff=null;
			$this->nextDecision=INF; // Retry the pickup on this leg; choose afresh for the next box.
		}
		if($playerCarrying) {
			if($this->contactPoint===null) $this->turnDeadline=$time+4.;
			return $this->chase($player,$depot,$land,$water,$time);
		}
		$this->contactPoint=$this->intercept=null;
		if($this->carrying || $box===null) {
			$this->contestedBox=$this->cutoff=null;
			return $this->carrying ? $depot : null;
		}
		if($box!==$this->contestedBox) {
			$this->contestedBox=$box; $this->cutoff=null; $this->nextDecision=$time;
		}
		if($time<$this->nextDecision) return $this->cutoff ?? $box;
		$this->nextDecision=$time+.75;
		$dx=$box['x']-$player['x']; $dz=$box['z']-$player['z']; $range=hypot($dx,$dz);
		$heading=$player['yaw']-$player['drift'];
		$closing=$player['speed']*($dx*sin($heading)+$dz*cos($heading))/max(1.,$range);
		$theirTime=self::arrival($range,max(0.,$closing));
		$p=$this->now;
		$ourTime=self::arrival(hypot($box['x']-$p['x'],$box['z']-$p['z']),max(0.,$p['speed']));
		if(($closing<10. && $range>($this->cutoff ? 350. : 75.)) || $ourTime-$theirTime<($this->cutoff ? 4. : 10.)) $this->cutoff=null;
		elseif($this->cutoff===null) {
			// Guard the approach just outside scoring range. Their exact return line becomes clear as they come in.
			$hx=$box['x']-$depot['x']; $hz=$box['z']-$depot['z']; $distance=max(1.,hypot($hx,$hz));
			// Keep ground already gained upfield. A car still on the far side of the
			// depot can cover the scoring approach while the other driver collects.
			$progress=(($p['x']-$depot['x'])*$hx+($p['z']-$depot['z'])*$hz)/$distance;
			if($progress>200.) {
				$meet=$this->meetingPoint($box,$depot,$land,$water,80.,$theirTime);
				$ahead=(($meet['x']-$depot['x'])*$hx+($meet['z']-$depot['z'])*$hz)/$distance;
				// Already outbound: close on the pickup if the suggested cutoff gives up ground.
				if($ahead>$progress) $this->cutoff=['kind'=>'cutoff']+$meet;
			} else {
				$this->cutoff=['kind'=>'cutoff']+$depot;
				for($reach=min(100.,.2*$distance);$reach>=15.;$reach*=.65) {
					$x=$depot['x']+$hx*$reach/$distance; $z=$depot['z']+$hz*$reach/$distance; $y=$land->height($x,$z);
					if($y<=$water+.4) continue;
					$this->cutoff=['kind'=>'cutoff','x'=>$x,'z'=>$z,'y'=>$y];
					break;
				}
			}
		}
		return $this->cutoff ?? $box;
	}

	/** Cover the line the carrier is taking just before it enters the scoring circle. */
	private function guardPoint(array $player,array $depot,Landscape $land,float $water): array
	{
		$dx=$player['x']-$depot['x']; $dz=$player['z']-$depot['z']; $home=max(1.,hypot($dx,$dz));
		$reach=min(30.,$home);
		$x=$depot['x']+$dx*$reach/$home; $z=$depot['z']+$dz*$reach/$home;
		// Resolve the approaching velocity into forward and lateral distances from the depot.
		$angle=$player['yaw']-$player['drift']; $ux=sin($angle); $uz=cos($angle);
		$along=-($dx*$ux+$dz*$uz); $across=$dx*$uz-$dz*$ux;
		if($along>0. && $home<450.) {
			// They can score through either edge. Bias continuously toward their lane,
			// even when their current course still needs a small correction to score.
			$side=max(-11.,min(11.,$across));
			$forward=sqrt(max(0.,$reach*$reach-$side*$side));
			$weight=min(1.,$along/$home*2.) * min(1.,(450.-$home)/180.);
			$x+=$weight*($depot['x']-$ux*$forward+$uz*$side-$x);
			$z+=$weight*($depot['z']-$uz*$forward-$ux*$side-$z);
		}
		$y=$land->height($x,$z);
		return $y>$water+.13 ? ['kind'=>'cutoff','x'=>$x,'z'=>$z,'y'=>$y] : $this->cutoff;
	}

	private function guardsDepot(array $depot): bool
	{
		return $this->cutoff!==null && hypot($this->cutoff['x']-$depot['x'],$this->cutoff['z']-$depot['z'])<150.;
	}

	/** Estimated seconds including acceleration from the current speed to racing pace. */
	private static function arrival(float $distance, float $speed): float
	{
		$pace=max(80.,$speed);
		$ramp=($pace*$pace-$speed*$speed)/16.;
		if($distance<$ramp) return (sqrt($speed*$speed+16.*$distance)-$speed)/8.;
		return ($pace-$speed)/8.+($distance-$ramp)/$pace;
	}

	private function meetingPoint(array $from, array $depot, Landscape $land, float $water,
		float $carrierSpeed,float $headStart=0.): array
	{
		$p=$this->now; $hx=$depot['x']-$from['x']; $hz=$depot['z']-$from['z']; $home=hypot($hx,$hz);
		for($i=1;$i<16;$i++) {
			$f=$i/16.; $x=$from['x']+$hx*$f; $z=$from['z']+$hz*$f;
			$arrival=self::arrival(hypot($x-$p['x'],$z-$p['z']),max(0.,$p['speed']));
			if($arrival+1.5>$headStart+$f*$home/$carrierSpeed) continue;
			$y=$land->height($x,$z);
			if($y>$water+.4) return ['kind'=>'rival','x'=>$x,'z'=>$z,'y'=>$y];
		}
		return ['kind'=>'rival']+$depot;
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

	/** Cut across the carrier's route home. Near contact, lead its actual course instead. */
	private function chase(array $player, array $depot, Landscape $land, float $water, float $time): array
	{
		$p = $this->now;
		$dx = $player['x']-$p['x']; $dz = $player['z']-$p['z'];
		$range = hypot($dx,$dz);
		$speed = max(0.,$p['speed']);
		$heading = $player['yaw']-$player['drift'];
		$vx = sin($heading)*$player['speed']; $vz = cos($heading)*$player['speed'];
		$lead=$range<1000. ? self::interceptTime($dx,$dz,$vx,$vz,$speed) : 4.;
		$this->contactPoint = ['x'=>$player['x']+$vx*$lead,'z'=>$player['z']+$vz*$lead];
		$hx=$depot['x']-$player['x']; $hz=$depot['z']-$player['z'];
		$homeward=($hx*$vx+$hz*$vz)/max(1.,hypot($hx,$hz));
		// The carrier drives through the pickup before it can turn. Hold a distant defense
		// during that maneuver; a small detour by the carrier should not waste our head start.
		if($time<$this->turnDeadline && abs($player['speed'])>12. && $homeward<=5. && $range>900. && $this->guardsDepot($depot) && $this->contestedBox!==null
			&& hypot($player['x']-$this->contestedBox['x'],$player['z']-$this->contestedBox['z'])<320.) {
			return $this->intercept=$this->cutoff;
		}
		if($homeward>8. && $this->cutoff!==null && hypot($p['x']-$depot['x'],$p['z']-$depot['z'])<280.
			&& $range<950.) {
			if(($this->intercept['kind']??null)!=='cutoff' || $time>=$this->nextIntercept) {
				$point=$this->guardPoint($player,$depot,$land,$water);
				$this->nextIntercept=$time+.12;
				if(($this->intercept['kind']??null)!=='cutoff' || hypot($point['x']-$this->intercept['x'],$point['z']-$this->intercept['z'])>1.)
					$this->intercept=$point;
			}
			$this->contactPoint=$this->intercept;
			return $this->intercept;
		}
		if($this->intercept!==null && $time<$this->nextIntercept) return $this->intercept;
		$this->nextIntercept=$time+min(2.5,max(.20,$range/320.));
		$closing=-($dx*($vx-$speed*sin($p['yaw']))+$dz*($vz-$speed*cos($p['yaw'])))/max(1.,$range);
		$closePass=$range<max(150.,min(850.,6.*$closing)) && $lead<5.9;
		if(!$closePass && $range>180. && $homeward>5.) {
			// Take the inside route if there is time to get set before the carrier gets home.
			$carrierDistance=hypot($hx,$hz);
			if(!$this->guardsDepot($depot) && $range>850. && $carrierDistance>900.) {
				$ourDistance=hypot($p['x']-$depot['x'],$p['z']-$depot['z']);
				$carrierTime=$carrierDistance/max(60.,abs($player['speed']));
				if(self::arrival($ourDistance,$speed)+5. < $carrierTime) {
					$x=$depot['x']-75.*$hx/$carrierDistance;
					$z=$depot['z']-75.*$hz/$carrierDistance;
					$y=$land->height($x,$z);
					if($y>$water+.4) $this->cutoff=['kind'=>'cutoff','x'=>$x,'z'=>$z,'y'=>$y];
				}
			}
			$homeGuard=$this->guardsDepot($depot)
				&& ($dx*$vx+$dz*$vz<0. || $range>950.);
			$goal=$homeGuard ? $this->cutoff : $this->meetingPoint($player,$depot,$land,$water,max(25.,abs($player['speed'])));
		} else {
			$bound=$land->recipe()['worldSize']/2-6.;
			$x=max(-$bound,min($bound,$this->contactPoint['x'])); $z=max(-$bound,min($bound,$this->contactPoint['z']));
			$goal=['kind'=>'rival','x'=>$x,'z'=>$z,'y'=>$land->height($x,$z)];
			if($goal['y']<=$water+.15) $goal=['kind'=>'rival','x'=>$player['x'],'z'=>$player['z'],'y'=>$land->height($player['x'],$player['z'])];
		}
		if($this->intercept===null || $goal['kind']!==$this->intercept['kind']
			|| hypot($goal['x']-$this->intercept['x'],$goal['z']-$this->intercept['z'])>max(8.,min(260.,.18*$range)))
			$this->intercept=$goal;
		return $this->intercept;
	}

	/** Close the last few car lengths on a clear line, including a carrier directly behind the rival. */
	private function interceptControls(array $goal, Landscape $land, float $water): ?array
	{
		$p = $this->now;
		$dx = $goal['x']-$p['x']; $dz = $goal['z']-$p['z']; $range = hypot($dx,$dz);
		if($range > min(270.,max(95.,3.8*abs($p['speed'])+65.)) || $p['motion'] !== 'driving' || $p['roadHold'] > 0.) return null;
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
		if(($goal['kind']??null)==='cutoff') {
			// Back into the lane if that avoids a U-turn. Arrive ready to take the hit.
			$speed=$p['speed'];
			if($range<1.6 && abs($speed)<2.) return [0.,0.,true,false];
			$back=abs($error)>1.85 && $range<45.;
			$limit=min($back ? 7. : 32.,sqrt(12.*max(0.,$range-1.)));
			$turn=$back ? M_PI-abs($error) : abs($error);
			if($turn>.45) $limit=min($limit,6./$turn);
			$targetSpeed=$back ? -$limit : $limit;
			$steer=max(-1.,min(1.,-2.4*sin($error)));
			return [max(-1.,min(1.,.65*($targetSpeed-$speed))),$steer,false,false];
		}
		$reverse = abs($error)>2.2 && $range<32. && abs($p['speed'])<10.;
		$look = max(2.5,min($range,5.+.42*abs($p['speed'])));
		$wheel = atan2(2.*Car::WHEELBASE*sin($error),$look);
		$steer = max(-1.,min(1.,-$wheel/Car::steeringLimit($p['speed'])));
		if(abs($error)>1.4 && !$reverse) $steer=$error>0. ? -1. : 1.;
		$brake = !$reverse && abs($error)>1. && $p['speed']>14.;
		return [$reverse || $brake ? -1. : 1.,$steer,$brake && abs($error)>1.4,
			!$reverse && abs($error)<.3 && $p['speed']>5. && $range>12.];
	}

	public function drive(?PickupSearch $planner, ?array $goal, float $dt, Landscape $land, float $water, array $posts, ?array $challenger=null): bool
	{
		$this->before = $this->now;
		$direct = $goal!==null && $this->contactPoint!==null ? $this->interceptControls($this->contactPoint,$land,$water) : null;
		if($direct===null && ($goal['kind'] ?? null)==='cutoff' && hypot($goal['x']-$this->now['x'],$goal['z']-$this->now['z'])<6.)
			$direct=[0.,0.,true,false];
		[$pedal,$steer,$brake,$boost] = $direct ?? ($planner !== null
			? $this->driver->controls($planner,$land,$this->before,$goal,$dt,$challenger)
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
