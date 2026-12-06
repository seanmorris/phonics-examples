<?php
declare(strict_types=1);

$package = getenv('PHONICS_TERRAIN_ROOT') ?: dirname(__DIR__,3).'/packages/terrain-phonics';
require_once $package.'/autoload.php';
require_once dirname(__DIR__).'/autoload.php';

use TerrainSandbox\{Car, CarContact, Circuit, CircuitDuel, Session};

function insist(bool $ok,string $message): void
{
	if(!$ok) throw new RuntimeException($message);
}

$session = new Session(['worldSize'=>512,'heightScale'=>0,'detailAmplitude'=>0,'waterLevel'=>-5]);
$land = $session->landscape;
$spawn = static function(float $x,float $z,float $yaw,float $speed,float $height=0.) use ($land): Car {
	$c = new Car;
	$c->spawn($c->checkedSite($land,-5.,$x,$z,$yaw,[]),$land,-5.);
	$p = $c->state(); $p['speed'] = $speed; $p['y'] += $height;
	$c->resume($p,$c->motion(),$land,-5.);
	return $c;
};
$tick = static function(CarContact $pair,Car $a,Car $b,float $dt=1/60) use ($land): array {
	$p = $a->state(); $q = $b->state();
	$a->step($dt,0,0,$land,-5.); $b->step($dt,0,0,$land,-5.);
	$freeA = $a->state(); $freeB = $b->state();
	$hit = $pair->step($a,$p,$freeA,$b,$q,$freeB,$dt,$land,-5.,[]);
	return [$hit,$freeA,$freeB];
};
$velocity = static fn(array $p): array => [$p['speed']*sin($p['yaw']-$p['drift']),$p['speed']*cos($p['yaw']-$p['drift'])];

foreach([false,true] as $swap) {
	$a = $spawn(0.,-4.6,0.,25.); $b = $spawn(0.,0.,0.,5.);
	$pair = new CarContact;
	[$hit,$freeA,$freeB] = $swap ? $tick($pair,$b,$a) : $tick($pair,$a,$b);
	$p = $a->state(); $q = $b->state();
	insist($hit && $p['speed']<15 && $q['speed']>15,'A rear impact slows the striking car and accelerates the car ahead.');
	insist(abs($p['speed']+$q['speed']-$freeA['speed']-$freeB['speed']) < 1e-7,'Equal and opposite longitudinal impulses.');
	insist($q['speed']-$p['speed'] < 3 && abs($p['yaw'])+abs($q['yaw']) < 1e-8,'Centered bumpers absorb impact without yaw.');
	insist($q['z']-$p['z'] >= Car::BODY_FRONT+Car::BODY_REAR,'Bumpers separate on the collision step.');
	[$again] = $tick($pair,$a,$b);
	insist(!$again,'Separating bumpers do not receive repeated impulses.');
}

foreach([-1.,1.] as $side) {
	$a = $spawn(.95*$side,-4.6,0.,25.); $b = $spawn(0.,0.,0.,5.);
	$pair = new CarContact;
	[$hit,$f,$g] = $tick($pair,$a,$b);
	[$ax,$az] = $velocity($a->state()); [$bx,$bz] = $velocity($b->state());
	insist($hit && abs($ax+$bx)<1e-7 && abs($az+$bz-$f['speed']-$g['speed'])<1e-7,'An offset impact transfers lateral and longitudinal momentum.');
	insist($ax*$side>0 && $b->state()['yaw']*$side<0,'Contact at mirrored corners produces mirrored deflection and yaw.');
	$yaw = $b->state()['yaw'];
	$tick($pair,$a,$b);
	insist(abs($b->state()['yaw'])>abs($yaw),'Yaw carries into the following step.');
}

$a = $spawn(-3.6,1.1,M_PI/2,28.); $b = $spawn(0.,0.,0.,2.);
[$hit] = $tick(new CarContact,$a,$b);
insist($hit && $velocity($b->state())[0]>10. && $b->state()['yaw']>0.,'A broadside hit moves and turns the struck car.');

$a = $spawn(0.,-3.3,0.,105.); $b = $spawn(0.,3.3,M_PI,105.);
[$hit,$f,$g] = $tick(new CarContact,$a,$b,1/15);
insist($f['z']-$g['z'] > Car::BODY_FRONT+Car::BODY_REAR && $hit,'Swept bodies collide even with clear, exchanged endpoints.');
insist($a->state()['z']<$b->state()['z'] && $a->state()['speed']<0 && $b->state()['speed']<0,'A fast head-on strike leaves the cars on their own sides.');

$a = $spawn(-3.6,1.1,M_PI/2,28.,3.); $b = $spawn(0.,0.,0.,2.);
$pair=new CarContact;
for($i=0;$i<14;$i++) {
	[$hit,$f,$g] = $tick($pair,$a,$b);
	insist(!$hit && $f===$a->state() && $g===$b->state(),'A car can jump cleanly across the other car.');
}

