<?php
declare(strict_types=1);
namespace TerrainSandbox;

use Phonics\Engine;
use TerrainPhonics\Fireworks;

/**
 * The front menu: the SEAN MORRIS card, the title, then Single Player, Multiplayer or the Landscape Lab. Single Player chooses a circuit
 * or a journey, then a car and a track, and starts the race. Multiplayer opens the race lobby.
 *
 * It covers the canvas while it shows. Up and down move between rows, left and right change a row's value, and a
 * pointer can hover and press. Starting a race hands the choices to MenuLaunch, and the menu shows a loading
 * screen over the world until the cars are placed.
 *
 * Left alone on the title, it fades to a recorded drive of the Canyon circuit, and any input brings the title back.
 */
final class FrontMenu
{
	private const LAPS = [1, 2, 3, 5];
	/** CPU pace by session name, with the label each shows. The empty name races the clock alone. */
	private const RIVALS = ['easy' => 'EASY RIVAL', 'normal' => 'NORMAL RIVAL', 'hard' => 'HARD RIVAL', '' => 'NO RIVAL'];
	/** Short names for the selector. A car without one shows its catalog name. */
	private const SHORT = ['testarossa' => 'TESTAROSSA', 'jaguar-xj220' => 'XJ220', 'mclaren-f1' => 'MCLAREN F1', 'srt-viper' => 'VIPER GTS',
		'mustang-gt' => 'MUSTANG GT', 'supra-a80' => 'SUPRA'];
	private const SCREENS = [
		'main' => ['banner' => 'MAIN MENU', 'back' => 'title', 'items' => [
			['label' => 'SINGLE PLAYER', 'note' => ['RACE THE COMPUTER OR THE CLOCK', 'ON A CIRCUIT OR A JOURNEY'], 'go' => 'single'],
			['label' => 'MULTIPLAYER', 'note' => ['RACE ANOTHER DRIVER ONLINE', 'THROUGH THE RACE LOBBY'], 'go' => 'lobby'],
			['label' => 'LANDSCAPE LAB', 'note' => ['FLY AND DRIVE AND RESHAPE', 'THE LAND AS YOU LIKE'], 'go' => 'lab', 'small' => true],
		]],
		'single' => ['banner' => 'SINGLE PLAYER', 'back' => 'main', 'items' => [
			['label' => 'CIRCUIT', 'note' => ['LAPS OF A CLOSED ROAD', 'AGAINST A COMPUTER DRIVER'], 'go' => 'select', 'event' => 'circuit'],
			['label' => 'JOURNEY', 'note' => ['ONE LONG HIGHWAY', 'ACROSS JOINED LANDSCAPES'], 'go' => 'select', 'event' => 'journey'],
			['label' => 'DELIVERY VS CPU', 'note' => ['STEAL THE BOX ON CONTACT', 'FIRST TO THREE DELIVERIES WINS'], 'go' => 'delivery'],
		]],
		'delivery' => ['banner' => 'DELIVERY VS CPU', 'back' => 'single', 'items' => [
			['label' => 'COAST', 'note' => ['CHASE THE COURIER ALONG THE SHORE'], 'go' => 'deliver', 'preset' => 'coast'],
			['label' => 'CANYON', 'note' => ['CHASE THE COURIER BETWEEN THE MESAS'], 'go' => 'deliver', 'preset' => 'canyon'],
			['label' => 'TWO GOALS - COAST', 'note' => ['RACE FOR THE BOX BETWEEN THE GOALS', 'DELIVER TO RED BEFORE BLUE SCORES'], 'go' => 'deliver', 'preset' => 'coast', 'twoGoals' => true],
			['label' => 'TWO GOALS - CANYON', 'note' => ['RACE FOR THE BOX BETWEEN THE GOALS', 'DELIVER TO RED BEFORE BLUE SCORES'], 'go' => 'deliver', 'preset' => 'canyon', 'twoGoals' => true],
		]],
		'lobby' => ['banner' => 'MULTIPLAYER', 'back' => 'main', 'items' => [
			['label' => 'OPEN THE LOBBY', 'note' => ['FIND A DRIVER AND AGREE A CIRCUIT', 'THE RACE STARTS FROM THE LOBBY'], 'go' => 'online'],
			['label' => 'BACK', 'note' => ['RETURN TO THE MAIN MENU'], 'go' => 'back', 'small' => true],
		]],
	];
	/** The two picture panels on the selection screen, and the header strip and inset of their pictures. */
	private const CAR_PANEL = ['x' => 375., 'y' => 269., 'w' => 674., 'h' => 320.], TRACK_PANEL = ['x' => 982.5, 'y' => 269., 'w' => 519., 'h' => 320.];
	private const HEAD = 34., INSET = 7.;
	/** Frames of the world drawn behind the loading screen after the cars are placed, so the land is there when it lifts. */
	private const SETTLE = 24;
	/**
	 * The SEAN MORRIS card's timeline in seconds, as moving-boxes-2's LogoSplash runs it: black, then a glint sweeps
	 * across the name, then the name shows until the card ends and the title fades in from black.
	 */
	private const SWEEP = .5, SHOWN = 1.25, CARD = 5.;
	/**
	 * The title's entrance in seconds: the logo fades in as it zooms out from this many times its size, speeding up
	 * until it slams into place, then the art fades in from black, then PRESS START flickers.
	 */
	private const LOGO_IN = .9, ART_IN = 1., ZOOM = 1.6;
	/** The slam's shake: page pixels at first, how many times a second, and how long it lasts. */
	private const SHAKE = 7., SHAKE_RATE = 28., SHAKE_TIME = .35;
	/** Seconds of no input on the title before the demo, and of each fade to and from it. */
	private const IDLE = 15., FADE = 1.;
	/** Seconds the selection screen takes to come up out of black after a race. */
	private const RISE = .5;
	/**
	 * The small logo in the canvas's top-left corner over the demo: its inset and width in page pixels, and its pulse,
	 * from the faintest opacity up to full and back over this many seconds.
	 */
	private const BADGE = ['x' => 24., 'y' => 20., 'w' => 230.], BADGE_LOW = .35, BADGE_PULSE = 2.4;
	/** The demo, a sandbox demo whose world is left out: 'level' names the circuit save it was driven on. */
	private const DEMO = 'menu/attract-demo.json.gz';
	/** Where the card's lettering sits on the page: moving-boxes-2's 512 by 288 screen, scaled to this one. */
	private const SEAN = ['x' => 158.75 * 2.5, 'y' => 94. * 2.5, 'w' => 194.484375 * 2.5];
	/** Whether the menu covers the canvas. */
	public bool $shown = false;
	/** Paint colors the player chose, by car ID, as VehicleModel::paint() returns them. */
	public array $paints = [];
	/** Each car's cabin glass tint and where its glass is, by car ID, as VehicleModel::glass() returns them. */
	public array $glass = [];
	private string $screen = 'title', $event = 'circuit', $message = '', $announced = '', $theme = 'keyboard';
	private int $focus = 0, $car = 0, $track = 0, $route = 0, $laps = 2, $rival = 1;
	private float $clock = 0., $entered = 0., $flash = -10., $wash = 0., $side = 0.;
	/** When the title's entrance began, the last input there, and when a fade to black began, or null. */
	private float $dawn = -100., $quiet = 0.;
	private ?float $dusk = null;
	/** When the demo's first frame was shown, to fade in from black, or null before. */
	private ?float $lit = null;
	/** Whether the race on now was started here, and when its last frames began fading to black, or null. */
	private bool $raced = false;
	private ?float $curtain = null;
	/** When the selection screen came back after a race, to fade in from black, or null. */
	private ?float $risen = null;
	/** The demo once read, and the player's own take, kept aside while the demo plays. */
	private ?DemoTape $attract = null, $kept = null;
	/** Whether the demo would not read. The title then waits for input. */
	private bool $noDemo = false;
	private bool $reduced = false;
	/** When each selector last changed and which way, for its arrow's nudge. */
	private array $nudge = [];
	/** Held buttons by name with when they went down and how often they have repeated. */
	private array $held = [];
	/** Buttons that were down when the menu opened, ignored until let go, or null before the first look. */
	private ?array $blocked = null;
	/** Rows the pointer can reach, as drawn last frame. */
	private array $hits = [];
	private array $size = [1280, 720];
	/** The cars, and the levels from MenuLevels::read(): 'circuits' and 'journeys'. */
	private array $cars = [], $tracks;
	/** What each level's save says about it, by file, from MenuLevels::describe(). Empty for a save that will not read. */
	private array $described = [];
	/**
	 * Each level's picture, by file: the 'relief' that builds it, the latest block as 'data' and its 'ranges', the
	 * 'mesh' once uploaded, whether newer data is 'fresh' and waits for upload, and when it was last 'shown'.
	 */
	private array $pictures = [];
	private ?string $shownJourney = null;
	private float $journeyShownAt = 0.;
	private const RELIEF_TURN_RATE = .16;
	/** How many pictures are kept. Each holds about a megabyte here and another on the graphics card. */
	private const PICTURES = 8;
	/** Inputs for the session, and a car choice and the level's rivals for the app, taken once each. */
	private array $pending = [];
	private ?string $chosenCar = null;
	/**
	 * The car selection screen before an online match, or null. 'side' is the local driver's, 'left' for the host
	 * and 'right' for the guest, or null for a spectator. 'names' are the two drivers' as lettering. 'seconds' are
	 * left to choose. 'picks' hold the other side's car, its paint and glass for the picture, and whether it is ready.
	 * @var array{side: ?string, names: array{string, string}, seconds: int, picks: array<string, ?array>}|null
	 */
	private ?array $garage = null;
	/** Whether the local driver has chosen on the car selection screen. */
	private bool $garageReady = false;
	/** The screen the menu showed before the car selection screen, to go back to, or null when it was hidden. */
	private ?string $beforeGarage = null;
	/** Whether the race being driven started from the Multiplayer screen, which comes back when the race is left. */
	private bool $raceFromLobby = false;
	/** The two car pictures on the selection screen sit in panels side by side. */
	private const GARAGE_PANEL = ['w' => 560., 'h' => 300., 'y' => 268.], GARAGE_X = ['left' => 336., 'right' => 944.];
	private ?array $chosenRivals = null;
	private ?MenuLaunch $launch = null;
	/** The level the launch under way started, whose finished runs count toward its best times. */
	private ?array $launching = null;
	/** The player's best times, which the page keeps between visits, read when first wanted. */
	private ?BestTimes $times = null;
	private int $settle = 0;
	private ?MenuArt $art = null;
	private ?MenuModels $models = null;
	/**
	 * @var callable(string): mixed The page: 'online', 'lab', 'front-menu:on', 'front-menu:off', 'announce:…', and
	 * 'records-load' and 'records-save:…' for the best times.
	 */
	private $page;

