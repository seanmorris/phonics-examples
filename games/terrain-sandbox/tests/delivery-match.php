<?php
declare(strict_types=1);

require_once (getenv('PHONICS_TERRAIN_ROOT') ?: dirname(__DIR__,3).'/packages/terrain-phonics').'/autoload.php';
require_once dirname(__DIR__).'/autoload.php';

use TerrainSandbox\{Car,CarContact,DeliveryDriver,DeliveryMatch,DeliveryRun,DemoEvents,Session};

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
// A sizable head start used to make Blue park on the outbound side of the depot.
$farBox=$site('pickup',0,3000);
$race=$setRound($matchState(0,0),[$depot,$farBox],[0,2200,0,70],[0,-700,0]);
$blue=$race->match;
$cut=$blue->objective($s->car->state(),$farBox,$depot,false,$land,-10.,1.);
check($cut['kind']==='rival' && $cut['z']>=1800. && $cut['z']<3000.,'Meet the leading player upfield when Blue cannot win the pickup.');
$away=$s->car->state(); $away['yaw']=M_PI;
check($blue->objective($away,$farBox,$depot,false,$land,-10.,2.)===$farBox,'Resume the pickup race when the opponent turns away.');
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
// A fast crossing approach needs lateral lead while there is still room to turn into the carrier.
foreach([-1,1] as $side) {
	$race=$setRound($matchState(0,0,true),[$site('drop',0,2000)],[0,-360,0,66],[$side*360,0,$side*(-M_PI/2+.3),60]);
	for($tick=0;$tick<480 && !$race->match->carrying;$tick++) {
		$last=$s->car->state();
		$s->car->step(1/60,.7,0.,$land,-10.);
		$race->compete($s->car,$last,$s->car->state(),$land,-10.,[],1/60,$tick/60,false);
	}
	check($race->match->carrying,'Blue meets a crossing carrier from either side and steals by actual chassis contact.');
}
// Blue is near the depot when the opponent collects. It must drive upfield to meet them.
$race=$setRound($matchState(0,0,true),[$depot],[0,2500,M_PI,55],[0,30,0]);
$blue=$race->match; $human=$s->car->state();
$target=$blue->objective($human,null,$depot,true,$land,-10.,0.);
check($target['kind']==='rival' && $target['z']>1750. && $target['z']<$human['z'],'Lead the distant carrier on their actual approach.');
for($tick=0;$tick<360;$tick++) {
	$last=$s->car->state();
	$s->car->step(1/60,1.,0.,$land,-10.);
	$race->compete($s->car,$last,$s->car->state(),$land,-10.,[],1/60,$tick/60,false);
}
check($blue->now['z']>180. && $blue->now['speed']>30.,'Drive out of the goal area at speed while the carrier is still distant.');

// The nose still faces the depot, but tire slip reverses the lateral direction of travel during a feint.
$race=$setRound($matchState(0,0,true),[$depot],[0,170,M_PI,40],[0,25,0,15]);
$blue=$race->match; $human=$s->car->state();
$human['drift']=.65;
$left=$blue->objective($human,null,$depot,true,$land,-10.,1.);
$human['drift']=-.65;
$right=$blue->objective($human,null,$depot,true,$land,-10.,1.4);
check($left['x']>10. && $right['x']< -10. && $right['z']>90.,'Follow the carrier across the feint before they enter scoring range.');

// The one profitable block is already on a collision course before the score. A drift immediately removes it.
$race=$setRound($matchState(0,0,true),[$depot],[0,75,M_PI,50.],[0,30,M_PI]);
$blue=$race->match; $human=$s->car->state();
$goal=$blue->objective($human,null,$depot,true,$land,-10.,0.);
$blue->drive(null,$goal,1/60,$land,-10.,[]);
check(abs($blue->now['speed'])<.01,'Hold an imminent pre-score collision when turning would give it away.');
$human['drift']=.55;
$goal=$blue->objective($human,null,$depot,true,$land,-10.,1/60);
$blue->drive(null,$goal,1/60,$land,-10.,[]);
check(abs($blue->now['speed'])>.01 || abs($blue->now['steering'])>.01,'Break the block as soon as the carrier drifts off the collision line.');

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
check($run->delivered===3 && $run->match->delivered===2 && $s->message==='Final package delivered.','Only the carrier scores, and three ends the match.');

