<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\
{
	Landscape,Recipe,TerrainGrid
};

/** Build a roadless course from a connected tile layout. The guide is evidence of a drivable route, never pavement. */
final class OffroadRace
{
	public const WIDTH = 36.576, HEIGHT = 10.668;
	private const NEIGHBORS = [[1,0],[0,1],[-1,0],[0,-1],[1,1],[-1,1],[-1,-1],[1,-1]];
	public readonly Landscape $land;
	public readonly array $layout;
	private array $tiles = [], $walk = [], $centers = [], $nodes = [], $edges = [];
	private DriveRegion $region;
	private int $span, $step;
	public string $progress = 'Checking landscape connections';

	public function __construct(array $plan)
	{
		$cells = $plan['tiles'] ?? [];
		$this->span = $span = $plan['span'] ?? 2048;

		if(!is_array($cells) || !array_is_list($cells) || !$cells || count($cells) > TerrainGrid::MAX_TILES
			|| !in_array($span, [1024,2048,4096,8192,16384], true)
		)
		throw new \InvalidArgumentException('Choose one to seven landscape tiles and a valid tile size.');

		foreach($cells as $i => $c)
		{
			$x = $c['col'] ?? null;
			$z = $c['row'] ?? null;
			$preset = $c['preset'] ?? '';
			$seed = $c['seed'] ?? '';

			if(!is_int($x) || !is_int($z) || abs($x) > 32 || abs($z) > 32 || isset($this->tiles["$x,$z"]) || !in_array(
				$preset
				, Recipe::PRESETS
				, true
			)
				|| !is_string($seed) || strlen($seed) > 128 || !is_bool($c['flip'] ?? false)
			)
			throw new \InvalidArgumentException('Invalid landscape tile.');

			$this->tiles["$x,$z"] = $i;
			$clean[] = ['col' => $x,'row' => $z,'preset' => $preset,'seed' => $seed,'flip' => $c['flip'] ?? false];
			if(array_key_exists('waterLevel',$c)) $clean[$i]['waterLevel']=$c['waterLevel'];
			$forms[] = [
				'col' => $x
				, 'row' => $z
				, 'recipe' => self::tileRecipe($c,$span)
			];
		}

		$seen = [];
		$this->visit(0, $clean, $seen);

		if(count($seen) !== count($clean))
		throw new \InvalidArgumentException('Disconnected tiles: join the highlighted groups along a shared edge.');

		$loop = $plan['loop'] ?? true;
		$length = $plan['miles'] ?? 3;
		$spacing = $plan['spacing'] ?? .5;

		if(!is_bool($loop) || !is_numeric($length) || !is_numeric($spacing) || !is_finite((float)$length) || !is_finite(
			(float)$spacing
		)
			|| $length < .25 || $length > 60 || $spacing < .1 || $spacing > 10
		)
		throw new \InvalidArgumentException(
			'Choose a distance from 0.25 to 60 miles and gate spacing from 0.1 to 10 miles.'
		);

		$this->layout = [
			'tiles' => $clean
			, 'span' => $span
			, 'loop' => $loop
			, 'miles' => (float)$length
			, 'spacing' => (float)$spacing
		];

		$grid = ['span' => $span,'tiles' => $forms];
		$this->centers = TerrainGrid::origins($grid);
		$this->land = new Landscape(count($forms) === 1 ? $forms[0]['recipe'] : ['grid' => $grid]);
		$this->step = min(192, max(32, intdiv($span, 32)));
		$this->region = new DriveRegion($this->land, $this->land->recipe()['waterLevel'], ['x' => 0.,'z' => 0.,'y' => 0.]);
	}

	/** Both the tile thumbnail and the assembled grid use this exact landform. */
	public static function tileRecipe(array $tile,int $span): array
	{
		$recipe=['seed'=>$tile['seed'],'worldSize'=>$span,'flipNorthSouth'=>$tile['flip'] ?? false]
			+Recipe::showcase($tile['preset']);
		if(array_key_exists('waterLevel',$tile)) {
			$sea=$tile['waterLevel'];
			if((!is_float($sea) && !is_int($sea)) || !is_finite((float)$sea) || abs($sea)>10000.)
				throw new \InvalidArgumentException('Tile sea level is outside the landscape range.');
			$recipe['waterLevel']=(float)$sea;
		}
		return $recipe;
	}

	private function visit(int $i, array &$cells, array &$seen): void
	{
		$seen[$i] = true;
		$this->walk[] = $i;

		foreach(array_slice(self::NEIGHBORS, 0, 4) as [$dx,$dz])
		{
			$x = $cells[$i]['col'] + $dx;
			$z = $cells[$i]['row'] + $dz;
			$next = $this->tiles["$x,$z"] ?? null;

			if($next === null || isset($seen[$next])) continue;

			$this->visit($next, $cells, $seen);
			$this->walk[] = $i;
		}
	}