	/**
	 * @param callable(string): mixed $page Page bridge for the lobby, the Lab and announcements.
	 * @param array<string, array> $catalog The car catalog from assets/vehicles/cars.json.
	 */
	public function __construct(mixed $page, array $catalog)
	{
		$this->page = $page;
		$this->tracks = MenuLevels::read(dirname(__DIR__) . '/assets');

		foreach($catalog as $id => $car)
		{
			$full = strtoupper((string)($car['name'] ?? $id));
			// The name as the catalog writes it is what a screen reader hears.
			$this->cars[] = ['id' => $id, 'name' => self::SHORT[$id] ?? $full, 'full' => $full, 'said' => (string)($car['name'] ?? $id),
				'by' => isset($car['author']) ? strtoupper($car['author']) : null, 'paint' => is_string($car['paint'] ?? null) ? $car['paint'] : null];
		}
	}

	/**
	 * Show the menu over the canvas and freeze the world behind it.
	 * @param string $screen 'logo' when the game opens, 'main' when coming back from a race.
	 */
	public function open(Session $session, string $screen = 'logo'): void
	{
		$this->shown = true;
		$session->parkForJourneyShow = false;
		$this->raced = $this->raceFromLobby = false;
		$this->curtain = $this->risen = null;
		$this->launch = null;
		$this->blocked = null;
		$this->held = [];
		$session->paused = true;
		$this->go($screen);
		($this->page)('front-menu:on');
	}

	private function hide(): void
	{
		$this->shown = false;
		$this->announced = '';
		($this->page)('front-menu:off');
	}

	/**
	 * Bring a race started here back to the selection screen once it is over: fade its last frames to black, then
	 * show the screen it was chosen on, fading in. Call every frame the menu is hidden.
	 * @param Session $session The world, which keeps running under the fade and stops when the menu is up.
	 * @param float $elapsed Seconds since the last frame.
	 * @param bool $over Whether the race has ended and its closing lettering has run. If that stops holding, as when
	 * the race is started again, the picture comes back at once.
	 * @param bool $confirmPressed A fresh confirm press during the journey fireworks.
	 * @return bool Whether the picture changed.
	 */
	public function curtain(Session $session, float $elapsed, bool $over, bool $confirmPressed = false): bool
	{
		if(!$this->shown && $this->raced && !$session->menu && !$session->paused && $session->watchingJourneyFireworks())
		{
			if($confirmPressed) {
				$this->returnToSelection($session);
				return true;
			}
			$age = $session->time - $session->journeyClock->split['at'];
			$over = $over && $age >= Fireworks::JOURNEY_LIFE - self::FADE;
		}

		if($this->shown || !$this->raced || !$over)
		{
			if($this->curtain === null) return false;
			$this->curtain = null;
			($this->page)('front-menu:off');

			return true;
		}

		$this->clock += min(.25, max(0., $elapsed));

		if($this->curtain === null)
		{
			$this->curtain = $this->clock;
			// The page's instruments fade with the picture.
			($this->page)('front-menu:curtain');
		}

		if($this->clock - $this->curtain >= self::FADE)
		{
			$this->returnToSelection($session);
			$this->risen = $this->clock;
		}

		return true;
	}

	private function returnToSelection(Session $session): void
	{
		$this->open($session, $this->event === 'delivery' ? 'delivery' : 'select');
		$this->focus = max(0, (int)array_search('track', $this->rows(), true));
	}

	/** Leave the menu for the sandbox as it stands, as when the menu cannot draw. */
	public function close(Session $session): void
	{
		$this->stopDemo($session);
		$session->parkForJourneyShow = false;
		$this->launch = null;
		$session->paused = false;
		$this->hide();
	}

	/** Whether a race is being set up behind the loading screen. */
	public function launching(): bool { return $this->launch !== null; }

	/** The session refused a step of the launch. */
	public function rejected(string $reason): void { $this->launch?->rejected($reason); }

	/** Whether the menu hides everything behind it and nothing there needs drawing. The demo is drawn under it. */
	public function covers(): bool { return $this->shown && $this->screen !== 'attract' && !($this->launch?->world ?? false); }

	/** Inputs chosen in the menu, for the session. Each is returned once. */
	public function takePending(): array
	{
		[$pending, $this->pending] = [$this->pending, []];

		return $pending;
	}

	/** The car chosen when a race started, for the app to load. Returned once. */
	public function takeCar(): ?string
	{
		[$car, $this->chosenCar] = [$this->chosenCar, null];

		return $car;
	}

	/**
	 * The rivals of the level a race started on, for the app to dress. Returned once.
	 * @return list<array{car: ?string, paint: ?string, tint: ?string}>|null One entry for each rival, with null for
	 *         whatever the level leaves to the game. An empty list for a race without rivals.
	 */
	public function takeRivals(): ?array
	{
		[$rivals, $this->chosenRivals] = [$this->chosenRivals, null];

		return $rivals;
	}

	private function go(string $screen, int $focus = 0): void
	{
		$this->screen = $screen;
		$this->focus = max(0, min($focus, count($this->rows()) - 1));
		$this->entered = $this->quiet = $this->clock;
		$this->dusk = null;
	}

	/** The rows of the current screen: menu items, or the selection screen's selectors by name. */
	private function rows(): array
	{
		if($this->screen === 'select')
			return $this->event === 'journey' ? ['car', 'track', 'start'] : ['car', 'track', 'laps', 'rival', 'start'];
		// A spectator only watches the drivers choose.
		if($this->screen === 'garage') return $this->garage['side'] ?? null ? ['car', 'ready'] : [];

		return self::SCREENS[$this->screen]['items'] ?? [];
	}

	private function move(int $by): void
	{
		$count = count($this->rows());
		if($count) $this->focus = ($this->focus + $by + $count) % $count;
	}

	/** Step the focused selector's value. */
	private function change(int $by): void
	{
		if($this->screen === 'garage')
		{
			// Left and right change the car from either row. A new car is a new choice, to confirm again.
			if(!$this->rows()) return;
			$this->focus = 0;
			$this->car = ($this->car + $by + count($this->cars)) % count($this->cars);
			$this->chosenCar = $this->cars[$this->car]['id'];
			$this->garageReady = false;
			$this->nudge['garage'] = [$by, $this->clock];

			return;
		}

		if($this->screen !== 'select') return;
		$row = $this->rows()[$this->focus];
		$wrap = static fn(int $value, int $count): int => ($value + $by + $count) % $count;
		match($row) {
			'car' => $this->car = $wrap($this->car, count($this->cars)),
			'track' => $this->event === 'journey' ? $this->route = $wrap($this->route, max(1, count($this->tracks['journeys'])))
				: $this->track = $wrap($this->track, max(1, count($this->tracks['circuits']))),
			'laps' => $this->laps = $wrap($this->laps, count(self::LAPS)),
			'rival' => $this->rival = $wrap($this->rival, count(self::RIVALS)),
			default => null,
		};
		if($row !== 'start') $this->nudge[$row] = [$by, $this->clock];
	}

