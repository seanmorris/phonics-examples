<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;

/** Follow verified off-road ground with the same pedals and steering as the player. */
final class DeliveryDriver
{
	use DriverControls;

	private const SPACING = 6., TOP_SPEED = Car::TOP_SPEED_MPH * Car::MPS_PER_MPH;
	private const BRAKING = .70 * Car::SERVICE_BRAKE;
	private const FLIGHT_SAMPLES = 32;
	private ?\Generator $survey = null;
	private ?array $goal = null;
	private int $dodgeSide = 0;
	private float $dodgeHold = 0.;
	private array $line = [], $runout = [];
	private int $runoutAt = 0;
	private int $at = 0, $turnSide = 0;
	private bool $backing = false, $boosting = false;
	private ?\Generator $turnCheck = null;
	private array $lastTurnCheck = [];
	private ?array $lastSlideExit = null;
	private bool $needsGround = true, $routeFound = false;
	public string $status = 'Waiting for a package';

	public function routeFailed(): bool
	{
		return $this->goal!==null && $this->survey===null && !$this->line && !$this->runout;
	}

	/** A null wall-clock budget advances the survey by its step count alone. */
	public function __construct(
		private readonly int $surveyStepsPerTick=96,
		private readonly bool $competitive=false,
		private readonly ?int $surveyBudgetNs=800_000
	)
	{
		if($surveyStepsPerTick<1) throw new \InvalidArgumentException('A survey needs at least one step per tick.');
		if($surveyBudgetNs!==null && $surveyBudgetNs<1) throw new \InvalidArgumentException('The survey time budget must be positive.');
	}

	/** Publish speed-profiled ground as the route search yields each verified span. */
	private function survey(PickupSearch $region, Landscape $land, array $car, array $target, array $departure=[]): \Generator
	{
		$previous=null; $samples=[]; $next=0;
		$path=$region->drivingLine($car,$target,fn() => $this->needsGround,fn() => $this->routeFound=true,$departure);
		foreach($path as $point) {
			if($point===null) {
				// A distant shortcut may take many ticks. Release verified ground at a
				// conservative speed when there is too little road left to keep rolling.
				if($this->needsGround && isset($samples[$next+2])) $this->publishStation($samples,$next++);
				yield;
				continue;
			}
			if($previous===null) { $previous=$point; continue; }
			[$x,$z]=$previous; $exit=$previous['exit'] ?? null; $previous=$point;
			$dx=$point[0]-$x; $dz=$point[1]-$z; $length=hypot($dx,$dz);
			if($length<.02) continue;
			$pieces=(int)ceil($length/self::SPACING);
			$right=$dz/$length; $back=-$dx/$length;
			for($i=0;$i<$pieces;$i++) {
				$px=$x+$dx*$i/$pieces; $pz=$z+$dz*$i/$pieces;
				$height=$land->height($px,$pz);
				$bank=($land->height($px+1.1*$right,$pz+1.1*$back)-$land->height($px-1.1*$right,$pz-1.1*$back))/2.2;
				$samples[]=[$px,$pz,$height,$bank,$exit];
				// Release the first stretch promptly, then look far enough ahead to check a landing and its runout.
				if(isset($samples[$next+($this->needsGround ? 4 : self::FLIGHT_SAMPLES+2)])) $this->publishStation($samples,$next++);
				yield;
			}
		}
		if($previous===null || !$path->getReturn()) return false;
		$samples[]=[$previous[0],$previous[1],$previous[2],0.,null];
		while($next<count($samples)) {
			$this->publishStation($samples,$next++);
			yield;
		}
		return true;
	}

