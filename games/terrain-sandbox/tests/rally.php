<?php
declare(strict_types=1);
require_once dirname(__DIR__,3).'/packages/terrain-phonics/autoload.php';
require_once dirname(__DIR__).'/autoload.php';

use TerrainSandbox\{Course,OffroadRace,Race,RallyStage,Session};

function check(bool $ok, string $message): void
{
	if(!$ok) throw new RuntimeException($message);
}
function tile(int $col,int $row,string $preset): array
{
	return ['col'=>$col,'row'=>$row,'preset'=>$preset,'seed'=>'first-light','flip'=>false];
}
function generate(Session $game,array $layout,array $pins): void
{
	$game->input(['actions'=>[['type'=>'rally-build','layout'=>$layout,'pins'=>$pins]]],0.,1.6);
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
$game->input(['actions'=>['rally-watch']],0.,1.6);
for($i=0;$i<14000 && $game->race->state!=='finished';$i++) $game->step(1./60.);
check($game->race->state==='finished','The driver did not cross the prairie finish.');
$game->input(['actions'=>['rally-drive']],0.,1.6);
check(!$run->driving && $game->race->state==='idle','Drive from start must return control and reset timing.');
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
generate($game,$layout,[[-.32,0],[0,-1]]);
check($game->offroad===$run && $game->status()['offroadError']!==null,'An invalid point replaced the playable stage.');
$game->input(['actions'=>[['type'=>'rally-build','layout'=>$layout,'pins'=>$pins],'offroad-cancel']],0.,1.6);
check($game->offroad===$run && !$game->findingCircuit(),'Cancelling generation replaced the playable stage.');
echo "Single-tile CPU finish, three-tile rally pavement, splits, restore and cancellation passed.\n";
