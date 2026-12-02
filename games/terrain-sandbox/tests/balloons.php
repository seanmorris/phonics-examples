<?php
declare(strict_types=1);

use TerrainPhonics\Landscape;
use TerrainSandbox\BalloonPractice;
use TerrainSandbox\BeachBalls;
use TerrainSandbox\Jet;
use TerrainSandbox\FlightTrails;
use TerrainSandbox\Session;
use TerrainSandbox\VehicleModel;

require_once dirname(__DIR__, 3) . '/packages/terrain-phonics/autoload.php';
require_once dirname(__DIR__) . '/autoload.php';

$checks = 0;
function check(bool $ok, string $message): void
{
	global $checks;
	$checks++;
	if(!$ok) throw new RuntimeException($message);
}

function bursts(FlightTrails $trails): array
{
	$points = [];
	foreach(str_split($trails->instances(),FlightTrails::STRIDE) as $bytes)
	{
		$record = array_values(unpack('g*',$bytes));
		if($record[8] === 2.0) $points[] = array_slice($record,0,3);
	}
	return $points;
}

$recipe = ['worldSize'=>16384, 'heightScale'=>0, 'detailAmplitude'=>0];
$land = new Landscape($recipe);
$pose = ['x'=>0, 'y'=>100, 'z'=>0, 'speed'=>140, 'yaw'=>0, 'pitch'=>0, 'roll'=>0];
foreach([[0,0,0],[1,.54,-.78],[-2,1.56,2.4],[3,-.4,M_PI]] as [$yaw,$pitch,$roll])
{
	$p = array_replace($pose, compact('yaw','pitch','roll'));
	$eye = Jet::cockpit($p);
	[$nose,$right,$up] = $eye->basis();
	$model = VehicleModel::basis($p);
	foreach(['x','y','z'] as $i=>$axis)
	{
		check(abs($nose[$i]-$model[6+$i]) < 1e-9 && abs($right[$i]+$model[$i]) < 1e-9
			&& abs($up[$i]-$model[3+$i]) < 1e-9, 'Cockpit follows all three model axes');
		check(abs($eye->position[$i]-($p[$axis]+4.6*$nose[$i]+.85*$up[$i])) < 1e-9, 'Canopy offset follows bank');
	}
	$mounts = new BalloonPractice;
	foreach([0,1] as $slot)
	{
		$mounts->step(1/60,$pose,true,false,$land,0,false,previousPose:$p);
		$shot = end($mounts->shots);
		$attached = Jet::projectileMount($p,$slot);
		$world = [$attached['x'],$attached['y'],$attached['z']];
		check($shot['previous'] === $world, 'A banked release starts at the last attached position');
		foreach(['x','y','z'] as $i=>$axis)
			check(abs($world[$i] - ($p[$axis]+($slot === 0 ? -2.65 : 2.65)*$right[$i]-.62*$up[$i]-.45*$nose[$i])) < 1e-8,
				'Each mount follows the aircraft body under its own wing');
	}
}
$trails = new FlightTrails;
$dt = 1/60;
$clipped = array_replace($pose,['roll'=>.9]);
$trails->step($dt,$clipped,$clipped);
check(!$trails->active(), 'A bank without turning load leaves no vapor');
$turn = array_replace($clipped,['yaw'=>.01,'z'=>2.3]);
$trails->step($dt,$clipped,$turn);
$segments = str_split($trails->instances(),FlightTrails::STRIDE);
check(count($segments) === 2, 'A loaded bank emits a trail from each wing');
$ends = array_map(static fn($bytes)=>array_values(unpack('g*',$bytes)), $segments);
check(abs(hypot($ends[0][0]-$ends[1][0],$ends[0][1]-$ends[1][1]) - 8.34) < 1e-4
	&& $ends[0][1] > $ends[1][1] && abs($ends[1][2] + 2.16) < 1e-4,
	'Vapor starts at the two banked mesh wingtips');
