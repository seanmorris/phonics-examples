<?php
declare(strict_types=1);

require_once (getenv('PHONICS_TERRAIN_ROOT') ?: dirname(__DIR__, 3).'/packages/terrain-phonics').'/autoload.php';
require_once dirname(__DIR__).'/autoload.php';

use TerrainPhonics\Landscape;
use TerrainPhonics\Recipe;
use TerrainSandbox\Car;
use TerrainSandbox\DeliveryDriver;
use TerrainSandbox\DeliveryRun;
use TerrainSandbox\DriveRegion;
use TerrainSandbox\Session;
use TerrainSandbox\PickupSearch;
use TerrainSandbox\PickupCover;

function check(bool $valid, string $message): void
{
	if(!$valid) throw new RuntimeException($message);
}

$s = new Session(['worldSize'=>16384,'heightScale'=>0,'detailAmplitude'=>0,'waterLevel'=>-10,'surround'=>'none']);
$s->camera->position = [0,25,0];
for($i=0; $i<8; $i++)
	$s->landscape->queue(['type'=>'raise','x'=>96*cos($i*M_PI/4),'z'=>96*sin($i*M_PI/4),'radius'=>84,'amount'=>7]);
$s->landscape->commit();
$action = static fn($name) => $s->input(['actions'=>[$name]],1/60,16/9);
$action('delivery');
while($s->findingCarSite()) $s->input([],1/60,16/9);
check($s->mode === 'car', 'Explore boards the driver');
$next = static function(string $kind) use ($s): array {
	for($i=0; $i<1500 && $s->navigationTarget() === null; $i++) $s->step(1/60);
	$site = $s->navigationTarget();
	check($site !== null && $site['kind'] === $kind && $site['color'] === DeliveryRun::COLORS[$kind], 'Correct leg and dye');
	$car = $s->car->state();
	check(hypot($site['x']-$car['x'],$site['z']-$car['z']) <= DeliveryRun::MAX_LEG, 'Site within driving radius');
	if($kind === 'pickup')
	{
		$ray = PickupCover::find($s->landscape,$car,$site);
		iterator_count($ray);
		check($ray->getReturn() !== null, 'Terrain conceals the crate at spawn');
	}
	check($site['y'] === $s->landscape->height($site['x'],$site['z']) && $site['y'] > $s->water->level(), 'Site on dry ground');
	return $site;
};
$pickup = $next('pickup');
$depot = $s->delivery->depot;
check($depot['kind'] === 'drop' && $s->delivery->sites() === [$depot,$pickup], 'Depot and pickup both appear from the first leg');
check(hypot($pickup['x']-$depot['x'],$pickup['z']-$depot['z']) >= .69*DeliveryRun::MAX_LEG, 'Open land uses the distant band');
$action('pause');
$time = $s->time;
$s->step(1.);
check($s->time === $time && $s->navigationTarget() === $pickup, 'Paused time and objective stay fixed');
$action('pause');

$from = $to = $s->car->state();
$from['x'] = $pickup['x']-12; $to['x'] = $pickup['x']+12;
$from['z'] = $to['z'] = $pickup['z']+6.;
$cross = static fn($a,$b) => $s->delivery->step($s->landscape,-10,$a,$b,$s->time);
check($cross(['y'=>20]+$from,['y'=>20]+$to) === null, 'Passing overhead leaves the box');
check($cross($from,['recoveries'=>1]+$to) === null, 'Vehicle recovery cannot collect a box');
check($cross($from,$to) !== null && $s->delivery->carrying && $s->navigationTarget() === $depot && $s->delivery->sites() === [$depot], 'Collecting removes only the box and points straight back to the depot');
check($s->checkpointReadout()===['title'=>'PACKAGE ACQUIRED','age'=>0.], 'Collecting a loose box announces acquisition');
$beacons = $s->delivery->beacons($s->time);
check($beacons === [$depot,['kind'=>'smoke','puffs'=>36]+$pickup], 'At collection the complete plume stays at the missing box');
$action('pause');
$s->step(2.);
check($s->delivery->beacons($s->time) === $beacons, 'Pause freezes the rising smoke');
$action('pause');
$collectedAt = $s->time;
$drop = $next('drop');
check($drop !== $pickup, 'The drop is a distinct leg');
$site = $s->car->checkedSite($s->landscape,-10,$drop['x'],$drop['z'],0,[]);
$s->car->spawn($site,$s->landscape,-10);
$s->step(1/60);
check($s->delivery->delivered === 1 && !$s->delivery->carrying, 'Drive into the drop to complete delivery');
check($s->checkpointReadout()['title']==='PACKAGE DELIVERED' && $s->checkpointReadout()['progress']==='1', 'Open-ended runs show the completed total');
$second = $next('pickup');
check($s->delivery->sites() === [$depot,$second] && $second !== $pickup, 'The original depot stays marked for a different second package');
$air = static fn(array $site, float $x, float $y, float $z) => [
	'x'=>$site['x']+$x,'y'=>$site['y']+$y,'z'=>$site['z']+$z,'motion'=>'airborne',
] + $to;
check($cross($air($second,-12,8.01,0),$air($second,12,8.01,0)) === null, 'A jump above the pickup ceiling misses');
check($cross($air($second,-12,-4,0),$air($second,12,-4,0)) === null, 'Passing under the site cannot collect it');
check($cross($air($second,-12,7,6.1),$air($second,12,7,6.1)) === null, 'A low jump just outside the six-meter pickup radius misses');
check($cross($air($second,-24,16,0),$air($second,24,4,0)) === null, 'Descending to pickup height after leaving the box misses');
check($cross($air($second,-24,14,0),$air($second,24,4,0)) !== null && $s->delivery->carrying,
	'Descending through the edge of the pickup collects the box even if the car crossed its center too high');
