<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\JoinedTerrain;
use TerrainPhonics\Recipe;

/**
 * Builds the front menu's picture of a level: a square block of its landscape with its road drawn over it.
 *
 * Nothing is shipped for the picture. Every height is one sample of the landscape's own height function, taken
 * here while the menu is up. The work is done a few milliseconds at a time so the menu keeps moving, and the block
 * is handed over three times, each finer than the last and each reusing the samples before it: STAGES[0] samples a
 * side, ready almost at once, then STAGES[1], then the full GRID. In Chrome's PHP the three take about a tenth of a
 * second, half a second and two seconds of work.
 */
final class MenuRelief
{
	/**
	 * Samples across the finished block. Much finer than this, a canyon's flat tops start to speckle and the model
	 * loses its clean look.
	 */
	public const GRID = 181;
	/** Samples across each block in turn. One less than each divides one less than the next, so no sample is taken twice. */
	public const STAGES = [46, 91, self::GRID];
	/** Vertex tags the menu's relief shader reads: lit ground, then the road's dark edge and its cream middle. */
	private const GROUND = 0, EDGE = 10, ROAD = 11;
	private \Generator $work;
	private bool $finished = false;
	private ?MenuJourney $journey = null;

	/**
	 * @param array $picture What to draw, from MenuLevels::describe(): the journey plan, or the landscape's 'recipe', its 'water'
	 *        level in meters, the block's 'center' as world X and Z and its 'half' width in meters, the 'road' as a
	 *        closed centerline of world X and Z points or an empty list, and the 'look' that colors the ground.
	 */
	public function __construct(private readonly array $picture)
	{
		$this->work = $this->build();
	}

	/** Whether the full block has been handed over. */
	public function finished(): bool { return $this->finished; }

	/**
	 * Work for about this long.
	 * @return array{string, array}|null A block that has just been finished, coarse or full: its baked mesh, as
	 *         BakedMesh reads one, and its draw ranges counted in indices. Null while the next one is under way.
	 */
	public function advance(float $milliseconds): ?array
	{
		if($this->finished) return null;

		$deadline = hrtime(true) + (int)($milliseconds * 1e6);

		do
		{
			$mesh = $this->work->current();
			$this->work->next();

			if(!$this->work->valid()) $this->finished = true;

			if($mesh !== null) return $mesh;
		}
		while(!$this->finished && hrtime(true) < $deadline);

		return null;
	}

	/** Build the whole picture in one go, for tests and tools. */
	public function finish(): array
	{
		$last = null;

		while(!$this->finished) $last = $this->advance(1e6) ?? $last;

		return $last ?? throw new \RuntimeException('The relief was already taken.');
	}

	/** Sample each stage in turn and hand over its block. */
	private function build(): \Generator
	{
		if(isset($this->picture['journey'])) {
			$field = $this->journey = new MenuJourney($this->picture['journey']);
			[$cx,$cz,$half,$water] = [0.,$field->middle,$field->half,0.];
			$paths = yield from $field->roads();
		} else {
			$recipe = $this->picture['recipe'];
			$field = isset($recipe['join']) ? new JoinedTerrain($recipe) : new Recipe($recipe);
			[$cx,$cz] = $this->picture['center'];
			$half = (float)$this->picture['half'];
			$water = (float)$this->picture['water'];
			$paths = [$this->picture['road']];
		}
		// +Z is nearest the initial menu camera. Put the departure there and leave both forks handed as driven.
		$direction = $this->journey ? -1. : 1.;
		$n = self::GRID;
		$heights = array_fill(0, $n * $n, 0.);
		$count = 0;
		$taken = 0;

		foreach(self::STAGES as $samples)
		{
			$stride = intdiv($n - 1, $samples - 1);

			for($j = 0; $j < $n; $j += $stride) for($i = 0; $i < $n; $i += $stride)
			{
				// A sample the stage before took stands.
				if($taken && $i % $taken === 0 && $j % $taken === 0) continue;

				$heights[$j * $n + $i] = max($water, $field->height($cx + ($i / ($n - 1) * 2 - 1) * $half, $cz + $direction * ($j / ($n - 1) * 2 - 1) * $half));

				if((++$count & 15) === 0) yield null;
			}

			$taken = $stride;
			$stage = [];

			if($stride === 1) $stage = $heights;
			else for($j = 0; $j < $n; $j += $stride) for($i = 0; $i < $n; $i += $stride) $stage[] = $heights[$j * $n + $i];

			yield yield from $this->assemble($stage, $samples, $cx, $cz, $half, $direction, $paths);
		}
	}

