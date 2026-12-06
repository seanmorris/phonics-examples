<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\EditIndex;
use TerrainPhonics\Landscape;

/** Connected ground around one depot, discovered on demand and retained between deliveries. */
final class DriveRegion
{
	private const GRADE = .38;
	private const COARSE_STEP = 64., FINE_STEP = 2.;
	private const NEIGHBORS = [[-1,0],[1,0],[0,-1],[0,1]];
	private float $cell, $limit, $baseX, $baseZ;
	private int $radius, $side, $origin;
	private array $nodes = [], $edges = [], $connected = [];
	private array $disconnected = [];
	// Every verified node is queued once. The cursor separates expanded nodes from the depot frontier.
	private array $depotQueue = [];
	private int $expanded = 0, $candidateWork = 0;
	private array $nearbyWalks = [];
	private bool $level, $flatBase;
	private float $dryRelief;
	private EditIndex $edits;

	public static function cellSize(array $recipe, float $cap): float
	{
		$limit = $recipe['worldSize']/2-6;
		$spacing = $recipe['spacing'];
		return max(1.,round(min($cap,max(4.,$limit/12))/$spacing))*$spacing;
	}

	public function __construct(private Landscape $land, private float $water, private array $start, float $maxCell = 192.)
	{
		$recipe = $land->recipe();
		$this->limit = $recipe['worldSize']/2-6;
		$spacing = $recipe['spacing'];
		$this->cell = self::cellSize($recipe,$maxCell);
		$this->baseX = round($start['x']/$spacing)*$spacing;
		$this->baseZ = round($start['z']/$spacing)*$spacing;
		$this->radius = (int)ceil(min(1.4*DeliveryRun::MAX_LEG,2*$this->limit)/$this->cell)+1;
		$this->side = 2*$this->radius+1;
		$this->origin = $this->radius*($this->side+1);
		$this->nodes[$this->origin] = [$start['x'],$start['z'],$start['y']];
		$this->connected[$this->origin] = $this->origin;
		$this->depotQueue[] = $this->origin;
		$this->edits = $land->heightEditIndex();
		$bounds = $land->bounds();
		$this->dryRelief = $bounds['minY'] > $water+.12 ? $bounds['maxY']-$bounds['minY'] : INF;
		$this->flatBase = !isset($recipe['join']) && !isset($recipe['grid']) && $recipe['heightScale'] == 0 && ($recipe['detailAmplitude'] == 0 || $recipe['detailOctaves'] === 0);
		$this->level = $this->flatBase && $this->edits->isEmpty();
	}

	public function isLevel(): bool { return $this->level; }

	/** On sculpted flat maps, test the depot exits before tracing long sight lines across an island or moat. */
	public function hasDestinations(): \Generator
	{
		if($this->flatBase && !$this->level && $this->expanded === 0) yield from $this->expandDepot();
		return !$this->exhausted() || count($this->depotQueue)>1;
	}

	public function nearest(float $x, float $z, bool $reachableOnly = false): ?int
	{
		$col = (int)round(($x-$this->baseX)/$this->cell);
		$row = (int)round(($z-$this->baseZ)/$this->cell);
		if(max(abs($col),abs($row)) > $this->radius) return null;
		$id = $this->origin+$row*$this->side+$col;
		if($reachableOnly && $this->exhausted() && !isset($this->connected[$id])) return null;
		return $this->point($id) === null ? null : $id;
	}

	/** Coordinates are the exact pickup and edge endpoints, including a depot between lattice sites. */
	public function point(int $id): ?array
	{
		if(array_key_exists($id,$this->nodes)) return $this->nodes[$id];
		$x = $this->baseX+($id%$this->side-$this->radius)*$this->cell;
		$z = $this->baseZ+(intdiv($id,$this->side)-$this->radius)*$this->cell;
		return $this->nodes[$id] = max(abs($x),abs($z)) > $this->limit ? null : [$x,$z,$this->land->height($x,$z)];
	}

	/** A terrain edit can split the car from its depot. Check the actual start of each new search as well. */
	public function containsPosition(float $x, float $z): \Generator
	{
		if($x === $this->start['x'] && $z === $this->start['z']) return true;
		if(max(abs($x),abs($z)) > $this->limit) return false;
		$id = $this->nearest($x,$z);
		if($id === null || !(yield from $this->connect($id))) return false;
		$node = $this->point($id);
		if($this->level || ($x === $node[0] && $z === $node[1])) return true;
		return yield from $this->driveEdge($node,[$x,$z,$this->land->height($x,$z)]);
	}

