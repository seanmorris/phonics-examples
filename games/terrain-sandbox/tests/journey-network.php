<?php
declare(strict_types=1);
require dirname(__DIR__).'/autoload.php';
require dirname(__DIR__,3).'/packages/terrain-phonics/autoload.php';
use TerrainPhonics\{JoinedTerrain,Landscape};
use TerrainSandbox\{Car,JourneyAtlas,JourneyDriver,JourneyNetwork,JourneyRoad,JourneySigns,Session};

function networkCheck(bool $ok,string $message): void { if(!$ok) throw new RuntimeException($message); }
function settleNetwork(Session $s): void { while($s->preparingRoad()) $s->input([],0.,1.,9.); }

// A short section of genuine journey pavement exercises both fork choices with the normal tires and gearbox.
$roadRecipe=JourneyRoad::recipe('rolling-prairie',['rolling-prairie','rolling-prairie'],16384);
$testLand=new Landscape($roadRecipe); $edge=$testLand->recipe()['worldSize']/2;
foreach([[[$edge-650.,80.,0.],[$edge-450.,80.,0.]],
	[[$edge-450.,80.,0.],[$edge-320.,80.,-25.],[$edge-170.,80.,-100.],[$edge,80.,-100.]],
	[[$edge-450.,80.,0.],[$edge-320.,80.,25.],[$edge-170.,80.,100.],[$edge,80.,100.]]] as $points)
	$testLand->queue(['type'=>'road','width'=>28.,'shoulder'=>18.,'points'=>$points]);
$testLand->commit();
$nearEast = $edge - 5.;
networkCheck(JourneyRoad::crossingZ($testLand, $nearEast, -20.) < -90.
	&& JourneyRoad::crossingZ($testLand, $nearEast, 20.) > 90.
	&& JourneyRoad::crossingZ($testLand, 0., 31.) === 31., 'Warm the nearest intersecting arm and keep the off-road prediction where no arm crosses.');
foreach([0,1] as $exit) {
	$car=new Car;
	$site=$car->checkedSite($testLand,-10.,$edge-600.,0.,M_PI/2,[]);
	$car->spawn($site,$testLand,-10.);
	$driver=JourneyDriver::board($testLand,$car->state(),$exit);
	networkCheck($driver?->exit===$exit,'Both exits are reachable before the fork.');
	for($i=0;$i<3600 && !$driver->arrived;$i++) {
		[$pedal,$steer,$handbrake,$boost]=$driver->controls($car->state());
		networkCheck($car->step(1/60,$pedal,$steer,$testLand,-10.,$handbrake,[],$boost),'CPU stays on supported ground.');
		if(($i%30)===0) {
			$p=$car->state();
			networkCheck(Car::onPavement($testLand,$p['x'],$p['z']),'CPU follows the pavement through the fork.');
		}
	}
	$p=$car->state();
	networkCheck($driver->arrived && $p['x']>$edge-35. && abs($p['z']-($exit ? 100. : -100.))<4.,
		'The car physically reaches the selected exit.');
}
$testLand->close();

// Two long straights joined by a 90-degree bend. Exercise boost, braking, and the distance-based refill.
$highway=new Landscape($roadRecipe);
$x=$edge-3400.; $radius=100.; $handle=4./3.*tan(M_PI/8.)*$radius;
$pavement=['type'=>'road','width'=>28.,'shoulder'=>18.];
$highway->queue($pavement+['points'=>[[$x,80.,-3500.],[$x,80.,0.]]]);
$highway->queue($pavement+['points'=>[[$x,80.,0.],[$x+$radius,80.,$radius]],
	'handles'=>[['out'=>[0.,0.,$handle]],['in'=>[-$handle,0.,0.]]]]);
$highway->queue($pavement+['points'=>[[$x+$radius,80.,$radius],[$edge,80.,$radius]]]);
$highway->commit();
$car=new Car;
$car->spawn($car->checkedSite($highway,-10.,$x,-3480.,0.,[]),$highway,-10.);
$driver=JourneyDriver::board($highway,$car->state(),0);
$peak=$entrySpeed=$insideCut=0.; $handAt=-100;
$launchBoost=$braked=$exitBoost=$caughtSlide=false;
for($i=0;$i<12000 && !$driver->arrived;$i++) {
	$p=$car->state();
	[$pedal,$steer,$handbrake,$boost]=$driver->controls($p);
	networkCheck($car->step(1/60,$pedal,$steer,$highway,-10.,$handbrake,[],$boost),'Highway remains drivable.');
	$q=$car->state();
	$burned=$q['nitrous']<$p['nitrous'];
	networkCheck(!($handbrake && $boost),'Release the rear tires before catching the slide.');
	if($handbrake && $p['speed']>24.) $handAt=$i;
	if($i-$handAt<20 && $burned && abs($p['drift'])>.025) $caughtSlide=true;
	if($q['x']>$x && $q['x']<$x+$radius && $q['z']>0. && $q['z']<$radius)
		$insideCut=max($insideCut,$radius-hypot($q['x']-($x+$radius),$q['z']));
	if($p['z']<0.) {
		$peak=max($peak,$q['speed']);
		$launchBoost=$launchBoost || $burned;
		$braked=$braked || ($p['z']>-1200. && $pedal<0. && !$boost);
		if($q['z']>=0.) $entrySpeed=$q['speed'];
	}
	if($p['x']>$x+$radius) $exitBoost=$exitBoost || $burned;
	if($i%30===0) networkCheck(Car::onPavement($highway,$q['x'],$q['z']),'The racing line stays on the pavement.');
}
networkCheck($launchBoost && $peak>235.*Car::MPS_PER_MPH,'The CPU spends nitrous and approaches top speed on a clear straight.');
networkCheck($braked && $entrySpeed>0. && $entrySpeed<45.,'The CPU releases boost and brakes before a tight bend.');
networkCheck($caughtSlide && $insideCut>3. && $insideCut<$pavement['width']/2.,
	'Use the inside pavement and catch a high-speed handbrake slide with real nitrous.');
