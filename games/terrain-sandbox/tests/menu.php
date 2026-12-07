<?php
declare(strict_types=1);

$package = getenv('PHONICS_TERRAIN_ROOT') ?: dirname(__DIR__, 3) . '/packages/terrain-phonics';
require_once $package . '/autoload.php';
require_once dirname(__DIR__) . '/autoload.php';

use TerrainPhonics\Landscape;
use TerrainSandbox\JourneySigns;
use TerrainSandbox\MenuJourney;
use TerrainSandbox\MenuLaunch;
use TerrainSandbox\MenuLevels;
use TerrainSandbox\MenuRelief;
use TerrainSandbox\Session;

require __DIR__.'/support/junction-grades.php';

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if(!$condition) throw new RuntimeException($message);
}

/**
 * Run a launch to its end as the app does: one input a frame, a refused input handed back to the launch, road work
 * between frames, and the prepared land published once the session offers it.
 */
function launch(array $choice): array
{
	$session = new Session;
	$launch = new MenuLaunch($choice);
	$messages = [];

	for($i = 0; $i < 60000 && !$launch->done && $launch->error === null; $i++)
	{
		try { $session->input($launch->advance($session, 1 / 60) ?? [], 1 / 60, 16 / 9); }
		catch(Throwable $error) { $launch->rejected($error->getMessage()); }
		if($session->preparingRoad()) $session->advanceRoadBetweenFrames();
		$land = $session->takeCandidate();
		if($land !== null) $session->publishLandscape($land);
		$messages[$launch->message] = true;
	}

	return [$session, $launch, array_keys($messages)];
}

$assets = dirname(__DIR__) . '/assets';
$cars = json_decode(file_get_contents($assets . '/vehicles/cars.json'), true, flags: JSON_THROW_ON_ERROR);
$levels = MenuLevels::read($assets);
check(count($levels['circuits']) >= 2 && count($levels['journeys']) >= 1, 'The menu has circuits and a journey to offer');

// The manifests set the order, and every file they name is there.
foreach(['circuits', 'journeys'] as $kind)
{
	$manifest = json_decode(file_get_contents("$assets/$kind/manifest.json"), true, flags: JSON_THROW_ON_ERROR)[$kind];
	check(array_map(static fn(array $entry): string => "$assets/$kind/" . $entry['file'], $manifest) === array_slice(array_column($levels[$kind], 'file'), 0, count($manifest)),
		"The $kind come in their manifest's order, each from the file it names");
	check(count(array_unique(array_column($levels[$kind], 'id'))) === count($levels[$kind]), "Each of the $kind has its own file");
}

// Every circuit is a save that says how long its lap is and where its road runs, and that starts a race.
foreach($levels['circuits'] as $index => $level)
{
	$about = MenuLevels::describe($level, false);
	$picture = $about['picture'];
	check(preg_match('/^[A-Z0-9 ()&!+-]+$/', $level['name']) === 1, $level['name'] . ' uses only letters the menu font has');
	check($about['miles'] > 1 && count($picture['road']) > 40 && $picture['half'] > 100, $level['name'] . ' shows its road and length');
	check(is_array($level['rivals']) && count($level['rivals']) >= 1, $level['name'] . ' names its rivals');

	foreach($level['rivals'] as $rival)
		check(isset($cars[$rival['car']]) && preg_match('/^(#[0-9a-f]{6})?$/', (string)$rival['paint']) === 1 && preg_match('/^(#[0-9a-f]{6})?$/', (string)$rival['tint']) === 1,
			$level['name'] . ' gives each rival a car from the catalog, and colors as six-digit hex or not at all');

	// The first two also race the CPU. The rest start alone, which is enough to prove each save loads and paves.
	$rival = $index < 2 ? 'easy' : null;
	[$session, $launch, $messages] = launch(['event' => 'circuit', 'laps' => 5, 'rival' => $rival, 'save' => $level['file']]);
	$status = $session->status();
	check($launch->done && $launch->error === null && $launch->world && $messages === ['LOADING'], $level['name'] . ' starts from its save, under one steady message');
	check($session->mode === 'car' && ($session->cpuRace() !== null) === ($rival !== null) && $status['race']['laps'] === 5 && $status['circuit']['active'] !== null,
		$level['name'] . ' loads onto its circuit with the chosen laps' . ($rival ? ' and an easy rival on the grid' : ''));
	check($rival === null || $session->cpuDifficulty === 'easy', $level['name'] . ' races at the chosen pace');
	check(abs($status['circuit']['length'] / 1609.344 - $about['miles']) < .06, $level['name'] . ' loads the lap the menu shows');
	$session->close();
}

