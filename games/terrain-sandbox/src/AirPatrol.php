<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Camera;
use TerrainPhonics\Landscape;
use TerrainPhonics\Water;

/** A pilot for the same F5 airframe the player flies. The car provides a course and a formation station. */
final class AirPatrol
{
	private string $phase = 'idle';
	private bool $repelled=false;
	public bool $rivalDriver=false;

	public const ESCORT_LEAD = 36.;
	private const MANEUVER_RATE = 2.;
	private const TERRAIN_PROBE_SECONDS=.18, DESCENT_HALF_LIFE=.65, FORMATION_HEIGHT=18.;
	public const ROAD_MEMORY=1.25;
	private const DISABLED_CLEAR_DISTANCE=500.;
	private const RETURN_FRAMING=.55, FOLLOW_HALF_LIFE=.08, EASE_IN=.14;
	private const FLASH_HOLD=.16, GLANCE_END=.50; // Seconds since impact.
	private float $elapsed = 0., $slow = 0., $side = 1., $circleRemaining = 0.;
	private float $probeIn = 0., $aheadFloor = 0.;
	private ?float $laneBearing = null, $laneYaw = null;
	private ?float $roadYaw = null;
	private float $roadLeft=0., $sweepRoom=1.;
	public ?FlightTrails $smoke=null;
	public ?array $carImpact=null;
	private ?Jet $jet = null;
	private ?SpeedSeeker $seeker = null;
	private ?array $previous = null;
	private const NEUTRAL_GLANCE = [0.,0.];
	private array $glance=self::NEUTRAL_GLANCE, $previousGlance=self::NEUTRAL_GLANCE;

	/** Keep an airborne or lodged prop with its original car through a transfer of the box. */
	public function followCarrier(bool $rival): void
	{
		if($this->rivalDriver===$rival) return;
		$shot=$this->seeker();
		if(isset($shot['pose']) || isset($shot['mount'])) return;
		$this->rivalDriver=$rival;
		$this->roadLeft=0.; $this->roadYaw=$this->laneYaw=$this->laneBearing=null;
	}

	/** Choose a handbrake side from the visible escort during the arcade bumper-chase cue. */
	public function driftSteer(bool $rival,array $car): int
	{
		if($rival!==$this->rivalDriver || !$car || !$this->jet) return 0;
		$shot=$this->seeker();
		if(isset($shot['flickSide'])) return -$shot['flickSide'];
		if(($shot['phase'] ?? '')!=='chase') return 0;
		$p=$this->jet->state();
		$right=($p['x']-$car['x'])*cos($car['yaw'])-($p['z']-$car['z'])*sin($car['yaw']);
		// Let the escort swing into the lane first. Late in the chase, saving the box takes priority.
		if(abs($car['drift'])>.05) return $car['drift']>0. ? -1 : 1;
		if(abs($right)>.35*self::ESCORT_LEAD && $shot['clock']<2.7) return 0;
		return $right>=0. ? -1 : 1;
	}

	private static function angle(float $v): float { return atan2(sin($v),cos($v)); }

	private function launch(array $pose, float $speed): void
	{
		$this->jet = new Jet;
		$this->seeker = new SpeedSeeker;
		$horizontal = $speed*cos($pose['pitch']);
		$power = $speed<=Jet::CRUISE ? Jet::CRUISE_POWER*($speed-Jet::SLOWEST)/(Jet::CRUISE-Jet::SLOWEST)
			: Jet::CRUISE_POWER+(1.-Jet::CRUISE_POWER)*($speed-Jet::CRUISE)/(Jet::FASTEST-Jet::CRUISE);
		$this->jet->resumeFlight($pose+['speed'=>$speed,'power'=>$power,'vx'=>$horizontal*sin($pose['yaw']),
			'vy'=>$speed*sin($pose['pitch']),'vz'=>$horizontal*cos($pose['yaw']),'aileron'=>0.,'stabilator'=>0.,'rudder'=>0.]);
		$this->previous=$this->jet->state();
	}

	/** Sample a nearby terrain lattice node. Air clearance is deliberately wider than a tire's. */
	private static function floor(Landscape $land, float $water, float $x, float $z): float
	{
		$r = $land->recipe(); $h = $r['worldSize']/2; $s = $r['spacing'];
		return max($water,$land->height(max(-$h,min($h,round($x/$s)*$s)),max(-$h,min($h,round($z/$s)*$s))));
	}

