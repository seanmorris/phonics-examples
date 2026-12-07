<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\{Edits, JoinedTerrain, Landscape, Recipe, SurfaceLayers, TerrainAppearance};

/** Places each named landscape once in the route panel. Travel runs down the model, left exits go left. */
final class MenuJourney
{
	public readonly float $half, $middle;
	public readonly array $rows, $tiles;
	private readonly float $pitch;
	private array $fields = [];

	public function __construct(public readonly array $plan)
	{
		$rows = $tiles = [];
		$depth = [];
		foreach($plan['nodes'] as $id => $node) {
			$row = $depth[$id] ?? 0;
			$rows[$row][] = $id;
			foreach($node['exits'] as $child) $depth[$child] = max($depth[$child] ?? 0, $row + 1);
		}
		$this->pitch = $plan['span'] + JoinedTerrain::GAP;
		foreach($rows as $row => $ids) foreach($ids as $col => $id)
			$tiles[$id] = [($col - (count($ids)-1)/2) * $this->pitch, $row * $this->pitch];

		$this->rows = $rows;
		$this->tiles = $tiles;
		$this->middle = (count($rows)-1) * $this->pitch / 2;
		$this->half = (max(count($rows), ...array_map('count', $rows)) - 1) * $this->pitch / 2 + $plan['span']/2;
	}

	public static function picture(array $document, array $look, float $water): array
	{
		$current = $document['landscape']['recipe'];
		$span = (int)($current['join']['span'] ?? $current['worldSize']);
		$stages = [];
		if(isset($document['journeyNetwork']['plan'])) {
			$network = new JourneyNetwork($document['journeyNetwork']['plan']);
			$active = $document['journeyNetwork']['square'] ?? $network->start;
			foreach($network->order as $id) $stages[$id] = [$network->recipe($id,$span), $network->nodes[$id]['exits']];
		} else {
			$active = 'A';
			$exits = [];
			foreach($current['join']['destinations'] ?? [] as $i => $recipe) {
				$id = chr(66+$i);
				$exits[] = $id;
				$stages[$id] = [$recipe, []];
			}
			$stages = ['A'=>[$current,$exits]] + $stages;
		}
		$nodes = [];
		foreach($stages as $id => [$recipe,$exits]) {
			if($id === $active) $recipe = $current;
			unset($recipe['join']);
			$recipe['worldSize'] = $span;
			$style = $recipe['preset'];
			$appearance = TerrainAppearance::PRESET_DEFAULTS[$style] ?? [];
			$layers = SurfaceLayers::landscape($recipe,new TerrainAppearance($appearance));
			$nodes[$id] = ['recipe'=>$recipe, 'exits'=>$exits, 'water'=>$id === $active ? $water : $recipe['waterLevel'],
				'look'=>$id === $active ? $look : MenuLevels::look($style,['waterColor'=>Session::presetWaterColor($style)] + $appearance,
					['layers'=>$layers->layers,'fields'=>$layers->fields]),
				'roads'=>$document['journeyWindows'][$id]['roads'] ?? []];
		}
		$plan = ['nodes'=>$nodes,'span'=>$span];
		if(!$nodes[$active]['roads'] && !empty($document['landscape']['history'])) $plan['landscape'] = [$active,$document['landscape']];
		return ['journey'=>$plan];
	}

	/** The nearest tile owns its ground, with a narrow gap showing where a road bridges two tiles. */
	public function site(float $x, float $z): array
	{
		$row = max(0,min(count($this->rows)-1,(int)round($z/$this->pitch)));
		$ids = $this->rows[$row];
		$col = max(0,min(count($ids)-1,(int)round($x/$this->pitch + (count($ids)-1)/2)));
		$id = $ids[$col];
		[$side,$along] = $this->tiles[$id];
		return [$id,$z-$along,$x-$side];
	}

	public function contains(float $x, float $z): bool
	{
		[, $u, $v] = $this->site($x,$z);
		return max(abs($u),abs($v)) <= $this->plan['span']/2;
	}

	public function height(float $x, float $z): float
	{
		[$id,$u,$v] = $this->site($x,$z);
		$node = $this->plan['nodes'][$id];
		$field = $this->fields[$id] ??= new Recipe($node['recipe']);
		$half = $this->plan['span']/2;
		return max(0., $field->height(max(-$half,min($half,$u)),max(-$half,min($half,$v))) - $node['water']);
	}

	/** Map a junction window into the diagram, also when a custom plan's rows have different widths. */
	private function project(string $id, float $travel, float $side): array
	{
		[$x,$z] = $this->tiles[$id];
		$exits = $this->plan['nodes'][$id]['exits'];
		if(!$exits) return [$x+$side,$z+$travel];
		$half = $this->plan['span']/2;
		$t = max(0.,min(1.,($travel-$half)/JoinedTerrain::GAP));
		$left = $this->tiles[$exits[0]];
		$right = $this->tiles[end($exits)];
		$split = count($exits) === 2;
		$f = $split ? max(0.,min(1.,.5+$side/$this->pitch)) : 0.;
		$dx = $left[0]*(1-$f)+$right[0]*$f - $x - ($split ? ($f-.5)*$this->pitch : 0.);
		$dz = $left[1]*(1-$f)+$right[1]*$f - $z - $this->pitch;
		return [$x+$side+$t*$dx,$z+$travel+$t*$dz];
	}

