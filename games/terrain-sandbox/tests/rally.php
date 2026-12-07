<?php
declare(strict_types=1);
require_once dirname(__DIR__,3).'/packages/terrain-phonics/autoload.php';
require_once dirname(__DIR__).'/autoload.php';

use TerrainPhonics\{Landscape,Recipe};
use TerrainSandbox\{Course,JourneySurvey,OffroadRace,Race,RallySeams,RallyStage,Session};

function check(bool $ok, string $message): void
{
	if(!$ok) throw new RuntimeException($message);
}
function tile(int $col,int $row,string $preset): array
{
	return ['col'=>$col,'row'=>$row,'preset'=>$preset,'seed'=>'first-light','flip'=>false];
}
function generate(Session $game,array $layout,array $pins,array $road=[]): void
{
	$game->input(['actions'=>[['type'=>'rally-build','layout'=>$layout,'pins'=>$pins,'road'=>$road]]],0.,1.6);
	for($i=0;$game->findingCircuit() && $i<50000;$i++) $game->advanceCircuit(4.);
	check(!$game->findingCircuit(),'The stage survey did not complete.');
}
function cross(Race $race,Course $course,array $gate,float $time): void
{
	$dx=5.*sin($gate['yaw']); $dz=5.*cos($gate['yaw']); $y=$gate['y']+1.;
	$race->advance($course,[$gate['x']-$dx,$y,$gate['z']-$dz],[$gate['x']+$dx,$y,$gate['z']+$dz],$time,.1,'car',1);
}

$layout=['span'=>2048,'spacing'=>.5,'loop'=>false,'tiles'=>[tile(0,0,'rolling-prairie')]];
$pins=[[-.32,0],[.32,0]];
$game=new Session;
generate($game,$layout,$pins);
$run=$game->offroad;
check($run?->rally===true,'Could not board the single-tile stage: '.$game->status()['message']);
check($game->mode==='car' && $game->race->state==='idle','The timer must wait for the start crossing.');
check(count($game->landscape->roads())===1 && count($run->data['gates'])===3,'Expected paved start, split and finish.');
$roadOpening=$game->gateShapes->kind('road')['size']['default'][1];
foreach($run->course->gates(false) as $gate)
	check(abs($run->course->measure($gate)['window']['top']-2.*$roadOpening)<1e-6,"The rally {$gate['role']} should have dry circuit clearance.");
