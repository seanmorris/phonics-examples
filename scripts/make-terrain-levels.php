<?php
declare(strict_types=1);

// Make the front menu's stock levels: sandbox saves, as the Lab's Save writes them, of each landscape with its
// circuit surveyed and paved, or of a built journey. Starting a level then loads its road instead of surveying it.
//
//   php scripts/make-terrain-levels.php            every level in the tables below
//   php scripts/make-terrain-levels.php canyon     only the levels named
//   php scripts/make-terrain-levels.php --check    fail if a level's file no longer matches what this makes
//
// The levels are files in games/terrain-sandbox/assets/circuits and assets/journeys, and the menu shows whatever is
// there, in the order of each directory's manifest.json. This tool is one way to make such a file. Saving from the
// Lab is the other. It is run by hand, not by the build, so a level replaced by hand stays as it was left.

$root = dirname(__DIR__);
require_once $root . '/packages/terrain-phonics/autoload.php';
require_once $root . '/games/terrain-sandbox/autoload.php';

use TerrainSandbox\Session;

const FOOT = .3048;

/**
 * Circuits, by file name: the landscape preset, then whatever was changed from the Lab's defaults under
 * Roads → Circuit before finding. 'causeways' allows causeways. 'relief' is the minimum feature height difference
 * in feet. 'camera' is where the camera was moved to before finding, as the X and Z the Lab shows, in feet.
 *
 * A circuit's own sky and weather follow, as the Lab's Sky tab sets them once the road is paved. 'sky' holds the
 * settings changed there, with 'solarMinute' for Time of day in minutes after midnight. 'weather' holds the weather
 * controls changed. 'wet' and 'snow' are percentages of wetness and snow left on the ground, and 'layers' replaces
 * the landform's atmosphere layers.
 */