	private static function visible(array $p, Camera $eye, float $aspect): bool
	{
		// Bound the whole 15.6 m model, including its wingtips at full bank.
		return Camera::inView($eye->clipPlanes(max(1,(int)round($aspect*1000)),1000),$eye->position,
			['x'=>$p['x']-9.,'z'=>$p['z']-9.,'size'=>18.],$p['y']-9.,$p['y']+9.);
	}

	/** Probe the middle and both sides of a strip at formation height. */
	private static function clearStrip(Landscape $land,float $water,float $ceiling,float $x,float $z,float $endX,float $endZ): bool
	{
		$half=$land->recipe()['worldSize']/2.-5.;
		if(max(abs($x),abs($z),abs($endX),abs($endZ))>$half) return false;
		$dx=$endX-$x; $dz=$endZ-$z; $length=hypot($dx,$dz);
		$steps=max(1,(int)ceil($length/16.));
		$wingX=5.*$dz/max(1.,$length); $wingZ=-5.*$dx/max(1.,$length);
		for($i=0;$i<=$steps;$i++) {
			$px=$x+$dx*$i/$steps; $pz=$z+$dz*$i/$steps;
			if(self::floor($land,$water,$px,$pz)>$ceiling ||
				self::floor($land,$water,$px+$wingX,$pz+$wingZ)>$ceiling ||
				self::floor($land,$water,$px-$wingX,$pz-$wingZ)>$ceiling) return false;
		}
		return true;
	}

	/** Search towards the driver's steering input first, then fan out within the turn the car can make. */
	private static function corridors(array $car,float $course,float $side,Landscape $land,float $water,?float $roadBearing,?float $previousYaw=null): \Generator
	{
		$speed=abs($car['speed']); $reach=max(72.,min(150.,2.*$speed));
		$lock=Car::steeringLimit($speed);
		$curvature=min(tan($lock)/Car::WHEELBASE,Session::DRIVING_GRAVITY/max(1.,$speed*$speed));
		// The bearing to the end of a circular arc turns through half of its swept angle.
		$limit=min(.7,.5*$reach*$curvature);
		$steer=max(-1.,min(1.,($car['steering'] ?? 0.)/$lock));
		$outer=$limit*($steer==0. ? $side : ($steer <=> 0.));
		$bearings=[$steer*$limit,0.,.5*$outer,-.5*$outer,$outer,-$outer];
		if($previousYaw!==null) {
			$prior=self::angle($previousYaw-$course);
			if(abs($prior)<=$limit && abs($prior-$steer*$limit)<.20) array_unshift($bearings,$prior);
		}
		if($roadBearing!==null) array_unshift($bearings,max(-$limit,min($limit,$roadBearing)));
		foreach(array_unique($bearings,SORT_REGULAR) as $bearing) {
			$x=$car['x']+$reach*sin($course+$bearing); $z=$car['z']+$reach*cos($course+$bearing);
			if(self::clearStrip($land,$water,$car['y']+self::FORMATION_HEIGHT,$car['x'],$car['z'],$x,$z))
				yield [$bearing,$x,$z];
		}
	}

