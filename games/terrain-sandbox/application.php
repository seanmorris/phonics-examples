<?php
declare(strict_types=1);

$archive = 'phar://' . Phar::running(false) . '/';
require_once $archive . 'core/autoload.php';
require_once $archive . 'dependencies/terrain-phonics/autoload.php';
require_once $archive . 'dependencies/phonics-bgm/src/BackgroundMusic.php';
require_once __DIR__ . '/autoload.php';

use Phonics\Application\Context;
use PhonicsBgm\BackgroundMusic;
use Phonics\Engine;
use Phonics\FixedStep;
use Phonics\Render\Device;
use TerrainPhonics\Scene;
use TerrainPhonics\GrassShells;
use TerrainPhonics\AtmosphereLayers;
use TerrainPhonics\Recipe;
use TerrainSandbox\BeachBalls;
use TerrainSandbox\Car;
use TerrainSandbox\CheckpointHud;
use TerrainSandbox\CarEngineSound;
use TerrainSandbox\SandboxMenu;
use TerrainSandbox\FrontMenu;
use TerrainSandbox\DeliveryBeacon;
use TerrainSandbox\DeliveryRun;
use TerrainSandbox\DemoPlayback;
use TerrainSandbox\NavigationArrow;
use TerrainSandbox\GateModel;
use TerrainSandbox\CurveSignModel;
use TerrainSandbox\JourneySignModel;
use TerrainPhonics\TerrainAppearance;
use TerrainSandbox\GroundShadow;
use TerrainSandbox\Jet;
use TerrainSandbox\VehicleModel;
use TerrainSandbox\TracerBatch;
use TerrainSandbox\TrailRenderer;
use TerrainSandbox\BlastRenderer;
use TerrainSandbox\FlightLights;
use TerrainSandbox\DisplayUnits;
use TerrainSandbox\Session;
use TerrainSandbox\SeekerMount;
use TerrainSandbox\SpeedSeeker;

$app = new Context;
$music = new BackgroundMusic($app);
$app->browser(__DIR__ . '/browser/climate-fields.mjs');
$app->browser(__DIR__ . '/browser/journey-climate.mjs');
$app->browser(__DIR__ . '/browser/circuit-climate.mjs');
$app->browser(__DIR__ . '/browser/offroad-editor.mjs');
$app->browser(__DIR__ . '/browser/journey-editor.mjs');
$app->browser(__DIR__ . '/browser/grass-editor.mjs');
$app->browser(__DIR__ . '/browser/game.mjs');
$app->lobby([
	'provider'=>'@matrix/lobby','title'=>'Landscape Race Lobby',
	'options'=>['homeserver'=>'https://matrix.org','room'=>'#cruisin-php:matrix.org','configurationKey'=>'terrain-sandbox'],
	'game'=>['id'=>'org.seanmorris.phonics.terrain.circuit','protocol'=>'1.0.0','rules'=>TerrainSandbox\CircuitTrial::RULES,
		'players'=>2,'checkpointMode'=>'history','spectators'=>true,'aspectRatio'=>'auto','actionTypes'=>['race-finish'],
		// The lobby names its tables, and opening one, as races.
		'terms'=>['table'=>'race','tables'=>'races','open'=>'start','rules'=>'Race rules']]
]);
$app->browser(__DIR__ . '/browser/race-media.mjs');
$app->browser(__DIR__ . '/browser/race-live.mjs');
$app->browser(__DIR__ . '/browser/race-series.mjs');
$app->browser(__DIR__ . '/browser/race-lobby.mjs');
$app->browser(__DIR__ . '/browser/car-audio.mjs');
$music->playlist(json_decode(file_get_contents(__DIR__.'/assets/soundtrack.json'), true, flags: JSON_THROW_ON_ERROR),
	'terrain-sandbox.music.next.v1');
$app->browser(__DIR__ . '/browser/screen-awake.mjs');
$app->browser(__DIR__ . '/browser/control-hints.mjs');
$app->browser(__DIR__ . '/browser/road-editor.mjs');
$app->browser(__DIR__ . '/browser/flight-map.mjs');
$app->browser(__DIR__ . '/browser/speedometer.mjs');
$app->browser(__DIR__ . '/browser/cockpit.mjs');
$engine = new Engine(new Device(1280, 720, 'Landscape Sandbox'));
$session = new Session(systems: $engine->systems);
$engine->clock = new FixedStep(1 / 60, 4);
// The authoring bridge owns pause, avoiding a second toggle from SDL's default P/Escape and Start mappings.
// The page reads gamepads itself and sends Start as the sandbox's own pause action.
$engine->input->bindButton(9, []);
$engine->input->bindGamepad(9, []);
$scene = new Scene($session->landscape, $session->water, $session->atmosphere, useClipmap: true, retainJourneyBinding: true);
$scene->weather = $session->weather;
$session->prepareMaterial = $scene->prepareMaterial(...);
$session->prepareJourneyFork = $scene->prepareFork(...);
$session->prepareJourneyArrival = $scene->prepareArrival(...);
$session->cancelJourneyArrival = $scene->discardArrival(...);
$models = [];
$tracers = null;
$trailRenderer = null;
$blastRenderer = null;
// The spray cars lift from a wet road. It is made the first time a road is wet enough to give any.
$roadMist = null;
// The glow fog spreads round lit tail lamps. It is made the first time a lit lamp stands in fog.
$lampHalos = null;
// Lighting shared by everything drawn in one frame. It is made when the frame first needs it.
$frameLight = null;
$flightLights = null; $lightSources=[];
$beacon = $arrow = null;
$arrowBearing = null;
$visibleSites = [];
$shotAlpha = 1.0;
$gates = new GateModel($session->gateShapes, __DIR__ . '/assets/gates/');
$curveSigns = new CurveSignModel;
$journeySigns = new JourneySignModel;
$courseRevision = -1;
$course = null;
$viewCamera = $session->camera;
$vehiclePose = null;
$carLamps = null;
$carModel = 'testarossa';
$carCatalog = file_get_contents(__DIR__ . '/assets/vehicles/cars.json');
$carModels = json_decode($carCatalog, true, flags: JSON_THROW_ON_ERROR);
$paints = []; // Paint colors the player chose, by car ID, as VehicleModel::paint() returns them.
// The rivals of the level a race was started on from the front menu: for each its car, paint and window tint, any of
// which may be null. Empty for a race started any other way.
$levelRivals = [];
// The color each car shows as on the minimap: its paint, the player's choice or the car's own, as #rrggbb.
$paintColors = array_map(static fn(array $car): ?string => $car['paint'] ?? null, $carModels);
// Each car's cabin glass: its tint, the usual near-black until the player chooses one, and where the mesh keeps it.
$glass = array_filter(array_map(static fn(array $car): ?array => VehicleModel::glass($car), $carModels));
// The window tint the player chose for each car, as the page sends it, for the other driver of an online race.
$tintChoices = [];
/**
 * A look another driver's game sent: a car this game has, and a paint and tint only as the page accepts them.
 * @return array{car: string, paint: ?string, tint: ?string}|null
 */
