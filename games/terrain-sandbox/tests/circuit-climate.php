<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/autoload.php';
require_once (getenv('PHONICS_TERRAIN_ROOT') ?: dirname(__DIR__,3).'/packages/terrain-phonics').'/autoload.php';

use Phonics\Ecs\{Registry,Scheduler};
use TerrainPhonics\Weather;
use TerrainSandbox\{Car,Circuit,CircuitClimate,Course,DemoTape,JourneyClimate,Race,RacerMotion,Session};

function check(bool $ok, string $why): void { if(!$ok) throw new RuntimeException($why); }
function cross(Race $race, Course $course, array $gate, float $time, int $boarding): void {
	[$dx,$dz] = [sin($gate['yaw']),cos($gate['yaw'])];
	$race->advance($course,[$gate['x']-$dx,$gate['y'],$gate['z']-$dz],
		[$gate['x']+$dx,$gate['y'],$gate['z']+$dz],$time,1/60,'car',$boarding);
}
function drive(Session $session, int $ticks, ?DemoTape $record = null): void {
	for($i=0; $i<$ticks; $i++) {
		$session->step(1/60);
		$record?->capture($session);
	}
}

$land = ['worldSize'=>512,'heightScale'=>0.,'detailAmplitude'=>0.,'waterLevel'=>-5.];
$session = new Session($land);
$base = JourneyClimate::conditions($session->weather->controls()+$session->settings);
$rain = ['azimuth'=>350.,'elevation'=>16.,'exposure'=>.75]+Weather::PRESETS['rain']+$base;
$snow = ['azimuth'=>10.,'elevation'=>-7.,'exposure'=>1.6]+Weather::PRESETS['snow']+$base;
$rows = [1=>['regular'=>$rain,'first'=>$snow], 2=>['regular'=>$rain], 35=>['regular'=>$snow]];
$ambient = fn()=>$base;
$older = array_diff_key($rain, Weather::EFFECT_LIMITS + ['sandColor'=>true]);
$legacy = CircuitClimate::read([1=>['regular'=>$older,'first'=>['blowSand'=>75.]+$older]],fallback:['sandColor'=>'#223344','iceCloud'=>73.]);
check($legacy->plan()[1]['regular']['iceCloud']===73. && $legacy->plan()[1]['first']['sandColor']==='#223344'
	&& $legacy->plan()[1]['first']['blowSand']===75.,'An older lap inherits the ambient effects and a leader inherits its regular lap defaults.');
$c = CircuitClimate::read($rows);
check($c->sample(4,false,0.,$ambient) === null,'Unconfigured laps leave the clock and environment alone.');
$c->sample(1,false,0.,$ambient);
$c->sample(1,false,2.,$ambient);
$c->sample(1,true,3.,$ambient);
$half = $c->sample(1,true,4.,$ambient);
check($half['azimuth'] === 0. && $half['intensity'] === 0.,'Lead changes cross north and change precipitation through dry weather.');
check($c->sample(1,false,4.,$ambient) === null,'Losing the lead midway starts from the current visible weather.');
check($c->sample(1,false,6.,$ambient)['kind'] === 'rain','The regular lap weather returns after a lead loss.');
check($c->sample(1,false,7.,$ambient) === null,'Stable conditions stop updating.');
$c->sample(35,true,9.,$ambient);
check($c->sample(35,true,11.,$ambient)['kind'] === 'snow','An endless course supports authored laps beyond the finite race limit.');
$c->sample(36,true,12.,$ambient);
check($c->sample(36,true,15.,$ambient) === $base && $c->ambient() === null,'A gap in the schedule restores the ambient settings.');
$day = ['elevation'=>20.]+$base; $dusk = ['elevation'=>0.]+$base; $night = ['elevation'=>-30.,'aurora'=>0.]+$base;
$spread = CircuitClimate::read([1=>['regular'=>$day],2=>['regular'=>$dusk],3=>['regular'=>$night,'first'=>['aurora'=>80.]+$night]],spread:true);
check($spread->row(1,3)['regular']['elevation'] === 20. && $spread->row(3,3)['regular']['elevation'] === -30.
	&& $spread->row(3,3)['first']['aurora'] === 80.,'A spread schedule plays as written in a race of its own length.');
check($spread->row(1,1)['regular']['elevation'] === 20. && $spread->row(2,2)['regular']['elevation'] === -30.
	&& $spread->hasFirst(2,2) && !$spread->hasFirst(1,2),'A shorter race opens on the first lap set and closes on the last.');