check($cross($air($depot,-24,6,12.1),$air($depot,24,6,12.1)) === null, 'A low jump just outside the twelve-meter depot radius misses');
check($cross($air($depot,12,12,0),$air($depot,12,8.01,0)) === null, 'Crossing above the depot keeps the box on board');
check($cross($air($depot,12,10,0),$air($depot,12,8,0)) !== null && $s->delivery->delivered === 2 && !$s->delivery->carrying,
	'Descending onto the eight-meter ceiling inside the depot completes the delivery');
$third = $next('pickup');
$beacons = $s->delivery->beacons($s->time);
check(count($beacons) === 4 && $beacons[2]['x'] === $pickup['x'] && $beacons[3]['x'] === $second['x'],
	'Rapid deliveries leave independent airborne columns beside the new live sites');
// Sample inside an emission cycle. A 1/60-second tick can round to either side of its boundary after adding a delay.
$midCycle = static fn(float $time): float => (floor($time * DeliveryRun::PUFFS_PER_SECOND) + .5) / DeliveryRun::PUFFS_PER_SECOND;
check($s->delivery->beacons($midCycle($collectedAt)+4.5)[2]['puffs'] === 18, 'Halfway through the rise only the upper eighteen puffs remain');
check($s->delivery->beacons($midCycle($s->time)+9.) === [$depot,$third], 'Each plume expires after its last puff leaves the top');
$s->input(['values'=>['waterLevel'=>2]],1/60,16/9);
check($s->navigationTarget() === null, 'Rising water retires the submerged box immediately');
check($s->delivery->sites() === [$depot], 'Flooding preserves the permanent depot marker');
$action('fly');
check($s->delivery === null && $s->navigationTarget() === null, 'Leaving the car ends the run');

$s->course->place('start','road',0,0,0,0);
$s->course->place('checkpoint','road',0,0,80,0);
$s->course->place('finish','road',0,0,160,0);
$s->input(['values'=>['waterLevel'=>-10]],1/60,16/9);
$action('car');
while($s->findingCarSite()) $s->input([],1/60,16/9);
check($s->navigationTarget()['z'] === 0.0, 'Checkpoint navigation initially leads to the start');
$s->race->advance($s->course,[0,0,-1],[0,0,1],0,1/60,'car',2);
check($s->navigationTarget()['z'] === 80.0, 'Crossing the start points to checkpoint one');
$s->race->advance($s->course,[0,0,79],[0,0,81],1,1/60,'car',2);
check($s->navigationTarget()['z'] === 160.0, 'The arrow and map target advances to the finish');
$s->race->advance($s->course,[0,0,159],[0,0,161],2,1/60,'car',2);
check($s->race->state === 'finished' && $s->navigationTarget() === null, 'Finishing clears the checkpoint arrow and map marker');
$action('delivery');
check($s->delivery !== null && $s->navigationTarget() === null, 'Package run takes over the navigation');
$action('delivery');
check($s->delivery === null && $s->navigationTarget() === null, 'Ending deliveries keeps the completed course out of the HUD');
$s->close();
// Keep this a work-count test so host load cannot hide a return to scanning entire gentle routes.
$gentle = new Landscape(['worldSize'=>8192,'spacing'=>1,'heightScale'=>0,'detailAmplitude'=>0]);
$gentle->queue(['type'=>'raise','x'=>0,'z'=>1500,'radius'=>12,'amount'=>10]);
$gentle->commit();
$origin = ['x'=>0.,'z'=>0.,'y'=>0.];
$region = new DriveRegion($gentle,-100.,$origin);
$goal = $region->nearest(192.,0.);
check($region->nearest(80.,0.) === $region->nearest(0.,0.) && $region->point($goal) === [192.,0.,0.],
	'The regional grid has a 192-meter link');
$before = $gentle->stats()['generated'];
$probe = $region->connect($goal);
foreach($probe as $_) {}
check($probe->getReturn() && $gentle->stats()['generated']-$before < 100,
	'An unedited dry link uses sparse probes even when there are edits elsewhere on the map');
$gentle->close();

// The long diagonal looks clear at coarse spacing, but a short trench cuts across it.
$cut=new Landscape(['worldSize'=>4096,'spacing'=>1,'heightScale'=>0,'detailAmplitude'=>0]);
$cut->queue(['type'=>'lower','x'=>564.,'z'=>564.,'radius'=>9.,'amount'=>6.]);
$cut->commit();
$home=['x'=>0.,'z'=>0.,'y'=>0.]; $away=['x'=>768.,'z'=>768.,'y'=>0.];
$grid=new DriveRegion($cut,-1.,$home);
$connected=$grid->connect($grid->nearest($away['x'],$away['z'])); iterator_count($connected);
check($connected->getReturn(),'There is a verified detour around the trench.');
$endpoints=[[0.,0.,0.],[768.,768.,0.]];
$coarse=$grid->coarseEdge(...$endpoints); iterator_count($coarse);
$fine=$grid->driveEdge(...$endpoints); iterator_count($fine);
check($coarse->getReturn() && !$fine->getReturn(),'Only the tire-width check detects the trench.');
$backbone=null; $published=[];
$path=$grid->drivingPath($home,$away,true,fn()=>true,static function(array $points) use (&$backbone): void {
	$backbone=$points;
});
foreach($path as $point) {
	if($point===null) continue;
	check($backbone!==null,'The complete detour is available before the car sets off.');
	$published[]=$point;
}
check($published[1][0]>20. && abs($published[1][0]-$published[1][1])<.01,
	'The driver can start toward the box while the far side is being checked.');