	private function confirm(Session $session): void
	{
		if($this->screen === 'logo') { $this->dawn(); return; }
		if($this->screen === 'attract') { $this->stopDemo($session); $this->dawn(); return; }
		// Input while the title fades to the demo brings it back up.
		if($this->screen === 'title' && $this->dusk !== null) { $this->dusk = null; return; }
		if($this->screen === 'title') { $this->go('main'); return; }
		$row = $this->rows()[$this->focus] ?? null;

		// On the car selection screen, confirming anywhere says the car is chosen; again takes it back.
		if($this->screen === 'garage')
		{
			if($row === null) return;
			$this->garageReady = !$this->garageReady;
			$this->focus = $this->garageReady ? 1 : 0;

			return;
		}

		if($this->screen === 'select')
		{
			if($row !== 'start') { $this->move(1); return; }
			$track = $this->choice();

			if(!isset($track['file'])) { $this->message = 'NO TRACKS TO RACE ON'; $this->flash = $this->clock; return; }

			$this->chosenCar = $this->cars[$this->car]['id'];
			$rival = array_keys(self::RIVALS)[$this->rival];
			// The level says who the rivals are. With none of its own it gets one of the game's choosing, and a
			// level that lists no rivals is raced alone whatever the selector says.
			$rivals = $this->event === 'journey' || $rival === '' ? [] : array_slice($track['rivals'] ?? [['car' => null, 'paint' => null, 'tint' => null]], 0, Session::MAX_RIVALS);
			$this->chosenRivals = $rivals;
			$this->launching = $this->event === 'journey' ? ['kind' => 'journey', 'level' => $track['id']]
				: ['kind' => 'circuit', 'level' => $track['id'], 'laps' => self::LAPS[$this->laps]];
			// The level is a sandbox save with its road already surveyed, so starting it is a load.
			$this->launch = new MenuLaunch(['save' => $track['file']] + ($this->event === 'journey' ? ['event' => 'journey']
				: ['event' => 'circuit', 'laps' => self::LAPS[$this->laps], 'rival' => $rivals ? $rival : null, 'rivals' => count($rivals)]));
			$this->settle = self::SETTLE;
			$this->message = '';
			$session->paused = false;
			$this->go('loading');
			$this->announce();

			return;
		}

		if(isset($row['event'])) $this->event = $row['event'];

		switch($row['go'] ?? null)
		{
			case 'deliver':
				$this->event = 'delivery';
				$this->launch = new MenuLaunch(['event'=>'delivery','preset'=>$row['preset'],'twoGoals'=>$row['twoGoals'] ?? false]);
				$this->chosenRivals = [];
				$this->settle = self::SETTLE;
				$this->message = $row['label'];
				$session->paused = false;
				$this->go('loading');
				$this->announce();
				break;
			case 'lab':
				// The sandbox as it always was, with the Lab open beside it.
				$session->paused = false;
				$this->hide();
				($this->page)('lab');
				break;
			case 'lobby': $this->go('lobby'); ($this->page)('online'); break;
			case 'online': ($this->page)('online'); break;
			case 'back': $this->back(); break;
			case null: break;
			default: $this->go($row['go']);
		}
	}

	/** Show the title with its entrance, from black: after the SEAN MORRIS card, and after the demo. */
	private function dawn(): void
	{
		$this->go('title');
		$this->dawn = $this->clock;
	}

	/** Swap the demo in for the player's own take and play it from the start, under black until its world shows. */
	private function startDemo(Session $session): void
	{
		if($session->demo->recording || $session->demo->playhead !== null) { $this->dawn(); return; }

		try
		{
			if($this->attract === null)
			{
				$assets = dirname(__DIR__) . '/assets/';
				$demo = json_decode(gzdecode(file_get_contents($assets . self::DEMO)), true, 72, JSON_THROW_ON_ERROR);
				$level = file_get_contents($assets . $demo['level']);
				$demo['worlds'] = [json_decode(str_ends_with($demo['level'], '.gz') ? gzdecode($level) : $level, true, 72, JSON_THROW_ON_ERROR)];
				$this->attract = DemoTape::import(json_encode($demo, JSON_THROW_ON_ERROR));
			}
		}
		catch(\Throwable $error)
		{
			error_log('The title demo could not be read: ' . $error->getMessage());
			$this->noDemo = true;
			$this->dawn();

			return;
		}

		$this->kept = $session->demo;
		$session->demo = $this->attract;
		$this->attract->playhead = 0.;
		$this->attract->held = false;
		$session->paused = true;
		$this->lit = null;
		$this->go('attract');
		// The page shows the speedometer, the map's markers and the race readouts over the demo.
		($this->page)('front-menu:demo');
	}

	/** Stop the demo and give the player's own take back. */
	/**
	 * The race lobby opened without the menu's doing, as from a challenge or ghost link. The menu waits on its
	 * multiplayer screen, where no demo starts: a demo playing under the lobby would refuse the race.
	 * @param Session $session The sandbox.
	 * @return void
	 */
	public function lobbyOpened(Session $session): void
	{
		if(!$this->shown || $this->launch !== null || $this->screen === 'lobby') return;
		$this->stopDemo($session);
		$this->go('lobby');
	}

	/**
	 * An online race was left and the sandbox put back as it was. A race that started from the Multiplayer screen
	 * goes back to that screen, so the lobby keeps the menu's wallpaper behind it and not the sandbox.
	 * @param Session $session The sandbox.
	 * @return void
	 */
	public function raceLeft(Session $session): void
	{
		if(!$this->raceFromLobby || $this->shown || $session->trial !== null) return;

		$this->open($session, 'lobby');
	}

	/**
	 * Show, update or take down the car selection screen before an online match.
	 * @param array|null $state 'side', 'names', 'seconds' and the other side's 'picks', as for $garage; null to take
	 *        the screen down.
	 * @param Session $session The sandbox.
	 * @param string $car The local driver's car as the screen opens.
	 * @return void
	 */
	public function garage(?array $state, Session $session, string $car): void
	{
		if($state === null)
		{
			if($this->garage === null) return;
			$this->garage = null;
			if($this->beforeGarage === null || $session->trial !== null)
			{
				$this->raceFromLobby = $session->trial !== null && $this->beforeGarage === 'lobby';
				$this->hide();
			}
			else $this->go($this->beforeGarage);

			return;
		}

		$opening = $this->garage === null;
		$this->garage = $state;
		if(!$opening) return;

		$this->stopDemo($session);
		$this->beforeGarage = $this->shown ? $this->screen : null;
		$this->garageReady = false;
		$index = array_search($car, array_column($this->cars, 'id'), true);
		if($index !== false) $this->car = $index;
		if(!$this->shown) { $this->shown = true; ($this->page)('front-menu:on'); }
		$this->go('garage');
	}

	/**
	 * The local driver's choice on the car selection screen, for the other driver's game.
	 * @return array{car: string, ready: bool}|null Null when the screen is down or the viewer only watches.
	 */
	public function garagePick(): ?array
	{
		if($this->garage === null || $this->garage['side'] === null) return null;

		return ['car' => $this->cars[$this->car]['id'], 'ready' => $this->garageReady];
	}

	private function stopDemo(Session $session): void
	{
		if($this->kept === null) return;
		$this->attract->playhead = null;
		$session->demo = $this->kept;
		$this->kept = null;
		$session->paused = true;
		($this->page)('front-menu:on');
	}

	private function back(): void
	{
		$from = $this->screen;
		if($from === 'garage') { if($this->garageReady) { $this->garageReady = false; $this->focus = 0; } return; }
		if($from === 'select' && $this->focus > 0) {
			$this->move(-1);
			return;
		}

		$to = $from === 'select' ? 'single' : (self::SCREENS[$from]['back'] ?? null);
		if($to === null) return;
		// Return to the row that led here.
		$this->go($to, match(true) { $from === 'delivery' => 2, $from === 'lobby' => 1, $from === 'select' && $this->event === 'journey' => 1, default => 0 });
	}