check($spread->row(2,5)['regular']['elevation'] === 10. && $spread->row(3,5)['regular']['elevation'] === 0.
	&& $spread->row(4,5)['regular']['elevation'] === -15. && $spread->row(4,5)['first']['aurora'] === 40.
	&& $spread->row(5,5)['regular']['elevation'] === -30.,'A longer race blends between the laps set either side.');
check($spread->row(2)['regular']['elevation'] === 0. && $spread->row(4) === null,'An endless race takes laps by number.');
check(array_keys($spread->shared(5)) === [1,2,3,4,5] && $spread->shared(2)[2]['regular']['elevation'] === -30.
	&& !isset($spread->shared(2)[2]['first']),'A shared race carries the schedule as stretched to its laps.');
check(CircuitClimate::read($spread->plan(),$spread)->spread() && !CircuitClimate::read($spread->plan(),$spread,spread:false)->spread(),
	'An edit keeps the spread unless it says otherwise.');
foreach([[-1=>['regular'=>$rain]],[1=>['first'=>$rain]],[1=>['regular'=>['elevation'=>91]+$snow]]] as $bad) {
	try { CircuitClimate::read($bad); throw new RuntimeException('Accepted invalid circuit weather.'); }
	catch(InvalidArgumentException) {}
}

$act = fn($op) => $session->input(['actions'=>[$op]],0.,1.);
$act(['type'=>'circuit-weather','generation'=>$session->generation,'laps'=>$rows]);
$session->course->place('start','road',0,0,-40,0,3);
$session->course->place('checkpoint','road',0,0,50,0);
$session->mode = 'car';
cross($session->race,$session->course,$session->course->start(),0.,0);
$tape = new DemoTape;
$tape->start($session);
drive($session,145,$tape);
check($session->weather->controls()['kind'] === 'snow' && $session->settings['elevation'] === -7.,'The solo driver counts as first on lap one.');
$tape->finish();
$demo = DemoTape::import($tape->export());
$frame = $demo->frame(2.3);
check($frame['world'] === 0 && $frame['events']['circuitLight']['exposure'] === 1.6
	&& $frame['events']['weather']['controls']['kind'] === 'snow','A recorded blend stays in one world and seeks to the correct light and weather.');
check($demo->frame(.1)['events']['circuitLight']['exposure'] !== 1.6,'Rewinding restores the earlier sky.');
$branch = new Session($land);
$branch->input(['actions'=>[['type'=>'demo-open','json'=>$tape->export()]]],0.,1.);
$branch->input(['actions'=>[['type'=>'demo-seek','seconds'=>2.2],'demo-take-control']],0.,1.);
drive($branch,2);
check($branch->weather->controls()['kind'] === 'snow' && $branch->circuitWeather()->ambient()['kind'] === $base['kind'],
	'Taking control of a recording retains its visible weather and its pre-race conditions.');
$branch->input(['actions'=>[['type'=>'weather','wet'=>25,'cover'=>12]]],0.,1.);
$branch->weather->soak(.9,$branch->time);
$branch->weather->cover(.7,$branch->time);
$branch->input(['actions'=>['race-reset']],0.,1.);
check($branch->weather->ground($branch->time) === [.25,.12], 'Restart restores the authored wetness and snow cover.');
drive($branch,1);
check($branch->weather->controls()['kind'] === $base['kind'],'A divergent run restores the original sky on restart.');
$save = $session->save();
$world = json_decode($save,true,flags:JSON_THROW_ON_ERROR);
check(count($world['circuitWeather']) === 3 && $world['settings']['elevation'] == $base['elevation']
	&& $world['weather']['controls']['kind'] === $base['kind'],'A save retains both variants and the ambient starting conditions.');
$spec = $session->raceSpec(2);
check(array_keys($spec['world']['circuitWeather']) === [1,2] && !isset($spec['world']['circuitWeather'][1]['first']),
	'Live and ghost specifications include only regular weather for the finite challenge.');
foreach([2,3] as $lap) {
	cross($session->race,$session->course,$session->course->gates()[1],$session->time,0);
	cross($session->race,$session->course,$session->course->start(),$session->time,0);
	drive($session,135);
	check($session->race->runningClock('car',$session->time)['lap'] === $lap,'The race advances at its own start gate.');
	check($session->weather->controls()['kind'] === ($lap === 2 ? 'rain' : $base['kind']),'The lap selects authored or ambient weather.');
}
$session->load($save);
check($session->circuitWeather()->hasFirst(1) && $session->weather->controls()['kind'] === $base['kind'],'Reopening starts a new race with its complete schedule.');
$invalid = $world; $invalid['circuitWeather'][2]['regular']['kind'] = 'sand';
try { $session->load(json_encode($invalid)); throw new RuntimeException('Accepted an invalid saved weather type.'); }
catch(InvalidArgumentException) {}
check($session->circuitWeather()->hasFirst(1),'A rejected file leaves the active schedule intact.');
$spec['world']['circuitWeather'][1]['first'] = $snow;
$session->driveTrial($spec);
check(!$session->circuitWeather()->hasFirst(1),'An imported competition cannot activate a private leader variant.');
$session->trial->running = true;
cross($session->race,$session->course,$session->course->start(),0.,0);
drive($session,145);
check($session->weather->controls()['kind'] === 'rain' && $session->settings['elevation'] === 16.,'A solo ghost challenger still sees the shared regular sky.');

