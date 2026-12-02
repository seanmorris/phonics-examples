<?php
declare(strict_types=1);

$package = getenv('PHONICS_TERRAIN_ROOT') ?: dirname(__DIR__, 3) . '/packages/terrain-phonics';
require_once $package . '/autoload.php';
require_once dirname(__DIR__) . '/autoload.php';

use TerrainSandbox\BakedMesh;
use TerrainSandbox\MenuLaunch;
use TerrainSandbox\Session;

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if(!$condition) throw new RuntimeException($message);
}

/**
 * Run a launch to its end as the app does: one input a frame, road work between frames, and the prepared land
 * published once the session offers it.
 */
function launch(array $choice): array
{
	$session = new Session;
	$launch = new MenuLaunch($choice);
	$messages = [];

	for($i = 0; $i < 60000 && !$launch->done && $launch->error === null; $i++)
	{
		$session->input($launch->advance($session, 1 / 60) ?? [], 1 / 60, 16 / 9);
		if($session->preparingRoad()) $session->advanceRoadBetweenFrames();
		$land = $session->takeCandidate();
		if($land !== null) $session->publishLandscape($land);
		$messages[$launch->message] = true;
	}

	return [$session, $launch, array_keys($messages)];
}

// A circuit with a rival ends with both cars on the grid, the laps and pace as chosen.
[$session, $launch, $messages] = launch(['event' => 'circuit', 'preset' => 'limestone', 'laps' => 3, 'rival' => 'easy']);
$status = $session->status();
check($launch->done && $launch->error === null && $launch->world, 'A circuit launch finishes, and asks for the world once paving starts');
check($session->mode === 'car' && $session->cpuRace() !== null && $session->cpuDifficulty === 'easy' && $status['race']['laps'] === 3,
	'The player and an easy CPU car are on the grid for three laps');
check($session->landscape->recipe()['preset'] === 'limestone' && $status['circuit']['active'] !== null, 'The race is on the chosen landscape\'s paved circuit');
check($messages === ['BUILDING THE LAND', 'SURVEYING THE CIRCUIT', 'PAVING THE ROAD', 'TO THE GRID'], 'The loading screen names each step in order');
foreach($messages as $message) check(preg_match('/^[A-Z0-9 ]+$/', $message) === 1, 'Loading messages use only letters the menu font has');
$session->close();

// With no rival the car goes to the start line alone.
[$session, $launch] = launch(['event' => 'circuit', 'preset' => 'limestone', 'laps' => 1, 'rival' => null]);
check($launch->done && $session->mode === 'car' && $session->cpuRace() === null && $session->status()['race']['laps'] === 1,
	'A solo launch boards the car for one lap with no CPU race');
$session->close();

// A journey builds its joined landscapes and starts the drive.
[$session, $launch] = launch(['event' => 'journey', 'west' => 'rolling-prairie', 'destinations' => ['mountain']]);
check($launch->done && $session->mode === 'car' && isset($session->landscape->recipe()['join']), 'A journey launch ends in the car on a joined landscape');
$session->close();

