<?php
declare(strict_types=1);
require dirname(__DIR__).'/autoload.php';
require dirname(__DIR__,3).'/packages/terrain-phonics/autoload.php';
use TerrainPhonics\{JoinedTerrain,Recipe};
use TerrainSandbox\{JourneyClimate,JourneyFile,JourneyNetwork,JourneyRoad,Session};

function checkJourney(bool $condition,string $message): void {
	if(!$condition) throw new RuntimeException($message);
}
function readJourney(array $doc): array { return JourneyFile::read(json_encode($doc,JSON_THROW_ON_ERROR)); }
function rejectsJourney(array $doc): void {
	try { readJourney($doc); } catch(InvalidArgumentException) { return; }
	throw new RuntimeException('Accepted a malformed journey');
}
$header=['format'=>'terrain-journey','version'=>1,'span'=>16384];
$seed='shore "A", -> 雪';
$line='coast seed='.json_encode($seed,JSON_THROW_ON_ERROR);
$plan="A rolling-prairie -> B,C\nB $line -> F\nC $line flip-ns -> F\nF $line flip-ns";
$state=['kind'=>'rain'];
foreach(JourneyClimate::SKY + JourneyClimate::WEATHER as $key=>[$low,$high]) $state[$key]=(float)$low;
$state['sandColor']='#8b7259';
$weather=['initial'=>$state,'stages'=>['F'=>[['at'=>72.5,'state'=>array_replace($state,['kind'=>'snow','intensity'=>65.])]]]];
$doc=$header+['layout'=>'network','plan'=>$plan,'stage'=>'F','climate'=>$weather];
$draft=readJourney($doc);
checkJourney($draft['stage']==='F' && $draft['plan']===$plan && $draft['climate']===$weather,'Network editor selection, quoted seed and weather boundaries survive import.');
checkJourney($draft['direction']==='eastbound', 'Earlier drafts keep their west entrance.');
checkJourney(readJourney($doc+['direction'=>'westbound'])['direction']==='westbound', 'The whole network shares its bearing.');
rejectsJourney($doc+['direction'=>'backwards']);
$n=new JourneyNetwork($draft['plan']);
$window=$n->recipe('A',16384);
$ground=new JoinedTerrain($window);
$origins=JoinedTerrain::origins(16384,2);
$north=new Recipe($window['join']['destinations'][0]);
$south=new Recipe($window['join']['destinations'][1]);
foreach([[-2390,1870],[73,4160],[1234,-3700]] as [$x,$z]) {
	checkJourney($north->height($x,-$z)===$south->height($x,$z),'Opposite fork uses the identical reflected coast.');
	$a=$ground->height($origins[1][0]+$x,$origins[1][1]-$z);
	$b=$ground->height($origins[2][0]+$x,$origins[2][1]+$z);
	checkJourney($a===$b,'Both fork squares use the same sea datum across the mirrored coast.');
}
checkJourney($north->height(0,-7500)<$north->values()['waterLevel'] && $south->height(0,7500)<$south->values()['waterLevel']
	&& $south->height(0,-7500)>$south->values()['waterLevel'], 'Two arms put the sea on opposite outside edges.');
foreach(['B','C'] as $id) {
	$form=$n->recipe($id,16384)['join']['destinations'][0];
	$terminal=$n->recipe('F',16384);
	checkJourney($form['flipNorthSouth'] && $terminal['flipNorthSouth'] && $form['seed']===$terminal['seed'],'Rejoin orientation follows the destination through both approaches and handoff.');
}
$session=new Session($n->recipe('C',16384));
$world=json_decode($session->save(),true,flags:JSON_THROW_ON_ERROR);
$world['journeyNetwork']=['plan'=>$plan,'square'=>'C'];
$session->load(json_encode($world,JSON_THROW_ON_ERROR));
checkJourney($session->landscape->recipe()['flipNorthSouth'] && $session->journeyNodes()['F']['flipNorthSouth'],'The active world restores oriented departure and rejoin stages.');
unset($world['landscape']['recipe']['join']['destinations'][0]['flipNorthSouth']);
try {
	$session->load(json_encode($world,JSON_THROW_ON_ERROR));
	throw new RuntimeException('Accepted a mismatched orientation in a saved world');
} catch(InvalidArgumentException) {}
$session->close();
$session = new Session(JourneyRoad::recipe('coast',['rolling-prairie'],16384));
$world = json_decode($session->save(),true,flags:JSON_THROW_ON_ERROR);
$world['journeyDirection'] = 'westbound';
$session->load(json_encode($world,JSON_THROW_ON_ERROR));
foreach([6 => -1, 18 => 1] as $hour => $sign) {
	$session->input(['values'=>['solarMinute'=>$hour*60]],0.,1.);
	$sun=$session->atmosphere->uniforms()['sunDirection'];
	checkJourney(abs($sun[0]-$sign)<1e-6 && abs($session->atmosphere->solarHour()-$hour)<1e-6,
		'A westbound drive sees sunrise behind and sunset ahead at the authored solar hour.');
}
checkJourney(json_decode($session->save(),true)['journeyDirection']==='westbound', 'A built direct journey saves its bearing.');
unset($world['journeyDirection']);
$session->load(json_encode($world,JSON_THROW_ON_ERROR));
checkJourney(!$session->atmosphere->reverseNorth && !$session->weather->reverseNorth, 'Loading an older world restores eastbound sky and wind.');
$session->close();
foreach(['direct','divide'] as $layout) {
	$squares=[['preset'=>'coast','seed'=>'0','flipNorthSouth'=>true],['preset'=>'coast','seed'=>$seed]];
	if($layout==='divide') $squares[]=['preset'=>'canyon','seed'=>'','flipNorthSouth'=>true];
	$simple=readJourney($header+['layout'=>$layout,'squares'=>$squares]);
	$s=$simple['squares'];
	$r=JourneyRoad::recipe($s[0]['preset'],array_column(array_slice($s,1),'preset'),$simple['span'],array_column($s,'seed'),array_column($s,'flipNorthSouth'));
	checkJourney($r['flipNorthSouth'] && $r['seed']==='0' && !isset($r['join']['destinations'][0]['flipNorthSouth']) && $r['join']['destinations'][0]['seed']===$seed,'Simple journey preserves each explicit seed and orientation.');
	if($layout==='divide') checkJourney($r['join']['destinations'][1]['flipNorthSouth'],'Right fork orientation survives import.');
}
rejectsJourney(array_replace($doc,['version'=>2]));
rejectsJourney(array_replace($doc,['stage'=>'missing']));
rejectsJourney(array_replace($doc,['climate'=>['initial'=>$state,'stages'=>['unknown'=>[]]]]));
rejectsJourney(array_replace($doc,['plan'=>"A canyon -> B\nB coast -> A"]));
rejectsJourney($header+['layout'=>'direct','squares'=>[['preset'=>'coast'],['preset'=>'mountain','flipNorthSouth'=>'no']]]);
echo "Journey files, mirrored coasts, shared stages and weather passed.\n";
