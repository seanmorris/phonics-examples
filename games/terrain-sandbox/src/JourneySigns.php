<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\{Edits,JoinedTerrain,Landscape};

/** Highway signs positioned by distance along the committed pavement in each journey landscape. */
final class JourneySigns
{
	public const MILE = 1000. * DisplayUnits::KM_PER_MILE;
	// Leave room to drive under START from the 48 m spawn and under FINISH before the CPU brakes at the boundary.
	private const END_INSET = 96.;
	private const FORK_STEP = 4.;      // Spacing between cross sections of the two departing roads, in meters.
	private const FORK_CLEARANCE = 2.; // Room for the 2.65 m sign face and a margin at both ends.

	private ?Landscape $land = null;
	private int $revision = -1;
	private ?array $endpoints = null;
	private ?\Generator $build = null;
	public array $sites = [], $timingGates = [], $checkpoints = [];
	public int $version = 0;

	/** Share one incremental survey between timing, signs and the minimap. */
	public function update(Landscape $land, ?array $endpoints): void
	{
		if($this->land !== $land || $this->revision !== $land->revision() || $this->endpoints !== $endpoints) {
			$this->land = $land; $this->revision = $land->revision(); $this->endpoints = $endpoints;
			$this->sites = $this->timingGates = $this->checkpoints = [];
			$this->build = self::layout($land,$endpoints);
			$this->version++;
		}
		if($this->build === null) return;
		$until = hrtime(true)+800_000;
		while($this->build->valid()) {
			$this->build->next();
			if(hrtime(true) >= $until) return;
		}
		$this->sites = $this->build->getReturn(); $this->build = null;
		foreach($this->sites as $site)
			if(in_array($site['kind'],['start','mile','finish'],true)) $this->timingGates[] = $site;
		$this->checkpoints=self::checkpointList($this->timingGates);
		$this->version++;
	}

	/** Finish the destination survey in the approach worker, before any crossing tick can use it. */
	public function prepare(Landscape $land, ?array $endpoints): \Generator
	{
		do {
			$this->update($land, $endpoints);
			if($this->build !== null) yield;
		} while($this->build !== null);
	}

	public static function node(array $point): string
	{
		// A square handoff clips and translates the same spline in two coordinate systems.
		return implode(',',array_map(static fn($v)=>(int)round($v*1000.),array_slice($point,0,3)));
	}

