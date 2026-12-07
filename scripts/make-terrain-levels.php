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

use TerrainSandbox\{JourneyClimate, Session};

const FOOT = .3048;

/**
 * Circuits, by file name: the landscape preset, then whatever was changed from the Lab's defaults under
 * Roads → Circuit before finding. 'causeways' allows causeways. 'relief' is the minimum feature height difference
 * in feet. 'camera' is where the camera was moved to before finding, as the X and Z the Lab shows, in feet. 'raceLaps'
 * is Race laps, which a race begun by driving through the start gate runs; the front menu sets its own.
 *
 * A circuit's own sky and weather follow, as the Lab's Sky tab sets them once the road is paved. 'sky' holds the
 * settings changed there, with 'solarMinute' for Time of day in minutes after midnight. 'weather' holds the weather
 * controls changed. 'wet' and 'snow' are percentages of wetness and snow left on the ground, and 'layers' replaces
 * the landform's atmosphere layers.
 *
 * 'laps' sets the Lab's Lap sky and weather, by lap number. Each lap holds 'sky' and 'weather' changes from the
 * circuit's own look, and may hold 'first' with further changes for a lap begun in first place. 'spread' fits those
 * laps to the race actually run: the first opens it and the last closes it, whatever the number of laps chosen.
 */
$circuits = [
	'canyon' => ['preset' => 'canyon'],
	// Just after sunrise, at 06:42: a large low sun behind broken cloud and thin icy cloud, in thicker haze.
	'limestone' => ['preset' => 'limestone'
		, 'sky' => ['solarMinute' => 402, 'exposure' => .8, 'nightGlow' => .45, 'haze' => 1.21, 'diskSize' => 200]
		, 'weather' => ['coverage' => 38, 'iceCloud' => 18, 'sunHalo' => 145, 'sunRays' => 140, 'fogBanks' => 65, 'lampHalos' => 125]],
	// An evening race in clear air, lap by lap. The first lap is in low daylight at 17:00, so the land's colors show; the
	// race starts in it. The next is at sunset, 18:00. The last is full night at 21:00, under bright stars that twinkle
	// hard and fall often, and only a lap begun in first place has the northern lights, coming up warm. The laps are
	// spread over the race, so whatever the number of laps the first is daylight and the last is night. Driving through
	// the start gate runs three.
	'arctic-meltwater' => ['preset' => 'arctic-meltwater', 'causeways' => true, 'raceLaps' => 3
		, 'sky' => ['solarMinute' => 1020, 'exposure' => 1, 'haze' => 0, 'diskSize' => 200, 'moonPhase' => 26.7, 'moonGlow' => 56, 'moonHalo' => 100
			, 'starBrightness' => 162, 'starTwinkle' => 279, 'shootingStars' => 15]
		, 'weather' => ['milkyWay' => 55, 'rainbow' => 0, 'rainbowSecond' => 0, 'mist' => 0, 'mistRise' => .3, 'mistSeconds' => .3, 'mistNear' => 0]
		, 'laps' => [1 => [], 2 => ['sky' => ['solarMinute' => 1080, 'exposure' => 1.2]]
			, 3 => ['sky' => ['solarMinute' => 1260, 'exposure' => 1.5]
				, 'first' => ['sky' => ['aurora' => 75, 'auroraSkyDim' => 30, 'auroraWarmth' => 55]]]]
		, 'spread' => true],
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
	// Keeps its landform's own sky: a clear late morning with the sun 40 degrees up, and no weather.
	'tepui-highlands' => ['preset' => 'tepui-highlands'],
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
	// Snow falling from a broken sky in a 28 mph wind. The ground starts bare and whitens as the race goes on, and the
	// road takes no more than 40 percent. The wind carries the first snow across the road while it is still bare, in
	// faint wisps that grow as the cover builds.
	'mountain-ridges' => ['preset' => 'mountain'
		, 'weather' => ['coverage' => 65, 'kind' => 'snow', 'intensity' => 30, 'roadSnow' => 40, 'wind' => 28], 'snow' => 0],
	// Dusk, with the sun just down in the northwest: a bright twilight in heavy haze under a little cloud, the brightest
	// stars twinkling hard, a shower of 300 shooting stars a minute, and a huge moon just past full.
	'karst-bay' => ['preset' => 'karst-bay', 'causeways' => true, 'camera' => [6598, 76]
		, 'sky' => ['azimuth' => 221.2, 'elevation' => -3.2, 'exposure' => 2.1, 'skyLight' => .54, 'nightGlow' => .87, 'haze' => 2.47, 'diskSize' => 209
			, 'moonPhase' => 15.1, 'starBrightness' => 200, 'starTwinkle' => 250, 'shootingStars' => 300]
		, 'weather' => ['coverage' => 32, 'milkyWay' => 0]],
];
/** Each network row lists the left exit first. Weather targets are reached at the given percentage of the square. */
$journeys = [
	'tidewater-ascent' => [
		'network' => <<<'ROUTE'
			A coast seed="tideline-2" -> B,C
			B river-valley -> D,E
			C autumn-folds seed="hollow-2" -> E,F
			D wooded-foothills seed="cedar-bend-1"
			E basalt-fjords seed="inlet-3"
			F mountain seed="summit-2"
			ROUTE,
		'initial' => ['azimuth' => 112, 'elevation' => 23, 'coverage' => 28, 'wind' => 8, 'heading' => 115],
		'boundaries' => [
			'A' => [75 => ['coverage' => 18]],
			'B' => [80 => ['coverage' => 23, 'wind' => 6]],
			'C' => [80 => ['coverage' => 52, 'wind' => 17]],
			'D' => [80 => ['coverage' => 20, 'wind' => 14]],
			'E' => [80 => ['coverage' => 60, 'altitude' => 4500, 'kind' => 'rain', 'intensity' => 12]],
			'F' => [85 => ['coverage' => 72, 'altitude' => 5500, 'wind' => 23, 'kind' => 'snow', 'intensity' => 16]],
		],
	],
	'mesa-divide' => [
		'network' => <<<'ROUTE'
			A rolling-prairie -> B,C
			B high-desert-steppe -> D,E
			C canyon seed="canyon-road-2" -> E,F
			D yardang-desert seed="yardang-1"
			E painted-badlands seed="badland-1"
			F mountain seed="summit-9"
			ROUTE,
		'initial' => ['azimuth' => 242, 'elevation' => 32, 'coverage' => 16, 'wind' => 7, 'heading' => 245],
		'boundaries' => [
			'A' => [75 => ['coverage' => 22]],
			'B' => [80 => ['coverage' => 12, 'wind' => 12]],
			'C' => [80 => ['coverage' => 34, 'altitude' => 4500, 'wind' => 16]],
			'D' => [80 => ['coverage' => 12, 'wind' => 14]],
			'E' => [80 => ['coverage' => 38, 'altitude' => 4500, 'wind' => 18]],
			'F' => [85 => ['coverage' => 68, 'altitude' => 5000, 'kind' => 'rain', 'intensity' => 22, 'wind' => 20]],
		],
	],
	'highland-passage' => [
		'network' => <<<'ROUTE'
			A heather-moor seed="moorland-1" -> B,C
			B wooded-foothills seed="forest-pass-3" -> D,E
			C autumn-folds seed="hollow-3" -> E,F
			D canyon seed="cairn-rim"
			E basalt-fjords seed="fjord-3"
			F emerald-ridges seed="gale-ridge-1"
			ROUTE,
		'initial' => ['azimuth' => 205, 'elevation' => 18, 'coverage' => 48, 'wind' => 10, 'heading' => 250],
		'boundaries' => [
			'A' => [75 => ['coverage' => 40]],
			'B' => [80 => ['coverage' => 28, 'wind' => 8]],
			'C' => [80 => ['coverage' => 65, 'altitude' => 4500, 'kind' => 'rain', 'intensity' => 12]],
			'D' => [80 => ['coverage' => 24, 'altitude' => 4500]],
			'E' => [80 => ['coverage' => 64, 'altitude' => 4500, 'wind' => 17, 'kind' => 'rain', 'intensity' => 14]],
			'F' => [85 => ['coverage' => 76, 'altitude' => 4200, 'wind' => 26, 'kind' => 'rain', 'intensity' => 30]],
		],
	],
	'snowline-highway' => [
		'network' => <<<'ROUTE'
			A heather-moor seed="frost-heath" -> B,C
			B boreal-lakes seed="loon-lake" -> D,E
			C autumn-folds seed="north-ridge" -> E,F
			D wooded-foothills seed="spruce-road-3"
			E arctic-meltwater seed="braided-ice-2"
			F alaska-range seed="white-pass"
			ROUTE,
		'initial' => ['azimuth' => 145, 'elevation' => 13, 'coverage' => 30, 'iceCloud' => 20, 'wind' => 9, 'heading' => 315],
		'boundaries' => [
			'A' => [70 => ['coverage' => 36]],
			'B' => [75 => ['coverage' => 24, 'wind' => 6]],
			'C' => [75 => ['coverage' => 52, 'wind' => 18]],
			'D' => [80 => ['coverage' => 32, 'wind' => 8]],
			'E' => [80 => ['coverage' => 63, 'wind' => 13, 'kind' => 'snow', 'intensity' => 12]],
			'F' => [85 => ['coverage' => 78, 'wind' => 22, 'kind' => 'snow', 'intensity' => 29]],
		],
	],
	'monsoon-run' => [
		'network' => <<<'ROUTE'
			A rolling-prairie seed="paddy-plain" -> B,C
			B river-valley -> D,E
			C wooded-foothills seed="canopy-road" -> E,F
			D autumn-folds seed="leaf-road"
			E karst-bay seed="inlet-road-2"
			F rice-terraces seed="step-farms"
			ROUTE,
		'initial' => ['azimuth' => 128, 'elevation' => 39, 'coverage' => 37, 'wind' => 7, 'heading' => 165],
		'boundaries' => [
			'A' => [70 => ['coverage' => 43]],
			'B' => [75 => ['coverage' => 35, 'wind' => 5]],
			'C' => [75 => ['coverage' => 64, 'kind' => 'rain', 'intensity' => 13]],
			'D' => [80 => ['coverage' => 36, 'wind' => 8]],
			'E' => [80 => ['coverage' => 70, 'wind' => 12, 'kind' => 'rain', 'intensity' => 23]],
			'F' => [85 => ['coverage' => 84, 'wind' => 20, 'kind' => 'rain', 'intensity' => 37]],
		],
	],
	'salt-and-cinder' => [
		'network' => <<<'ROUTE'
			A salt-pans seed="playa" -> B,C
			B high-desert-steppe seed="sagebrush" -> D,E
			C red-mesas seed="escarpment" -> E,F
			D cinder-highlands seed="caldera-3"
			E canyon seed="red-gorge"
			F amber-dunes seed="dune-sea"
			ROUTE,
		'initial' => ['azimuth' => 253, 'elevation' => 21, 'coverage' => 8, 'wind' => 7, 'heading' => 265],
		'boundaries' => [
			'A' => [70 => ['coverage' => 11]],
			'B' => [75 => ['coverage' => 8, 'wind' => 11]],
			'C' => [75 => ['coverage' => 30, 'wind' => 17]],
			'D' => [80 => ['coverage' => 12, 'wind' => 14]],
			'E' => [80 => ['coverage' => 34, 'wind' => 16]],
			'F' => [85 => ['coverage' => 24, 'wind' => 25, 'blowSand' => 12]],
		],
	],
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
		+ (isset($circuit['relief']) ? ['circuitRelief' => $circuit['relief'] * FOOT] : [])
		+ (isset($circuit['raceLaps']) ? ['gateLaps' => $circuit['raceLaps']] : []);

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

	if(isset($circuit['laps']))
	{
		// Each lap's conditions are the circuit's own look with the lap's changes made in the Lab's Sky tab, so the
		// time of day sets the sun as the slider does. The circuit's own look is put back after.
		$conditions = fn() => JourneyClimate::conditions($session->weather->controls() + $session->settings);
		$own = $conditions();
		$restore = fn() => (fn() => $this->applyConditions($own))->call($session);
		$lapConditions = function(array $change) use ($session, $conditions): array {
			if(isset($change['sky'])) levelFrame($session, ['values' => $change['sky']]);
			if(isset($change['weather'])) levelFrame($session, ['actions' => [['type' => 'weather', 'controls' => $change['weather']]]]);
			return $conditions();
		};
		$rows = [];

		foreach($circuit['laps'] as $lap => $change)
		{
			$rows[$lap] = ['regular' => $lapConditions($change)];
			if(isset($change['first'])) $rows[$lap]['first'] = $lapConditions($change['first']);
			$restore();
		}

		levelFrame($session, ['actions' => [['type' => 'circuit-weather', 'generation' => $session->generation, 'laps' => $rows,
			'spread' => (bool)($circuit['spread'] ?? false)]]]);
	}

	$files['circuits/' . $id . '.json.gz'] = $session->save();
	fprintf(STDERR, "%s: %.1f miles\n", $id, $plan->length / 1609.344);
}