/** A driver's name in the menu's lettering, cut at a word to fit a panel's heading. */
$shortName = static function(mixed $name): string {
	$text = preg_replace('/\s+/', ' ', trim(TerrainSandbox\MenuLevels::lettering(is_string($name) ? $name : '')));
	if(strlen($text) <= 18) return $text;
	$space = strrpos(substr($text, 0, 19), ' ');
	return rtrim(substr($text, 0, $space === false ? 18 : $space));
};
$readLook = static function(mixed $look) use ($carModels): ?array {
	if(!is_array($look) || !is_string($look['car'] ?? null) || !isset($carModels[$look['car']])) return null;
	$paint = $look['paint'] ?? null;
	$tint = $look['tint'] ?? null;
	return ['car'=>$look['car'], 'paint'=>is_string($paint) && preg_match('/^#[0-9a-fA-F]{6}$/',$paint) ? $paint : null,
		'tint'=>is_string($tint) && strlen($tint) <= 32 ? $tint : null];
};
(vrzno_env('terrainCarCatalog'))($carCatalog);
$spotLights = [[], 1.0]; // The lights given to the scene and their adaptation gain.
$width = 1280; $height = 720; $hudInset = 0.; $dirty = true;
$generation = $session->generation;
$displayTerrain = $session->landscape;
$hiddenGates = [];
$pendingEdit = null;
$lastStatus = 0.0;
$lastJourneyPlan = null;
$lastClimate = $lastLapWeather = null;
$lastArrivals = [];
$lastRender = null;
$drawIntervalMs = null;
$lastRenderedTime = -1.0;
$renderMs = 0.0;
$frameSeconds = 0.0;
$lastBudgetPose = null;
$heldKeys = [];
$heldPad = [];
$menuPad = []; // The page's pad as menu buttons: up, down, left, right, confirm, back, pause, then the two shoulders consumed by music.
$statusPending = true;
$urgentStatus = false;
$inputMs = 0.0;
$pickFrame = false;
$readInput = vrzno_env('terrainInput');
$publish = vrzno_env('terrainStatus');
$hud = vrzno_env('terrainVehicleFrame');
$carSound = vrzno_env('terrainCarSound');
$acoustics = new TerrainSandbox\BurstAcoustics;
$burstMode = vrzno_env('terrainBurstMode');
$burstSound = vrzno_env('terrainBurstSound');
// Sound each lightning strike as it flashes.
$thunder = new TerrainSandbox\ThunderAcoustics;
$thunderSound = vrzno_env('terrainThunderSound');
$prepareThunder = vrzno_env('terrainThunderPrepare');
// The pause menu reads and sets audio in the page, and asks it to open the Landscape Lab or leave.
$pauseMenu = new SandboxMenu(vrzno_env('terrainAudioGet'), vrzno_env('terrainAudioSet'), vrzno_env('terrainPage'));
// The front menu covers the game when the page asks for it. The pause menu's Main menu row returns to it.
$frontMenu = new FrontMenu(vrzno_env('terrainPage'), $carModels);
// The hints name any key or button the player has rebound.
$session->hintNames = $pauseMenu->hintNames();
if((vrzno_env('terrainPage'))('front-menu'))
{
	$frontMenu->open($session);
	$pauseMenu->mainMenu = static fn() => $frontMenu->open($session, 'main');
}
$lastSound = [0,0,0];
$replyRace = vrzno_env('terrainRaceReply');
$publishRace = vrzno_env('terrainRaceFrame');
$online = new TerrainSandbox\CircuitOnline($session, fn($id,$json) => $replyRace($id,$json), fn($json) => $publishRace($json), __DIR__ . '/assets/circuits');
$roadStatus = vrzno_env('terrainRoadEditor');
$mapBatch = vrzno_env('terrainPrepareRoadMap');
$session->roadEditor->prepareMap = static fn(...$args) => $mapBatch(...$args);
$roadCapture = vrzno_env('terrainRoadCapture');
$roadCamera = vrzno_env('terrainRoadCamera');
$lastRoadCamera = null;
$hudShown = false;
$checkpointHud = new CheckpointHud;
$reducedMotion = false;
// The panel builds its Surface tab once from the appearance settings' groups, ranges, defaults and per-style use.
(vrzno_env('terrainSurface'))(json_encode(['masks'=>TerrainPhonics\SurfaceLayers::MASKS,'fields'=>TerrainPhonics\SurfaceLayers::FIELDS,
	'relief'=>TerrainPhonics\SurfaceLayers::RELIEF,'channels'=>TerrainPhonics\SurfaceLayers::CHANNELS,
	'patterns'=>TerrainPhonics\SurfaceLayers::PATTERNS,'limit'=>TerrainPhonics\SurfaceLayers::LIMIT,
	'journeyClimate'=>['ranges'=>TerrainSandbox\JourneyClimate::SKY + TerrainSandbox\JourneyClimate::WEATHER,
		'colors'=>['sandColor'],'presets'=>TerrainPhonics\Weather::PRESETS],
	'air'=>['defaults'=>['top'=>3000 * DisplayUnits::FOOT,'density'=>.3 / DisplayUnits::KM_PER_MILE] + AtmosphereLayers::DEFAULTS,'limit'=>AtmosphereLayers::LIMIT,'maxDensity'=>AtmosphereLayers::MAX_DENSITY,
		'ceiling'=>$session->atmosphere->uniforms()['atmosphereHeight']],
	'layerDefaults'=>TerrainPhonics\SurfaceLayers::DEFAULTS,'ranges'=>TerrainPhonics\TerrainAppearance::RANGES
		+ array_map(static fn($v)=>array_slice($v,1),TerrainPhonics\SurfaceLayers::SCALES),
	'inkKeys'=>TerrainPhonics\SurfaceLayers::INKS,'fieldKeys'=>[...TerrainPhonics\SurfaceLayers::FIELD_KEYS,...array_keys(TerrainPhonics\SurfaceLayers::SCALES)],
	'presets' => array_combine(Recipe::PRESETS, array_map([Session::class, 'preset'], Recipe::PRESETS))], JSON_THROW_ON_ERROR));

// Slow GPU frames can be hundreds of milliseconds apart. Give a pending route short turns in the gaps.
$window = new \Vrzno;
$searchTimer = null;
$stopSearchTimer = static function() use ($window, &$searchTimer): void {
	if($searchTimer !== null) $window->clearInterval($searchTimer);
	$searchTimer = null;
};
$lastAuthoringFrame = 0;
$workOnSearch = static function() use (
	$session, $engine, $stopSearchTimer, &$lastAuthoringFrame, &$statusPending, &$urgentStatus
): void {
	if($engine->paused || $session->menu || $session->demo->playhead !== null) { $stopSearchTimer(); return; }
	if($session->findingCircuit() || $session->preparingRoad())
	{
		// At normal frame rates input already services the editor. Reclaim a short slice only between slow frames.
		if(hrtime(true)-$lastAuthoringFrame >= 16_000_000)
		{
			if($session->preparingRoad()) $session->advanceRoadBetweenFrames();
			else $session->advanceCircuit(5.);
			if(!$session->findingCircuit() && !$session->preparingRoad()) $urgentStatus = $statusPending = true;
		}
	}
	$deliveryPending = !$session->paused && $session->delivery?->advanceSearch(5.);
	if(!$deliveryPending && !$session->findingCircuit() && !$session->preparingRoad()) $stopSearchTimer();
};
$startSearchTimer = static function() use ($window, &$searchTimer, $workOnSearch): void {
	if($searchTimer === null) $searchTimer = $window->setInterval($workOnSearch, 10);
};
$engine->systems->add('terrain-sandbox.delivery-search', static function() use ($session, $startSearchTimer): void {
	if($session->delivery?->searchPending()) $startSearchTimer();
}, ['terrain-sandbox.simulate']);

