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
 */
$circuits = [
	'canyon' => ['preset' => 'canyon'],
	'limestone' => ['preset' => 'limestone'],
	'arctic-meltwater' => ['preset' => 'arctic-meltwater', 'causeways' => true],
	'red-mesas' => ['preset' => 'red-mesas'],
	'salt-pans' => ['preset' => 'salt-pans'],
	'cinder-highlands' => ['preset' => 'cinder-highlands'],
	'river-valley' => ['preset' => 'river-valley', 'causeways' => true],
	'wooded-foothills' => ['preset' => 'wooded-foothills'],
	'chalk-headlands' => ['preset' => 'chalk-headlands', 'causeways' => true],
	'high-desert-steppe' => ['preset' => 'high-desert-steppe'],
	'tepui-highlands' => ['preset' => 'tepui-highlands'],
	// The Lab lists this landscape as Terrace Farms. Its preset keeps the ID it was made with.
	'terrace-farms' => ['preset' => 'rice-terraces', 'relief' => -40],
	'heather-moor' => ['preset' => 'heather-moor', 'relief' => 120],
	// At 100 feet with causeways off, the finder has no loop here.
	'autumn-folds' => ['preset' => 'autumn-folds', 'relief' => 100, 'causeways' => true],
	'yardang-desert' => ['preset' => 'yardang-desert', 'relief' => 100],
	'mountain-ridges' => ['preset' => 'mountain'],
	'karst-bay' => ['preset' => 'karst-bay', 'causeways' => true, 'camera' => [6598, 76]],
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