foreach(['coast','canyon'] as $arena) {
	[$session,$launch] = launch(['event'=>'delivery','preset'=>$arena]);
	$session->step(1/60);
	check($launch->done && $session->landscape->recipe()['preset']===$arena && count($session->rivalPoses(1.))===1,
		'The front menu starts a shared-box match on '.$arena);
	$session->close();
}

[$session,$launch]=launch(['event'=>'delivery','preset'=>'coast','twoGoals'=>true]);
check($launch->done && $session->delivery?->twoGoals,'The two-goal title choice starts its own match.');
$session->close();

$branching = ['tidewater-ascent', 'mesa-divide', 'highland-passage', 'snowline-highway', 'monsoon-run', 'salt-and-cinder'];
check(!array_diff($branching, array_column($levels['journeys'], 'id')), 'All six branching journeys are on the menu');

// A child can be entered through a side edge as well as its west edge. Every highlighted strip
// should meet the road network within a fraction of the actual pavement width.
function connectedHighways(array $paths): bool
{
	$ends = $links = [];
	$junction = static function(array $p) use (&$ends): int {
		foreach($ends as $id=>$q) if(hypot($p[0]-$q[0],$p[1]-$q[1])<8.) return $id;
		$ends[]=$p;
		return array_key_last($ends);
	};
	foreach($paths as $path) {
		$a=$junction($path[0]); $b=$junction(end($path));
		$links[$a][]=$b; $links[$b][]=$a;
	}
	$queue=[0]; $seen=[0=>true];
	for($i=0;$i<count($queue);$i++) foreach($links[$queue[$i]] ?? [] as $next) {
		if(isset($seen[$next])) continue;
		$queue[]=$next; $seen[$next]=true;
	}
	return count($seen)===count($ends);
}

// Every journey is a save of joined landscapes that starts the drive.
foreach($levels['journeys'] as $level)
{
	$about = MenuLevels::describe($level, true);
	check(preg_match('/^[A-Z0-9 ()&!+-]+$/', $level['name'] . $about['first']) === 1 && $about['landscapes'] >= 2, $level['name'] . ' names where it starts and counts its landscapes');
	$model = new MenuJourney($about['picture']['journey']);
	check($model->rows === [['A'],['B','C'],['D','E','F']], $level['name'] . ' draws one tile per landscape and one shared middle finish');
	$work = $model->roads();
	iterator_count($work);
	$paths = $work->getReturn();
	check(connectedHighways($paths), $level['name'] . ' highlights a connected road network through the fork and rejoin gaps');
	$span = $model->plan['span'];
	$pitch = $span + TerrainPhonics\JoinedTerrain::GAP;
	check($model->contains(0.,$pitch/2) && $model->contains(0.,$pitch)
		&& !$model->contains($pitch,0.), 'The fork and the gap between siblings are land while the outside of the triangle stays open');
	$source = $model->plan['nodes']['A'];
	$field = new TerrainPhonics\JoinedTerrain($source['recipe']+['join'=>['version'=>$source['joinVersion'],'span'=>$span,
		'destinations'=>array_map(fn($id)=>$model->plan['nodes'][$id]['recipe'],$source['exits'])]]);
	foreach([[0.,$pitch/2],[0.,$pitch],[-600.,$pitch/2+1400.]] as [$x,$z])
		check(abs($model->height($x,$z)-max(0.,$field->height($z-$pitch/2,$x)-$source['water']))<1.e-6,
			'The relief samples the same connecting terrain as the driving window');
	check($model->materials(0.,$pitch/2) === ['A'=>.5,'B'=>.25,'C'=>.25], 'All three landscape palettes meet smoothly at the fork');
	foreach($paths as $path) foreach($path as [$x,$z]) {
		if(!$model->contains($x,$z)) throw new RuntimeException($level['name'] . ' has highway hanging beyond the terrain');
	}
	foreach($model->tiles as $id => [$x,$z]) {
		check($model->contains($x,$z) && $model->site($x,$z)[0] === $id, 'The model samples the named square at its center');
		$reached = false;
		foreach($paths as $path) foreach($path as [$px,$pz]) {
			if(max(abs($x-$px),abs($z-$pz)) < $model->plan['span']/2) { $reached=true; break 2; }
		}
		check($reached, "The surveyed highway appears on $id in " . $level['name']);
	}
	[$session, $launch, $messages] = launch(['event' => 'journey', 'save' => $level['file']]);
	check($launch->done && $session->mode === 'car' && isset($session->landscape->recipe()['join']) && $messages === ['LOADING'],
		$level['name'] . ' starts its drive from its save without building the highway');
	if(in_array($level['id'], $branching, true))
	{
		$highways = $session->journeyHighways();
		$network = $highways->network;
		$climate = $session->journeyClimate();
		check($about['landscapes'] === 6 && $network->nodes['A']['exits'] === ['B', 'C']
			&& $network->nodes['B']['exits'] === ['D', 'E'] && $network->nodes['C']['exits'] === ['E', 'F'],
			$level['name'] . ' has three finishes and a shared middle destination');
		foreach($network->order as $square)
		{
			$checkpoints = null;
			$roads = $highways->completedRoads($square, checkpoints: $checkpoints);
			check(!empty($roads) && !empty($checkpoints), "The packaged pavement and signs for $square are ready at launch");
			$rows = $climate->stages[$square];
			check(!empty($rows), "There is weather authored for $square");
			foreach($rows as $row)
				check($row['state']['azimuth'] === $climate->initial['azimuth'] && $row['state']['elevation'] === $climate->initial['elevation'],
					"The sun keeps its bearing and height through $square");
		}
		checkJunctionGrades($session->landscape,$level['name'].' A');
		$survey=new JourneySigns;
		iterator_count($survey->prepare($session->landscape,$session->journeyEndpoints()));
		foreach(['B', 'C'] as $slot=>$exit)
		{
			check($highways->completedRoads($exit, 'A', $session->landscape) !== null, 'Both forks reuse their packaged roads on approach');
			$next=new Landscape($highways->recipe($exit));
			iterator_count($highways->build($next,$exit));
			checkJunctionGrades($next,$level['name'].' '.$exit);
			$signs=new JourneySigns;
			iterator_count($signs->prepare($next,$highways->signEndpoints($exit,$next)));
			$marks=static fn($sites,$square)=>array_values(array_filter($sites,static fn($s)=>$s['kind']==='mile' && $s['square']===$square));
			$before=$marks($survey->sites,$slot+1); $after=$marks($signs->sites,0);
			check(count($before)===3 && count($after)===3,"All three signs are present on approach to $exit and after the handoff");
			foreach($before as $i=>$sign) {
				check($sign['caption']==='junction' && $after[$i]['caption']==='junction'
					&& abs($sign['remaining']-$after[$i]['remaining'])<.15,
					"Both windows measure the full road to the junction in $exit at quarter ".($i+1));
			}
			$next->close();
		}
	}
	$session->close();
}