check(abs($trails->timeAt(.5) - 1.5*$dt) < 1e-9, 'Birth times follow fixed-step interpolation');
for($i=0; $i<100; $i++) $trails->step($dt,$pose,$pose);
check(!$trails->active(), 'Old wingtip vapor dissipates after leveling out');
$smoke = new BalloonPractice;
$smoke->place(0,36,100,$land,0);
for($i=0; $i<8; $i++)
{
	$trails->step($dt,$pose,$pose);
	$smoke->step($dt,$pose,$i === 0,false,$land,0,true,$trails);
}
check($smoke->hits === 1 && !$smoke->shots && $trails->active(), 'Smoke lingers after the projectile pops a balloon');
$impact = bursts($trails);
check(count($impact) === 1 && $impact[0][2] < 36
	&& abs(($impact[0][0]/6.7)**2 + (($impact[0][1]-100)/10)**2 + (($impact[0][2]-36)/6.7)**2 - 1) < 1e-5,
	'One burst appears on the near surface of the popped balloon');
$blast = $trails->blasts(1.);
check(count($blast) === 1 && $blast[0][4] === false && abs($blast[0][1] - $impact[0][1]) < 1e-4,
	'The blast renderer gets the balloon pop where it happened, not as a car hit');
$first = array_values(unpack('g*',substr($trails->instances(),0,FlightTrails::STRIDE)));
check($first[8] === 1.0 && abs($first[2] + 2.45) < 1e-4 && abs($first[0]-2.65) < 1e-4 && $first[6] > $first[2],
	'Smoke starts at the tail of the projectile on the left wing');
// Long enough for the blast's last smoke to fade.
for($i=0; $i<ceil((FlightTrails::BLAST_LIFE + .1)/$dt); $i++)
{
	$trails->step($dt,$pose,$pose);
	$smoke->step($dt,$pose,false,true,$land,0,true,$trails);
}
check(!$trails->active(), 'Exhaust expires completely and held Vulcan fire produces no smoke');

$fire = static function(array $flight, float $water, bool $tracer = false) use ($dt,$land): array {
	$range = new BalloonPractice;
	$effects = new FlightTrails;
	for($i = 0; $i < 220; $i++)
	{
		$effects->step($dt,$flight,$flight);
		$range->step($dt,$flight,$i === 0 && !$tracer,$i === 0 && $tracer,$land,$water,false,$effects);
		if(!$range->shots) break;
	}
	return bursts($effects);
};
$dive = array_replace($pose,['pitch'=>-.5]);
foreach([-10,25] as $water)
{
	$impact = $fire($dive,$water);
	$surface = max(0,$water);
	$mount = Jet::projectileMount($dive,0);
	$z = $mount['z'] + ($surface-$mount['y'])/tan($dive['pitch']);
	check(count($impact) === 1 && abs($impact[0][1]-$surface) < .001 && abs($impact[0][2]-$z) < .001,
		'A surface impact bursts at the intersection within the step');
}
check(!$fire($pose,-10) && !$fire(array_replace($pose,['z'=>8188]),-10) && !$fire($dive,-10,true),
	'Expiry, map exits and tracer contacts leave no projectile burst');

foreach([[0,1700], [350,50]] as [$x,$z])
{
	$visible = new BalloonPractice;
	$visible->place($x,$z,100,$land,0);
	for($i = 0; $i < 45; $i++) $visible->step(1/60,$pose,false,false,$land,0,true);
	check($visible->status()['visible'] && $visible->status()['lockProgress'] === 0.0,
		'A visible balloon outside lock range or outside the ring leaves the diamond hidden');
}