	/** Signed panels are scenery. Yield during long road scans so rebuilding a window can share the frame budget. */
	public static function layout(Landscape $land,?array $endpoints=null,bool $timingOnly=false,?array &$junctionsBeyondEdge=null): \Generator
	{
		$recipe=$land->recipe(); $join=$recipe['join'] ?? null;
		if(!$join && $endpoints===null) return yield from RoadWarnings::wrongWaySigns($land);
		$half=($join['span'] ?? $recipe['worldSize'])*.5;
		$squares=$join ? JoinedTerrain::origins($join['span'],count($join['destinations'])) : [[0.,0.]];
		$endpoints ??= ['start'=>true,'finishes'=>range(1,count($join['destinations']))];
		$roads=$land->roads();
		$starts=$ends=$incoming=$outgoing=$inside=[];
		foreach($roads as $i=>$road) {
			$points=$road['points'];
			$a=$starts[$i]=self::node($points[0]);
			$b=$ends[$i]=self::node($points[array_key_last($points)]);
			$outgoing[$a][]=$i; $incoming[$b][]=$i;
			foreach($squares as $square=>[$cx,$cz])
				$inside[$i][$square]=yield from self::intervals($road['_road'],$cx,$cz,$half);
			yield;
		}

		$sites=$forks=$gantries=$miles=[];
		// Start a run on each entrance and each outgoing arm. Shared arrivals can feed one
		// fork, but a fork ends the incoming run, so successive splits never multiply routes.
		foreach($starts as $root=>$a) {
			if(isset($incoming[$a]) && count($outgoing[$a])===1) continue;
			$run=$visits=$junctions=$finishAt=[]; $length=0.; $id=$root;
			while(!isset($run[$id])) {
				$road=$roads[$id]['_road'];
				$run[$id]=$length;
				foreach($inside[$id] as $square=>$intervals) foreach($intervals as [$from,$to])
					self::append($visits[$square],$length+$from,$length+$to);
				$length+=$road['stations'][array_key_last($road['stations'])];
				$b=$ends[$id]; $next=$outgoing[$b] ?? [];
				if(count($incoming[$b])>1 || count($next)>1) $junctions[]=$length;
				if(count($next)!==1) break;
				$id=$next[0];
				yield;
			}

			$backwards=array_reverse($run,true);
			$recordAt=static function(float $distance) use($backwards): int {
				foreach($backwards as $i=>$start) if($distance >= $start) return $i;
				return array_key_last($backwards);
			};
			$at=static function(float $distance,?array &$gantries=null) use($recordAt,$run,$roads): array {
				$i=$recordAt($distance);
				$local=max(0.,$distance-$run[$i]);
				if($gantries!==null) $gantries[$i][]=$local;
				return self::pose($roads[$i],$local);
			};
			// Board on the actual incoming curve, far enough back to see and cross the gantry.
			$checkpoint=static function(float $station,?array &$gantries=null) use($at): array {
				$before=$at(max(0.,$station-40.));
				[$x,,$z]=$before['position']; [$hx,$hz]=$before['heading'];
				return $at($station,$gantries)+['approach'=>[$x,$z,atan2($hx,$hz)]];
			};
			// Only the actual outer road ends carry banners. A new run at a fork or a hidden
			// road chunk may have no predecessor or successor in this view.
			$inset=min(self::END_INSET,.5*$length);
			[$startX,,$startZ]=$roads[$root]['points'][0];
			// A coastal highway can reach the west edge beyond its source square, inside the joined driving window.
			if($endpoints['start'] && !isset($incoming[$a]) && abs($startX-($squares[0][0]-$half))<1.
				&& abs($startZ)<=$recipe['worldSize']*.5 && $roads[$root]['material']==='road')
				$sites['start:'.$a]=['kind'=>'start','square'=>0]+$checkpoint($inset,$gantries);
			if(!$next && $roads[$id]['material']==='road') {
				[$endX,,$endZ]=$roads[$id]['points'][array_key_last($roads[$id]['points'])];
				foreach($endpoints['finishes'] as $square) {
					[$cx,$cz]=$squares[$square];
					$bulb=JourneyRoad::atTurnaround($endX,$cx+$half);
					if((!$bulb && abs($endX-($cx+$half))>=1.) || abs($endZ-$cz)>$half) continue;
					$offset=$bulb ? min(JourneyRoad::FINISH_GATE,$length*.5) : $inset;
					// Every approach to a finish counts its miles down to the line, whichever approach raised the gate.
					$finishAt[$square]=$length-$offset;
					if(!isset($sites['finish:'.$b]))
						$sites['finish:'.$b]=['kind'=>'finish','square'=>$square]+$checkpoint($length-$offset);
					break;
				}
			}
			if(!$timingOnly && count($next)>1) {
				if(count($next)===2 && !isset($forks[$b])) {
					$forks[$b]=true;
					$post=yield from self::forkPost($land,$roads,$next,$ends,$outgoing,$at($length));
					if($post!==null) $sites['fork:'.$b]=$post;
				}
				$pose=$at(max(0.,$length-self::MILE/2),$gantries);
				$sites['exits:'.self::node($pose['position'])]=['kind'=>'exits']+$pose;
			}
			foreach($visits as $square=>$ranges) {
				[$cx,$cz]=$squares[$square];
				$first=$at($ranges[0][0])['position']; $last=$at(end($ranges)[1])['position'];
				// A highway must reach the east exit. Brief excursions into a neighboring landscape or
				// disconnected fragments of a hidden road do not get their own set of quarter marks.
				if(max(abs($first[0]-$cx),abs($first[2]-$cz))<$half-.1
					|| (abs($last[0]-($cx+$half))>.1 && !JourneyRoad::atTurnaround($last[0],$cx+$half))) continue;
				$edge=end($ranges)[1];
				// A parent's east edge and the child's translated landing are the same pavement.
				// Match each landing by its lateral position within the named square, in millimeters.
				$landing=(int)round(($last[2]-$cz)*1000.);
				$beyond=null;
				if(abs($last[0]-($cx+$half))<.1) {
					$beyond=$endpoints['onwardJunctions'][$square][$landing] ?? null;
					if($square===0 && $junctionsBeyondEdge!==null) foreach($junctions as $junction) {
						if($junction+.001<$edge) continue;
						$junctionsBeyondEdge[$landing]=max(0.,$junction-$edge);
						break;
					}
				}
				$total=0.;
				foreach($ranges as [$from,$to]) $total+=$to-$from;
				foreach([1,2,3] as $quarter) {
					$fraction=$quarter/4;
					$offset=$total*$fraction;
					foreach($ranges as [$from,$to]) {
						if($offset<=$to-$from) break;
						$offset-=$to-$from;
					}
					$station=$from+$offset; $goal=$edge+($beyond ?? 0.); $caption=$beyond===null ? 'stage' : 'junction';
					// The journey's last landscape counts down to the finish line and says so.
					if(isset($finishAt[$square])) { $goal=$finishAt[$square]; $caption='finishLine'; }
					foreach($junctions as $junction) if($junction>$station) {
						$goal=$junction; $caption='junction'; break;
					}
					// Different-length approaches may nominate different stations on the same pavement.
					$record=$recordAt($station); $local=$station-$run[$record];
					$key=$square.'/'.$quarter;
					if(isset($miles[$key][$record]) && $miles[$key][$record]['at'] >= $local) continue;
					$site=['kind'=>'mile','square'=>$square,'fraction'=>$fraction,
						'remaining'=>max(0.,$goal-$station),'caption'=>$caption]+$checkpoint($station);
					$miles[$key][$record]=['at'=>$local,'run'=>$run,'site'=>$site];
				}
			}
			yield;
		}
		// Keep the furthest downstream nomination for each quarter along each drivable route.
		// Separate arms keep their own signs until a shared road can serve both of them.
		foreach($miles as $choices) foreach($choices as $record=>$mark) {
			$run=$mark['run'];
			foreach($run as $other=>$start) {
				if($start>$run[$record] && isset($choices[$other])) continue 2;
			}
			$sites[]=$mark['site'];
			$gantries[$record][]=$mark['at'];
			yield;
		}
		if($timingOnly) return array_values($sites);
		return [...array_values($sites),...(yield from RoadWarnings::wrongWaySigns($land,$gantries))];
	}