$circuits = [
	'canyon' => ['preset' => 'canyon'],
	// Just after sunrise, at 06:42: a large low sun behind broken cloud and thin icy cloud, in thicker haze.
	'limestone' => ['preset' => 'limestone'
		, 'sky' => ['solarMinute' => 402, 'exposure' => .8, 'nightGlow' => .45, 'haze' => 1.21, 'diskSize' => 200]
		, 'weather' => ['coverage' => 38, 'iceCloud' => 18, 'sunHalo' => 145, 'sunRays' => 140, 'fogBanks' => 65, 'lampHalos' => 125]],
	// Dusk, at 18:45, in clear air: the northern lights coming up warm, a thin moon in its halo, and bright stars that
	// twinkle hard and fall often.
	'arctic-meltwater' => ['preset' => 'arctic-meltwater', 'causeways' => true
		, 'sky' => ['solarMinute' => 1125, 'exposure' => 1.5, 'haze' => 0, 'diskSize' => 200, 'moonPhase' => 26.7, 'moonGlow' => 56, 'moonHalo' => 100
			, 'aurora' => 75, 'auroraSkyDim' => 30, 'auroraWarmth' => 55, 'starBrightness' => 162, 'starTwinkle' => 279, 'shootingStars' => 15]
		, 'weather' => ['milkyWay' => 55, 'rainbow' => 0, 'rainbowSecond' => 0, 'mist' => 0, 'mistRise' => .3, 'mistSeconds' => .3, 'mistNear' => 0]],
	// Morning, at 07:40: a large sun low in thick violet haze under a pale sky, with thin cloud on a stiff wind. The
	// landform's dust layer is thinned from 0.05 to 0.02 per mile.
	'red-mesas' => ['preset' => 'red-mesas'
		, 'sky' => ['solarMinute' => 460, 'exposure' => .6, 'haze' => 5, 'hazeColor' => '#9949b6', 'skyColor' => '#92a9c8', 'diskSize' => 225]
		, 'weather' => ['coverage' => 15, 'iceCloud' => 9, 'wind' => 28, 'heading' => 60]
		, 'layers' => [['name' => 'Desert dust', 'color' => '#e0c0a0', 'bottom' => 0, 'top' => 1700 * FOOT, 'density' => .012427423844747, 'enabled' => true]]],
	// The landform's own afternoon sun under a paler sky, with a little cloud.
	'salt-pans' => ['preset' => 'salt-pans', 'sky' => ['skyColor' => '#5d7fb0', 'hazeColor' => '#d9b8cf'], 'weather' => ['coverage' => 18]],
	// Dusk, at 18:25, under a purple sky: a dry lightning storm in a dark, high, broken deck, with long yellow bolts that
	// light the land and loud thunder. A huge haloed moon rises as the sun sets, among bright, twinkling, falling stars.
	'cinder-highlands' => ['preset' => 'cinder-highlands'
		, 'sky' => ['solarMinute' => 1105, 'exposure' => 2.5, 'skyLight' => 3, 'nightGlow' => .99, 'skyColor' => '#7c5a8c', 'diskSize' => 300
			, 'horizonMagnification' => 200, 'moonPhase' => 14, 'moonGlow' => 94, 'moonHalo' => 177, 'starBrightness' => 174, 'starTwinkle' => 218
			, 'shootingStars' => 15]
		, 'weather' => ['coverage' => 56, 'altitude' => 9700, 'shadow' => 19, 'cloudLight' => 100, 'stormDark' => 100
			, 'sunRays' => 165, 'rayShadow' => 79, 'raySpread' => 140, 'rainbow' => 0, 'rainbowSecond' => 0
			, 'lightning' => 65, 'boltSeconds' => 1.6, 'flashLight' => 100, 'flashGlow' => 140, 'boltWidth' => 115, 'boltReach' => 150, 'boltColor' => '#eaff80'
			, 'thunder' => 150, 'thunderRoll' => 130, 'thunderStrike' => 2800, 'thunderCarry' => 2200, 'thunderMuffle' => 550, 'thunderBass' => 6.5]],
	// A morning sun shower: a low sun in the east-southeast, broken cloud, light rain on a soaked road, and a double
	// rainbow to the west-northwest. The Lab's sun azimuth counts from south through east: 0 is south and 90 is east.
	'river-valley' => ['preset' => 'river-valley', 'causeways' => true
		, 'sky' => ['azimuth' => 72, 'elevation' => 17]
		, 'weather' => ['coverage' => 52, 'kind' => 'rain', 'intensity' => 25, 'rainbow' => 150, 'sunRays' => 65], 'wet' => 100],
	// Late afternoon, at 16:13: a warm low sun from the west-southwest and bands of fair-weather cloud. The landform's
	// haze layer is made bluer and thickened from 0.07 to 0.12 per mile.
	'wooded-foothills' => ['preset' => 'wooded-foothills'
		, 'sky' => ['solarMinute' => 973, 'exposure' => 1.15, 'haze' => 1.2]
		, 'weather' => ['coverage' => 38, 'sunRays' => 130]
		, 'layers' => [['name' => 'Foothill haze', 'color' => '#a9c3dc', 'bottom' => 0, 'top' => 2200 * FOOT, 'density' => .12 / 1.609344, 'enabled' => true]]],
	// The landform's own bright, bleached day, a touch brighter, with a thin veil of icy cloud and a few wisps.
	'chalk-headlands' => ['preset' => 'chalk-headlands', 'causeways' => true
		, 'sky' => ['exposure' => 1.1], 'weather' => ['coverage' => 9, 'iceCloud' => 16, 'sunHalo' => 120]],
	// A moonless night, at 22:30: a strong Milky Way over bright, twinkling stars, with shooting stars every few
	// seconds and enough night glow to read the road.
	'high-desert-steppe' => ['preset' => 'high-desert-steppe'
		, 'sky' => ['solarMinute' => 1350, 'exposure' => 1.3, 'nightGlow' => .6, 'moonPhase' => 2, 'starBrightness' => 150, 'starTwinkle' => 60
			, 'shootingStars' => 17]
		, 'weather' => ['milkyWay' => 200]],
	// A tropical morning sun shower in thick mist: the sun in the east behind the start line, broken cloud, drizzle on a
	// soaked road, and a soft double rainbow ahead. The landform's mist layer is thickened from 0.16 to 0.45 per mile.
	'tepui-highlands' => ['preset' => 'tepui-highlands'
		, 'sky' => ['azimuth' => 85, 'elevation' => 28, 'exposure' => 1.05]
		, 'weather' => ['coverage' => 58, 'kind' => 'rain', 'intensity' => 15, 'rainbow' => 90, 'rainbowSecond' => 65
			, 'sunRays' => 45, 'rayShadow' => 56, 'raySpread' => 135, 'fogBanks' => 85], 'wet' => 100
		, 'layers' => [['name' => 'Cloud forest', 'color' => '#e2e7e6', 'bottom' => 0, 'top' => 2300 * FOOT, 'density' => .45 / 1.609344, 'enabled' => true]]],
	// The Lab lists this landscape as Terrace Farms. Its preset keeps the ID it was made with.
	// A golden evening: the landform's western sun lowered to 12 degrees and enlarged, a little cloud, and its valley
	// mist thickened from 0.12 to 0.25 per mile.
	'terrace-farms' => ['preset' => 'rice-terraces', 'relief' => -40
		, 'sky' => ['elevation' => 12, 'exposure' => 1.15, 'haze' => .9, 'diskSize' => 150, 'horizonMagnification' => 60]
		, 'weather' => ['coverage' => 32, 'sunRays' => 120, 'fogBanks' => 75]
		, 'layers' => [['name' => 'Valley mist', 'color' => '#dfe6e0', 'bottom' => 0, 'top' => 600 * FOOT, 'density' => .25 / 1.609344, 'enabled' => true]]],
	'heather-moor' => ['preset' => 'heather-moor', 'relief' => 120],
	// At 100 feet with causeways off, the finder has no loop here.
	// The landform's own clear day turned gold all over: its sun lowered to 18 degrees under a paler sky, with thicker
	// gold haze. The ridge haze layer is recolored gold and thickened from 0.12 to 0.16 per mile.
	'autumn-folds' => ['preset' => 'autumn-folds', 'relief' => 100, 'causeways' => true
		, 'sky' => ['elevation' => 18, 'exposure' => 1.05, 'haze' => 1.3, 'hazeColor' => '#f0cf8a', 'skyColor' => '#86a8cf']
		, 'layers' => [['name' => 'Blue ridge haze', 'color' => '#e3c98f', 'bottom' => 0, 'top' => 4000 * FOOT, 'density' => .16 / 1.609344, 'enabled' => true]]],
	// Snow falling from a broken sky in still air. The ground starts bare and whitens as the race goes on, and the road
	// takes no more than 40 percent. The wind stays under the 8 mph at which snow starts to blow across the pavement.
	'mountain-ridges' => ['preset' => 'mountain'
		, 'weather' => ['coverage' => 65, 'kind' => 'snow', 'intensity' => 30, 'roadSnow' => 40, 'wind' => 6], 'snow' => 0],
	// Dusk, with the sun just down in the northwest: a bright twilight in heavy haze under a little cloud, the brightest
	// stars twinkling hard, a shower of 300 shooting stars a minute, and a huge moon just past full.
	'karst-bay' => ['preset' => 'karst-bay', 'causeways' => true, 'camera' => [6598, 76]
		, 'sky' => ['azimuth' => 221.2, 'elevation' => -3.2, 'exposure' => 2.1, 'skyLight' => .54, 'nightGlow' => .87, 'haze' => 2.47, 'diskSize' => 209
			, 'moonPhase' => 15.1, 'starBrightness' => 200, 'starTwinkle' => 250, 'shootingStars' => 300]
		, 'weather' => ['coverage' => 32, 'milkyWay' => 0]],
];
/** Journeys, by file name: the landscape they start in and the ones they go on to, as Build and drive takes them. */
$journeys = [
	'prairie-mountain' => ['west' => 'rolling-prairie', 'destinations' => ['mountain']],
	'canyon-limestone' => ['west' => 'canyon', 'destinations' => ['limestone']],
];

