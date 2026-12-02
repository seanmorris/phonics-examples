<?php
declare(strict_types=1);

require_once dirname(__DIR__,3).'/packages/terrain-phonics/autoload.php';
require_once dirname(__DIR__).'/autoload.php';

use TerrainSandbox\{Car,Circuit,CircuitDuel,CircuitTrial,DemoTape,Race,Session};

function check(bool $ok,string $message): void {
	if(!$ok) throw new RuntimeException($message);
}

function wreck(Session $s, Car $car, float $x, float $z, float $height = 160.): void {
	$l = $s->landscape;
	$site = $car->checkedSite($l,-5.,$x,$z,0.,[]);
	check($site !== null,'The test wreck has dry ground below it.');
	$car->spawn($site,$l,-5.);
	$p = $car->state();
	$p['y'] += $height;
	$p['roll'] = M_PI;
	$car->resume($p,[...$car->motion(),0.,0.,0.,0.,0.,0.],$l,-5.);
}

function crossStart(Session $s, Race $race): void {
	$g = $s->course->start();
	$dx = sin($g['yaw']); $dz = cos($g['yaw']);
	$race->advance($s->course,[$g['x']-$dx,$g['y'],$g['z']-$dz],[$g['x']+$dx,$g['y'],$g['z']+$dz],0.,1/60,'car',0);
	check($race->state === 'running','The clock is running before the wreck.');
}

$flat = ['worldSize'=>512,'heightScale'=>0.,'detailAmplitude'=>0.,'waterLevel'=>-5.];
$dt = 1/60;
$s = new Session($flat);
$s->landscape->queue(['type'=>'road','points'=>[[0,0,-95],[0,0,95]],'width'=>12.,'shoulder'=>2.,'material'=>'road']);
$s->landscape->commit();
$s->course->place('start','road',0,0,-50,0);
$s->course->place('checkpoint','road',0,0,50,0);
$s->mode = 'car';
crossStart($s,$s->race);
wreck($s,$s->car,28.,68.);
for($i=0;$i<239;$i++) $s->step($dt);
check($s->car->state()['recoveries']===0 && $s->car->state()['motion']==='tumbling','The race waits the full four seconds.');
$s->paused = true;
for($i=0;$i<60;$i++) $s->step($dt);
$s->paused = false;
$s->demo->start($s);
check($s->car->state()['recoveries']===0,'Pausing leaves a pending rescue pending.');
$s->step($dt);
$p = $s->car->state();
check($p['roadHold']===1.5 && $p['recoveries']===1 && abs($p['x'])<.01 && abs($p['z']-40.)<.01
	&& !$p['floodedHold'] && !$s->race->status($s->course,$s->time)['splits'],'The 240th tick returns the racer behind the owed checkpoint without scoring.');
$s->demo->capture($s,true);
for($i=0;$i<90;$i++) { $s->step($dt); $s->demo->capture($s); }
$s->demo->finish();
$file=$s->demo->export(); $tape=DemoTape::import($file);
check(strlen(base64_decode($tape->frame(0.)['events']['motion']))===108,'A demo retains the interrupted tumble timer.');
foreach([[.05,true],[.24,false],[.39,true],[1.52,true]] as [$at,$visible]) {
	$hold = $tape->frame($at)['vehicle']['roadHold'];
	check(Car::visibleDuringRecovery($hold,false)===$visible && Car::visibleDuringRecovery($hold,true),'The recorded chassis blinks only during the restart hold.');
}
check($s->car->state()['roadHold']===0.,'The hold expires after 90 ticks.');
if(getenv('TUMBLE_DEMO')) file_put_contents(getenv('TUMBLE_DEMO'),$file);
foreach(['demo-play',['type'=>'demo-seek','seconds'=>0.],'demo-take-control'] as $action) $s->input(['actions'=>[$action]],0.,1.);
$s->step($dt);
check($s->car->state()['roadHold']===1.5,'Taking control one tick before rescue preserves the elapsed tumble.');
$s->demo->finish();