foreach($journeys as $id => $journey)
{
	if($wanted && !in_array($id, $wanted, true)) continue;

	// Build the highway, as Build and drive does in the Lab, then save from free flight.
	$session = new Session;
	$build = $journey;
	unset($build['initial'], $build['boundaries']);
	if(isset($journey['initial']))
	{
		// Anchor the sun in world space. Cloud cover, wind and precipitation carry the transitions.
		$initial = JourneyClimate::conditions($journey['initial'] + $session->weather->controls() + $session->settings);
		$build['climate'] = ['initial' => $initial, 'stages' => []];
		foreach($journey['boundaries'] as $square => $rows)
			foreach($rows as $at => $target)
				$build['climate']['stages'][$square][] = ['at' => $at, 'state' => $target + $initial];
	}
	levelFrame($session, ['actions' => [['type' => 'journey-build'] + $build]]);

	for($i = 0; ($session->preparingRoad() || !isset($session->landscape->recipe()['join'])) && $i < 400000; $i++) levelFrame($session);

	if($session->preparingRoad() || !isset($session->landscape->recipe()['join']) || $session->journeyPlan() !== ($build['network'] ?? null))
		throw new RuntimeException('The journey ' . $id . ' did not build.');

	levelFrame($session, ['actions' => ['fly']]);
	$save = $session->save();
	if($highways = $session->journeyHighways())
	{
		$world = json_decode($save, true, flags: JSON_THROW_ON_ERROR);
		$world['journeyWindows'] = $highways->packagedWindows();
		$save = json_encode($world, JSON_THROW_ON_ERROR);
	}
	$files['journeys/' . $id . '.json.gz'] = $save;
	$count = isset($build['network']) ? count($session->journeyNodes()) : 1 + count($build['destinations']);
	fprintf(STDERR, "%s: %d landscapes\n", $id, $count);
	$session->close();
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