	private static function checkpointId(array $gate): string
	{
		return $gate['kind'].'/'.($gate['square'] ?? 0).'/'.self::node($gate['position']);
	}

	/** Distinguish both incoming arms even when their mileage signs describe the same fraction. */
	public static function checkpointList(array $gates): array
	{
		$stops=[];
		foreach($gates as $gate) {
			$z=$gate['position'][2];
			$square=$gate['square'] ?? 0;
			$order=match($gate['kind']) {
				'start'=>0, 'finish'=>4, 'mile'=>(int)round(4*$gate['fraction']), default=>null
			};
			if($order===null) continue;
			$stops[]=['id'=>self::checkpointId($gate),'square'=>$square,'order'=>$order,'z'=>$z];
		}
		usort($stops,static fn($a,$b)=>[$a['square'],$a['order'],$a['z'],$a['id']] <=> [$b['square'],$b['order'],$b['z'],$b['id']]);
		return array_map(static fn($s)=>[$s['id'],$s['square'],$s['order']],$stops);
	}

	public function approach(string $id): ?array
	{
		foreach($this->timingGates as $gate) {
			if(self::checkpointId($gate)===$id) return $gate['approach'];
		}
		return null;
	}

	/** A single outgoing road continues the same arm, including across a join from an unrelated side road. */
	private static function forkArm(int $id,array $roads,array $ends,array $outgoing): array
	{
		$arm=[];
		while(!isset($arm[$id])) {
			$arm[$id]=$roads[$id];
			$next=$outgoing[$ends[$id]] ?? [];
			if(count($next)!==1) break;
			$id=$next[0];
		}
		return $arm;
	}

	/** Walk equal driving distances independent of editable road chunk lengths. */
	private static function armStations(array $arm): \Generator
	{
		$distance=self::FORK_STEP;
		foreach($arm as $road) {
			$stations=$road['_road']['stations'];
			$length=$stations[array_key_last($stations)];
			for(;$distance<$length;$distance+=self::FORK_STEP) yield self::pose($road,$distance);
			$distance-=$length;
		}
	}

	/** Put the post in the first open median large enough for the sign, centered between the two inside edges. */
	private static function forkPost(Landscape $land,array $roads,array $arms,array $ends,array $outgoing,array $approach): \Generator
	{
		$leftRoads=self::forkArm($arms[0],$roads,$ends,$outgoing);
		$rightRoads=self::forkArm($arms[1],$roads,$ends,$outgoing);
		// A shared continuation is beyond the rejoin, even if one branch travels farther to reach it.
		$left=self::armStations(array_diff_key($leftRoads,$rightRoads));
		$right=self::armStations(array_diff_key($rightRoads,$leftRoads));
		[$tx,$tz]=$approach['heading'];
		for($i=0;$left->valid() && $right->valid();$left->next(),$right->next(),$i++) {
			if(($i&15)===0) yield;
			$a=$left->current(); $b=$right->current();
			[$ax,,$az]=$a['position']; [$bx,,$bz]=$b['position'];
			$dx=$bx-$ax; $dz=$bz-$az; $span=hypot($dx,$dz);
			if($span<=.5*($a['width']+$b['width'])+2*self::FORK_CLEARANCE) continue;

			// Start in the gap between these centerlines, accounting for different pavement widths.
			$mid=.5+($a['width']-$b['width'])/(4.*$span);
			if(Edits::onRoad($ax+$mid*$dx,$az+$mid*$dz,$roads)) continue;
			// Find the two actual asphalt edges along this cross section, including curves, caps and adjacent edits.
			$edges=[];
			foreach([0.,1.] as $paved) {
				$bare=$mid;
				while(abs($paved-$bare)*$span>.10) {
					$t=.5*($paved+$bare);
					if(Edits::onRoad($ax+$t*$dx,$az+$t*$dz,$roads)) $paved=$t;
					else $bare=$t;
				}
				$edges[]=$bare;
			}
			if(($edges[1]-$edges[0])*$span<2*self::FORK_CLEARANCE) continue;
			$t=.5*($edges[0]+$edges[1]);
			$x=$ax+$t*$dx; $z=$az+$t*$dz;
			// The sign faces arriving traffic even when the two branches depart at unequal angles.
			foreach([-self::FORK_CLEARANCE,0.,self::FORK_CLEARANCE] as $across)
				if(Edits::onRoad($x-$tz*$across,$z+$tx*$across,$roads)) continue 2;
			$approach['position']=[$x,$land->height($x,$z),$z];
			return ['kind'=>'fork']+$approach;
		}
		return null;
	}

