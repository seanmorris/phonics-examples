<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\{Recipe,TerrainGrid};

/** Compare the two unblended height fields at each shared tile edge, relative to their own seas. */
final class RallySeams
{
	public static function survey(array $tiles,int $span,array $segments): \Generator
	{
		if(count($tiles)>TerrainGrid::MAX_TILES || !in_array($span,[1024,2048,4096,8192,16384],true))
			throw new \InvalidArgumentException('Invalid rally tile survey.');
		$forms=$edges=[];
		foreach($tiles as $tile) $forms[]=new Recipe(OffroadRace::tileRecipe($tile,$span));
		foreach($tiles as $i=>$a) foreach($tiles as $j=>$b) {
			$dx=$b['col']-$a['col']; $dz=$b['row']-$a['row'];
			if($j<=$i || abs($dx)+abs($dz)!==1) continue;
			// Use the planned crossing, or the middle of an edge the route does not cross.
			$center=0.; $crossed=false;
			$mx=.5*($a['col']+$b['col']); $mz=.5*($a['row']+$b['row']);
			foreach($segments as [[$x,$z],[$u,$v]]) {
				$across=($u-$x)*$dx+($v-$z)*$dz;
				if(abs($across)<1e-8) continue;
				$t=(($mx-$x)*$dx+($mz-$z)*$dz)/$across;
				if($t<0. || $t>1.) continue;
				$along=($x+$t*($u-$x)-$mx)*$dz+($z+$t*($v-$z)-$mz)*$dx;
				if(abs($along)>.5) continue;
				$center=$along*$span; $crossed=true; break;
			}
			$seaA=$forms[$i]->values()['waterLevel']; $seaB=$forms[$j]->values()['waterLevel'];
			$delta=[]; $half=$span*.5;
			foreach([-2,-1,0,1,2] as $k) {
				$d=max(-$half,min($half,$center+$k*min(32.,$span/100.)));
				$x=$dx*$half+$d*$dz; $z=$dz*$half+$d*$dx;
				$aboveA=$forms[$i]->height($x,$z)-$seaA;
				$aboveB=$forms[$j]->height($x-$dx*$span,$z-$dz*$span)-$seaB;
				$delta[]=$aboveB-$aboveA;
			}
			sort($delta);
			$edges[]=['a'=>$i,'b'=>$j,'gap'=>$delta[2],'crossed'=>$crossed,
				'warning'=>abs($delta[2])>min(45.,.12*$span*.09)];
			yield;
		}
		return ['edges'=>$edges];
	}
}
