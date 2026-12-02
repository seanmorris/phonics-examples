<?php
declare(strict_types=1);

// Bake what the front menu needs for each track. A relief model to show: the land around each default circuit with
// its road drawn on it, and the first landscape of each journey. Every height is one sample of the landscape's own
// height function, and each model is a baked mesh that TerrainSandbox\BakedMesh reads, with a one-pixel atlas.
// And a save of the finished track, as the Lab's Save writes it, so starting a race loads the surveyed road
// instead of surveying it again.

$root = dirname(__DIR__);
require_once $root . '/packages/terrain-phonics/autoload.php';
require_once $root . '/games/terrain-sandbox/autoload.php';

use TerrainSandbox\Session;

/** Samples across each relief. Finer than this, the canyon's flat tops start to speckle and the model loses its clean look. */
const MENU_GRID = 176;
/** Vertex tags the menu's relief shader reads: lit ground, then the road's dark edge and its cream middle. */
const MENU_GROUND = 0, MENU_EDGE = 10, MENU_ROAD = 11;

$check = in_array('--check', $argv, true);
$directory = $root . '/games/terrain-sandbox/assets/menu/';
$circuits = [['id' => 'canyon', 'name' => 'CANYON', 'preset' => 'canyon'], ['id' => 'limestone', 'name' => 'LIMESTONE', 'preset' => 'limestone']];
$journeys = [
	['id' => 'prairie-mountain', 'name' => 'PRAIRIE TO MOUNTAIN', 'west' => 'rolling-prairie', 'destinations' => ['mountain'], 'first' => 'ROLLING PRAIRIE'],
	['id' => 'canyon-limestone', 'name' => 'CANYON TO LIMESTONE', 'west' => 'canyon', 'destinations' => ['limestone'], 'first' => 'CANYON'],
];

/**
 * Ground colors by preset, from a height between 0 at the model's lowest point and 1 at its highest and from how
 * level the ground is, 1 being flat.
 * @return array{float,float,float} sRGB color, each channel 0 to 1.
 */
function menuGround(string $preset, float $height, float $level): array
{
	$mix = static fn(array $a, array $b, float $k): array => [$a[0] + ($b[0] - $a[0]) * $k, $a[1] + ($b[1] - $a[1]) * $k, $a[2] + ($b[2] - $a[2]) * $k];
	$ramp = static fn(float $from, float $over): float => max(0., min(1., ($level - $from) / $over));

	if($preset === 'canyon')
	{
		$band = .5 + .5 * sin($height * 46) * sin($height * 17 + 1.3);

		return $mix([.70 + .22 * $band, .30 + .17 * $band, .17 + .09 * $band], $height < .12 ? [.74, .58, .42] : [.50, .44, .27], $ramp(.9, .08));
	}

	if($preset === 'limestone')
		return $mix([.78 - .25 * $height, .78 - .2 * $height, .70 - .25 * $height], $height < .06 ? [.46, .64, .28] : [.28, .46, .24], $ramp(.78, .14));

	return $mix([.50, .47, .26], [.42 + .22 * $height, .62 + .06 * $height, .26], $ramp(.55, .3));
}

/**
 * Build one relief block: a square of ground with sides down to a base, and the road over it when there is one.
 * @param callable(float, float): float $height Height in meters at a world X and Z.
 * @param array{float,float} $center World X and Z of the block's middle.
 * @param float $half Half the block's width in meters.
 * @param list<array{float,float}> $road Closed centerline in world X and Z, or none.
 * @return array{string, array} The baked mesh and its draw ranges, counted in indices.
 */