	/** Read the upcoming spline in the direction the car is travelling, in either driving direction. */
	private static function roadHeading(array $car,float $course,Landscape $land): ?float
	{
		$x=$car['x']; $z=$car['z'];
		if(($car['motion'] ?? 'driving')!=='driving' || max(abs($x),abs($z))>$land->recipe()['worldSize']/2 ||
			$land->material($x,$z,$offset,$mark)!=='road') return null;
		// A plain paint brush has no spline. Remember the direction the driver took across it.
		if($mark===null) return $offset===null ? self::angle($course) : null;
		if(abs($mark[0])>$mark[2]) return null;
		$f=sin($course); $g=cos($course); $best=INF; $selected=null;
		foreach($land->roads() as $road) {
			if($road['material']!=='road') continue;
			$path=$road['_road']; $cell=$path['gridSize'];
			$key=(int)floor($x/$cell).','.(int)floor($z/$cell);
			foreach($path['grid'][$key] ?? [] as $i) {
				if(!isset($path['samples'][$i+1])) continue;
				[$ax,$ay,$az]=$path['samples'][$i]; [$bx,$by,$bz]=$path['samples'][$i+1];
				$dx=$bx-$ax; $dz=$bz-$az; $length=hypot($dx,$dz);
				if($length<1e-6) continue;
				$t=max(0.,min(1.,(($x-$ax)*$dx+($z-$az)*$dz)/($length*$length)));
				$px=$ax+$t*$dx; $pz=$az+$t*$dz;
				$distance=hypot($x-$px,$z-$pz);
				if($distance>$path['half']) continue;
				$alignment=($f*$dx+$g*$dz)/$length;
				// At crossings favor the leg aligned with travel, including through a reversed spline.
				$score=$distance+abs($car['y']-($ay+$t*($by-$ay)))+6.*(1.-abs($alignment));
				if($score>=$best) continue;
				$best=$score; $dir=$alignment>=0. ? 1. : -1.;
				$station=$path['stations'][$i]+$t*($path['stations'][$i+1]-$path['stations'][$i]);
				$selected=[$road,$station,$dir,$px,$pz];
			}
		}
		if($selected===null) return null;
		[$road,$station,$dir,$px,$pz]=$selected;
		$ahead=JourneySigns::pose($road,$station+$dir*max(24.,min(72.,$car['speed'])));
		[$ax,,$az]=$ahead['position'];
		if(hypot($ax-$px,$az-$pz)>2.) return atan2($ax-$px,$az-$pz);
		[$tx,$tz]=$ahead['heading'];
		return atan2($dir*$tx,$dir*$tz);
	}

	private function arrive(array $car, Camera $eye, float $aspect, Landscape $land, float $water,?float $roadBearing): bool
	{
		$heading = $car['yaw']-$car['drift'];
		$f = sin($heading); $g = cos($heading);
		$left = self::floor($land,$water,$car['x']+32*$f-21*$g,$car['z']+32*$g+21*$f);
		$right = self::floor($land,$water,$car['x']+32*$f+21*$g,$car['z']+32*$g-21*$f);
		$preferred = abs($left-$right)>2. ? ($right<$left ? 1. : -1.)
			: (cos(.017*$car['x']+.009*$car['z'])>=0. ? 1. : -1.);
		foreach(self::corridors($car,$heading,$preferred,$land,$water,$roadBearing) as [$bearing,$endX,$endZ]) {
			$yaw=$heading+$bearing; $f=sin($yaw); $g=cos($yaw);
			foreach([[-112.,$preferred],[-112.,-$preferred],[70.,$preferred],[70.,-$preferred],[-112.,0.],[102.,0.]] as [$along,$side]) {
				$x=$car['x']+$along*$f+64*$side*$g; $z=$car['z']+$along*$g-64*$side*$f;
				$floor=self::floor($land,$water,$x,$z);
				$p=['x'=>$x,'y'=>max($car['y']+22.,$floor+10.),'z'=>$z,'yaw'=>$yaw,'pitch'=>0.,'roll'=>0.];
				if(self::visible($p,$eye,$aspect) ||
					!self::clearStrip($land,$water,$car['y']+self::FORMATION_HEIGHT,$x,$z,$endX,$endZ)) continue;
				$this->phase='arrival'; $this->elapsed=$this->slow=$this->probeIn=0.;
				$this->side=$side ?: $preferred; $this->circleRemaining=0.;
				$this->laneBearing=($side==0. || $bearing!=0.) ? $bearing-($roadBearing ?? 0.) : null;
				$this->sweepRoom=$this->laneBearing===null ? 1. : 0.;
				$this->laneYaw=$this->laneBearing===null ? null : self::angle($yaw);
				$this->launch($p,min(Jet::FASTEST,$car['speed']+75.));
				return true;
			}
		}
		return false;
	}