	/**
	 * Read the keys, pad and pointer, and move the launch on.
	 * @param array $pad The page's pad as menu buttons: up, down, left, right, confirm, back, Start.
	 * @return bool Whether the canvas needs drawing again, which is always while the menu shows.
	 */
	public function update(Engine $engine, Session $session, float $elapsed, array $pad = []): bool
	{
		if(!$this->shown) return false;
		// The card plays while the game starts, when frames can be slow or stall. Its clock steps a fifteenth of a
		// second at most, so a long frame slows the glint instead of skipping it.
		$dt = min($this->screen === 'logo' ? 1 / 15 : .25, max(0., $elapsed));
		$this->clock += $dt;
		$frame = $engine->input->uiFrame(false, true);
		$this->theme = (string)($frame['theme'] ?? 'keyboard');

		if($this->launch !== null)
		{
			$packet = $this->launch->advance($session, $dt);
			if($packet !== null) $this->pending[] = $packet;

			if($this->launch->done)
			{
				// From here the level's finished runs count. A circuit counts while its course stays as it started.
				if($this->launching !== null)
				{
					$session->timedRun = $this->launching
						+ ($this->launching['kind'] === 'circuit' ? ['signature' => $session->course->signature()] : []);
					$this->launching = null;
				}

				// The cars are placed. The screen lifts once the scene has drawn the land a few times.
				if($this->settle <= 0) {
					$this->launch = null;
					$this->raced = true;
					$session->parkForJourneyShow = $this->event === 'journey';
					$this->hide();
				}
			}
			elseif($this->launch->error !== null)
			{
				$this->message = $this->launch->error;
				$this->flash = $this->clock;
				$this->launch = null;
				// Back on the selection screen with Start focused, where the reason shows.
				$this->go($this->event === 'delivery' ? 'delivery' : 'select', 99);
				$session->paused = true;
			}

			return true;
		}

		// A race agreed in the lobby starts without the menu.
		if($session->trial !== null && $this->screen !== 'garage')
		{
			$this->raceFromLobby = $this->screen === 'lobby';
			$session->paused = false;
			$this->hide();

			return true;
		}

		// The pictures are built while the menu waits, but not under the card, which needs its frames.
		if(!in_array($this->screen,['lobby','delivery','logo','attract','garage'],true)) $this->buildPictures($elapsed);
		if($this->screen === 'logo' && $this->clock - $this->entered >= self::CARD) $this->dawn();
		$this->attractMode($session);
		// The card, the title and the demo take any key, button or click.
		$opening = in_array($this->screen, ['logo', 'title', 'attract'], true);

		$down = [];
		foreach(['up', 'down', 'left', 'right', 'confirm', 'back'] as $i => $name)
			if(!empty($frame['buttons'][$name]) || (is_numeric($pad[$i] ?? null) && $pad[$i] >= .5)) $down[$name] = true;
		// SDL calls Start "pause". On the title screen it activates the prompt once, just like A.
		if($opening && (!empty($frame['buttons']['pause']) || ($pad[6] ?? 0) >= .5)) $down['confirm'] = true;
		// A button that opened the menu must be let go before it counts here.
		$this->blocked = array_intersect_key($this->blocked ?? $down, $down);
		$pressed = [];

		foreach(array_diff_key($down, $this->blocked) as $name => $_)
		{
			$held = $this->held[$name] ?? null;
			$repeats = !in_array($name, ['confirm', 'back'], true);
			if($held === null || ($repeats && $this->clock - $held[0] > ($held[1] ? .13 : .38)))
			{
				$this->held[$name] = [$this->clock, $held === null ? 0 : $held[1] + 1];
				$pressed[] = $name;
			}
		}

		$this->held = array_intersect_key($this->held, $down);
		$anyKey = false;

		foreach($frame['events'] as $event)
		{
			if(($event['type'] ?? '') === 'key' && !($event['repeat'] ?? false)) $anyKey = true;
			if(($event['type'] ?? '') !== 'pointer') continue;
			// Canvas pixels to the menu's page.
			$scale = min($this->size[0] / MenuArt::WIDTH, $this->size[1] / MenuArt::HEIGHT);
			$x = ($event['x'] - ($this->size[0] - MenuArt::WIDTH * $scale) / 2) / $scale;
			$y = ($event['y'] - ($this->size[1] - MenuArt::HEIGHT * $scale) / 2) / $scale;
			$press = ($event['action'] ?? '') === 'down';
			if($opening) { if($press) $pressed[] = 'confirm'; continue; }

			foreach($this->hits as $hit)
			{
				if(abs($x - $hit['x']) > $hit['w'] / 2 || abs($y - $hit['y']) > $hit['h'] / 2) continue;
				$this->focus = $hit['index'];
				// A press on either end of a selector changes its value. Anywhere else chooses the row.
				if($press && $hit['selector'] && abs($x - $hit['x']) > $hit['w'] * .22) $this->change($x > $hit['x'] ? 1 : -1);
				elseif($press) $pressed[] = 'confirm';
				break;
			}
		}

		if($anyKey || $pressed) $this->quiet = $this->clock;
		if($opening && ($anyKey || $pressed)) $pressed = ['confirm'];

		foreach(array_unique($pressed) as $name)
		{
			match($name) {
				'up' => $this->move(-1), 'down' => $this->move(1), 'left' => $this->change(-1), 'right' => $this->change(1),
				'confirm' => $this->confirm($session), 'back' => $this->back(),
			};
			if(!$this->shown) { $engine->input->suppressHeldUi(); break; }
		}

		$this->announce();

		return true;
	}

	/** Tell the page what is focused, for a screen reader. The canvas has no text of its own. */
	private function announce(): void
	{
		if(!$this->shown) return;
		$row = $this->rows()[$this->focus] ?? null;
		$text = match(true) {
			$this->screen === 'logo' => 'Sean Morris.',
			$this->screen === 'attract' => 'Demo. Press any key to return to the title.',
			$this->screen === 'title' => 'Cruisin PHP. Press any key or press Start on your controller.',
			$this->screen === 'loading' => 'Loading.',
			$this->screen === 'garage' => $this->garageSaid(),
			$this->screen === 'select' => match($row) {
				'car' => 'Car: ' . $this->cars[$this->car]['said'],
				'track' => ($this->event === 'journey' ? 'Route: ' : 'Track: ') . ucwords(strtolower($this->choice()['name'])),
				'laps' => 'Laps: ' . self::LAPS[$this->laps], 'rival' => ucfirst(strtolower(array_values(self::RIVALS)[$this->rival])),
				default => $this->event === 'journey' ? 'Start journey' : 'Start race' },
			default => ucwords(strtolower((self::SCREENS[$this->screen]['banner'] ?? '') . ': ' . ($row['label'] ?? ''))),
		};
		if($text === $this->announced) return;
		$this->announced = $text;
		($this->page)('announce:' . $text);
	}

	/**
	 * A level with what its save says about it. A save is read the first time its level is wanted. One that will
	 * not read shows as a level without a picture.
	 */
	private function level(bool $journey, int $index): ?array
	{
		$level = $this->tracks[$journey ? 'journeys' : 'circuits'][$index] ?? null;

		if($level === null) return null;

		if(!isset($this->described[$level['file']]))
		{
			try { $this->described[$level['file']] = MenuLevels::describe($level, $journey); }
			catch(\Throwable) { $this->described[$level['file']] = []; }
		}

		return $level + $this->described[$level['file']] + ['miles' => 0., 'first' => '', 'landscapes' => 1];
	}

	/** The chosen circuit, or the chosen journey on the journey screen. */
	private function choice(): array
	{
		$journey = $this->event === 'journey';

		return $this->level($journey, $journey ? $this->route : $this->track) ?? ['name' => 'NO TRACKS', 'miles' => 0., 'first' => '', 'landscapes' => 0];
	}

	/**
	 * Work on the picture of the level being shown, then on those either side of it, so stepping through the
	 * levels finds each picture ready. It starts as soon as the menu is up, before the selection screen is reached.
	 * Six tenths of each frame goes to it: 10 ms at sixty frames a second, and up to 120 ms when frames come far
	 * apart, as they do in a window that is covered.
	 */
	private function buildPictures(float $elapsed): void
	{
		$journey = $this->event === 'journey';
		$levels = $this->tracks[$journey ? 'journeys' : 'circuits'];
		$count = count($levels);

		if(!$count) return;

		$at = $journey ? $this->route : $this->track;
		$deadline = hrtime(true) + (int)(max(6., min(120., $elapsed * 600.)) * 1e6);

		foreach(array_unique([$at, ($at + 1) % $count, ($at - 1 + $count) % $count]) as $index)
		{
			$level = $this->level($journey, $index);

			if(!isset($level['picture'])) continue;

			$file = $level['file'];

			$this->pictures[$file] ??= ['relief' => new MenuRelief($level['picture']), 'data' => null, 'ranges' => [], 'mesh' => null, 'fresh' => false, 'shown' => $this->clock];

			if($index === $at) $this->pictures[$file]['shown'] = $this->clock;

			$relief = $this->pictures[$file]['relief'];

			if($relief->finished()) continue;

			$block = $relief->advance(max(0., ($deadline - hrtime(true)) / 1e6));

			if($block !== null) [$this->pictures[$file]['data'], $this->pictures[$file]['ranges'], $this->pictures[$file]['fresh']] = [$block[0], $block[1], true];

			// One picture at a time: the nearest is finished before the next is begun.
			if(!$relief->finished()) break;
		}

		// Let go of the pictures looked at longest ago.
		while(count($this->pictures) > self::PICTURES)
		{
			$stale = null;

			foreach($this->pictures as $file => $picture) if($stale === null || $picture['shown'] < $this->pictures[$stale]['shown']) $stale = $file;

			$this->pictures[$stale]['mesh']?->close();
			unset($this->pictures[$stale]);
		}
	}

	/** How far a part of the current screen has come in, 0 to 1, with later parts a little behind. */
	private function appear(float $order): float
	{
		if($this->reduced) return 1.;
		$t = max(0., min(1., ($this->clock - $this->entered - $order * .035) / .26));

		return 1 - (1 - $t) ** 3;
	}

	/** Queue a box that slides in from the right as it appears. */
	private function box(array $box, float $k = 1.): void
	{
		$this->art->box(['x' => $box['x'] + (1 - $k) * 44, 'alpha' => $k * ($box['alpha'] ?? 1.)] + $box);
	}