function menuRelief(string $preset, callable $height, array $center, float $half, array $road, int $n = MENU_GRID): array
{
	$heights = [];

	for($j = 0; $j < $n; $j++) for($i = 0; $i < $n; $i++)
		$heights[] = $height($center[0] + ($i / ($n - 1) * 2 - 1) * $half, $center[1] + ($j / ($n - 1) * 2 - 1) * $half);

	[$low, $high] = [min($heights), max($heights)];
	// A whole landscape is far wider than it is tall, so its relief is raised to read at the size of a menu panel.
	$raise = max(1., min(8., .2 * $half / max(1., $high - $low)));
	$y = static fn(float $h): float => ($h - $low) / $half * $raise;
	$cell = 2 / ($n - 1);
	$top = max(.05, $y($high));
	$vertices = '';
	$count = 0;
	$indices = [];
	$vertex = static function(array $position, array $normal, array $color, int $tag, float $along = 0., float $across = 0.) use (&$vertices, &$count): int
	{
		$length = sqrt($normal[0] ** 2 + $normal[1] ** 2 + $normal[2] ** 2) ?: 1.;
		$vertices .= pack('g3', ...$position)
			. pack('s3', ...array_map(static fn(float $c): int => (int)round(32767 * $c / $length), $normal))
			. pack('v2', (int)round(65535 * max(0., min(1., $along))), (int)round(65535 * max(0., min(1., $across))))
			. pack('C4', ...[...array_map(static fn(float $c): int => (int)round(255 * max(0., min(1., $c))), $color), 255])
			. pack('C2', 0, $tag);

		return $count++;
	};
	$at = static fn(int $i, int $j): array => [$i * $cell - 1, $y($heights[$j * $n + $i]), $j * $cell - 1];

	for($j = 0; $j < $n; $j++) for($i = 0; $i < $n; $i++)
	{
		$l = $heights[$j * $n + max(0, $i - 1)]; $r = $heights[$j * $n + min($n - 1, $i + 1)];
		$t = $heights[max(0, $j - 1) * $n + $i]; $b = $heights[min($n - 1, $j + 1) * $n + $i];
		$normal = [($l - $r) / $half * $raise, 2 * $cell, ($t - $b) / $half * $raise];
		$position = $at($i, $j);
		$vertex($position, $normal, menuGround($preset, $position[1] / $top, $normal[1] / sqrt($normal[0] ** 2 + $normal[1] ** 2 + $normal[2] ** 2)), MENU_GROUND);
	}

	for($j = 0; $j < $n - 1; $j++) for($i = 0; $i < $n - 1; $i++)
	{
		$a = $j * $n + $i;
		array_push($indices, $a, $a + $n, $a + 1, $a + 1, $a + $n, $a + $n + 1);
	}

	// Sides down to a base, so the block reads as a model on a table.
	$wall = static function(array $points, array $normal) use ($vertex, &$indices): void
	{
		for($k = 0; $k < count($points) - 1; $k++)
		{
			[$a, $b] = [$points[$k], $points[$k + 1]];
			$first = $vertex($a, $normal, [.36, .20, .30], MENU_GROUND);
			$vertex($b, $normal, [.36, .20, .30], MENU_GROUND);
			$vertex([$a[0], -.07, $a[2]], $normal, [.10, .04, .14], MENU_GROUND);
			$vertex([$b[0], -.07, $b[2]], $normal, [.10, .04, .14], MENU_GROUND);
			array_push($indices, $first, $first + 2, $first + 1, $first + 1, $first + 2, $first + 3);
		}
	};
	$line = range(0, $n - 1);
	$wall(array_map(static fn(int $i): array => $at($i, 0), $line), [0, 0, -1]);
	$wall(array_map(static fn(int $i): array => $at($i, $n - 1), $line), [0, 0, 1]);
	$wall(array_map(static fn(int $j): array => $at(0, $j), $line), [-1, 0, 0]);
	$wall(array_map(static fn(int $j): array => $at($n - 1, $j), $line), [1, 0, 0]);
	$ranges = ['terrain' => [0, count($indices)], 'top' => round($y($high), 4)];

	if($road)
	{
		$path = array_map(static fn(array $p): array => [($p[0] - $center[0]) / $half, ($p[1] - $center[1]) / $half], $road);
		$ground = static function(float $x, float $z) use ($heights, $n, $cell, $y): float
		{
			$fi = min($n - 1.001, max(0., ($x + 1) / $cell)); $fj = min($n - 1.001, max(0., ($z + 1) / $cell));
			$i = (int)$fi; $j = (int)$fj; $u = $fi - $i; $v = $fj - $j;

			return $y($heights[$j * $n + $i] * (1 - $u) * (1 - $v) + $heights[$j * $n + $i + 1] * $u * (1 - $v)
				+ $heights[($j + 1) * $n + $i] * (1 - $u) * $v + $heights[($j + 1) * $n + $i + 1] * $u * $v);
		};
		$points = count($path);
		$stations = [];
		$length = 0.;

		foreach($path as $k => $p)
		{
			$stations[] = $length;
			$next = $path[($k + 1) % $points];
			$length += hypot($next[0] - $p[0], $next[1] - $p[1]);
		}

		// A ribbon over the ground along the centerline, far wider than the road so it shows at this scale.
		$ribbon = static function(float $width, float $lift, array $color, int $tag) use ($path, $points, $stations, $length, $ground, $vertex, &$indices): array
		{
			$first = count($indices);
			$base = null;

			for($k = 0; $k <= $points; $k++)
			{
				$p = $path[$k % $points]; $a = $path[($k - 1 + $points) % $points]; $b = $path[($k + 1) % $points];
				$d = hypot($b[0] - $a[0], $b[1] - $a[1]) ?: 1.;
				[$dx, $dz] = [($b[0] - $a[0]) / $d, ($b[1] - $a[1]) / $d];
				$along = $k === $points ? 1. : $stations[$k] / $length;

				foreach([-1, 1] as $side)
				{
					[$x, $z] = [$p[0] - $dz * $side * $width, $p[1] + $dx * $side * $width];
					$id = $vertex([$x, max($ground($x, $z), $ground($p[0], $p[1])) + $lift, $z], [0, 1, 0], $color, $tag, $along, ($side + 1) / 2);
					$base ??= $id;
				}

				if($k < $points) array_push($indices, $base + $k * 2, $base + $k * 2 + 1, $base + $k * 2 + 2, $base + $k * 2 + 1, $base + $k * 2 + 3, $base + $k * 2 + 2);
			}

			return [$first, count($indices) - $first];
		};
		$ranges['edge'] = $ribbon(.030, .006, [.10, .05, .12], MENU_EDGE);
		$ranges['road'] = $ribbon(.018, .010, [.992, .925, .745], MENU_ROAD);
	}

	if($count > 65536) throw new RuntimeException('The relief has too many vertices for 16-bit indices.');

	return [pack('V4', $count, count($indices), 1, 1) . $vertices . pack('v*', ...$indices) . "\xff\xff\xff\xff", $ranges];
}

