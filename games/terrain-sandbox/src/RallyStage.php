<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\{Edits,TerrainGrid};

/** Survey an open road through the author's ordered map pins, then grade it as one continuous stage. */
final class RallyStage
{
	public const WIDTH = 18.;
	private array $tiles, $centers;
	private int $span;

	public function __construct(private OffroadRace $grid)
	{
		$this->tiles=$grid->layout['tiles'];
		$this->span=$grid->layout['span'];
		$this->centers=TerrainGrid::origins($grid->layout);
	}

	/** Pins use editor tile coordinates so changing tile size preserves the layout. */
	public function points(array $pins): array
	{
		if(!array_is_list($pins) || count($pins)<2 || count($pins)>34)
			throw new \InvalidArgumentException('Place a start and finish, with up to 32 route points.');
		$points=[];
		[$ox,$oz]=$this->centers[0];
		foreach($pins as $pin) {
			if(!is_array($pin) || !array_is_list($pin) || count($pin)!==2)
				throw new \InvalidArgumentException('Invalid rally route point.');
			foreach($pin as $v)
				if((!is_int($v) && !is_float($v)) || !is_finite((float)$v) || abs($v)>33)
					throw new \InvalidArgumentException('Invalid rally route coordinate.');
			$x=$ox+($pin[0]-$this->tiles[0]['col'])*$this->span;
			$z=$oz+($pin[1]-$this->tiles[0]['row'])*$this->span;
			$cell=$this->grid->cell($x,$z);
			if($cell===null) throw new \InvalidArgumentException('Place every route point on a landscape tile.');
			$points[]=[$x,$z,$cell];
		}
		$last=$points[array_key_last($points)];
		if(hypot($last[0]-$points[0][0],$last[1]-$points[0][1])<40.)
			throw new \InvalidArgumentException('Place the finish at least 132 feet from the start.');
		return $points;
	}

	/** Find edge-connected tiles between two pins. A leg can go around a hole in a sparse layout. */
	private function passage(int $from, int $to): array
	{
		$queue=[$from];
		$parent=[$from=>null];
		for($i=0;$i<count($queue);$i++) {
			$id=$queue[$i];
			if($id===$to) break;
			foreach($this->tiles as $j=>$tile) {
				if(array_key_exists($j,$parent)) continue;
				if(abs($tile['col']-$this->tiles[$id]['col'])+abs($tile['row']-$this->tiles[$id]['row'])!==1) continue;
				$queue[]=$j;
				$parent[$j]=$id;
			}
		}
		$path=[];
		for($id=$to;$id!==null;$id=$parent[$id]) $path[]=$id;
		return array_reverse($path);
	}

	private function corridor(array $from, array $to): array
	{
		[$ax,$az]=$this->centers[$from[2]];
		[$bx,$bz]=$this->centers[$to[2]];
		$half=$this->span/2;
		return [min($ax,$bx)-$half,min($az,$bz)-$half,max($ax,$bx)+$half,max($az,$bz)+$half];
	}

