<?php
// The player is across the map. Blue must be able to see the escort from its own car.
$s->settings['airPatrolEnabled']=true;
$farDepot=$site('drop',0,5500);
$run=$setRound($matchState(0,0,false,true),[$farDepot],[1700,4000,0],[0,0,0,42.]);
$returned=$shook=false;
$chase=null;
for($i=0;$i<3600 && !$returned;$i++) {
	$s->step(1/60);
	$patrol=$s->airPatrol->snapshot();
	$phase=$patrol['seeker']['phase'] ?? '';
	if($phase==='chase' && $chase===null) $chase=[$run->match->now,$patrol];
	if($phase==='missed' && ($patrol['seeker']['driftPass'] ?? false)) $shook=true;
	if($phase==='return') $returned=true;
}
check($chase && $chase[1]['rivalDriver'] && $shook && $returned && $run->match->carrying,'Blue drifts out of the bumper chase and can return the prop using normal controls.');
check(!isset($patrol['glance']),'The CPU defense leaves the player in control of their camera.');

// Resume the closing instant with either car carrying. The same hit can also land after the box changes hands.
[$pose,$recording]=$chase;
$near=[$pose['x'],$pose['z'],$pose['yaw'],$pose['speed']]; $away=[1700,4000,0];
foreach([[false,false],[true,false],[true,true]] as [$rival,$stolen]) {
	$ownerIsRival=$rival!==$stolen;
	$state=$matchState(1,2,!$ownerIsRival,$ownerIsRival)+['twoGoals'=>true];
	$blueHome=$site('blue',0,-5000); $blueHome['team']='blue'; $blueHome['kind']='drop';
	$run=$setRound($state,[$farDepot,$blueHome],$rival ? $away : $near,$rival ? $near : $away);
	$recording['rivalDriver']=$rival;
	$recording['seeker']['clock']=3.8;
	$s->airPatrol->resume($recording);
	for($i=0;$i<6 && $s->airPatrol->carImpact===null;$i++) $s->step(1/60);
	check($s->airPatrol->carImpact!==null && ($rival ? $run->match->now : $s->car->state())['motion']==='tumbling','The original subject takes the arcade hit.');
	check($run->delivered===1 && $run->match->delivered===2,'A hit never awards a delivery.');
	if($stolen) {
		check($run->carrying && !$run->match->carrying && $run->notice===null,'A shot at the former carrier leaves the stolen package with its new owner.');
		continue;
	}
	check(!$run->carrying && !$run->match->carrying && $s->checkpointReadout()['title']==='PACKAGE DESTROYED','A direct hit clears the cargo on either car and announces the destruction.');
	$record=new TerrainSandbox\DemoEvents;
	$record->capture($s,$s->car->state(),0,100000);
	$events=TerrainSandbox\DemoEvents::import($record->export(),1)->at(0,$s->time,'car');
	check($s->checkpointReadout($events)===$s->checkpointReadout() && ($events['airPatrol']['rivalDriver'] ?? false)===$rival,'Replay preserves the hit car and the destroyed-box announcement.');
	for($i=0;$i<1800 && !$run->target();$i++) $s->step(1/60);
	check(($run->target()['kind'] ?? null)==='pickup','A replacement box spawns for the next contest.');
}