// A level with several rivals puts them all on the grid, apart from one another, and they all race.
[$session, $launch] = launch(['event' => 'circuit', 'laps' => 2, 'rival' => 'normal', 'rivals' => 3, 'save' => $levels['circuits'][1]['file']]);
$standing = $session->cpuRace();
$grid = [$session->car->state(), ...$session->rivalPoses(1.)];
$apart = INF;
foreach($grid as $i => $a) foreach($grid as $j => $b) if($i < $j) $apart = min($apart, hypot($a['x'] - $b['x'], $a['z'] - $b['z']));
check($launch->done && $standing['rivals'] === 3 && count($grid) === 4 && $session->status()['cpuRivals'] === 3 && $standing['countdown'] > 0,
	'A level with three rivals grids three CPU cars and the player, and holds them for the countdown');
check($apart > 3.5, 'Every car on the grid has its own place');
// Ten seconds of the fixed step: three of countdown, then seven of racing.
for($i = 0; $i < 600; $i++) $session->step(1 / 60);
$moved = array_map(static fn(array $from, array $to): float => hypot($to['x'] - $from['x'], $to['z'] - $from['z']), array_slice($grid, 1), $session->rivalPoses(1.));
$standing = $session->cpuRace();
check(min($moved) > 30 && $standing['countdown'] === 0 && $standing['place'] >= 1 && $standing['place'] <= 4 && $standing['winner'] === null,
	'After the countdown all three rivals drive off, and the player has a place among the four');
check(preg_match('/^POS [1-4] OF 4$/', $session->runningClock()['standing']) === 1, 'The race clock counts the whole field');
$session->input(['actions' => ['cpu-race']], 1 / 60, 16 / 9);
check($session->cpuRace() === null && $session->rivalPoses(1.) === [], 'Ending the race clears every rival');
$session->close();
// More rivals than the game allows are held to its limit.
[$session, $launch] = launch(['event' => 'circuit', 'laps' => 1, 'rival' => 'easy', 'rivals' => 99, 'save' => $levels['circuits'][0]['file']]);
check($launch->done && $session->status()['cpuRivals'] === Session::MAX_RIVALS && count($session->rivalPoses(1.)) === Session::MAX_RIVALS,
	'A level may ask for no more rivals than the game runs');
