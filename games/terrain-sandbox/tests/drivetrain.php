<?php
declare(strict_types=1);

require_once dirname(__DIR__,3) . '/packages/terrain-phonics/autoload.php';
require_once dirname(__DIR__) . '/autoload.php';

use TerrainPhonics\Landscape;
use TerrainSandbox\Car;
use TerrainSandbox\CarEngineSound;
use TerrainSandbox\CarGearbox;
use TerrainSandbox\DisplayUnits;
use TerrainSandbox\FlightTrails;
use TerrainSandbox\TireDust;

function check(bool $ok, string $message): void
{
	if(!$ok) throw new RuntimeException($message);
}

$dt = 1/60;
$land = new Landscape(['worldSize'=>16384,'heightScale'=>0,'detailAmplitude'=>0]);
function board(Landscape $land, float $x = 0.): Car
{
	$car = new Car;
	$car->spawn($car->checkedSite($land,-5.,$x,0.,0.,[]),$land,-5.);
	return $car;
}

$car = board($land);
$idle = $car->state();
$car->step($dt,0.,0.,$land,-5.);
check($car->state() === $idle && $idle['rpm'] === CarGearbox::IDLE && !$car->dustContacts,'Parked car is quiet and stable at idle.');
$shifts = []; $gears = [1]; $rpm = $idle['rpm']; $launch = false;
for($i = 0; $i < 4200; $i++)
{
	$car->step($dt,1.,0.,$land,-5.);
	$pose = $car->state();
	if($pose['gear'] > end($gears))
	{
		$gears[] = $pose['gear'];
		$shifts[] = [$rpm,$pose['rpm'],$pose['engineLoad']];
	}
	$rpm = $pose['rpm'];
	$launch = $launch || (count($car->dustContacts) === 2 && $pose['rearWheelSpin'] !== $pose['wheelSpin']);
	if($pose['speed'] >= Car::TOP_SPEED_MPH*Car::MPS_PER_MPH) break;
}
check($gears === [1,2,3,4,5] && $i < 4200,'The car drives through every gear and reaches the governor.');
foreach($shifts as [$before,$after,$load]) check($before > 7000 && $after < $before && $load === 0.,'Upshifts cut torque and drop RPM.');
check($launch && !$car->dustContacts,'Wheelspin throws rear-tire dust at launch and clears in straight-line cruise.');

// The same stretch of ground earns the same charge at different road speeds and simulation rates.
$quarterMile = 1320 * DisplayUnits::FOOT;
$refillTimes = [];
foreach([[30,.4], [120,1.]] as [$hz,$pedal])
{
	$car = board($land);
	$step = 1/$hz;
	for($i = 0; $i < 4*$hz; $i++) $car->step($step,1.,0.,$land,-5.,nitrousHeld:true);
	check($car->state()['nitrous'] === 0.,'A full bottle lasts four seconds at either step rate.');
	$site = $car->checkedSite($land,-5.,0.,-800.,0.,[]);
	$car->recoverToRoad($site,$land,-5.);
	for($i = 0; $i < 3*$hz; $i++) $car->step($step,0.,0.,$land,-5.);
	check($car->state()['nitrous'] === 0.,'Road recovery and idling earn no distance.');
	for($i = 0; $i < $hz; $i++) $car->step($step,-1.,0.,$land,-5.);
	check($car->state()['z'] < $site[1] && $car->state()['nitrous'] === 0., 'Backing up earns no charge.');
	$car->recoverToRoad($site,$land,-5.);
	for($i = 0; $i < 60*$hz; $i++)
	{
		$car->step($step,$pedal,0.,$land,-5.);
		$pose = $car->state();
		$expected = min(1., ($pose['z']-$site[1])/$quarterMile);
		check(abs($pose['nitrous']-$expected) < 1e-10,'Each forward step earns its share of a quarter mile.');
		if($expected === 1.) break;
	}
	check($pose['nitrous'] === 1.,'A quarter mile restores the whole bottle.');
	$refillTimes[] = $i/$hz;
}
check($refillTimes[0] > 1.25*$refillTimes[1], 'Driving faster fills the bottle sooner over the same distance.');

