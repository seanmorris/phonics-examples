<?php
declare(strict_types=1);

use Phonics\Ecs\Registry;
use Phonics\Ecs\Scheduler;
use TerrainSandbox\Circuit;
use TerrainSandbox\CircuitDriver;
use TerrainSandbox\Race;
use TerrainSandbox\Session;

$root = dirname(__DIR__,3);
require_once $root.'/packages/terrain-phonics/autoload.php';
require_once $root.'/games/terrain-sandbox/autoload.php';

$registry = new Registry;
$game = new Session(['worldSize'=>512,'heightScale'=>0.,'detailAmplitude'=>0.,'waterLevel'=>-5.], systems:new Scheduler($registry));
$circuit = new Circuit([[-60,0],[-60,60],[60,60],[60,-60],[-60,-60]],-5.,10.);
$file = json_decode($game->save(),true);
$file['circuit'] = ['route'=>$circuit->export(),'variant'=>'dry'];
$file['course'] = $circuit->course($game->landscape,$game->gateShapes,1,false)->export();
$game->load(json_encode($file));
$game->input(['actions'=>['cpu-race']],1/60,1.);
$cpu = $registry->get(array_values($registry->query(CircuitDriver::class))[0],Race::class);
$gates = [$game->course->start()];
foreach($game->course->route() as $step) $gates[] = $game->course->gate($step['id']);

// Put the two clocks on opposite sides of the same finish without driving a full race in the browser.
foreach($gates as $i=>$g) {
	$x=sin($g['yaw']); $z=cos($g['yaw']);
	$from=[$g['x']-$x,$g['y'],$g['z']-$z]; $to=[$g['x']+$x,$g['y'],$g['z']+$z];
	$at=5.+2.*$i;
	$offset = $argv[1]==='first' ? .1 : -.1;
	$cpu->advance($game->course,$from,$to,$at+$offset-.5,1.,'car',0);
	$game->race->advance($game->course,$from,$to,$at-.5,1.,'car',0);
}
$game->time=$at;
$game->demo->start($game);
$game->time+=9.;
$game->demo->capture($game,true);
$game->demo->finish();
echo $game->demo->export();