	/** Yield verified waypoints in driving order, with null yields for intermediate search work. */
	public function drivingPath(array $start, array $end, bool $knownOnly, ?\Closure $needsGround=null, ?\Closure $routeFound=null): \Generator
	{
		if($this->level) {
			$points=[];
			foreach([$start,$end] as $p) {
				$x=$p['x']; $z=$p['z']; $height=$this->land->height($x,$z);
				if(max(abs($x),abs($z))>$this->limit || $height<=$this->water+.12) return null;
				$points[]=[$x,$z,$height];
			}
			// The dry, level world is convex. A detour via the depot lattice would add false turns.
			$routeFound?->__invoke($points);
			yield from $points;
			return $points;
		}
		$a = $this->nearest($start['x'],$start['z']); $b = $this->nearest($end['x'],$end['z']);
		if($a === null || $b === null || ($knownOnly && !isset($this->connected[$a],$this->connected[$b]))) return null;
		foreach([$start,$end] as $p)
			if(!(yield from $this->containsPosition($p['x'],$p['z']))) return null;

		$parents = [$a=>true];
		while($a !== $this->origin) { $a = $this->connected[$a]; $parents[$a] = true; }
		$tail = [];
		while(!isset($parents[$b])) { $tail[] = $b; $b = $this->connected[$b]; }
		$points = [[$start['x'],$start['z'],$this->land->height($start['x'],$start['z'])]];
		foreach($parents as $id=>$_) {
			$points[] = $this->point($id);
			if($id === $b) break;
		}
		foreach(array_reverse($tail) as $id) $points[] = $this->point($id);
		$points[] = [$end['x'],$end['z'],$this->land->height($end['x'],$end['z'])];

		// Long runs of collinear, verified edges need no new terrain probes.
		$bends = [];
		foreach($points as $point) {
			$n=count($bends);
			if($n && $point===$bends[$n-1]) continue;
			if($n>=2) {
				[$ax,$az]=$bends[$n-2]; [$bx,$bz]=$bends[$n-1];
				$dx=$bx-$ax; $dz=$bz-$az; $nx=$point[0]-$bx; $nz=$point[1]-$bz;
				if($dx*$nz===$dz*$nx) {
					array_pop($bends);
					if($point===$bends[$n-2]) continue;
				}
			}
			$bends[]=$point;
		}
		$routeFound?->__invoke($bends);
		if(count($bends)<=2) {
			yield from $bends;
			return $bends;
		}
		$line=[$bends[0]];
		yield $bends[0];
		// A long verified valley can open onto the box halfway down one of its grid edges.
		// Keep intermediate departure points so a clear diagonal can bypass the last grid corner.
		$points=[$bends[0]];
		for($j=1;$j<count($bends);$j++) {
			[$x,$z]=$bends[$j-1]; [$bx,$bz]=$bends[$j];
			$pieces=(int)ceil(hypot($bx-$x,$bz-$z)/384.);
			for($k=1;$k<$pieces;$k++) {
				$px=$x+($bx-$x)*$k/$pieces; $pz=$z+($bz-$z)*$k/$pieces;
				$points[]=[$px,$pz,$this->land->height($px,$pz)];
				yield;
			}
			$points[]=$bends[$j];
		}
		$last=count($points)-1;
		$i=0;
		$tip=yield from $this->directLead($points[0],$points[$last],$needsGround);
		if($tip===$points[$last]) return [$points[0],$tip];
		if($tip!==$points[0]) {
			$line[]=$tip;
			$i=yield from $this->rejoin($tip,$points);
			$line[]=$points[$i];
			yield $points[$i];
		}
		for(;$i<$last;$i=$best) {
			$best=$i+1;
			// Try the exact scoring site first, regardless of grid distance. A wall or water
			// rejects it in the coarse pass before we spend time checking the tire tracks.
			$j=$i===0 ? min($last-1,$i+8) : $last; $work=0;
			while($j>$i+1) {
				$probe=$this->shortcut($points[$i],$points[$j]);
				foreach($probe as $_) {
					yield;
					// The next grid edge is already verified. Use it when a distant
					// shortcut would otherwise consume the car's braking distance.
					if(++$work>=32 && $needsGround && $needsGround()) break 2;
				}
				if($probe->getReturn()) { $best=$j; break; }
				$j=min($j-1,$i+8);
			}
			if($points[$i]!==$points[$best]) {
				$line[]=$points[$best];
				yield $points[$best];
			}
		}
		return $line;
	}