// Crossing the pavement breaks a long roll into two independent off-road intervals.
wreck($s,$s->car,28.,10.,400.);
for($i=0;$i<180;$i++) $s->step($dt);
$s->car->translate([-28.,0.,0.],$s->landscape,-5.);
for($i=0;$i<80;$i++) $s->step($dt);
$s->car->translate([28.,0.,0.],$s->landscape,-5.);
for($i=0;$i<239;$i++) $s->step($dt);
check($s->car->state()['recoveries']===0,'Returning to the pavement resets a continuous tumble.');
$s->step($dt);
check($s->car->state()['recoveries']===1,'A second uninterrupted off-road spell can trigger a rescue.');
$s->close();

// The same hold applies to a wreck already resting roof-down on a journey. Free driving keeps local righting.
foreach([true,false] as $journey) {
	$s = new Session($flat + ($journey ? ['join'=>['span'=>16384,'destinations'=>[$flat]]] : []));
	$s->landscape->queue(['type'=>'road','points'=>[[-95,0,-20],[95,0,-20]],'width'=>12.,'material'=>'road']);
	$s->landscape->commit(); $s->mode = 'car';
	wreck($s,$s->car,30.,0.,1.13);
	for($i=0;$i<239;$i++) $s->step($dt);
	$p = $s->car->state();
	if($journey) {
		check($p['recoveries']===0 && $p['motion']==='overturned','A roof-down journey wreck waits for the highway rescue.');
		$s->step($dt); $p=$s->car->state();
		check($p['recoveries']===1 && $p['roadHold']===1.5 && abs($p['z']+20.)<.01 && abs($p['yaw']-M_PI/2)<.01,'A journey resumes facing along the nearest safe highway.');
	} else check(abs($p['z'])<2. && $p['roadHold']===0.,'Free driving rights the car where it landed.');
	$s->close();
}

$s = new Session($flat);
$circuit = new Circuit([[-60,0],[-60,60],[60,60],[60,-60],[-60,-60]],-5.,null);
$s->course = $circuit->course($s->landscape,$s->gateShapes,1,false);
$cpu = new CircuitDuel($circuit,$s->course,$s->landscape,'hard');
$cpu->stage($cpu->car->checkedSite($s->landscape,-5.,-60.,-14.,0.,[]),$s->landscape,-5.,0.);
crossStart($s,$cpu->race);
wreck($s,$cpu->car,1.,20.);
for($i=0;$i<240;$i++) $cpu->drive($dt,$s->landscape,-5.,false);
$p=$cpu->pose(.5);
check($p['recoveries']===1 && $p['roadHold']===1.5 && !$p['floodedHold'] && $cpu->motion->take()===null,'The independent CPU rejoins its natural circuit without a swept crossing.');
// A clean early landing on the tires stays under driver control.
wreck($s,$cpu->car,0.,0.,.4);
$p=$cpu->car->state(); $p['roll']=0.;
$cpu->car->resume($p,$cpu->car->motion(),$s->landscape,-5.);
for($i=0;$i<240;$i++) $cpu->drive($dt,$s->landscape,-5.,false);
check($cpu->car->state()['recoveries']===0 && $cpu->car->state()['motion']==='driving','Sticking a landing cancels the CPU rescue.');
$s->close();

// Hand-placed gates have no spline. The competitive trial and the verifier use a cleared gate.
$s = new Session($flat);
$s->course->place('start','road',0,0,-50,0);
$s->course->place('checkpoint','road',0,0,50,0);
$trial=new CircuitTrial($s->landscape,$s->course,-5.);
wreck($s,$trial->car,25.,70.);
for($i=0;$i<240;$i++) $trial->step(CircuitTrial::controls(0.,0.,false,false,false));
check($trial->race->state==='idle' && $trial->pose()[2]<-50. && $trial->pose()[6]===1.5,'After green, a wreck before the first crossing returns behind the start.');
crossStart($s,$trial->race); wreck($s,$trial->car,25.,70.);
for($i=0;$i<240;$i++) $trial->step(CircuitTrial::controls(0.,0.,false,false,false));
check($trial->pose()[6]===1.5 && abs($trial->pose()[0])<.01 && $trial->pose()[2]<=-49.9 && $trial->lastSplit===null,'A competitive rescue returns to the cleared approach and publishes its hold.');
$s->close();
echo "Off-road tumble timing, route placement, CPU, trial, and replay flicker passed.\n";