/**
 * Give the sandbox one frame as the app does: an input, road work between frames, and the prepared land published
 * once the session offers it. No time passes, so the save holds the same weather and clock on every run.
 */
function menuFrame(Session $session, array $input = []): void
{
	$session->input($input, 0., 16 / 9);
	if($session->preparingRoad()) $session->advanceRoadBetweenFrames();
	$land = $session->takeCandidate();
	if($land !== null) $session->publishLandscape($land);
}

/** Open a sandbox on one preset's default landscape. */
function menuWorld(string $preset): Session
{
	$session = new Session;
	menuFrame($session, ['actions' => [['type' => 'generate', 'preset' => $preset]]]);

	return $session;
}

$files = [];
$catalog = ['circuits' => [], 'journeys' => []];

foreach($circuits as $circuit)
{
	$session = menuWorld($circuit['preset']);
	menuFrame($session, ['actions' => ['circuit-find']]);

	for($i = 0; $session->findingCircuit() && $i < 200000; $i++) menuFrame($session);

	$plan = (fn() => $this->circuitPreview)->call($session) ?? throw new RuntimeException('No default circuit on ' . $circuit['preset']);
	// Pave it, as choosing the dry course in the Lab does, and keep the result for Start to load.
	menuFrame($session, ['actions' => ['circuit-dry']]);

	for($i = 0; !$session->canRaceCpu() && $i < 200000; $i++) menuFrame($session);

	if(!$session->canRaceCpu()) throw new RuntimeException('The circuit on ' . $circuit['preset'] . ' did not pave.');

	$files['save-' . $circuit['id'] . '.json.gz'] = $session->save();
	$land = $session->landscape;
	// The paved centerline: cubic Bezier spans between the road's points, each with its own handles.
	$road = [];

	foreach($plan->road as $section)
	{
		[$points, $handles] = [$section['points'], $section['handles']];

		for($i = 0; $i + 1 < count($points); $i++)
		{
			[$from, $to] = [$points[$i], $points[$i + 1]];
			$leave = $handles[$i]['out'] ?? [0, 0, 0]; $arrive = $handles[$i + 1]['in'] ?? [0, 0, 0];
			$steps = max(1, (int)ceil(hypot($to[0] - $from[0], $to[2] - $from[2]) / 25));

			for($k = 0; $k < $steps; $k++)
			{
				$t = $k / $steps; $u = 1 - $t;
				$road[] = array_map(static fn(int $axis): float => $u ** 3 * $from[$axis] + 3 * $u * $u * $t * ($from[$axis] + $leave[$axis])
					+ 3 * $u * $t * $t * ($to[$axis] + $arrive[$axis]) + $t ** 3 * $to[$axis], [0, 2]);
			}
		}
	}

	if(!$road) $road = $plan->points;

	[$xs, $zs] = [array_column($road, 0), array_column($road, 1)];
	$center = [(min($xs) + max($xs)) / 2, (min($zs) + max($zs)) / 2];
	$half = max(max($xs) - min($xs), max($zs) - min($zs)) / 2 * 1.45;
	[$mesh, $ranges] = menuRelief($circuit['preset'], $land->height(...), $center, $half, $road);
	$files['track-' . $circuit['id'] . '.mesh.bin.gz'] = $mesh;
	$catalog['circuits'][] = $circuit + ['miles' => round($plan->length / 1609.344, 1), 'mesh' => 'track-' . $circuit['id'] . '.mesh.bin.gz',
		'save' => 'save-' . $circuit['id'] . '.json.gz'] + $ranges;

	fprintf(STDERR, "%s: %.1f miles, %d road points\n", $circuit['id'], $plan->length / 1609.344, count($road));
}

