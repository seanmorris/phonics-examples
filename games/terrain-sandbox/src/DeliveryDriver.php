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
	private const FLIGHT_SAMPLES = 22;
	private ?\Generator $survey = null;
	private ?array $goal = null;
	private array $line = [], $runout = [];
	private int $runoutAt = 0;
	private int $at = 0, $turnSide = 0;
	private bool $backing = false, $boosting = false;
	private ?\Generator $turnCheck = null;
	private array $lastTurnCheck = [];
	private ?array $lastSlideExit = null;
	public string $status = 'Waiting for a package';

	/** Publish speed-profiled ground as the route search yields each verified span. */
	private function survey(PickupSearch $region, Landscape $land, array $car, array $target): \Generator
	{
		$previous=null; $samples=[]; $next=0;
		$path=$region->drivingLine($car,$target);
		foreach($path as $point) {
			if($point===null) { yield; continue; }
			if($previous===null) { $previous=$point; continue; }
			[$x,$z]=$previous; $exit=$previous['exit'] ?? null; $previous=$point;
			$dx=$point[0]-$x; $dz=$point[1]-$z; $length=hypot($dx,$dz);
			if($length<.02) continue;
			$pieces=(int)ceil($length/self::SPACING);
			$right=$dz/$length; $back=-$dx/$length;
			for($i=0;$i<$pieces;$i++) {
				$px=$x+$dx*$i/$pieces; $pz=$z+$dz*$i/$pieces;
				$height=$land->height($px,$pz);
				$bank=abs($land->height($px+1.1*$right,$pz+1.1*$back)-$land->height($px-1.1*$right,$pz-1.1*$back))/2.2;
				$samples[]=[$px,$pz,$height,$bank,$exit];
				// Release the first stretch promptly, then look far enough ahead to check a landing and its runout.
				if(isset($samples[$next+($next<8 ? 4 : self::FLIGHT_SAMPLES+2)])) $this->publishStation($samples,$next++);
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
		[$x,$z,$height,$bank,$exit]=$samples[$i]; $last=count($samples)-1;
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
				if($crest>0. && $bank<.12 && $bend<.004 && $squared<(self::TOP_SPEED-2.)**2) {
					$fast=min(self::TOP_SPEED,sqrt($lateral/max(.0001,$bend)),2.5*sqrt($squared));
					$slow=sqrt($squared);
					// Check successively longer hops. Stop at the first speed with an unsafe landing.
					foreach([.25,.50,.75,1.] as $fraction) {
						$trial=$slow+($fast-$slow)*$fraction;
						if(!$this->canLand($samples,$i,$rising,$trial,$back)) break;
						$squared=$trial**2;
					}
				}
			}
		}
		$this->line[]=[$x,$z,sqrt($squared),$station];
		if($exit!==null) $this->line[$i]['exit']=$exit;
		for($j=$i-1;$j>=0;$j--) {
			$span=$this->line[$j+1][3]-$this->line[$j][3];
			$squared+=2.*self::BRAKING*$span;
			if($this->line[$j][2]**2 <= $squared) break;
			$this->line[$j][2]=sqrt($squared);
		}
	}

	/** Project an unsteered ballistic flight down the sampled corridor and check touchdown and runout. */
	private function canLand(array $samples, int $i, float $grade, float $speed, float $back): bool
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
			if($bank>.16 || $along<=$previous || abs(($px-$x)*$dz-($pz-$z)*$dx)>1.25) return false;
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
					$smooth=$farBank<.12 && abs($farGrade)<.12 && abs($farGrade-$runout)<.10
						&& ($fx-$nx)*$dx+($fz-$nz)*$dz>0. && abs(($fx-$x)*$dz-($fz-$z)*$dx)<1.5;
				}
				return $smooth && $nextBank<.14 && abs($slope)<.18 && abs($runout)<.18 && $impact<7.8
					&& ($nx-$px)*$dx+($nz-$pz)*$dz>0.
					&& abs(($nx-$x)*$dz-($nz-$z)*$dx)<1.5;
			}
			$previous=$along; $previousHeight=$ground; $previousClearance=$clearance;
		}
		return false;
	}

	/** Keep driving through a scored site while the next survey starts from a point ahead of the car. */
	private function changeLeg(PickupSearch $region, Landscape $land, array $car, ?array $target): void
	{
		if($this->goal!==null) {
			$scored=hypot($car['x']-$this->goal['x'],$car['z']-$this->goal['z'])<16.;
			$this->runout=$scored ? array_slice($this->line,$this->at) : [];
			$this->runoutAt=0;
		}
		$this->goal=$target; $this->at=0; $this->line=[]; $this->survey=null;
		$this->resetSlide(); $this->lastSlideExit=null; $this->backing=false; $this->turnSide=0;
		$this->turnCheck=null; $this->lastTurnCheck=[];
		if($target===null) {
			$this->status='Waiting for a package';
			return;
		}
		if(count($this->runout)<$this->runoutAt+2) $this->runout=[];
		if($this->runout) {
			// Take an onward course early. For a return trip, leave enough approach to brake for the turn.
			$dx=$target['x']-$car['x']; $dz=$target['z']-$car['z'];
			$ahead=$dx*sin($car['yaw'])+$dz*cos($car['yaw'])>.5*hypot($dx,$dz);
			$speed=abs($car['speed']);
			$distance=max(12.,$ahead ? .8*$speed : $speed*$speed/(2.*self::BRAKING)+6.);
			$i=$this->runoutAt; $until=$this->runout[$i][3]+$distance;
			while(isset($this->runout[$i+1]) && $this->runout[$i][3]<$until) $i++;
			$this->runout=array_slice($this->runout,$this->runoutAt,$i-$this->runoutAt+1);
			$this->runoutAt=0;
			[$car['x'],$car['z']]=$this->runout[array_key_last($this->runout)];
		}
		$this->survey=$this->survey($region,$land,$car,$target);
		$this->status='Planning off-road route';
	}

	public function controls(PickupSearch $region, Landscape $land, array $car, ?array $target, float $dt=1/60): array
	{
		$wasBoosting=$target===$this->goal && $this->boosting;
		$this->boosting=false;
		$stop=[$car['speed']>1. ? -1. : 0.,0.,true,false];
		if($target!==$this->goal) $this->changeLeg($region,$land,$car,$target);
		if($this->survey!==null) {
			$deadline=hrtime(true)+800000;
			for($n=0;$n<96 && $this->survey->valid() && hrtime(true)<$deadline;$n++) $this->survey->next();
			if(!$this->survey->valid()) {
				if(!$this->survey->getReturn()) $this->line=[];
				$this->survey=null;
				$this->status=$this->line ? ($target['kind']==='drop' ? 'Returning to depot' : 'Driving to pickup') : 'No driveable route';
			}
		}
		if($car['motion']!=='driving' || $car['roadHold']>0.) {
			$this->resetSlide();
			return [$car['motion']==='tumbling' ? 1. : 0.,0.,false,false];
		}
		if($this->runout) {
			$last=count($this->runout)-1;
			[$x,$z]=$this->runout[$last];
			$ready=count($this->line)>=2;
			if(!$ready || hypot($x-$car['x'],$z-$car['z'])>max(4.,.16*abs($car['speed']))) {
				$endSpeed=0.;
				if($ready && $last>0) {
					[$ax,$az]=$this->runout[$last-1]; [$bx,$bz]=$this->line[1];
					$turn=abs(self::angle(atan2($bx-$x,$bz-$z)-atan2($x-$ax,$z-$az)));
					$endSpeed=min($this->line[0][2],sqrt(30./max(.001,$turn)));
				}
				return $this->follow($this->runout,$this->runoutAt,$endSpeed,$region,$land,$car,$dt,$wasBoosting,$stop);
			}
			$this->runout=[];
		}
		if(!$this->line) return $stop;
		return $this->follow($this->line,$this->at,0.,$region,$land,$car,$dt,$wasBoosting,$stop);
	}

	private function follow(array &$line, int &$cursor, float $endSpeed, PickupSearch $region, Landscape $land,
		array $car, float $dt, bool $wasBoosting, array $stop): array
	{
		$last=count($line)-1; $best=INF;
		$x=$car['x']; $z=$car['z'];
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
		[$steer,$bearing,$error]=self::pursuit($car,$gx-$x,$gz-$z);
		$turn=$this->turnControls($region,$car,$gx-$x,$gz-$z,$error,$limit);
		if($turn!==null) { $this->resetSlide(); return $turn; }
		if(abs($error)>.45) $limit=min($limit,max(3.5,8./abs($error)));
		if(abs($error)>1.4) $steer=$error>0. ? -1. : 1.;
		$speed=$car['speed'];
		$traction=$speed>=0. && $car['wheelContacts']>=3 && $remaining>max(24.,.7*$speed);
		$charged=$car['nitrous']>($wasBoosting ? .012 : .075);
		$noseError=self::angle($bearing-$car['yaw']);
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

		$this->boosting=$traction && $charged && abs($error)<.16 && abs($noseError)<.16 && abs($steer)<.35
			&& min($limit,$boostLimit)-$speed>($wasBoosting ? 2.5 : 6.);
		return [$this->pedal($speed,$limit,$this->boosting),$steer,false,$this->boosting];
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