$check = in_array('--check', $argv, true);
$wanted = array_values(array_filter(array_slice($argv, 1), static fn(string $argument): bool => !str_starts_with($argument, '--')));

if($unknown = array_diff($wanted, array_keys($circuits), array_keys($journeys))) throw new RuntimeException('No such level: ' . implode(', ', $unknown));

$directory = $root . '/games/terrain-sandbox/assets/';

/**
 * Give the sandbox one frame as the app does: an input, road work between frames, and the prepared land published
 * once the session offers it. No time passes, so the save holds the same weather and clock on every run.
 */
function levelFrame(Session $session, array $input = []): void
{
	$session->input($input, 0., 16 / 9);
	if($session->preparingRoad()) $session->advanceRoadBetweenFrames();
	$land = $session->takeCandidate();
	if($land !== null) $session->publishLandscape($land);
}

$files = [];

foreach($circuits as $id => $circuit)
{
	if($wanted && !in_array($id, $wanted, true)) continue;

	$session = new Session;
	levelFrame($session, ['actions' => [['type' => 'generate', 'preset' => $circuit['preset']]]]);

	// The finder looks for a feature near the camera.
	if(isset($circuit['camera']))
		levelFrame($session, ['actions' => [['type' => 'survey-view', 'camera' => [$circuit['camera'][0] * FOOT, $circuit['camera'][1] * FOOT, 60., 0., -20.]]]]);

	$values = (isset($circuit['causeways']) ? ['circuitCauseways' => (bool)$circuit['causeways']] : [])
		+ (isset($circuit['relief']) ? ['circuitRelief' => $circuit['relief'] * FOOT] : []);

	if($values) levelFrame($session, ['values' => $values]);

	levelFrame($session, ['actions' => ['circuit-find']]);

	for($i = 0; $session->findingCircuit() && $i < 400000; $i++) levelFrame($session);

	$plan = (fn() => $this->circuitPreview)->call($session) ?? throw new RuntimeException('No circuit on ' . $id . ': ' . (fn() => $this->message)->call($session));
	// Pave it, as choosing the dry course in the Lab does, and keep the result for Start to load.
	levelFrame($session, ['actions' => ['circuit-dry']]);

	for($i = 0; !$session->canRaceCpu() && $i < 400000; $i++) levelFrame($session);

	if(!$session->canRaceCpu()) throw new RuntimeException('The circuit on ' . $id . ' did not pave.');

	// The level's own sky and weather.
	if(isset($circuit['sky'])) levelFrame($session, ['values' => $circuit['sky']]);

	if(array_intersect_key($circuit, ['weather' => 1, 'wet' => 1, 'snow' => 1]))
	{
		$weather = ['type' => 'weather', 'controls' => $circuit['weather'] ?? [], 'resetGround' => true]
			+ (isset($circuit['wet']) ? ['wet' => $circuit['wet']] : []) + (isset($circuit['snow']) ? ['cover' => $circuit['snow']] : []);
		levelFrame($session, ['actions' => [$weather]]);
	}

	if(isset($circuit['layers'])) levelFrame($session, ['actions' => [['type' => 'atmosphere-layers', 'layers' => $circuit['layers']]]]);

	$files['circuits/' . $id . '.json.gz'] = $session->save();
	fprintf(STDERR, "%s: %.1f miles\n", $id, $plan->length / 1609.344);
}

foreach($journeys as $id => $journey)
{
	if($wanted && !in_array($id, $wanted, true)) continue;

	// Build the highway, as Build and drive does in the Lab, then save from free flight.
	$session = new Session;
	levelFrame($session, ['actions' => [['type' => 'journey-build'] + $journey]]);

	for($i = 0; ($session->preparingRoad() || !isset($session->landscape->recipe()['join'])) && $i < 400000; $i++) levelFrame($session);

	if($session->preparingRoad()) throw new RuntimeException('The journey ' . $id . ' did not build.');

	levelFrame($session, ['actions' => ['fly']]);
	$files['journeys/' . $id . '.json.gz'] = $session->save();
	fprintf(STDERR, "%s: %d landscapes\n", $id, 1 + count($journey['destinations']));
}

foreach($files as $name => $data)
{
	$path = $directory . $name;

	if($check)
	{
		// Compare what the file holds, since two zlib versions can pack the same bytes differently.
		$existing = is_file($path) ? file_get_contents($path) : false;

		if($existing === false || gzdecode($existing) !== $data) throw new RuntimeException('Remake ' . $name);
	}
	else file_put_contents($path, gzencode($data, 9));
}