$range = new BalloonPractice;
$tick = static function(int $steps, bool $launch = false, bool $gun = false) use ($range,$pose,$land): void {
	for($i=0; $i<$steps; $i++) $range->step(1/60,$pose,$launch && $i === 0,$gun,$land,0,true);
};
$tick(1,true);
check($range->status()['ready'] === 1 && reset($range->shots)['target'] === null, 'Can launch with no target');
check($range->readySlots() === [1], 'Launching from the left wing leaves the right wing loaded');
$tick(30); $tick(1,true); $tick(1,true);
check($range->readySlots() === [] && $range->status()['ready'] === 0 && count($range->shots) === 2, 'Two independently expended charges');
$tick(149);
check($range->readySlots() === [0] && $range->status()['ready'] === 1, 'Left wing refills ahead of the right');
$tick(32);
check($range->readySlots() === [0,1] && $range->status()['ready'] === 2, 'Both wing mounts refill');
$range->reset();
$range->place(0,150,100,$land,0);
$range->place(0,200,100,$land,0);
$range->cycle();
$tick(8);
check(!$range->status()['locked'] && $range->status()['visible']
	&& abs($range->status()['lockProgress'] - 8/18) < 1e-6, 'HUD acquisition uses the actual lock dwell');
$tick(14);
check($range->status()['locked'] && $range->status()['lockProgress'] === 1.0, 'The diamond arrives at lock');
$range->cycle();
check(!$range->status()['locked'] && $range->status()['lockProgress'] === 0.0, 'A target change restarts acquisition');
$tick(20); $tick(1,true);
check(reset($range->shots)['target'] === $range->status()['selected'], 'Launched projectile remembers the locked balloon');
$tick(24);
check($range->hits === 1 && count($range->targets()) === 1, 'Nearer balloon intercepts the shot aimed past it');
$tick(30,false,true);
check($range->hits === 2 && $range->status()['ready'] === 1, 'Held Vulcan pops the second balloon independently');
check(count($range->export()) === 2, 'Popping preserves authored placements');
$range->reset();
check(count($range->targets()) === 2 && !$range->shots, 'Reset restores targets and clears shots');
check($range->remove([0,100,0],[0,0,1],160) && count($range->targets()) === 1, 'Removal picks the nearest balloon');
check(!$range->remove([0,100,0],[0,0,1],10), 'Solid foreground clips an editor pick');
$range->refit($land,40);
check(array_values($range->targets())[0][1] === 140.0, 'Changing water level refits an authored placement');
check($range->start($pose,$land,0), 'Quick practice places a balloon');
$point = $range->targets()[$range->status()['selected']];
$bearing = atan2($point[0],$point[2]);
$tick(24);
check(abs(rad2deg($bearing)) >= 29.99 && !$range->status()['locked'], 'Starting practice requires a turn');
// Approach the selected balloon, turn onto it and pop it from inside the lock range.
$approach = array_replace($pose,['x'=>$point[0]-700*sin($bearing),'y'=>$point[1],
	'z'=>$point[2]-700*cos($bearing),'yaw'=>$bearing]);
for($i=0; $i<110; $i++) $range->step(1/60,$approach,$i === 24,false,$land,0,true);
check($range->hits === 1, 'Quick-practice shot pops the transient balloon');
for($i=0; $i<60; $i++) $range->step(1/60,$approach,false,false,$land,0,true);
check(count($range->targets()) === 2 && count($range->export()) === 1, 'Practice replaces its balloon without adding it to saves');
$next = $range->targets()[$range->status()['selected']];
$nextBearing = atan2($next[0]-$approach['x'],$next[2]-$approach['z']);
check(sin($nextBearing-$bearing)*sin($bearing) < 0, 'The replacement favors the other side of the new heading');