	/** True while the aircraft or its departure needs a new frame. */
	public function step(float $dt,array $car,callable $eye,float $aspect,Landscape $land,float|Water $water,
		?array $beforeCar=null,float $time=0.,bool $engage=true): bool
	{
		// A disabled plane floats on the waves themselves; everything else keeps clear of the mean level.
		$sea=$water;
		if($water instanceof Water) $water=$water->level();
		$this->carImpact=null;
		$travel=$car['yaw']-$car['drift']; $roadBearing=null;
		$survey=$this->probeIn<=$dt;
		$this->roadLeft=max(0.,$this->roadLeft-$dt);
		if($this->roadLeft===0.) $this->roadYaw=null;
		if(in_array($this->phase,['idle','arrival','escort'],true)) {
			if($survey && ($yaw=self::roadHeading($car,$travel,$land))!==null) {
				$this->roadYaw=$yaw; $this->roadLeft=self::ROAD_MEMORY;
			}
			if($this->roadYaw!==null) {
				$bias=self::angle($this->roadYaw-$travel);
				if(abs($bias)<M_PI/2) $roadBearing=max(-.7,min(.7,$bias))*cos($bias)*min(1.,$this->roadLeft/.65);
			}
		}
		if($this->phase==='idle') {
			$this->probeIn=$survey ? self::TERRAIN_PROBE_SECONDS : $this->probeIn-$dt;
			$fading=$this->seeker!==null || $this->smoke!==null;
			$this->advanceSeeker($dt,$car,null,'departure',$land,$water,$beforeCar,$eye,$aspect);
			if(!$this->smoke && !isset($this->seeker?->state()['pose'])) $this->seeker=null;
			$this->elapsed=max(0.,$this->elapsed-$dt);
			if($this->repelled && $car['speed']<55.*Car::MPS_PER_MPH) $this->repelled=false;
			if(!$engage || $this->repelled || $this->elapsed>0. || $car['speed']<=60.*Car::MPS_PER_MPH) return $fading;
			if($this->arrive($car,$eye(),$aspect,$land,$water,$roadBearing)) return true;
			$this->elapsed=2.; // Recheck an obstructed approach after the car has moved on.
			return $fading;
		}
		if($this->phase==='glide' || $this->phase==='slide') {
			$p=$this->previous=$this->jet->state();
			$floating=$this->phase==='slide' && $this->jet->floating($land,$sea,$time);
			$moving=$this->phase==='glide' || $p['speed']>0. || $floating;
			if($moving) {
				$this->elapsed+=$dt;
				$phase=$this->jet->landUnpowered($dt,$land,$sea,$this->phase==='slide',$this->elapsed,$time) ? 'slide' : 'glide';
				if($phase!==$this->phase) { $this->phase=$phase; $this->elapsed=0.; }
			}
			$next=$this->jet->state();
			$fading=$this->smoke?->active() ?? false;
			if($moving || $fading) $this->advanceSeeker($dt,$car,$next,$this->phase,$land,$water,$beforeCar,$eye,$aspect);
			if($this->phase==='slide' && ($next['speed']===0. || $floating && hypot($next['vx'],$next['vz'])<.001)
				&& hypot($next['x']-$car['x'],$next['z']-$car['z'])>self::DISABLED_CLEAR_DISTANCE && !self::visible($next,$eye(),$aspect)) {
				$this->phase='idle'; $this->elapsed=12.; $this->jet=$this->previous=$this->seeker=$this->smoke=null;
				return true;
			}
			return $moving || $fading;
		}
		$this->elapsed += $dt;
		$p = $this->previous = $this->jet->state();
		$course = $travel+($roadBearing ?? 0.);
		$f = sin($course); $g = cos($course);
		$dx = $p['x']-$car['x']; $dz = $p['z']-$car['z'];
		$along = $dx*$f+$dz*$g;
		$across = $dx*$g-$dz*$f;
		$this->slow = $car['speed']<55.*Car::MPS_PER_MPH ? $this->slow+$dt : 0.;
		if($this->phase!=='departure') {
			if($survey) {
				// Look down the aircraft's actual flight path, including the turn its bank is starting.
				$half=$land->recipe()['worldSize']/2.;
				$floor=max($water,$land->height(max(-$half,min($half,$car['x'])),max(-$half,min($half,$car['z']))));
				$track=atan2($p['vx'],$p['vz']);
				foreach([.45,.95,1.6] as $seconds) {
					$yaw=$track+.5*$seconds*Jet::BANKED_TURN_RATE*self::MANEUVER_RATE*sin($p['roll']);
					$range=$seconds*$p['speed'];
					$floor=max($floor,self::floor($land,$water,
						$p['x']+$range*sin($yaw),$p['z']+$range*cos($yaw)));
				}
				// Take rising ground immediately. Ease down from a crest or a gap between samples.
				$interval=self::TERRAIN_PROBE_SECONDS-$this->probeIn+$dt;
				$keep=$this->probeIn>0. ? 2**(-$interval/self::DESCENT_HALF_LIFE) : 0.;
				$this->aheadFloor=$floor+$keep*max(0.,$this->aheadFloor-$floor);
				$this->probeIn=self::TERRAIN_PROBE_SECONDS;
			} else $this->probeIn-=$dt;
			if($this->slow>=45.-1e-9 || (!$engage && !isset($this->seeker?->state()['pose']))) {
				$this->phase='departure'; $this->elapsed=0.;
				$heights=[];
				foreach([-1,1] as $side) {
					$yaw=$p['yaw']+$side*.65;
					$heights[$side]=self::floor($land,$water,$p['x']+$p['speed']*sin($yaw),$p['z']+$p['speed']*cos($yaw));
				}
				if(abs($heights[-1]-$heights[1])>4.) $this->side=$heights[-1]<$heights[1] ? -1. : 1.;
			}
		}
		$idleSpeed=Jet::SLOWEST;
		if($this->phase==='departure') {
			$bank=-.72*$this->side; $climb=.95; $throttle=.65;
		} else {
			// Join from the shoulder, then bank across the road ahead of the driver.
			$headingError=self::angle($course-$p['yaw']);
			$joining=$this->phase==='arrival';
			$station=$joining ? 72. : self::ESCORT_LEAD;
			$look=$joining ? 32. : max(39.,.82*$p['speed']);
			if($joining) {
				$lane=$this->side*($along<18. ? 64. : (13.+13.*cos(.43*$this->elapsed))*max(0.,1.-1.6*abs($headingError)));
			} else {
				// Let the arcade escort pace a driver just over the limit between crossings.
				if($this->circleRemaining<=0. && $car['speed']>=55.*Car::MPS_PER_MPH)
					$idleSpeed=min(Jet::SLOWEST,$car['speed']-8.);
				// Continue the entry bank toward the opposite side. tan(60°) places the outer marks at 10 and 2.
				$lane=-$this->side*$station*sqrt(3.)*sin(.60*$this->elapsed);
			}
			if($survey) {
				$x=$car['x']+$station*$f+$lane*$g; $z=$car['z']+$station*$g-$lane*$f;
				$ceiling=$car['y']+self::FORMATION_HEIGHT;
				$constrained=$floor>$ceiling || self::floor($land,$water,$x,$z)>$ceiling;
				if(!$constrained && $this->laneBearing!==null) {
					// The nominal station crosses the road twice per weave. A clear center gives no
					// evidence that there is room to spread the formation back out on both sides.
					$constrained=$joining;
					foreach([-1.,1.] as $side) {
						if($constrained) break;
						$span=$side*$station*sqrt(3.);
						$constrained=!self::clearStrip($land,$water,$ceiling,$car['x'],$car['z'],
							$car['x']+$station*$f+$span*$g,$car['z']+$station*$g-$span*$f);
					}
				}
				if($constrained) {
					$this->laneBearing=0.;
					foreach(self::corridors($car,$travel,$this->side,$land,$water,$roadBearing,$this->laneYaw) as [$bearing]) {
						$this->laneBearing=$bearing-($roadBearing ?? 0.);
						break;
					}
					$this->laneYaw=self::angle($course+$this->laneBearing);
				} else $this->laneBearing=null;
			}
			// Bank into a narrowing lane and spread back out gradually beyond the walls.
			$this->sweepRoom=$this->laneBearing===null ? min(1.,$this->sweepRoom+$dt/.9) : max(0.,$this->sweepRoom-$dt/.35);
			$desired=$course+atan2($lane-$across,$look+max(0.,$station-$along));
			if($this->sweepRoom<1.) {
				// Hold the surveyed corridor in world space between probes. Small movements of the
				// steering wheel should not swing the whole formation around the car.
				$guide=$this->laneYaw ?? ($course+($this->laneBearing ?? 0.));
				$gx=sin($guide); $gz=cos($guide);
				$guideYaw=$guide+atan2($dz*$gx-$dx*$gz,$look+max(0.,$station-($dx*$gx+$dz*$gz)));
				$desired+=(1.-$this->sweepRoom)*self::angle($guideYaw-$desired);
			} else $this->laneYaw=null;
			$speed=$car['speed']+.62*($station-$along);
			if(!$joining) $speed/=max(.6,cos($headingError));
			// A slow car cannot be paced at the F5's minimum airspeed. Fly a banked orbit until
			// the car moves out ahead, then intercept again. Keep the turn direction through the reversal.
			if($this->circleRemaining<=0. && $along>100. && $car['speed']<$idleSpeed+5. && abs($headingError)<.95)
				$this->circleRemaining=2.*M_PI;
			if($this->circleRemaining>0.) {
				$desired=$p['yaw']+1.45*$this->side;
				$speed=Jet::SLOWEST;
				if($this->circleRemaining<M_PI && $along < -45.) $this->circleRemaining=0.;
			}
			$turn=self::angle($desired-$p['yaw']);
			$bank=max(-1.,min(1.,-2.8*$turn));
			if(!$joining && $this->circleRemaining<=0. && ($roadBearing!==null || $this->laneBearing!==null)) {
				// Allow for the heading the existing bank will carry through while the wings level.
				// Slow the lateral response on a surveyed path while leaving climb authority intact.
				$unwind=.45*self::MANEUVER_RATE*Jet::BANKED_TURN_RATE*sin($p['roll']);
				$command=max(-1.,min(1.,-2.8*($turn-$unwind)));
				$current=-$p['roll']/Jet::MAX_COMMANDED_BANK;
				$response=.12+.35*min(1.,max(0.,abs($turn)-.5));
				$bank=$current+$response*($command-$current);
			}
			if($speed>$idleSpeed) $speed=$idleSpeed+min(150.,$speed-$idleSpeed)*max(0.,cos($turn))**2;
			// Bank across the road at one altitude. Begin leveling before reaching it.
			$heightError=$this->aheadFloor+self::FORMATION_HEIGHT-($p['y']+.35*$p['vy']);
			$climb=max(-.65,min(.95,atan2($heightError,max(45.,$p['speed']*.88))/.78));
			$throttle=max(-1.,min(1.,($speed-Jet::CRUISE)/($speed<Jet::CRUISE ?
				Jet::CRUISE-$idleSpeed : Jet::FASTEST-Jet::CRUISE)));
			$joinAcross=min($station,$along)*tan($this->laneBearing ?? 0.);
			if($joining && $along>=32. && abs($across-$joinAcross)<25.) {
				$this->phase='escort'; $this->elapsed=0.;
			}
		}
		$flying=$this->jet->fly($dt,$throttle,$bank,$climb,$land,$water,idleSpeed:$idleSpeed,maneuverRate:self::MANEUVER_RATE);
		$next=$this->jet->state();
		$this->advanceSeeker($dt,$car,$next,$flying ? $this->phase : 'departure',$land,$water,$beforeCar,$eye,$aspect);
		if($this->circleRemaining>0.) $this->circleRemaining=max(0.,$this->circleRemaining-
			$this->side*self::angle($next['yaw']-$p['yaw']));
		if(!$flying || ($this->phase==='departure' && $this->elapsed>2. && !self::visible($next,$eye(),$aspect))) {
			$this->phase='idle'; $this->elapsed=12.; $this->jet=$this->previous=null;
			if(!$this->smoke && $this->seeker->state()['pose']===null) $this->seeker=null;
		}
		return true;
	}