	/** Propagate each new speed restriction backwards only as far as it affects the approach. */
	private function publishStation(array $samples, int $i): void
	{
		[$x,$z,$height,$crossSlope,$exit]=$samples[$i]; $bank=abs($crossSlope); $last=count($samples)-1; $launch=false;
		$squared=$i===$last ? 0. : self::TOP_SPEED**2;
		$station=0.;
		if($i>0) {
			[$ax,$az,$ah]=$samples[$i-1];
			$back=max(.02,hypot($x-$ax,$z-$az));
			$station=$this->line[$i-1][3]+$back;
			if($i<$last) {
				[$bx,$bz,$bh]=$samples[$i+1]; $span=max(.02,hypot($bx-$x,$bz-$z));
				$turn=abs(self::angle(atan2($bx-$x,$bz-$z)-atan2($x-$ax,$z-$az)));
				$bend=2.*$turn/($span+$back);
				$rising=($height-$ah)/$back; $leaving=($bh-$height)/$span;
				$crest=2.*($rising-$leaving)/($span+$back);
				[$lx,$lz,$lh]=$samples[min($last,$i+4)];
				$landingGrade=($lh-$height)/max(.02,hypot($lx-$x,$lz-$z));
				$open=$bend<.004 && $bank<.12 && abs($landingGrade-$leaving)<.07;
				// The suspension can follow a concave bend up to 60 m/s². Leave room for body pitch.
				$vertical=$crest>=0. ? $crest/($open ? 10.5 : 5.) : -$crest/48.;
				$lateral=max(3.,($exit===null ? 7. : 9.8)-12.*$bank);
				$squared=min($squared,1./max(1.e-8,$bend/$lateral+$vertical));
				// A shallow rolling straight can be driven through a succession of small hops.
				// Reserve the detailed touchdown and braking profile near the box, steep banks and corners.
				$rollingLimit=$this->competitive && $bend<.003 && abs($rising)<.32 && abs($leaving)<.32
					? $this->rollingSpeedSquared($samples,$i,$ax,$az,$back,$rising) : null;
				if($rollingLimit!==null) $squared=min($rollingLimit,$lateral/max(.0001,$bend));
				elseif($crest>0. && $bank<.12 && $bend<.004 && $squared<(self::TOP_SPEED-2.)**2) {
					$fast=min(self::TOP_SPEED,sqrt($lateral/max(.0001,$bend)),2.5*sqrt($squared));
					$slow=sqrt($squared);
					// Check successively longer hops. Stop at the first speed with an unsafe landing.
					foreach([.25,.50,.75,1.] as $fraction) {
						$trial=$slow+($fast-$slow)*$fraction;
						$touchdown=$this->landingStation($samples,$i,$rising,$trial,$back);
						if($touchdown===null) break;
						$squared=$trial**2;
						$launch=$touchdown>=$i+4;
					}
				}
				// A rapid change in camber spins the chassis just before the tires unload.
				if($rollingLimit===null && $crest*$squared>7.) {
					$twist=max(abs($crossSlope-$samples[$i-1][3])/$back,abs($samples[$i+1][3]-$crossSlope)/$span);
					if($twist>.004) $squared=min($squared,(.47/$twist)**2);
				}
			}
		}
		$this->line[]=[$x,$z,sqrt($squared),$station];
		if($exit!==null) $this->line[$i]['exit']=$exit;
		if($launch) $this->line[$i]['launch']=true;
		for($j=$i-1;$j>=0;$j--) {
			$span=$this->line[$j+1][3]-$this->line[$j][3];
			$squared+=2.*self::BRAKING*$span;
			if($this->line[$j][2]**2 <= $squared) break;
			$this->line[$j][2]=sqrt($squared);
		}
	}

	/** Bound a hop using the sampled ground ahead, allowing at most three meters of daylight under the car. */
	private function rollingSpeedSquared(array &$samples,int $i,float $ax,float $az,float $back,float $grade): ?float
	{
		[$x,$z,$h]=$samples[$i];
		$dx=($x-$ax)/$back; $dz=($z-$az)/$back;
		// Keep enough room to touch down before the scoring cylinder.
		if(hypot($x-$this->goal['x'],$z-$this->goal['z'])<200.) return null;
		$origin=$h; $limit=self::TOP_SPEED**2; $along=0.; $last=min(count($samples)-1,$i+self::FLIGHT_SAMPLES);
		for($j=$i+1;$j<=$last;$j++) {
			[$px,$pz,$height,$bank]=$samples[$j];
			$next=($px-$x)*$dx+($pz-$z)*$dz;
			if($next<=$along || abs(($px-$x)*$dz-($pz-$z)*$dx)>1.5 || abs($bank)>.25
				|| abs($height-$h)>.32*($next-$along)) return null;
			$drop=$origin+$grade*$next-$height-3.;
			if($drop>0.) $limit=min($limit,Session::DRIVING_GRAVITY*$next*$next/(2.*$drop));
			if($next>=60.) return $limit;
			$h=$height; $along=$next;
		}
		return null;
	}