$game->input(['actions'=>['rally-watch']],0.,1.6);
for($i=0;$i<14000 && $game->race->state!=='finished';$i++) $game->step(1./60.);
check($game->race->state==='finished','The driver did not cross the prairie finish.');
$game->input(['actions'=>['rally-drive']],0.,1.6);
check(!$run->driving && $game->race->state==='idle','Drive from start must return control and reset timing.');
// The straight prairie stage makes the exact nearest pavement and direction observable.
$course=$run->course; $finish=$course->finish();
$recoverBeside=function(float $x,float $expectedX) use ($game): void {
	$land=$game->landscape; $water=$game->water->level();
	$site=$game->car->checkedSite($land,$water,$x,28.,0.,[]);
	check($site!==null,'Expected a dry position off the prairie road.');
	$game->car->spawn($site,$land,$water);
	$pending=$game->race->nextGate($game->course)['id'];
	$game->input(['actions'=>['pad-rs']],0.,1.6);
	$pose=$game->car->state();
	check(abs($pose['x']-$expectedX)<.01 && abs($pose['z'])<.01,
		"Right-stick recovery put the car at {$pose['x']}, {$pose['z']} instead of $expectedX, 0.");
	check(abs($pose['yaw']-M_PI/2)<.001 && $pose['roadHold']===1.5,'Recovery must face downstage and apply the restart hold.');
	check($game->race->nextGate($game->course)['id']===$pending,'Recovery advanced the race.');
	$game->input(['actions'=>['pad-rs']],0.,1.6);
	check($game->car->state()===$pose,'Clicking the stick on pavement moved the car or charged a second recovery.');
};
$recoverBeside(-150.,-150.);
check($game->race->state==='idle','Recovery before a run started the timer.');
$game->input(['actions'=>['rally-drive'],'keys'=>['KeyW'=>true]],0.,1.6);
for($i=0;$i<600 && $game->race->state==='idle';$i++) $game->step(1./60.);
check($game->race->state==='running','Could not drive across the start.');
$game->input(['keys'=>[]],0.,1.6);
$split=$game->race->nextGate($course);
$recoverBeside(-220.,-220.);
$recoverBeside($split['x']+40.,$split['x']-10.);
cross($game->race,$course,$split,$game->time);
$run->driving=true;
$recoverBeside(245.,245.);
[$pedal,$steer]=$run->controls($game->car->state(),$game->race);
check($pedal>0. && abs($steer)<.05,'The exhibition driver should pursue the road ahead from its recovery position.');
$run->driving=false;
$recoverBeside($finish['x']+22.,$finish['x']-10.);
cross($game->race,$course,$finish,$game->time+2.);
$recoverBeside(300.,300.);
check($game->race->state==='finished','Recovery after the finish started another run.');
$layout['tiles'][]=tile(1,0,'canyon');
$layout['tiles'][]=tile(1,-1,'mountain');
$pins=[[-.32,0],[.85,.05],[1,-1.25]];
generate($game,$layout,$pins);
$run=$game->offroad;
check($run?->data['pins']===$pins,'Could not board the three-tile example: '.$game->status()['message']);
$roads=$game->landscape->roads();
check(count($roads)>1,'The long stage must exercise pavement chunk joins.');
for($i=1;$i<count($roads);$i++) {
	$prev=$roads[$i-1]['_road']['samples'];
	$tail=end($prev); $head=$roads[$i]['_road']['samples'][0];
	foreach([0,1,2,3,4] as $axis) check(abs($tail[$axis]-$head[$axis])<.0001,'Road or tangent discontinuity at a chunk boundary.');
}
$grid=new OffroadRace($layout); $visited=[];
foreach($run->data['line'] as $p) {
	$tile=$grid->cell(...$p);
	check($tile!==null,'Rally cuts through the unoccupied tile.');
	$visited[$tile]=true;
}
check(count($visited)===3 && $run->data['length']>5000.,'The example must cross all three tiles.');
check(count($run->data['gates'])>count($pins),'Timed splits must be independent of authoring pins.');
$points=(new RallyStage($grid))->points($pins);
foreach($points as [$x,$z]) {
	$nearest=INF;
	foreach($run->data['line'] as [$a,$b]) $nearest=min($nearest,hypot($a-$x,$b-$z));
	check($nearest<15.,'The road missed an authored point.');
}
$course=$run->course; $clock=new Race;
cross($clock,$course,$course->start(),0.);
cross($clock,$course,$course->finish(),1.);
check($clock->state==='running','Skipping splits must not finish the stage.');
foreach($run->data['gates'] as $i=>$n) {
	if(!$i) continue;
	$gate=$clock->nextGate($course);
	check(hypot($gate['x']-$run->data['line'][$n][0],$gate['z']-$run->data['line'][$n][1])<.01,'A split was placed off its station.');
	$carHeight=$game->landscape->height($gate['x'],$gate['z'])+1.-$gate['y'];
	$window=$course->measure($gate)['window'];
	check($carHeight>=$window['bottom'] && $carHeight<=$window['top'],'The car on the graded road misses the gate window.');
	cross($clock,$course,$gate,$i+1.);
}
check($clock->state==='finished','The last split must lead to a separate finish.');
$copy=new Session; $copy->load($game->save());
check($copy->offroad?->data==$run->data && $copy->course->export()==$course->export(),'Full save lost the stage or gate heights.');
check(count($copy->landscape->roads())===count($roads),'Full save lost graded pavement.');
// The same road at tenth-mile spacing would need more timed splits than a race can hold.
$dense=$layout;
$dense['spacing']=.1;
generate($copy,$dense,$pins);
$stage=$copy->offroad->data;
check($stage['layout']['spacing']===.1 && $stage['line']===$run->data['line'],'Changing split density must preserve the road and requested spacing.');
check(count($stage['gates'])===Course::MAX_CHECKPOINTS+2,'A dense rally should use all splits, plus the start and finish.');
$stations=[0.];
foreach(array_slice($stage['line'],1) as $i=>[$x,$z]) {
	[$a,$b]=$stage['line'][$i];
	$stations[]=$stations[$i]+hypot($x-$a,$z-$b);
}
$previous=0.;
$interval=$stage['length']/(count($stage['gates'])-1);
foreach(array_slice($stage['gates'],1) as $index) {
	check(abs($stations[$index]-$previous-$interval)<17.,'Dense rally splits must span the road evenly to the finish.');
	$previous=$stations[$index];
}
check(end($stage['gates'])===array_key_last($stage['line']),'The split limit truncated the route.');
// A single recipe must control every paved chunk, the fitted bends, and every timed gate.
$road=['width'=>26.,'shoulder'=>12.,'crown'=>.25,'turnRadius'=>25.,'gradePreference'=>8.];
generate($copy,$layout,$pins,$road);
$custom=$copy->offroad;
check($custom->data['road']==$road && $custom->data['line']!==$run->data['line'],'Expected a wider, rounded stage.');
$originalWidth=$run->course->start()['width'];
foreach($custom->course->gates(false) as $gate)
	check(abs($gate['width']-$originalWidth-8.)<.001,'A rally gate missed the new pavement width.');
