<?php
declare(strict_types=1);

/**
 * Record a race on a packaged circuit for games/terrain-sandbox/tests/races, driven by the game's CPU driver.
 *
 * The recording is what "Save recorded run" writes: the race as published and the driver's inputs. The tests replay
 * these to prove that a build still reproduces races published before it. Record one only to add a circuit or after
 * a deliberate change to the race physics, which also needs a new entry in CircuitOnline.
 *
 * Usage: php scripts/record-terrain-race.php <circuit id> <laps> <output.json.gz> [<tick>:<ticks>:<steer> ...]
 * Each extra argument takes the wheel from the driver: from that tick, for that many ticks, it holds full throttle
 * and that steering, then asks for a recovery to the road. That puts a spill and a recovery on the tape.
 */

$root = dirname(__DIR__);
require_once $root . '/packages/terrain-phonics/autoload.php';
require_once $root . '/games/terrain-sandbox/autoload.php';

use TerrainSandbox\{Circuit, CircuitDriver, CircuitTrial, MenuLevels, Session};

[, $id, $laps, $output] = $argv + [null, null, null, null];

if($output === null) { fwrite(STDERR, "Usage: php scripts/record-terrain-race.php <circuit id> <laps> <output.json.gz> [<tick>:<ticks>:<steer> ...]\n"); exit(2); }

$detours = [];

foreach(array_slice($argv, 4) as $detour)
{
	[$at, $ticks, $steer] = explode(':', $detour) + [null, null, null];
	$detours[] = [(int)$at, (int)$ticks, (float)$steer];
}

$session = new Session;
$session->load(json_encode(MenuLevels::document($root . "/games/terrain-sandbox/assets/circuits/$id.json.gz"), JSON_THROW_ON_ERROR));
$spec = $session->raceSpec((int)$laps);
$trial = $session->prepareTrial($spec);
$circuit = Circuit::import($spec['world']['circuit']['route'], $session->landscape->recipe()['worldSize'] / 2);
$driver = new CircuitDriver($circuit, $session->course, $session->landscape, 'hard');
$seen = [];

while($trial->race->state !== 'finished' && $trial->dnf === null)
{
	$car = $trial->car->state();
	$seen[$car['motion']] = ($seen[$car['motion']] ?? 0) + 1;
	$input = null;

	foreach($detours as [$at, $ticks, $steer])
	{
		if($trial->tick >= $at && $trial->tick < $at + $ticks) $input = CircuitTrial::controls(1., $steer, false, false, false);
		elseif($trial->tick === $at + $ticks) { $input = CircuitTrial::controls(0., 0., false, false, true); $driver->restart($car['x'], $car['z']); }
	}

	if($input === null)
	{
		[$pedal, $wheel, $handbrake, $nitrous] = $driver->controls($car, 1 / CircuitTrial::HZ, false);
		$input = CircuitTrial::controls($pedal, $wheel, $handbrake, $nitrous, false);
	}

	$trial->step($input);
}

if($trial->dnf !== null) { fwrite(STDERR, "The drive did not finish: {$trial->dnf}\n"); exit(1); }

$run = $trial->result();
$car = $trial->car->state();
file_put_contents($output, gzencode(json_encode(['spec' => $spec, 'run' => ['ticks' => $run['ticks'], 'inputs' => $run['inputs']]], JSON_THROW_ON_ERROR), 9));
printf("%s: %d laps, %d ticks (%.2f s), %d splits, %d recoveries, ticks by motion %s, %d bytes\n", $id, $laps, $run['ticks'], $run['ticks'] / 60,
	count($run['splits']), $car['recoveries'], json_encode($seen), filesize($output));
$session->close();