	/** Check a plausible diagonal from both ends. Only publish contiguous, tire-tested ground from the car. */
	private function directLead(array $from, array $goal, ?\Closure $needsGround): \Generator
	{
		if(!(yield from $this->coarseEdge($from,$goal))) return $from;
		$dx=$goal[0]-$from[0]; $dz=$goal[1]-$from[1]; $length=hypot($dx,$dz);
		$near=0.; $far=$length;
		$tip=$from; $tail=$goal;
		while($near<$far) {
			if($near===0. || ($needsGround && $needsGround())) {
				$d=min($far,$near+72.);
				$next=$d===$far ? $tail : $this->along($from,$dx,$dz,$d/$length);
				if(!(yield from $this->driveEdge($tip,$next))) return $tip;
				yield $next;
				$near=$d; $tip=$next;
			}
			if($near===$far) break;
			// Spend more of the survey on the far side, where finding an obstacle
			// early can save the driver from following a long dead end.
			$d=max($near,$far-216.);
			$next=$d===$near ? $tip : $this->along($from,$dx,$dz,$d/$length);
			if(!(yield from $this->driveEdge($next,$tail))) return $tip;
			$far=$d; $tail=$next;
		}
		if($tip!==$goal) yield $goal;
		return $goal;
	}

	/** Reconnect a blocked lead to a nearby verified waypoint, or retrace it to its origin. */
	private function rejoin(array $tip, array $points): \Generator
	{
		$reach=hypot($points[0][0]-$tip[0],$points[0][1]-$tip[1])+$this->cell;
		$candidates=[];
		for($j=1;$j<count($points)-1;$j++) {
			$distance=hypot($points[$j][0]-$tip[0],$points[$j][1]-$tip[1]);
			if($distance<=$reach) $candidates[$j]=$distance;
		}
		asort($candidates,SORT_NUMERIC);
		foreach(array_slice($candidates,0,3,true) as $j=>$_)
			if(yield from $this->driveEdge($tip,$points[$j])) return $j;
		return 0;
	}

	private function along(array $from, float $dx, float $dz, float $fraction): array
	{
		$x=$from[0]+$fraction*$dx; $z=$from[1]+$fraction*$dz;
		return [$x,$z,$this->land->height($x,$z)];
	}

	private function shortcut(array $a, array $b): \Generator
	{
		return (yield from $this->coarseEdge($a,$b)) && (yield from $this->driveEdge($a,$b));
	}

	/** A coarse flood proposes a route. Check each new span before extending the depot component. */
	public function connect(int $goal, bool $quick = false): \Generator
	{
		if(isset($this->connected[$goal])) return true;
		if(isset($this->disconnected[$goal]) || $this->exhausted()) return false;
		if($this->level)
		{
			if($this->start['y'] <= $this->water+.12) return false;
			$this->connected[$goal] = $this->origin;
			$this->depotQueue[] = $goal;
			return true;
		}
		// A first pass lets other bearings compete before committing to repeated detours for this goal.
		$attempts = $quick ? 2 : 8;
		$limit = $quick ? 80 : 480;
		for($attempt=0; $attempt<$attempts; $attempt++)
		{
			$path = yield from $this->route($goal,$limit);
			if($path === null) return false;
			[$id,$next] = $path;
			while($id !== $goal)
			{
				$to = $next[$id];
				if(!(yield from $this->extend($id,$to))) break;
				$id = $to;
			}
			if($id === $goal) return true;
		}
		return false;
	}

	/** Verified cells can grow from either end of a candidate search. Exhaustion rules out all other cells. */
	private function exhausted(): bool { return $this->expanded === count($this->depotQueue); }

