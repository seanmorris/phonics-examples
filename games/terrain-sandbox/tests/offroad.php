<?php
declare(strict_types=1);
require_once dirname(__DIR__,3).'/packages/terrain-phonics/autoload.php';
require_once dirname(__DIR__).'/autoload.php';

use TerrainPhonics\{Recipe,TerrainGrid};
use TerrainSandbox\{OffroadRace,OffroadRun,Race,Session};

function check(bool $ok,string $why): void { if(!$ok) throw new RuntimeException($why); }
function tile(int $col,int $row,string $preset='rolling-prairie'): array {
	return ['col'=>$col,'row'=>$row,'preset'=>$preset,'seed'=>'first-light','flip'=>false];
}
function course(array $tiles,bool $loop): array {
	$builder=new OffroadRace(['tiles'=>$tiles,'loop'=>$loop,'span'=>2048,'miles'=>1,'spacing'=>.25]);
	$job=$builder->build(); $slices=0;
	foreach($job as $_) $slices++;
	check($slices>1,'Planning must yield.');
	$run=new OffroadRun($builder,$job->getReturn());
	check(!$builder->land->roads(),'The course added pavement.');
	$visited=[];
	foreach($run->data['gates'] as $idx) $visited[$builder->cell(...$run->data['line'][$idx])]=true;
	check(count($visited)===count($tiles),'Missing a tile checkpoint.');
	return [$builder,$run];
}

// Constant height fields isolate the separable blend and the common sea-level datum.
$forms=[];
foreach([[0,0,100,10],[1,0,120,20],[0,1,80,0],[1,1,70,-20]] as [$x,$z,$h,$water]) {
	$forms[]=['col'=>$x,'row'=>$z,'recipe'=>['preset'=>'coast','heightScale'=>0,'detailAmplitude'=>0,
		'baseBias'=>$h/100,'waterLevel'=>$water]];
}
$grid=new TerrainGrid(['grid'=>['span'=>1024,'tiles'=>$forms]]);
$heights=[];
foreach(TerrainGrid::origins($grid->values()['grid']) as $i=>[$x,$z]) {
	$form=new Recipe(['worldSize'=>1024]+$forms[$i]['recipe']);
	$sample=$form->height(0.,0.)+10-$forms[$i]['recipe']['waterLevel'];
	check(abs($grid->height($x,$z)-$sample)<1e-6,'Tile center changed.');
	$heights[]=$form->height(-$x,-$z)+10-$forms[$i]['recipe']['waterLevel'];
}
check(abs($grid->height(0.,0.)-array_sum($heights)/4)<1e-6,'Four-way seam has a height discontinuity.');
check(abs($grid->height(.001,0)-$grid->height(-.001,0))<.01,'Corner seam has a step.');
$refused=false;
try {new OffroadRace(['tiles'=>[tile(0,0),tile(1,1)]]);} catch(InvalidArgumentException){$refused=true;}
check($refused,'Diagonal contact cannot carry a route.');
[$builder,$run]=course([tile(0,0),tile(1,0),tile(1,1,'heather-moor')],false);
check(!$run->occupied(-1024.,1024.),'The empty square in an L shape is off course.');
check($run->course->finish()!==null,'An open race needs a distinct finish.');
$race=new Race; $gate=$run->course->start();
$smoke=$run->beacons($race,$builder->land,0.);
check(count($smoke)===2 && hypot($smoke[0]['x']-$smoke[1]['x'],$smoke[0]['z']-$smoke[1]['z'])>$gate['width'],'Smoke must flank the opening.');
$dx=6*sin($gate['yaw']); $dz=6*cos($gate['yaw']); $y=$gate['y']+1;
$race->advance($run->course,[$gate['x']-$dx,$y,$gate['z']-$dz],[$gate['x']+$dx,$y,$gate['z']+$dz],0.,.1,'car',1);
check($race->state==='running','Cross the start to begin timing.');
check(count($run->beacons($race,$builder->land,.1))===4,'The old pair should linger as the new pair lights.');
check(count($run->beacons($race,$builder->land,100.))===2,'Old columns must expire.');
[$planner,$loop]=course([tile(0,0)],true);
check($loop->course->finish()===null && $loop->data['line'][0]===$loop->data['line'][array_key_last($loop->data['line'])],'Loop returns to its start.');
$pins=array_map(fn($i)=>$loop->data['line'][$i],$loop->data['gates']);
$pins[1][0]+=64;
$reroute=$planner->build($pins);
foreach($reroute as $_) {}
$edited=new OffroadRun($planner,$reroute->getReturn());
check($edited->data['line'][$edited->data['gates'][1]]===$pins[1],'A dragged gate must move on the checked route.');
$game=new Session;
$game->input(['actions'=>[['type'=>'offroad-open','plan'=>$loop->data],'offroad-watch']],0.,1.6);
check($game->offroad?->driving===true && $game->navigationTarget()['offroad'],'Watch CPU starts an off-road run with guidance.');
for($i=0;$i<18000 && $game->race->state!=='finished';$i++) $game->step(1/60);
check($game->race->state==='finished' && $game->navigationTarget()===null,'The driver must finish and retire guidance.');
$game->input(['actions'=>['offroad-drive']],0.,1.6);
check(!$game->offroad->driving && $game->race->state==='idle','Drive restarts at the line.');
$previous=$game->offroad;
$invalid=$loop->data;
$invalid['gates']=[0,999999];
$game->input(['actions'=>[['type'=>'offroad-open','plan'=>$invalid]]],0.,1.6);
check($game->offroad===$previous,'An invalid race file replaced the active race.');
$game->input(['actions'=>[['type'=>'offroad-build','layout'=>$loop->data['layout']],'offroad-cancel']],0.,1.6);
check(!$game->findingCircuit() && $game->offroad===$previous,'Cancelled planning changed the active race.');
$copy=new Session; $copy->load($game->save());
check($copy->offroad?->data==$loop->data,'Sandbox save failed to preserve the resolved race.');
echo "Off-road tile seams, generation, guidance, CPU finish and save roundtrip passed.\n";