// A track that ships with a save loads it instead of surveying, and still gets the chosen laps and pace.
$dir = dirname(__DIR__) . '/assets/menu/';
$catalog = json_decode(file_get_contents($dir . 'tracks.json'), true, flags: JSON_THROW_ON_ERROR);
foreach($catalog['circuits'] as $entry)
{
	[$session, $launch, $messages] = launch(['event' => 'circuit', 'preset' => $entry['preset'], 'laps' => 5, 'rival' => 'easy', 'save' => $dir . $entry['save']]);
	$status = $session->status();
	check($launch->done && $messages === ['LOADING'], $entry['name'] . ' starts from its save without a survey, under one steady message');
	check($session->mode === 'car' && $session->cpuRace() !== null && $session->cpuDifficulty === 'easy' && $status['race']['laps'] === 5
		&& $session->landscape->recipe()['preset'] === $entry['preset'], $entry['name'] . ' loads onto the grid with the chosen laps and rival');
	check(abs($status['circuit']['length'] / 1609.344 - $entry['miles']) < .06, $entry['name'] . ' loads the circuit the menu shows');
	$session->close();
}
foreach($catalog['journeys'] as $entry)
{
	[$session, $launch, $messages] = launch(['event' => 'journey', 'save' => $dir . $entry['save']] + array_intersect_key($entry, ['west' => 1, 'destinations' => 1]));
	check($launch->done && $session->mode === 'car' && isset($session->landscape->recipe()['join']) && $messages === ['LOADING'],
		$entry['name'] . ' starts its drive from its save without building the highway');
	$session->close();
}
// A save that will not load is set aside and the track is built from nothing.
$broken = tempnam(sys_get_temp_dir(), 'menu-save');
file_put_contents($broken, gzencode('{"schema":"something-else"}'));
$session = new Session;
$launch = new MenuLaunch(['event' => 'circuit', 'preset' => 'limestone', 'laps' => 2, 'rival' => null, 'save' => $broken]);
$messages = [];
for($i = 0; $i < 60000 && !$launch->done && $launch->error === null; $i++)
{
	// As the app does: a step the session refuses goes back to the launch.
	try { $session->input($launch->advance($session, 1 / 60) ?? [], 1 / 60, 16 / 9); }
	catch(Throwable $error) { $launch->rejected($error->getMessage()); }
	if($session->preparingRoad()) $session->advanceRoadBetweenFrames();
	$land = $session->takeCandidate();
	if($land !== null) $session->publishLandscape($land);
	$messages[$launch->message] = true;
}
unlink($broken);
check($launch->done && $session->mode === 'car' && isset($messages['SURVEYING THE CIRCUIT']) && $session->status()['race']['laps'] === 2,
	'A track whose save is unreadable is surveyed and still starts');
$session->close();

// A launch that cannot go on says why and stops. Here nothing publishes the paved land, so the grid never comes.
$launch = new MenuLaunch(['event' => 'circuit', 'preset' => 'limestone', 'laps' => 1, 'rival' => null]);
$session = new Session;
for($i = 0; $i < 60000 && $launch->error === null && !$launch->done; $i++)
	$session->input($launch->advance($session, $launch->world ? 1. : 1 / 60) ?? [], 1 / 60, 16 / 9);
check($launch->error === 'THAT TOOK TOO LONG' && !$launch->done && $launch->advance($session, 1.) === null, 'A launch whose step never finishes gives up');
$session->close();
// And here the session never surveys, so there is no circuit to pave.
$launch = new MenuLaunch(['event' => 'circuit', 'preset' => 'limestone', 'laps' => 1, 'rival' => null]);
$session = new Session;
for($i = 0; $i < 10 && $launch->error === null; $i++) $launch->advance($session, 1 / 60);
check($launch->error === 'NO CIRCUIT FOUND HERE', 'A launch with no circuit to pave says so');
$session->close();

// The baked catalog names real presets, and each relief's draw ranges fit its mesh.
$dir = dirname(__DIR__) . '/assets/menu/';
$catalog = json_decode(file_get_contents($dir . 'tracks.json'), true, flags: JSON_THROW_ON_ERROR);
check(count($catalog['circuits']) >= 2 && count($catalog['journeys']) >= 1, 'The menu has circuits and a journey to offer');
foreach([...$catalog['circuits'], ...$catalog['journeys']] as $entry)
{
	$data = gzdecode(file_get_contents($dir . $entry['mesh']), BakedMesh::MAX_BYTES);
	$header = unpack('Vvertices/Vindices', $data);
	check($data !== false && $header['vertices'] <= 65536 && $header['indices'] % 3 === 0, $entry['mesh'] . ' is a mesh BakedMesh can read');
	foreach(array_intersect_key($entry, ['terrain' => 1, 'edge' => 1, 'road' => 1]) as [$first, $count])
		check($first >= 0 && $count > 0 && $first + $count <= $header['indices'], $entry['mesh'] . ' has its draw ranges inside its indices');
	check(preg_match('/^[A-Z0-9 ]+$/', $entry['name'] . ($entry['first'] ?? '')) === 1, $entry['name'] . ' uses only letters the menu font has');
	foreach([$entry['preset'] ?? $entry['west'], ...($entry['destinations'] ?? [])] as $preset)
		check(in_array($preset, TerrainPhonics\Recipe::PRESETS, true), $preset . ' is a landscape preset');
}
foreach($catalog['circuits'] as $entry) check(isset($entry['road'], $entry['edge']) && $entry['miles'] > 1, $entry['name'] . ' shows its road and length');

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

echo "$checks front menu checks passed.\n";