foreach([$backbone,$published,$path->getReturn()] as $waypoints) {
	check($waypoints[0]===$endpoints[0] && end($waypoints)===$endpoints[1],'Both the live and cached path reach the box.');
	for($i=1;$i<count($waypoints);$i++) {
		$leg=$grid->driveEdge($waypoints[$i-1],$waypoints[$i]); iterator_count($leg);
		check($leg->getReturn(),'Rejoining the known route leaves no unchecked link across the trench.');
	}
}
$cut->close();

// The old 64-meter grade average accepted this level eight-meter-high shelf with a narrow vertical lip.
$relief = new Landscape(['worldSize'=>1164,'spacing'=>1,'heightScale'=>0,'detailAmplitude'=>0,'surround'=>'none']);
$relief->queue(['type'=>'road','points'=>[[176,8,0],[208,8,0]],'width'=>28,'shoulder'=>1,'crown'=>0]);
$relief->commit();
$start = ['x'=>.5,'z'=>.25,'y'=>0.];
$region = new DriveRegion($relief,-5.,$start);
$reachable = static function(DriveRegion $region, float $x, float $z): bool {
	$id = $region->nearest($x,$z);
	if($id === null) return false;
	$probe = $region->connect($id);
	foreach($probe as $_) {}
	return $probe->getReturn();
};
check($relief->height(192,0) === 8. && !$reachable($region,192,0), 'A flat mesa beyond a short cliff is disconnected');
check($reachable($region,384,0), 'The floor on the far side remains reachable around the shelf');
$onShelf = $region->containsPosition(193.,1.);
foreach($onShelf as $_) {}
check(!$onShelf->getReturn(), 'An off-grid car on the shelf cannot borrow the depot component');
$before = $relief->stats()['generated'];
check($reachable($region,384,0) && $relief->stats()['generated'] === $before, 'A known route requires no terrain samples');
$relief->queue(['type'=>'road','points'=>[[96,0,0],[176,8,0],[208,8,0]],'width'=>16,'shoulder'=>1,'crown'=>0]);
$relief->commit();
check($reachable(new DriveRegion($relief,-5.,$start),192,0), 'A new gentle ramp connects the previously isolated shelf');
$relief->close();

// The dry endpoints even have identical heights. A narrow submerged channel cuts all the way across the map.
$channel = new Landscape(['worldSize'=>1164,'spacing'=>1,'heightScale'=>0,'detailAmplitude'=>0,'surround'=>'none']);
foreach([[-582,0],[0,582]] as [$from,$to])
	$channel->queue(['type'=>'road','points'=>[[115,-.6,$from],[115,-.6,$to]],'width'=>6,'shoulder'=>4,'crown'=>0]);
$channel->commit();
check(!$reachable(new DriveRegion($channel,-.5,$start),192,0), 'An edge cannot bridge a narrow flooded channel');
check($reachable(new DriveRegion($channel,-5.,$start),192,0), 'Lowering water opens a traversable dry crossing');
$channel->close();

// This natural canyon span climbs only 6 m over 192 m. Its final lip has a local grade over 50%.
$sandstone = new Session;
$sandstone->input(['actions'=>[['type'=>'generate','preset'=>'canyon','seed'=>'sandstone']]],1/60,16/9);
$land = $sandstone->landscape;
$a = [-376.,-2314.,$land->height(-376.,-2314.)];
$b = [-568.,-2314.,$land->height(-568.,-2314.)];
$region = new DriveRegion($land,$sandstone->water->level(),['x'=>$a[0],'z'=>$a[1],'y'=>$a[2]]);
$checkSpan = new ReflectionMethod(DriveRegion::class,'driveEdge');
foreach([[$a,$b],[$b,$a]] as [$from,$to])
{
	$probe = $checkSpan->invoke($region,$from,$to);
	foreach($probe as $_) {}
	check(!$probe->getReturn(), 'A low overall grade cannot hide the sharp natural lip in either direction');
}
$sandstone->close();