	public function pose(float $alpha=1.): ?array
	{
		$p=$this->jet?->state();
		return $p===null || $alpha>=1. ? $p : self::interpolate($this->previous,$p,$alpha);
	}

	public static function interpolate(array $from, array $p, float $alpha): array
	{
		foreach($from as $key=>$a) {
			if(!isset($p[$key])) continue;
			$d=$p[$key]-$a;
			$p[$key]=$a+$alpha*(in_array($key,['yaw','pitch','roll'],true) ? self::angle($d) : $d);
		}
		return $p;
	}

	private function advanceSeeker(float $dt,array $car,?array $plane,string $phase,Landscape $land,float $water,?array $beforeCar,callable $eye,float $aspect): void
	{
		$before=$this->seeker?->state();
		$hit=$this->seeker?->step($dt,$car,$plane,$phase,$land,$water,$beforeCar,$eye,$aspect);
		$this->stepSmoke($dt,$before,$this->seeker?->state(),$car,$beforeCar,$this->previous,$plane,$phase==='glide' ? $this->elapsed : null);
		if(($hit['kind'] ?? null)==='plane') {
			$this->jet->applyBurstImpulse($before['pose']);
			$this->jet->cutEngine();
			$this->previous['power']=0.;
			$this->repelled=true; $this->phase='glide'; $this->elapsed=0.;
		}
		if(($hit['kind'] ?? null)==='car') $this->carImpact=$hit['point'];
	}