	public function build(array $pins): \Generator
	{
		$anchors=$this->points($pins);
		$land=$this->grid->land;
		$survey=new JourneySurvey($land);
		$from=$anchors[0];
		$path=[array_slice($from,0,2)];
		foreach(array_slice($anchors,1) as $i=>$to) {
			$this->grid->progress='Surveying rally leg '.($i+1).' of '.(count($anchors)-1).'…';
			$destinations=[];
			foreach(array_slice($this->passage($from[2],$to[2]),1,-1) as $tile)
				$destinations[]=[...$this->centers[$tile],$tile];
			$destinations[]=$to;
			foreach($destinations as $next) {
				if(hypot($next[0]-$from[0],$next[1]-$from[1])<40.)
					throw new \InvalidArgumentException('Leave at least 132 feet between route points.');
				$leg=yield from $survey->rallyLeg(array_slice($from,0,2),array_slice($next,0,2),$this->corridor($from,$next));
				array_push($path,...array_slice($leg,1));
				$from=$next;
			}
		}

		// Continue the pavement behind the grid and beyond the finish. Both gates are inside the graded road.
		$last=array_key_last($path);
		$extensions=[];
		foreach([[0,1],[$last,$last-1]] as [$i,$j]) {
			[$x,$z]=$path[$i];
			$dx=$x-$path[$j][0]; $dz=$z-$path[$j][1];
			$n=hypot($dx,$dz);
			$extra=[$x+60.*$dx/$n,$z+60.*$dz/$n];
			if($this->grid->cell(...$extra)===null)
				throw new \InvalidArgumentException('Move the start or finish inward to leave room for the grid and runout.');
			$extensions[]=$extra;
		}
		array_unshift($path,$extensions[0]);
		$path[]=$extensions[1];
		$this->grid->progress='Grading the rally road…';
		$floor=$land->recipe()['waterLevel']+2.;
		$heights=[];
		foreach($path as [$x,$z]) {
			$heights[]=max($floor,$land->height($x,$z));
			yield;
		}
		$heights=JourneyRoad::landingProfile($path,$heights);
		$points=[];
		foreach($path as $i=>[$x,$z]) $points[]=[$x,$heights[$i],$z];
		$handles=[];
		foreach($points as $i=>$_) $handles[]=Edits::roadHandles($points,[],$i);
		// Cut one fitted spline into editable road records, preserving tangents at the shared knots.
		for($i=0;$i<count($points)-1;$i+=96) {
			yield from $land->queueSteps(['type'=>'road','material'=>'road','points'=>array_slice($points,$i,97),
				'handles'=>array_slice($handles,$i,97),'width'=>self::WIDTH,'shoulder'=>8.,'crown'=>0.,'stationSpacing'=>4.]);
		}
		$land->commit();

		// Read the same curve the tires drive on. Keep the authored start and finish as exact samples.
		$line=[];
		$roads=$land->roads();
		$started=false;
		$lastSamples=$roads[array_key_last($roads)]['_road']['samples'];
		// Search backwards for the final visit, even when an earlier leg crosses the finish.
		for($end=count($lastSamples)-1;$end>=0;$end--) {
			if(hypot($lastSamples[$end][0]-$from[0],$lastSamples[$end][2]-$from[1])<.01) break;
		}
		if($end<0) throw new \RuntimeException('Cannot locate the finish on the graded road.');
		foreach($roads as $r=>$road) {
			foreach($road['_road']['samples'] as $i=>[$x,,$z]) {
				if(!$started && hypot($x-$path[1][0],$z-$path[1][1])<.01) $started=true;
				if(!$started) continue;
				$finish=$r===array_key_last($roads) && $i===$end;
				if($this->grid->cell($x,$z)===null)
					throw new \InvalidArgumentException('A curve leaves the tile layout. Move a route point inside the bend.');
				$prev=$line ? $line[array_key_last($line)] : null;
				if($prev && !$finish && hypot($x-$prev[0],$z-$prev[1])<12.) continue;
				$line[]=[$x,$z];
				if($finish) break 2;
				yield;
			}
		}
		if(count($line)<3) throw new \RuntimeException('The rally needs a distinct start and finish.');
		$distances=[0.];
		$length=0.;
		for($i=1;$i<count($line);$i++) {
			$length+=hypot($line[$i][0]-$line[$i-1][0],$line[$i][1]-$line[$i-1][1]);
			$distances[]=$length;
		}
		$legs=max(1,(int)round($length/($this->grid->layout['spacing']*1609.344)));
		if($legs>Course::MAX_CHECKPOINTS+1) throw new \InvalidArgumentException('Increase split spacing for this stage length.');
		$gates=[0];
		$i=1;
		for($k=1;$k<$legs;$k++) {
			while($distances[$i]<$length*$k/$legs) $i++;
			$gates[]=$i;
		}
		$gates[]=array_key_last($line);
		return ['format'=>'phonics-rally','layout'=>$this->grid->layout,'line'=>$line,'gates'=>$gates,'pins'=>$pins];
	}
}