$win=$s->checkpointReadout();
check($win['title']==='PACKAGE DELIVERED' && $win['progress']==='3/3','The winning delivery still displays the player’s score.');
$act('pause'); $s->step(5.);
check($s->checkpointReadout()===$win,'Pausing holds the delivery message and its wipe.');
$act('pause');
$finish=new DemoEvents;
$finish->capture($s,$s->car->state(),0,100000);
$result=DemoEvents::import($finish->export(),1)->at(0,$s->time,'car');
$duration=TerrainSandbox\CheckpointHud::duration(false,false);
$finishTime=$run->notice['at'];
foreach([[$duration-.01,'PACKAGE DELIVERED'],[$duration+.01,'YOU WIN'],[2*$duration-.01,'YOU WIN'],[2*$duration+.01,null]] as [$elapsed,$title]) {
	$s->time=$finishTime+$elapsed;
	$readout=$s->checkpointReadout();
	check(($readout['title']??null)===$title && $s->checkpointReadout($result)===$readout,'The live and replay HUD finish the score before announcing the win, then clear.');
	if($title==='YOU WIN') check($readout['scoreRow'] && !isset($readout['progress']) && abs($readout['age']-($elapsed-$duration))<1e-6,'The win replaces the score on the same row and starts its own flash clock.');
}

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
// Replay a sideswipe in both modes, starting once with each carrier. Drive the player
// alongside Blue, leave a small gap for half a second, then rub the same flank again.
foreach([false,true] as $twoGoals) {
	$state=$matchState(0,0,$twoGoals,!$twoGoals)+['twoGoals'=>$twoGoals];
	$homes=[$depot];
	if($twoGoals) $homes[]=$site('drop',0,900)+['team'=>'blue'];
	$yaw=$twoGoals ? M_PI/4 : 0.;
	$run=$setRound($state,$homes,[5*cos($yaw),300-5*sin($yaw),$yaw],[0,300,$yaw]);
	$time=0.;
	$sideswipe=static function(float $offset) use ($run,$s,$land,$place,&$time): void {
		$cpu=$run->match->now;
		$from=$s->car->state();
		$place($s->car,$cpu['x']+$offset*cos($cpu['yaw']),$cpu['z']-$offset*sin($cpu['yaw']),$cpu['yaw']);
		$time+=1/60;
		$run->compete($s->car,$from,$s->car->state(),$land,-10.,[],1/60,$time,false);
	};
	$sideswipe(1.85);
	$firstNotice=$run->notice;
	check($run->carrying!==$twoGoals && $firstNotice['kind']===($twoGoals ? 'lost' : 'stolen'),'The first hit transfers possession.');
	for($i=0;$i<30;$i++) $sideswipe(2.5);
	$run->match->resume($run->match->pose(1.),$run->match->recordedMotion(),$land,-10.);
	$sideswipe(1.85);
	check($run->carrying!==$twoGoals && $run->notice===$firstNotice,'A rebound in the same sideswipe preserves the first transfer, including on demo takeover.');
	$sideswipe(4.25);
	$sideswipe(1.85);
	check($run->carrying===$twoGoals && $run->match->carrying!==$twoGoals && $run->notice['at']>$firstNotice['at'],'After the cars break clear a fresh hit can win the box back.');
}
// After a steal either seat can be righted promptly. Start from a recorded post-impact pose.
foreach([false,true] as $cpuLost) {
	$run=$setRound($matchState(0,0,$cpuLost,!$cpuLost),[$depot],[0,230,0],[0,400,0]);
	$run->notice=['kind'=>$cpuLost ? 'stolen' : 'lost','at'=>10.];
	$stripped=$cpuLost ? $run->match->car : $s->car;
	$wreck=$stripped->state(); $wreck['roll']=M_PI; $wreck['y']+=1.12;
	$stripped->resume($wreck,[...$stripped->motion(),0.,0.,0.,0.,0.,0.],$land,-10.);
	$run->match->before=$run->match->now=$run->match->car->state();
	foreach([11.48,11.49,11.50] as $time) {
		$human=$s->car->state();
		$run->compete($s->car,$human,$human,$land,-10.,[],.01,$time,false);
		if($time<11.5) check($stripped->state()['recoveries']===0,'Allow the impact to play before assisting the stripped driver.');
	}
	$p=$stripped->state();
	check($p['recoveries']===1 && $p['roadHold']>0. && $p['roadHold']<.5 && abs($p['roll'])<.01,'Both seats get the same short restart after a steal overturns them.');
	check($run->carrying===$cpuLost && $run->match->carrying!==$cpuLost,'Righting the stripped car leaves the box with the thief.');
}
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
// Launch the two-goal mode through its normal action. On level ground the terrain-checked legs are direct.
$act('delivery-two-goals');
while($s->findingCarSite()) $s->input([],1/60,16/9);
for($i=0;$i<1200 && !$s->delivery?->blueDepot;$i++) $s->step(1/60);
$run=$s->delivery;
check($run?->twoGoals && $run->blueDepot!==null && count($run->sites())===3,'Two fixed goals and one neutral box appear.');
$red=$run->depot; $blueHome=$run->blueDepot; $neutral=$run->target();
$dist=static fn($a,$b)=>hypot($a['x']-$b['x'],$a['z']-$b['z']);
check($dist($run->match->now,$blueHome)<1. && $dist($s->car->state(),$red)<1.,'Each driver starts at their own goal.');
$a=$dist($red,$neutral); $b=$dist($blueHome,$neutral);
check(min($a,$b)>=DeliveryRun::MIN_LEG && max($a,$b)<=1.1*min($a,$b),'The opening box is equally driveable from either goal.');
check($red['color']===DeliveryRun::COLORS['drop'] && $blueHome['color']===DeliveryRun::COLORS['blue'],'Red and blue markers use their own smoke dyes.');