networkCheck($exitBoost && $driver->arrived && abs($q['x']-($edge-25.))<5.,
	'The CPU spends recharged nitrous after the bend and parks at the destination.');
$highway->close();

$plan="A rolling-prairie -> B,C\nB limestone -> E,F\nC coast -> F,G\nE mountain\nF river-valley -> H\nG canyon\nH rolling-prairie";
$chain='';
for($i=0;$i<200;$i++) $chain.="Map$i coast".($i<199?' -> Map'.($i+1):'')."\n";
networkCheck(count((new JourneyNetwork($chain))->nodes)===200,'Long networks retain shared references without expanding possible itineraries.');
foreach(["A coast -> F","A coast -> B\nB mountain -> A","A coast -> B\nB coast\nC canyon"] as $bad) {
	try { new JourneyNetwork($bad); throw new RuntimeException('Invalid topology accepted'); } catch(InvalidArgumentException) {}
}
$duplicate=new JourneyNetwork("A coast -> B,B\nB mountain");
networkCheck($duplicate->nodes['A']['exits']===['B'] && count($duplicate->recipe('A',16384)['join']['destinations'])===1,
	'Repeating one edge in an older plan is one road from one origin.');
$twins=new JourneyNetwork("A coast -> B,C\nB mountain\nC mountain");
[$b,$c]=$twins->recipe('A',16384)['join']['destinations'];
networkCheck($b['seed']!==$c['seed'],'Distinct stage IDs with the same preset still produce separate landscapes.');
// A literal seed belongs to the square whether it is the departure, either fork, or a shared destination.
$literal='ridge, "west" -> 雪';
$quoted=json_encode($literal,JSON_THROW_ON_ERROR);
$seeded=new JourneyNetwork("A canyon seed=\"0\" -> B,C\nB coast -> F\nC limestone seed=\"coast C\" -> F\nF mountain seed=$quoted");
$start=$seeded->recipe('A',16384);
networkCheck($start['seed']==='0' && $start['join']['destinations'][0]['seed']===Session::preset('coast')['seed'].'/B'
	&& $start['join']['destinations'][1]['seed']==='coast C','Named squares accept exact overrides and retain legacy automatic seeds.');
$leaf=$seeded->recipe('F',16384);
networkCheck($leaf['seed']===$literal,'Quoted network text preserves spaces, punctuation and Unicode.');
$reference=new \TerrainPhonics\Recipe($leaf);
foreach(['B','C'] as $arm) {
	$r=$seeded->recipe($arm,16384);
	$field=new JoinedTerrain($r);
	$child=$r['join']['destinations'][0];
	[,[$cx,$cz]]=JoinedTerrain::origins(16384,1);
	$height=$field->height($cx+231.,$cz-177.)-$r['waterLevel']+$child['waterLevel'];
	networkCheck($child['seed']===$literal && abs($height-$reference->height(231.,-177.))<1.e-6,
		'Each approach samples the same literal-seeded terrain as the destination square.');
}
$auto=JourneyRoad::recipe('coast',['canyon','coast'],16384);
networkCheck(JourneyRoad::recipe('coast',['canyon','coast'],16384,['',null,''])===$auto,'Empty overrides keep the simple recipe byte-for-byte identical.');
$custom=JourneyRoad::recipe('coast',['canyon','coast'],16384,['0',$literal,'coast C']);
networkCheck($custom['seed']==='0' && array_column($custom['join']['destinations'],'seed')===[$literal,'coast C'],
	'Simple journeys keep a separate literal seed for each slot, even for repeated presets.');
foreach([str_repeat('é',129),"a\nb"] as $invalid) {
	try { new JourneyNetwork('A coast seed='.json_encode($invalid)." -> B\nB canyon"); }
	catch(InvalidArgumentException) { continue; }
	throw new RuntimeException('Invalid terrain seed accepted.');
}
$savedStage=new Session($seeded->recipe('B',16384));
$document=json_decode($savedStage->save(),true,flags:JSON_THROW_ON_ERROR);
$document['journeyNetwork']=['plan'=>$seeded->plan,'square'=>'B'];
$savedStage->load(json_encode($document,JSON_THROW_ON_ERROR));
networkCheck($savedStage->journeyPlan()===$seeded->plan && $savedStage->journeyNodes()['F']['seed']===$literal,
	'Reloading on one branch preserves the quoted seed for the shared destination.');