// On the default canyon a straight drive to these sites runs into a mesa. Valley bends make the route possible.
$canyon = new Session;
$canyon->input(['actions'=>[['type'=>'generate','preset'=>'canyon','seed'=>'first-light'],'car']],1/60,16/9);
while($canyon->findingCarSite()) $canyon->input([],1/60,16/9);
$car = $canyon->car->state();
$car['y'] = $canyon->landscape->height($car['x'],$car['z']);
$valley = new Recipe(['wallHeight'=>0.] + $canyon->landscape->recipe());
$planner = new PickupSearch($canyon->landscape,$canyon->water->level(),$car);
foreach([0.,.5,1.] as $phase)
{
	$search = $planner->find($car,$phase);
	foreach($search as $_) {}
	$box = $search->getReturn();
	check($box !== null && hypot($box['x']-$car['x'],$box['z']-$car['z'])>3800, 'Distant canyon-floor pickup');
	check($box['y'] <= $valley->height($box['x'],$box['z'])+24., 'Pickup stays on the local canyon floor');
	$peak = -INF;
	for($i=1;$i<128;$i++)
		$peak = max($peak,$canyon->landscape->height(round($car['x']+($box['x']-$car['x'])*$i/128),
			round($car['z']+($box['z']-$car['z'])*$i/128)));
	check($peak>max($car['y'],$box['y'])+90., 'The direct line climbs above the available floor route');
}
// Even when the driver starts on top, the local, seed-specific valley floor still governs placement.
$rim = null;
for($x=0; $x<=3000 && $rim === null; $x+=96)
{
	$y = $canyon->landscape->height($x,0);
	if($y > $valley->height($x,0)+500.) $rim = ['x'=>(float)$x,'z'=>0.,'y'=>$y];
}
check($rim !== null, 'Fixture has a high natural plateau');
$search = (new PickupSearch($canyon->landscape,$canyon->water->level(),$rim))->find($rim,0.);
foreach($search as $_) {}
check($search->getReturn() === null, 'Starting on the plateau never authorizes a box on its top');
$canyon->close();
// Ordinary car boarding can use a mesa. Starting deliveries from the seat or the fly camera must choose a floor depot.
foreach([false,true] as $alreadyDriving)
{
	$river = new Session;
	$actions = [['type'=>'generate','preset'=>'canyon','seed'=>'river']];
	if($alreadyDriving) $actions[] = 'car';
	$river->input(['actions'=>$actions],1/60,16/9);
	while($river->findingCarSite()) $river->input([],1/60,16/9);
	$floor = PickupSearch::floorTest($river->landscape);
	if($alreadyDriving)
	{
		$seat = $river->car->state();
		check(!$floor($seat['x'],$seat['z'],$seat['y']), 'Regular driving can board on the river mesa');
	}
	$river->input(['actions'=>['delivery']],1/60,16/9);
	while($river->findingCarSite())
	{
		$river->step(1/60);
		check($river->delivery->depot === null, 'An unfinished boarding search cannot anchor the depot');
		$river->input([],1/60,16/9);
	}
	for($i=0; $i<20000 && $river->navigationTarget() === null; $i++) $river->step(1/60);
	$depot = $river->delivery->depot;
	$site = $river->navigationTarget();
	check($site !== null && $floor($depot['x'],$depot['z'],$depot['y']) && $floor($site['x'],$site['z'],$site['y']),
		'River canyon starts a playable floor-to-floor run');
	$ray = PickupCover::find($river->landscape,$river->car->state(),$site);
	iterator_count($ray);
	check($ray->getReturn() !== null, 'River pickup is screened by terrain');
	$river->close();
}

$mountain = new Session;
$mountain->input(['actions'=>[['type'=>'generate','preset'=>'mountain','seed'=>'first-light'],'car']],1/60,16/9);
while($mountain->findingCarSite()) $mountain->input([],1/60,16/9);
$start = $mountain->car->state();
$start['y'] = $mountain->landscape->height($start['x'],$start['z']);
$find = (new PickupSearch($mountain->landscape,$mountain->water->level(),$start))->find($start,0.);
foreach($find as $_) {}
$box = $find->getReturn();
check($box !== null && PickupCover::blocks($mountain->landscape,$start,$box,$box['cover'])
	&& hypot($box['x']-$start['x'],$box['z']-$start['z'])>=DeliveryRun::MIN_LEG, 'Mountain pickups clear the one-mile depot radius');
$mountain->close();