$a=$spawn(0.,-10.,0.,25.); $b=$spawn(0.,0.,0.,0.);
$before=$a->state();
$a->recoverToRoad($a->checkedSite($land,-5.,0.,10.,0.,[]),$land,-5.);
insist(!(new CarContact)->step($a,$before,$a->state(),$b,$b->state(),$b->state(),1/60,$land,-5.,[]),'A recovery does not sweep through a rival.');

// A single glancing impact can keep rotating the cars long after their bodies separate.
$a = $spawn(.95,-4.6,0.,25.); $b = $spawn(0.,0.,0.,5.);
$pair = new CarContact;
$tick($pair,$a,$b);
$b->translate([25.,0.,0.],$land,-5.);
for($i=0;$i<30;$i++) {
	[$changed] = $tick($pair,$a,$b);
	if($i===0) insist($changed,'The glancing impact left residual yaw.');
	insist($pair->rubbingFollower($a->state(),$b->state())===null,'Free yaw cannot turn a single tap into rubbing.');
}

// A car resting on its roof after a glancing hit still has some collision-induced yaw.
$a = $spawn(0.,0.,0.,0.,1.12); $b = $spawn(0.,30.,0.,0.);
$p = $a->state(); $p['roll'] = M_PI;
$a->resume($p,[...$a->motion(),0.,0.,0.,0.,0.,0.],$land,-5.);
$pair = new CarContact;
$pair->resume([.1,0.,-1.,-1]);
for($i=0;$i<30;$i++) $tick($pair,$a,$b);
insist($a->state()['motion']==='overturned' && $pair->motion()[0]===0.,'The grounded chassis arrests residual yaw and starts its righting delay.');
$wreck = $a->state(); $waiting = $a->motion();
for($i=30;$i<120;$i++) $tick($pair,$a,$b);
insist($a->state()['recoveries']===1 && $a->state()['motion']==='driving','Residual collision yaw lets a grounded wreck finish its normal righting delay.');

// A new bumper impact during that delay still wakes the same wreck.
$a->resume($wreck,$waiting,$land,-5.);
$b = $spawn($wreck['x'],$wreck['z']-4.5,0.,30.);
[$hit] = $tick($pair,$a,$b);
insist($hit && $a->state()['motion']==='tumbling' && $a->motion()[25]===0.,'A fresh collision interrupts righting and restarts the tumble.');

// Keep the two flanks in contact and then briefly reverse their order. Only one car yields per bout.
foreach([1/30,1/60,1/120] as $dt) {
	$a=$spawn(0.,0.,0.,10.); $b=$spawn(1.9,1.,0.,10.);
	$p=$a->state(); $q=$b->state(); $pair=new CarContact;
	for($i=0;$i*$dt<.35;$i++) {
		$pair->step($a,$p,$p,$b,$q,$q,$dt,$land,-5.,[]);
		$who=$pair->rubbingFollower($p,$q);
		if($i*$dt<.20) insist($who===null,'Brief contact leaves both drivers racing at each tick rate.');
	}
	insist($who===0,'Contact identifies the first car as the follower when it trails.');
	$q['z']=-1.;
	$pair->step($a,$p,$p,$b,$q,$q,$dt,$land,-5.,[]);
	insist($pair->rubbingFollower($p,$q)===0,'Small lead changes during a rub do not swap priority.');
	$q['x']=20.;
	$pair->step($a,$p,$p,$b,$q,$q,$dt,$land,-5.,[]);
	insist($pair->rubbingFollower($p,$q)===null,'Separated cars have no yielding order.');
}

// Two cars squeeze toward one line on a straight. The CPU can lift and then complete the pass on either side.
$circuit=new Circuit([[0.,-180.],[0.,180.],[140.,180.],[140.,-180.]],-5.,null);
$course=$circuit->course($land,$session->gateShapes,2,false);
$cpu=new CircuitDuel($circuit,$course,$land,'hard');
foreach([-1,1] as $side) {
	$cpu->stage($cpu->car->checkedSite($land,-5.,$side*1.95,-90.,0.,[]),$land,-5.,0.);
	$human=$spawn(0.,-89.6,0.,0.);
	$lifted = $openedGap = $passed = false;
	for($i=0;$i<210;$i++) {
		$p=$human->state();
		$fuel=$cpu->car->state()['nitrous'];
		$cpu->drive(1/60,$land,-5.,false);
		$human->step(1/60,.75,$i<=120 ? -.03*$side : 0.,$land,-5.);
		$cpu->collide($human,$p,$human->state(),1/60,$land,-5.);
		$q=$cpu->car->state(); $p=$human->state();
		if($cpu->driver->phase==='Giving room') {
			$lifted=true;
			insist($q['nitrous'] >= $fuel,'The yielding racer releases nitrous.');
			if($p['z']-$q['z']>1.) $openedGap=true;
		}
		if($openedGap && $q['z']>$p['z']+Car::BODY_FRONT && ($q['x']-$p['x'])*$side>2*Car::BODY_HALF_WIDTH) $passed=true;
	}
	insist($lifted && $openedGap && $passed,'The CPU gives room and overtakes on its own side.');
	insist($cpu->driver->phase!=='Giving room','The CPU returns to race pace after separation.');
}
$session->close();
echo "Mutual contact, rubbing priority and CPU passing checks passed.\n";