	/** Grow verified ground toward a distant candidate, so the reverse search can meet it around either end of a mesa. */
	public function approach(int $goal, int $budget): \Generator
	{
		if(isset($this->connected[$goal])) return true;
		$gx = $goal%$this->side; $gz = intdiv($goal,$this->side);
		$open = new \SplPriorityQueue;
		$queued = $this->connected;
		foreach($queued as $id=>$_) $open->insert($id,-hypot($id%$this->side-$gx,intdiv($id,$this->side)-$gz));
		while($budget-- > 0 && !$open->isEmpty()) {
			$id = $open->extract();
			$x = $id%$this->side; $z = intdiv($id,$this->side);
			foreach(self::NEIGHBORS as [$dx,$dz]) {
				$col = $x+$dx; $row = $z+$dz;
				if(min($col,$row)<0 || max($col,$row)>=$this->side) continue;
				$n = $row*$this->side+$col;
				if(isset($queued[$n])) continue;
				$key = $this->edgeKey($id,$n);
				if(!isset($this->edges[$key])) {
					$point = $this->point($n);
					$this->edges[$key] = $point !== null && (yield from $this->coarseEdge($this->point($id),$point));
				}
				if(!$this->edges[$key] || !(yield from $this->extend($id,$n))) continue;
				if($n === $goal) return true;
				$queued[$n] = true;
				$open->insert($n,-hypot($col-$gx,$row-$gz));
			}
			yield;
		}
		return false;
	}

	/** Verified bends beyond the confined walks can also supply a hidden box. */
	public function remainingPoints(): \Generator
	{
		foreach($this->nearbyWalks as $walk)
			if(count($walk['seen']) === count($this->depotQueue)) return;
		foreach($this->depotQueue as $i=>$id)
		{
			if(($i & 63) === 0) yield;
			if($id === $this->origin) continue;
			foreach($this->nearbyWalks as $walk) if(isset($walk['seen'][$id])) continue 2;
			yield $this->point($id);
		}
	}

	private function extend(int $from, int $to): \Generator
	{
		if(isset($this->connected[$to])) return true;
		$key = $this->edgeKey($from,$to);
		if(($this->edges[$key] ?? true) === false) return false;
		$b = $this->point($to);
		if($b === null || !(yield from $this->driveEdge($this->point($from),$b)))
		{
			$this->edges[$key] = false;
			return false;
		}
		$this->connected[$to] = $from;
		$this->depotQueue[] = $to;
		return true;
	}

	private function expandDepot(): \Generator
	{
		$id = $this->depotQueue[$this->expanded];
		$col = $id%$this->side; $row = intdiv($id,$this->side);
		foreach(self::NEIGHBORS as [$dx,$dz])
		{
			$x = $col+$dx; $z = $row+$dz;
			if(min($x,$z)<0 || max($x,$z)>=$this->side) continue;
			yield;
			yield from $this->extend($id,$z*$this->side+$x);
		}
		$this->expanded++;
	}

	/** Replay discovered sites from the new driver position, then resume the radius-limited walk where it last yielded. */
	public function nearby(float $radius): \Generator
	{
		$key = (string)$radius;
		$this->nearbyWalks[$key] ??= ['queue'=>[$this->origin], 'seen'=>[$this->origin=>true], 'head'=>0, 'direction'=>0];
		$walk = &$this->nearbyWalks[$key];
		for($i=1; $i<count($walk['queue']); $i++) yield $this->point($walk['queue'][$i]);
		while($walk['head'] < count($walk['queue']))
		{
			yield;
			$id = $walk['queue'][$walk['head']];
			[$dx,$dz] = self::NEIGHBORS[$walk['direction']];
			$x = $id%$this->side+$dx;
			$z = intdiv($id,$this->side)+$dz;
			$n = $z*$this->side+$x;
			$added = min($x,$z)>=0 && max($x,$z)<$this->side && !isset($walk['seen'][$n])
				&& hypot($x-$this->radius,$z-$this->radius)*$this->cell <= $radius
				&& (yield from $this->extend($id,$n));
			if(++$walk['direction'] === count(self::NEIGHBORS))
			{
				$walk['direction'] = 0;
				$walk['head']++;
			}
			if($added)
			{
				$walk['seen'][$n] = true;
				$walk['queue'][] = $n;
				yield $this->point($n);
			}
		}
	}

	private function edgeKey(int $a, int $b): int
	{
		return min($a,$b)*2+(int)(abs($a-$b)>1);
	}