	public function cell(float $x, float $z): ?int
	{
		[$cx,$cz] = $this->centers[0];
		$base = $this->layout['tiles'][0];
		$a = $base['col'] + (int)floor(($x - $cx) / $this->span + .5);
		$b = $base['row'] + (int)floor(($z - $cz) / $this->span + .5);

		return $this->tiles["$a,$b"] ?? null;
	}

	private function node(int $a, int $b): ?array
	{
		$key = "$a,$b";

		if(array_key_exists($key, $this->nodes)) return $this->nodes[$key];

		$x = $a * $this->step;
		$z = $b * $this->step;
		$limit = $this->land->recipe()['worldSize'] / 2 - 24.;

		if(max(abs($x), abs($z)) > $limit || $this->cell($x, $z) === null) return $this->nodes[$key] = null;

		$s = $this->land->sample($x, $z);

		return $this->nodes[$key] = $s['height'] > $this->land->recipe()['waterLevel'] + .5 && $s['normal'][1] > .93
			? [$x,$z,$s['height']]
			: null;
	}

	/** Dry stations near the requested point, ordered by distance; try alternatives if a ridge cuts the leg. */
	private function stations(int $tile, float $x, float $z): \Generator
	{
		$ax = (int)round($x / $this->step);
		$az = (int)round($z / $this->step);
		$bound = (int)ceil($this->span / $this->step);

		for($r = 0; $r <= $bound; $r++)
		{
			// Walk the perimeter only. Yield even when an entire row is submerged.
			for($side = 0; $side < ($r ? 4 : 1); $side++)
			for($n = 0; $n < max(1, 2 * $r); $n++)
			{
				[$dx,$dz] = match($side) {0 => [-$r + $n,-$r],1 => [$r,-$r + $n],2 => [$r - $n,$r],3 => [-$r,$r - $n]};
				$a = $ax + $dx;
				$b = $az + $dz;

				if(($n % 8) === 0) yield null;

				if($this->cell($a * $this->step, $b * $this->step) === $tile && $this->node($a, $b) !== null) yield "$a,$b";
			}
		}
	}

	/** Keep the posts and approaches on dry ground before committing a station. */
	private function gateSite(array $point): bool
	{
		[$x,$z,$height] = $point;
		$radius = self::WIDTH / 2;

		foreach(self::NEIGHBORS as [$dx,$dz])
		{
			$d = $radius / hypot($dx, $dz);
			$h = $this->land->height($x + $d * $dx, $z + $d * $dz);

			if($h <= $this->land->recipe()['waterLevel'] + .3 || abs($h - $height) > .38 * $radius) return false;
		}

		return true;
	}

	private function path(string $from, string $to): \Generator
	{
		[$gx,$gz] = array_map('intval', explode(',', $to));
		$end = $this->node($gx, $gz);

		// Verify only the proposed route at tire resolution. Reject bad links and search around them.
		while(true)
		{
			$q = new \SplPriorityQueue;
			$q->insert($from, 0.);
			$cost = [$from => 0.];
			$parent = [];
			$closed = [];

			while(!$q->isEmpty())
			{
				$key = $q->extract();

				if(isset($closed[$key])) continue;

				if($key === $to) break;

				$closed[$key] = true;
				[$a,$b] = array_map('intval', explode(',', $key));
				$p = $this->nodes[$key];

				foreach(self::NEIGHBORS as [$dx,$dz])
				{
					$c = $a + $dx;
					$d = $b + $dz;
					$id = "$c,$d";
					$edge = strcmp($key, $id) < 0?"$key:$id":"$id:$key";

					if(isset($closed[$id]) || ($this->edges[$edge] ?? null) === false || ($n = $this->node($c, $d)) === null)
					continue;

					if($dx && $dz && ($this->cell($a * $this->step, $d * $this->step) === null || $this->cell(
						$c * $this->step
						, $b * $this->step
					) === null
					))
					continue;

					$dist = hypot($dx, $dz) * $this->step;

					if(abs($n[2] - $p[2]) > .38 * $dist) continue;

					$g = $cost[$key] + $dist + 2. * abs($n[2] - $p[2]);

					if($g >= ($cost[$id] ?? INF)) continue;

					$cost[$id] = $g;
					$parent[$id] = $key;
					$q->insert($id, -$g - hypot($end[0] - $n[0], $end[1] - $n[1]));
				}

				yield;
			}

			if(!isset($parent[$to])) return null;

			$ids = [$to];

			while(end($ids) !== $from) $ids[] = $parent[end($ids)];
			$ids = array_reverse($ids);
			$valid = true;

			for($i = 1; $i < count($ids); $i++)
			{
				$a = $ids[$i - 1];
				$b = $ids[$i];
				$edge = strcmp($a, $b) < 0?"$a:$b":"$b:$a";

				if(!isset($this->edges[$edge]))
				$this->edges[$edge] = yield from $this->region->driveEdge($this->nodes[$a], $this->nodes[$b]);

				if(!$this->edges[$edge]) $valid = false;
			}

			if($valid) return array_map(fn($id) => $this->nodes[$id], $ids);
		}
	}

