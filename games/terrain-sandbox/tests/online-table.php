<?php
declare(strict_types=1);

require_once (getenv('PHONICS_TERRAIN_ROOT') ?: dirname(__DIR__,3).'/packages/terrain-phonics').'/autoload.php';
require_once dirname(__DIR__).'/autoload.php';

use TerrainSandbox\Car;
use TerrainSandbox\CircuitOnline;
use TerrainSandbox\CircuitTrial;
use TerrainSandbox\MenuLevels;
use TerrainSandbox\Session;

function check(bool $condition,string $message): void { if(!$condition) throw new RuntimeException($message); }

// Races an earlier build recorded on real circuits, with a tumble and recoveries, must replay as they ran: the same
// finish tick, and the same gate times and resting place. The flat course in online-circuit.php cannot show a change
// to the terrain, the gates or the car's balance; these do, whichever file the change is in. A failure here means
// the race physics changed: see CircuitTrial::REVISION and CircuitOnline::GYRO_BUILDS before recording new races.
$races = __DIR__.'/races';
$expected = json_decode(file_get_contents($races.'/expected.json'),true,16,JSON_THROW_ON_ERROR);
check(count($expected) >= 2 && count(glob($races.'/*.json.gz')) === count($expected),'Every recorded race has its expected result.');
$replays = new Session;
foreach($expected as $name => $want) {
	$race = json_decode(gzdecode(file_get_contents("$races/$name.json.gz")),true,64,JSON_THROW_ON_ERROR);
	check($race['spec']['simulator'] === $want['simulator'] && $race['spec']['laps'] === $want['laps'],"$name is the race that was recorded.");
	check(in_array($want['simulator'],CircuitOnline::accepted(),true),"This build accepts the build that recorded $name.");
	$trial = $replays->prepareTrial($race['spec']);
	$job = $trial->verify($race['run']);
	foreach($job as $_) {}
	$result = $job->getReturn();
	$car = $trial->car->state();
	check($result['ticks'] === $want['ticks'],"$name finishes on tick {$want['ticks']}, not {$result['ticks']}.");
	check($car['recoveries'] === $want['recoveries'],"$name recovers to the road as often as it did.");
	check(count($result['splits']) === count($want['splits']),"$name crosses every gate.");
	// Native and WebAssembly PHP agree to the millionth of a second here. The margin allows for a different libm.
	foreach($want['splits'] as $i => $time)
		check(abs($result['splits'][$i]['time']-$time) < 1e-4,"$name reaches gate $i at $time s, not {$result['splits'][$i]['time']}.");
	foreach(['x','y','z'] as $i => $axis)
		check(abs($car[$axis]-$want['rest'][$i]) < .01,"$name comes to rest where it did ($axis).");
}
$replays->close();

// The fingerprint covers what decides a race: gravity is the car's own constant, and the gate shapes and canyon
// bedding are hashed with the sources.
check(Session::DRIVING_GRAVITY === Car::GRAVITY,'Driving gravity is declared where online races fingerprint it.');
$source = file_get_contents(dirname(__DIR__).'/src/CircuitTrial.php');
foreach(['CanyonBeds','assets/gates/gates.json','REVISION'] as $input)
	check(str_contains($source,$input),"The race fingerprint takes in $input.");
check(CircuitOnline::accepted()[0] === CircuitTrial::simulator(),'A build accepts itself first.');

// A table may name a packaged circuit instead of sending one.
$circuits = dirname(__DIR__).'/assets/circuits';
$replies = []; $frames = [];
$session = new Session(['worldSize'=>512,'heightScale'=>0,'detailAmplitude'=>0,'waterLevel'=>-5]);
$session->course->place('start','road',0,0,-50,0);
$session->course->place('finish','road',0,0,60,0);
$online = new CircuitOnline($session,
	static function(int $id,string $json) use (&$replies): void { $replies[$id][] = json_decode($json,true,64,JSON_THROW_ON_ERROR); },
	static function(string $json) use (&$frames): void { $frames[] = json_decode($json,true,64,JSON_THROW_ON_ERROR); },$circuits);