	/** Search back toward the depot until the flood touches any previously verified cell. */
	private function route(int $goal, int $limit): \Generator
	{
		$queue = new \SplPriorityQueue;
		$queue->insert($goal,0.);
		$seen = [$goal=>true];
		$next = [];
		for($work=0; !$queue->isEmpty() && $work<$limit; $work++)
		{
			// Give the depot a turn even if successive mainland searches hit their work cap.
			if(++$this->candidateWork >= 64)
			{
				$this->candidateWork = 0;
				yield from $this->expandDepot();
				if(isset($this->connected[$goal])) return [$goal,[]];
				if($this->exhausted()) return null;
			}
			$id = $queue->extract();
			if(isset($this->connected[$id])) return [$id,$next];
			$col = $id%$this->side; $row = intdiv($id,$this->side);
			foreach(self::NEIGHBORS as [$dx,$dz])
			{
				$x = $col+$dx; $z = $row+$dz;
				if(min($x,$z)<0 || max($x,$z)>=$this->side) continue;
				$n = $z*$this->side+$x;
				if(isset($seen[$n])) continue;
				$key = $this->edgeKey($id,$n);
				if(!isset($this->edges[$key]))
				{
					yield;
					$end = $this->point($n);
					$this->edges[$key] = $end !== null && (yield from $this->coarseEdge($this->point($id),$end));
				}
				if(!$this->edges[$key]) continue;
				$seen[$n] = true;
				$next[$n] = $id;
				if(isset($this->connected[$n])) return [$n,$next];
				$queue->insert($n,-hypot($x-$this->radius,$z-$this->radius));
			}
			if(($work & 7) === 0) yield;
		}
		// Only a fully exhausted flood proves an island is separate. A work-limited search can retry.
		if($queue->isEmpty()) $this->disconnected += $seen;
		return null;
	}

	public function coarseEdge(array $a, array $b): \Generator
	{
		[$x,$z,$h] = $a;
		$dx = $b[0]-$x; $dz = $b[1]-$z;
		$length = hypot($dx,$dz);
		if(min($h,$b[2]) <= $this->water+.12 || abs($b[2]-$h) > self::GRADE*$length) return false;
		$n = max(1,(int)ceil($length/self::COARSE_STEP));
		$rise = self::GRADE*$length/$n;
		for($i=1; $i<$n; $i++)
		{
			yield;
			$y = $this->land->height($x+$i*$dx/$n,$z+$i*$dz/$n);
			if($y <= $this->water+.12 || abs($y-$h)>$rise) return false;
			$h = $y;
		}
		return abs($b[2]-$h) <= $rise;
	}

	/** Three ground heights across the car, one meter to either side of its center. */
	private function footprint(float $x, float $z, float $sideX, float $sideZ): array
	{
		return [$this->land->height($x-$sideX,$z-$sideZ),$this->land->height($x,$z),
			$this->land->height($x+$sideX,$z+$sideZ)];
	}

	private function supports(array $section): bool
	{
		[$left,$middle,$right] = $section;
		return min($section) > $this->water+.12 && abs($right-$left) <= 2*self::GRADE
			&& abs($middle-($left+$right)/2) <= .30;
	}

	private static function rise(array $a, array $b): float
	{
		return max(abs($a[0]-$b[0]),abs($a[1]-$b[1]),abs($a[2]-$b[2]));
	}

	/** Check both tire tracks and the center at driving resolution wherever relief could exceed a driving limit. */
	public function driveEdge(array $a, array $b): \Generator
	{
		$dx = $b[0]-$a[0]; $dz = $b[1]-$a[1]; $length = hypot($dx,$dz);
		if(min($a[2],$b[2]) <= $this->water+.12 || abs($b[2]-$a[2]) > self::GRADE*$length) return false;
		if($length == 0.) return true;
		$steps = (int)ceil($length/self::FINE_STEP);
		$limit = self::GRADE*$length/$steps;
		// The full height interval bounds every rise, side slope and center deviation in a dry swath.
		if($this->dryRelief <= min(.30,$limit)) return true;
		if($this->flatBase && !$this->edits->intersect([
			min($a[0],$b[0])-1,min($a[1],$b[1])-1,max($a[0],$b[0])+1,max($a[1],$b[1])+1,
		])) return true;
		$sideX = $dz/$length; $sideZ = -$dx/$length;
		$previous = $this->footprint($a[0],$a[1],$sideX,$sideZ);
		if(!$this->supports($previous)) return false;
		for($i=1; $i<=$steps; $i++)
		{
			// Keep every two-meter grade check. Four footprints fit in one scheduling slice.
			if(($i & 3) === 1) yield;
			$section = $this->footprint($a[0]+$dx*$i/$steps,$a[1]+$dz*$i/$steps,$sideX,$sideZ);
			if(!$this->supports($section) || self::rise($previous,$section)>$limit) return false;
			$previous = $section;
		}
		return true;
	}
}
