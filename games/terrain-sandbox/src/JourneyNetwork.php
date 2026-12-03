<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\{JoinedTerrain,Landscape,Recipe};

/** Named landscape squares with up to two onward roads. Only the current junction needs terrain assets. */
final class JourneyNetwork
{
	public readonly array $nodes, $parents, $order;
	public readonly string $start;
	/** Start and finish square indices in each stage's local terrain window. */
	public readonly array $endpoints;

	public function __construct(public readonly string $plan)
	{
		$nodes=[];
		// A quoted seed is a JSON string so spaces, commas, quotes and arrows can belong to a seed.
		$quoted='"(?:[^"\\\\\r\n]++|\\\\.)*"';
		$row='/^\s*(?<id>[A-Za-z][\w-]*)\s+(?<preset>[\w-]+)(?:\s+seed=(?<seed>'.$quoted.'))?(?:\s+(?<flip>flip-ns))?'
			.'(?:\s*->\s*(?<left>[A-Za-z][\w-]*)(?:\s*,\s*(?<right>[A-Za-z][\w-]*))?)?\s*$/D';
		// Skip complete strings when finding row breaks so Unicode in a seed stays literal.
		$lines=preg_split('/'.$quoted.'(*SKIP)(*F)|\R/u',trim($plan));
		if($lines===false) throw new \InvalidArgumentException('Route text must be valid UTF-8.');
		foreach($lines as $line) {
			if(trim($line)==='') continue;
			if(!preg_match($row,$line,$m,PREG_UNMATCHED_AS_NULL) || isset($nodes[$m['id']]) || !in_array($m['preset'],Recipe::PRESETS,true))
				throw new \InvalidArgumentException('Each row needs a unique square name, a landscape preset, an optional seed="…" and flip-ns, and up to two exits.');
			$node=['preset'=>$m['preset'],'exits'=>array_values(array_unique(array_filter([$m['left'],$m['right']])))];
			if($m['seed']!==null) {
				$seed=json_decode($m['seed'],true);
				if(!is_string($seed)) throw new \InvalidArgumentException('The landscape seed must be a quoted string with valid escapes.');
				$seed=JourneyRoad::seedOverride($seed);
				if($seed!==null) $node['seed']=$seed;
			}
			if($m['flip']!==null) $node['flipNorthSouth']=true;
			$nodes[$m['id']]=$node;
		}
		if(!$nodes || !$nodes[array_key_first($nodes)]['exits']) throw new \InvalidArgumentException('The first square needs an onward road.');
		$this->start=array_key_first($nodes);
		$incoming=array_fill_keys(array_keys($nodes),0);
		$parents=array_fill_keys(array_keys($nodes),[]);
		foreach($nodes as $id=>$node) foreach($node['exits'] as $child) {
			if(!isset($nodes[$child])) throw new \InvalidArgumentException("Unknown destination square $child.");
			$incoming[$child]++;
			$parents[$child][]=$id;
		}
		$order=[$this->start];
		for($i=0;$i<count($order);$i++) foreach($nodes[$order[$i]]['exits'] as $child)
			if(--$incoming[$child]===0) $order[]=$child;
		if(count($order)!==count($nodes) || $incoming[$this->start]!==0)
			throw new \InvalidArgumentException('Every square must be reachable from the first one, with exits leading onward.');
		$this->nodes=$nodes;
		$this->parents=$parents;
		$this->order=$order;
		foreach($nodes as $id=>$node) {
			$finishes=$node['exits'] ? [] : [0];
			foreach($node['exits'] as $index=>$child)
				if(!$nodes[$child]['exits']) $finishes[]=$index+1;
			$endpoints[$id]=['start'=>$id===$this->start,'finishes'=>$finishes];
		}
		$this->endpoints=$endpoints;
	}

	public function recipe(string $id,int $span): array
	{
		$n=$this->nodes[$id];
		if(!$n['exits']) {
			$recipe=['preset'=>$n['preset'],'worldSize'=>$span,'surround'=>'natural']+Session::preset($n['preset']);
		} else {
			$destinations=array_map(fn($child)=>$this->nodes[$child]['preset'],$n['exits']);
			$recipe=JourneyRoad::recipe($n['preset'],$destinations,$span);
			foreach($n['exits'] as $i=>$child) {
				if(!empty($this->nodes[$child]['flipNorthSouth'])) $recipe['join']['destinations'][$i]['flipNorthSouth']=true;
				$default=$recipe['join']['destinations'][$i]['seed'].'/'.$child;
				$recipe['join']['destinations'][$i]['seed']=$this->nodes[$child]['seed'] ?? $default;
			}
		}
		if(!empty($n['flipNorthSouth'])) $recipe['flipNorthSouth']=true;
		$recipe['seed']=$n['seed'] ?? $recipe['seed'].'/'.$id;
		return $recipe;
	}

	/** The two ends of a split occupy separate squares in the eastern part of the window. */
	public function destination(string $id,array $pose,float $divide=0.): string
	{
		$exits=$this->nodes[$id]['exits'];
		return $exits[$pose['z']>$divide && count($exits)>1 ? 1 : 0];
	}

	public function translation(string $id,string $child,array $recipe): array
	{
		$exits=$this->nodes[$id]['exits'];
		$i=array_search($child,$exits,true);
		$origins=JoinedTerrain::origins($recipe['join']['span'],count($exits));
		return [$origins[0][0]-$origins[$i+1][0],$recipe['join']['destinations'][$i]['waterLevel']-$recipe['waterLevel'],-$origins[$i+1][1]];
	}

	/** Carry the actual incoming pavement through the handoff, including the player's road edits. */
	public static function arrival(Landscape $land,array $shift): array
	{
		[$dx,$dy,$dz]=$shift;
		$r=$land->recipe(); $half=$r['worldSize']/2;
		$edge=$half-1.; $end=null;
		$records=$land->roadRecords();
		foreach($records as $id=>$road) {
			$p=$road['points'][array_key_last($road['points'])];
			if($p[0] >= $edge && ($end===null || abs($p[2]+$dz)<abs($end[2]+$dz))) $end=$p;
		}
		$keep=[]; $at=$end;
		// Carry the highway across the whole named square, including its western entrance.
		while($at!==null && $at[0]>$half-$r['join']['span']) {
			$next=null;
			foreach($records as $id=>$road) {
				if($road['points'][array_key_last($road['points'])]!=$at) continue;
				$next=$road['points'][0];
				foreach($road['points'] as &$p) { $p[0]+=$dx; $p[1]+=$dy; $p[2]+=$dz; }
				unset($p);
				$keep[]=$road;
				unset($records[$id]);
				break;
			}
			$at=$next;
		}
		if(!$keep) throw new \RuntimeException('The onward road has no connected entrance.');
		return array_reverse($keep);
	}
}