	/** Project an unsteered ballistic flight down the sampled corridor and check touchdown and runout. */
	private function landingStation(array &$samples, int $i, float $grade, float $speed, float $back): ?int
	{
		[$x,$z,$h]=$samples[$i]; [$ax,$az]=$samples[$i-1];
		$dx=($x-$ax)/$back; $dz=($z-$az)/$back;
		$horizontal=$speed/sqrt(1.+$grade**2);
		$drop=Session::DRIVING_GRAVITY/($horizontal*$horizontal);
		$previous=0.; $previousHeight=$h; $previousClearance=0.;
		$last=min(count($samples)-2,$i+self::FLIGHT_SAMPLES);
		for($j=$i+1;$j<=$last;$j++) {
			[$px,$pz,$ground,$bank]=$samples[$j];
			$along=($px-$x)*$dx+($pz-$z)*$dz;
			if($along<=$previous || abs(($px-$x)*$dz-($pz-$z)*$dx)>1.25) return null;
			$clearance=$h+$grade*$along-.5*$drop*$along*$along-$ground;
			if($clearance<=0.) {
				$slope=($ground-$previousHeight)/($along-$previous);
				[$nx,$nz,$nh,$nextBank]=$samples[$j+1];
				$runout=($nh-$ground)/max(.02,hypot($nx-$px,$nz-$pz));
				// Solve for contact within this interval. Using the far sample overstates the impact.
				$relativeGrade=$grade-$drop*$previous-$slope;
				$impact=$horizontal*sqrt($relativeGrade**2+2.*$drop*$previousClearance);
				// A light touchdown can ride over a small ripple on the way onto the flat.
				$smooth=abs($runout-$slope)<.065;
				if(!$smooth && $impact<2.5 && abs($runout-$slope)<.15 && isset($samples[$j+2])) {
					[$fx,$fz,$fh,$farBank]=$samples[$j+2];
					$farGrade=($fh-$nh)/max(.02,hypot($fx-$nx,$fz-$nz));
					$smooth=abs($farBank)<.12 && abs($farGrade)<.12 && abs($farGrade-$runout)<.10
						&& ($fx-$nx)*$dx+($fz-$nz)*$dz>0. && abs(($fx-$x)*$dz-($fz-$z)*$dx)<1.5;
				}
				// Judge bank where the tires will meet the ground. An off-camber
				// hollow well underneath a flight does not throw the chassis sideways.
				return $smooth && abs($bank)<.16 && abs($samples[$j-1][3])<.16 && abs($nextBank)<.14
					&& abs($slope)<.24 && abs($runout)<.24 && $impact<7.8
					&& ($nx-$px)*$dx+($nz-$pz)*$dz>0.
					&& abs(($nx-$x)*$dz-($nz-$z)*$dx)<1.5 ? $j : null;
			}
			if($clearance<.4 && abs($bank)>.16) return null;
			// A deliberate hop must still cross the scoring cylinder.
			if($this->goal && $clearance>6. && hypot($px-$this->goal['x'],$pz-$this->goal['z'])<12.) return null;
			$previous=$along; $previousHeight=$ground; $previousClearance=$clearance;
		}
		return null;
	}