$car = board($land);
for($i = 0; $i < 60; $i++) $car->step($dt,1.,0.,$land,-5.,nitrousHeld:true);
$start = $car->state();
$post = [[0.,$start['z']+12.,.2,1.,0.,-1.,4.]];
for($i = 0; $i < 90; $i++)
{
	$car->step($dt,1.,0.,$land,-5.,posts:$post);
	$hit = $car->state();
	if($hit['speed'] < 0.) break;
}
check($hit['speed'] < 0. && abs(($hit['nitrous']-$start['nitrous'])*$quarterMile - ($hit['z']-$start['z'])) < 1e-9,
	'On hitting a post, the bottle credits only the distance covered up to impact.');

$light = new CarGearbox; $full = new CarGearbox;
for($i=0;$i<180;$i++) { $light->step($dt,56.,.35,true); $full->step($dt,56.,1.,true); }
$higher = $light->step($dt,56.,1.,true);
$lower = $full->step($dt,56.,1.,true);
check($light->gear === 4 && $full->gear === 3 && $lower > 1.1*$higher && $full->rpm > $light->rpm,
	'At identical road speed and pedal, the lower ratio delivers more acceleration and higher RPM.');
for($i=0;$i<90;$i++) check($full->step($dt,56.,1.,false) === 0.,'Unloaded wheels cannot propel the car.');
check($full->gear === 3 && $full->rpm > 7900.,'Airborne engine free-revs without shifting.');
for($i=0;$i<150;$i++) $full->step($dt,4.,-1.,true);
check($full->gear === 1 && $full->load === 0.,'Braking downshifts to first without selecting reverse while rolling forward.');
check($full->step($dt,0.,-1.,true) < 0. && $full->gear === -1,'Reverse applies torque once stopped.');
$full->step($dt,-8.,-1.,true);
check($full->wheelSlip === 0.,'Steady reversing at the governor does not keep spinning the tires.');

// Replay one backwards, airborne tumble with different pedals and the same starting momentum.
function tumble(Landscape $land, float $pedal, bool $handbrake = false, int $hz = 60, float $spin = 1.): Car
{
	$car = board($land);
	$pose = array_replace($car->state(),['y'=>80.,'pitch'=>.4,'roll'=>-.6,'speed'=>-12.]);
	$car->resume($pose,[...$car->motion(),-12.,4.,-2.*$spin,3.*$spin,1.,0.],$land,-5.);
	for($i=0;$i<$hz;$i++) $car->step(1/$hz,$pedal,0.,$land,-5.,$handbrake);
	check($car->state()['motion']==='tumbling','The car stayed in free flight throughout the measurement.');
	return $car;
}
$coasting=tumble($land,0.); $partial=tumble($land,.5); $revving=tumble($land,1.);
$locked=tumble($land,1.,true); $brake=tumble($land,-1.);
check($revving->state()['rpm']>7900. && $partial->state()['rpm']>4300. && $partial->state()['rpm']<4500.
	&& $brake->state()['rpm']===CarGearbox::IDLE,'Only the accelerator free-revs the engine, including in backwards flight.');
check($locked->state()['rpm']===$revving->state()['rpm'] && $locked->state()['rearWheelSpin']===0.
	&& $revving->state()['rearWheelSpin']!==0.,'The handbrake locks the driven wheels even with the engine revving.');
$fastStep=tumble($land,1.,false,30);
foreach([22,23] as $axis)
{
	$idle=$coasting->motion()[$axis]; $half=$partial->motion()[$axis]; $full=$revving->motion()[$axis];
	check($full/$idle>.5 && $full/$idle<.65 && abs($full)<abs($half) && abs($half)<abs($idle),
		'More pedal progressively arrests both directions of rotation without reversing them.');
	check($locked->motion()[$axis]===$idle && $brake->motion()[$axis]===$idle,'Locked wheels and brake-only input give passive damping.');
	check(abs($fastStep->motion()[$axis]/$full-1.)<.01,'Spin damping is consistent at 30 and 60 Hz.');
}
check(tumble($land,1.,false,60,0.)->state()['roll']===-.6,'Revving a stationary roll does not level the car.');
foreach([$coasting,$revving] as $car) {
	$p=$car->state(); $offset=Car::massOffset($p['yaw'],$p['pitch'],$p['roll']);
	$center=array_map(fn($k,$d)=>$p[$k]+$d,['x','y','z'],$offset);
	if(isset($coastCenter)) check(max(array_map(fn($a,$b)=>abs($a-$b),$center,$coastCenter))<1.e-9,'The accelerator leaves the airborne trajectory alone.');
	$coastCenter=$center;
}
$restored=new Car;
$restored->resume($revving->state(),$revving->motion(),$land,-5.);
$before=$revving->motion()[23]/$coasting->motion()[23];
foreach([$coasting,$revving,$restored] as $car) $car->step($dt,0.,0.,$land,-5.);
check(abs($revving->motion()[23]/$coasting->motion()[23]-$before)<1.e-10 && $revving->state()['rpm']<7900.,
	'Lifting the throttle restores passive damping and the revs drop.');