$record=new DemoEvents;
check($record->capture($s,$s->car->state(),0,200000),'Record the two-goal field.');
$frame=DemoEvents::import($record->export(),1)->at(0,$s->time,'car');
$resumed=DeliveryRun::resume($frame['delivery'],$frame['sites']);
check($resumed->twoGoals && $resumed->blueDepot==$blueHome && $resumed->depot==$red,'Replay and take-control keep the goals distinct.');

foreach([true,false] as $humanCarrying) {
	$state=['twoGoals'=>true]+$matchState(0,0,$humanCarrying,!$humanCarrying);
	$home=$humanCarrying ? $red : $blueHome; $wrong=$humanCarrying ? $blueHome : $red;
	// Keep the other driver clear of midfield so the new neutral box can be observed before collection.
	$other=[$wrong['x']+64.,$wrong['z'],0.];
	$onWrong=[$wrong['x'],$wrong['z'],0.];
	$run=$setRound($state,[$red,$blueHome],$humanCarrying ? $onWrong : $other,$humanCarrying ? $other : $onWrong);
	$s->step(1/60);
	check($run->delivered+$run->match->delivered===0,'A carrier cannot score at the opposing goal.');
	$carrier=$humanCarrying ? $s->car : $run->match->car;
	$place($carrier,$home['x'],$home['z'],0.);
	if(!$humanCarrying) $run->match->before=$run->match->now=$carrier->state();
	$s->step(1/60);
	check(($humanCarrying ? $run->delivered : $run->match->delivered)===1,'The carrier scores at its own goal.');
	for($i=0;$i<1200 && !$run->target();$i++) $s->step(1/60);
	check($run->blueDepot===$blueHome && $run->depot===$red && $run->target()['kind']==='pickup','Fixed goals survive the next neutral spawn.');
}

require __DIR__.'/support/delivery-patrol.php';
$s->close();
// The third box in the Coast race recording gave Blue 59 seconds to win a rolling straight.
$coast=new Session(['preset'=>'coast','seed'=>'first-light','worldSize'=>32768]);
$land=$coast->landscape; $water=$coast->water->level();
$flag=static fn(string $kind,float $x,float $z)=>['kind'=>$kind,'x'=>$x,'z'=>$z,'y'=>$land->height($x,$z),'color'=>DeliveryRun::COLORS[$kind]];
$run=DeliveryRun::resume($matchState(2,0),[$flag('drop',-1810,3631),$flag('pickup',1838,5935)]);
$blue=$run->match;
// Compare against the recorded time with four terrain survey steps per simulation tick on every runner.
$blue->driver=new DeliveryDriver(4, competitive:true, surveyBudgetNs:null);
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