	private function shape(int $kind, float $x, float $y, float $w, float $h, float $k = 1., array $options = []): void
	{
		$this->art->shape($kind, $x + (1 - $k) * 44, $y, $w, $h, ['alpha' => $k * ($options['alpha'] ?? 1.)] + $options);
	}

	private function text(string $text, float $x, float $y, float $size, float $k = 1., array $options = []): void
	{
		$this->art->text($text, $x + (1 - $k) * 44, $y, $size, ['alpha' => $k * ($options['alpha'] ?? 1.)] + $options);
	}

	/**
	 * A slanted button, red while focused and navy otherwise.
	 * @param array $o x, y, w, h and label, with any of: index (its row, for the pointer), id, focused, selector
	 *        (arrows at both ends), chevrons, size, k, border, radius.
	 */
	private function button(array $o): void
	{
		$focused = $o['focused'] ?? false; $k = $o['k'] ?? 1.; [$x, $y, $w, $h] = [$o['x'], $o['y'], $o['w'], $o['h']];
		$pulse = $focused && !$this->reduced ? 1 + .02 * sin($this->clock * 5) : 1.;
		$this->box(['x' => $x, 'y' => $y, 'w' => $w * $pulse, 'h' => $h, 'fill' => $focused ? MenuArt::RED : MenuArt::NAVY, 'focus' => $focused ? 1. : 0.,
			'border' => $o['border'] ?? 6., 'radius' => $o['radius'] ?? 11.,
			'glints' => $w > 380 ? [[.27, -1, $focused ? 62 : 44, $focused ? 1. : .5], [.76, -1, 40, $focused ? .8 : .4], [.32, 1, 50, $focused ? .9 : .45], [.70, 1, 40, $focused ? .7 : .3]]
				: [[.62, -1, $focused ? 40 : 28, $focused ? .9 : .45], [.36, 1, 30, $focused ? .7 : .35]]], $k);
		if(isset($o['index'])) $this->hits[] = ['index' => $o['index'], 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'selector' => $o['selector'] ?? false];
		$nudge = $this->nudge[$o['id'] ?? ''] ?? null;
		$push = $nudge && !$this->reduced ? max(0., 1 - ($this->clock - $nudge[1]) / .18) : 0.;

		if($o['selector'] ?? false) foreach([-1, 1] as $dir)
		{
			$size = $h * .42 * ($focused ? 1.1 : 1.);
			$this->shape(MenuArt::TRIANGLE, $x + $dir * ($w / 2 - $h * ($h < 40 ? .85 : .95)) + ($push && $nudge[0] === $dir ? $dir * $push * 6 : 0), $y,
				$size * 1.1, $size * 1.5, $k, ['dir' => (float)$dir, 'alpha' => $focused ? 1. : .8]);
		}

		$size = $o['size'] ?? $h * .5; $marks = !empty($o['chevrons']);
		$mark = $marks ? $size * 1.25 : 0.; $gap = $marks ? $size * .45 : 0.;
		if($marks) $this->shape(MenuArt::CHEVRONS, $x - ($this->art->measure($o['label'], $size) + $gap) / 2, $y, $mark, $size * .82, $k);
		$this->text($o['label'], $x + ($mark + $gap) / 2, $y, $size, $k, ['alpha' => $focused ? 1. : .94]);
	}

	/** The small logo, the two rules across the page and the banner naming the screen. */
	private function header(string $banner): void
	{
		$k = $this->appear(0);
		$this->art->picture('logo', 56 - (1 - $k) * 30, 9, 226, $k);
		$this->box(['x' => 640., 'y' => 102., 'w' => 1248., 'h' => 3.2, 'kind' => MenuArt::RULE, 'fill' => MenuArt::CLEAR, 'border' => 3.2, 'fade' => .12, 'shadow' => 0.,
			'glints' => [[.11, 0, 70, .7], [.52, 0, 90, .8], [.84, 0, 60, .6]], 'alpha' => $k]);
		$this->box(['x' => 640., 'y' => 662., 'w' => 1248., 'h' => 3.2, 'kind' => MenuArt::RULE, 'fill' => MenuArt::CLEAR, 'border' => 3.2, 'fade' => .12, 'shadow' => 0.,
			'glints' => [[.2, 0, 60, .6], [.47, 0, 80, .7], [.9, 0, 60, .6]], 'alpha' => $k]);
		$k = $this->appear(1);
		$this->box(['x' => 966., 'y' => 51., 'w' => 532., 'h' => 64., 'fill' => MenuArt::RED, 'border' => 7., 'radius' => 12., 'glints' => [[.62, -1, 60, 1.], [.58, 1, 56, .9]]], $k);
		$this->shape(MenuArt::CHEVRONS, 966 - ($this->art->measure($banner, 34) + 15) / 2, 51, 42, 28, $k);
		$this->text($banner, 966 + (42 + 15) / 2, 51, 34, $k);
	}

	/** What each control does, drawn for the device in use: key caps, or a pad's cross and face buttons. */
	private function hints(): void
	{
		if($this->theme === 'touch') return;
		$k = $this->appear(8); $y = 688.; $pad = $this->theme !== 'keyboard';
		$entries = match($this->screen) {
			'select' => ['move' => 'MOVE', 'change' => 'CHANGE', 'confirm' => 'SELECT', 'back' => 'BACK'],
			'garage' => $this->rows() ? ['change' => 'CHANGE CAR', 'confirm' => $this->garageReady ? 'CHANGE YOUR MIND' : 'READY'] : [],
			default => ['move' => 'MOVE', 'confirm' => 'SELECT', 'back' => 'BACK'],
		};
		if(!$entries) return;
		// One cross covers moving and changing on a pad.
		if($pad && isset($entries['change'])) { unset($entries['change']); $entries['move'] = 'MOVE AND CHANGE'; }
		$keys = ['move' => 'UP DOWN', 'change' => 'LEFT RIGHT', 'confirm' => 'ENTER', 'back' => 'ESC'];
		$parts = [];
		$total = -54.;

		foreach($entries as $id => $label)
		{
			$glyph = $pad ? 30. : $this->art->measure($keys[$id], 10) + 18;
			$parts[] = [$id, $label, $glyph];
			$total += $glyph + 12 + $this->art->measure($label, 15) + 54;
		}

		$x = 640 - $total / 2;

		foreach($parts as [$id, $label, $glyph])
		{
			if(!$pad)
			{
				$this->shape(MenuArt::KEY, $x + $glyph / 2, $y, $glyph, 23, $k);
				$this->text($keys[$id], $x + $glyph / 2, $y, 10, $k, ['color' => [.2, .1, .26]]);
			}
			elseif($id === 'move') $this->shape(MenuArt::PAD, $x + 15, $y, 24, 24, $k);
			else $this->shape(MenuArt::FACE, $x + 15, $y, 28, 28, $k, ['dir' => $id === 'confirm' ? 0. : 1.]);
			$this->text($label, $x + $glyph + 12, $y, 15, $k, ['align' => 'left']);
			$x += $glyph + 12 + $this->art->measure($label, 15) + 54;
		}
	}

	/** A column of buttons on the left, with the focused one's description below. */
	private function menuScreen(array $screen): void
	{
		$this->header($screen['banner']);
		$fourRows = count($screen['items']) === 4;
		$y = $fourRows ? 188. : (count($screen['items']) === 2 ? 290. : 240.);

		foreach($screen['items'] as $index => $item)
		{
			$focused = $this->focus === $index; $small = $item['small'] ?? false;
			$h = $small ? 56. : ($fourRows ? 72. : 80.);
			$this->button(['index' => $index, 'x' => 352. + ($focused ? 16 : 0) - ($small ? 44 : 0), 'y' => $y + $h / 2, 'w' => $small ? 440. : 590., 'h' => $h,
				'label' => $item['label'], 'focused' => $focused, 'size' => $small ? 23. : 34., 'k' => $this->appear(2 + $index), 'chevrons' => $focused]);
			$y += $h + ($fourRows ? 17. : 26.);
		}

		$note = $screen['items'][$this->focus]['note'] ?? []; $k = $this->appear(6);
		$this->box(['x' => 352., 'y' => 588., 'w' => 590., 'h' => 66., 'fill' => MenuArt::NAVY, 'border' => 4., 'radius' => 9., 'alpha' => .92, 'glints' => [[.8, -1, 34, .45]]], $k);
		foreach($note as $i => $line) $this->text($line, 352, 588 + ($i - (count($note) - 1) / 2) * 23, 14, $k);
	}