	/** Keep driving through a scored site while the next survey starts from a point ahead of the car. */
	private function changeLeg(PickupSearch $region, Landscape $land, array $car, ?array $target): void
	{
		$departure=[];
		if($this->goal!==null) {
			$scored=hypot($car['x']-$this->goal['x'],$car['z']-$this->goal['z'])<16.;
			$pursuing = $target !== null && $target['kind']==='rival' && ($this->line || $this->runout);
			// Keep rolling on the verified strip while the replacement survey starts ahead.
			if($pursuing) {
				$old = $this->runout ?: $this->line;
				$cursor = $this->runout ? $this->runoutAt : $this->at;
				[, $offset] = $this->project($old,$cursor,$car['x'],$car['z']);
				$this->runout = $offset<12.**2 ? array_slice($old,$cursor) : [];
			} else $this->runout=$scored ? array_slice($this->line,$this->at) : [];
			if($scored && ($target['kind']??null)==='drop' && $this->goal['kind']==='pickup') {
				$turn=$region->exitAt($this->goal);
				if($turn!==null) $departure=$this->continueTurn($turn);
			}
			$this->runoutAt=0;
		}
		$this->dodgeSide=0; $this->dodgeHold=0.;
		$this->goal=$target; $this->routeFound=false; $this->at=0; $this->line=[]; $this->survey=null;
		$this->resetSlide(); $this->lastSlideExit=null; $this->backing=false; $this->turnSide=0;
		$this->turnCheck=null; $this->lastTurnCheck=[];
		if($target===null) {
			$this->status='Waiting for a package';
			return;
		}
		if(count($this->runout)<$this->runoutAt+2) $this->runout=[];
		if($this->runout && !$departure) {
			// Take an onward course early. For a return trip, leave enough approach to brake for the turn.
			$dx=$target['x']-$car['x']; $dz=$target['z']-$car['z'];
			$ahead=$dx*sin($car['yaw'])+$dz*cos($car['yaw'])>.5*hypot($dx,$dz);
			$speed=abs($car['speed']);
			$lookTime=$target['kind']==='rival' ? 1.2 : .8;
			$distance=max(12.,$ahead ? $lookTime*$speed : $speed*$speed/(2.*self::BRAKING)+6.);
			$i=$this->runoutAt; $until=$this->runout[$i][3]+$distance;
			while(isset($this->runout[$i+1]) && $this->runout[$i][3]<$until) $i++;
			$this->runout=array_slice($this->runout,$this->runoutAt,$i-$this->runoutAt+1);
			$this->runoutAt=0;
		}
		if($this->runout) {
			[$car['x'],$car['z']]=$this->runout[array_key_last($this->runout)];
			$car['y']=$land->height($car['x'],$car['z']);
		}
		$this->survey=$this->survey($region,$land,$car,$target,$departure);
		$this->status='Planning off-road route';
	}

	/** Steer on the existing speed profile while the new survey starts farther around the same turn. */
	private function continueTurn(array $turn): array
	{
		$matched=0; $end=null; $overlap=min(5,count($turn)-1);
		foreach($this->runout as $i=>$station) {
			if(hypot($station[0]-$turn[$matched][0],$station[1]-$turn[$matched][1])>=.02) continue;
			$end=$i;
			if(++$matched>=$overlap) break;
		}
		$this->runout=$end!==null && $end>0 ? array_slice($this->runout,0,$end+1) : [];
		return $this->runout ? array_slice($turn,$matched) : $turn;
	}

	public function controls(PickupSearch $region, Landscape $land, array $car, ?array $target, float $dt=1/60, ?array $challenger=null, int $patrolSteer=0): array
	{
		$wasBoosting=$target===$this->goal && $this->boosting;
		$this->boosting=false;
		$stop=[$car['speed']>1. ? -1. : 0.,0.,true,false];
		if($target!==$this->goal) $this->changeLeg($region,$land,$car,$target);
		if($this->survey!==null) {
			$speed=abs($car['speed']);
			$frontier=$this->line ? $this->line[array_key_last($this->line)][3]-$this->line[$this->at][3] : 0.;
			$this->needsGround=$frontier<max(48.,$speed*$speed/(2.*self::BRAKING)+1.3*$speed+12.);
			$deadline=$this->surveyBudgetNs===null ? INF : hrtime(true)+$this->surveyBudgetNs;
			for($n=0;$n<$this->surveyStepsPerTick && $this->survey->valid() && hrtime(true)<$deadline;$n++) $this->survey->next();
			if($this->routeFound && !$this->needsGround)
				$this->status=$target['kind']==='drop' ? 'Returning to depot' : 'Driving to pickup';
			if(!$this->survey->valid()) {
				if(!$this->survey->getReturn()) $this->line=[];
				$this->survey=null;
				$this->status=$this->line ? ($target['kind']==='drop' ? 'Returning to depot' : 'Driving to pickup') : 'No driveable route';
			}
		}
		if($this->runout && count($this->line)>=2) {
			$last=array_key_last($this->runout);
			[$x,$z]=$this->runout[$last];
			$dx=$car['x']-$x; $dz=$car['z']-$z;
			$joined=hypot($dx,$dz)<=max(4.,.16*abs($car['speed']));
			if(!$joined && $last>0 && $this->runoutAt>=$last-1) {
				[$ax,$az]=$this->runout[$last-1];
				$joined=$dx*($x-$ax)+$dz*($z-$az)>0.;
			}
			if($joined) $this->runout=[];
		}
		if($car['motion']==='airborne') {
			if($this->runout) $this->project($this->runout,$this->runoutAt,$car['x'],$car['z']);
			elseif($this->line) $this->project($this->line,$this->at,$car['x'],$car['z']);
		}
		if($car['motion']!=='driving' || $car['roadHold']>0.) {
			$this->resetSlide();
			return [$car['motion']==='tumbling' ? 1. : 0.,0.,false,false];
		}
		if($this->runout) {
			$last=count($this->runout)-1;
			[$x,$z]=$this->runout[$last];
			$endSpeed=0.;
			if(count($this->line)>=2 && $last>0) {
				[$ax,$az]=$this->runout[$last-1]; [$bx,$bz]=$this->line[1];
				$turn=abs(self::angle(atan2($bx-$x,$bz-$z)-atan2($x-$ax,$z-$az)));
				$endSpeed=min($this->line[0][2],sqrt(30./max(.001,$turn)));
			}
			return $this->follow($this->runout,$this->runoutAt,$endSpeed,$region,$land,$car,$dt,$wasBoosting,$stop,$challenger,$patrolSteer);
		}
		if(!$this->line) return $stop;
		return $this->follow($this->line,$this->at,0.,$region,$land,$car,$dt,$wasBoosting,$stop,$challenger,$patrolSteer);
	}