$document['landscape']['recipe']['join']['destinations'][0]['seed']='mismatched preview';
try {
	$savedStage->load(json_encode($document,JSON_THROW_ON_ERROR));
	throw new RuntimeException('Accepted a saved destination that disagrees with its explicit seed.');
} catch(InvalidArgumentException $error) {
	networkCheck(str_contains($error->getMessage(),'stage F'),'Reject the disagreement for the affected stage.');
}
$savedStage->close();
$s=new Session;
$original=$s->landscape;
$forkBatches=[];
$s->prepareJourneyFork=static function(array $recipes) use(&$forkBatches,$s): Generator {
	$forkBatches[]=[array_column($recipes,'preset'),$s->mode];
	yield;
};
$atlas=new JourneyAtlas;
$roads=null;
$report=static function(int $id,string $json) use (&$roads): void {
	$packet=json_decode($json,true,flags:JSON_THROW_ON_ERROR);
	if(isset($packet['error'])) throw new RuntimeException($packet['error']);
	if(isset($packet['roads'])) $roads=$packet['roads'];
};
$atlas->request(['id'=>1,'span'=>16384,'plan'=>$plan,'stage'=>'A','survey'=>true],$s,$report);
$atlas->request(['id'=>2],$s,$report);
$atlas->step($s,$report,true);
networkCheck($roads===null && !$atlas->needsChart,'Closing an unbuilt preview cancels its road survey.');
$atlas->request(['id'=>3,'span'=>16384,'plan'=>$plan,'stage'=>'A','survey'=>true],$s,$report);
while($roads===null) $atlas->step($s,$report,true);
networkCheck(count($roads)>=3 && count($roads[0][1])===6 && $s->landscape===$original && $s->mode==='fly',
	'The preview produces road curves and leaves the playing landscape undisturbed.');
$s->input(['actions'=>[['type'=>'journey-build','network'=>$plan]]],0.,1.,0.);
networkCheck($s->preparingRoad() && $s->mode==='fly','Previewing A does not skip building the rest of the network.');
$stages=[];
while($s->preparingRoad()) {
	if($progress=$s->status()['journeyBuildProgress']) {
		networkCheck($progress['total']===7 && $s->mode==='fly','Driving waits for all seven stages.');
		$stages[$progress['stage']]=$progress['done'];
	}
	$s->input([],0.,1.,2.);
}
networkCheck($s->mode==='car' && $stages['A']===0 && max($stages)>=5,'The progress count advances before boarding.');
networkCheck($forkBatches===[[['limestone','coast'],'fly']], 'Build prepares both next-stage windows before boarding.');
$planner=$s->highways(new JourneyNetwork($plan),16384);
foreach($planner->network->nodes as $id=>$_) networkCheck(!empty($planner->completedRoads($id)),"Roads for $id are ready at departure.");
$window=new \TerrainPhonics\Landscape($planner->recipe('B'));
foreach($planner->build($window,'B',static function() { throw new RuntimeException('A prepared stage started a new survey.'); },
	'A',$s->landscape) as $_) {}
networkCheck($window->roadRecords()===$planner->completedRoads('B'),'Driving restores the exact prepared splines.');
$window->close();
networkCheck($s->landscape->recipe()['join']['span']===16384,'A new network defaults to 16,384 meters per square.');
$initial=$s->save();

// Read the route sign on each actual branch as it leaves the connector, even if
// the off-center fork has not yet carried the car across the map's central axis.
[$fx,$fz]=JourneyRoad::entrances($s->landscape)['junction'];
$roads=$s->landscape->roads();
$branches=array_values(array_filter($roads,static fn($r)=>$r['points'][0][0]===$fx && $r['points'][0][2]===$fz));
usort($branches,static fn($a,$b)=>$a['points'][1][2]<=>$b['points'][1][2]);
networkCheck(count($branches)===2,'Two paved exits at the network fork.');
foreach($branches as $i=>$road) {
	while(end($road['points'])[0]<-JourneyRoad::FORK+50.) {
		$end=end($road['points']);
		$next=array_values(array_filter($roads,static fn($r)=>$r['points'][0]===$end));
		networkCheck(count($next)===1,'The branch continues to its destination.');
		$road=$next[0];
	}
	foreach($road['_road']['samples'] as [$x,,$z,$tx,$tz]) if($x>=-JourneyRoad::FORK+50.) break;
	$site=$s->car->checkedSite($s->landscape,$s->water->heightRange()[1],$x,$z,atan2($tx,$tz),[]);
	networkCheck($site!==null,'Dry road at the branch sign.');
	$s->car->spawn($site,$s->landscape,$s->water->level());
	networkCheck($s->status()['journeyBranch']===($i===0 ? 'B' : 'C'),'The network sign identifies the selected arm.');
}