$session->close();
check(MenuLevels::rivalCar(array_keys($cars), 'testarossa', 0, null) === 'srt-viper' && MenuLevels::rivalCar(array_keys($cars), 'srt-viper', 0, null) === 'testarossa'
	&& MenuLevels::rivalCar(array_keys($cars), 'testarossa', 0, 'mclaren-f1') === 'mclaren-f1' && MenuLevels::rivalCar(array_keys($cars), 'testarossa', 1, 'no-such-car') !== 'testarossa',
	'A rival drives the car its level names, or one the player is not driving');
$field = array_map(static fn(int $index): string => MenuLevels::rivalCar(array_keys($cars), 'testarossa', $index, null), range(0, count($cars) - 2));
check(count(array_unique($field)) === count($cars) - 1 && !in_array('testarossa', $field, true), 'Left to the game, the rivals take different cars');

// A level that cannot start says why and stops.
[$session, $launch] = launch(['event' => 'circuit', 'laps' => 1, 'rival' => null, 'save' => $assets . '/circuits/no-such-level.json.gz']);
check($launch->error === 'COULD NOT LOAD THE TRACK' && !$launch->done && $launch->advance($session, 1.) === null, 'A level whose file is missing does not start');
$session->close();
$broken = tempnam(sys_get_temp_dir(), 'menu-save');
file_put_contents($broken, gzencode('{"schema":"something-else"}'));
[$session, $launch] = launch(['event' => 'circuit', 'laps' => 1, 'rival' => null, 'save' => $broken]);
unlink($broken);
check($launch->error === 'COULD NOT LOAD THE TRACK' && !$launch->done, 'A file that is not a sandbox save does not start');
$session->close();
[$session, $launch] = launch(['event' => 'circuit', 'laps' => 1, 'rival' => null, 'save' => $levels['journeys'][0]['file']]);
check($launch->error === 'THIS TRACK HAS NO CIRCUIT', 'A save without a circuit is not a circuit level');
$session->close();
[$session, $launch] = launch(['event' => 'journey', 'save' => $levels['circuits'][0]['file']]);
check($launch->error === 'THIS ROUTE HAS NO JOURNEY', 'A save without a journey is not a journey level');
$session->close();
// A step that takes longer than the launch will wait ends it.
$launch = new MenuLaunch(['event' => 'circuit', 'laps' => 1, 'rival' => null, 'save' => $levels['circuits'][1]['file']]);
$session = new Session;
$session->input($launch->advance($session, 1 / 60) ?? [], 1 / 60, 16 / 9);
check($launch->error === null && $launch->advance($session, 500.) === null && $launch->error === 'THAT TOOK TOO LONG' && !$launch->done, 'A launch whose step never finishes gives up');
$session->close();

// A developer changes the levels by changing files: the manifest orders and names them, a save it leaves out
// still shows, and a save may be gzipped or plain.
$scratch = sys_get_temp_dir() . '/menu-levels-' . getmypid();
mkdir($scratch . '/circuits', 0777, true);
mkdir($scratch . '/journeys');
$save = file_get_contents($levels['circuits'][1]['file']);
file_put_contents($scratch . '/circuits/zebra.json.gz', $save);
file_put_contents($scratch . '/circuits/hill-climb_2.json', gzdecode($save));
file_put_contents($scratch . '/circuits/apple.json.gz', $save);
file_put_contents($scratch . '/circuits/notes.txt', 'not a level');
file_put_contents($scratch . '/circuits/manifest.json', json_encode(['circuits' => [
	['file' => 'zebra.json.gz', 'name' => 'Night Run #2 (long)', 'rivals' => ['mclaren-f1', ['car' => 'srt-viper', 'paint' => 'B01020', 'tint' => '#101418'], ['paint' => 'red'], 7]],
	'missing.json.gz', ['file' => '../escape.json'], ['name' => 'No file'], ['file' => 'zebra.json.gz', 'name' => 'Listed twice'],
	['file' => 'apple.json.gz', 'rivals' => []],
]]));
$read = MenuLevels::read($scratch);
check(array_column($read['circuits'], 'id') === ['zebra', 'apple', 'hill-climb_2'] && $read['journeys'] === [],
	'Listed saves come first in the manifest\'s order, then the rest by name; a missing, repeated or outside file is passed over');
check(array_column($read['circuits'], 'name') === ['NIGHT RUN 2 (LONG)', 'APPLE', 'HILL CLIMB 2'], 'A level is named by its manifest or its file, in the menu\'s lettering');
check($read['circuits'][0]['rivals'] === [['car' => 'mclaren-f1', 'paint' => null, 'tint' => null], ['car' => 'srt-viper', 'paint' => '#b01020', 'tint' => '#101418'],
	['car' => null, 'paint' => null, 'tint' => null]], 'A rival is a car ID or an object; a color that is not six hex digits is dropped');