$id = 0;
$ask = static function(string $type,array $data = []) use ($online,&$replies,&$id): array {
	$online->update(['id'=>++$id,'type'=>$type]+$data);
	return $replies[$id][0] ?? [];
};
$catalog = $ask('catalog')['value'];
$levels = MenuLevels::read(dirname($circuits))['circuits'];
check($catalog['simulator'] === CircuitTrial::simulator() && $catalog['accepts'] === CircuitOnline::accepted(),'The catalog names this build and the builds it accepts.');
check(array_column($catalog['circuits'],'id') === array_column($levels,'id') && count($levels) >= 5,'The catalog offers the front menu\'s circuits, enough for a best of five.');
check($catalog['circuits'][0]['name'] === ucwords(strtolower($levels[0]['name'])),'A circuit is offered by its name.');
foreach($levels as $level) {
	$identity = $ask('packaged-id',['circuit'=>$level['id'],'laps'=>0])['value'];
	$saved = MenuLevels::document($level['file'])['course']['gates'][0]['laps'];
	check($identity === ['source'=>hash_file('sha256',$level['file']),'laps'=>$saved],"{$level['id']} is identified by its file and its saved laps.");
	$built = $ask('packaged',['circuit'=>$level['id'],'laps'=>1])['value'];
	check($built['laps'] === 1 && $built['source'] === $identity['source'] && $built['spec']['laps'] === 1
		&& CircuitTrial::document($built['spec']) === $built['spec']['world'],"{$level['id']} can be raced online over a chosen number of laps.");
	check(!isset($built['spec']['world']['circuitWeatherSpread']),"{$level['id']} carries its lap weather already spread over the race.");
}
foreach(['../canyon','Canyon','','missing-circuit',7] as $bad)
	check(isset($ask('packaged-id',['circuit'=>$bad])['error']),'A circuit this build does not have is refused.');
check(isset($ask('packaged',['circuit'=>$levels[0]['id'],'laps'=>21])['error']),'A packaged race takes 1 to 20 laps.');
check($session->trial === null && $session->course->count() === 2,'Building a packaged race leaves the player\'s own landscape alone.');

// A drive can be retired, as when the other driver's finish started a countdown that ran out.
$spec = $ask('spec')['value'];
$session->timedRun = ['kind'=>'circuit','level'=>'kept'];
check($ask('prepare',['spec'=>$spec])['value'] === true && $session->trial !== null,'The table puts the driver on the grid.');
check(isset($ask('retire')['error']) === false && $session->trial->dnf === 'Did not finish.' && end($frames)['dnf'] === 'Did not finish.',
	'A driver still on the grid can be retired, and the page hears of it.');
check($ask('retire')['value'] === false,'A drive retires once.');
$ask('prepare',['spec'=>$spec]); $ask('start');
$session->input(['keys'=>['KeyW'=>true]],1/60,16/9);
for($i = 0;$i < 30;$i++) { $session->step(1/60); $online->update(null); }
check($ask('retire',['reason'=>'Out of time.'])['value'] === true && end($frames)['dnf'] === 'Out of time.' && !isset(end($frames)['run']),
	'A retired drive ends without a finish.');
$before = count($frames);
for($i = 0;$i < 30;$i++) { $session->step(1/60); $online->update(null); }
check(count($frames) === $before && $session->trial->tick === end($frames)['tick'],'A retired car stops and reports once.');

// The countdown that follows the first finish shows at the top in the large lettering, and counts down in place.
$session->showSuddenDeath(30);
$session->step(.5);
$readout = $session->checkpointReadout();
check($readout['title'] === 'SUDDEN DEATH' && $readout['numeral'] === 30 && $readout['banner'] === true && abs($readout['age']-.5) < 1e-8
	&& !isset($readout['startSignal']),'The countdown is a banner of its own, which the route arrow keeps clear of.');