check($revving->motion()===$restored->motion() && $revving->state()===$restored->state(),'Taking control from a mid-tumble recording preserves the drivetrain and spin.');

$land->queue(['type'=>'road','points'=>[[0,0,-100],[0,0,100]],'width'=>8,'shoulder'=>8,'crown'=>0]);
$land->commit();
// With the rear wheels locked on a straight, their slip speed equals the car's ground speed.
$previousInk = 0.;
foreach([1.,4.,8.,14.,24.] as $speed) {
	$car = board($land);
	$car->resume(array_replace($car->state(),['speed'=>$speed]),$car->motion(),$land,-5.);
	$car->step($dt,0.,0.,$land,-5.);
	check(!$car->skidContacts, 'Freely rolling tires leave the pavement clear at every test speed.');
	$car->step($dt,0.,0.,$land,-5.,true);
	if($speed === 1.) {
		check(!$car->skidContacts, 'A walking-speed handbrake stop leaves the road clear.');
		continue;
	}
	check(array_column($car->skidContacts,0)===[2,3], 'A straight lockup marks only the two rear tire paths.');
	$ink = $car->skidContacts[0][4];
	check($ink === $car->skidContacts[1][4] && $ink > $previousInk, 'Locked wheels lay darker rubber at higher sliding speeds.');
	if($speed === 8.) check($ink < .2, 'A modest skid leaves a faint trace.');
	if($speed === 24.) check($ink === 1., 'A fast lockup leaves full-strength rubber.');
	$previousInk = $ink;
}

// Keep the entire turning circle on pavement while exercising both analog and full keyboard steering.
$corner = new Landscape(['worldSize'=>16384,'heightScale'=>0,'detailAmplitude'=>0]);
$corner->queue(['type'=>'road','points'=>[[0,0,-100],[0,0,100]],'width'=>64,'shoulder'=>2,'crown'=>0]);
$corner->commit();
foreach([.25,-.5,1.] as $steer) {
	$car = board($corner);
	$car->resume(array_replace($car->state(),['speed'=>100*Car::MPS_PER_MPH]),$car->motion(),$corner,-5.);
	for($i=0;$i<60;$i++) {
		$car->step($dt,0.,$steer,$corner,-5.);
		check(!$car->skidContacts, 'Ordinary 100 mph steering leaves the pavement clear.');
	}
	check(abs($car->state()['yaw'])>.05, 'The car actually took the bend.');
	$car->step($dt,0.,$steer,$corner,-5.,true);
	$strength = array_column($car->skidContacts,4,0);
	check(($strength[2] ?? 0.)===1. && ($strength[3] ?? 0.)===1.,
		'Locking the rear wheels in the same bend immediately leaves two dark marks.');
}
for($i=0;$i<20;$i++) $car->step($dt,0.,1.,$corner,-5.,true);
$car->step($dt,0.,0.,$corner,-5.);
check(in_array(2,array_column($car->skidContacts,0),true),
	'A sideways slide keeps marking the pavement after the driver releases the handbrake.');