	public function stepSmoke(float $dt,?array $from,?array $to,array $car,?array $previousCar,?array $previousPlane,?array $plane,?float $glideAge=null): void
	{
		$impact=$to['impact'] ?? null;
		if($impact===($from['impact'] ?? null)) $impact=null;
		if($plane===null && !isset($to['pose']) && $impact===null && !$this->smoke) return;
		($this->smoke ??= new FlightTrails)->seeker($dt,SpeedSeeker::modelPose($from),SpeedSeeker::modelPose($to),$impact,$to['mount'] ?? null,$car,$to['clock'] ?? 0.,$previousCar,$previousPlane,$plane);
		if($glideAge!==null && $previousPlane!==null && $plane!==null && $dt>0.)
			$this->smoke->damagedExhaust($previousPlane,$plane,$glideAge,$dt);
		if($plane===null && !$this->smoke->active()) $this->smoke=null;
	}

	public function seeker(float $alpha=1.): ?array { return $this->seeker?->state($alpha); }

	/** Angular offset from the unassisted chase camera to a point in the scene. */
	private static function lookOffset(Camera $eye,float $x,float $y,float $z): array
	{
		$x-=$eye->position[0]; $y-=$eye->position[1]; $z-=$eye->position[2];
		return [self::angle(atan2($x,-$z)-$eye->yaw),atan2($y,hypot($x,$z))-$eye->pitch];
	}