	private static function append(?array &$ranges,float $from,float $to): void
	{
		if($to-$from<1e-6) return;
		$last=$ranges ? array_key_last($ranges) : null;
		if($last!==null && abs($ranges[$last][1]-$from)<.001) $ranges[$last][1]=$to;
		else $ranges[]=[$from,$to];
	}

	/** Clip sampled centerline stations to the named square. Most road chunks lie wholly inside or outside. */
	private static function intervals(array $road,float $cx,float $cz,float $half): \Generator
	{
		[$west,$north,$east,$south]=$road['bounds'];
		$x0=$cx-$half; $x1=$cx+$half; $z0=$cz-$half; $z1=$cz+$half;
		if($east<$x0 || $west>$x1 || $south<$z0 || $north>$z1) return [];
		$stations=$road['stations'];
		if($west>=$x0 && $east<=$x1 && $north>=$z0 && $south<=$z1)
			return [[0.,$stations[array_key_last($stations)]]];
		$ranges=[]; $samples=$road['samples']; $last=count($stations)-1;
		$i=$checks=0;
		while($i<$last) {
			[$px,,$pz]=$samples[$i];
			$before=$stations[$i];
			$margin=min($px-$x0,$x1-$px,$pz-$z0,$z1-$pz);
			// Road distance bounds displacement along either axis. Skip as far as the nearest
			// possible boundary crossing, even on a winding or non-monotone spline.
			$next=$i+1;
			if($next<$last && $stations[$next+1]-$before<abs($margin))
				$next=self::atOrBefore($stations,$before+abs($margin),$next);
			if($next>$i+1) {
				if($margin>0.) self::append($ranges,$before,$stations[$next]);
			} else {
				[$x,,$z]=$samples[$next];
				$start=0.; $end=1.;
				if(min($px,$x)<=$x1 && max($px,$x)>=$x0 && min($pz,$z)<=$z1 && max($pz,$z)>=$z0) {
					if($x!=$px) {
						$a=($x0-$px)/($x-$px); $b=($x1-$px)/($x-$px);
						$start=max($start,min($a,$b)); $end=min($end,max($a,$b));
					}
					if($z!=$pz) {
						$a=($z0-$pz)/($z-$pz); $b=($z1-$pz)/($z-$pz);
						$start=max($start,min($a,$b)); $end=min($end,max($a,$b));
					}
					$step=$stations[$next]-$before;
					self::append($ranges,$before+$start*$step,$before+$end*$step);
				}
			}
			$i=$next;
			if(++$checks%64===0) yield;
		}
		return $ranges;
	}

	/** Last sample at or before an arc distance, including the endpoint. */
	public static function atOrBefore(array $stations,float $distance,int $lo=0): int
	{
		$hi=count($stations)-1;
		while($lo<$hi) {
			$mid=($lo+$hi+1)>>1;
			if($stations[$mid]<=$distance) $lo=$mid; else $hi=$mid-1;
		}
		return $lo;
	}

	public static function pose(array $road,float $distance): array
	{
		$stations=$road['_road']['stations']; $samples=$road['_road']['samples'];
		$lo=min(count($stations)-2,self::atOrBefore($stations,$distance)); $hi=$lo+1;
		$t=max(0.,min(1.,($distance-$stations[$lo])/max(1e-9,$stations[$hi]-$stations[$lo])));
		$a=$samples[$lo]; $b=$samples[$hi];
		$p=[]; for($i=0;$i<5;$i++) $p[]=$a[$i]+$t*($b[$i]-$a[$i]);
		$norm=max(1e-9,hypot($p[3],$p[4]));
		return ['position'=>array_slice($p,0,3),'heading'=>[$p[3]/$norm,$p[4]/$norm],'width'=>$road['width']];
	}

	public static function legend(float $meters): array
	{
		$miles=$meters/self::MILE;
		$value=$miles<10. ? round($miles,1) : round($miles);
		return [(string)$value,$value==1. ? 'MILE' : 'MILES'];
	}
}