check($read['circuits'][1]['rivals'] === [] && $read['circuits'][2]['rivals'] === null, 'A level may list no rivals, or leave them to the game');
check(MenuLevels::describe($read['circuits'][2], false) == MenuLevels::describe($read['circuits'][0], false), 'A plain save reads the same as a gzipped one');
[$session, $launch] = launch(['event' => 'circuit', 'laps' => 2, 'rival' => null, 'save' => $read['circuits'][2]['file']]);
check($launch->done && $session->status()['race']['laps'] === 2, 'A plain save starts a race too');
$session->close();
array_map('unlink', glob($scratch . '/circuits/*'));
rmdir($scratch . '/circuits');
rmdir($scratch . '/journeys');
rmdir($scratch);

// The picture of a level is built in slices: a coarse block first, then the full one, each a mesh BakedMesh reads.
$fits = static function(array $block, int $samples, bool $road): bool
{
	[$mesh, $ranges] = $block;
	$header = unpack('Vvertices/Vindices/Vwidth/Vheight', $mesh);

	if(strlen($mesh) !== 16 + 28 * $header['vertices'] + 2 * $header['indices'] + 4 || $header['vertices'] > 65536 || $header['indices'] % 3) return false;

	foreach(array_intersect_key($ranges, ['terrain' => 1, 'edge' => 1, 'road' => 1]) as [$first, $count])
		if($first < 0 || $count <= 0 || $count % 3 || $first + $count > $header['indices']) return false;

	// The ground and four sides, before any road.
	return $ranges['terrain'] === [0, 6 * ($samples - 1) ** 2 + 4 * 6 * ($samples - 1)] && isset($ranges['road'], $ranges['edge']) === $road && $ranges['top'] > 0;
};
$relief = new MenuRelief(MenuLevels::describe($levels['circuits'][1], false)['picture']);
$blocks = [];
$slices = 0;
for(; !$relief->finished() && $slices < 100000; $slices++) if(($block = $relief->advance(.5)) !== null) $blocks[] = [$slices, $block];
check(count($blocks) === count(MenuRelief::STAGES) && $relief->finished() && $relief->advance(1.) === null, 'A picture arrives as one block for each stage and then is done');
foreach(MenuRelief::STAGES as $stage => $samples)
{
	check($fits($blocks[$stage][1], $samples, true), "The block of $samples samples a side is a whole mesh with the road drawn over the ground");
	check((MenuRelief::GRID - 1) % ($samples - 1) === 0, "The $samples samples fall on the full grid, so each is taken once");
}
check($blocks[0][0] * 8 < $blocks[2][0] && $blocks[1][0] * 2 < $blocks[2][0] && $slices > 20, 'The coarse blocks come long before the full one, and the work is spread over many slices');
$whole = (new MenuRelief(MenuLevels::describe($levels['circuits'][1], false)['picture']))->finish();
check($whole === $blocks[2][1], 'Built in one go, a picture is the same as built in slices');
[$mesh,$ranges] = (new MenuRelief(MenuLevels::describe($levels['journeys'][0],true)['picture']))->finish();
$counts = unpack('Vvertices/Vindices',$mesh);
check($ranges['journey'] && $ranges['road'][1] === $ranges['edge'][1] && $ranges['road'][1] > 0
	&& array_sum($ranges['road']) === $counts['indices'] && $counts['vertices'] < 65536, 'The Pascal model has a single set of drawable ground, outline and highway ranges');
check(strlen($mesh) === 20 + 28*$counts['vertices'] + 2*$counts['indices'], 'The complete route menu mesh fits its declared buffers');
$firstIndex = 16 + 28*$counts['vertices'] + 2*$ranges['road'][0];
$vertex = unpack('vindex',$mesh,$firstIndex)['index'];
$start = unpack('gx/gy/gz',$mesh,16+28*$vertex);
check($start['z']>.98 && abs($start['x'])<.1, 'The road starts at the bottom center when a journey is first selected');