$session->showSuddenDeath(29);
$session->step(.25);
check($session->checkpointReadout()['numeral'] === 29 && abs($session->checkpointReadout()['age']-.75) < 1e-8,'A new second does not wipe the banner in again.');
$session->showSuddenDeath(null);
check(($session->checkpointReadout()['title'] ?? '') !== 'SUDDEN DEATH','The countdown comes down when the race is decided.');
$font = json_decode(file_get_contents(dirname(__DIR__).'/assets/fonts/checkpoint.json'),true,16,JSON_THROW_ON_ERROR);
check(!array_diff(str_split('SUDDENDEATH0123456789'),array_map('strval',array_keys($font['glyphs']['font']))),'The large lettering has every letter of the banner.');

// A driver who finishes sees the finish first, then the countdown for the other driver.
$ask('prepare',['spec'=>$spec]); $ask('start');
for($i = 0;$i < 3600 && $session->trial->race->state !== 'finished';$i++) $session->step(1/60);
check($session->trial->race->state === 'finished','The flat course is driven to its finish.');
$session->showSuddenDeath(30);
$session->step(1.);
check($session->checkpointReadout()['title'] === 'FINISH','The finish shows before the countdown.');
$session->step(2.);
check($session->checkpointReadout()['title'] === 'SUDDEN DEATH' && abs($session->checkpointReadout()['age']-.5) < 1e-8,'The countdown follows the finish.');

// Two drivers start in lanes either side of the place a lone driver starts, level with each other, so their cars do
// not stand inside one another. A run carries its lane, and only a replay from that lane is accepted.
$grid = new Session;
foreach([$ask('packaged',['circuit'=>'arctic-meltwater','laps'=>1])['value']['spec'], $spec] as $course) {
	$at = [];
	foreach([null,'left','right'] as $lane) {
		$car = $grid->prepareTrial($course,$lane)->car->state();
		$at[$lane ?? 'middle'] = [$car['x'],$car['z'],$car['yaw']];
	}
	[$mx,$mz,$yaw] = $at['middle'];
	$across = static fn(array $p): float => ($p[0]-$mx)*cos($yaw) - ($p[1]-$mz)*sin($yaw);
	$along = static fn(array $p): float => ($p[0]-$mx)*sin($yaw) + ($p[1]-$mz)*cos($yaw);
	check(abs($across($at['left'])-$across($at['right'] )) > 4.4 && abs($across($at['left'])-$across($at['right'])) < 5. && $across($at['left']) > 2. && $across($at['right']) < -2.,
		'The two lanes stand apart, either side of the middle place.');
	check(abs($along($at['left'])-$along($at['right'])) < .5,'Neither lane starts ahead of the other.');
}
$grid->close();
$laneSession = new Session(['worldSize'=>512,'heightScale'=>0,'detailAmplitude'=>0,'waterLevel'=>-5]);
$laneTrial = $laneSession->prepareTrial($spec,'right');
$laneTrial->running = true;
for($i = 0;$i < 1800 && $laneTrial->race->state !== 'finished';$i++) $laneTrial->step(CircuitTrial::controls(1.,0.,false,false,false));
$laneRun = $laneTrial->result();
check(($laneRun['lane'] ?? null) === 'right','A run names the lane it started in.');
$online->update(['id'=>++$id,'type'=>'verify','spec'=>$spec,'run'=>$laneRun]);
$laneJob = $id;
while($online->verifying()) $online->advanceVerification();
check(($replies[$laneJob][count($replies[$laneJob])-1]['value']['ticks'] ?? null) === $laneRun['ticks'],'A run is replayed from its own lane.');
$online->update(['id'=>++$id,'type'=>'verify','spec'=>$spec,'run'=>['lane'=>'middle'] + $laneRun]);
$movedJob = $id;
while($online->verifying()) $online->advanceVerification();
check(isset($replies[$movedJob][count($replies[$movedJob])-1]['error']),'A run that names no real lane is refused.');
check(isset($ask('prepare',['spec'=>$spec,'lane'=>'middle'])['error']),'A lane is left or right.');
$laneSession->close();