	/** Keep the part outside each child's square. A highway can enter from the side after passing its west edge. */
	private static function outside(array $a, array $b, array $squares): array
	{
		$intervals = [];
		foreach($squares as [$west,$east,$north,$south]) {
			$lo=0.; $hi=1.;
			foreach([[$a[0],$b[0],$west,$east],[$a[1],$b[1],$north,$south]] as [$p,$q,$min,$max]) {
				if(max($p,$q)<$min || min($p,$q)>$max) continue 2;
				if($p===$q) continue;
				$t0=($min-$p)/($q-$p); $t1=($max-$p)/($q-$p);
				$lo=max($lo,min($t0,$t1)); $hi=min($hi,max($t0,$t1));
			}
			if($hi>$lo) $intervals[]=[$lo,$hi];
		}
		sort($intervals);
		$kept=[]; $from=0.;
		foreach($intervals as [$lo,$hi]) {
			if($from<$lo) $kept[]=[$from,$lo];
			$from=max($from,$hi);
		}
		if($from<1.) $kept[]=[$from,1.];
		return $kept;
	}

	/** Subdivide longer Bézier spans in proportion to their length on the menu model. */
	private static function samples(array $road, float $origin, float $step): \Generator
	{
		$points = $road['points'];
		$handles = $road['handles'] ?? [];
		$a = $points[0];
		$left = Edits::roadHandles($points,$handles,0);
		yield [$a[0]-$origin,$a[2]];
		for($i=1;$i<count($points);$i++) {
			$b = $points[$i];
			$right = Edits::roadHandles($points,$handles,$i);
			$bx=$a[0]+$left['out'][0]; $bz=$a[2]+$left['out'][2];
			$cx=$b[0]+$right['in'][0]; $cz=$b[2]+$right['in'][2];
			$length=hypot($bx-$a[0],$bz-$a[2])+hypot($cx-$bx,$cz-$bz)+hypot($b[0]-$cx,$b[2]-$cz);
			$steps=max(1,(int)ceil($length/$step));
			for($j=1;$j<=$steps;$j++) {
				$t=$j/$steps; $u=1.-$t;
				yield [$u**3*$a[0]+3*$u*$u*$t*$bx+3*$u*$t*$t*$cx+$t**3*$b[0]-$origin,
					$u**3*$a[2]+3*$u*$u*$t*$bz+3*$u*$t*$t*$cz+$t**3*$b[2]];
			}
			$a=$b; $left=$right;
		}
	}

	private function roadPieces(string $id,array $road,float $origin,float $step,array $squares): \Generator
	{
		$paths=[]; $path=[]; $previous=null; $last=null;
		foreach(self::samples($road,$origin,$step) as $i=>$point) {
			if($previous!==null) {
				$pieces=self::outside($previous,$point,$squares);
				if($path && (!$pieces || $pieces[0][0]>0.)) {
					if(end($path)!==$last) $path[]=$last;
					if(count($path)>1) $paths[]=$path;
					$path=[];
				}
				foreach($pieces as [$from,$to]) {
					$at = fn(float $f): array => $this->project($id,$previous[0]+$f*($point[0]-$previous[0]),
						$previous[1]+$f*($point[1]-$previous[1]));
					if(!$path) $path[]=$at($from);
					$last=$at($to);
					$prior=end($path);
					if(hypot($last[0]-$prior[0],$last[1]-$prior[1]) >= $step*.6 || $to<1.) $path[]=$last;
					if($to<1.) { if(count($path)>1) $paths[]=$path; $path=[]; }
				}
			}
			$previous=$point;
			if(($i&31)===0) yield;
		}
		if($path && end($path)!==$last) $path[]=$last;
		if(count($path)>1) $paths[]=$path;
		return $paths;
	}

	/** Sample the saved Bézier roads. Emit open strips, cutting a parent at the next window's entrance. */
	public function roads(): \Generator
	{
		$paths = [];
		$span = $this->plan['span'];
		// The tolerance scales with the model, so bends survive without drawing subpixel knots.
		$step = max($span/120., $this->half/220.);
		foreach($this->plan['nodes'] as $id => $node) {
			$records = $node['roads'];
			if(($this->plan['landscape'][0] ?? null) === $id) {
				$land = Landscape::load(json_encode($this->plan['landscape'][1],JSON_THROW_ON_ERROR));
				try { $records = $land->roadRecords(); } finally { $land->close(); }
			}
			$origin = 0.;
			$squares = [];
			if($node['exits']) {
				$sites=JoinedTerrain::origins($span,count($node['exits']));
				$origin=$sites[0][0];
				foreach($node['exits'] as $index=>$child) if($this->plan['nodes'][$child]['roads']) {
					[$u,$v]=$sites[$index+1];
					$squares[]=[$u-$origin-$span/2,$u-$origin+$span/2,$v-$span/2,$v+$span/2];
				}
			}
			foreach($records as $record) {
				$road = is_string($record) ? JourneyHighways::unpackRoad(base64_decode($record,true)) : $record;
				array_push($paths,...(yield from $this->roadPieces($id,$road,$origin,$step,$squares)));
			}
		}
		return $paths;
	}
}