// A typed hex color repaints a car when the catalog says where its own paint is.
$cars = json_decode(file_get_contents(dirname(__DIR__) . '/assets/vehicles/cars.json'), true, flags: JSON_THROW_ON_ERROR);
foreach($cars as $id => $car)
{
	$paint = TerrainSandbox\VehicleModel::paint($car, '#7A3FD1');
	check(preg_match('/^#[0-9a-f]{6}$/', $car['paint'] ?? '') === 1 && in_array($car['paintIn'] ?? '', ['vertex', 'texture'], true), $id . ' names its own paint and where the mesh keeps it');
	check($paint !== null && count($paint) === 7 && $paint[3] === ($car['paintIn'] === 'vertex' ? 1. : 2.)
		&& abs($paint[4] - 0x7a / 255) < 1e-9 && abs($paint[5] - 0x3f / 255) < 1e-9 && abs($paint[6] - 0xd1 / 255) < 1e-9, $id . ' takes a hex color with capitals and a leading #');
	check(TerrainSandbox\VehicleModel::paint($car, '7a3fd1') === $paint, $id . ' takes the same color without the #');
	check(TerrainSandbox\VehicleModel::paint($car, $car['paint']) === null, $id . ' in its own color needs no repainting');
	foreach(['', '#7a3', '#7a3fd1ff', 'purple', '#gggggg'] as $bad) check(TerrainSandbox\VehicleModel::paint($car, $bad) === null, $id . ' ignores "' . $bad . '"');
}
check(TerrainSandbox\VehicleModel::paint(['name' => 'No paint listed'], '#7a3fd1') === null, 'A car with no paint in the catalog is left alone');

// Every car's cabin glass is found one of three ways and drawn in a tint that stays close to black.
$limit = TerrainSandbox\VehicleModel::TINT_LIMIT;
foreach($cars as $id => $car)
{
	$usual = TerrainSandbox\VehicleModel::glass($car);
	check($usual !== null && count($usual) === 8 && in_array($usual[3], [1., 2., 3.], true) && max(array_slice($usual, 0, 3)) < .1,
		$id . ' has cabin glass the shader can find, in a near-black tint');
	$bright = TerrainSandbox\VehicleModel::glass($car, '#ff8000');
	check(abs(max(array_slice($bright, 0, 3)) - $limit) < 1e-9 && abs($bright[1] / $bright[0] - 128 / 255) < 1e-9 && $bright[2] === 0.,
		$id . ' darkens a bright tint to the limit and keeps its hue');
	check(TerrainSandbox\VehicleModel::glass($car, '#201008') === [0x20 / 255, 0x10 / 255, 0x08 / 255, ...array_slice($usual, 3)], $id . ' takes a dark tint as it is');
	check(TerrainSandbox\VehicleModel::glass($car, 'not a color') === $usual, $id . ' falls back to the usual tint');
}
check(TerrainSandbox\VehicleModel::glass(['name' => 'No glass listed']) === null, 'A model with no glass in the catalog has none tinted');

// A race started from the menu comes back to its selection screen: a fade to black once the race is over, then the
// screen. Nothing happens for a race the menu did not start, and a race started again lifts the fade.
$said = [];
$front = new TerrainSandbox\FrontMenu(static function(string $command) use (&$said) { $said[] = $command; }, []);
$world = new Session;
$field = static fn(string $name): mixed => (new ReflectionProperty($front, $name))->getValue($front);
check(!$front->curtain($world, .5, true) && $said === [] && !$front->shown, 'A race the menu did not start is left alone when it ends');
(new ReflectionProperty($front, 'raced'))->setValue($front, true);
check(!$front->curtain($world, .5, false) && $said === [], 'A race still being driven is left alone');
check($front->curtain($world, .25, true) && $said === ['front-menu:curtain'] && !$front->shown && !$world->paused,
	'The fade starts when the race is over, with the world still running under it');
check($front->curtain($world, .25, false) && $said === ['front-menu:curtain', 'front-menu:off'] && $field('curtain') === null,
	'Starting the race again lifts the fade');
$said = [];
// It starts on the first of these frames and is three quarters of a second in on the fourth.
for($i = 0; $i < 4; $i++) $front->curtain($world, .25, true);
check($said === ['front-menu:curtain'] && !$front->shown, 'The fade lasts a second');
$front->curtain($world, .25, true);
check($front->shown && $world->paused && $said === ['front-menu:curtain', 'front-menu:on'] && $field('screen') === 'select'
	&& $field('risen') !== null && !$field('raced'), 'Then the selection screen is up, coming out of black, and the world stops');
check(!$front->curtain($world, .25, true) && count($said) === 2, 'The menu being up ends it');
check(!$world->raceConcluded(), 'A world with no race run has none concluded');