	/** Advance the cursor during flight as well, so touchdown keeps the same surveyed route. */
	private function project(array &$line, int &$cursor, float $x, float $z): array
	{
		$last=count($line)-1; $best=INF;
		// Project onto nearby segments so a parallel return path cannot steal the cursor.
		$t=0.; $segment=$cursor;
		for($i=max(0,$cursor-2);$i<min($last,$cursor+9);$i++) {
			[$ax,$az]=$line[$i]; [$bx,$bz]=$line[$i+1];
			$dx=$bx-$ax; $dz=$bz-$az;
			$f=max(0.,min(1.,(($x-$ax)*$dx+($z-$az)*$dz)/max(.0001,$dx*$dx+$dz*$dz)));
			$error=($ax+$f*$dx-$x)**2+($az+$f*$dz-$z)**2;
			if($error<$best) { $best=$error; $segment=$i; $t=$f; }
		}
		if($last>0) $cursor=$segment;
		return [$t,$best];
	}

	private function follow(array &$line, int &$cursor, float $endSpeed, PickupSearch $region, Landscape $land,
		array $car, float $dt, bool $wasBoosting, array $stop, ?array $challenger,int $patrolSteer): array
	{
		$last=count($line)-1; $x=$car['x']; $z=$car['z'];
		[$t,$best]=$this->project($line,$cursor,$x,$z);
		if($last>0 && $best>22.**2) {
			// A deflection or recovery has left the surveyed corridor. Replan from the actual car.
			$this->goal=null; $this->survey=null; $this->line=$this->runout=[];
			return $stop;
		}
		[$gx,$gz,$limit]=$line[$cursor];
		if($cursor<$last) {
			[$nx,$nz,$next]=$line[$cursor+1];
			$gx+=($nx-$gx)*$t; $gz+=($nz-$gz)*$t;
			$limit+=($next-$limit)*$t;
		}
		$station=$line[$cursor][3];
		if($cursor<$last) $station+=($line[$cursor+1][3]-$station)*$t;
		$remaining=$line[$last][3]-$station;
		$room=$remaining-2.-.18*abs($car['speed']);
		if($room<=0. && $endSpeed==0.) {
			// A jump can miss the site's scoring volume. Approach again after reaching the safe end.
			if($this->goal!==null && !$this->runout && $this->survey===null && abs($car['speed'])<1.) $this->goal=null;
			return $stop;
		}
		$limit=min($limit,sqrt($endSpeed**2+2.*self::BRAKING*max(0.,$room)));
		$look=min(26.,4.+.44*abs($car['speed']));
		$boostLimit=$limit; $exit=$cursor;
		for($i=$cursor+1;$i<=$last;$i++) {
			[$nx,$nz,$nextLimit]=$line[$i]; $exit=$i;
			$boostLimit=min($boostLimit,$nextLimit); $span=hypot($nx-$gx,$nz-$gz);
			if($span>$look) { $gx+=($nx-$gx)*$look/$span; $gz+=($nz-$gz)*$look/$span; break; }
			$gx=$nx; $gz=$nz; $look-=$span;
		}
		if($challenger!==null && $cursor<$exit && $exit<$last && $car['speed']>7.
			&& hypot($x-$this->goal['x'],$z-$this->goal['z'])>45.) {
			[$sx,$sz]=$line[$cursor]; [$ex,$ez]=$line[$exit];
			$length=max(.01,hypot($ex-$sx,$ez-$sz));
			$rx=($ez-$sz)/$length; $rz=($sx-$ex)/$length;
			$offset=$this->dodgeOffset($car,$challenger,$rx,$rz,$dt);
			if($offset!==0.) {
				for($i=$cursor;$i<=$exit;$i++) {
					if(!$this->slideRoom($line,$land,$region->water,$i)) { $offset=0.; break; }
				}
				$gx+=$rx*$offset; $gz+=$rz*$offset;
			}
		}
		[$steer,$bearing,$error]=self::pursuit($car,$gx-$x,$gz-$z);
		$turn=$this->turnControls($region,$car,$gx-$x,$gz-$z,$error,$limit);
		if($turn!==null) { $this->resetSlide(); return $turn; }
		if(abs($error)>.45) $limit=min($limit,max(3.5,8./abs($error)));
		if(abs($error)>1.4) $steer=$error>0. ? -1. : 1.;
		$speed=$car['speed'];
		$traction=$speed>=0. && $car['wheelContacts']>=3 && $remaining>max(24.,.7*$speed);
		$charged=$car['nitrous']>($wasBoosting ? .012 : .075);
		$noseError=self::angle($bearing-$car['yaw']);
		// Plant the handbrake only on surveyed ground. A sharp route turn takes priority over the trick.
		if($patrolSteer && $traction && $speed>=13. && $best<9. && $cursor<$exit && $exit<$last
			&& $this->slideRoom($line,$land,$region->water,$cursor) && $this->slideRoom($line,$land,$region->water,$exit)) {
			$this->resetSlide();
			return [1.,abs($steer)>.7 ? $steer : (float)$patrolSteer,true,false];
		}
		$catch=$speed>10. && abs($car['drift'])>($wasBoosting ? .028 : .065)
			&& abs($noseError)<.16 && abs($noseError)+.02<abs($error);
		// The bottle pulls the velocity toward the front wheels. Unwind the steering on a slide exit.
		if(!$this->slideSide && $traction && $charged && $catch && $speed+Car::BOOST_ACCEL*$dt<min($limit,$boostLimit)) {
			$this->resetSlide();
			$this->boosting=true;
			return [0.,0.,false,true];
		}

		// Set up a short handbrake drift only where both the entry and exit have lateral room.
		$room=$traction && $speed>=13. && $best<9. && $cursor<$exit && $exit<$last
			&& $this->slideRoom($line,$land,$region->water,$cursor) && $this->slideRoom($line,$land,$region->water,$exit);
		$outgoing=$error;
		$bend=$line[$exit]['exit'] ?? $line[$cursor]['exit'] ?? null;
		if($room && $bend!==null) {
			// One committed slide toward the exit tangent; ordinary grip carries the wide entry.
			$outgoing=self::angle($bend[2]-($car['yaw']-$car['drift']));
			$nearExit=hypot($bend[0]-$x,$bend[1]-$z)<max(17.,1.55*$speed);
			$room=$this->slideSide || $this->catchingSlide || ($nearExit && $this->lastSlideExit!==$bend);
		}
		elseif($room) {
			[$ax,$az]=$line[$exit]; [$bx,$bz]=$line[$exit+1];
			$heading=atan2($bx-$ax,$bz-$az);
			[$sx,$sz]=$line[$cursor]; [$nx,$nz]=$line[$cursor+1];
			$room=abs(self::angle($heading-atan2($nx-$sx,$nz-$sz)))>.08;
			$outgoing+=max(-.30,min(.30,.70*self::angle($heading-$bearing)));
		}
		$slide=$this->slideControls($car,$dt,$steer,$error,$outgoing,min($limit,$boostLimit),$room,13.,4.6);
		if($slide!==null) {
			if(!$slide[3]) {
				if($slide[2] && $bend!==null) $this->lastSlideExit=$bend;
				return $slide;
			}
			if($traction && $charged && $speed+Car::BOOST_ACCEL*$dt<min($limit,$boostLimit)+1.5
				&& abs(self::angle($outgoing-$car['drift']))<abs($outgoing)) {
				$this->boosting=true;
				return [0.,.35*$steer,false,true];
			}
		}

		$this->boosting=empty($line[$cursor]['launch']) && $traction && $charged && abs($error)<.16 && abs($noseError)<.16 && abs($steer)<.35
			&& min($limit,$boostLimit)-$speed>($wasBoosting ? 2.5 : 6.);
		return [$this->pedal($speed,$limit,$this->boosting),$steer,false,$this->boosting];
	}

