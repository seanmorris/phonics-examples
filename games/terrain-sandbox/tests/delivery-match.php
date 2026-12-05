<?php
declare(strict_types=1);

require_once (getenv('PHONICS_TERRAIN_ROOT') ?: dirname(__DIR__,3).'/packages/terrain-phonics').'/autoload.php';
require_once dirname(__DIR__).'/autoload.php';

use TerrainSandbox\{Car,CarContact,DeliveryMatch,DeliveryRun,DemoEvents,Session};

function check(bool $ok,string $reason): void { if(!$ok) throw new RuntimeException($reason); }
$s = new Session(['worldSize'=>16384,'heightScale'=>0.,'detailAmplitude'=>0.,'waterLevel'=>-10.]);
$land = $s->landscape;
$act = static fn(string $type) => $s->input(['actions'=>[$type]],1/60,16/9);
$s->camera->position = [0.,25.,0.];
$act('delivery-match');
while($s->findingCarSite()) $s->input([],1/60,16/9);
$s->step(1/60);
check($s->mode==='car' && $s->delivery?->match && !$s->delivery->driver,'The player keeps the wheel.');
check(count($s->rivalPoses(.5))===1 && !$s->cpuRace(),'The delivery rival is present without starting a circuit.');
$p=$s->car->state(); $c=$s->opponentPose(1.);
check(hypot($p['x']-$c['x'],$p['z']-$c['z'])>=5.,'Both cars start on separate ground.');
$act('delivery-cpu'); check(!$s->delivery->driver,'Spectate cannot take over the player during a match.');
$act('pause'); $s->step(.5); check($s->opponentPose(1.)===$c,'The opponent freezes when paused.'); $act('pause');

$site = static fn($kind,$x,$z) => ['kind'=>$kind,'x'=>(float)$x,'z'=>(float)$z,'y'=>$land->height($x,$z),'color'=>DeliveryRun::COLORS[$kind]];
$depot = $site('drop',0,0); $box = $site('pickup',0,110);
$matchState = static fn(int $player,int $cpu,bool $has=false,bool $rivalHas=false) =>
	['delivered'=>$player,'carrying'=>$has,'match'=>['cpuScore'=>$cpu,'cpuCarrying'=>$rivalHas]];
$place = static function(Car $car,float $x,float $z,float $yaw,float $speed=0.) use ($land): void {
	$at=$car->checkedSite($land,-10.,$x,$z,$yaw,[]);
	check($at!==null,'Fixture needs ground.');
	$car->spawn($at,$land,-10.);
	if($speed) { $p=$car->state(); $p['speed']=$speed; $car->resume($p,$car->motion(),$land,-10.); }
};
$setRound = static function(array $state,array $sites,array $human,array $cpu) use ($s,$place): DeliveryRun {
	$run=$s->delivery=DeliveryRun::resume($state,$sites);
	$place($s->car,...$human);
	$place($run->match->car,...$cpu);
	$run->match->before=$run->match->now=$run->match->car->state();
	return $run;
};
// With a decisive opposing lead, contest the return lane. Rejoin the pickup race if the player turns away.
$farBox=$site('pickup',0,3000);
$race=$setRound($matchState(0,0),[$depot,$farBox],[0,2200,0,70],[0,-700,0]);
$human=$s->car->state(); $blue=$race->match;
$cut=$blue->objective($human,$farBox,$depot,false,$land,-10.,1.);
check($cut['kind']==='cutoff' && $cut['z']>12. && $cut['z']<200.,'Cut off a leading courier outside scoring range.');
$human['yaw']=M_PI;
check($blue->objective($human,$farBox,$depot,false,$land,-10.,3.)===$farBox,'An opponent driving away cannot pin the defender at the depot.');
// A high-speed carrier is approaching a staged defender. Resolve the interception through real car contact.
$race=$setRound($matchState(0,0),[$depot,$farBox],[0,2200,0,70],[0,30,0]);
$blue=$race->match;
$blue->objective($s->car->state(),$farBox,$depot,false,$land,-10.,0.);
$race->carrying=true;
$place($s->car,0,530,M_PI,55.);
for($tick=0;$tick<720 && !$blue->carrying && !$race->delivered && !$blue->delivered;$tick++) {
	$last=$s->car->state();
	$s->car->step(1/60,1.,0.,$land,-10.);
	$race->compete($s->car,$last,$s->car->state(),$land,-10.,[],1/60,$tick/60,false);
}
check($blue->carrying || $blue->delivered===1,'The defender intercepts the carrier before it scores.');
// A carrier already on its way home can be intercepted even if the rival missed its pickup.
$race=$setRound($matchState(0,0,true),[$depot],[0,2500,M_PI,55],[600,460,M_PI,35]);
$guard=$race->match->objective($s->car->state(),null,$depot,true,$land,-10.,0.);
check($guard['kind']==='cutoff' && $guard['z']>12. && $guard['z']<120.,'Use an available inside line to defend the depot.');