	/**
	 * Turn a grid of heights into a block: the ground, sides down to a base, and the road over it when there is one.
	 * @param list<float> $heights Heights in meters, $n to a row, already raised to the water where it covers the land.
	 * @return \Generator Gives way between rows, and returns the baked mesh and its draw ranges.
	 */
	private function assemble(array $heights, int $n, float $cx, float $cz, float $half, float $direction, array $paths): \Generator
	{
		[$low, $high] = [min($heights), max($heights)];
		// A whole landscape is far wider than it is tall, so its relief is raised to read at the size of a menu panel.
		$raise = max(1., min(8., .2 * $half / max(1., $high - $low)));
		$scale = $raise / $half;
		$cell = 2 / ($n - 1);
		$top = max(.05, ($high - $low) * $scale);
		// Meters between samples, for the true slope of the ground, which the layers' colors go by.
		$spacing = $cell * $half;
		$vertices = [];
		$count = 0;
		$indices = [];

		for($j = 0; $j < $n; $j++)
		{
			$row = '';

			for($i = 0; $i < $n; $i++)
			{
				$meters = $heights[$j * $n + $i];
				$l = $heights[$j * $n + max(0, $i - 1)]; $r = $heights[$j * $n + min($n - 1, $i + 1)];
				$t = $heights[max(0, $j - 1) * $n + $i]; $b = $heights[min($n - 1, $j + 1) * $n + $i];
				$nx = ($l - $r) * $scale; $ny = 2 * $cell; $nz = ($t - $b) * $scale;
				$length = sqrt($nx * $nx + $ny * $ny + $nz * $nz);
				$y = ($meters - $low) * $scale;
				$gx = ($r - $l) / ($spacing * ($i === 0 || $i === $n - 1 ? 1 : 2)); $gz = ($b - $t) / ($spacing * ($j === 0 || $j === $n - 1 ? 1 : 2));
				$x = $cx + ($i * $cell - 1) * $half;
				$z = $cz + $direction * ($j * $cell - 1) * $half;
				$slope = 1 - 1 / sqrt(1 + $gx * $gx + $gz * $gz);
				if($this->journey) {
					$color = [0.,0.,0.];
					foreach($this->journey->materials($x,$z) as $id=>$weight) {
						$tile=$this->journey->plan['nodes'][$id];
						[$side,$along]=$this->journey->tiles[$id];
						$tint=$this->ground($tile,$y/$top,$ny/$length,$meters+$tile['water'],$slope,$z-$along,$x-$side);
						foreach($tint as $channel=>$value) $color[$channel]+=$weight*$value;
					}
				} else $color=$this->ground($this->picture,$y/$top,$ny/$length,$meters,$slope,$x,$z);
				$row .= pack('g3s3v2C6', $i * $cell - 1, $y, $j * $cell - 1, (int)round(32767 * $nx / $length), (int)round(32767 * $ny / $length),
					(int)round(32767 * $nz / $length), 0, 0, (int)round(255 * $color[0]), (int)round(255 * $color[1]), (int)round(255 * $color[2]), 255, 0, self::GROUND);
			}

			$vertices[] = $row;
			$count += $n;

			yield null;
		}

		$occupied = [];
		if($this->journey) {
			for($j=0;$j<$n-1;$j++) {
				for($i=0;$i<$n-1;$i++) $occupied[$j][$i]=$this->journey->contains(
					$cx+(($i+.5)*$cell-1)*$half, $cz+$direction*(($j+.5)*$cell-1)*$half);
				yield null;
			}
		}
		for($j = 0; $j < $n - 1; $j++)
		{
			for($i = 0; $i < $n - 1; $i++)
			{
				if($occupied && !$occupied[$j][$i]) continue;
				$a = $j * $n + $i;
				array_push($indices, $a, $a + $n, $a + 1, $a + 1, $a + $n, $a + $n + 1);
			}

			if(($j & 15) === 15) yield null;
		}

		$vertex = static function(array $position, array $normal, array $color, int $tag, float $along = 0., float $across = 0.) use (&$vertices, &$count): int
		{
			$vertices[] = pack('g3s3v2C6', $position[0], $position[1], $position[2], (int)round(32767 * $normal[0]), (int)round(32767 * $normal[1]),
				(int)round(32767 * $normal[2]), (int)round(65535 * max(0., min(1., $along))), (int)round(65535 * max(0., min(1., $across))),
				(int)round(255 * $color[0]), (int)round(255 * $color[1]), (int)round(255 * $color[2]), 255, 0, $tag);

			return $count++;
		};
		$at = static fn(int $i, int $j): array => [$i * $cell - 1, ($heights[$j * $n + $i] - $low) * $scale, $j * $cell - 1];
		// Sides down to a base, so the block reads as a model on a table.
		$wall = static function(array $points, array $normal) use ($vertex, &$indices): void
		{
			for($k = 0; $k < count($points) - 1; $k++)
			{
				[$a, $b] = [$points[$k], $points[$k + 1]];
				$first = $vertex($a, $normal, [.36, .20, .30], self::GROUND);
				$vertex($b, $normal, [.36, .20, .30], self::GROUND);
				$vertex([$a[0], -.07, $a[2]], $normal, [.10, .04, .14], self::GROUND);
				$vertex([$b[0], -.07, $b[2]], $normal, [.10, .04, .14], self::GROUND);
				array_push($indices, $first, $first + 2, $first + 1, $first + 1, $first + 2, $first + 3);
			}
		};
		if($occupied) {
			for($j=0;$j<$n-1;$j++) {
				foreach($occupied[$j] as $i=>$on) {
					if(!$on) continue;
					if(!($occupied[$j-1][$i] ?? false)) $wall([$at($i,$j),$at($i+1,$j)],[0.,0.,-1.]);
					if(!($occupied[$j+1][$i] ?? false)) $wall([$at($i,$j+1),$at($i+1,$j+1)],[0.,0.,1.]);
					if(!($occupied[$j][$i-1] ?? false)) $wall([$at($i,$j),$at($i,$j+1)],[-1.,0.,0.]);
					if(!($occupied[$j][$i+1] ?? false)) $wall([$at($i+1,$j),$at($i+1,$j+1)],[1.,0.,0.]);
				}
				yield null;
			}
		} else {
			$line = range(0, $n - 1);
			$wall(array_map(static fn(int $i): array => $at($i, 0), $line), [0., 0., -1.]);
			$wall(array_map(static fn(int $i): array => $at($i, $n - 1), $line), [0., 0., 1.]);
			$wall(array_map(static fn(int $j): array => $at(0, $j), $line), [-1., 0., 0.]);
			$wall(array_map(static fn(int $j): array => $at($n - 1, $j), $line), [1., 0., 0.]);
		}
		$ranges = ['terrain' => [0, count($indices)], 'top' => round(($high - $low) * $scale, 4)];
		$ground = static function(float $x, float $z) use ($heights, $n, $cell, $low, $scale): float
		{
			$fi = min($n - 1.001, max(0., ($x + 1) / $cell)); $fj = min($n - 1.001, max(0., ($z + 1) / $cell));
			$i = (int)$fi; $j = (int)$fj; $u = $fi - $i; $v = $fj - $j;

			return ($heights[$j * $n + $i] * (1 - $u) * (1 - $v) + $heights[$j * $n + $i + 1] * $u * (1 - $v)
				+ $heights[($j + 1) * $n + $i] * (1 - $u) * $v + $heights[($j + 1) * $n + $i + 1] * $u * $v - $low) * $scale;
		};
		$closed = $this->journey === null;
		if(!$closed) $ranges['journey'] = true;
		foreach([['edge',.030,.006,[.10,.05,.12],self::EDGE],['road',.018,.010,[.992,.925,.745],self::ROAD]] as [$key,$width,$lift,$color,$tag]) {
			if(!$closed) $width *= .65;
			$start = count($indices);
			foreach($paths as $road) {
				if(count($road) < ($closed ? 3 : 2)) continue;
				$path = array_map(static fn(array $p): array => [($p[0]-$cx)/$half, $direction*($p[1]-$cz)/$half], $road);
				$points = count($path);
				$stations = [];
				$length = 0.;

				foreach($path as $k => $p)
				{
					$stations[] = $length;
					$next = $path[$closed ? ($k + 1) % $points : min($points-1,$k+1)];
					$length += hypot($next[0] - $p[0], $next[1] - $p[1]);
				}

				$length = $length ?: 1.;
				// A ribbon over the ground along the centerline, far wider than the road so it shows at this scale.
				$base = $count;
				$segments = $closed ? $points : $points-1;
				for($k = 0; $k <= $segments; $k++) {
					$p = $path[$k % $points];
					$a = $path[$closed ? ($k-1+$points)%$points : max(0,$k-1)];
					$b = $path[$closed ? ($k+1)%$points : min($points-1,$k+1)];
					$d = hypot($b[0] - $a[0], $b[1] - $a[1]) ?: 1.;
					[$dx, $dz] = [($b[0] - $a[0]) / $d, ($b[1] - $a[1]) / $d];
					$along = !$closed ? 1. : ($k === $points ? 1. : $stations[$k] / $length);

					$middle = $ground($p[0], $p[1]);

					foreach([-1, 1] as $side)
					{
						[$x, $z] = [$p[0] - $dz * $side * $width, $p[1] + $dx * $side * $width];
						// The ribbon is far wider than the road. Its edges rise with gentle ground beside the road, but
						// not up a wall that stands there, which hides that part of it as it would the road.
						$vertex([$x, min(max($ground($x, $z), $middle), $middle + .02) + $lift, $z], [0., 1., 0.], $color, $tag, $along, ($side + 1) / 2);
					}

					if($k < $segments) array_push($indices, $base + $k * 2, $base + $k * 2 + 1, $base + $k * 2 + 2, $base + $k * 2 + 1, $base + $k * 2 + 3, $base + $k * 2 + 2);
				}

				yield null;
			}
			if(count($indices) > $start) $ranges[$key] = [$start,count($indices)-$start];
		}

		if($count > 65536) throw new \RuntimeException('The relief has too many vertices for 16-bit indices.');

		yield null;

		// A baked mesh: its counts and a one-pixel white atlas, the vertices, the indices, then the pixel.
		return [pack('V4', $count, count($indices), 1, 1) . implode('', $vertices) . pack('v*', ...$indices) . "\xff\xff\xff\xff", $ranges];
	}