$survey = null;
$surveyId = 0;
$journeyAtlas = new TerrainSandbox\JourneyAtlas;
$atlasResult = vrzno_env('terrainJourneyMap');
$verificationTimer = null;
$advanceVerification = static function() use ($online,$window,&$verificationTimer): void {
	$online->advanceVerification();
	if(!$online->verifying() && $verificationTimer !== null) {
		$window->clearInterval($verificationTimer);
		$verificationTimer = null;
	}
};
$engine->setInputHandler(static function(Engine $engine, float $elapsed) use (
	$session, $scene, $carModels, &$carModel, &$paints, &$paintColors, &$glass, &$levelRivals, &$carLamps, &$models, &$width, &$height, &$dirty, &$generation, &$frameSeconds, &$displayTerrain, &$pendingEdit, &$hiddenGates,
	&$heldKeys, &$heldPad, &$menuPad, &$hudInset, &$reducedMotion, &$statusPending, &$urgentStatus, &$inputMs, &$pickFrame, $readInput, $startSearchTimer, &$lastAuthoringFrame,
	$pauseMenu, $frontMenu, &$survey, &$surveyId, $journeyAtlas, $atlasResult, $online, $window, $advanceVerification, &$verificationTimer, &$tintChoices, $readLook, $shortName
): bool {
	$frameSeconds = max(0.0, $elapsed);
	$started = hrtime(true);
	$packet = (string)$readInput();
	$input = $packet === '' ? [] : json_decode($packet, true, flags: JSON_THROW_ON_ERROR);
	// A race started from the front menu brings its level's rivals with it. They last until the menu is back.
	$chosenRivals = $frontMenu->takeRivals();
	if($chosenRivals !== null) $levelRivals = $chosenRivals;
	elseif($frontMenu->shown && !$frontMenu->launching()) $levelRivals = [];
	// And its car.
	$selection = $frontMenu->takeCar() ?? $input['values']['carModel'] ?? null;
	if(is_string($selection) && isset($carModels[$selection]) && $selection !== $carModel)
	{
		if(isset($models[$carModel]))
		{
			$models[$carModel]->close();
			unset($models[$carModel]);
		}
		$carModel = $selection;
		$carLamps = null;
		$dirty = $urgentStatus = true;
	}
	unset($input['values']['carModel']);
	// The page keeps a hex color for each car the player has repainted and sends them all when one changes.
	if(is_array($input['values']['carPaints'] ?? null))
	{
		$paints = [];
		$paintColors = array_map(static fn(array $car): ?string => $car['paint'] ?? null, $carModels);
		foreach($input['values']['carPaints'] as $id => $hex)
		{
			$paint = isset($carModels[$id]) && is_string($hex) ? VehicleModel::paint($carModels[$id], $hex) : null;
			if($paint === null) continue;
			$paints[$id] = $paint;
			$paintColors[$id] = '#' . strtolower(ltrim(trim($hex), '#'));
		}
		$frontMenu->paints = $paints;
		$dirty = $urgentStatus = true;
	}
	unset($input['values']['carPaints']);
	// Window tints arrive the same way. A car with none chosen keeps the usual tint.
	if(is_array($input['values']['carTints'] ?? null))
	{
		$tints = $input['values']['carTints'];
		$tintChoices = array_filter($tints, 'is_string');
		$glass = [];
		foreach($carModels as $id => $car)
			if(($tinted = VehicleModel::glass($car, is_string($tints[$id] ?? null) ? $tints[$id] : null)) !== null) $glass[$id] = $tinted;
		$dirty = $urgentStatus = true;
	}
	unset($input['values']['carTints']);
	$frontMenu->glass = $glass;
	// The lobby can open from a link, over whatever the front menu was showing.
	if(!empty($input['onlineOpen'])) { $frontMenu->lobbyOpened($session); $dirty = true; }
	$online->update($input['onlineCommand'] ?? null);
	if($online->takeLeft()) { $frontMenu->raceLeft($session); $dirty = true; }
	if($online->verifying() && $verificationTimer === null) $verificationTimer = $window->setInterval($advanceVerification,10);
	if($session->trial !== null && !$session->trial->running && in_array($input['onlineCountdown'] ?? null,[1,2,3],true)) {
		$session->showTrialBeat($input['onlineCountdown']);
	}
	// Once one driver has finished, the page counts the other down. Zero or less takes the countdown away.
	if($session->trial !== null && is_int($input['onlineSuddenDeath'] ?? null))
		$session->showSuddenDeath($input['onlineSuddenDeath'] > 0 ? min(99,$input['onlineSuddenDeath']) : null);
	// The other driver's car as they chose it, and for a spectator the followed driver's.
	if(array_key_exists('onlineRivalLook',$input)) $session->rivalLook = $readLook($input['onlineRivalLook']);
	if(array_key_exists('onlineFollowLook',$input)) $session->followLook = $readLook($input['onlineFollowLook']);
	// The car selection screen before an online match. The page sends the other side's choices, and null to end it.
	if(array_key_exists('onlineGarage',$input))
	{
		$state = $input['onlineGarage'];
		if(is_array($state))
		{
			$side = in_array($state['side'] ?? null,['left','right'],true) ? $state['side'] : null;
			$picks = [];
			foreach(['left','right'] as $at) if(($look = $readLook($state['picks'][$at] ?? null)) !== null)
				$picks[$at] = ['car'=>$look['car'], 'ready'=>(bool)($state['picks'][$at]['ready'] ?? false),
					'paint'=>$look['paint'] === null ? null : VehicleModel::paint($carModels[$look['car']],$look['paint']),
					'glass'=>VehicleModel::glass($carModels[$look['car']],$look['tint'])];
			$names = array_map($shortName,
				array_pad(array_slice(is_array($state['names'] ?? null) ? $state['names'] : [],0,2),2,''));
			$frontMenu->garage(['side'=>$side, 'names'=>[$names[0] ?: 'HOST', $names[1] ?: 'GUEST'],
				'seconds'=>max(0,min(99,(int)($state['seconds'] ?? 0))), 'picks'=>$picks], $session, $carModel);
		}
		else $frontMenu->garage(null, $session, $carModel);
		$dirty = $urgentStatus = true;
	}
	if($session->trial !== null && isset($input['onlineFollow']) && in_array(count($input['onlineFollow']),[6,7],true)) {
		$session->spectatorMapLeg = $input['onlineFollowLeg'] ?? null;
		$session->spectatorPose = array_combine(['x','y','z','yaw','pitch','roll','roadHold'],array_pad($input['onlineFollow'],7,0.));
		$session->dirty = true;
	}
	if($session->trial !== null && array_key_exists('onlineRival',$input)) {
		$pose = $input['onlineRival'];
		$session->rivalMapLeg = $input['onlineRivalLeg'] ?? null;
		$session->rivalPose = is_array($pose) && in_array(count($pose),[6,7],true)
			? array_combine(['x','y','z','yaw','pitch','roll','roadHold'],array_pad($pose,7,0.)) : null;
		$session->dirty = true;
	}
	if(isset($input['landformSurvey']) && $session->trial === null) {
		$survey = null;
		$request = $input['landformSurvey'];
		$surveyId = $request['id'];
		if(isset($request['rallySeams'])) {
			$d=$request['rallySeams'];
			$survey=TerrainSandbox\RallySeams::survey($d['tiles'],$d['span'],$d['segments']);
		} elseif(isset($request['thumbnail'])) {
			try {
				$tile=$request['thumbnail'];
				$r=TerrainSandbox\OffroadRace::tileRecipe($tile,$tile['span']);
				$r=(new Recipe($r))->values();
				$survey=(new TerrainPhonics\LandformPreview($r,$r['waterLevel'],32))->survey();
			} catch(\Throwable $error) {
				(vrzno_env('terrainSurveyResult'))(json_encode(['id'=>$surveyId,'error'=>$error->getMessage()],JSON_THROW_ON_ERROR));
			}
		} elseif(isset($request['recipe'])) {
			try {
				$r = $request['recipe'];
				$grid = new TerrainPhonics\LandformPreview($r,(float)$r['waterLevel']);
				$survey = (static function() use ($grid): \Generator {
					$result = yield from $grid->survey();
					$result['view'] = yield from $grid->findView();
					return $result;
				})();
			} catch(\InvalidArgumentException $error) {
				(vrzno_env('terrainSurveyResult'))(json_encode(['id'=>$surveyId,'error'=>$error->getMessage()],JSON_THROW_ON_ERROR));
			}
		}
	}
	if($survey !== null) {
		try {
			$deadline = hrtime(true)+600000;
			do { $survey->next(); } while($survey->valid() && hrtime(true)<$deadline);
			if(!$survey->valid()) {
				(vrzno_env('terrainSurveyResult'))(json_encode(['id'=>$surveyId]+$survey->getReturn(),JSON_THROW_ON_ERROR));
				$survey=null;
			}
		} catch(\Throwable $error) {
			(vrzno_env('terrainSurveyResult'))(json_encode(['id'=>$surveyId,'error'=>$error->getMessage()],JSON_THROW_ON_ERROR));
			$survey=null;
		}
	}
	if(isset($input['journeyMap'])) $journeyAtlas->request($input['journeyMap'],$session,$atlasResult);
	$journeyAtlas->step($session,$atlasResult,$session->mode === 'fly' && !$heldKeys && !$heldPad && !$session->preparingRoad());
	if(isset($input['journeyFile'])) {
		$file=$input['journeyFile'];
		try { $reply=['draft'=>TerrainSandbox\JourneyFile::read($file['json'])]; }
		catch(JsonException|InvalidArgumentException $error) { $reply=['error'=>'Could not load journey. '.$error->getMessage()]; }
		(vrzno_env('terrainJourneyFile'))(json_encode(['id'=>$file['id']] + $reply,JSON_THROW_ON_ERROR));
	}
	if(isset($input['journeyDraft'])) {
		$plan = $input['journeyDraft'];
		try { $preview = ['nodes' => (new TerrainSandbox\JourneyNetwork($plan))->nodes]; }
		catch(InvalidArgumentException $error) { $preview = ['error' => $error->getMessage()]; }
		(vrzno_env('terrainJourneyPreview'))(json_encode(['plan'=>$plan] + $preview, JSON_THROW_ON_ERROR));
	}
	if(isset($input['hudInset'])) {
		$hudInset = max(0.,min(1.,(float)$input['hudInset']));
		$dirty = true;
	}
	if(isset($input['viewport']))
	{
		[$w,$h] = $input['viewport'];
		$width = max(1, min(3840, (int)$w));
		$height = max(1, min(2160, (int)$h));
		$dirty = true;
	}
	$prepared = ($session->menu || $session->demo->playhead !== null) && $pendingEdit !== null ? null : $scene->takePreparedLandscape();
	if($prepared !== null) {
		if($pendingEdit !== null) $session->publishLandscape($pendingEdit);
		$pendingEdit = null;
		$session->roadEditor->captured = null;
		$dirty = true;
	}
	$wasPicking = $session->picking;
	$wasSearching = $session->findingCarSite();
	$wasFindingCircuit = $session->findingCircuit();
	$previousRoadPoints = count($session->road);
	// The page sends the keys and pad buttons held, as they are. The player's bindings say what they mean, and give the
	// session the keys, pad and commands it has always read. While a menu is open they only count presses up.
	$pauseMenu->bindings->feed($input['raw'] ?? null);
	$played = $pauseMenu->bindings->step(!$pauseMenu->menu->isOpen && !$frontMenu->shown);
	$keysChanged = $heldKeys !== $played['keys'];
	$heldKeys = $played['keys'];
	$heldPad = array_filter($played['pad']) ? $played['pad'] : [];
	foreach($played['actions'] as $command) $input['actions'][] = $command;
	$pauseMenu->request($played['page']);
	// The page sends the pause menu's pad buttons only when they change.
	if(isset($input['reducedMotion'])) $reducedMotion = (bool)$input['reducedMotion'];
	$taps = $input['raw']['taps'] ?? [];
	$confirmPressed = (!empty($input['menuPad'][4]) && empty($menuPad[4]))
		|| in_array('Enter', $taps, true) || in_array('NumpadEnter', $taps, true);
	if(isset($input['menuPad']) && is_array($input['menuPad'])) $menuPad = $input['menuPad'];
	// Selecting a Lab control hands that edit to the session with the simulation still paused.
	if(!empty($input['editLab']) && $pauseMenu->menu->isOpen && !$pauseMenu->screenshotView()) {
		$pauseMenu->close(true);
		$pauseMenu->finish($session);
		$engine->input->suppressHeldUi();
		$dirty = $urgentStatus = true;
	}
	// While the menu has focus it owns the gameplay keys, pad and pointer.
	$menuOpen = $pauseMenu->menu->isOpen;
	$frontOpen = $frontMenu->shown;
	if($pauseMenu->screenshotView() && in_array('menu-back',array_column($input['actions'] ?? [],'type'),true))
		$pauseMenu->menu->back();
	if($menuOpen || $frontOpen) $input = isset($input['values']) ? ['values' => $input['values']] : [];
	if($packet !== '' || $heldKeys || $heldPad || $wasPicking || $wasSearching || $wasFindingCircuit || $session->preparingRoad() || $frontMenu->launching())
	{
		$input['keys'] = $menuOpen || $frontOpen ? [] : $heldKeys;
		$input['pad'] = $menuOpen || $frontOpen ? [] : $heldPad;
		$moving = $heldKeys || $heldPad || in_array($session->mode, ['craft','jet'], true) || !empty($input['look'][0]) || !empty($input['look'][1]);
		$session->input($input, min(.1, $frameSeconds), $width / $height, $moving ? 1.0 : 7.5);
		if(!$menuOpen && ($session->findingCircuit() || $session->preparingRoad()))
		{
			$lastAuthoringFrame = hrtime(true);
			$startSearchTimer();
		}
	}
	if($session->menuRequested)
	{
		$session->menuRequested = false;
		$pauseMenu->open($session);
		// Escape or Start opened the menu and is still down. It must not also close it.
		$engine->input->suppressHeldUi();
		$dirty = $urgentStatus = true;
	}
	$menuShown = $pauseMenu->menu->isOpen;
	// A quick tap can deliver its SDL events together. Process menu navigation from the next frame.
	// A shoulder that Back took for the music does not also page the menu.
	$shoulders = [7 => (int)(bool)($pauseMenu->bindings->musicShoulders & TerrainSandbox\Session::PAD_LB),
		8 => (int)(bool)($pauseMenu->bindings->musicShoulders & TerrainSandbox\Session::PAD_RB)];
	if($menuOpen && $pauseMenu->update($engine, $session, $frameSeconds, array_replace($menuPad, $shoulders))) $dirty = $statusPending = true;
	if($menuShown && !$pauseMenu->menu->isOpen) $urgentStatus = true;
	// Choices made in the menu reach the session as the page's would, through its checks.
	if(($chosen = $pauseMenu->takePending()) !== [])
	{
		$session->input($chosen + ['keys' => [], 'pad' => []], 0., $width / $height);
		$urgentStatus = true;
	}
	// The front menu reads the same keys and pad. The steps that start its race reach the session as inputs.
	if($frontOpen && $frontMenu->update($engine, $session, $frameSeconds, $menuPad)) $dirty = true;
	// A run the front menu started and the player finished may be a new best time, which the page keeps.
	foreach($session->takeFinishedRuns() as $run) $frontMenu->recordTime($run);
	// In an online race the other driver's game draws this driver's car, paint and tint, and on the selection screen
	// hears whether the choice is made.
	$pick = $frontMenu->garagePick();
	if($session->trial !== null || $pick !== null)
	{
		$online->reportLook(['car'=>$pick['car'] ?? $carModel, 'paint'=>isset($paints[$pick['car'] ?? $carModel]) ? $paintColors[$pick['car'] ?? $carModel] : null,
			'tint'=>$tintChoices[$pick['car'] ?? $carModel] ?? null] + ($pick === null ? [] : ['ready'=>$pick['ready']]));
	}
	// A race started from the menu fades to black once its closing lettering has run, and the menu comes back.
	$playing = !$menuOpen && !$menuShown;
	if(!$frontOpen && $frontMenu->curtain($session, $frameSeconds, $playing && $session->raceConcluded(), $playing && $confirmPressed)) $dirty = true;
	// The loading screen has little else to do, so the circuit survey gets most of each frame.
	if($frontMenu->launching() && $session->findingCircuit()) $session->advanceCircuit(12.);
	foreach($frontMenu->takePending() as $step)
	{
		// A save that will not load falls back to building the track. The menu decides what a refusal means.
		try { $session->input($step + ['keys' => [], 'pad' => []], 0., $width / $height); }
		catch(\Throwable $error) { $frontMenu->rejected($error->getMessage()); }
		$urgentStatus = true;
	}
	if($frontOpen !== $frontMenu->shown)
	{
		// The button that closed the menu must not also act in the world.
		$engine->input->suppressHeldUi();
		$dirty = $urgentStatus = true;
	}
	$urgentStatus = $urgentStatus || $keysChanged || isset($input['clicks'][0]) || $wasPicking !== $session->picking
		|| $previousRoadPoints !== count($session->road) || $wasSearching !== $session->findingCarSite()
		|| $wasFindingCircuit !== $session->findingCircuit();
	$pickFrame = $wasPicking || $session->picking;
	$statusPending = $statusPending || $session->preparingRoad() || $packet !== '' || $wasPicking || $wasSearching || $wasFindingCircuit || $prepared !== null;
	$inputMs = (hrtime(true) - $started) / 1e6;
	if($generation !== $session->generation)
	{
		$pendingEdit = null;
		$displayTerrain = $session->landscape;
		$scene->setLandscape($displayTerrain);
		$generation = $session->generation;
		$dirty = true;
	}
	$pendingEdit ??= $session->takeCandidate();
	$source = $pendingEdit ?? $session->landscape;
	$preview = $session->roadEditor->displayedLandscape($source);
	$hiddenGates = $session->roadEditor->hiddenGates($source,$session->course,$session->usingFloodedCircuit());
	if($displayTerrain !== $preview) {
		$scene->prepareLandscape($preview);
		$displayTerrain = $preview;
	}
	$scene->quality = $session->settings['quality'];
	// The same object while nothing changes, so the scene uploads the appearance only after a change.
	$scene->appearance = $session->terrainAppearance;
	$scene->layers = $session->displayedLayers();
	$scene->paint = $session->paint;
	$scene->selectionInterval = $session->selectionInterval;
	$scene->selectionSliceMs = $session->selectionSliceMs;
	$engine->userPaused = $session->paused;
	if(($download = $session->download()) !== null) (vrzno_env('terrainDownload'))($download,$session->downloadName);
	$dirty = $dirty || $session->dirty;
	return false;
});