	/**
	 * Who the level's rivals are, as the app will dress them: the car and the color each one races in.
	 * @param array $track The chosen circuit.
	 * @return list<array{string, array{float,float,float}}> A short car name and an sRGB paint color for each rival.
	 */
	private function rivals(array $track): array
	{
		$byId = array_column($this->cars, null, 'id');
		$player = $this->cars[$this->car]['id'];
		$rgb = static fn(string $hex): array => [hexdec(substr($hex, 1, 2)) / 255, hexdec(substr($hex, 3, 2)) / 255, hexdec(substr($hex, 5, 2)) / 255];
		$field = [];

		// A level that names no rivals gets one of the game's choosing.
		foreach(array_slice($track['rivals'] ?? [['car' => null, 'paint' => null]], 0, Session::MAX_RIVALS) as $index => $rival)
		{
			$id = MenuLevels::rivalCar(array_keys($byId), $player, $index, $rival['car'] ?? null);
			$car = $byId[$id] ?? null;

			if($car === null) continue;

			// The level's color for this rival, else the color the player gave that model, else the car's own.
			$color = isset($rival['paint']) ? $rgb($rival['paint']) : (isset($this->paints[$id]) ? array_slice($this->paints[$id], 4, 3)
				: ($car['paint'] !== null ? $rgb($car['paint']) : MenuArt::CREAM));
			$field[] = [$car['name'], $color];
		}

		return $field;
	}

	/**
	 * Show the level's rivals beside the rival selector: a chip in each one's paint and its car's name. When the
	 * names would not fit, the chips stand alone with a count.
	 */
	private function roster(array $track, float $x, float $y, float $k): void
	{
		$field = $this->rivals($track);

		if(!$field) return;

		// The names run no further right than before the selectors were widened to Start's ends.
		[$size, $chip, $gap, $room] = [12., 13., 12., 1240. - $x];
		$width = $this->art->measure('VS', $size) + $gap;

		foreach($field as [$name]) $width += $chip + 5 + $this->art->measure($name, $size) + $gap;

		$named = $width - $gap <= $room;
		$this->text('VS', $x, $y, $size, $k, ['align' => 'left', 'alpha' => .8]);
		$pen = $x + $this->art->measure('VS', $size) + $gap;

		foreach($field as $index => [$name, $color])
		{
			// With no names the chips sit closer, and whatever does not fit is left to the count.
			if(!$named && $pen + $chip > $x + $room - 70) { $this->text('+' . (count($field) - $index), $pen, $y, $size, $k, ['align' => 'left']); return; }

			$this->shape(MenuArt::DISK, $pen + $chip / 2, $y, $chip, $chip, $k, ['color' => $color]);
			$pen += $chip + 5;

			if($named)
			{
				$this->text($name, $pen, $y, $size, $k, ['align' => 'left']);
				$pen += $this->art->measure($name, $size) + $gap;
			}
		}

		if(!$named) $this->text(count($field) . ' RIVALS', $pen + 4, $y, $size, $k, ['align' => 'left']);
	}

	/**
	 * The car and track pictures, their selectors, the race settings and Start.
	 * @param int $carPicture Texture of the car on its turntable.
	 * @param int $trackPicture Texture of the track's relief.
	 */
	private function selectScreen(int $carPicture, int $trackPicture): void
	{
		$journey = $this->event === 'journey'; $rows = $this->rows(); $focus = $rows[$this->focus];
		$this->header($journey ? 'JOURNEY' : 'SINGLE RACE');

		foreach([[self::CAR_PANEL, 'CAR', $carPicture, 2], [self::TRACK_PANEL, $journey ? 'ROUTE' : 'TRACK', $trackPicture, 3]] as [$panel, $label, $picture, $order])
		{
			$k = $this->appear($order);
			$this->box($panel + ['kind' => MenuArt::PANEL, 'fill' => MenuArt::PLUM, 'border' => 4.6, 'radius' => 10., 'cut' => 30.,
				'picture' => [$picture, -$panel['w'] / 2 + self::INSET, -$panel['h'] / 2 + self::HEAD, $panel['w'] / 2 - self::INSET, $panel['h'] / 2 - self::INSET],
				'glints' => [[.72, -1, 46, .55], [.24, 1, 40, .45]]], $k);
			$this->text($label, $panel['x'], $panel['y'] - $panel['h'] / 2 + self::HEAD / 2 + 2, 17, $k);
		}

		$car = $this->cars[$this->car]; $track = $this->choice();
		$row = static fn(string $id): int => (int)array_search($id, $rows, true);
		$this->button(['id' => 'car', 'index' => $row('car'), 'x' => 367., 'y' => 463., 'w' => 620., 'h' => 50., 'label' => $car['name'], 'focused' => $focus === 'car',
			'selector' => true, 'size' => 27., 'k' => $this->appear(4)]);
		// A long name is set smaller, to fit between the selector's arrows.
		$this->button(['id' => 'track', 'index' => $row('track'), 'x' => 983., 'y' => 463., 'w' => 496., 'h' => 50., 'label' => $track['name'], 'focused' => $focus === 'track',
			'selector' => true, 'size' => strlen($track['name']) > 22 ? 16. : (strlen($track['name']) > 13 ? 19. : 25.), 'k' => $this->appear(5)]);
		$this->text($car['by'] === null ? $car['full'] : $car['full'] . ' • MODEL BY ' . $car['by'], 367, 517, 13, $this->appear(6), ['alpha' => .9]);
		$best = $journey ? null : $this->times()->circuit((string)($track['id'] ?? ''), self::LAPS[$this->laps]);
		$this->text($journey ? 'STARTS IN ' . $track['first'] . ' • ' . $track['landscapes'] . ' LANDSCAPES'
			: 'CIRCUIT • ' . number_format($track['miles'], 1) . ' MI' . ($best === null ? '' : ' • BEST ' . BestTimes::clock($best)),
			983, 517, $journey ? 13 : 15, $this->appear(6));

		[$start, $short, $row2] = [['x' => 637., 'y' => 617., 'w' => 540., 'h' => 61.], 36., 562.];

		if(!$journey)
		{
			// The laps and rival selectors' outer ends lie on the lines of Start's slanted ends, and they meet between.
			// A slanted box's width is across its widest, so an end at the middle of its height sits in from that.
			$end = static fn(float $side, float $y, float $h): float => $start['x'] + $side * ($start['w'] / 2 - MenuArt::SLANT * $start['h'] / 2)
				+ MenuArt::SLANT * ($start['y'] - $y) + $side * MenuArt::SLANT * $h / 2;
			[$left, $meet, $right] = [$end(-1., $row2, $short), 614., $end(1., $row2, $short)];
			$laps = self::LAPS[$this->laps];
			$this->button(['id' => 'laps', 'index' => $row('laps'), 'x' => ($left + $meet + 1) / 2, 'y' => $row2, 'w' => $meet + 1 - $left, 'h' => $short,
				'label' => $laps . ($laps === 1 ? ' LAP' : ' LAPS'), 'focused' => $focus === 'laps', 'selector' => true, 'size' => 15., 'k' => $this->appear(7),
				'border' => 4., 'radius' => 8.]);
			$this->button(['id' => 'rival', 'index' => $row('rival'), 'x' => ($meet - 1 + $right) / 2, 'y' => $row2, 'w' => $right - $meet + 1, 'h' => $short,
				'label' => array_values(self::RIVALS)[$this->rival], 'focused' => $focus === 'rival', 'selector' => true, 'size' => 15., 'k' => $this->appear(7.5),
				'border' => 4., 'radius' => 8.]);

			if(array_keys(self::RIVALS)[$this->rival] !== '') $this->roster($track, $right + 23., $row2, $this->appear(7.5));
		}

		$this->button(['id' => 'start', 'index' => $row('start'), 'x' => $start['x'], 'y' => $start['y'], 'w' => $start['w'], 'h' => $start['h'], 'label' => $journey ? 'START JOURNEY' : 'START RACE',
			'focused' => $focus === 'start', 'size' => 35., 'k' => $this->appear(8), 'border' => 7., 'radius' => 12.]);
		if($this->message !== '') $this->text($this->message, 1090, 617, 12, 1., ['alpha' => max(0., min(1., 4 - ($this->clock - $this->flash)))]);
	}

	/** What a screen reader hears on the car selection screen. */
	private function garageSaid(): string
	{
		$side = $this->garage['side'] ?? null;
		if($side === null) return 'The drivers are choosing their cars.';
		$car = $this->cars[$this->car]['said'];

		return $this->garageReady ? "Ready in the $car. Confirm again to change your mind." : "Choose your car: $car. Confirm when ready.";
	}