// Start from a terminal crossing. The finish lettering is still up when a fresh confirm can first skip the show.
$world->mode = 'car';
$world->journeyClock = new TerrainSandbox\JourneyClock;
$world->journeyClock->split = ['label'=>'Journey finish','at'=>5.,'seconds'=>5.];
foreach([true, false] as $skip) {
	$front->close($world);
	(new ReflectionProperty($front, 'raced'))->setValue($front, true);
	(new ReflectionProperty($front, 'event'))->setValue($front, 'journey');
	$world->parkForJourneyShow = true;
	$world->time = 5.1;
	$said = [];
	if($skip) {
		check($front->curtain($world, .01, false, true) && $front->shown && $world->paused
			&& !$world->parkForJourneyShow && $said === ['front-menu:on'] && $field('risen') === null,
			'A fresh confirm goes straight to route selection while the finish time is showing');
		continue;
	}
	$world->time = 5. + TerrainPhonics\Fireworks::JOURNEY_LIFE - 1.01;
	check(!$front->curtain($world, .1, $world->raceConcluded()) && $said === [] && !$front->shown,
		'The show stays visible after the closing lettering clears');
	$world->time += .02;
	for($i = 0; $i < 5; $i++) {
		$front->curtain($world, .25, $world->raceConcluded());
		$world->time += .25;
	}
	check($front->shown && $world->paused && !$world->parkForJourneyShow && $said === ['front-menu:curtain','front-menu:on'],
		'The last shells fade into route selection without input');
}

// Best times: a circuit's for each number of laps, a journey's for each destination, kept by the page.
$times = TerrainSandbox\BestTimes::load('{"circuits":{"canyon":{"3":95.5,"0":4,"2":"x"},"":{"1":3}},"journeys":{"pass":{"E":300,"F":-1}}}');
check($times->circuit('canyon', 3) === 95.5 && $times->circuit('canyon', 2) === null && $times->circuit('canyon', 0) === null
	&& $times->journey('pass', 'E') === 300. && $times->journey('pass', 'F') === null, 'Kept times load, and damaged entries are left out');
check(TerrainSandbox\BestTimes::load('not json')->circuit('canyon', 3) === null && TerrainSandbox\BestTimes::load(null)->journey('pass', 'E') === null,
	'Unreadable or missing times start empty');
check(!$times->record(['kind' => 'circuit', 'level' => 'canyon', 'laps' => 3, 'seconds' => 96.]) && $times->circuit('canyon', 3) === 95.5
	&& $times->record(['kind' => 'circuit', 'level' => 'canyon', 'laps' => 3, 'seconds' => 94.25]) && $times->circuit('canyon', 3) === 94.25
	&& $times->record(['kind' => 'circuit', 'level' => 'canyon', 'laps' => 5, 'seconds' => 160.]) && $times->circuit('canyon', 3) === 94.25,
	'A circuit keeps the best time for each number of laps');
check($times->record(['kind' => 'journey', 'level' => 'pass', 'destination' => 'F', 'seconds' => 410.])
	&& !$times->record(['kind' => 'journey', 'level' => 'pass', 'destination' => 'E', 'seconds' => 301.])
	&& !$times->record(['kind' => 'journey', 'level' => 'pass', 'destination' => 'E', 'seconds' => NAN])
	&& $times->journey('pass', 'F') === 410. && $times->journey('pass', 'E') === 300., 'A journey keeps the best time to each destination');
$again = TerrainSandbox\BestTimes::load($times->save());
check($again->circuit('canyon', 5) === 160. && $again->journey('pass', 'F') === 410., 'Saved times read back');
check(TerrainSandbox\BestTimes::clock(252.314) === '4:12.31' && TerrainSandbox\BestTimes::clock(45.1) === '0:45.10',
	'Times read in minutes, seconds and hundredths');
$page = [];
$timed = new TerrainSandbox\FrontMenu(static function(string $command) use (&$page) {
	$page[] = $command;
	return $command === 'records-load' ? '{"circuits":{"canyon":{"3":95.5}}}' : null;
}, []);
check($page === [], 'The menu reads the times only when it wants them');
check($timed->recordTime(['kind' => 'circuit', 'level' => 'canyon', 'laps' => 3, 'seconds' => 90.]) && $page[0] === 'records-load'
	&& json_decode(substr($page[1], 13), true)['circuits']['canyon']['3'] === 90. && str_starts_with($page[1], 'records-save:'),
	'A new best is handed to the page to keep');
check(!$timed->recordTime(['kind' => 'circuit', 'level' => 'canyon', 'laps' => 3, 'seconds' => 91.]) && count($page) === 2,
	'A slower run is not');
$destinations = (new ReflectionMethod($timed, 'destinations'))->invoke($timed, ['picture' => ['journey' => ['nodes' => [
	'A' => ['exits' => ['B', 'C'], 'recipe' => ['preset' => 'heather-moor']], 'C' => ['exits' => [], 'recipe' => ['preset' => 'basalt-fjords']],
	'B' => ['exits' => [], 'recipe' => ['preset' => 'canyon']]]]]]);
check($destinations === ['B' => 'CANYON', 'C' => 'BASALT FJORDS'], 'A journey\'s destinations are its end landscapes, in order');