$shadow = null;
$skidRenderer = null;
$grass = null;
$traffic=[];
$drawOpaque = static function(Session $session, Scene $scene, array $hiddenGates, array $events) use ($carModels, &$carModel, &$paints, &$paintColors, &$glass, &$levelRivals, &$frameLight, &$traffic, &$lightSources, $gates, $curveSigns, $journeySigns, &$spotLights, &$models, &$tracers, &$shotAlpha, &$shadow, &$skidRenderer, &$width, &$height, &$viewCamera, &$vehiclePose, &$beacon, &$visibleSites, &$grass, &$reducedMotion): void {
	// Grass multiplies the ground the terrain pass drew, so it comes first: signs, shadows and vehicles then cover it.
	$grassQuality = (int)round($session->settings['grass']);
	if($grassQuality > 0 && array_filter($styles = $session->grassStyles()))
	{
		$steps = GrassShells::steps($grassQuality);
		[$eyeX,$eyeY,$eyeZ] = $viewCamera->position;
		// The chase camera can swing past the edge while the tires are still on the map.
		$half = $session->landscape->recipe()['worldSize']/2;
		$floor = max($session->landscape->height(max(-$half,min($half,$eyeX)),max(-$half,min($half,$eyeZ))), $session->water->level());
		($grass ??= new GrassShells)->draw($scene, $viewCamera, $styles, $session->water->level(), $session->time,
			$steps, $width, $height, $eyeY-$floor);
	}
	if($session->skidMarks->tiles)
		($skidRenderer ??= new TerrainSandbox\SkidRenderer)->draw($session->skidMarks,$scene,$viewCamera,$width,$height);
	$bolt = $scene->bolt();
	$curveSigns->draw($viewCamera,$session->atmosphere,$session->water->level(),$width,$height,$spotLights,$bolt);
	$journeySigns->draw($viewCamera,$session->atmosphere,$session->water->level(),$width,$height,$spotLights,$bolt);
	foreach($visibleSites as $site)
		if($site['kind'] !== 'smoke') ($beacon ??= new DeliveryBeacon)->solid($site,$viewCamera,$width,$height);
	// The car's shadow darkens the ground under it, so it draws after the terrain and before the car.
	if($session->mode === 'car' && $vehiclePose !== null)
		($shadow ??= new GroundShadow)->draw($vehiclePose, $session->landscape, $viewCamera, $width, $height, $scene);
	if($session->mode !== 'fly' && !($session->mode === 'jet' && $session->jetView === 'cockpit')
		&& Car::visibleDuringRecovery($vehiclePose['roadHold'] ?? 0.,$reducedMotion))
	{
		if($session->mode==='jet') $lightSources[]=[$vehiclePose,true];
		// A spectator sees the driver they follow in that driver's own car.
		$followed = $session->trial !== null && $session->spectatorPose !== null ? $session->followLook : null;
		$name = $followed['car'] ?? match($session->mode) { 'car' => $carModel, 'jet' => 'f5', 'craft' => 'jetski' };
		$model = $models[$name] ??= new VehicleModel(__DIR__ . '/assets/' . $name . '/mesh.bin.gz');
		// A repainted car shows its color wherever that model is drawn, the player's car or a rival's.
		$model->paint = $followed === null ? $paints[$name] ?? null : (isset($followed['paint']) ? VehicleModel::paint($carModels[$name], $followed['paint']) : null);
		$model->glass = $followed === null ? $glass[$name] ?? null : VehicleModel::glass($carModels[$name], $followed['tint']);
		$model->draw($vehiclePose,
			$viewCamera, $session->atmosphere, $session->water, $width, $height,
			$frameLight ??= new TerrainSandbox\ModelLight($session->atmosphere));
	}
	$rivals = [];
	$viewPlanes = null;
	if($session->trial !== null && $session->rivalPose !== null)
		$rivals[] = [$session->rivalLook['car'] ?? 'testarossa', $session->rivalPose,
			array_filter(['paint'=>$session->rivalLook['paint'] ?? null, 'tint'=>$session->rivalLook['tint'] ?? null], 'is_string')];
	// A recorded drive holds its one rival. A live race may have several.
	foreach(isset($events['opponent']) ? [$events['opponent']] : $session->rivalPoses($shotAlpha) as $index => $opponent)
	{
		// A level from the front menu says which car each rival drives and how it is painted. Left to the game,
		// the first takes the Viper, or the Testarossa when the player has the Viper, and the rest follow on.
		$look = $levelRivals[$index] ?? [];
		$rivals[] = [TerrainSandbox\MenuLevels::rivalCar(array_keys($carModels), $carModel, $index, $look['car'] ?? null), $opponent, $look];
	}
	foreach($rivals as [$name, $pose, $look]) {
		// A color the level gives a rival is that rival's own. Otherwise a car the player repainted shows that
		// color wherever its model is drawn.
		$traffic[] = ['car', $pose['x'], $pose['z'], $look['paint'] ?? $paintColors[$name] ?? null];
		if(!Car::visibleDuringRecovery($pose['roadHold'] ?? 0., $reducedMotion)) continue;
		// A rival outside the view is not drawn. The box allows for its body, the glow of its lamps and a tilt.
		$viewPlanes ??= $viewCamera->clipPlanes($width, $height);
		if(!\TerrainPhonics\Camera::inView($viewPlanes, $viewCamera->position,
			['x' => $pose['x'] - 4., 'z' => $pose['z'] - 4., 'size' => 8.], $pose['y'] - 2., $pose['y'] + 3.)) continue;
		$model = $models[$name] ??= new VehicleModel(__DIR__ . '/assets/' . $name . '/mesh.bin.gz');
		$model->paint = isset($look['paint']) ? VehicleModel::paint($carModels[$name], $look['paint']) : ($paints[$name] ?? null);
		$model->glass = isset($look['tint']) ? VehicleModel::glass($carModels[$name], $look['tint']) : ($glass[$name] ?? null);
		$model->draw($pose, $viewCamera, $session->atmosphere, $session->water, $width, $height,
			$frameLight ??= new TerrainSandbox\ModelLight($session->atmosphere));
	}
	$projectiles = [];
	if($session->mode==='car') {
		$patrol = $events ? ($events['airPatrol']['pose'] ?? null) : $session->airPatrol->pose($shotAlpha);
		$seeker=$events ? ($events['airPatrol']['seeker'] ?? null) : $session->airPatrol->seeker($shotAlpha);
		if($patrol !== null) {
			$model = $models['f5'] ??= new VehicleModel(__DIR__.'/assets/f5/mesh.bin.gz');
			$traffic[]=['plane',$patrol['x'],$patrol['z']];
			$lightSources[]=[$patrol,true];
			$model->draw($patrol+['power'=>.65],$viewCamera,$session->atmosphere,$session->water,$width,$height);
			foreach(SpeedSeeker::mountedSlots($seeker) as $slot) $projectiles[]=Jet::projectileMount($patrol,$slot);
		}
		if(isset($seeker['mount']) && $session->airPatrol->smoke?->showsLodgedSeeker()) {
			$onRival=$events ? ($events['airPatrol']['rivalDriver'] ?? false) : $session->airPatrol->rivalDriver;
			$projectiles[]=SeekerMount::model($seeker['mount'],$onRival ? ($rivals[0][1] ?? $vehiclePose) : $vehiclePose);
		}
		elseif(($flyingSeeker=SpeedSeeker::modelPose($seeker))!==null) {
			$projectiles[]=$flyingSeeker;
			$lightSources[]=[$flyingSeeker,false];
			$traffic[]=['missile',$flyingSeeker['x'],$flyingSeeker['z']];
		}
	}
	if($session->mode === 'jet' && $session->jetView === 'chase')
	{
		foreach($events['slots'] ?? $session->balloons->readySlots() as $slot)
			$projectiles[] = Jet::projectileMount($vehiclePose,$slot);
	}
	foreach($events['balloons'] ?? $session->balloons->targets() as [$x,$y,$z])
	{
		$model = $models['balloon'] ??= new VehicleModel(__DIR__ . '/assets/balloon/mesh.bin.gz');
		$model->draw(['x'=>$x,'y'=>$y,'z'=>$z,'yaw'=>0,'pitch'=>0,'roll'=>0],
			$viewCamera,$session->atmosphere,$session->water,$width,$height);
	}
	foreach($events['beachBalls'] ?? $session->balloons->beachBalls->states() as [$x,$y,$z,,,,$pitch,$roll]) {
		$model=$models['beach-ball'] ??= new VehicleModel(__DIR__.'/assets/beach-ball/mesh.bin.gz');
		$model->draw(['x'=>$x,'y'=>$y,'z'=>$z,'yaw'=>0.,'pitch'=>$pitch,'roll'=>$roll],
			$viewCamera,$session->atmosphere,$session->water,$width,$height);
	}
	$streaks = [];
	foreach($events['shots'] ?? $session->balloons->shots as $shot)
	{
		if(isset($events['shots'])) {
			[$tracer,$x,$y,$z,$dx,$dy,$dz,$roll] = $shot;
			$position = [$x,$y,$z]; $dir = [$dx,$dy,$dz];
		} else {
			$position = [];
			foreach($shot['previous'] as $i=>$from) $position[] = $from+($shot['position'][$i]-$from)*$shotAlpha;
			$dir = $shot['direction']; $roll = $shot['roll']; $tracer = $shot['tracer'];
		}
		if($tracer) { $streaks[] = [$position,$dir]; continue; }
		$traffic[]=['missile',$position[0],$position[2]];
		$projectiles[] = ['x'=>$position[0],'y'=>$position[1],'z'=>$position[2],'yaw'=>atan2($dir[0],$dir[2]),
			'pitch'=>asin(max(-1,min(1,$dir[1]))),'roll'=>$roll];
		$lightSources[]=[$projectiles[array_key_last($projectiles)],false];
	}
	if($projectiles)
	{
		$model = $models['projectile'] ??= new VehicleModel(__DIR__ . '/assets/projectile/mesh.bin.gz');
		foreach($projectiles as $pose) $model->draw($pose,$viewCamera,$session->atmosphere,$session->water,$width,$height);
	}
	if($streaks) ($tracers ??= new TracerBatch)->draw($streaks,$viewCamera,$width,$height);
	// Gates draw in free flight too, where the course is edited.
	if($session->course->count() > 0)
		$gates->draw($session->course, $viewCamera, $session->atmosphere, $session->water, $width, $height, $spotLights, $hiddenGates);
};