	public function build(?array $pins = null): \Generator
	{
		$loop = $this->layout['loop'];
		$walk = $this->walk;
		$goals = [];

		if(!$loop && count($walk) > 1)
		{
			$lastNew = 0;
			$seen = [];

			foreach($walk as $n => $t)
			if(!isset($seen[$t]))
			{
				$seen[$t] = true;
				$lastNew = $n;
			}

			$walk = array_slice($walk, 0, $lastNew + 1);
		}

		$per = max(
			count($walk) === 1?3:1
			, min(8, (int)ceil($this->layout['miles'] * 1609.344 / ($this->span * .85 * count($walk))))
		);

		$radius = min(
			$this->span * .32
			, max(2. * $this->step, $this->layout['miles'] * 1609.344 / (max(1, count($walk)) * 2 * M_PI))
		);

		$visits = [];

		foreach($walk as $j => $t)
		{
			// On a return visit use another part of the same valley.
			$v = $visits[$t] ?? 0;
			$visits[$t] = $v + 1;
			[$cx,$cz] = $this->centers[$t];

			for($k = 0; $k < $per; $k++)
			{
				$angle = 2 * M_PI * $k / $per + .72 + 2.4 * $v + $t * .9;
				$goals[] = [$t,$cx + $radius * cos($angle),$cz + $radius * sin($angle)];
			}
		}

		if($pins !== null)
		{
			if(!array_is_list($pins) || count($pins) < 2 || count($pins) > 34)
			throw new \InvalidArgumentException('Invalid checkpoint list.');

			$goals = [];

			foreach($pins as $pin)
			{
				if(!is_array($pin) || count($pin) !== 2 || !is_numeric($pin[0]) || !is_numeric($pin[1]) || ($t = $this
					->cell((float)$pin[0], (float)$pin[1])
				) === null
				)
				throw new \InvalidArgumentException('Checkpoint lies outside the occupied cells.');

				$goals[] = [$t,(float)$pin[0],(float)$pin[1]];
			}

			if(count(array_unique(array_column($goals, 0))) !== count($this->centers))
			throw new \InvalidArgumentException('Each landscape needs a checkpoint.');
		}

		$line = [];
		$required = [];
		$used = [];
		$first = $previous = null;
		$size = count($goals);

		if($loop) $goals[] = $goals[0];

		foreach($goals as $i => [$t,$x,$z])
		{
			$this->progress = 'Surveying leg ' . ($i + 1) . ' of ' . count($goals);
			yield;
			$joining = $loop && $i === $size;
			$found = false;
			$attempts = 0;

			foreach($joining ? [$first] : $this->stations($t, $x, $z) as $id)
			{
				if($id === null)
				{
					yield;
					continue;
				}

				if(!$joining && isset($used[$id])) continue;

				$p = $this->nodes[$id];

				if($pins !== null && hypot($p[0] - $x, $p[1] - $z) > $this->step * .72) break;

				if(!$joining && !$this->gateSite($p))
				{
					yield;
					continue;
				}

				if($previous === null)
				{
					$first = $id;
					$line[] = $p;
				}
				else
				{
					if($previous === $id) continue;

					$leg = yield from $this->path($previous, $id);

					if(!$leg)
					{
						if(++$attempts === 12) break;

						continue;
					}

					array_shift($leg);
					array_push($line, ...$leg);
				}

				$previous = $id;
				$used[$id] = true;
				$found = true;
				$required[count($line) - 1] = true;
				break;
			}

			if(!$found)
			throw new \RuntimeException(
				'No driveable passage to tile ' . ($t + 1) . ', leg ' . ($i + 1)
					. '. Move that checkpoint or change the tile seed.'
			);
		}

		$gates = [];
		$distance = 0.;
		$length = 0.;
		$last = count($line) - 1;
		$spacing = $this->layout['spacing'] * 1609.344;

		for($i = 0; $i <= $last; $i++)
		{
			[$x,$z] = $line[$i];

			if($i)
			{
				$d = hypot($x - $line[$i - 1][0], $z - $line[$i - 1][1]);
				$length += $d;
				$distance += $d;
			}

			if(!isset($required[$i]) && ($pins !== null || $distance < $spacing)) continue;

			if($loop && $i === $last) continue;

			if(!isset($required[$i]))
			{
				// Leave room for the next mandatory gate.
				$near = false;

				foreach(array_keys($required) as $j)
				if(hypot($line[$j][0] - $x, $line[$j][1] - $z) < .5 * $spacing)
				{
					$near = true;
					break;
				}

				if($near || !$this->gateSite($line[$i])) continue;
			}

			$gates[] = $i;
			$distance = 0.;
		}

		if(count($gates) > Course::MAX_CHECKPOINTS + 1)
		throw new \RuntimeException('Too many checkpoints. Increase gate spacing or shorten the race.');

		return [
			'layout' => $this->layout
			, 'line' => array_map(static fn($p) => [$p[0],$p[1]], $line)
			, 'gates' => $gates
			, 'length' => $length
		];
	}
}