$open = new Landscape(array_replace($recipe,['worldSize'=>32768]));
$practice = new BalloonPractice;
foreach([[0,0,0,0],[0,0,1.8,2.2],[16380,16380,M_PI/4,0],[-16380,-16380,-3*M_PI/4,0]] as [$x,$z,$yaw,$pitch])
{
	$flight = array_replace($pose,compact('x','z','yaw','pitch'));
	check($practice->start($flight,$open,200), 'Practice finds an approach even from an outward-facing map corner');
	[$bx,$by,$bz] = $practice->targets()[$practice->status()['selected']];
	$distance = hypot($bx-$x,$bz-$z);
	check($distance >= 1799.99 && $distance <= 3200.01, 'Full-size landscapes give the pilot a long approach');
	check(max(abs($bx),abs($bz)) <= 16384-160 && $by >= 280, 'The balloon clears the shoreline and map edge');
	if($x === 0)
	{
		$heading = $yaw + ($pitch > M_PI/2 ? M_PI : 0);
		$angle = rad2deg(acos(cos(atan2($bx-$x,$bz-$z)-$heading)));
		check($angle >= 29.99 && $angle <= 75.01, 'Off-axis bearings follow the horizontal nose direction even past vertical');
	}
}
$open->close();
$small = new Landscape(array_replace($recipe,['worldSize'=>128]));
check($practice->start($pose,$small,0), 'Practice scales down on a compact map');
[$x,,$z] = $practice->targets()[$practice->status()['selected']];
check(hypot($x,$z) > 28 && max(abs($x),abs($z)) <= 57, 'The compact approach fits the map and balloon envelope');
$small->close();

// A real heightfield edit blocks sight and both kinds of shot along the same segment.
$ridge = new Landscape($recipe);
$ridge->queue(['type'=>'raise','x'=>0,'z'=>190,'radius'=>70,'amount'=>260]);
$ridge->commit();
$hidden = new BalloonPractice;
$hidden->place(0,360,100,$ridge,0);
for($i=0; $i<120; $i++) $hidden->step(1/60,$pose,$i === 30,$i < 40,$ridge,0,true);
check(!$hidden->status()['locked'] && !$hidden->status()['visible'], 'A ridge conceals the targeting box and interrupts dwell');
check($hidden->hits === 0 && !$hidden->shots, 'Both kinds of shot stop at the ridge');
$ridge->close();
$range->refit($land,200);
check(min(array_column($range->targets(),1)) >= 216, 'Raising the water keeps practice and authored balloons above the surface');