$away=$s->car->state(); $away['yaw']=0.;
$chase=$race->match->objective($away,null,$depot,true,$land,-10.,8.);
check($chase['kind']==='rival' && $chase['z']>$away['z'],'Leave the scoring lane when the carrier drives away.');

// A parked challenger blocks the center of a broad, dry return route. Drive around it with the actual steering.
$race=$setRound($matchState(0,0,false,true),[$depot],[0,165,0,0.],[0,300,M_PI,40.]);
$human=$s->car->state(); $clearance=INF;
for($tick=0;$tick<720 && $race->match->carrying;$tick++) {
	$race->compete($s->car,$human,$human,$land,-10.,[],1/60,$tick/60,false);
	$pose=$race->match->now;
	$clearance=min($clearance,hypot($pose['x'],$pose['z']-165.));
}
check($race->match->delivered===1 && $clearance>2.*Car::BODY_HALF_WIDTH,'Evade the challenger and bring the box home.');
// Both cars enter the same box on this tick. The CPU starts at its rim, the human crosses it later.
$run=$setRound($matchState(0,0),[$depot,$box],[-4.,90.,0.],[4.,106.,0.]);
$from=$s->car->state(); $to=$from; $to['z']=130.;
$run->compete($s->car,$from,$to,$land,-10.,[],1/60,1.,false);
check($run->match->carrying && !$run->carrying,'First entry wins even when the player tick runs first.');
// Play the deciding round through the regular Session tick. The CPU must actually reach the box and drive it home.
$run=$setRound($matchState(0,2),[$depot,$box],[42,0,0],[0,0,0]);
$collected=false;
for($i=0;$i<7200 && $run->match->delivered<3;$i++) {
	$s->step(1/60);
	if($run->match->carrying) {
		$collected=true;
		check($s->navigationTarget()['kind']==='rival','The pursuit arrow tracks the CPU carrying the box.');
	}
}
check($collected && $run->match->delivered===3 && !$run->carrying && !$run->searchPending(),'CPU completes the delivery and wins.');
for($i=0;$i<120;$i++) $s->step(1/60);
check($run->match->status(0)['winner']==='cpu' && !$s->navigationTarget(),'No more boxes after the winning delivery.');

// The CPU must hunt an actual player away from the depot, steal the box through contact, and turn back itself.
$run=$setRound($matchState(1,1,true),[$depot],[0,180,0,9.],[0,90,0]);
for($i=0;$i<1800 && !$run->match->carrying;$i++) $s->step(1/60);
check($run->match->carrying && !$run->carrying && $run->match->now['z']>170.,'CPU hunts the human and steals on contact.');
check($s->checkpointReadout()['title']==='PACKAGE LOST','The local carrier sees the theft immediately.');
$record = new DemoEvents;
check($record->capture($s,$s->car->state(),0,100000),'Record the live theft.');
$events=DemoEvents::import($record->export(),1)->at(0,$s->time,'car');
check($s->checkpointReadout($events)===$s->checkpointReadout(),'The theft notice survives a recording round trip.');
$restored=DeliveryRun::resume($events['delivery'],$events['sites']);
$restored->match->resume($events['opponent'],$events['courierMotion'],$land,-10.);
check($restored->match->carrying && $restored->match->delivered===1 && abs($restored->match->now['speed']-$run->match->now['speed'])<.001,'Replay restores the carrier, rival velocity and score.');
check($restored->match->contact->motion()[3]===1,'Taking control in a collision preserves the steal latch.');

// Aim the player at a moving CPU with cargo, then return to the depot for the winning point.
$run=$setRound($matchState(2,2,false,true),[$depot],[0,78,0,30.],[0,87,0,3.]);
for($i=0;$i<120 && !$run->carrying;$i++) $s->step(1/60);
check($run->carrying && !$run->match->carrying && $s->navigationTarget()===$depot,'The player can win back the same box.');
check($s->checkpointReadout()['title']==='PACKAGE STOLEN','Taking the rival’s box replaces the lost prompt.');
$place($s->car,0.,15.,M_PI,30.);
for($i=0;$i<40 && $run->delivered<3;$i++) $s->step(1/60);
check($run->delivered===3 && $run->match->delivered===2 && $s->message==='You win the delivery match!','Only the carrier scores, and three ends the match.');