	/** Shift within the surveyed corridor when the pursuer is on a collision course. */
	private function dodgeOffset(array $car, array $challenger, float $rightX, float $rightZ, float $dt): float
	{
		$this->dodgeHold=max(0.,$this->dodgeHold-$dt);
		$dx=$challenger['x']-$car['x']; $dz=$challenger['z']-$car['z'];
		if(abs($dx)<250. && abs($dz)<250.) {
			$a=$car['yaw']-$car['drift']; $b=$challenger['yaw']-$challenger['drift'];
			$vx=$challenger['speed']*sin($b)-$car['speed']*sin($a);
			$vz=$challenger['speed']*cos($b)-$car['speed']*cos($a);
			$pass=-($dx*$vx+$dz*$vz)/max(1.,$vx*$vx+$vz*$vz);
			if($pass>0. && $pass<1.9 && hypot($dx+$vx*$pass,$dz+$vz*$pass)<6.) {
				// Commit through the pass so the other car crossing the centerline cannot reverse the dodge.
				if($this->dodgeHold===0.) {
					$side=($dx+$vx*$pass)*$rightX+($dz+$vz*$pass)*$rightZ;
					$this->dodgeSide=$side>=0. ? -1 : 1;
				}
				$this->dodgeHold=.70;
			}
		}
		return $this->dodgeSide*3.9*min(1.,$this->dodgeHold/.30);
	}

