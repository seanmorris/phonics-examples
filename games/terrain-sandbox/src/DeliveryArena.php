<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;

/** Lay out two home goals and neutral boxes on ground both drivers can reach. */
final class DeliveryArena
{
	private DriveRegion $region;
	private array $recent = [];

	public function __construct(private Landscape $land, private float $water, private array $red)
	{
		$this->region = new DriveRegion($land,$water,$red,96.);
	}

	private function site(float $x,float $z,bool $blue): ?array
	{
		$limit=$this->land->recipe()['worldSize']/2-6.;
		if(max(abs($x),abs($z))>$limit) return null;
		$y=$this->land->height($x,$z);
		if($y<=$this->water+.4) return null;
		return ['kind'=>$blue ? 'drop' : 'pickup','x'=>$x,'z'=>$z,'y'=>$y,
			'color'=>DeliveryRun::COLORS[$blue ? 'blue' : 'pickup']] + ($blue ? ['team'=>'blue'] : []);
	}

	/** A clear corridor is the shortest possible horizontal route. Otherwise measure the verified driving path. */
	private function length(array $home,array $box,bool $detours): \Generator
	{
		$a=[$home['x'],$home['z'],$home['y']]; $b=[$box['x'],$box['z'],$box['y']];
		if((yield from $this->region->coarseEdge($a,$b)) && (yield from $this->region->driveEdge($a,$b)))
			return hypot($a[0]-$b[0],$a[1]-$b[1]);
		if(!$detours) return null;
		$path=yield from $this->region->drivingPath($home,$box,false);
		if(!$path) return null;
		$total=0.; $prev=$path[0];
		foreach($path as $p) { $total+=hypot($p[0]-$prev[0],$p[1]-$prev[1]); $prev=$p; }
		return $total;
	}

	public function find(?array $blue,float $phase,Car $car,array $posts): \Generator
	{
		// Generate both goals and the first box together. Never commit a blue goal without a fair first round.
		$fixed = $blue !== null;
		$red=$this->red;
		foreach([false,true] as $detours) {
			for($i=0;$i<($fixed ? 1 : 16);$i++) {
				yield;
				if(!$fixed) {
					$angle=$phase+2.39996323*$i;
					$span=4200.-200.*($i%4);
					$blue=$this->site($red['x']+$span*sin($angle),$red['z']+$span*cos($angle),true);
					if(!$blue) continue;
				}
				$dx=$blue['x']-$red['x']; $dz=$blue['z']-$red['z'];
				// Vary the box along the perpendicular bisector, alternating sides and distances.
				$offset=.19*sin($phase);
				$offsets=$fixed ? [$offset,$offset+.13,$offset-.13,.30,-.30,.08,-.08,0.,.15,-.15] : [0.,.15,-.15];
				foreach($offsets as $j=>$side) {
					yield;
					$along=$fixed && $j<7 ? .5+.018*sin($phase+$j*2.39996323) : .5;
					$box=$this->site($red['x']+$along*$dx+$side*$dz,$red['z']+$along*$dz-$side*$dx,false);
					if(!$box) continue;
					if(!$fixed && !$car->checkedSite($this->land,$this->water,$red['x'],$red['z'],
						atan2($box['x']-$red['x'],$box['z']-$red['z']),$posts)) continue;
					if(!$fixed && !$car->checkedSite($this->land,$this->water,$blue['x'],$blue['z'],
						atan2($box['x']-$blue['x'],$box['z']-$blue['z']),$posts)) continue;
					foreach($this->recent as $p) if(hypot($p['x']-$box['x'],$p['z']-$box['z'])<180.) continue 2;
					$a=yield from $this->length($red,$box,$detours);
					if($a===null || $a>DeliveryRun::MAX_LEG) continue;
					$b=yield from $this->length($blue,$box,$detours);
					if($b===null || max($a,$b)>min(DeliveryRun::MAX_LEG,1.10*min($a,$b))) continue;
					array_unshift($this->recent,$box);
					$this->recent=array_slice($this->recent,0,3);
					return [$blue,$box];
				}
			}
		}
		// A tight valley may only have one fair crossing. Reuse the least recent verified one.
		if($fixed && $this->recent) {
			$box=array_pop($this->recent); array_unshift($this->recent,$box);
			return [$blue,$box];
		}
		return null;
	}
}
