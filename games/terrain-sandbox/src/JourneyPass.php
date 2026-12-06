<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\{Edits,Recipe};

/** Grade both approaches and the onward pavement as one road network at a mountain confluence. */
final class JourneyPass
{
	private const MAX_GRADE=.098;
	private const GRADE_TRANSITION=120.; // Meters of approach outside the overlapping shoulders.
	private Recipe $ground;
	public function __construct(array $recipe,int $span)
	{
		unset($recipe['join']);
		$this->ground=new Recipe(['worldSize'=>$span]+$recipe);
	}

	/** Match heights at the junction while retaining the elevations at each map entrance and exit. */
	public function grade(array $roads,array $junction): \Generator
	{
		$lengths=$landing=$paths=$pref=$ends=$starts=[];
		$shoulderReach=0.;
		$floor=$this->ground->values()['waterLevel']+6.;
		foreach($roads as $id=>$r) {
			$path=[];
			$shoulderReach=max($shoulderReach,.5*$r['width']+($r['shoulder'] ?? 0.));
			foreach($r['points'] as $i=>$p) {
				$key=$i===0 || $i===array_key_last($r['points']) ? JourneySigns::node($p) : "$id:$i";
				$pref[$key]=max($floor,$this->ground->height($p[0],$p[2]));
				if($i) {
					$b=$r['points'][$i-1]; $previous=$path[$i-1];
					$lengths[$previous][$key]=$lengths[$key][$previous]=hypot($p[0]-$b[0],$p[2]-$b[2]);
					if(max(hypot($p[0]-$junction[0],$p[2]-$junction[2]),hypot($b[0]-$junction[0],$b[2]-$junction[2]))<5.*$r['width']) {
						$landing[$previous]=$landing[$key]=0.;
					}
				}
				$path[]=$key;
			}
			$paths[$id]=$path;
			$starts[$path[0]]=$r['points'][0][1]; $ends[end($path)]=end($r['points'])[1];
			yield;
		}
		// Road grading reaches past each endpoint by a pavement half-width plus its shoulder.
		// Keep the overlapping caps level, then let each approach regain its grade gradually.
		$node=JourneySigns::node($junction);
		if(isset($lengths[$node])) $landing[$node]=0.;
		$distance=JourneyRoad::envelope($lengths,$landing);
		$edges=[];
		foreach($lengths as $a=>$neighbors) foreach($neighbors as $b=>$run) {
			$midpoint=.5*(($distance[$a] ?? INF)+($distance[$b] ?? INF));
			$grade=self::MAX_GRADE*max(0.,min(1.,($midpoint-$shoulderReach)/self::GRADE_TRANSITION));
			$edges[$a][$b]=$grade*$run;
		}
		$anchors=array_diff_key($starts,$ends)+array_diff_key($ends,$starts);
		$lo=JourneyRoad::envelope($edges,$pref);
		$hi=JourneyRoad::envelope($edges,array_map(static fn($v)=>-$v,$pref));
		$upper=JourneyRoad::envelope($edges,$anchors);
		$lower=JourneyRoad::envelope($edges,array_map(static fn($v)=>-$v,$anchors));
		foreach($pref as $k=>$v) {
			if(-$lower[$k]>$upper[$k]+.001) return null;
			$pref[$k]=max(-$lower[$k],min($upper[$k],($lo[$k]-$hi[$k])*.5));
		}
		foreach($roads as $id=>&$r) {
			foreach($r['points'] as $i=>&$p) $p[1]=$pref[$paths[$id][$i]];
			unset($p);
			for($i=1;$i<count($r['points']);$i++) {
				$p=$r['points'][$i-1]; $q=$r['points'][$i]; $dx=$q[0]-$p[0]; $dz=$q[2]-$p[2];
				$slope=($q[1]-$p[1])/($dx*$dx+$dz*$dz);
				foreach([[$i-1,'out'],[$i,'in']] as [$j,$side]) {
					$h=Edits::roadHandles($r['points'],$r['handles'] ?? [],$j)[$side];
					$h[1]=$slope*($h[0]*$dx+$h[2]*$dz);
					$r['handles'][$j][$side]=$h;
				}
			}
			yield;
		}
		return $roads;
	}
}