// A short island cannot host a delivery. Extending the dry causeway beyond one mile makes the run possible.
$island = new Landscape(['worldSize'=>4096,'heightScale'=>0,'detailAmplitude'=>0]);
$island->queue(['type'=>'road','points'=>[[-58,3,0],[58,3,0]],'width'=>10,'shoulder'=>1,'crown'=>0]);
$island->commit();
$start = ['x'=>0.,'z'=>0.,'y'=>3.,'motion'=>'driving','speed'=>0.,'recoveries'=>0];
$run = new DeliveryRun;
for($i=0; $i<5000; $i++)
{
	$message = $run->step($island,1.,$start,$start,0.);
	if($message !== null) break;
}
check(str_contains($message ?? '', 'behind terrain') && $run->target() === null, 'The open island has no concealed pickup');
$turned = ['yaw'=>M_PI]+$start;
check($run->step($island,1.,$start,$turned,0.) === null && !$run->searchPending(), 'Turning in place cannot create cover');
// A short crest is traversable on the island and rises above the box.
$island->queue(['type'=>'road','points'=>[[40,3,0],[1808,3,0]],'width'=>10,'shoulder'=>1,'crown'=>0]);
$island->queue(['type'=>'raise','x'=>76,'z'=>0,'radius'=>40,'amount'=>5]);
$island->commit();
$run->refit($island,1.);
$high = ['y'=>30.]+$start;
do {
	$message = $run->step($island,1.,$high,$high,0.);
	while($run->advanceSearch(5.)) {}
} while($message === null && $run->searchPending());
check($run->target() === null, 'From above the crest the box is exposed');
check($run->step($island,1.,$high,$start,0.) === 'Searching for a reachable pickup…', 'Landing retries the search');
while($run->advanceSearch(5.)) {}
check($run->target() === null, 'Between-frame work leaves publication to the simulation');
$run->step($island,1.,$start,$high,0.);
check($run->target() === null && !$run->searchPending(), 'Clearing the crest before publication rejects stale cover');
for($i=0; $i<5000 && $run->target() === null; $i++)
{
	$run->step($island,1.,$start,$start,0.);
	while($run->advanceSearch(5.)) {}
}
$box = $run->target();
check($box !== null && $box['x']>=DeliveryRun::MIN_LEG && abs($box['z'])<6, 'The search finds the screened end of the mile-long causeway');
check(!$run->searchPending() && !$run->advanceSearch(5.), 'A published pickup needs no timer work');
$car=new Car;
$car->spawn($car->checkedSite($island,1.,0.,0.,M_PI/2,[]),$island,1.);
$run->driver=new DeliveryDriver;
$backedOut=false;
for($tick=0;$tick<24000 && !$run->delivered;$tick++) {
	$before=$car->state();
	[$pedal,$steer,$handbrake,$boost]=$run->driverControls($island,1.,$before);
	check($car->step(1/60,$pedal,$steer,$island,1.,$handbrake,nitrousHeld:$boost),'The courier stays on dry ground.');
	$after=$car->state();
	$backedOut=$backedOut || ($run->carrying && $after['speed'] < -3.);
	$run->step($island,1.,$before,$after,$tick/60);
}
check($backedOut && $run->delivered===1,'A road too narrow for a U-turn still supports a complete delivery.');
$run->refit($island,1.);
$run->step($island,1.,$start,$start,0.);
$run->refit($island,12.);
check(!$run->advanceSearch(5.) && !$run->searchPending(), 'Flooding cancels outstanding search work');
$island->close();
// The same approach should cross a mild crest fast, slow for a sharper one and bypass a steep face.
$crestRun = static function(float $rise): array {
	$land=new Landscape(['worldSize'=>4096,'spacing'=>2,'heightScale'=>0,'detailAmplitude'=>0]);
	$land->queue(['type'=>'raise','x'=>0,'z'=>0,'radius'=>85,'amount'=>$rise]); $land->commit();
	$depot=['x'=>0.,'z'=>-384.,'y'=>0.,'kind'=>'drop']; $goal=['x'=>0.,'z'=>384.,'y'=>0.,'kind'=>'pickup'];
	$car=new Car; $car->spawn($car->checkedSite($land,-6.,0.,-384.,0.,[]),$land,-6.);
	$driver=new DeliveryDriver; $map=new PickupSearch($land,-6.,$depot);
	$apexSpeed=0.; $side=0.;
	for($i=0;$i<9000;$i++) {
		$p=$car->state();
		check($p['motion']!=='tumbling' && !$p['recoveries'],'The driver crosses the test terrain under control.');
		if($p['z']>381.) break;
		if(abs($p['z'])<5.) $apexSpeed=max($apexSpeed,$p['speed']);
		$side=max($side,abs($p['x']));
		[$pedal,$steer,$brake,$boost]=$driver->controls($map,$land,$p,$goal);
		$car->step(1/60,$pedal,$steer,$land,-6.,$brake,nitrousHeld:$boost);
	}
	check($p['z']>381.,'The driver reaches the far side.');
	$land->close();
	return [$apexSpeed,$side];
};
[$gentleSpeed,$gentleOffset]=$crestRun(3.);
[$sharpSpeed,$sharpOffset]=$crestRun(8.);
[, $cliffOffset]=$crestRun(14.);
check($gentleSpeed>100.*Car::MPS_PER_MPH && $sharpSpeed<.8*$gentleSpeed && max($gentleOffset,$sharpOffset)<2.
	&& $cliffOffset>85.,'The preview of the slope and landing determines whether to carry speed, slow down or go around.');