$reference = $spec; unset($reference['world']['circuitWeather']);
$dryTrial = new Session($land); $dryTrial->driveTrial($reference);
$wetTrial = new Session($land); $wetTrial->driveTrial($spec);
foreach([$wetTrial,$dryTrial] as $run) {
	$run->trial->running = true;
	$run->input(['keys'=>['KeyW'=>true]],0.,1.);
	drive($run,360);
}
check($wetTrial->weather->controls()['kind'] === 'rain' && $dryTrial->weather->controls()['kind'] === $base['kind'],
	'The two trials actually render different weather.');
check($wetTrial->trial->pose() === $dryTrial->trial->pose() && $wetTrial->trial->lastSplit === $dryTrial->trial->lastSplit,
	'The same multiplayer inputs yield identical car poses and checkpoint timing with and without weather.');

$registry = new Registry;
$duel = new Session($land,systems:new Scheduler($registry));
$circuit = new Circuit([[-60,0],[-60,55],[-45,70],[45,70],[60,55],[60,-55],[45,-70],[-45,-70],[-60,-55]],-5.,10.);
$file = json_decode($duel->save(),true);
$file['circuit'] = ['route'=>$circuit->export(),'variant'=>'dry'];
$file['course'] = $circuit->course($duel->landscape,$duel->gateShapes,3,false)->export();
$file['circuitWeather'] = $rows;
$file['circuitWeather'][2]['first'] = $snow;
$duel->load(json_encode($file));
$duel->input(['actions'=>['cpu-race']],0.,1.);
drive($duel,190);
[$player,$opponent] = $registry->query(Car::class);
$crossNext = function(int $id) use ($duel,$registry) {
	$race = $registry->get($id,Race::class);
	cross($race,$duel->course,$race->nextGate($duel->course),$duel->time,$registry->get($id,RacerMotion::class)->boarding);
};
$crossNext($player);
$crossNext($player);
drive($duel,134);
check($duel->cpuRace()['place'] === 1 && $duel->weather->controls()['kind'] === 'snow','The player leading the CPU gets first-place weather.');
$rival = $registry->get($opponent,Race::class);
for($i=0; $i<8 && ($rival->runningClock('car',$duel->time)['lap'] ?? 0)<2; $i++) $crossNext($opponent);
drive($duel,145);
check($duel->cpuRace()['place'] === 2 && $duel->weather->controls()['kind'] === 'snow','A lap begun in first keeps its first-place weather after a CPU takes the lead.');
$crossNext($opponent);
for($i=0; $i<8 && ($duel->race->runningClock('car',$duel->time)['lap'] ?? 0)<2; $i++) $crossNext($player);
drive($duel,145);
check($duel->cpuRace()['place'] === 2 && $duel->weather->controls()['kind'] === 'rain','A lap begun behind the CPU has the regular weather.');
$crossNext($player);
$crossNext($player);
drive($duel,145);
check($duel->cpuRace()['place'] === 1 && $duel->weather->controls()['kind'] === 'rain','Taking the lead mid-lap keeps the regular weather until the next lap.');
$duel->input(['actions'=>[['type'=>'weather','wet'=>25,'cover'=>12]]],0.,1.);
$duel->weather->soak(.9,$duel->time);
$duel->weather->cover(.7,$duel->time);
$duel->input(['actions'=>['race-reset']],0.,1.);
check($duel->weather->ground($duel->time) === [.25,.12], 'Restart restores the authored wetness and snow cover.');
drive($duel,1);
check($duel->race->state === 'idle' && $duel->weather->controls()['kind'] === $base['kind'],'Restarting from the grid restores the ambient conditions.');
unset($file['circuitWeather']);
$duel->load(json_encode($file));
check($duel->circuitWeather() === null,'A legacy landscape clears a previous lap schedule.');
echo "Circuit lap weather, lead changes, saving, demo seeking and shared races passed.\n";