$liveSession = $session;
$liveScene = $scene;
$playback = null;
$engine->start(
	static function(Engine $engine, float $alpha) use (
		$liveSession, $liveScene, &$playback, &$hiddenGates, $drawOpaque, &$traffic, &$lightSources, &$flightLights, $gates, $curveSigns, $journeySigns, &$viewCamera, &$vehiclePose, &$width, &$height, &$dirty, &$lastStatus, &$lastJourneyPlan, &$lastClimate, &$lastLapWeather, &$lastArrivals, &$lastRender, &$drawIntervalMs, &$lastRenderedTime,
		&$renderMs, &$frameSeconds, &$lastBudgetPose, &$statusPending, &$urgentStatus, &$inputMs, &$pickFrame, &$courseRevision, &$course,
		&$carLamps, &$carModel, &$paintColors, &$spotLights, &$shotAlpha, &$trailRenderer, &$blastRenderer, &$roadMist, &$lampHalos, &$frameLight, &$skidRenderer, &$beacon, &$arrow, &$arrowBearing, &$visibleSites, &$hudShown, &$hudInset, &$checkpointHud, &$reducedMotion, $hud, $publish, $roadStatus, $roadCapture, $roadCamera, &$lastRoadCamera, $carSound, &$lastSound, $acoustics, $burstMode, $burstSound, $thunder, $thunderSound, &$prepareThunder,
		$pauseMenu, $frontMenu, &$displayTerrain, $journeyAtlas, $atlasResult, $online
	): void {
		// While the front menu covers the canvas, nothing behind it is drawn. Once a race being set up reaches its
		// paving, the scene must take up the new land, so the loading screen is drawn over the world's frames below.
		if($frontMenu->covers())
		{
			// Nothing behind the menu is heard either: the engine of a demo that was left, or of the car before it.
			if($lastSound !== [0,0,0])
			{
				$carSound(...CarEngineSound::controls(0,0,0));
				$lastSound = [0,0,0];
			}
			// A demo that has stopped lets go of its world and graphics now, not when the menu next uncovers.
			if($playback && $liveSession->demo->playhead === null)
			{
				$playback->close();
				$playback = null;
			}
			$engine->device->resize($width, $height);
			// The race lobby's circuit maps are drawn between frames, and the menu then drawn over them.
			if($online->chart->waiting()) $online->chart->draw($liveScene, $width, $height);
			try { $frontMenu->render($width, $height, $reducedMotion); }
			catch(\Throwable $error)
			{
				error_log('The front menu could not draw: ' . $error->getMessage());
				$frontMenu->close($liveSession);
			}
			$engine->device->present();
			return;
		}
		$tape = $liveSession->demo;
		$events = [];
		$session = $liveSession;
		$scene = $liveScene;
		$sample = null;
		if($playback && $playback->ready && !$tape->held && !$liveSession->menu && $tape->playhead !== null && $tape->playhead >= $tape->duration() && $playback->shown >= $tape->duration())
			$liveSession->endPlayback();
		if($tape->playhead !== null) {
			try {
				$playback ??= new DemoPlayback($tape);
				if($playback->ready && !$tape->held && !$liveSession->menu)
					$tape->playhead = min($tape->duration(),$tape->playhead + min(.25,$frameSeconds));
				$sample = $tape->frame($tape->playhead);
				$playback->apply($tape,$sample);
			} catch(\Exception $error) {
				$liveSession->endPlayback();
				$liveSession->message = 'Could not play demo. ' . $error->getMessage();
				$sample = null;
			}
		}
		if($sample !== null) {
			$events = $sample['events'];
			$dirty = $dirty || !$playback->ready || $playback->shown !== $tape->playhead;
			$playback->shown = $tape->playhead;
			$session = $playback->world;
			$scene = $playback->scene;
			$session->paused = $liveSession->menu || $tape->held;
			$session->inputTheme = $liveSession->inputTheme;
		} elseif($playback) {
			$playback->close();
			$playback = null;
			$dirty = $urgentStatus = true;
		}
		$tape->capture($liveSession);
		$shotAlpha = $session->paused ? 1.0 : $alpha;
		$lastVehicle = $vehiclePose;
		[$viewCamera,$vehiclePose] = $sample === null ? $session->view($shotAlpha)
			: [$sample['camera'],$sample['mode'] === 'fly' ? null : $sample['vehicle']];
		if($sample && $vehiclePose !== null) {
			$vehiclePose['motion'] = 'driving';
			$vehiclePose['floodedHold'] = false;
		}
		$burstSource = match($session->mode) {
			'car' => $session->airPatrol->smoke, 'jet' => $session->flightTrails, default => null
		};
		if($session->paused) $burstSource?->takeBursts();
		$acoustics->frame($session->paused ? null : $burstSource,$session->landscape,$viewCamera,
			$session->water->level(),$burstMode,$burstSound,$frameSeconds);
		$sound = $session->mode === 'car' && !$session->paused && !$vehiclePose['floodedHold']
			? [(int)round($vehiclePose['rpm']), round($vehiclePose['engineLoad'],3), round($vehiclePose['tireSqueal'],3)] : [0,0,0];
		if($sound !== $lastSound)
		{
			$carSound(...CarEngineSound::controls(...$sound));
			$lastSound = $sound;
		}
		// Lamp levels blend between steps like the pose, and a change in either redraws the frame below.
		if(!$sample && $session->mode === 'car') $vehiclePose['lamps'] = $session->carLamps($alpha);
		// Lit headlamps light the ground and water from this frame's pose, day or night. Dark lamps and other modes
		// clear the lights.
		// In a shadow by day, eyes adapted to it see the beams brighter, as they do at night.
		$lights = $session->mode === 'car' ? [VehicleModel::spotLights(
			$carLamps ??= VehicleModel::lamps(__DIR__ . '/assets/' . $carModel . '/mesh.bin.gz'), $vehiclePose),
			$session->lampAdaptation()] : [[], 1.0];
		if($lights !== $spotLights)
		{
			$scene->setSpotLights(...($spotLights = $lights));
			$dirty = true;
		}
		$pose = [$viewCamera->position,$viewCamera->yaw,$viewCamera->pitch,$viewCamera->roll,$viewCamera->fov];
		$moving = ($session->mode === 'craft' && !$session->paused) || $pose !== $lastBudgetPose;
		// High-refresh frames can advance the presentation fraction without a new simulation tick.
		if($vehiclePose !== null && ($lastVehicle !== $vehiclePose || $moving)) $dirty = true;
		$budget = $moving ? 2.0 : 8.0;
		$scene->budgetMs = max(.25, $budget - $inputMs);
		$lastBudgetPose = $pose;
		// Placing, moving or removing a gate needs a new frame even while the view stands still.
		if($session->course !== $course || $session->course->revision !== $courseRevision)
		{
			if($session->course !== $course) $arrowBearing = null;
			$course = $session->course;
			$courseRevision = $course->revision;
			$dirty = true;
		}
		$target = $vehiclePose === null ? null : ($sample ? ($events['target'] ?? null) : $session->navigationTarget($vehiclePose));
		$previousBearing = $arrowBearing;
		$arrowBearing = $target === null ? null : NavigationArrow::bearing($target, $vehiclePose, $previousBearing,
			$session->paused ? 0.0 : $frameSeconds);
		if($arrowBearing !== $previousBearing) $dirty = true;
		$hadVisibleSmoke = (bool)$visibleSites;
		$visibleSites = [];
		foreach($events['sites'] ?? $session->delivery?->beacons($session->time) ?? $session->offroad?->beacons($session->race,$session->landscape,$session->time) ?? [] as $site)
			if(DeliveryRun::beaconInView($site,$viewCamera,$width/$height)) $visibleSites[] = $site;
		if(count($visibleSites) > 1)
		{
			[$forward] = $viewCamera->basis();
			// Blend all visible columns back to front, including smoke left by collected boxes.
			usort($visibleSites, static fn($a,$b) => (($b['x']-$a['x'])*$forward[0]
				+ ($b['y']-$a['y'])*$forward[1] + ($b['z']-$a['z'])*$forward[2]) <=> 0.);
		}
		if(!$dirty && $lightSources && FlightLights::beaconPulse($session->time)!==FlightLights::beaconPulse($lastRenderedTime)) $dirty=true;
		if(($hadVisibleSmoke || $visibleSites) && $session->time !== $lastRenderedTime) $dirty = true;
		$signTerrain = $sample ? $playback->terrain : $displayTerrain;
		$dirty = $curveSigns->update($signTerrain) || $dirty;
		$dirty = $journeySigns->update($signTerrain,$session->journeyEndpoints(),
			$signTerrain === $session->landscape ? $session->journeySigns : null) || $dirty;
		$work = $scene->dirty() || $moving || $dirty || $session->dirty;
		// A stationary click gets the generation slice until its confirmed marker is published.
		if($pickFrame && !$moving && !$dirty) $work = false;
		$prepared = $work && $scene->update($frameSeconds, $viewCamera,
			$session->mode === 'car' ? Car::terrainFocus($vehiclePose) : null);
		$wavesChanged = $scene->showsWater() && $session->time !== $lastRenderedTime;
		$statusPending = $statusPending || $work || $wavesChanged || !$session->paused;
		$dirty = $dirty || $prepared || $session->dirty || $wavesChanged || $scene->weatherMoving($session->time,$lastRenderedTime)
			|| $session->atmosphere->starsMoving($session->time,$lastRenderedTime)
			|| ($session->time !== $lastRenderedTime && $session->atmosphere->auroraVisibility() > 0.);
		$editor = $session->roadEditor;
		if(($packet = $editor->encodedPacket($session)) !== null) $roadStatus($packet);
		$mapCamera = $editor->open ? [$viewCamera->position[0], $viewCamera->position[2],
			$viewCamera->yaw + (cos($viewCamera->pitch) < 0 ? M_PI : 0), $session->atmosphere->reverseNorth] : null;
		if($mapCamera !== $lastRoadCamera)
		{
			$lastRoadCamera = $mapCamera;
			if($mapCamera !== null) $roadCamera(...$mapCamera);
		}
		$chartKey = $editor->open && $editor->view !== null
			? [$session->generation, $session->landscape->revision(), $editor->view, $width, $height,
				$session->settings['waterLevel'], $session->settings['waterColor'], $scene->layers, $scene->paint,
				$scene->appearance, $scene->dirty()] : null;
		$captureChart = $chartKey !== null && $chartKey !== $editor->captured;
		$dirty = $dirty || $captureChart || $journeyAtlas->needsChart || $online->chart->waiting();
		$journeyPrompt = !$liveSession->menu && $liveSession->watchingJourneyFireworks();
		$clock = $session->runningClock($sample === null ? null : $events);
		$deliveryMatch = $sample === null ? $session->delivery?->match?->status($session->delivery->delivered)
			: ($events['delivery']['match'] ?? null);
		if($deliveryMatch !== null) {
			$score = $sample === null ? $session->delivery->delivered : $events['delivery']['delivered'];
			$carrying = $sample === null ? $session->delivery->carrying : $events['delivery']['carrying'];
			$clock = ['score'=>$score.':'.$deliveryMatch['cpuScore'],'standing'=>match($deliveryMatch['winner']) {
				'player'=>'', 'cpu'=>'CPU WINS',
				default=>$carrying ? 'RETURN TO DEPOT' : ($deliveryMatch['cpuCarrying'] ? 'STEAL THE PACKAGE' : 'FIRST TO '.$deliveryMatch['goal']),
			}];
		}
		$split = $session->checkpointReadout($sample === null ? null : $events);
		static $lastClock = null, $lastSplit = null;
		if($clock !== $lastClock || $split !== $lastSplit) $dirty = true;
		$lastClock = $clock; $lastSplit = $split;
		$now = microtime(true);
		if($dirty)
		{
			$start = microtime(true);
			$engine->device->resize($width, $height);
			if($captureChart)
			{
				[$x,$z,$meters] = $editor->view;
				$size = min(512, $width-10, $height-10);
				if($size > 0 && $scene->drawChart([$x,$z], 0., false, $width, $height,
					TerrainAppearance::linear($session->settings['waterColor']), $size, fixedSpan: $meters) !== null)
				{
					$roadCapture($x, $z, $meters, $size);
					$editor->captured = $chartKey;
				}
			}
			if($journeyAtlas->needsChart) $journeyAtlas->capture($scene,$session,$width,$height,$atlasResult);
			if($online->chart->waiting()) $online->chart->draw($liveScene,$width,$height);
			if(!$session->skidMarks->tiles && $skidRenderer) { $skidRenderer->close(); $skidRenderer=null; }
			$engine->device->begin([.15,.25,.35,1]);
			$traffic=[]; $lightSources=[]; $frameLight = null;
			// Projectile blasts: the newest flashes may light the land, and every blast is drawn after the trails.
			$blastSource = match($session->mode) { 'jet' => $session->flightTrails, 'car' => $session->airPatrol->smoke, default => null };
			$blasts = $blastSource?->blasts($session->mode === 'car' && $sample ? 1. : $shotAlpha) ?? [];
			$scene->flashes = array_values(array_filter($blasts, static fn(array $b): bool => $b[3] < .6));
			$mistControls = $session->weather->controls();
			if($prepareThunder !== null && $mistControls['coverage'] > 0 && $mistControls['thunder'] > 0 && $prepareThunder())
				$prepareThunder = null;
			$scene->render($viewCamera, $width, $height, $session->time,
				drawOpaque: !$session->skidMarks->tiles && $session->mode === 'fly' && $session->course->count() === 0 && !$curveSigns->count && !$journeySigns->count && !($events['balloons'] ?? $session->balloons->targets())
					&& !($events['beachBalls'] ?? $session->balloons->beachBalls->states()) ? null
					: fn() => $drawOpaque($session,$scene,$sample ? $playback->hiddenGates : $hiddenGates,$events));
			// render() has now selected and lit this frame's bolts.
			if(!$session->paused) $thunder->frame($scene->strikes(),$viewCamera,$mistControls,$thunderSound,$session->time);
			$trails = match($session->mode) { 'jet' => $session->flightTrails, 'car' => $session->tireDust, default => null };
			if($trails?->active())
				($trailRenderer ??= new TrailRenderer)->draw($trails,$shotAlpha,$viewCamera,$width,$height,
					$session->atmosphere->uniforms()['nightVisibility']);
			if($session->mode==='car' && $session->airPatrol->smoke?->active())
				($trailRenderer ??= new TrailRenderer)->draw($session->airPatrol->smoke,$sample ? 1. : $shotAlpha,$viewCamera,$width,$height,
					$session->atmosphere->uniforms()['nightVisibility'],closeExhaust:true);
			// Every car on a wet road trails mist, and in fog every lit tail lamp wears a halo: the player's car, a
			// trial's ghost and the rivals.
			$mistWet = $session->weather->ground($session->time)[0];
			$misty = $roadMist?->active() || TerrainSandbox\RoadMist::strength($mistWet,$mistControls) > .01;
			$airLayers = $mistControls['lampHalos'] > 0 ? $session->atmosphere->layers() : [];
			$roadCars = [];
			if($misty || $airLayers) {
				if($session->mode === 'car' && $vehiclePose !== null) $roadCars['player'] = $vehiclePose;
				if($session->trial !== null && $session->rivalPose !== null) $roadCars['trial'] = $session->rivalPose;
				foreach(isset($events['opponent']) ? [$events['opponent']] : $session->rivalPoses($shotAlpha) as $index => $opponent)
					$roadCars[$index] = $opponent;
			}
			if($misty) {
				$roadMist ??= new TerrainSandbox\RoadMist;
				if(!$session->paused)
					$roadMist->step($frameSeconds,$roadCars,$sample ? $playback->terrain : $session->landscape,$mistWet,$mistControls,
						$viewCamera->position,$scene->quality < 1.);
				$roadMist->draw($viewCamera,$width,$height,
					($frameLight ??= new TerrainSandbox\ModelLight($session->atmosphere))->environment,$mistControls,$scene->quality < 1.);
			}
			if($airLayers && $roadCars) {
				$halos = TerrainSandbox\LampHalos::lamps($roadCars,$viewCamera->position,$airLayers,
					($frameLight ??= new TerrainSandbox\ModelLight($session->atmosphere))->environment['nightVisibility'],
					$mistControls['lampHalos'] / 100);
				if($halos !== '') ($lampHalos ??= new TerrainSandbox\LampHalos)->draw($halos,$viewCamera,$width,$height);
			}
			if($blasts) {
				// Smoke near the ground drifts at half the wind that carries the cloud deck. Heading zero is north (-z).
				$weather = $session->weather->controls();
				$heading = deg2rad($session->weather->localHeading());
				$drift = .5 * $weather['wind'] * .44704;
				// Economical detail draws them more cheaply; changing to or from it builds the renderer again.
				$economical = $scene->quality < 1.;
				if($blastRenderer?->economical() === !$economical) { $blastRenderer->close(); $blastRenderer = null; }
				($blastRenderer ??= new BlastRenderer($economical))->draw($blasts,$viewCamera,$width,$height,
					$session->atmosphere->uniforms()['nightVisibility'],[$drift*sin($heading),0.,-$drift*cos($heading)],
					$sample ? $playback->terrain : $session->landscape,$session->water->level());
			}
			foreach($visibleSites as $site) ($beacon ??= new DeliveryBeacon)->smoke($site,$viewCamera,$width,$height,$session->time);
			if($lightSources) ($flightLights ??= new FlightLights)->draw($lightSources,$viewCamera,$width,$height,$session->time,$session->atmosphere->uniforms()['nightVisibility']);
			// The start lights and the sudden-death countdown take the top of the screen, where the arrow stands.
			if($target !== null && !($split['startSignal'] ?? false) && !($split['banner'] ?? false))
				($arrow ??= new NavigationArrow)->draw($target,$arrowBearing,$viewCamera,$width,$height);
			$jet = $session->mode === 'jet';
			$car = $session->mode === 'car';
			$craft = $session->mode === 'craft';
			$raceGuidance = $events['race']['guidance'] ?? $session->race->showGuidance($session->course);
			$waterRace = $session->showsWaterRaceMap($raceGuidance);
			$frame = $jet || $car || $craft ? ['width'=>$width,'height'=>$height,'vehicle'=>$session->mode,'traffic'=>$traffic,
				'westbound'=>$session->atmosphere->reverseNorth,
				'paint'=>$car ? ($paintColors[$carModel] ?? null) : null] : null;
			$wide = $jet ? $session->jetWideMap : ($car || $waterRace) && $session->carWideMap;
			$showMap = $waterRace || $wide || ($jet ? $session->jetMap : $car && $session->carMap);
			$instrumentInset = 32; // From each viewport edge to the instrument face, leaving room for north.
			$instrumentSize = $car || $craft ? (int)round(min(320, $width*.36, $height*.40)) : null;
			if($showMap && $instrumentSize !== null) {
				// Fit both face margins, the compass (24 px), the nitrous arc and an 8 px gap.
				$room = $width * (1 - $hudInset) - 2*$instrumentInset - 32;
				// Leave room between the instruments for the bottom-center prompt on a narrow driving view.
				if($journeyPrompt) $room -= 216 * min($width / TerrainSandbox\MenuArt::WIDTH, $height / TerrainSandbox\MenuArt::HEIGHT);
				$instrumentSize = min($instrumentSize, max(1, (int)floor($room / (2 + ($car ? 9/160 : 0)))));
			}
			if($showMap)
			{
				$bearing = M_PI-$vehiclePose['yaw']+($jet && cos($vehiclePose['pitch']) < 0 ? M_PI : 0);
				$position = [$vehiclePose['x'],$vehiclePose['z']];
				$courseMap = $session->circuitMap();
				$center = $wide && $courseMap ? $courseMap['center'] : $position;
				$span = $scene->drawChart($center,$bearing,$wide,$width,$height,
					TerrainAppearance::linear($session->settings['waterColor']),$instrumentSize,
					$courseMap['local'] ?? null, circular: $car, fixedSpan: $wide ? ($courseMap['full'] ?? null) : null, inset: $instrumentInset);
				if($span !== null)
					$frame['map'] = ['position'=>$center,'vehiclePosition'=>$position,'bearing'=>$bearing,'span'=>$span,'size'=>$instrumentSize,'circular'=>$car,
						'overview'=>$wide && $courseMap !== null,
						'driverOrder'=>$car ? $session->mapDriverOrder($sample ? $events : null) : null,
						'stackHud'=>$instrumentSize !== null && $room - $instrumentSize*(2 + ($car ? 9/160 : 0)) < 180,
						'journeyGeneration'=>$car && isset($session->landscape->recipe()['join']) ? $session->generation : null,
						'journeyGates'=>$journeySigns->mapGates(),
						'journeyPassed'=>$sample ? ($events['journeyClock']['passed'] ?? []) : ($session->journeyClock?->passed ?? []),
						'nextCheckpoint'=>($target['kind'] ?? null) === 'checkpoint' ? [$target['x'],$target['z']] : null,
						'showRoute'=>$raceGuidance, 'markers'=>$sample ? (isset($events['delivery']) ? $events['sites'] : []) : ($session->delivery?->sites() ?? [])];
			}
			if($frame !== null && (!$liveSession->menu || $pauseMenu->screenshotView())) {
				if($clock !== null || $split !== null) $checkpointHud->draw($split,$clock,$width,$height,$reducedMotion,(int)round($width*$hudInset));
			}
			// The pause menu draws last, over the frozen frame and its charts.
			$pauseMenu->render($width, $height, $session->inputTheme);
			$frontMenu->render($width, $height, $reducedMotion, $journeyPrompt, $hudInset);
			$engine->device->present();
			if($sample && !$playback->ready) $playback->ready = $scene->stats()['visible'] > 0;
			if($jet)
			{
				$frame += ['eye'=>$viewCamera->position,'basis'=>$viewCamera->basis(),
					'fov'=>$viewCamera->fov,'jet'=>$vehiclePose,'thrust'=>TerrainSandbox\Jet::thrustPercent($vehiclePose['power']),'cockpit'=>$session->jetView === 'cockpit',
					'range'=>$events['range'] ?? $session->balloons->status(),'ring'=>TerrainSandbox\BalloonPractice::RING,
					'contactRange'=>TerrainSandbox\BalloonPractice::CONTACT_RANGE,
					'targets'=>isset($events['balloons']) ? $events['balloons']+BeachBalls::positions($events['beachBalls'] ?? []) : $session->balloons->contacts()];
			}
			if($car || $craft) $frame['speedometer'] = ['mph'=>abs($vehiclePose['speed'])/Car::MPS_PER_MPH,
				'maximum'=>$car ? Car::TOP_SPEED_MPH : 120,'size'=>$instrumentSize];
			if($car) $frame['speedometer']['nitrous'] = $vehiclePose['nitrous'];
			if($frame !== null || $hudShown)
			{
				$hud($frame !== null ? json_encode($frame, JSON_THROW_ON_ERROR) : '');
				$hudShown = $frame !== null;
			}
			$renderMs = (microtime(true) - $start) * 1000;
			$drawIntervalMs = $lastRender === null ? null : ($now - $lastRender) * 1000;
			$lastRender = $now;
			$lastRenderedTime = $session->time;
			$dirty = $session->dirty = false;
		}
		if($urgentStatus || $statusPending && $now - $lastStatus >= .2)
		{
			$status = $session->status() + ['carModel' => $carModel, 'onlineRivalCar' => $session->trial === null ? null : $session->rivalLook['car'] ?? null, 'showRaceClock'=>$clock !== null, 'showJourneyPrompt'=>$journeyPrompt, 'screenshotView' => $pauseMenu->screenshotView(), 'renderer' => $scene->stats() + ($session->course->count() > 0
					? ['gateDraws' => $gates->drawn, 'gateMs' => $gates->ms] : ['gateDraws' => 0, 'gateMs' => 0.0])
					+ ['spotLights' => count($spotLights[0]),'curveSigns'=>$curveSigns->count,'curveSignsDrawn'=>$curveSigns->drawn,
						'journeySigns'=>$journeySigns->count,'journeySignsDrawn'=>$journeySigns->drawn],
				'renderMs' => $renderMs, 'drawIntervalMs' => $drawIntervalMs,
				'viewport' => [$width,$height],'simulationMs' => $engine->simulationCpuMs,
				'generationBudgetMs' => $budget,'inputMs' => $inputMs,'frameIntervalMs' => $frameSeconds*1000];
			if($sample) {
				$status['demo'] = $liveSession->demoStatus() + ['world'=>$sample['world']];
				$status['menu'] = $liveSession->menu;
				$status['menuRow'] = $liveSession->menuRow;
				$status['message'] = 'Playing demo';
				$status['race'] = ($events['race'] ?? []) + $status['race'];
				$status['journeySplit'] = $events['journeyClock']['split'] ?? null;
				$status['delivery'] = $events['delivery'] ?? null;
				$status['balloons'] = ($events['range'] ?? []) + $status['balloons'];
				$status['airPatrol'] = $events['airPatrol'] ?? null;
				$status['beachBalls'] = BeachBalls::positions($events['beachBalls'] ?? []);
				if($vehiclePose !== null) $status[$sample['mode']] = $vehiclePose;
			}
			// A large route graph crosses the UI bridge only when the active plan changes.
			if($session->journeyArrivals() !== $lastArrivals) {
				$lastArrivals = $session->journeyArrivals();
				$status['journeyArrivals'] = $lastArrivals;
			}
			if($session->circuitWeather() !== $lastLapWeather) {
				$lastLapWeather = $session->circuitWeather();
				$status['circuitWeather'] = $lastLapWeather?->plan();
				$status['circuitWeatherSpread'] = $lastLapWeather?->spread() ?? false;
			}
			if($session->journeyClimate() !== $lastClimate) {
				$lastClimate = $session->journeyClimate();
				$status['journeyClimate'] = $lastClimate?->plan();
			}
			if($session->journeyPlan() !== $lastJourneyPlan) {
				$lastJourneyPlan = $session->journeyPlan();
				$status['journeyNetwork'] = $lastJourneyPlan === null ? null
					: ['plan'=>$lastJourneyPlan,'nodes'=>$session->journeyNodes()];
			}
			if($split !== null)
				// A long countdown is read out every ten seconds, then every second from five.
				$status['checkpointAnnouncement'] = $split['title']
					. (isset($split['numeral']) ? ' '.(($split['banner'] ?? false) && $split['numeral'] > 5 ? 10*(int)ceil($split['numeral']/10) : $split['numeral']) : '')
					. (isset($split['progress']) ? ' '.$split['progress'] : '')
					. (isset($split['seconds']) ? ' '.CheckpointHud::clock($split['seconds']) : '')
					. (isset($split['place']) ? ' '.$split['place'].CheckpointHud::suffix($split['place']) : '')
					. (isset($split['caption']) ? ' '.$split['caption'] : '');
			static $lastOffroad;
			if($session->offroad!==$lastOffroad) {
				(vrzno_env('terrainOffroad'))(json_encode($session->offroad?->data,JSON_THROW_ON_ERROR));
				$lastOffroad=$session->offroad;
			}
			$publish(json_encode($status, JSON_THROW_ON_ERROR));
			$lastStatus = $now;
			$statusPending = $urgentStatus = false;
		}
	},
	static function() use ($engine, $session, $scene, &$playback, $stopSearchTimer, $gates, $curveSigns, $journeySigns, &$models, &$tracers, &$trailRenderer, &$blastRenderer, &$roadMist, &$lampHalos, &$flightLights, &$beacon, &$arrow, &$shadow, &$skidRenderer, &$grass, &$checkpointHud, $pauseMenu, $frontMenu, $journeyAtlas, $window, &$verificationTimer): void {
		if($verificationTimer !== null) $window->clearInterval($verificationTimer);
		$journeyAtlas->cancel();
		$stopSearchTimer();
		$engine->systems->remove('terrain-sandbox.delivery-search');
		foreach($models as $model) $model->close();
		$tracers?->close(); $tracers = null;
		$trailRenderer?->close(); $trailRenderer = null;
		$roadMist?->close(); $roadMist = null;
		$lampHalos?->close(); $lampHalos = null;
		$blastRenderer?->close(); $blastRenderer = null;
		$flightLights?->close(); $flightLights = null;
		$skidRenderer?->close(); $skidRenderer=null;
		$shadow?->close();
		$grass?->close();
		$beacon?->close(); $arrow?->close();
		$checkpointHud->close();
		$pauseMenu->release();
		$frontMenu->release();
		$gates->release();
		$curveSigns->close();
		$journeySigns->close();
		$playback?->close();
		$scene->close(); $session->close();
	},
	static function() use ($scene, $session, &$playback, $gates, $curveSigns, $journeySigns, &$models, &$tracers, &$trailRenderer, &$blastRenderer, &$roadMist, &$lampHalos, &$flightLights, &$beacon, &$arrow, &$shadow, &$skidRenderer, &$grass, &$dirty, &$checkpointHud, $pauseMenu, $frontMenu): void {
		foreach($models as $model) $model->close();
		$models = [];
		$tracers?->close(); $tracers = null;
		$trailRenderer?->close(); $trailRenderer = null;
		$roadMist?->close(); $roadMist = null;
		$lampHalos?->close(); $lampHalos = null;
		$blastRenderer?->close(); $blastRenderer = null;
		$flightLights?->close(); $flightLights = null;
		// The lost context took the shadow's program and grid with it; the next frame that needs it builds them again.
		$skidRenderer?->close(); $skidRenderer=null;
		$shadow?->close();
		$shadow = null;
		$grass?->close();
		$grass = null;
		$beacon?->close(); $beacon = null;
		$arrow?->close(); $arrow = null;
		$checkpointHud->close(); $checkpointHud = new CheckpointHud;
		$pauseMenu->release();
		$frontMenu->release();
		$gates->release();
		$curveSigns->close();
		$journeySigns->close();
		$scene->restore();
		$playback?->scene->restore();
		$session->roadEditor->captured = null;
		$dirty = true;
	}
);

$app->ready();
