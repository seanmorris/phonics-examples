<?php
declare(strict_types=1);

use TerrainSandbox\Session;

$root = dirname(__DIR__, 3);
require_once $root.'/packages/terrain-phonics/autoload.php';
require_once $root.'/games/terrain-sandbox/autoload.php';

// A level, roof-first landing has the same outcome at every browser frame rate.
$game = new Session(['worldSize'=>512, 'heightScale'=>0., 'detailAmplitude'=>0., 'waterLevel'=>-5.]);
$game->mode = 'car';
$car = $game->car;
$ground = $game->landscape;
$car->spawn($car->checkedSite($ground, -5., 0., 0., 0., []), $ground, -5.);
$pose = $car->state();
$pose['y'] += 4.;
$pose['roll'] = M_PI;
$car->resume($pose, [...$car->motion(), 0., 0., 0., 0., 0., 0.], $ground, -5.);
$game->demo->start($game);
$game->step(1/60);
$game->demo->capture($game, true);
$game->demo->finish();
echo $game->demo->export();