$session = new Session($recipe);
$session->camera->position = [0,200,0]; $session->camera->pitch = -1.5;
$input = static fn(array $controls) => $session->input($controls,1/60,16/9);
$input(['values'=>['tool'=>'balloon','balloonAltitude'=>65], 'clicks'=>[[.5,.5]]]);
for($i=0; $i<200 && $session->picking; $i++) $input([]);
check($session->balloons->status()['placements'] === 1, 'Placement works through the ground picker');
$saved = json_decode($session->save(),true,flags:JSON_THROW_ON_ERROR);
$session->load(json_encode($saved,JSON_THROW_ON_ERROR));
check($session->balloons->export() == $saved['balloons'], 'Placements round-trip through landscape files');
$bad = array_replace($saved,['balloons'=>[[0,0,0]]]);
try { $session->load(json_encode($bad,JSON_THROW_ON_ERROR)); throw new RuntimeException('Invalid save accepted'); }
catch(InvalidArgumentException) { check($session->balloons->export() == $saved['balloons'], 'Invalid load leaves the active range intact'); }
$clamped = $saved;
$clamped['settings']['waterLevel'] = 10001;
$session->load(json_encode($clamped,JSON_THROW_ON_ERROR));
check(array_values($session->balloons->targets())[0][1] === 10065.0, 'Loaded balloons follow the applied water level');
unset($saved['balloons']);
$session->load(json_encode($saved,JSON_THROW_ON_ERROR));
check(!$session->balloons->targets(), 'Older saves open with an empty balloon list');
$input(['actions'=>['jet','jet-view','balloon-practice','jet-launch']]);
$session->step(1/60);
check($session->jetView === 'cockpit' && $session->balloons->status()['ready'] === 1, 'Jet controls work through the session');
$input(['actions'=>['pause','jet-launch']]);
$frozen = $session->balloons->status();
$session->step(1/60);
check($session->balloons->status() === $frozen, 'Pause freezes shots, dwell, respawn and recharge');
$input(['actions'=>['fly']]);
check(!$session->balloons->shots && !$session->balloons->status()['practice'], 'Leaving the F5 clears transient flight state');
$input(['actions'=>['beach-ball-spawn']]);
$balls=$session->balloons->beachBalls->states();
check(count($balls)===1,'Explore spawns a ball outside the jet.');
$session->load($session->save());
check($balls==$session->balloons->beachBalls->states(),'The beach ball round-trips through a landscape file.');
foreach([true,false] as $gun) {
	$range=new BalloonPractice;
	$id=$range->beachBalls->spawn([0.,100.,0.],[0.,0.,1.],120.,$land,-10.);
	for($i=0;$i<24;$i++) $range->step($dt,$pose,false,false,$land,-10.,true);
	check($range->status()['locked'] && $range->status()['selected']===$id,'The ball can acquire a lock.');
	$range->step($dt,$pose,!$gun,$gun,$land,-10.,true);
	for($i=0;$i<40 && $range->shots;$i++) $range->step($dt,$pose,false,false,$land,-10.,true);
	$b=$range->beachBalls->states()[$id];
	check($b[5]>($gun ? 10. : 30.) && !$range->shots && $range->hits===0 && $range->status()['selected']===$id,
		'Both shot types kick the selected ball and preserve it without scoring a balloon.');
	check($gun ? abs($b[4]-3.)<.01 : $b[4]>20., 'Level gunfire nudges the ball and a missile lofts it.');
	$range->beachBalls->step($dt,$land,-10.,'fly',null,null);
	check($range->contacts()[$id][2]>$b[2], 'The radar contact moves with the ball.');
}
foreach(['car','craft','jet'] as $mode) {
	$range=new BalloonPractice;
	$id=$range->beachBalls->spawn([0.,100.,0.],[0.,0.,1.],10.,$land,-10.);
	$range->beachBalls->step($dt,$land,-10.,$mode,$pose,array_replace($pose,['z'=>19.]));
	check($range->beachBalls->states()[$id][5]>0., "A swept $mode contact pushes the ball.");
}
$ground=$land->height(0.,0.);
$restY=$ground+TerrainSandbox\BeachBalls::RADIUS;
foreach([60.,240.] as $mph) {
	$balls=new TerrainSandbox\BeachBalls;
	$id=TerrainSandbox\BeachBalls::FIRST;
	$balls->restore([$id=>[0.,$restY,0.,0.,0.,0.,0.,0.]]);
	$car=array_replace($pose,['y'=>$ground,'z'=>-12.]);
	$speed=$mph*TerrainSandbox\Car::MPS_PER_MPH;
	$peak=$restY; $forward=0.;
	for($i=0;$i<180;$i++) {
		$after=$car; $after['z']+=$speed*$dt;
		$balls->step($dt,$land,-10.,'car',$car,$after);
		$car=$after;
		$b=$balls->states()[$id]; $peak=max($peak,$b[1]); $forward=max($forward,$b[5]);
	}
	check($peak-$restY<2. && $forward>.7*$speed,"A $mph mph bumper hit pushes the ball forward with a low hop.");
}
$balls->restore([$id=>[0.,$restY,0.,0.,0.,0.,0.,0.]]);
$balls->kick($id,[0.,-sqrt(.5),sqrt(.5)],false);
check($balls->states()[$id][4]>=16., 'A diving missile gives a resting ball an upward impulse on impact.');
foreach([-15.,15.] as $water) {
	$range=new BalloonPractice;
	$id=$range->beachBalls->spawn([0.,24.,0.],[0.,0.,1.],0.,$land,$water);
	for($i=0;$i<1200;$i++) $moving=$range->beachBalls->step($dt,$land,$water,'fly',null,null);
	check(!$moving && abs($range->contacts()[$id][1]-max($land->height(0,0)+2.,$water+1.))<.03,'Balls settle on terrain and float on water.');
}
// On the sandbox's waves a floating ball rides the surface under it, never sleeps, and is measured per step.
$sea=new TerrainPhonics\Water(15.,TerrainPhonics\Water::windSea([1,.35],.38,7),1.);
$range=new BalloonPractice;
$id=$range->beachBalls->spawn([0.,24.,0.],[0.,0.,1.],0.,$land,15.);
$offsets=[]; $moved=true;
$started=hrtime(true);
for($i=0;$i<1800;$i++) {
	$time=$i*$dt;
	$moved=$range->beachBalls->step($dt,$land,$sea,'fly',null,null,$time) && $moved;
	$b=$range->beachBalls->states()[$id];
	if($i>=600) $offsets[]=$b[1]-$sea->sample($b[0],$b[2],$time)['height'];
}
$perStep=(hrtime(true)-$started)/1e3/1800;
check($moved && max($offsets)-min($offsets)<.6 && abs(array_sum($offsets)/count($offsets)-1.)<.25,
	'A ball on the waves stays afloat on the surface under it and never sleeps.');