/** Start on the actual incoming pavement with the car moving and cross the streaming handoff. */
function onward(Session $s,int $branch,string $target): void {
	$before=$s->landscape->recipe();
	$approachX=$before['worldSize']/2-1000.;
	$network=new JourneyNetwork($s->journeyPlan());
	$shift=$network->translation($s->status()['journeySquare'],$target,$before);
	$site=null;
	foreach($s->landscape->roads() as $road) foreach($road['_road']['samples'] as [$x,,$z,$tx,$tz]) {
		if(abs($x-$approachX)>7. || count($before['join']['destinations'])>1 && ($z>0)!==(bool)$branch) continue;
		$site=$s->car->checkedSite($s->landscape,$s->water->heightRange()[1],$x,$z,atan2($tx,$tz),[]);
		if($site!==null) break 2;
	}
	networkCheck($site!==null,"Dry approach to $target.");
	$s->car->spawn($site,$s->landscape,$s->water->level());
	$s->input(['keys'=>['KeyW'=>true]],.01,1.);
	for($i=0;$i<12;$i++) $s->step(1/60);
	settleNetwork($s);
	$s->step(1/60);
	$old=$s->car->state();
	$h=$s->landscape->height($old['x'],$old['z']); $material=$s->landscape->material($old['x'],$old['z']);
	$s->input([],0.,1.,8.);
	$new=$s->car->state();
	if(!$network->nodes[$target]['exits']) {
		networkCheck($s->status()['journeyArrival']===$target && $s->status()['journeyBranch']===$target,'A direct road reports arrival at its final destination.');
		return;
	}
	networkCheck($s->status()['journeySquare']===$target && $s->mode==='car',"Entered shared node $target: ".$s->message);
	networkCheck(abs($new['speed']-$old['speed'])<1.e-8 && $new['speed']>.1,'Handoff preserves a moving car.');
	networkCheck(abs($new['x']-$old['x']-$shift[0])<1.e-6 && abs($new['z']-$old['z']-$shift[2])<1.e-6,'Continuous local position.');
	networkCheck(abs($s->landscape->height($new['x'],$new['z'])-$h-$shift[1])<.01 && $material==='road'
		&& $s->landscape->material($new['x'],$new['z'])==='road','Same pavement and tire-contact height after the rebase.');
}
$shared=$sharedPavement=null;
foreach([[0,'B',1],[1,'C',0]] as [$branch,$parent,$toF]) {
	$s->load($initial);
	networkCheck($s->preparing && $s->mode==='fly','Loading a journey prepares its exits before driving.');
	settleNetwork($s);
	networkCheck(end($forkBatches)===[['limestone','coast'],'fly'],'Restoring a journey warms the same exits as Build.');
	$s->input(['actions'=>['journey-fork']],0.,1.);
	onward($s,$branch,$parent);
	settleNetwork($s);
	networkCheck(end($forkBatches)===[['river-valley'],'car'],'After crossing, prepare the next fork and skip its terminal arm.');
	onward($s,$toF,'F');
	$r=$s->landscape->recipe();
	networkCheck($r['join']['span']===16384,'Streamed squares keep the selected map width.');
	if($shared!==null) networkCheck($shared===$r,'Both entries reach the same F landscape and onward destinations.');
	// Each origin streams its own approach. Compare the actual road where the two
	// approaches meet, in the coordinate system of their common destination.
	$approach=null;
	foreach($s->landscape->roadRecords() as $road) {
		$last=end($road['points']);
		if(abs($last[0]+JoinedTerrain::GAP/2)<1.e-6) $approach=$road['points'];
	}
	networkCheck(count($approach ?? [])>=8,'Carried the shared arrival pavement into F.');
	if($sharedPavement!==null) {
		networkCheck(count($sharedPavement)===count($approach),'Both origins reach the same road in F.');
		foreach($approach as $i=>$point) foreach($point as $axis=>$v)
			networkCheck(abs($v-$sharedPavement[$i][$axis])<.01,'The roads from B and C meet on the same pavement within one centimeter.');
	}
	$sharedPavement=$approach; $shared=$r; $file=$s->save(); $s->load($file); settleNetwork($s);
	networkCheck($s->status()['journeySquare']==='F' && $s->status()['journeyExits']===['H'] && !$s->status()['journeyHasFork'],
		'Save and load keep one onward road from the shared destination.');
	$s->input(['actions'=>['journey-drive']],0.,1.);
	onward($s,0,'H');
}
$s->close();

// Exercise the reported cold right fork. Drive to the edge faster than the survey can
// advance, then let the regular input clock finish it without a further driving tick.
$plan="A karst-bay -> B,C\nB autumn-folds -> E,F\nC yardang-desert -> F,G\nE tepui-highlands\nF chalk-headlands\nG salt-pans";
$s=new Session;
$sky=array_intersect_key($s->settings,\TerrainSandbox\JourneyClimate::SKY);
$weather=array_intersect_key($s->weather->controls(),\TerrainSandbox\JourneyClimate::WEATHER+['kind'=>true]);
$departure=['elevation'=>14.]+$sky+$weather;
$snow=['elevation'=>-4.]+\TerrainPhonics\Weather::PRESETS['snow']+$departure;
$climate=['initial'=>$departure,'stages'=>['C'=>[['at'=>20.,'state'=>$snow]]]];
$s->input(['actions'=>[['type'=>'journey-build','network'=>$plan,'direction'=>'westbound','climate'=>$climate]]],0.,1.);
settleNetwork($s);
networkCheck($s->settings['elevation']===14.,'Build and drive boards the car under the authored departure sky.');
networkCheck($s->status()['journeyDirection']==='westbound' && str_contains($s->message,'east edge'),
	'A westbound network boards at the east entrance.');