$edge = 4.; // Half the width of the paved strip. Its graded shoulder is unpaved.
$patchLevels = [];
check($land->material($edge+1.,0.) === 'road' && !Car::onPavement($land,$edge+1.,0.),'Grading outside the pavement stays dusty.');
foreach([0.,$edge,16.] as $x)
{
	$car = board($land,$x);
	for($i=0;$i<90;$i++) $car->step($dt,1.,0.,$land,-5.);
	$car->step($dt,0.,0.,$land,-5.,true);
	$pose = $car->state();
	$expected = $x === 0. ? 0 : ($x === $edge ? 1 : 2);
	$patchLevels[] = $pose['tireSqueal'];
	check(count($car->skidContacts)===2-$expected && !array_diff(array_column($car->skidContacts,0),[2,3]),
		'Only grounded rear tires on the pavement leave handbrake marks.');
	check(count($car->dustContacts) === $expected && ($pose['tireSqueal'] > 0.) === ($expected < 2),
		'Each locked rear tire contributes the effect for its own surface.');
	foreach($car->dustContacts as [$px,$py,$pz,$side,$strength])
		check($py === 0. && abs($pz-($pose['z']-.5*Car::WHEELBASE)) < 1.e-6
			&& abs(($px-$pose['x']) - $side*.5*Car::REAR_TRACK) < 1.e-6 && $strength > .5,'Dust is born at a rear contact patch.');
	$car->step($dt,0.,0.,$land,.1,true);
	check(!$car->skidContacts && !$car->dustContacts && $car->state()['tireSqueal'] === 0.,'Submerged contacts suppress dust and asphalt squeal.');
}
check(abs($patchLevels[1]*sqrt(2.) - $patchLevels[0]) < .00001,'A single paved tire contributes half as much acoustic power as two.');
function slideLevel(Landscape $land, int $run, float $pedal, float $steering, bool $lock = false): float
{
	$car = board($land);
	for($i=0;$i<$run;$i++) $car->step(1/60,1.,0.,$land,-5.);
	for($i=0;$i<7;$i++) $car->step(1/60,$pedal,$steering,$land,-5.,$lock);
	return $car->state()['tireSqueal'];
}
$creep = slideLevel($land,20,0.,0.,true);
$lock = slideLevel($land,160,0.,0.,true);
$hardBrake = slideLevel($land,160,-1.,0.);
$hardTurn = slideLevel($land,160,.2,1.);
check($creep < .02 && $creep < slideLevel($land,50,0.,0.,true) && $patchLevels[0] < $lock,
	'Locked tires get louder with actual sliding speed, from parking speed through highway speed.');
check(slideLevel($land,160,.2,.12) === 0. && slideLevel($land,160,-.4,0.) === 0.,
	'Rolling through a gentle turn or braking within available grip produces no squeal.');
check($hardBrake > 0 && $hardBrake < .1*$lock && $hardTurn > 0 && $hardTurn < .3*$lock,
	'Heavy brake scrub and understeer stay quieter than a sideways or locked-wheel slide.');

$coast = CarEngineSound::controls(3600.,0.,0.); $pull = CarEngineSound::controls(3600.,1.,1.);
check(count($pull) === 6 && $pull[0] === 30. && $coast[0] === $pull[0] && 6*$pull[0] === 180. && $pull[1] > $coast[1],
	'At 3600 RPM the exhaust note is one bank\'s six firings, 180 Hz, under any load; open throttle is louder.');
check($coast[4] === 0. && $pull[4] === .08,'Full tire gain is capped and rolling contact is silent.');
check($pull[3] > 2*$coast[3],'Opening the throttle brings out the harmonics of the exhaust pulses.');
check(CarEngineSound::controls(7000.,1.,0.)[2] > CarEngineSound::controls(7000.,0.,0.)[2] && $pull[2] >= 350.,
	'Open throttle opens the muffler above the note, and idle keeps enough of it to be heard.');
check(CarEngineSound::controls(7000.,1.,0.)[2] > $pull[2] && CarEngineSound::controls(7000.,1.,0.)[3] > $pull[3],
	'Higher revs open the muffler further and brighten the firing note.');