$journeyRun = new Session;
$journeyRun->timedRun = ['kind' => 'journey', 'level' => 'pass'];
$journeyRun->journeyClock = new TerrainSandbox\JourneyClock(10.);
$journeyRun->journeyClock->split = ['label' => 'Journey finish', 'at' => 380., 'seconds' => 370.];
(new ReflectionProperty($journeyRun, 'square'))->setValue($journeyRun, 'E');
$finishJourney = new ReflectionMethod($journeyRun, 'finishJourney');
$finishJourney->invoke($journeyRun);
check($journeyRun->takeFinishedRuns() === [['kind' => 'journey', 'level' => 'pass', 'destination' => 'E', 'seconds' => 370.]],
	'A journey the front menu started hands over the time to the destination it finished in');
$journeyRun->timedRun = null;
$finishJourney->invoke($journeyRun);
check($journeyRun->takeFinishedRuns() === [], 'A journey the menu did not start hands over nothing');

// A lobby that opens from a challenge or ghost link, without the menu's doing, moves the menu to its multiplayer
// screen. The title screen would start its demo there, and a demo playing under the lobby refuses the race.
$linked = new TerrainSandbox\FrontMenu(static function(string $command) {}, []);
$lobbyWorld = new Session;
$screen = static fn(): string => (new ReflectionProperty($linked, 'screen'))->getValue($linked);
$linked->lobbyOpened($lobbyWorld);
check(!$linked->shown, 'A lobby opened without the front menu leaves it away');
$linked->open($lobbyWorld, 'title');
check($screen() === 'title', 'The menu waits on its title');
$linked->lobbyOpened($lobbyWorld);
check($linked->shown && $screen() === 'lobby', 'A lobby opened from a link moves the menu to its multiplayer screen');
$linked->lobbyOpened($lobbyWorld);
check($screen() === 'lobby' && $lobbyWorld->demo->playhead === null, 'It stays there, with no demo playing');
$lobbyWorld->close();

// Before an online match each driver chooses a car on a screen of two halves: the host's on the left, the guest's
// on the right. Only the local driver's half answers the keys; the other shows what the page says the other chose.
$said = [];
$garageMenu = new TerrainSandbox\FrontMenu(static function(string $command) use (&$said) { $said[] = $command; },
	json_decode(file_get_contents(dirname(__DIR__) . '/assets/vehicles/cars.json'), true));
$garageWorld = new Session;
$screenOf = static fn(): string => (new ReflectionProperty($garageMenu, 'screen'))->getValue($garageMenu);
$press = static function(string $name) use ($garageMenu, $garageWorld): void {
	foreach(['left' => 'change', 'right' => 'change', 'confirm' => 'confirm', 'back' => 'back'] as $button => $method)
		if($button === $name) {
			$call = new ReflectionMethod($garageMenu, $method);
			$method === 'change' ? $call->invoke($garageMenu, $name === 'left' ? -1 : 1) : ($method === 'confirm' ? $call->invoke($garageMenu, $garageWorld) : $call->invoke($garageMenu));
		}
};
check($garageMenu->garagePick() === null, 'No choice is reported before the screen opens');
$garageMenu->garage(['side' => 'right', 'names' => ['ANNA', 'BEN'], 'seconds' => 20, 'picks' => ['left' => ['car' => 'mclaren-f1', 'ready' => true]]], $garageWorld, 'srt-viper');
check($garageMenu->shown && $screenOf() === 'garage' && in_array('front-menu:on', $said, true), 'The screen opens over a hidden menu');
check($garageMenu->garagePick() === ['car' => 'srt-viper', 'ready' => false], 'It starts on the car the driver last drove, not yet chosen');
$press('right');
$next = $garageMenu->garagePick()['car'];
check($next !== 'srt-viper' && $garageMenu->takeCar() === $next, 'Changing the car hands the new car to the game, which draws it on the grid');
$press('confirm');
check($garageMenu->garagePick() === ['car' => $next, 'ready' => true], 'Confirming says the car is chosen');
$press('right');
check($garageMenu->garagePick()['ready'] === false, 'A new car takes the choice back');
$press('confirm'); $press('back');
check($garageMenu->garagePick()['ready'] === false, 'Back takes the choice back too');
$garageMenu->garage(null, $garageWorld, 'srt-viper');
check(!$garageMenu->shown && $garageMenu->garagePick() === null && in_array('front-menu:off', $said, true), 'The page takes it down to start the race');
$garageMenu->garage(['side' => null, 'names' => ['ANNA', 'BEN'], 'seconds' => 20, 'picks' => []], $garageWorld, 'srt-viper');
check($garageMenu->garagePick() === null && (new ReflectionMethod($garageMenu, 'rows'))->invoke($garageMenu) === [], 'A spectator only watches');
$garageWorld->close();

echo "$checks front menu checks passed.\n";