	/** The two drivers' choices side by side: the host's on the left and the guest's on the right. */
	private function garageScreen(bool $reducedMotion): void
	{
		$this->header('CHOOSE YOUR CAR');
		$mine = $this->garage['side'] ?? null;
		$names = $this->garage['names'] ?? ['HOST', 'GUEST'];
		$panel = self::GARAGE_PANEL;
		$size = [max(16, (int)round(($panel['w'] - 2 * self::INSET) * $this->art->scale())),
			max(16, (int)round(($panel['h'] - self::HEAD - self::INSET) * $this->art->scale()))];
		$bothReady = true;

		foreach(['left' => 0, 'right' => 1] as $side => $order)
		{
			$local = $side === $mine;
			$pick = $local ? ['car' => $this->cars[$this->car]['id'], 'ready' => $this->garageReady] : ($this->garage['picks'][$side] ?? null);
			$index = $pick === null ? false : array_search($pick['car'], array_column($this->cars, 'id'), true);
			$car = $index === false ? null : $this->cars[$index];
			$ready = (bool)($pick['ready'] ?? false);
			$bothReady = $bothReady && $ready;
			$x = self::GARAGE_X[$side];
			$k = $this->appear(2 + $order);
			$picture = $car === null ? 0 : $this->models->car(dirname(__DIR__) . '/assets/' . $car['id'] . '/mesh.bin.gz', ...$size,
				turn: 2.5 + ($side === 'left' ? 0. : M_PI / 3) + ($reducedMotion ? 0. : $this->clock * .42),
				paint: $local ? $this->paints[$car['id']] ?? null : $pick['paint'] ?? null,
				glass: $local ? $this->glass[$car['id']] ?? null : $pick['glass'] ?? null, slot: 'garage-' . $side);
			$this->box(['x' => $x, 'y' => $panel['y'], 'w' => $panel['w'], 'h' => $panel['h'], 'kind' => MenuArt::PANEL, 'fill' => MenuArt::PLUM, 'border' => 4.6,
				'radius' => 10., 'cut' => 30., 'picture' => [$picture, -$panel['w'] / 2 + self::INSET, -$panel['h'] / 2 + self::HEAD, $panel['w'] / 2 - self::INSET, $panel['h'] / 2 - self::INSET],
				'glints' => [[.72, -1, 46, .55], [.24, 1, 40, .45]]], $k);
			$this->text($names[$order] . ($local ? ' (YOU)' : ''), $x, $panel['y'] - $panel['h'] / 2 + self::HEAD / 2 + 2, 17, $k);
			if($car === null) $this->text('JOINING', $x, $panel['y'] + self::HEAD / 2, 22, $k, ['alpha' => .7]);
			$focused = $local && !$this->garageReady && ($this->rows()[$this->focus] ?? null) === 'car';
			$this->button(['id' => $local ? 'garage' : 'garage-' . $side, 'index' => $local ? 0 : null, 'x' => $x, 'y' => 463., 'w' => 520., 'h' => 50.,
				'label' => $car['name'] ?? '', 'focused' => $focused, 'selector' => $local && !$this->garageReady, 'size' => 25., 'k' => $this->appear(4 + $order)]);
			if($local) $this->button(['id' => 'ready', 'index' => 1, 'x' => $x, 'y' => 545., 'w' => 300., 'h' => 50., 'label' => $ready ? 'READY!' : 'READY',
				'focused' => !$ready && ($this->rows()[$this->focus] ?? null) === 'ready' || $ready, 'size' => 27., 'k' => $this->appear(6)]);
			else $this->text($car === null ? '' : ($ready ? 'READY!' : 'CHOOSING'), $x, 545., 27., $this->appear(6), ['alpha' => $ready ? 1. : .6]);
		}

		$seconds = max(0, (int)($this->garage['seconds'] ?? 0));
		$this->text('VS', 640., $panel['y'], 30., $this->appear(3));
		$this->text($bothReady ? 'BOTH READY' : 'THE RACE STARTS IN ' . $seconds, 640., 622., 20., $this->appear(7));
	}

	/**
	 * Shown over the world while the race is set up. A journey's screen also lists the player's best time to each of
	 * its destinations.
	 */
	private function loadingScreen(): void
	{
		$this->header(match($this->event) { 'delivery'=>'DELIVERY VS CPU', 'journey'=>'JOURNEY', default=>'SINGLE RACE' });
		$k = $this->appear(2);
		$destinations = $this->event === 'journey' ? $this->destinations($this->choice()) : [];
		// With a table of times beneath it, the panel moves up to make room.
		$y = $destinations ? 290. : 360.;
		$this->box(['x' => 640., 'y' => $y, 'w' => 760., 'h' => 150., 'kind' => MenuArt::PANEL, 'fill' => MenuArt::PLUM, 'border' => 4.6, 'radius' => 10., 'cut' => 30.,
			'glints' => [[.7, -1, 46, .55], [.25, 1, 40, .45]]], $k);
		$this->text($this->event === 'delivery' ? $this->message : $this->choice()['name'], 640, $y - 28, 30, $k);
		// The words stay where three dots would center them, and the dots come and go after them.
		$words = $this->launch?->message ?? 'LOADING';
		$left = 640 - $this->art->measure($words . '...', 15) / 2;
		$this->text($words, $left, $y + 28, 15, $k, ['align' => 'left']);
		$dots = $this->reduced ? 3 : (int)floor(($this->clock - $this->entered) * 2.5) % 4;
		if($dots) $this->text(str_repeat('.', $dots), $left + $this->art->measure($words, 15), $y + 28, 15, $k, ['align' => 'left']);

		if($destinations) $this->bestTimes($destinations, $this->choice(), 385., $this->appear(3));
	}

	/**
	 * A journey's destinations: its end landscapes, those no road leads on from, in the order of the network.
	 * @param array $journey The journey level, as level() describes it.
	 * @return array<string,string> Lettered landscape names by their ID in the network.
	 */
	private function destinations(array $journey): array
	{
		$names = [];

		foreach($journey['picture']['journey']['nodes'] ?? [] as $id => $node)
			if(!($node['exits'] ?? []) && is_string($node['recipe']['preset'] ?? null))
				$names[(string)$id] = MenuLevels::lettering(str_replace('-', ' ', $node['recipe']['preset']));

		ksort($names);

		return $names;
	}

	/**
	 * A table of the player's best time to each destination, beneath the loading panel.
	 * @param array<string,string> $destinations Names by ID, from destinations().
	 * @param array $journey The journey level.
	 * @param float $top The table's top edge.
	 * @param float $k How far it has appeared.
	 */
	private function bestTimes(array $destinations, array $journey, float $top, float $k): void
	{
		[$row, $head] = [34., 46.];
		$h = $head + count($destinations) * $row + 14.;
		$this->box(['x' => 640., 'y' => $top + $h / 2, 'w' => 760., 'h' => $h, 'kind' => MenuArt::PANEL, 'fill' => MenuArt::PLUM, 'border' => 4.6,
			'radius' => 10., 'cut' => 30.], $k);
		$this->text('BEST TIMES', 640, $top + $head / 2 + 2, 17, $k);
		$y = $top + $head + $row / 2;

		foreach($destinations as $id => $name)
		{
			$best = $this->times()->journey((string)($journey['id'] ?? ''), $id);
			$this->text($name, 300, $y, 15, $k, ['align' => 'left']);
			$this->text($best === null ? 'NOT YET REACHED' : BestTimes::clock($best), 980, $y, 15, $k, ['align' => 'right', 'alpha' => $best === null ? .6 : 1.]);
			$y += $row;
		}
	}

	/**
	 * The player's best times, read from the page the first time they are wanted.
	 * @return BestTimes The times.
	 */
	private function times(): BestTimes
	{
		if($this->times === null)
		{
			$kept = ($this->page)('records-load');
			$this->times = BestTimes::load(is_string($kept) ? $kept : null);
		}

		return $this->times;
	}

	/**
	 * Keep a finished run's time when it is the player's best, and have the page keep the times.
	 * @param array $run From Session::takeFinishedRuns().
	 * @return bool Whether it is a new best.
	 */
	public function recordTime(array $run): bool
	{
		if(!$this->times()->record($run)) return false;

		($this->page)('records-save:' . $this->times()->save());

		return true;
	}