$samples=[];
foreach($copy->landscape->roads() as $section) {
	foreach(['width','shoulder','crown'] as $key) check($section[$key]===$road[$key],"Road chunk ignored $key.");
	foreach($section['_road']['samples'] as [$x,,$z]) {
		if($samples && hypot($x-$samples[count($samples)-1][0],$z-$samples[count($samples)-1][1])<1e-6) continue;
		$samples[]=[$x,$z];
	}
}
for($n=2;$n<count($samples);$n++) {
	[$ax,$az]=$samples[$n-2]; [$bx,$bz]=$samples[$n-1]; [$cx,$cz]=$samples[$n];
	$cross=abs(($bx-$ax)*($cz-$bz)-($bz-$az)*($cx-$bx));
	check(hypot($bx-$ax,$bz-$az)*hypot($cx-$bx,$cz-$bz)*hypot($cx-$ax,$cz-$az)>=2.*25.*$cross,
		'A painted bend is tighter than the requested radius.');
}
foreach($points as [$x,$z]) {
	$nearest=INF;
	foreach($samples as [$sx,$sz]) $nearest=min($nearest,hypot($x-$sx,$z-$sz));
	check($nearest<.01,'Rounding moved an authored pin.');
}
$copy->load($copy->save());
check($copy->offroad->data==$custom->data && $copy->course->export()==$custom->course->export(),'Custom geometry changed on reload.');
$legacy=json_decode($game->save(),true);
unset($legacy['offroad']['road']);
foreach($legacy['course']['gates'] as &$oldGate) $oldGate['height']=$roadOpening;
unset($oldGate);
$copy->load(json_encode($legacy,JSON_THROW_ON_ERROR));
check($copy->offroad->data==$run->data && $copy->course->export()==$run->course->export(),'Old rally file lost its geometry.');
generate($copy,$layout,$pins,['gradePreference'=>100.]);
check($copy->offroad->data['line']!==$run->data['line'],'Grade preference did not influence the survey.');
$playable=$copy->offroad;
generate($copy,$layout,$pins,['width'=>-1.]);
check($playable===$copy->offroad && str_contains($copy->status()['offroadError'],'width'),'An invalid road replaced the stage.');
generate($copy,$layout,$pins,['turnRadius'=>9000.]);
check($playable===$copy->offroad && $copy->status()['offroadError']!==null,'An impossible turn radius replaced the stage.');
generate($game,$layout,[[-.32,0],[0,-1]]);
check($game->offroad===$run && $game->status()['offroadError']!==null,'An invalid point replaced the playable stage.');
$game->input(['actions'=>[['type'=>'rally-build','layout'=>$layout,'pins'=>$pins],'offroad-cancel']],0.,1.6);
check($game->offroad===$run && !$game->findingCircuit(),'Cancelling generation replaced the playable stage.');
// These neighboring tiles lose roughly 500 m at the seam. A forward-only survey used to
// leave the start 60 m underground and the border on a 226 m embankment.
$dunes=['span'=>2048,'spacing'=>.5,'loop'=>false,'tiles'=>[tile(0,0,'amber-dunes'),tile(1,0,'painted-badlands')]];
$grid=new OffroadRace($dunes);
$natural=$grid->land->fork();
$stage=new RallyStage($grid);
$pins=[[-.32,0],[1.32,0]];
$build=$stage->build($pins,['turnRadius'=>3.048]);
foreach($build as $_) {}
$route=$build->getReturn();
check(count($route['gates'])>2,'The desert pass must have timed splits.');
foreach([$route['line'][0],end($route['line'])] as [$x,$z])
	check(abs($grid->land->height($x,$z)-$natural->height($x,$z))<.5,'A rally gate was lifted or sunk away from the natural ground.');
$previous=null; $distance=$borderSamples=$approachSamples=0;
$benches=[]; $bedWidth=$route['road']['width']+2.*$route['road']['shoulder'];
foreach($grid->land->roads() as $road) foreach($road['_road']['samples'] as [$x,$y,$z]) {
	if($previous) $distance+=hypot($x-$previous[0],$z-$previous[1]);
	$previous=[$x,$z]; $error=abs($y-$natural->height($x,$z));
	if($distance<260.) {
		check($error<8.,'The starting grid or first dune is deeply excavated or raised.');
		$approachSamples++;
	}
	if(abs($x)<220.) {
		check($error<21.,'The pavement crosses the tile border on an artificial shelf.');
		$borderSamples++;
		// Compare different traverses, skipping neighboring stations on the same bend.
		if(!$benches || $distance-end($benches)[2]>8.) {
			foreach($benches as [$u,$v,$station]) {
				if($distance-$station>3.*$bedWidth)
					check(hypot($x-$u,$z-$v)>=$bedWidth,'Two switchbacks share a roadbed.');
			}
			$benches[]=[$x,$z,$distance];
		}
	}
}
check($approachSamples>30 && $borderSamples>100,'Expected measurements on the actual grid and border pavement.');
// Both tires and several feet of unpainted ground should remain level with the bed.
foreach($grid->land->roads() as $section) foreach($section['_road']['samples'] as $i=>[$x,$y,$z,$tx,$tz]) {
	if($i%6 || abs($x)>220.) continue;
	foreach([-1.,1.] as $side) {
		$offset=$side*($route['road']['width']/2.+2.5);
		check(abs($grid->land->height($x-$tz*$offset,$z+$tx*$offset)-$y)<2.,
			'A switchback shoulder intrudes on the neighboring terrace.');
	}
}
$natural->close();