	public static function interpolateGlance(array $from,array $to,float $t): array
	{
		return [self::angle($from[0]+$t*self::angle($to[0]-$from[0])), $from[1]+$t*($to[1]-$from[1])];
	}

	/** Smoothstep with level tangents at the beginning and end of the camera cue. */
	private static function ease(float $t): float
	{
		$t=max(0.,min(1.,$t));
		return $t*$t*(3.-2.*$t);
	}

	/** Pan the driver's view without moving the boom or changing steering. */
	public function advanceGlance(callable $getEye,array $car,bool $manual,float $dt): bool
	{
		$this->previousGlance=$this->glance;
		if($manual) {
			$changed=$this->glance!==self::NEUTRAL_GLANCE;
			$this->previousGlance=$this->glance=self::NEUTRAL_GLANCE;
			return $changed;
		}
		$shot=$this->seeker();
		$point=$shot['pose'] ?? null;
		$goal=self::NEUTRAL_GLANCE;
		$keep=2**(-$dt/.12);
		$returning=($shot['phase'] ?? null)==='return';
		$flash=$this->repelled && isset($shot['impact']);
		if($returning || ($flash && $shot['clock']<self::FLASH_HOLD)) {
			$mark=$returning ? [$point['x'],$point['y'],$point['z']] : $shot['impact'];
			[$pan,$tilt]=self::lookOffset($getEye(),...$mark);
			// A flash passing behind the car crosses the yaw wrap without reversing the pan.
			$goal=[self::RETURN_FRAMING*sin($pan),self::RETURN_FRAMING*$tilt];
			// Build tracking speed from rest, then let it taper off while the flash is visible.
			$rate=$returning ? self::ease($shot['clock']/self::EASE_IN) : 1.-self::ease($shot['clock']/self::FLASH_HOLD);
			$keep=2**(-$dt*$rate/self::FOLLOW_HALF_LIFE);
		} elseif($flash) {
			// Apply the remaining fraction of the ease-out, including the exact last frame.
			$duration=self::GLANCE_END-self::FLASH_HOLD;
			$left=self::GLANCE_END-$shot['clock'];
			$before=self::ease(($left+$dt)/$duration);
			$keep=$before>0. ? self::ease($left/$duration)/$before : 0.;
		} elseif($point!==null && ($shot['phase']!=='missed' || isset($shot['rearPassGap']))) {
			[$pan,$tilt]=self::lookOffset($getEye(),$point['x'],$point['y'],$point['z']);
			$weight=max(0.,min(1.,(M_PI/2-abs($pan))/.35));
			if(isset($shot['pose'])) {
				$range=hypot(hypot($point['x']-$car['x'],$point['z']-$car['z']),$point['y']-$car['y']);
				$weight*=max(0.,min(1.,(38.-$range)/30.));
			}
			$goal=[$weight*max(-deg2rad(5.),min(deg2rad(5.),.18*$pan)),
				$weight*max(-deg2rad(3.),min(deg2rad(3.),.18*$tilt))];
		}
		if($goal===$this->glance) return false;
		$this->glance=self::interpolateGlance($this->glance,$goal,1.-$keep);
		if(abs(self::angle($this->glance[0]-$goal[0]))<.00002 && abs($this->glance[1]-$goal[1])<.00002)
			$this->glance=$goal;
		return true;
	}

