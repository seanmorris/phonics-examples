<?php
declare(strict_types=1);

require_once (getenv('PHONICS_TERRAIN_ROOT') ?: dirname(__DIR__,3).'/packages/terrain-phonics').'/autoload.php';
require_once dirname(__DIR__).'/autoload.php';

use TerrainSandbox\CircuitTrial;
use TerrainSandbox\CircuitOnline;
use TerrainSandbox\Session;

function check(bool $condition,string $message): void { if(!$condition) throw new RuntimeException($message); }
function rejected(Closure $operation): void {
	try { $operation(); } catch(InvalidArgumentException|RuntimeException $e) { return; }
	throw new LogicException('Invalid competitive race was accepted.');
}
$local = new Session(['worldSize'=>512,'heightScale'=>0,'detailAmplitude'=>0,'waterLevel'=>-5]);
$local->course->place('start','road',0,0,-50,0);
$local->course->place('checkpoint','road',0,0,0,0);
$local->course->place('finish','road',0,0,60,0);
$spec = $local->raceSpec();
foreach([0,-1,1.25,'3',21] as $bad) {
	$copy = $spec; $copy['laps']=$bad; rejected(fn()=>CircuitTrial::document($copy));
	$copy = $spec; $copy['world']['course']['gates'][0]['laps']=$bad; rejected(fn()=>CircuitTrial::document($copy));
}
$wrong = $spec; $wrong['simulator'] = str_repeat('0',64); rejected(fn()=>CircuitTrial::document($wrong));
$local->course->remove($local->course->finish()['id']);
$local->course->setLaps(0);
rejected(fn()=>$local->raceSpec());
check($local->raceSpec(2)['laps']===2 && $local->course->laps()===0,'A finite copy preserves offline endless mode.');
$local->driveTrial($spec);
check($local->checkpointReadout()===null,'A prepared online grid waits for its shared start signal.');
$local->rivalPose = $local->car->state();
$local->rivalMapLeg = [0,0];
$local->rivalPose['z'] += 2.;
check($local->mapDriverOrder()===[0,1], 'The opponent farther up the starting grid draws last.');
$local->rivalPose['z'] -= 4.;
check($local->mapDriverOrder()===[1,0], 'The player ahead on the grid draws last.');
foreach([3,2,1] as $number) {
	$local->showTrialBeat($number);
	$local->step(1/60);
	check($local->trial->tick===0 && $local->checkpointReadout()['numeral']===$number && abs($local->checkpointReadout()['age']-1/60)<1e-8,'The shared beat updates the HUD while the trial is stationary.');
}
$local->trial->running=true;
check($local->checkpointReadout()['title']==='GO!','The shared green starts the trial.');
for($i=0;$i<120;$i++) $local->step(1/60);
$local->input(['keys'=>['KeyW'=>true]],1/60,16/9);
for($i=0;$i<1800 && $local->race->state!=='finished';$i++) $local->step(1/60);
$run=$local->trial->result();
$local->rivalMapLeg = [2,-($run['ticks']-1)];
check($local->mapDriverOrder()===[0,1], 'An online photo finish uses the earlier official tick.');
$local->rivalMapLeg = [2,-($run['ticks']+1)];
check($local->mapDriverOrder()===[1,0], 'A later remote finish stays behind the local winner.');
$local->spectatorPose = $local->car->state();
$local->spectatorMapLeg = [1,0];
$local->rivalMapLeg = [1,1];
check($local->mapDriverOrder()===[0,1], 'A spectator sees the remote gate order even with coincident poses.');
check(count($run['splits'])===2 && $run['ticks']>20,'Normal session entry scored all gates.');
$remote=new Session;
$verify=static function(array $tape) use ($remote,$spec) {
	$trial=$remote->prepareTrial($spec);
	$job=$trial->verify($tape);
	foreach($job as $_) {}
	return $job->getReturn();
};
$result=$verify($run);
check($run['ticks']===$result['ticks'] && $run['splits']===$result['splits'],'Two drivers reproduce the same race.');
$prior=CircuitOnline::BEFORE_TUMBLE_GYRO;
$physics=CircuitOnline::SAME_PHYSICS[$prior] ?? $prior;
if($physics!==$spec['simulator']) {
	$older=$spec;
	$older['simulator']=$physics;
	check(CircuitTrial::document($older)===$older['world'],'A race published by a build with the same physics is accepted.');
	$job=$remote->prepareTrial($older)->verify($run);
	foreach($job as $_) {}
	check($job->getReturn()===$result,'A race published by a build with the same physics replays identically.');
	$older['world']['landscape']['recipe']['flipNorthSouth']=true;
	check(CircuitTrial::document($older)===$older['world'],'Same physics holds on reflected terrain too.');
}
$previous=CircuitOnline::BEFORE_ORIENTATION[$physics] ?? $physics;
if($previous!==$spec['simulator']) {
	$older=$spec;
	$older['simulator']=$previous;
	$older['world']['circuit']['route']['gateLayout']=2;
	check(CircuitTrial::document($older)===$older['world'],'An unflipped course with current gates remains compatible.');
	unset($older['world']['circuit']);
	$job=$remote->prepareTrial($older)->verify($run);
	foreach($job as $_) {}
	check($job->getReturn()===$result,'Pre-orientation ghosts reach the same finish tick.');
	$older['world']['landscape']['recipe']['flipNorthSouth']=true;
	rejected(fn()=>CircuitTrial::document($older));
}
if(isset(CircuitOnline::PREVIOUS_GATE_SIMULATORS[$previous])) {
	$older=$spec;
	$older['simulator']=CircuitOnline::PREVIOUS_GATE_SIMULATORS[$previous];
	$job=$remote->prepareTrial($older)->verify($run);
	foreach($job as $_) {}
	check($job->getReturn()===$result,'A published challenge from the previous gate layout replays identically.');
	$older['world']['circuit']['route']['gateLayout']=2;
	rejected(fn()=>CircuitTrial::document($older));
}
check($result['poses'][0][0]===0 && end($result['poses'])[0]===$run['ticks'],'Ghost spans the grid and finish.');
$bad=$run;$bad['ticks']--; $bad['inputs']=substr($bad['inputs'],0,-4);rejected(fn()=>$verify($bad));
$bad=$run;$bad['ticks']++; $bad['inputs'].='AAAA';rejected(fn()=>$verify($bad));
$bad=$run;$bad['inputs']=str_repeat('A',$bad['ticks']*4);rejected(fn()=>$verify($bad));
if(getenv('TERRAIN_RACE_FIXTURE')) file_put_contents(getenv('TERRAIN_RACE_FIXTURE'),json_encode(compact('spec','run'),JSON_THROW_ON_ERROR));
// The live trial and ghost verifier must roll the same way from the recorded three-byte input.
$local->driveTrial($spec); $local->trial->running=true;
$replay=$remote->prepareTrial($spec);
$pose=array_replace($replay->car->state(),['y'=>40.,'roll'=>.3]);
$motion=[...$replay->car->motion(),8.,2.,.25,3.,0.,0.];
$local->car->resume($pose,$motion,$local->landscape,$local->water->level());
$replay->car->resume($pose,$motion,$remote->landscape,$remote->water->level());
$local->input(['keys'=>['KeyA'=>true],'pad'=>[.5,0.,0.,0.,0.,1.,0]],1/60,16/9);
for($tick=0;$tick<60;$tick++) $local->step(1/60);
$inputs=base64_decode($local->trial->inputsSince(0),true);
check($inputs===str_repeat(CircuitTrial::controls(1.,.5,false,false,false),60),'A trial records the accelerator and analog roll while tumbling.');
foreach(str_split($inputs,3) as $input) $replay->step($input);
check($local->car->state()===$replay->car->state(),'A ghost reproduces the same tumble from the recorded stick.');
check($replay->car->state()['rpm']>7900.,'The recorded accelerator spins the engine in a modern challenge.');
foreach(['56192ab220ff3498f6ab28421bb80491224d92e913d7031ec80ee2e5728c0436',
	'5231d905ef579c13ca220ab536a5732db61f0ef16c80bd4671b2cd4ba9784493'] as $gyroBuild) {
	$previousTrial=$remote->prepareTrial(array_replace($spec,['simulator'=>$gyroBuild]));
	$previousTrial->car->resume($pose,$motion,$remote->landscape,$remote->water->level());
	foreach(str_split($inputs,3) as $input) $previousTrial->step($input);
	check($previousTrial->car->state()===$replay->car->state(),'Earlier gyro challenges retain their tumble model.');
}
$older=array_replace($spec,['simulator'=>$prior]);
$legacy=$remote->prepareTrial($older);
$legacy->car->resume($pose,$motion,$remote->landscape,$remote->water->level());
foreach(str_split($inputs,3) as $input) $legacy->step($input);
check($legacy->car->state()['rpm']===$pose['rpm'] && $legacy->car->motion()[23]>$replay->car->motion()[23],
	'The same tape on a published pre-gyro challenge uses its original tumble physics.');
$local->close();$remote->close();
echo "Circuit race creation, finite laps, fixed-step finish, ghost poses and invalid tapes passed.\n";