	/**
	 * Draw the menu over the whole canvas.
	 * @param int $width Canvas width in pixels.
	 * @param int $height Canvas height in pixels.
	 * @param bool $reducedMotion Whether to hold the slides, pulses and turning models still.
	 */
	public function render(int $width, int $height, bool $reducedMotion = false, bool $fireworks = false, float $hudInset = 0.): void
	{
		if(!$this->shown)
		{
			if($this->curtain === null && !$fireworks) return;
			$this->art ??= new MenuArt;
			$this->art->begin($width, $height, 0.);
			if($this->curtain !== null) $this->art->veil(($this->clock - $this->curtain) / self::FADE);
			else {
				[, $top] = $this->art->corner();
				$center = MenuArt::WIDTH / 2 - $width * $hudInset / (2 * $this->art->scale());
				$this->text('Press A or Enter', $center, MenuArt::HEIGHT - $top - 28., 16.);
			}
			$this->art->flush();

			return;
		}

		$this->size = [$width, $height];
		$this->reduced = $reducedMotion;
		$this->art ??= new MenuArt;
		$this->models ??= new MenuModels($this->art->art);
		$this->art->begin($width, $height, $reducedMotion ? 0. : $this->clock);
		$pictures = [0, 0];
		if($this->screen !== 'select' || $this->event !== 'journey') $this->shownJourney = null;

		if($this->screen === 'attract')
		{
			// Over the demo's world, the small logo pulsing in the corner, and the fades from and to black. With
			// reduced motion the logo holds still between the two.
			$veil = $this->lit === null ? 1. : 1 - ($this->clock - $this->lit) / self::FADE;
			if($this->dusk !== null) $veil = max($veil, ($this->clock - $this->dusk) / self::FADE);
			$pulse = $reducedMotion ? .5 : .5 - .5 * cos(2 * M_PI * ($this->clock - $this->entered) / self::BADGE_PULSE);
			// Measured from the canvas's corner, which a wide window puts outside the page.
			[$left, $top] = $this->art->corner();
			$this->art->picture('logoSmall', $left + self::BADGE['x'], $top + self::BADGE['y'], self::BADGE['w'], self::BADGE_LOW + (1 - self::BADGE_LOW) * $pulse);
			$this->art->veil($veil);
			$this->art->flush();

			return;
		}

		if($this->screen === 'logo')
		{
			$this->art->blank();
			$this->seanCard($this->clock - $this->entered);
			$this->art->flush();

			return;
		}

		if($this->screen === 'select')
		{
			// Each model is drawn at its panel's size on the canvas.
			$size = fn(array $panel): array => [max(16, (int)round(($panel['w'] - 2 * self::INSET) * $this->art->scale())),
				max(16, (int)round(($panel['h'] - self::HEAD - self::INSET) * $this->art->scale()))];
			$file = $this->choice()['file'] ?? '';

			// A block that MenuRelief has just finished is uploaded here, where the graphics context is current.
			if($this->pictures[$file]['fresh'] ?? false)
			{
				$this->pictures[$file]['mesh']?->close();
				$this->pictures[$file]['mesh'] = new BakedMesh('', $this->pictures[$file]['data']);
				$this->pictures[$file]['fresh'] = false;
			}

			$elapsed = $this->clock;
			$yaw = .6;
			if($this->event === 'journey') {
				if($this->shownJourney !== $file || empty($this->pictures[$file]['mesh'])) {
					$this->shownJourney = $file;
					$this->journeyShownAt = $this->clock;
				}
				$elapsed -= $this->journeyShownAt;
				$yaw = 0.;
			}
			if(!$reducedMotion) $yaw += $elapsed * self::RELIEF_TURN_RATE;
			$pictures = [
				$this->models->car(dirname(__DIR__) . '/assets/' . $this->cars[$this->car]['id'] . '/mesh.bin.gz', ...$size(self::CAR_PANEL),
					turn: 2.5 + ($reducedMotion ? 0. : $this->clock * .42), paint: $this->paints[$this->cars[$this->car]['id']] ?? null, glass: $this->glass[$this->cars[$this->car]['id']] ?? null),
				$this->models->relief($this->pictures[$file]['mesh'] ?? null, $this->pictures[$file]['ranges'] ?? [], ...$size(self::TRACK_PANEL), yaw: $yaw),
			];
		}

		// The art dims toward the left on the menu screens and gives way to plum on the selection screen.
		$rate = $reducedMotion ? 1. : .12;
		$this->wash += ((in_array($this->screen, ['select', 'garage'], true) ? 1. : 0.) - $this->wash) * $rate;
		$this->side += (($this->screen === 'title' ? 0. : 1.) - $this->side) * $rate;
		// The title's entrance: the logo, then the art, then the prompt. The title fades to black before the demo.
		$since = $this->clock - $this->dawn;
		$title = $this->screen === 'title';
		if($title && $this->dusk !== null) $this->art->veil(($this->clock - $this->dusk) / self::FADE);
		// Back from a race, the screen comes up out of the black the race faded to.
		if($this->risen !== null && $this->clock - $this->risen >= self::RISE) $this->risen = null;
		if($this->risen !== null) $this->art->veil(1 - ($this->clock - $this->risen) / self::RISE);
		$this->art->backdrop($this->wash, $this->side, $title ? ($since - self::LOGO_IN) / self::ART_IN : 1.);
		$this->hits = [];

		if($title)
		{
			// The logo and the prompt sit where the title overlay has them. The logo fades in as it shrinks, faster
			// and faster until it slams into place and shakes. The prompt flickers once the art is up.
			$grow = min(1., max(0., $since / self::LOGO_IN));
			$scale = $reducedMotion ? 1. : self::ZOOM + (1 - self::ZOOM) * $grow ** 3;
			$after = ($since - self::LOGO_IN) / self::SHAKE_TIME;
			$shake = [0., 0.];
			if(!$reducedMotion && $after >= 0 && $after < 1)
			{
				// A dying wobble, out of step across and up and down so it reads as an impact, not a sway.
				$size = self::SHAKE * (1 - $after) ** 2;
				$phase = 2 * M_PI * self::SHAKE_RATE * ($since - self::LOGO_IN);
				$shake = [$size * sin($phase), .7 * $size * sin(1.37 * $phase + 1.)];
			}
			$flicker = $since - self::LOGO_IN - self::ART_IN;
			$period = 2 * M_PI / 4.2;
			$alphas = ['logo' => $grow, 'start' => $flicker >= 0 && ($reducedMotion || fmod($flicker, $period) < $period / 2) ? 1. : 0.];

			foreach($alphas as $name => $alpha)
			{
				if($alpha <= 0) continue;
				[$left, $top, $w] = $this->art->overlayRect($name);
				// Scaled about its own middle.
				$w *= MenuArt::WIDTH;
				$middle = [$left * MenuArt::WIDTH + $w / 2, $top * MenuArt::HEIGHT + $w * $this->art->aspect($name) / 2];
				if($name === 'logo') { $w *= $scale; $middle = [$middle[0] + $shake[0], $middle[1] + $shake[1]]; }
				$this->art->picture($name, $middle[0] - $w / 2, $middle[1] - $w * $this->art->aspect($name) / 2, $w, $alpha);
			}
		}
		elseif($this->screen === 'select') $this->selectScreen(...$pictures);
		elseif($this->screen === 'garage') $this->garageScreen($reducedMotion);
		elseif($this->screen === 'loading') $this->loadingScreen();
		else $this->menuScreen(self::SCREENS[$this->screen]);

		if(!in_array($this->screen, ['title', 'loading'], true)) $this->hints();
		$this->art->flush();
		// Drawn over the world: one more of its frames has been seen.
		if($this->launch?->done) $this->settle--;
	}

	/**
	 * Leave the title for the demo after a while without input, and the demo for the title as it ends. Each change
	 * fades to black first. A demo that has stopped on its own, or been replaced, returns to the title at once.
	 */
	private function attractMode(Session $session): void
	{
		if($this->screen === 'title')
		{
			if($this->dusk === null && !$this->noDemo && $this->clock - $this->quiet >= self::IDLE) $this->dusk = $this->clock;
			if($this->dusk !== null && $this->clock - $this->dusk >= self::FADE) $this->startDemo($session);

			return;
		}

		if($this->screen !== 'attract') return;
		$tape = $session->demo;

		if($tape !== $this->attract || $tape->playhead === null) { $this->stopDemo($session); $this->dawn(); return; }
		// Its first frame has been drawn once the playhead moves.
		if($this->lit === null && $tape->playhead > 0) $this->lit = $this->clock;
		// The fade to black ends before the last frame, so the sandbox never sees the demo finish.
		if($this->dusk === null && $tape->playhead >= $tape->duration() - self::FADE - .5) $this->dusk = $this->clock;
		if($this->dusk !== null && $this->clock - $this->dusk >= self::FADE) { $this->stopDemo($session); $this->dawn(); }
	}

	/**
	 * Draw the SEAN MORRIS card as it stands this many seconds in: nothing, then the glint sweeping a slit across the
	 * name, then the whole name. With reduced motion the glint is left out.
	 */
	private function seanCard(float $at): void
	{
		['x' => $x, 'y' => $y, 'w' => $w] = self::SEAN;

		if($at >= self::SHOWN) { $this->art->picture('sean', $x, $y, $w); return; }
		if($at < self::SWEEP || $this->reduced) return;

		// A slit 15 percent of the name's width runs from its left to past its right, eased as CSS eases it.
		$left = -.25 + 1.35 * self::ease(($at - self::SWEEP) / (self::SHOWN - self::SWEEP));
		$this->art->picture('seanGlint', $x, $y, $w, span: [$left, $left + .15]);
	}

	/** CSS's "ease" timing, cubic-bezier(.25, .1, .25, 1), at a fraction of the time. */
	private static function ease(float $time): float
	{
		$time = max(0., min(1., $time));
		$bezier = static fn(float $t, float $a, float $b): float => 3 * (1 - $t) ** 2 * $t * $a + 3 * (1 - $t) * $t ** 2 * $b + $t ** 3;
		[$low, $high] = [0., 1.];

		for($i = 0; $i < 24; $i++)
		{
			$mid = ($low + $high) / 2;
			if($bezier($mid, .25, .25) < $time) $low = $mid; else $high = $mid;
		}

		return $bezier(($low + $high) / 2, .1, 1.);
	}

	/** Release the GL objects, as when the context is lost or the game closes. They are made again on the next draw. */
	public function release(): void
	{
		// The pictures keep their data, so they are uploaded again without being rebuilt.
		foreach($this->pictures as $file => $picture)
		{
			$picture['mesh']?->close();
			[$this->pictures[$file]['mesh'], $this->pictures[$file]['fresh']] = [null, $picture['data'] !== null];
		}

		$this->models?->close();
		$this->art?->close();
		$this->models = $this->art = null;
	}
}
