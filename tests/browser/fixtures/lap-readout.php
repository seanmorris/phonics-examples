<?php
declare(strict_types=1);

use TerrainSandbox\Session;

$root = dirname(__DIR__, 3);
require_once $root.'/packages/terrain-phonics/autoload.php';
require_once $root.'/games/terrain-sandbox/autoload.php';

// Record just the transition from lap two to lap three, with five seconds to watch the HUD.
$game = new Session(['worldSize'=>256, 'heightScale'=>0., 'detailAmplitude'=>0.]);
$game->mode = 'car';
$game->course->place('start', 'road', 0., 0., 0., 0., 3);
$game->course->place('checkpoint', 'road', 0., 0., 80., 0.);

$cross = static function(float $z, float $at) use ($game): void {
	$game->race->advance($game->course, [0.,0.,$z-1.], [0.,0.,$z+1.], $at-.5, 1., 'car', 1);
	$game->time = $at;
};

$cross(0., 1.);
$cross(80., 3.);
$cross(0., 5.);
$cross(80., 7.);
$game->demo->start($game);
$cross(0., 9.);
$game->demo->capture($game, true);
$game->time += 5.;
$game->demo->capture($game, true);
$game->demo->finish();
echo $game->demo->export();
