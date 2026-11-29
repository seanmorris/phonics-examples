<?php
declare(strict_types=1);

$package = getenv('PHONICS_TERRAIN_ROOT') ?: dirname(__DIR__,3).'/packages/terrain-phonics';
require_once $package.'/autoload.php';
require_once dirname(__DIR__).'/autoload.php';

use TerrainSandbox\{Car, CarContact, Session};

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
$session->close();
echo "Mutual bumper, quarter-panel, broadside, high-speed, airborne and recovery contact checks passed.\n";
