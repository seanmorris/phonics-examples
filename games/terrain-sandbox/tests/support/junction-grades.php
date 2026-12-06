<?php
declare(strict_types=1);

use TerrainPhonics\Landscape;
use TerrainSandbox\{Car,CarSuspension,JourneySigns,RoadWarnings};

/** Follow the finished wheel tracks across ordinary road-record breaks to either side of a junction. */
function junctionTracks(Landscape $land,array $roads,array $neighbors,int $id,bool $arriving): array
{
	$tracks=$seen=[];
	$step=2.;
	$base=0.;
	$at=$arriving ? $step : 0.;
	while(!isset($seen[$id])) {
		$seen[$id]=true;
		$road=$roads[$id]; $stations=$road['_road']['stations']; $length=end($stations);
		while($at<=$base+$length && $at<=200.) {
			$local=$at-$base;
			$p=JourneySigns::pose($road,$arriving ? $length-$local : $local);
			[$tx,$tz]=$p['heading']; [$x,,$z]=$p['position'];
			foreach([-.5*Car::REAR_TRACK,.5*Car::REAR_TRACK] as $wheel=>$offset) {
				$px=$x+$tz*$offset; $pz=$z-$tx*$offset;
				$tracks[(int)($arriving ? -$at : $at)][$wheel]=[$px,$land->height($px,$pz),$pz];
			}
			$at+=$step;
		}
		$p=$road['points'];
		$adjacent=$neighbors[JourneySigns::node($arriving ? $p[0] : end($p))] ?? [];
		if($at>200. || count($adjacent)!==1) break;
		$id=$adjacent[0]; $base+=$length;
	}
	return $tracks;
}

function checkJunctionGrades(Landscape $land,string $window): void
{
	$roads=$land->roads(); $in=$out=[];
	foreach($roads as $id=>$road) if($road['material']==='road') {
		$p=$road['points'];
		$in[JourneySigns::node(end($p))][]=$id;
		$out[JourneySigns::node($p[0])][]=$id;
	}
	$count=0;
	foreach($in as $key=>$approaches) {
		$exits=$out[$key] ?? [];
		if(!$exits || count($approaches)+count($exits)<3) continue;
		foreach($approaches as $a) {
			$before=junctionTracks($land,$roads,$in,$a,true);
			foreach($exits as $b) {
				$line=$before+junctionTracks($land,$roads,$out,$b,false);
				$worst=0.; $station=0;
				foreach($line as $at=>$wheels) {
					if(abs($at)>164.) continue;
					foreach([2,6,12,36] as $span) {
						if(!isset($line[$at-$span],$line[$at+$span])) continue;
						foreach($wheels as $i=>$top) {
							$gap=RoadWarnings::launchGap($line[$at-$span][$i],$top,$line[$at+$span][$i],100.);
							if($gap>$worst) { $worst=$gap; $station=$at; }
						}
					}
				}
				check($worst<=CarSuspension::SAG,"$window road $a to $b unloads a tire by $worst m at station $station at 100 mph");
				$count++;
			}
		}
	}
	check($count>=2,"$window exercised both arms of a fork or merge");
}