// Drive the real controls and suspension through a turn or crest. Measure the maneuver before scoring.
$driveLeg=static function(Landscape $land, float $water, float $goalX, float $goalZ): array {
	$home=['x'=>0.,'z'=>-576.,'y'=>$land->height(0.,-576.),'kind'=>'drop'];
	$goal=['x'=>$goalX,'z'=>$goalZ,'y'=>$land->height($goalX,$goalZ),'kind'=>'pickup'];
	$car=new Car; $car->spawn($car->checkedSite($land,$water,0.,-576.,0.,[]),$land,$water);
	$driver=new DeliveryDriver; $map=new PickupSearch($land,$water,$home);
	$lastSlide=-1000; $caught=false; $flew=false; $landed=false; $apex=0.;
	for($i=0;$i<6000;$i++) {
		$p=$car->state();
		check(!$p['recoveries'] && !in_array($p['motion'],['tumbling','overturned'],true),'The delivery car stays upright.');
		if(hypot($p['x']-$goalX,$p['z']-$goalZ)<6.) break;
		if(abs($p['z'])<6.) $apex=max($apex,$p['speed']);
		if(abs($p['z'])<80. && $p['motion']==='airborne') $flew=true;
		if($flew && $p['wheelContacts']>=3 && abs($p['z'])<100.) $landed=true;
		[$pedal,$wheel,$brake,$boost]=$driver->controls($map,$land,$p,$goal);
		if($brake && $p['speed']>10. && abs($wheel)>.1 && $p['drift']*$goalX>0.) $lastSlide=$i;
		if($boost && !$brake && $i-$lastSlide<30 && abs($p['drift'])>.02) $caught=true;
		check($car->step(1/60,$pedal,$wheel,$land,$water,$brake,nitrousHeld:$boost),'The off-road line stays dry.');
	}
	check($i<6000,'The driver completes the leg.');
	$land->close();
	return [$caught,$apex,$landed];
};
foreach([-1,1] as $side) {
	// The flooded inside of the L forces a turn. A dry shoulder gives a handbrake slide room to finish.
	$land=new Landscape(['worldSize'=>4096,'spacing'=>2,'heightScale'=>0,'detailAmplitude'=>0]);
	foreach([[[0,4,-606],[0,4,0]],[[0,4,0],[$side*810,4,0]]] as $points)
		$land->queue(['type'=>'road','points'=>$points,'width'=>46,'shoulder'=>2]);
	$land->commit();
	[$caught]=$driveLeg($land,1.,$side*710.,0.);
	check($caught,'The CPU initiates the slide into the turn, releases the handbrake and spends nitrous to catch it.');
}
$apex=[];
foreach([0.,.23] as $bank) {
	$land=new Landscape(['worldSize'=>4096,'spacing'=>2,'heightScale'=>0,'detailAmplitude'=>0]);
	$land->queue(['type'=>'road','width'=>16,'shoulder'=>2,
		'points'=>[[0,0,-310],[0,0,-110],[0,.4,-57],[0,6.2,-8],[0,7.2,0],[0,7.2,12],[0,7.2,90],[0,7.2,430]],
		'banks'=>[0,0,0,0,$bank,$bank,$bank,0]]);
	$land->commit();
	[, $speed,$landed]=$driveLeg($land,-6.,0.,384.);
	if($bank===0.) check($landed,'The driver takes air and regains tire contact on the level landing.');
	$apex[]=$speed;
}
check($apex[0]>60.*Car::MPS_PER_MPH && $apex[0]>1.25*$apex[1], 'The same launch permits more speed when the landing is flat.');

// Near cruising speed, the only reason to spend nitrous here is to catch a slide in the exit direction.
$flat=new Landscape(['worldSize'=>8192,'heightScale'=>0,'detailAmplitude'=>0]);
$home=['x'=>0.,'z'=>0.,'y'=>0.,'kind'=>'drop'];
$goal=['x'=>0.,'z'=>3000.,'y'=>0.,'kind'=>'pickup'];
$map=new PickupSearch($flat,-10.,$home);
$car=new Car;
$car->spawn($car->checkedSite($flat,-10.,0.,0.,0.,[]),$flat,-10.);
$rolling=new Car;
$rolling->resume(['speed'=>20.] + $car->state(),$car->motion(),$flat,-10.);
$takeover=new DeliveryDriver;
$closedDistance=false;
for($tick=0;$tick<1000;$tick++) {
	[$pedal,$steer,$brake,$boost]=$takeover->controls($map,$flat,$rolling->state(),$goal);
	if($takeover->status!=='Planning off-road route') break;
	$rolling->step(1/60,$pedal,$steer,$flat,-10.,$brake,nitrousHeld:$boost);
	if($rolling->state()['z']>1. && $pedal>0.) { $closedDistance=true; break; }
}
check($closedDistance,'On a rolling takeover the driver accelerates toward the box while surveying the remaining ground.');
$pose=['speed'=>Car::TOP_SPEED_MPH*Car::MPS_PER_MPH-3.] + $car->state();
$driver=new DeliveryDriver;
for($tick=0;$tick<3000;$tick++) {
	$driver->controls($map,$flat,$pose,$goal);
	if($driver->status==='Driving to pickup') break;
}
check($driver->status==='Driving to pickup','The test car has a fully surveyed straight.');
check(!$driver->controls($map,$flat,$pose,$goal)[3], 'Cruising near the limit preserves the bottle.');
foreach([-.23,.23] as $slip) {
	$skid=['drift'=>$slip]+$pose;
	$corrected=new Car; $coasting=new Car;
	$corrected->resume($skid,$car->motion(),$flat,-10.);
	$coasting->resume($skid,$car->motion(),$flat,-10.);
	[$pedal,$steer,$brake,$boost]=$driver->controls($map,$flat,$skid,$goal);
	check($boost && !$brake && $pedal===0. && $steer===0.,'A sliding car pointing along the exit gets a stabilization pulse.');
	$corrected->step(1/60,$pedal,$steer,$flat,-10.,$brake,nitrousHeld:$boost);
	$coasting->step(1/60,$pedal,$steer,$flat,-10.,$brake);
	check(abs($corrected->state()['drift'])<abs($coasting->state()['drift']), 'The pulse reduces actual sideslip in either direction.');
	foreach([['yaw'=>$slip],['wheelContacts'=>2],['nitrous'=>0.],['motion'=>'airborne'],['speed'=>-4.]] as $condition)
		check(!$driver->controls($map,$flat,$condition+$skid,$goal)[3], 'Recovery boost needs alignment, tire contact, charge and forward motion.');
}
// A long jump spans more stations than the driver's local cursor search can see from the launch.
for($z=2.;$z<=180.;$z+=2.) $driver->controls($map,$flat,['motion'=>'airborne','wheelContacts'=>0,'z'=>$z]+$pose,$goal);
[$pedal,,$handbrake,$boost]=$driver->controls($map,$flat,['z'=>182.,'speed'=>24.]+$pose,$goal);
check(!$handbrake && ($pedal>0. || $boost),'Touchdown resumes the surveyed route on the first tick.');
$flat->close();