	public function glanceView(Camera $eye,float $alpha): Camera
	{
		if($this->glance===self::NEUTRAL_GLANCE && $this->previousGlance===self::NEUTRAL_GLANCE) return $eye;
		[$pan,$tilt]=self::interpolateGlance($this->previousGlance,$this->glance,$alpha);
		$view=clone $eye; $view->yaw+=$pan; $view->pitch+=$tilt;
		return $view;
	}

	public function snapshot(): ?array
	{
		if($this->phase==='idle' && $this->elapsed===0. && !$this->repelled && $this->roadYaw===null) return null;
		$following=in_array($this->phase,['arrival','escort'],true);
		return ['phase'=>$this->phase,'flight'=>[$this->elapsed,$this->slow,$this->side,$this->circleRemaining,$this->probeIn,$this->aheadFloor],
			'direction'=>$this->jet ? array_slice($this->jet->motion(),4,3) : null,'pose'=>$this->jet?->state(),'seeker'=>$this->seeker()]
			+($this->rivalDriver ? ['rivalDriver'=>true] : [])
			+($this->laneBearing!==null && $following ? ['laneBearing'=>$this->laneBearing] : [])
			+($this->sweepRoom!==1. && $following ? ['sweepRoom'=>$this->sweepRoom] : [])
			+($this->laneYaw!==null && $following ? ['laneYaw'=>$this->laneYaw] : [])
			+($this->roadYaw!==null && ($following || $this->phase==='idle') ? ['roadGuide'=>[$this->roadYaw,$this->roadLeft]] : [])
			+($this->glance!==self::NEUTRAL_GLANCE ? ['glance'=>$this->glance] : [])+($this->repelled ? ['repelled'=>true] : []);
	}

	public function resume(?array $s): void
	{
		$this->rivalDriver=$s['rivalDriver'] ?? false;
		$this->laneBearing=$s['laneBearing'] ?? null;
		$this->sweepRoom=$s['sweepRoom'] ?? 1.;
		$this->laneYaw=$s['laneYaw'] ?? null;
		[$this->roadYaw,$this->roadLeft]=$s['roadGuide'] ?? [null,0.];
		$this->repelled=$s['repelled'] ?? false;
		$this->previousGlance=$this->glance=$s['glance'] ?? self::NEUTRAL_GLANCE;
		$this->jet=$this->previous=$this->seeker=null;
		$this->smoke=$this->carImpact=null;
		$this->phase='idle'; $this->elapsed=$this->slow=$this->circleRemaining=$this->probeIn=$this->aheadFloor=0.;
		if($s===null) return;
		$this->phase=$s['phase'];
		if(count($s['flight'])===9) {
			// Older demos have a visual pose but no velocity. Take over flying from their recorded attitude.
			[$this->elapsed,$this->slow,,$this->side]=$s['flight'];
			if($s['pose']!==null) $this->launch($s['pose'],Jet::CRUISE);
			return;
		}
		[$this->elapsed,$this->slow,$this->side,$this->circleRemaining,$this->probeIn,$this->aheadFloor]=$s['flight'];
		if(isset($s['pose']) || isset($s['seeker'])) $this->seeker=new SpeedSeeker;
		if(isset($s['seeker'])) $this->seeker->resume($s['seeker']);
		if($s['pose']!==null) {
			$this->jet=new Jet;
			$d=$s['direction'];
			$this->jet->resumeFlight($s['pose'],[0,0.,0.,0.,...$d,...$d]);
			$this->previous=$this->jet->state();
		}
	}
}