$win=$s->checkpointReadout();
check($win['title']==='PACKAGE DELIVERED' && $win['progress']==='3/3','The winning delivery still displays the player’s score.');
$act('pause'); $s->step(5.);
check($s->checkpointReadout()===$win,'Pausing holds the delivery message and its wipe.');
$act('pause');
for($i=0;$i<=240;$i++) $s->step(1/60);
check($s->checkpointReadout()===null,'A completed match clears its announcement.');

// A saved run can begin mid-delivery or seek over either direction of a steal.
$states=[$matchState(0,0),$matchState(0,0,true),$matchState(0,0,false,true),$matchState(0,0,true),$matchState(1,0)];
$cues=[];
foreach($states as $i=>$state) {
	$state['match']+=['goal'=>DeliveryMatch::TO_WIN,'winner'=>null];
	$cues[]=[$i,json_encode(['delivery'=>$state])];
}
$legacy=DemoEvents::import($cues,count($cues),static fn(int $i)=>$i*10.);
foreach([4=>'delivered',1=>'acquired',3=>'stolen',2=>'lost'] as $i=>$kind) {
	$frame=$legacy->at($i,$i*10.+1.,'car');
	check($frame['packageNotice']['kind']===$kind && (float)$frame['packageNotice']['at']===$i*10.,'Legacy seeking recovers the event and its original time.');
}
check(!isset($legacy->at(0,0.,'car')['packageNotice']),'Starting a run has no possession prompt.');
// Off-center impacts exercise the thief's roll, pitch and yaw assist for either seat.
$impact = static function(?int $thief) use ($place,$land): array {
	$a=new Car; $b=new Car; $pair=new CarContact;
	$place($a,-1.2,0,0.,30.); $place($b,0,3.8,.3,0.);
	$a0=$a->state(); $b0=$b->state(); $count=0;
	$hit=function() use (&$count,$thief) { $count++; return $thief; };
	for($i=0;$i<2;$i++) $pair->step($a,$a0,$a0,$b,$b0,$b0,1/60,$land,-10.,[],$hit);
	check($count===1,'Rubbing cannot bounce the package back and forth.');
	$rates=$pair->motion();
	$energy=static fn($car,$yaw)=>$yaw**2+$car->motion()[16]**2+$car->motion()[17]**2;
	return [$energy($a,$rates[0]),$energy($b,$rates[1])];
};
$normal=$impact(null);
foreach([0,1] as $thief) {
	$steady=$impact($thief);
	check($normal[$thief]>.01 && $steady[$thief]<$normal[$thief]*.15,'The thief stays substantially steadier.');
}
$act('delivery');
check($s->delivery===null && !$s->rivalPoses(1.) && !$s->navigationTarget(),'Ending removes the rival, cargo and guidance.');
$s->close();
// The third box in the Coast race recording gave Blue 59 seconds to win a rolling straight.
$coast=new Session(['preset'=>'coast','seed'=>'first-light','worldSize'=>32768]);
$land=$coast->landscape; $water=$coast->water->level();
$flag=static fn(string $kind,float $x,float $z)=>['kind'=>$kind,'x'=>$x,'z'=>$z,'y'=>$land->height($x,$z),'color'=>DeliveryRun::COLORS[$kind]];
$run=DeliveryRun::resume($matchState(2,0),[$flag('drop',-1810,3631),$flag('pickup',1838,5935)]);
$blue=$run->match;
$start=$blue->car->checkedSite($land,$water,-703.,3626.5,-1.62,[]);
$blue->car->spawn($start,$land,$water);
$pose=$blue->car->state(); $pose['nitrous']=.034;
$blue->car->resume($pose,$blue->car->motion(),$land,$water);
$blue->before=$blue->now=$blue->car->state();
$coast->car->spawn($coast->car->checkedSite($land,$water,-1866.,3661.,0.,[]),$land,$water);
$human=$coast->car->state();
for($tick=0;$tick<59*60 && !$blue->carrying;$tick++)
	$run->compete($coast->car,$human,$human,$land,$water,[],1/60,$tick/60,false);
check($blue->carrying && !$blue->now['recoveries'],'Blue wins the head start across the Coast ridges and collects cleanly.');
$coast->close();
echo "Delivery match, both wins, pursuit, contact steals, stability, replay and cleanup passed.\n";