// Force one unit of route work per tick on a rolling takeover, with no cached route to the box.
$open=new Landscape(['worldSize'=>16384,'spacing'=>2,'heightScale'=>.04,'detailAmplitude'=>0,'wallHeight'=>0]);
$water=-1000.;
$home=['x'=>0.,'z'=>0.,'y'=>$open->height(0.,0.),'kind'=>'drop'];
$box=['x'=>0.,'z'=>4000.,'y'=>$open->height(0.,4000.),'kind'=>'pickup'];
$car=new Car;
$car->spawn($car->checkedSite($open,$water,0.,0.,0.,[]),$open,$water);
$car->resume(['speed'=>12.]+$car->state(),$car->motion(),$open,$water);
$map=new PickupSearch($open,$water,$home);
$driver=new DeliveryDriver(1);
for($tick=0;$tick<600;$tick++) {
	$p=$car->state();
	[$pedal,$steer,$brake,$boost]=$driver->controls($map,$open,$p,$box);
	check($p['speed']>1.,'A slow route survey keeps the rolling car moving on verified open ground.');
	check($car->step(1/60,$pedal,$steer,$open,$water,$brake,nitrousHeld:$boost),'The provisional approach stays driveable.');
}
check($driver->status==='Planning off-road route' && $car->state()['z']>150.,
	'The driver closes distance for ten seconds while the distant route is still being checked.');
$open->close();

// A driver taking over from the other side of the box should keep going if the depot is ahead.
$open=new Landscape(['worldSize'=>8192,'heightScale'=>0.,'detailAmplitude'=>0.]);
$start=['x'=>0.,'z'=>-600.,'y'=>0.,'yaw'=>0.];
$box=['x'=>0.,'z'=>0.,'y'=>0.,'kind'=>'pickup'];
foreach([[0.,1600.],[1600.,0.],[-1600.,0.]] as [$dx,$dz]) {
	$depot=['x'=>$dx,'z'=>$dz,'y'=>0.,'kind'=>'drop'];
	$map=new PickupSearch($open,-10.,$depot);
	$line=$map->drivingLine($start,$box); iterator_count($line);
	$turn=$map->exitAt($box);
	check($turn!==null,'The open scoring site has a checked departure.');
	[$x,$z]=$turn[array_key_last($turn)]; [$ax,$az]=$turn[count($turn)-2];
	$heading=atan2($x-$ax,$z-$az)-atan2($dx,$dz);
	check(abs(atan2(sin($heading),cos($heading)))<.01 && hypot($dx-$x,$dz-$z)<hypot($dx,$dz),
		'The departure turns toward a side-on depot or continues straight to one ahead.');
}
$open->close();

// Start from the real Lab action. Seed the pickup bearing so this exercise always has a mesa in the way.
$cpu=new Session;
$cpu->input(['actions'=>[['type'=>'generate','preset'=>'canyon','seed'=>'first-light'],'delivery-cpu']],1/60,16/9);
while($cpu->findingCarSite()) $cpu->input([],1/60,16/9);
$run=$cpu->delivery;
(new ReflectionProperty(DeliveryRun::class,'phase'))->setValue($run,1.4);
$crossings=[]; $usedNitrous=false;
$peak=0.; $box=null; $tookWheel=false; $inAir=false; $lateral=0.;
for($tick=0; $tick<36000 && !$run->delivered; $tick++) {
	$site=$run->target();
	$cpu->step(1/60);
	$p=$cpu->car->state(); $peak=max($peak,$p['speed']);
	$inAir=$inAir || $p['motion']==='airborne';
	$usedNitrous=$usedNitrous || $p['nitrous']<.98;
	if($site!==null && $site!==$run->target()) $crossings[$site['kind']]=$p['speed'];
	check(!in_array($p['motion'],['overturned','tumbling'],true) && !$p['recoveries'],'The courier keeps control on both legs.');
	if(!$run->carrying && $run->target()!==null) {
		$box=$run->target(); $home=$run->depot;
		$dx=$box['x']-$home['x']; $dz=$box['z']-$home['z'];
		$lateral=max($lateral,abs(($p['x']-$home['x'])*$dz-($p['z']-$home['z'])*$dx)/hypot($dx,$dz));
	}
	if($run->carrying && !$tookWheel) {
		$tookWheel=true;
		$cpu->input(['actions'=>['delivery-cpu']],1/60,16/9);
		check($run->driver===null && $cpu->delivery===$run && $run->target()===$run->depot,'Taking the wheel keeps the cargo and depot.');
		$cpu->input(['actions'=>['delivery-cpu']],1/60,16/9);
	}
}
check($run->delivered===1 && $tookWheel && $inAir && $peak>90.*Car::MPS_PER_MPH && $lateral>200.,
	'The CPU takes a fast route around the mesa, clears crests and returns the box through the ordinary scoring system.');
check($usedNitrous, 'The courier spends real nitrous over the Canyon route.');
check(count($crossings)===2 && min($crossings)>45.*Car::MPS_PER_MPH, 'On open exits the car scores both the box and the depot at speed.');
$scored=$cpu->car->state();
for($i=0;$i<30;$i++) $cpu->step(1/60);
$p=$cpu->car->state();
check(hypot($p['x']-$scored['x'],$p['z']-$scored['z'])>10. && $p['speed']>.85*$scored['speed'],
	'The driver carries its speed past the depot while the next box is being selected.');