// The large-tile blend is wider, but a road still cannot descend a 400 m step directly.
$dunes['span']=16384;
$large=new OffroadRace($dunes); $natural=$large->land->fork();
$build=(new RallyStage($large))->build($pins,['turnRadius'=>3.048]);
foreach($build as $_) {}
$peak=0.; $count=0;
foreach($large->land->roads() as $section) foreach($section['_road']['samples'] as [$x,$y,$z]) {
	if(abs($x)>1638.4) continue;
	$peak=max($peak,abs($y-$natural->height($x,$z))); $count++;
}
check($count>300 && $peak<48.,'The large-tile rally lost its pass across the border.');
$natural->close(); $large->land->close();

// A recommendation changes one datum only when accepted. Test both directions of
// the join and verify that the actual generated fields use the authored level.
foreach([2048,16384] as $span) foreach([false,true] as $north) {
	$tiles=[tile(0,0,'amber-dunes'),tile($north?0:1,$north?-1:0,'painted-badlands')];
	$segment=$north ? [[0.,0.],[0.,-1.]] : [[0.,0.],[1.,0.]];
	$survey=RallySeams::survey($tiles,$span,[$segment]); foreach($survey as $_) {}
	$edge=$survey->getReturn()['edges'][0];
	check($edge['crossed'] && $edge['warning'],'A large sea-relative terrain step needs a warning.');
	$recipe=(new Recipe(OffroadRace::tileRecipe($tiles[1],$span)))->values();
	$tiles[1]['waterLevel']=$recipe['waterLevel']+$edge['gap'];
	$survey=RallySeams::survey($tiles,$span,[$segment]); foreach($survey as $_) {}
	$matched=$survey->getReturn()['edges'][0];
	check(abs($matched['gap'])<.001 && !$matched['warning'],'Accepting the suggested level did not match the crossing.');
	$grid=new OffroadRace(['span'=>$span,'tiles'=>$tiles]);
	$forms=$grid->land->recipe()['grid']['tiles'];
	check($grid->layout['tiles']===$tiles && $forms[1]['recipe']['waterLevel']===$tiles[1]['waterLevel']
		&& $grid->land->recipe()['waterLevel']===$forms[0]['recipe']['waterLevel'],'The built mosaic lost its chosen tile level or common water.');
	$grid->land->close();
}

// The exit from the U is west of the start and the finish is east. A forward-only
// survey must cross the obstruction. Test both a cut through a ridge and fill over a trench.
foreach([85.,-85.] as $relief) {
	$land=new Landscape(['worldSize'=>2048,'spacing'=>2,'heightScale'=>0.,'detailAmplitude'=>0.,
		'waterLevel'=>-120.,'surround'=>'none']);
	$rim=[[-380.,-150.],[140.,-150.],[140.,150.],[-380.,150.]];
	for($i=1;$i<count($rim);$i++) {
		[$ax,$az]=$rim[$i-1]; [$bx,$bz]=$rim[$i];
		$land->queue(['type'=>'road','width'=>66.,'shoulder'=>20.,'crown'=>0.,
			'points'=>[[$ax,$relief,$az],[$bx,$relief,$bz]]]);
	}
	$land->commit();
	$start=[-120.,0.]; $finish=[520.,0.];
	$leg=(new JourneySurvey($land))->rallyLeg($start,$finish,[-1024.,-1024.,1024.,1024.],
		['turnRadius'=>3.048]+RallyStage::DEFAULT_ROAD);
	foreach($leg as $_) {}
	$path=$leg->getReturn();
	check($path[0]===$start && end($path)===$finish,'The terrain detour moved an authored endpoint.');
	check(min(array_column($path,0))<-400.,'The survey failed to double back through the open end of the U.');
	foreach($path as [$x,$z]) check(abs($land->height($x,$z))<1.,'The detour still crosses the ridge or trench.');
	$land->close();
}

echo "Single-tile CPU finish, three-tile rally pavement, splits, restore and cancellation passed.\n";