	/** Check each shoulder once when considering a drift at this station. */
	private function slideRoom(array &$line, Landscape $land, float $water, int $i): bool
	{
		if(isset($line[$i][4])) return $line[$i][4];
		[$x,$z]=$line[$i]; [$bx,$bz]=$line[$i+1];
		$span=max(.02,hypot($bx-$x,$bz-$z));
		$rx=5.*($bz-$z)/$span; $rz=5.*($x-$bx)/$span;
		$bound=$land->recipe()['worldSize']/2;
		if(abs($x)+abs($rx)>$bound || abs($z)+abs($rz)>$bound) return $line[$i][4]=false;
		$height=$land->height($x,$z);
		$a=$land->height($x+$rx,$z+$rz); $b=$land->height($x-$rx,$z-$rz);
		return $line[$i][4]=min($a,$b,$height)>$water+.35 && max(abs($a-$height),abs($b-$height))<.85;
	}

	private function turnControls(PickupSearch $region, array $car, float $dx, float $dz, float $error, float $limit): ?array
	{
		// A car-width crossing can have no room to turn. Back along the verified
		// path until a full steering arc is dry, then drive the rest forwards.
		if($this->turnSide && abs($error)<.75) { $this->turnSide=0; $this->lastTurnCheck=[]; }
		if(!$this->turnSide && !$this->backing && abs($error)>1.65 && $car['speed']>1.)
			return [-1.,0.,false,false];
		if(!$this->turnSide && ($this->backing || abs($error)>1.65)) {
			if(!$this->lastTurnCheck || hypot($car['x']-$this->lastTurnCheck[0],$car['z']-$this->lastTurnCheck[1])>16.) {
				$this->lastTurnCheck=[$car['x'],$car['z']];
				$this->turnCheck=$region->turnaround($car,$error>=0. ? 1 : -1);
			}
			for($n=0;$n<4 && $this->turnCheck?->valid();$n++) $this->turnCheck->next();
			if($this->turnCheck!==null && !$this->turnCheck->valid()) {
				$this->turnSide=$this->turnCheck->getReturn(); $this->turnCheck=null;
				$this->backing=$this->turnSide===0;
			}
			if($this->backing) {
				$reverse=$car; $reverse['yaw']+=M_PI;
				[$steer]=self::pursuit($reverse,$dx,$dz);
				return [-$this->pedal(-$car['speed'],min(7.,$limit)),-$steer,false,false];
			}
			if($this->turnCheck!==null) return [0.,0.,true,false];
		}
		if($this->turnSide) return [$this->pedal($car['speed'],4.),-$this->turnSide,false,false];
		return null;
	}
}