$driver=$run->driver;
$level=$cpu->water->level();
$run->refit($cpu->landscape,$run->depot['y']+2.);
check($run->driver!==$driver && $run->driverControls($cpu->landscape,$run->depot['y']+2.,$cpu->car->state())===[0.,0.,true,false],
	'Flooding the depot drops the old driving plan and holds the car.');
$run->refit($cpu->landscape,$level);
$cpu->input(['actions'=>['delivery']],1/60,16/9);
check($cpu->delivery===null && $cpu->mode==='car','Ending the CPU run gives the same car back to the player.');
$cpu->close();
// This Coast pickup is visible to the route planner through a long dry diagonal. The depot tree
// instead reaches it via the far end of a valley and a right-angle turn on the final approach.
$coast=new Session;
$coast->input(['actions'=>[['type'=>'generate','preset'=>'coast','seed'=>'first-light'],'delivery-cpu']],1/60,16/9);
while($coast->findingCarSite()) $coast->input([],1/60,16/9);
$run=$coast->delivery;
(new ReflectionProperty(DeliveryRun::class,'phase'))->setValue($run,.4);
$previous=$coast->car->state(); $distance=0.; $range=0.; $peak=0.; $last400=null; $departure=null;
for($tick=0;$tick<12000 && !$run->carrying;$tick++) {
	$box=$run->target();
	$coast->step(1/60);
	$p=$coast->car->state();
	check(!$p['recoveries'] && !in_array($p['motion'],['tumbling','overturned'],true),'The courier stays upright and dry on Coast.');
	if($box!==null) {
		$remaining=hypot($p['x']-$box['x'],$p['z']-$box['z']);
		if($departure===null) {
			$departure=$tick;
			$range=hypot($previous['x']-$box['x'],$previous['z']-$box['z']);
		}
		if($remaining<400.) $last400 ??= $tick;
		$distance+=hypot($p['x']-$previous['x'],$p['z']-$previous['z']);
		$peak=max($peak,$p['speed']);
	}
	$previous=$p;
}
check($run->carrying && $distance<1.08*$range && $peak>160.*Car::MPS_PER_MPH,
	'The Coast courier takes the open diagonal and uses the full car on the straights.');
check($departure!==null && $last400!==null && $tick-$departure<115*60 && $tick-$last400<11*60,
	'The driver collects the Coast box at speed on its first approach.');
$coast->close();
// This eastern Coast pickup has a clear diagonal. Following the first depot-tree edge instead
// gains only 64 meters in the first 200 driven and sends the car straight up the inland slope.
$coast=new Session;
$coast->input(['actions'=>[['type'=>'generate','preset'=>'coast','seed'=>'first-light'],'delivery-cpu']],1/60,16/9);
while($coast->findingCarSite()) $coast->input([],1/60,16/9);
$run=$coast->delivery;
// Measure progress at four survey steps per tick, independent of CPU scheduling on the test runner.
$run->driver=new DeliveryDriver(4, surveyBudgetNs:null);
(new ReflectionProperty(DeliveryRun::class,'phase'))->setValue($run,3.8);
$travel=0.; $departure=$ready=$initialRange=null; $firstGain=null;
$collected=null; $pickupYaw=0.; $pickupRange=0.; $turned=null; $overshoot=0.;
for($tick=0;$tick<18000 && !$run->delivered;$tick++) {
	$target=$run->target(); $before=$coast->car->state();
	$coast->step(1/60); $after=$coast->car->state();
	check(!$after['recoveries'] && $after['motion']!=='tumbling','The eastern Coast route stays driveable in both directions.');
	if($collected!==null) {
		$yaw=$after['yaw']-$pickupYaw;
		if(abs(atan2(sin($yaw),cos($yaw)))>deg2rad(5.)) $turned ??= $tick;
		$range=hypot($run->depot['x']-$after['x'],$run->depot['z']-$after['z']);
		$overshoot=max($overshoot,$range-$pickupRange);
		if($tick-$collected<=4*60) check($after['speed']>4.,'The car stays in motion through the pickup turn.');
	} elseif($run->carrying) {
		$collected=$tick; $pickupYaw=$after['yaw'];
		$pickupRange=hypot($run->depot['x']-$after['x'],$run->depot['z']-$after['z']);
	}
	if(($target['kind']??null)!=='pickup') continue;
	$departure ??= $tick;
	$initialRange ??= hypot($target['x']-$before['x'],$target['z']-$before['z']);
	if($run->driver->status==='Driving to pickup') $ready ??= $tick;
	$travel+=hypot($after['x']-$before['x'],$after['z']-$before['z']);
	if($travel>=200. && $firstGain===null) $firstGain=$initialRange-hypot($target['x']-$after['x'],$target['z']-$after['z']);
}
check($ready!==null && $ready-$departure<120, 'The connected Coast route is ready within two simulated seconds.');
check($firstGain>180., 'The Coast courier closes more than 180 meters in its first 200 meters of travel.');
check($run->delivered===1, 'The Coast courier completes the delivery.');
check($turned!==null && $turned-$collected<90 && $overshoot<100.,
	'The courier begins turning at collection while the homeward survey is still running.');
$coast->close();
echo "Delivery legs, crossings and shared checkpoint navigation passed.\n";