$car = board($land,16.);
$car->step($dt,0.,0.,$land,-5.,nitrousHeld:true);
check(count($car->dustContacts) === 2 && $car->state()['tireSqueal'] === 0.,'Nitrous alone kicks up loose ground under the driven tires.');
$dust = new TireDust;
for($i=0;$i<600;$i++) $dust->step($dt,$car->dustContacts,$car->state());
$count = intdiv(strlen($dust->instances()),FlightTrails::STRIDE);
check($count > 35 && $count <= 54,'Sustained boost has a bounded world-space trail.');
for($i=0;$i<90;$i++) $dust->step($dt,[],$car->state());
check(!$dust->active() && $dust->instances() === '', 'Old puffs expire after the car leaves the surface.');
$land->queue(['type'=>'raise','x'=>16,'z'=>75,'radius'=>22,'amount'=>2.8]);
$land->commit();
$jump = board($land,16.);
$air = 0;
for($i=0;$i<400;$i++)
{
	$before = $jump->state();
	$inAir = $before['motion'] === 'airborne';
	$jump->step($dt,1.,0.,$land,-5.,nitrousHeld:!$inAir);
	if($inAir) check($jump->state()['nitrous'] === $before['nitrous'], 'Air travel earns no nitrous when the button is released.');
	if($jump->state()['motion'] === 'airborne')
	{
		$air++;
		check(!$jump->skidContacts && !$jump->dustContacts && $jump->state()['tireSqueal'] === 0.,'Airborne wheels produce no fresh tire effects.');
	}
	elseif($air) break;
}
check($air > 4,'The boosted car clears the crest.');

// From this run-up the car reaches the foot of the shallow crest at about 59 mph.
$crest = new Landscape(['worldSize'=>512,'spacing'=>2,'heightScale'=>0,'detailAmplitude'=>0]);
$crest->queue(['type'=>'raise','x'=>0.,'z'=>0.,'radius'=>22.,'amount'=>.65]);
$crest->commit();
foreach([30,60,120] as $hz)
{
	$car = new Car;
	$car->spawn($car->checkedSite($crest,-10.,0.,-75.,0.,[]),$crest,-10.);
	$fewestContacts = 4;
	for($i = 0; $i < 8*$hz; $i++)
	{
		$car->step(1/$hz,1.,0.,$crest,-10.);
		$pose = $car->state();
		$fewestContacts = min($fewestContacts,$pose['wheelContacts']);
		if($pose['z'] > 35.) break;
	}
	check($pose['z'] > 35. && $fewestContacts >= 2 && $pose['wheelContacts'] === 4,
		"At $hz Hz the unboosted car keeps tire contact across a shallow crest and settles on all four wheels.");
}
$crest->close();

// Measure roll relative to the local road plane on the same corner, with and without banking.
function corner(float $steer, float $grade = 0.): array
{
	$land = new Landscape(['worldSize'=>512,'spacing'=>1,'heightScale'=>0,'detailAmplitude'=>0]);
	if($grade != 0.)
	{
		$land->queue(['type'=>'road','points'=>[[-100,-100*$grade,0],[100,100*$grade,0]],'width'=>190,'shoulder'=>4,'crown'=>0]);
		$land->commit();
	}
	$car = board($land);
	for($i=0;$i<100;$i++) $car->step(1/60,1.,0.,$land,-100.);
	$before = $car->state()['roll'];
	$car->step(1/60,.35,$steer,$land,-100.);
	$first = $car->state()['roll'] - $before;
	for($i=1;$i<48;$i++) $car->step(1/60,.35,$steer,$land,-100.);
	$pose = $car->state();
	$plane = $car->checkedSite($land,-100.,$pose['x'],$pose['z'],$pose['yaw'],[])[3][2];
	for($i=0;$i<120;$i++) $car->step(1/60,0.,0.,$land,-100.);
	return [rad2deg($pose['roll']-$plane),$pose['wheelTravel'],rad2deg($first),rad2deg($car->state()['roll'])];
}
[$right,$travel,$first,$straight] = corner(1.);
[$left,$mirror] = corner(-1.);
check($right > 2. && $right < 4. && abs($left+$right) < .001, 'Hard left and right turns produce modest, mirrored body roll.');
check($travel[1] > .03 && $travel[3] > .03 && $travel[0] < -.03 && $travel[2] < -.03 && abs($mirror[0]-$travel[1]) < .0001,
	'Both outside springs compress while the inside extends.');
check(abs($first) < .1 && abs($straight) < .005,'The springs take up load gradually and settle after steering release.');
$mild = corner(.2)[0];
check(corner(.2,.18)[0] < $mild && $mild < corner(.2,-.18)[0] && $mild < $right, 'Lighter steering and a helpful road bank both reduce lean.');
$park = board($land,16.);
for($i=0;$i<60;$i++) $park->step($dt,0.,1.,$land,-5.);
check($park->state()['steering'] != 0. && abs($park->state()['roll']) < 1.e-8, 'Turning the steering wheel while parked produces no body roll.');
echo "Car transmission, tire contact, dust and cornering checks passed\n";