foreach($journeys as $journey)
{
	$file = 'land-' . $journey['west'] . '.mesh.bin.gz';

	if(!isset($files[$file]))
	{
		$session = menuWorld($journey['west']);
		[$land, $water] = [$session->landscape, $session->water->level()];
		[$files[$file], $lands[$file]] = menuRelief($journey['west'], static fn(float $x, float $z): float => max($water, $land->height($x, $z)),
			[0., 0.], $land->recipe()['worldSize'] / 2, []);
	}

	// Build the highway, as Build and drive does in the Lab, then save from free flight.
	$session = new Session;
	menuFrame($session, ['actions' => [['type' => 'journey-build', 'west' => $journey['west'], 'destinations' => $journey['destinations']]]]);

	for($i = 0; ($session->preparingRoad() || !isset($session->landscape->recipe()['join'])) && $i < 200000; $i++) menuFrame($session);

	if($session->preparingRoad()) throw new RuntimeException('The journey ' . $journey['id'] . ' did not build.');

	menuFrame($session, ['actions' => ['fly']]);
	$files['save-' . $journey['id'] . '.json.gz'] = $session->save();
	$catalog['journeys'][] = $journey + ['landscapes' => 1 + count($journey['destinations']), 'mesh' => $file, 'save' => 'save-' . $journey['id'] . '.json.gz'] + $lands[$file];
}

$files['tracks.json'] = json_encode($catalog, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";

foreach($files as $name => $data)
{
	$path = $directory . $name;
	$packed = str_ends_with($name, '.gz');

	if($check)
	{
		// Compare what the file holds, since two zlib versions can pack the same bytes differently.
		$existing = is_file($path) ? file_get_contents($path) : false;

		if($existing === false || ($packed ? gzdecode($existing) : $existing) !== $data) throw new RuntimeException('Regenerate ' . $name);
	}
	else file_put_contents($path, $packed ? gzencode($data, 9) : $data);
}