$land=$s->landscape;
for($i=0;$i<120;$i++) $s->step(1/60);
networkCheck($s->journeyClock->start === null && $s->runningClock()['time'] === 0., 'Waiting at the west entrance leaves the clock at zero.');
iterator_count($s->journeySigns->prepare($land,$s->journeyEndpoints()));
$startGate=current(array_filter($s->journeySigns->timingGates,static fn($g)=>$g['kind']==='start'));
networkCheck($startGate !== false, 'The west-edge Karst Bay road has a start banner even beyond the source square.');
[$x,,$z]=$startGate['position']; [$hx,$hz]=$startGate['heading'];
$site=$s->car->checkedSite($land,$s->water->level(),$x-.25*$hx,$z-.25*$hz,atan2($hx,$hz),[]);
$s->car->spawn($site,$land,$s->water->level());
$car=$s->car->state(); $car['speed']=30.;
$s->car->resume($car,[],$land,$s->water->level());
$beforeStart=$s->time;
$s->step(1/60);
$started=$s->journeyClock->start;
networkCheck($started > $beforeStart && $started < $s->time && $s->runningClock()['time'] === $s->time-$started,
	'The first timed frame includes only the part of the step beyond the start line.');
$half=$land->recipe()['worldSize']/2;
[$forkX,$forkZ]=JourneyRoad::entrances($land)['junction'];
$arm=$edge=null;
foreach($land->roads() as $road) {
	if($road['points'][0][0]===$forkX && $road['points'][0][2]===$forkZ && $road['points'][1][2]>$forkZ) {
		foreach($road['_road']['samples'] as [$x,,$z,$tx,$tz]) {
			if($x<$forkX+JourneyRoad::SPLIT_RUN+20.) continue;
			$arm=$s->car->checkedSite($land,$s->water->heightRange()[1],$x,$z,atan2($tx,$tz),[]);
			if($arm) break;
		}
	}
	foreach($road['_road']['samples'] as [$x,,$z,$tx,$tz]) {
		if(abs($x-($half-450.))>7. || $z<=0.) continue;
		$edge=$s->car->checkedSite($land,$s->water->heightRange()[1],$x,$z,atan2($tx,$tz),[]);
		if($edge) break;
	}
}
networkCheck($arm!==null && $edge!==null,'Two dry stations on the road into C.');
$staged = null;
$s->prepareJourneyArrival = static function(Landscape $candidate, $camera) use ($s, $land, &$staged): Generator {
	networkCheck($s->landscape === $land && $candidate !== $land, 'The old stage stays authoritative throughout preparation.');
	yield;
	$staged = $candidate;
};
$s->car->spawn($arm,$land,$s->water->level());
$s->input(['keys'=>['KeyW'=>true]],.01,1.);
$s->step(1/60);
networkCheck($s->status()['journeySurveying']==='C','The right fork starts the C survey at the split.');
$s->car->spawn($edge,$land,$s->water->level());
$s->step(1/60);
$held=$s->car->state();
networkCheck($s->status()['journeyWaiting'] && $held['speed']>0.,'A late window holds a moving car on the highway.');
for($i=0;$i<90;$i++) $s->step(1/60);
networkCheck($s->car->state()===$held,'The car cannot roll into the void while the next window loads.');
$shift=(new JourneyNetwork($plan))->translation('A','C',$land->recipe());
networkCheck(JourneyDriver::board($land,$held,0)?->exit===1,'Beyond the fork the CPU follows the arm the car is already on.');
$s->input(['actions'=>['journey-cpu']],0.,1.,0.);
settleNetwork($s);
$after=$s->car->state();
networkCheck($s->landscape === $staged, 'The completed arrival candidate becomes the active stage.');
networkCheck($s->journeyClock->start === $started, 'The next landscape keeps the start-line timestamp.');
networkCheck($s->journeyArrivals()['C']==='A' && $s->settings['elevation']===-4.
	&& $s->weather->controls()['kind']==='snow','The right fork keeps its authored sky and snow across the handoff.');
