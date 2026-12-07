<?php
declare(strict_types=1);
namespace TerrainSandbox;

/** Separate neighboring switchback beds in sections across the hillside. */
final class RallyTerrace
{
	/** The guide identifies each traverse; the points between traverses form its turning arc. */
	public static function spread(array $path,array $guide,int $axis,float $direction,float $pitch): \Generator
	{
		$lateral=1-$axis; $arms=[];
		foreach($guide as $i=>$station) {
			$arm=$station[3];
			if($arm!==null) $arms[$arm][]=[$path[$i][$lateral],$direction*$path[$i][$axis],$i];
		}
		foreach($arms as &$row) if($row[0][0]>end($row)[0]) $row=array_reverse($row);
		unset($row);
		$shifts=[];
		foreach($arms as $arm=>$row) foreach($row as [$z,$x,$i]) {
			// Subtract the minimum spacing and fit a nondecreasing sequence by pooling
			// adjacent violators. This shares a conflict between the two affected benches.
			$blocks=[];
			foreach($arms as $other=>$profile) {
				if($z<$profile[0][0]-.001 || $z>$profile[array_key_last($profile)][0]+.001) continue;
				$lo=0; $hi=count($profile)-1;
				while($hi-$lo>1) {
					$mid=($hi+$lo)>>1;
					if($profile[$mid][0]<$z) $lo=$mid; else $hi=$mid;
				}
				[$a,$u]=$profile[$lo]; [$b,$v]=$profile[$hi];
				$at=$u+($v-$u)*max(0.,min(1.,($z-$a)/max(.001,$b-$a)));
				$mean=$at-$other*$pitch; $weight=1; $first=$other;
				while($blocks && end($blocks)[2]>$mean) {
					[$first,,$old,$count]=array_pop($blocks);
					$mean=($mean*$weight+$old*$count)/($weight+$count);
					$weight+=$count;
				}
				$blocks[]=[$first,$other,$mean,$weight];
			}
			foreach($blocks as [$from,$to,$mean]) if($arm>=$from && $arm<=$to) {
				$shifts[$i]=$direction*($mean+$arm*$pitch-$x);
				break;
			}
			if(($i&15)===0) yield;
		}
		$last=count($path)-1;
		$shifts[0]=$shifts[$last]=0.;
		// Carry the two bench offsets around the semicircle. Its apex stays midway
		// between the approaches and the tangent stays continuous at both ends.
		$previous=0;
		for($i=1;$i<=$last;$i++) {
			if(!isset($shifts[$i])) continue;
			for($j=$previous+1;$j<$i;$j++) {
				$t=.5-.5*cos(M_PI*($j-$previous)/($i-$previous));
				$path[$j][$axis]+=(1.-$t)*$shifts[$previous]+$t*$shifts[$i];
			}
			$path[$i][$axis]+=$shifts[$i];
			$previous=$i;
		}
		return $path;
	}
}