	/**
	 * The ground's color at one sample.
	 * @param float $height Its height in the block, from 0 at the lowest sample to 1 at the highest.
	 * @param float $level How level the raised model is there, 1 being flat.
	 * @param float $meters Its true height in meters, raised to the water where water covers it.
	 * @param float $slope How steep the true ground is: 0 level, 1 a wall. One less the height of its unit normal.
	 * @param float $x World X of the sample, and $z its world Z, in meters.
	 * @return array{float,float,float} sRGB color, each channel 0 to 1.
	 */
	private function ground(array $tile, float $height, float $level, float $meters, float $slope, float $x, float $z): array
	{
		$look = $tile['look'];
		$mix = static fn(array $a, array $b, float $k): array => [$a[0] + ($b[0] - $a[0]) * $k, $a[1] + ($b[1] - $a[1]) * $k, $a[2] + ($b[2] - $a[2]) * $k];
		$ramp = static fn(float $from, float $over): float => max(0., min(1., ($level - $from) / $over));

		// Three landscapes keep the colors their pictures were first drawn with.
		if($look['style'] === 'canyon')
		{
			$band = .5 + .5 * sin($height * 46) * sin($height * 17 + 1.3);

			return $mix([.70 + .22 * $band, .30 + .17 * $band, .17 + .09 * $band], $height < .12 ? [.74, .58, .42] : [.50, .44, .27], $ramp(.9, .08));
		}

		if($look['style'] === 'limestone')
			return $mix([.78 - .25 * $height, .78 - .2 * $height, .70 - .25 * $height], $height < .06 ? [.46, .64, .28] : [.28, .46, .24], $ramp(.78, .14));

		if($look['style'] === 'rolling-prairie') return $mix([.50, .47, .26], [.42 + .22 * $height, .62 + .06 * $height, .26], $ramp(.55, .3));

		$water = (float)$tile['water'];

		if($meters <= $water + .01) return $look['water'];

		// Every other landscape is colored by its own surface layers, the way the game tints its far ground: each
		// layer covers the one below where its height and slope limits allow. A layer the game lays by a pattern,
		// such as forest or snow, is laid here by that pattern's rule of thumb, since the block is too small to
		// show the pattern itself.
		$fields = $look['fields'];
		$above = $meters - $fields['snowline'];
		$lowland = 1 - self::ease($fields['treeline'] - 55, $fields['treeline'] + 52, $above);
		$steep = self::ease($fields['rockSlopeStart'], $fields['rockSlopeEnd'], $slope);
		$flat = 1 - self::ease(.008, .055, $slope);
		// The game's beds dip a little across the land, so its strata are measured from a tilted plane.
		$bed = $meters - (.006 * $x - .003 * $z);
		$color = $look['layers'][0]['color'];
		$amounts = [1.];

		foreach($look['layers'] as $i => $layer)
		{
			if($i === 0) continue;

			$amount = !$layer['paints'] ? 0. : $layer['opacity'] * match($layer['mask'])
			{
				'all' => 1.,
				'snow' => self::ease(-$fields['snowTransition'], 0., $above) * (1 - self::ease($fields['snowSlopeStart'], $fields['snowSlopeEnd'], $slope)),
				'shore' => 1 - self::ease($fields['beachHeight'], $fields['beachHeight'] + $fields['beachWidth'], $meters - $water),
				'trees' => .85 * $lowland * (1 - self::ease(.16, .36, $slope)) * (1 - $flat),
				'lowland' => $lowland * $flat,
				'tundra' => (1 - $lowland) * (1 - $steep),
				'shrubs' => .35 * max(.4 + .3 * $steep, .7 * $lowland),
				'slabs' => $steep,
				'scree' => .3 * $steep * (1 - .85 * $lowland),
				'stains' => .25 * $steep,
				default => 0.,
			};

			if($amount > 0. && $layer['parent'] >= 0) $amount *= $amounts[$layer['parent']] ?? 0.;

			if($amount > 0. && $layer['banded'])
			{
				$at = $layer['datum'] === 'beds' ? $bed : ($layer['datum'] === 'water' ? $meters - $water : $meters);

				// A repeating bed is found by its place within its period.
				if($layer['period'] > 0.) $at = $layer['low'] + fmod(fmod($at - $layer['low'], $layer['period']) + $layer['period'], $layer['period']);

				$amount *= self::ease($layer['low'] - $layer['fade'], $layer['low'], $at) * (1 - self::ease($layer['high'], $layer['high'] + $layer['fade'], $at));
			}

			if($amount > 0. && $layer['sloped'])
				$amount *= self::ease($layer['slopeLow'] - $layer['slopeFade'], $layer['slopeLow'], $slope) * (1 - self::ease($layer['slopeHigh'], $layer['slopeHigh'] + $layer['slopeFade'], $slope));

			$amounts[$i] = $amount;

			if($amount > 0.)
			{
				$paint = $layer['color'];
				$color = [$color[0] + ($paint[0] - $color[0]) * $amount, $color[1] + ($paint[1] - $color[1]) * $amount, $color[2] + ($paint[2] - $color[2]) * $amount];
			}
		}

		return $color;
	}

	/** Ease from 0 at one value to 1 at another, as GLSL's smoothstep does. */
	private static function ease(float $from, float $to, float $at): float
	{
		if($at <= $from) return 0.;

		if($at >= $to) return 1.;

		$t = ($at - $from) / ($to - $from);

		return $t * $t * (3 - 2 * $t);
	}
}