// A preview maps the land under its circuit, framed by the page twice as wide as it is tall. The game draws it between
// frames, which needs graphics, so here only the request is checked: a good window waits to be drawn, and only a
// finite window of that shape is taken.
$arctic = $ask('packaged',['circuit'=>'arctic-meltwater','laps'=>1])['value']['spec'];
$online->update(['id'=>++$id,'type'=>'preview','spec'=>$arctic,'window'=>['x'=>2000.,'z'=>-1800.,'width'=>1200.,'height'=>600.]]);
check($online->chart->waiting() && !isset($replies[$id]),'A preview waits for the next frame to be drawn.');
foreach([[],['x'=>0,'z'=>0,'width'=>1000,'height'=>1000],['x'=>INF,'z'=>0,'width'=>1000,'height'=>500],['x'=>0,'z'=>0,'width'=>5,'height'=>2.5]] as $bad) {
	$online->update(['id'=>++$id,'type'=>'preview','spec'=>$arctic,'window'=>$bad]);
	check(isset($replies[$id][0]['error']),'A preview window must be finite and twice as wide as it is tall.');
}
for($i = 0; $i < 9; $i++) $online->update(['id'=>++$id,'type'=>'preview','spec'=>$arctic,'window'=>['x'=>0,'z'=>0,'width'=>800,'height'=>400]]);
check(count(array_filter($replies, static fn(array $said): bool => ($said[0]['error'] ?? '') === 'Map cancelled.')) === 2,
	'At most eight maps wait; the oldest give way.');

// Checking a long recording can be dropped without leaving the table.
$online->update(['id'=>++$id,'type'=>'verify','spec'=>$spec,'run'=>['ticks'=>1,'inputs'=>'AAAA']]);
$queued = $id;
check($online->verifying() && $ask('cancel')['value'] === true && !$online->verifying()
	&& ($replies[$queued][0]['error'] ?? '') === 'Verification cancelled.' && $session->trial !== null,'A replay can be cancelled, and the drive goes on.');

// A match agreed in the lobby goes through the car selection screen, which the menu's Multiplayer screen opened and
// which comes down as the race starts.
$said = [];
$menu = new TerrainSandbox\FrontMenu(static function(string $command) use (&$said) { $said[] = $command; },
	json_decode(file_get_contents(dirname(__DIR__).'/assets/vehicles/cars.json'),true));
$menu->open($session,'title');
$menu->lobbyOpened($session);
$menu->garage(['side'=>'left','names'=>['ANNA','BEN'],'seconds'=>20,'picks'=>[]],$session,'srt-viper');
$menu->garage(null,$session,'srt-viper');
check(!$menu->shown,'The menu stands aside for the race.');
$menu->raceLeft($session);
check(!$menu->shown,'It stays aside while the race goes on.');

// Leaving the table restores the landscape and the race the front menu was timing.
check($ask('leave')['value'] === true && $session->trial === null && $session->course->count() === 2
	&& $session->timedRun === ['kind'=>'circuit','level'=>'kept'],'Leaving restores the player\'s landscape and its timed run.');
// The lobby stays over the menu's wallpaper, not the landscape the player left for the race.
check($online->takeLeft() && !$online->takeLeft(),'The game hears once that the race was left.');
$menu->raceLeft($session);
check($menu->shown && (new ReflectionProperty($menu,'screen'))->getValue($menu) === 'lobby' && end($said) === 'front-menu:on',
	'Leaving a race that started from the Multiplayer screen goes back to it.');
$ask('leave');
check(!$online->takeLeft(),'Leaving with no race to leave changes nothing.');
$session->close();
echo "Recorded races, packaged circuits, retirement, the sudden-death banner and cancellation passed.\n";