$editor = clone $s->roadEditor;
$expected = $editor->packet($s);
$encoded = json_decode($s->roadEditor->encodedPacket($s), true, flags: JSON_THROW_ON_ERROR);
networkCheck(json_decode(json_encode($expected, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR) === $encoded,
	'The prepared road catalog exposes the same signed IDs, control points and headers.');
$layout = $s->journeySigns;
$version = $layout->version;
networkCheck($layout->sites && $layout->timingGates, 'Destination signs and timing gates exist on the entry tick.');
for($i=0; $i<4; $i++) $layout->update($staged, $s->journeyEndpoints());
networkCheck($version === $layout->version, 'Rendering and catch-up ticks reuse the prepared layout.');

$mapEditor = new TerrainSandbox\RoadEditor;
$starts = []; $counts = []; $mapSerial = 0;
$records = $staged->roadRecords();
$mapEditor->prepareMap = static function($serial, $id, $start, $json) use (&$starts, &$counts, &$mapSerial, $records) {
	if($id === -1) { $mapSerial=$serial; return; }
	networkCheck($mapSerial === $serial, 'Every geometry batch belongs to the same candidate.');
	if($start === -1) { $counts[$id]=(int)$json; return; }
	$starts[$id][] = $start;
	$chunk = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
	$first = max(0, $start-1);
	$size = min($counts[$id], $start+66)-$first;
	$expected = ['points'=>array_slice($records[$id]['points'], $first, $size)];
	if(isset($records[$id]['handles'])) $expected['handles']=array_slice($records[$id]['handles'], $first, $size);
	networkCheck($chunk == $expected, 'Every batch includes the neighboring tangent knots, in road order.');
};
foreach($mapEditor->prepareCatalog($staged) as $_) {}
$header = json_decode($mapEditor->encodedPacket($s), true, flags: JSON_THROW_ON_ERROR);
networkCheck(!isset($header['roads']) && $header['mapSerial'] === $mapSerial && array_keys($counts) === array_keys($records),
	'The crossing publishes just the handle for the exact catalog already received by the browser.');
foreach($records as $id=>$record) {
	$chunks = [];
	for($i=0; $i<count($record['points'])-1; $i+=64) $chunks[]=$i;
	networkCheck(($starts[$id] ?? []) === $chunks, 'The map includes every cubic span once.');
}
$other = new Landscape($staged->recipe());
foreach($mapEditor->prepareCatalog($other) as $_) {}
$mapEditor->reset();
$header = json_decode($mapEditor->encodedPacket($s), true, flags: JSON_THROW_ON_ERROR);
networkCheck(!isset($header['mapSerial']) && array_column($header['roads'],'id') === array_keys($records) && !isset($header['roads'][0]['road']['shoulder']),
	'An unrelated candidate cannot replace the current stage map.');
$other->close();
$s->prepareJourneyArrival = null;
networkCheck($s->atmosphere->reverseNorth && $s->weather->reverseNorth, 'The moving handoff into C keeps the same geographic bearing.');
networkCheck($s->status()['journeySquare']==='C' && $s->status()['journeyExits']===['F','G']
	&& !$s->status()['journeyWaiting'] && $after['speed']===$held['speed']
	&& abs($after['x']-$held['x']-$shift[0])<1.e-6 && $s->landscape->material($after['x'],$after['z'])==='road',
	'The input clock resumes C on the same pavement with both onward destinations.');
networkCheck($s->watchingJourney() && in_array($s->status()['journeyDriver']['destination'],['F','G'],true),
	'The CPU takes the next fork decision on the new stage without resetting the moving car.');
$s->input(['actions'=>['journey-take-wheel']],0.,1.);
networkCheck(!$s->watchingJourney() && $s->mode==='car' && $s->car->state()===$after,'Taking control preserves the live car and speed.');
$mid=$s->save();
foreach([['B','journey-fork'],['G','journey-cpu'],['C','journey-drive']] as [$stage,$action]) {
	$s->input(['actions'=>[['type'=>$action,'stage'=>$stage,'generation'=>$s->generation]]],0.,1.);
	settleNetwork($s);
	$car=$s->car->state();
	[$x,$z]=JourneyRoad::entrances($s->landscape,true)[$action==='journey-fork'?'fork':'west'];
	networkCheck($s->mode==='car' && $s->journeySquare()===$stage && hypot($car['x']-$x,$car['z']-$z)<3.,
		"The selected stage $stage supplies the requested entrance.");
	$s->step(1/60);
	if($stage==='G') {
		networkCheck($s->watchingJourney() && $s->status()['journeyDriver']['destination']==='G','Watch boards the inspected terminal stage.');
		$s->input(['actions'=>['journey-take-wheel']],0.,1.);
		$east=$s->landscape->recipe()['worldSize']/2;
		iterator_count($s->journeySigns->prepare($s->landscape,$s->journeyEndpoints()));
		$gate=current(array_filter($s->journeySigns->timingGates,static fn($g)=>$g['kind']==='finish'));
		[$gx,,$gz]=$gate['position']; [$hx,$hz]=$gate['heading'];
		[$x,$z]=[$gx-20*$hx,$gz-20*$hz];
		$site=$s->car->checkedSite($s->landscape,$s->water->level(),$x,$z,atan2($hx,$hz),[]);
		networkCheck($site!==null,'The terminal highway has a dry final approach.');
		$s->car->spawn($site,$s->landscape,$s->water->level());
		$s->input(['actions'=>['journey-cpu'],'keys'=>['KeyW'=>true,'ShiftLeft'=>true]],0.,1.);
		for($i=0;$i<1200 && !$s->weather->finale();$i++) $s->step(1/60);
		$event=$s->weather->finale();
		networkCheck($event && $event[1]>$east && !$s->watchingJourney() && $s->status()['journeyBraking'],
			'Crossing the terminal banner hands CPU control to the finish brake and launches beyond the world edge.');
		$firstYaw=$s->view(1.)[0]->yaw;
		$s->input(['pad'=>[0,0,1,0,0,1,0],'keys'=>['KeyW'=>true]],0.,1.);
		for($j=0;$j<55;$j++) $s->step(1/60);
		$angle=$s->view(1.)[0]->yaw-$firstYaw;
		networkCheck($s->status()['journeyBraking'] && abs(atan2(sin($angle),cos($angle)))>.6,'The right stick can look around during the finish brake.');
		$s->input(['pad'=>[0,0,0,0,0,0,0],'keys'=>['KeyW'=>true,'ShiftLeft'=>true]],0.,1.);
		while($s->time+1/60 < $event[0]+2.) $s->step(1/60);
		$parked=$s->car->state();
		networkCheck(abs($parked['speed'])<.05 && $parked['braking'] && $s->landscape->material($parked['x'],$parked['z'])==='road',
			'The car is stopped on the bulb even with acceleration and boost held.');
		while($s->time+1/60 < $event[0]+4.) $s->step(1/60);
		$held=$s->car->state();
		networkCheck($s->status()['journeyBraking'] && $held['speed']===0. && $held['x']===$parked['x'] && $held['z']===$parked['z'],
			'Held throttle and boost leave the stopped car on its original spot for the full four-second hold.');
		networkCheck($s->view(1.)[0]->pitch > $s->camera->pitch + .02,
			'The finish camera still frames the fireworks just before driving controls return.');
		$s->step(1/60);
		networkCheck(!$s->status()['journeyBraking'],'The Lab finish lock releases at four seconds.');
		$s->input(['keys'=>[]],0.,1.);
		for($j=0;$j<100;$j++) $s->step(1/60);
		networkCheck($s->view(1.)[0]->pitch > $s->camera->pitch + .02,'The parked Lab driver can keep watching the show.');
		$s->input(['keys'=>['KeyW'=>true,'ShiftLeft'=>true]],0.,1.);
		for($j=0;$j<40;$j++) $s->step(1/60);
		networkCheck($s->car->state()['speed']>1. && abs($s->view(1.)[0]->pitch-$s->camera->pitch)<1e-6,
			'The held throttle accelerates again and the fireworks camera eases back to the chase pitch.');
		networkCheck($s->landscape->material($east-1.,$gz)==='road','The unobstructed terminal pavement reaches the world boundary.');
		// A fast finish in a menu journey uses the same braking distance and stays parked for the show.
		$s->parkForJourneyShow=true;
		$s->journeyClock=null;
		$s->car->spawn($site,$s->landscape,$s->water->level());
		$car=$s->car->state();
		$car['speed']=240*.44704;
		$s->car->resume($car,[],$s->landscape,$s->water->level());
		$s->input(['keys'=>['KeyW'=>true,'KeyD'=>true,'ShiftLeft'=>true]],0.,1.);
		for($i=0;$i<30 && !$s->status()['journeyBraking'];$i++) $s->step(1/60);
		$high=$s->weather->finale();
		networkCheck($high[0]>$event[0],'A second drive triggers its own finish display.');
		while($s->time<$high[0]+1.9) $s->step(1/60);
		$stopped=$s->car->state();
		networkCheck(abs($stopped['speed'])<.1 && $s->landscape->material($stopped['x'],$stopped['z'])==='road'
			&& $stopped['x']>$gx && $stopped['x']<$east-3.,'A top-speed arrival brakes on the paved turnaround.');
		// Leave the car parked while the right stick turns the view away and back.
		$s->input(['pad'=>[0,0,0,1,0,0,0],'keys'=>[]],0.,1.);
		for($j=0;$j<90;$j++) $s->step(1/60);
		$away=$s->weather->finale();
		for($j=0;$j<30;$j++) $s->step(1/60);
		$later=$s->weather->finale();
		networkCheck($later[6]>$away[6] && end($later[7])===end($away[7]),'Looking inland leaves airborne shells in place and skips launches outside the view.');
		$s->input(['pad'=>[0,0,0,-1,0,0,0],'keys'=>[]],0.,1.);
		$seen=$later[6]; $fresh=[];
		for($j=0;$j<120;$j++) {
			$s->step(1/60);
			$show=$s->weather->finale();
			if($show[6]===$seen) continue;
			$car=$s->car->state();
			foreach($show[7] as $site) if($site[0]>$seen) {
				[,$x,,$z]=$site;
				networkCheck(max(abs($x),abs($z))>$east && abs(hypot($x-$car['x'],$z-$car['z'])-950.)<.01,
					'Each fresh shell starts on the ring around the moving car, beyond the driving boundary.');
				$fresh[]=$site;
			}
			$seen=$show[6];
		}
		networkCheck(count($fresh)>=3,'Returning to the visible arc resumes the volley.');
		networkCheck(max(array_column($fresh,3))-min(array_column($fresh,3))>90.,'Launches spread across the visible arc.');
		$s->input(['keys'=>['KeyW'=>true,'ShiftLeft'=>true],'pad'=>[]],0.,1.);
		while($s->time < $high[0]+12.) $s->step(1/60);
		networkCheck($s->watchingJourneyFireworks() && $s->car->state()['speed']===0. && $s->view(1.)[0]->pitch > $s->camera->pitch + .02,
			'The menu journey keeps the car parked and the fireworks in frame past the results, even with the throttle held.');
		$eye=$s->view(1.)[0];
		$shells=$s->weather->finaleShells($s->time);
		networkCheck(count($shells)>=3,'The parked driver sees a volley overhead.');
		foreach($shells as [$seed,,$site]) {
			[$x,$y,$z,$rise]=$site;
			$height=$rise*TerrainPhonics\Fireworks::shell($seed)['height'];
			[$dx,$dz]=TerrainPhonics\Fireworks::journeyDrift($seed,$height);
			$elevation=atan2($y+$height-$eye->position[1],hypot($x+$dx-$eye->position[0],$z+$dz-$eye->position[2]));
			networkCheck($elevation>deg2rad(20.),'Even an inclined shell bursts high above the horizon.');
		}
		// An oblique crossing can put the original display site far to the right of the final chase heading.
		[, $right]=$eye->basis();
		$s->weather->startFinale($high[0],$eye->position[0]+950.*$right[0],$eye->position[1],
			$eye->position[2]+950.*$right[2],500.,true);
		networkCheck(abs($s->view(1.)[0]->yaw-$s->carView(1.)[0]->yaw)<1e-6,
			'The fireworks lift the view without turning it away from the road.');
		$s->parkForJourneyShow=false;

		$s->load($s->save());
		networkCheck($s->atmosphere->reverseNorth, 'Reopening a terminal stage keeps its geographic sky.');
		networkCheck($s->journeySquare()==='G','A terminal map can be saved and reopened.');
	}
}
foreach(['F','G'] as $branch=>$leaf) {
	$s->load($mid); $s->input(['actions'=>['journey-fork']],0.,1.); onward($s,$branch,$leaf);
}
// The inspector lists the real gates in the selected stage, even before the player boards it.
$stops=null;
$readStops=static function($id,$json) use(&$stops) {
	$packet=json_decode($json,true,flags:JSON_THROW_ON_ERROR);
	if(isset($packet['error'])) throw new RuntimeException($packet['error']);
	$stops=$packet['checkpoints'] ?? $stops;
};
$atlas->request(['id'=>7,'span'=>16384,'plan'=>$plan,'stage'=>'G','survey'=>true],$s,$readStops);
for($i=0;$i<20000 && $stops===null;$i++) $atlas->step($s,$readStops,true);
networkCheck(is_array($stops),'The inspector receives the stored checkpoint list.');
$finish=current(array_filter($stops,static fn($item)=>$item[1]===0 && $item[2]===4));
networkCheck((bool)$finish,'A terminal stage offers its finish to the inspector.');
$s->input(['actions'=>[['type'=>'journey-checkpoint','stage'=>'G','generation'=>$s->generation,'checkpoint'=>$finish[0]]]],0.,1.);
settleNetwork($s);
iterator_count($s->journeySigns->prepare($s->landscape,$s->journeyEndpoints()));
networkCheck($s->journeySquare()==='G' && $s->mode==='car' && $s->journeyClock===null,'A checkpoint jump boards the inspected stage without crossing its gate.');
foreach($stops as [$key,$square,$order]) {
	$pose=$s->journeySigns->approach($key);
	networkCheck($pose!==null,'The remote list and boarded road use identical gate locations.');
	$action=['type'=>'journey-checkpoint','stage'=>'G','generation'=>$s->generation,'revision'=>$s->landscape->revision(),'checkpoint'=>$key];
	$s->input(['actions'=>[$action]],0.,1.);
	$car=$s->car->state();
	networkCheck(hypot($car['x']-$pose[0],$car['z']-$pose[1])<.01 && cos($car['yaw']-$pose[2])>.999
		&& $s->landscape->material($car['x'],$car['z'])==='road','Every listed checkpoint boards the forward approach on the pavement.');
}
$s->input(['actions'=>[['checkpoint'=>$stops[0][0],'revision'=>-1]+$action]],0.,1.);
networkCheck($s->car->state()===$car,'A stale inspector selection cannot move the car.');
// Restart the actual run from a remote stage through the pause menu, including when the CPU has the wheel.
$s->input(['actions'=>['journey-cpu']],0.,1.);
networkCheck($s->watchingJourney(),'The CPU drives before the restart.');
$s->weather->startFinale($s->time,100.,100.,100.,80.,true);
$menu=new TerrainSandbox\SandboxMenu(static fn()=>100,static fn()=>true,static fn()=>'Unavailable');
$menu->open($s);
networkCheck(array_keys($menu->menu->rows())[1]==='journey-restart','Restart Journey appears directly below Resume.');
$s->input(['actions'=>[['type'=>'weather','wet'=>25,'cover'=>12]]],0.,1.);
$s->weather->soak(.9,$s->time);
$s->weather->cover(.7,$s->time);
$menu->menu->select('journey-restart');
$menu->menu->activate();
$menu->finish($s);
$s->input($menu->takePending(),0.,1.);
settleNetwork($s);
networkCheck($s->weather->ground($s->time) === [.25,.12], 'Returning from another stage restores the starting wetness and snow cover.');
[$x,$z]=JourneyRoad::entrances($s->landscape,true)['west'];
$car=$s->car->state();
networkCheck($s->journeySquare()==='A' && hypot($car['x']-$x,$car['z']-$z)<.01
	&& $s->watchingJourney() && !$s->paused,'Restart boards the same driver at the departure.');
$s->step(1/60);
networkCheck($s->journeyClock->start===null && !$s->journeyClock->passed && $s->journeyClock->split===null
	&& !$s->journeyArrivals() && !$s->weather->finale() && $s->settings['elevation']===14.,
	'Restarting clears the previous finish, branch history and splits, and restores the departure weather.');
$s->close();
echo "Shared F reached through B and C with continuous car motion and pavement.\n";