$calm=new TerrainPhonics\Water(15.,TerrainPhonics\Water::windSea([1,.35],.38,7),1.);
$calm->setWaveScale(0.);
$range=new BalloonPractice;
$id=$range->beachBalls->spawn([0.,24.,0.],[0.,0.,1.],0.,$land,15.);
for($i=0;$i<1200;$i++) $moving=$range->beachBalls->step($dt,$land,$calm,'fly',null,null,$i*$dt);
check(!$moving && abs($range->beachBalls->states()[$id][1]-16.)<.03,'On calm water a ball settles and sleeps.');
// Balls collide with each other: a head-on hit trades their speeds, and balls that come to rest touching sleep.
$range=new BalloonPractice;
$left=$range->beachBalls->spawn([-6.,24.,0.],[0.,0.,1.],0.,$land,-10.);
$right=$range->beachBalls->spawn([6.,24.,0.],[0.,0.,1.],0.,$land,-10.);
for($i=0;$i<600;$i++) $range->beachBalls->step($dt,$land,-10.,'fly',null,null);
$rows=$range->beachBalls->states();
$range->beachBalls->restore([$left=>[-6.,$rows[$left][1],0.,8.,0.,0.,0.,0.],$right=>[6.,$rows[$right][1],0.,-8.,0.,0.,0.,0.]]);
$closest=INF; $momentum=[];
for($i=0;$i<240;$i++) {
	$range->beachBalls->step($dt,$land,-10.,'fly',null,null);
	$rows=$range->beachBalls->states();
	$closest=min($closest,hypot($rows[$right][0]-$rows[$left][0],$rows[$right][2]-$rows[$left][2]));
	if($i===5 || $i===60) $momentum[]=$rows[$left][3]+$rows[$right][3];
}
check($closest>2*BeachBalls::RADIUS-.3 && $rows[$left][3]<0. && $rows[$right][3]>0.
	&& abs($momentum[0]-$momentum[1])<.5,'Two balls rolling together bounce apart and keep their total momentum.');
$range=new BalloonPractice;
$ids=[];
for($i=0;$i<5;$i++) $ids[]=$range->beachBalls->spawn([0.,24.,0.],[0.,0.,1.],0.,$land,-10.);
for($i=0;$i<3600 && ($moving=$range->beachBalls->step($dt,$land,-10.,'fly',null,null));$i++);
$rows=array_values($range->beachBalls->states());
$apart=INF;
foreach($rows as $n=>$p) foreach(array_slice($rows,$n+1) as $q) $apart=min($apart,sqrt(($p[0]-$q[0])**2+($p[1]-$q[1])**2+($p[2]-$q[2])**2));
check(!$moving && $apart>2*BeachBalls::RADIUS-.05,'Balls spawned in one spot spread out, stop overlapping and sleep.');
printf("One floating ball costs %.1f microseconds a step.\n",$perStep);
$session->close(); $land->close();
echo "$checks balloon practice checks passed.\n";
