<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;

/** Follow verified off-road ground with the same pedals and steering as the player. */
final class DeliveryDriver
{
	use DriverControls;

	private const SPACING = 6., TOP_SPEED = 56., BRAKING = 6.;
	private ?\Generator $survey = null;
	private ?array $goal = null;
	private ?array $line = null;
	private int $at = 0, $turnSide = 0;
	private bool $backing = false;
	private ?\Generator $turnCheck = null;
	private array $lastTurnCheck = [];
	public string $status = 'Waiting for a package';

	/** Each station carries x, z and a speed limit that already accounts for the braking distance ahead. */
	private function survey(PickupSearch $region, Landscape $land, array $car, array $target): \Generator
	{
		$path = yield from $region->drivingPath($car,$target);
		if($path === null) return [];
		$line = []; $heights = []; $banks = [];
		for($j=1;$j<count($path);$j++) {
			[$x,$z] = $path[$j-1];
			$dx=$path[$j][0]-$x; $dz=$path[$j][1]-$z;
			$length=hypot($dx,$dz);
			if($length<.02) continue;
			$pieces=(int)ceil($length/self::SPACING);
			$right=$dz/$length; $back=-$dx/$length;
			for($i=0;$i<$pieces;$i++) {
				yield;
				$px=$x+$dx*$i/$pieces; $pz=$z+$dz*$i/$pieces;
				$heights[]=$land->height($px,$pz);
				$banks[]=abs($land->height($px+1.1*$right,$pz+1.1*$back)-$land->height($px-1.1*$right,$pz-1.1*$back))/2.2;
				$line[]=[$px,$pz,self::TOP_SPEED];
			}
		}
		$heights[]=$target['y'];
		$line[]=[$target['x'],$target['z'],7.];
		$last=count($line)-1;
		// Slow before a corner, hard compression or blind crest. A smooth straight landing
		// can use more of the available normal acceleration than a side slope or a turn.
		for($i=$last-1;$i>=0;$i--) {
			if(($i & 15)===0) yield;
			[$x,$z]=$line[$i]; [$bx,$bz,$next]=$line[$i+1];
			$span=max(.02,hypot($bx-$x,$bz-$z));
			$squared=self::TOP_SPEED**2;
			if($i>0) {
				[$ax,$az]=$line[$i-1]; $back=max(.02,hypot($x-$ax,$z-$az));
				$turn=abs(self::angle(atan2($bx-$x,$bz-$z)-atan2($x-$ax,$z-$az)));
				$bend=2.*$turn/($span+$back);
				$rising=($heights[$i]-$heights[$i-1])/$back;
				$leaving=($heights[$i+1]-$heights[$i])/$span;
				$crest=2.*($rising-$leaving)/($span+$back);
				$landing=min($last,$i+4);
				$landingGrade=($heights[$landing]-$heights[$i])/max(.02,hypot($line[$landing][0]-$x,$line[$landing][1]-$z));
				$open=$bend<.004 && $banks[$i]<.12 && abs($landingGrade-$leaving)<.07;
				$vertical=$crest>=0. ? $crest/($open ? 10.5 : 5.) : -$crest/15.;
				$lateral=max(3.,7.-9.*$banks[$i]);
				$squared=min($squared,1./max(1.e-8,$bend/$lateral+$vertical));
			}
			$line[$i][2]=sqrt(min($squared,$next*$next+2.*self::BRAKING*$span));
		}
		return $line;
	}

	public function controls(PickupSearch $region, Landscape $land, array $car, ?array $target): array
	{
		$stop=[$car['speed']>1. ? -1. : 0.,0.,true,false];
		if($target!==$this->goal) {
			$this->backing=false; $this->turnSide=0; $this->turnCheck=null; $this->lastTurnCheck=[];
			$this->goal=$target; $this->line=null; $this->at=0; $this->survey=null;
			$this->status=$target===null ? 'Waiting for a package' : 'Planning off-road route';
		}
		if($target===null) return $stop;
		if($car['motion']==='tumbling') return [1.,0.,false,false];
		if($car['motion']!=='driving' || $car['roadHold']>0.) return [0.,0.,false,false];
		if($this->line===null) {
			if(abs($car['speed'])>1.) return $stop;
			$this->survey ??= $this->survey($region,$land,$car,$target);
			$deadline=hrtime(true)+800000;
			for($n=0;$n<96 && $this->survey->valid() && hrtime(true)<$deadline;$n++) $this->survey->next();
			if($this->survey->valid()) return $stop;
			$this->line=$this->survey->getReturn(); $this->survey=null;
			$this->status=$this->line ? ($target['kind']==='drop' ? 'Returning to depot' : 'Driving to pickup') : 'No driveable route';
		}
		if(!$this->line) return $stop;
		$last=count($this->line)-1; $best=INF;
		$x=$car['x']; $z=$car['z'];
		// Project onto nearby segments so a parallel return path cannot steal the cursor.
		$t=0.; $segment=$this->at;
		for($i=max(0,$this->at-2);$i<min($last,$this->at+9);$i++) {
			[$ax,$az]=$this->line[$i]; [$bx,$bz]=$this->line[$i+1];
			$dx=$bx-$ax; $dz=$bz-$az;
			$f=max(0.,min(1.,(($x-$ax)*$dx+($z-$az)*$dz)/max(.0001,$dx*$dx+$dz*$dz)));
			$error=($ax+$f*$dx-$x)**2+($az+$f*$dz-$z)**2;
			if($error<$best) { $best=$error; $segment=$i; $t=$f; }
		}
		if($last>0) $this->at=$segment;
		if($last>0 && $best>22.**2) {
			$this->goal=null; // A deflection or recovery has left the surveyed corridor.
			return $stop;
		}
		[$gx,$gz,$limit]=$this->line[$this->at];
		if($this->at<$last) {
			[$nx,$nz,$next]=$this->line[$this->at+1];
			$gx+=($nx-$gx)*$t; $gz+=($nz-$gz)*$t;
			$limit+=($next-$limit)*$t;
		}
		$look=min(26.,4.+.44*abs($car['speed']));
		for($i=$this->at+1;$i<=$last;$i++) {
			[$nx,$nz]=$this->line[$i]; $span=hypot($nx-$gx,$nz-$gz);
			if($span>$look) { $gx+=($nx-$gx)*$look/$span; $gz+=($nz-$gz)*$look/$span; break; }
			$gx=$nx; $gz=$nz; $look-=$span;
		}
		[$steer,,$error]=self::pursuit($car,$gx-$x,$gz-$z);
		$turn=$this->turnControls($region,$car,$gx-$x,$gz-$z,$error,$limit);
		if($turn!==null) return $turn;
		if(abs($error)>.45) $limit=min($limit,max(3.5,8./abs($error)));
		if(abs($error)>1.4) $steer=$error>0. ? -1. : 1.;
		return [$this->pedal($car['speed'],$limit),$steer,false,false];
	}

	private function turnControls(PickupSearch $region, array $car, float $dx, float $dz, float $error, float $limit): ?array
	{
		// A car-width crossing can have no room to turn. Back along the verified
		// path until a full steering arc is dry, then drive the rest forwards.
		if($this->turnSide && abs($error)<.75) { $this->turnSide=0; $this->lastTurnCheck=[]; }
		if(!$this->turnSide && ($this->backing || ($car['speed']<8. && abs($error)>1.65))) {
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
