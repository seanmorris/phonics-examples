<?php
declare(strict_types=1);
namespace TerrainSandbox;

use Phonics\Asset\Resource;
use Phonics\Engine;
use Phonics\Render\BitmapFont;
use Phonics\Tiled\Loader;
use Phonics\Ui\BindingMenu;
use Phonics\Ui\Menu;
use Phonics\Ui\MenuInput;
use Phonics\Ui\MenuRenderer;

/**
 * The pause menu: resume, rows for the race or run under way, then pages for races, vehicles, demos and options, the
 * screenshot view, the Landscape Lab and leaving.
 *
 * Rows act through the same input packets the page sends, so every choice passes Session's checks. Audio levels and
 * the music live in the page, which remembers them, so those rows read and write them through its bridges.
 */
final class SandboxMenu
{
	public const TITLE = 'PAUSED';
	private const SCREENSHOT = 'Screenshot view';
	/** Panel width at the renderer's largest scale: room for the longest description and the hint line in the menu face. */
	public const WIDTH = 960;
	/** The menu face, a BMFont the front menu's lettering also comes from. Its small size is drawn nearest one to one. */
	private const FONT = 'cruisin-php-menu-small.json';
	/** Height of a menu line in logical pixels; the engine's 20 holds the lettering with little room around it. */
	public const ROW_HEIGHT = 26;
	/** Media symbols drawn to the menu face's metrics, for the music row: play, pause, skips and the note. */
	private const MEDIA = 'cruisin-php-menu-small-media.json';
	/** Headings for each mode's controls. */
	private const MODES = ['fly' => 'Free flight', 'car' => 'Car', 'craft' => 'Watercraft', 'jet' => 'F5'];
	/** Grass detail levels in the order the session numbers them. */
	private const GRASS = ['Off', 'Low', 'High'];
	/** Rendering detail levels by the session's quality setting, as the Lab names them. */
	private const QUALITY = ['0.5' => 'Economical', '1' => 'Balanced', '2' => 'Detailed'];
	public Menu $menu;
	public MenuInput $controls;
	private ?MenuRenderer $renderer = null;
	/** Actions and values chosen in the menu, applied to the session on the next input. */
	private array $pending = [];
	/** Whether the world stays frozen after the menu closes, as it does for the Landscape Lab. */
	private bool $keepPaused = false;
	/** Real seconds the menu has been open, for its animated scrolling. */
	private float $time = 0.;
	/** SDL key names that choose or go back, which never repeat while held. */
	private const SINGLE_PRESS_KEYS = ['Return', 'Keypad Enter', 'Space', 'Y', 'Escape', 'X', 'Left Ctrl', 'Right Ctrl'];
	/** Menu buttons the page's pad sends, in its order. */
	private const PAD = ['up', 'down', 'left', 'right', 'confirm', 'back', 'pause'];
	/** Page pad buttons held when the menu opened, ignored until released, or null until the first update. */
	private ?array $blocked = null;
	/** The menu as last drawn, and how long its scrolling may still be easing. */
	private string $shown = '';
	private float $settle = 0.;
	/** @var callable(string): mixed Reads an audio level or the music track from the page. */
	private $audioGet;
	/** @var callable(string, mixed): bool Sets an audio level or the music track in the page. */
	private $audioSet;
	/** @var callable(string): mixed Controls the browser's display and navigation. */
	private $page;
	/** Returns to the front menu, when the game was opened with one. */
	public ?\Closure $mainMenu = null;
	/** The player's keys and buttons, and the engine's pages that change them. */
	public SandboxBindings $bindings;
	private BindingMenu $bindingMenu;
	/** The session the menu last opened over, which shows the bindings in its hints. */
	private ?Session $session = null;

	/**
	 * Make a closed menu. Graphics are created on the first draw.
	 * @param callable(string): mixed $audioGet Page bridge that reads master, music, engine, tires, track or tracks.
	 * @param callable(string, mixed): bool $audioSet Page bridge that sets one of those.
	 * @param callable(string): mixed $page Page bridge for fullscreen, the Lab and navigation.
	 */
	public function __construct(mixed $audioGet, mixed $audioSet, mixed $page)
	{
		$this->audioGet = $audioGet;
		$this->audioSet = $audioSet;
		$this->page = $page;
		$this->menu = new Menu([], self::TITLE);
		$this->controls = new MenuInput;
		$this->bindings = new SandboxBindings;
		$this->bindings->load(self::text(($this->page)('bindings-load')));
		$this->bindingMenu = new BindingMenu(
			$this->bindings->bindings
			, SandboxBindings::rows()
			, $this->saveBindings(...)
			, function(string $device): void {
				$this->bindings->reset($device);
				$this->saveBindings();
			}
			, SandboxBindings::allowed(...)
			, pauseHint: 'Pause menu: Escape / Start'
		);
	}

	/**
	 * Read a page bridge's answer as text.
	 * @param mixed $answer What the bridge returned.
	 * @return ?string The text, or null for anything else.
	 */
	private static function text(mixed $answer): ?string
	{
		return is_string($answer) ? $answer : null;
	}

	/**
	 * Keep the bindings in the page and show them in the session's hints.
	 * @return void Sends them to the page's storage.
	 */
	private function saveBindings(): void
	{
		($this->page)('bindings-save:' . $this->bindings->save());

		if($this->session !== null) $this->session->hintNames = $this->hintNames();
	}

	/**
	 * Name what now plays each rebound control, for every input family's hints.
	 * @return array<string,array<string,string>> SandboxBindings::hintNames() by input family.
	 */
	public function hintNames(): array
	{
		$names = [];

		foreach(ControlHints::THEMES as $theme) if($theme !== 'touch') $names[$theme] = $this->bindings->hintNames($theme);

		return $names;
	}

	/**
	 * Pass the bindings' requests to the page: the Lab to slide and songs to skip.
	 * @param list<string> $requests Page commands from SandboxBindings::step().
	 * @return void Sends each one.
	 */
	public function request(array $requests): void
	{
		if($this->bindingMenu->capturing()) return;
		foreach($requests as $request) ($this->page)($request);
	}

	/**
	 * Open the top page for what the player is doing and freeze the world.
	 * @param Session $session The running sandbox.
	 * @return void Marks the session paused with its menu open.
	 */
	public function open(Session $session): void
	{
		$this->session = $session;
		$this->bindingMenu->theme = $session->inputTheme === 'touch' ? 'keyboard' : $session->inputTheme;
		$this->menu->title = self::TITLE;
		$this->menu->setItems($this->items($session));
		// Every pause starts on Resume, whatever was chosen last time.
		$this->menu->select('resume');
		$this->menu->open();
		$this->controls->reset();
		$this->keepPaused = false;
		$this->blocked = null;
		$this->shown = '';
		$session->menu = true;
		$session->paused = true;
		$this->show($session);
	}

	/**
	 * Tell the session which page and row are selected, for the page to announce.
	 * @param Session $session The running sandbox.
	 * @return void Clears the row while the menu is closed.
	 */
	private function show(Session $session): void
	{
		$id = $this->menu->selected;
		$rows = $this->menu->rows();
		$session->menuRow = $this->menu->isOpen && $id !== null
			? ['page' => $this->menu->title, 'id' => $id, 'label' => (string)($rows[$id]['label'] ?? $id)]
			: null;
		// On a row of buttons the button is what is chosen; the row's label says what they act on.
		$column = $this->menu->column;
		if($session->menuRow !== null && $column !== null && isset($rows[$id]['columns'][$column]))
			$session->menuRow = ['page' => $this->menu->title, 'id' => $column
				, 'label' => $rows[$id]['columns'][$column]['label'] . ', ' . $rows[$id]['label']];
		if($session->menuRow !== null && $id === 'fullscreen')
			$session->menuRow['label'] .= ', ' . $rows[$id]['value'];
	}

	/**
	 * Build the top page: Resume, rows that end or restart what the player is doing, then a page each for races,
	 * vehicles, demos and options, then the screenshot view, the Landscape Lab and leaving.
	 * @param Session $session The running sandbox.
	 * @return array<string, array> Menu rows keyed by stable ID.
	 */
	public function items(Session $session): array
	{
		// What leaving the current run would cost, for rows that would cut it short.
		$lost = $this->atStake($session);
		$act = fn(string $label, string $action, string $note = ''): array => [
			'label' => $label
			, 'subtext' => $note
			, 'callback' => function() use ($action): void {
				$this->pending['actions'][] = $action;
				$this->close();
			}
		];
		$items = ['resume' => ['label' => 'Resume', 'callback' => fn() => $this->close()]];

		if($session->demo->playhead !== null)
		{
			$items['resume']['label'] = 'Resume playback';
			$items['demo-hold'] = $act($session->demo->held ? 'Continue from frame' : 'Hold this frame', 'demo-hold');
			$items['rewind'] = $act('Back 5 seconds', 'demo-back');
			$items['advance'] = $act('Forward 5 seconds', 'demo-forward');
			$items['demo-take-control'] = $act('Take control and record', 'demo-take-control');
			$items['demo-stop'] = $act('Stop playback', 'demo-stop');
			$items['screenshot'] = $this->screenshotRow($session);
			$items['options'] = ['label' => 'Options', 'children' => $this->optionsItems($session)];
			$items['leave'] = ['label' => 'Leave', 'children' => $this->leaveItems(null)];

			return $items;
		}

		// What the player is doing now comes first, so ending or restarting it is one step away.
		if($session->canRestartJourney())
			$items['journey-restart'] = $act('Restart Journey', 'journey-restart', 'Return to the first start line with a fresh clock.');
		if($session->demo->recording) $items['demo-stop'] = $act('Stop recording', 'demo-stop');
		if($session->mode !== 'fly' && ($session->race->state !== 'idle' || $session->cpuRace()))
			$items['race'] = $act('Restart race', 'race-reset');
		if($session->cpuRace()) $items['cpu-race'] = $this->guarded($act('End CPU race', 'cpu-race'), $lost);
		if($session->watchingDriver()) $items['cpu-demo'] = $act('Stop CPU demo', 'cpu-demo');
		if($session->watchingJourney()) $items['journey-cpu'] = $act('Take the wheel', 'journey-take-wheel');
		if($session->delivery !== null) {
			if(!$session->delivery->match) $items['delivery-cpu'] = $act($session->delivery->driver ? 'Take the wheel' : 'Watch delivery driver', 'delivery-cpu');
			$items['delivery'] = $act($session->delivery->match ? 'End delivery match' : 'End package run', 'delivery');
		}

		$items['activities'] = ['label' => 'Race', 'children' => $this->raceItems($session, $act, $lost)];
		$items['vehicle'] = ['label' => 'Vehicle', 'children' => $this->vehicleItems($session, $act, $lost)];

		if(!$session->demo->recording)
		{
			$demos = ['demo-record' => $act('Record run', 'demo-record', 'Record from here until you stop.')];
			if($session->demo->count())
				$demos['demo-play'] = $this->guarded($act('Play last demo', 'demo-play'), $lost);
			if($session->demoStatus()['alternate']) $demos['swap'] = $act('Switch takes', 'demo-swap');
			$items['demos'] = ['label' => 'Demos', 'children' => $demos];
		}

		$items['music'] = $this->musicRow();
		$items['options'] = ['label' => 'Options', 'children' => $this->optionsItems($session)];
		$items['screenshot'] = $this->screenshotRow($session);
		$items['lab'] = [
			'label' => 'Landscape Lab'
			, 'subtext' => 'Shape the land. The world waits.'
			, 'callback' => function(): void {
				($this->page)('lab');
				$this->close(true);
			}
		];
		$items['leave'] = ['label' => 'Leave', 'children' => $this->leaveItems($lost)];

		return $items;
	}

	/**
	 * The music row: the song playing, then buttons for the previous song, play or pause, and the next song.
	 * @return array A row of columns, one stop on the page, whose buttons are chosen across it.
	 */
	private function musicRow(): array
	{
		$playing = fn(): bool => (bool)($this->audioGet)('playing');

		return [
			'label' => function() use ($playing): string {
				// The menu face has Latin letters only, so a title's other scripts would show as question marks.
				$title = trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/[^\x20-\x7E]+/u', ' '
					, (string)($this->audioGet)('title'))));

				return '♪ ' . ($playing() && $title !== '' ? $title : ($playing() ? 'Music' : 'Music paused'));
			}
			, 'columns' => [
				'music-previous' => [
					'glyph' => '⏮'
					, 'label' => 'Previous song'
					, 'subtext' => 'Back to the song before.'
					, 'callback' => fn() => ($this->page)('music-previous')
				]
				, 'music-play' => [
					'glyph' => fn(): string => $playing() ? '⏸' : '▶'
					, 'label' => fn(): string => $playing() ? 'Pause the music' : 'Play the music'
					, 'subtext' => 'The soundtrack picks up where it stopped.'
					, 'callback' => fn() => ($this->audioSet)('playing', !$playing())
				]
				, 'music-next' => [
					'glyph' => '⏭'
					, 'label' => 'Next song'
					, 'subtext' => 'On to the next song.'
					, 'callback' => fn() => ($this->page)('music-next')
				]
			]
		];
	}

	/**
	 * The screenshot row: a page that hides the menu and the Lab and holds the scene.
	 * @param Session $session The running sandbox, read for the input device in use.
	 * @return array An empty page. The whole canvas is its Back row.
	 */
	private function screenshotRow(Session $session): array
	{
		return [
			'label' => self::SCREENSHOT
			// One line fits under the rows, so name only the way back for the device in use.
			, 'subtext' => 'Hides the menu and the Lab. ' . match($session->inputTheme)
			{
				'touch' => 'Tap to return.',
				'keyboard' => 'Esc or click returns.',
				default => '❶ returns.',
			}
			, 'children' => []
		];
	}

	/**
	 * Races and practice that can start from here, with the CPU's field, and online racing.
	 * @param Session $session The running sandbox.
	 * @param \Closure $act Makes a row that sends one session action and closes the menu.
	 * @param ?string $lost What cutting the current run short would cost, from atStake().
	 * @return array<string, array> The Race page's rows.
	 */
	private function raceItems(Session $session, \Closure $act, ?string $lost): array
	{
		$rows = [];
		$value = function(string $name, mixed $value): bool {
			$this->pending['values'][$name] = $value;
			return true;
		};

		if($session->canRaceCpu() && !$session->cpuRace())
		{
			$rows['cpu-race'] = $act('Race CPU', 'cpu-race', 'Race computer drivers round this circuit.');
			$rows['cpu-rivals'] = [
				'label' => 'CPU rivals'
				, 'input' => 'number'
				, 'subType' => 'range'
				, 'min' => 1
				, 'max' => Session::MAX_RIVALS
				, 'step' => 1
				, 'valueAlign' => 'right'
				, 'subtext' => 'How many computer drivers start.'
				, 'get' => fn(): int => $session->cpuRivals
				, 'set' => fn(float $count): bool => $value('cpuRivals', (int)round($count))
			];
			$rows['cpu-difficulty'] = [
				'label' => 'CPU difficulty'
				, 'input' => 'select'
				, 'options' => array_map('ucfirst', array_keys(CircuitDriver::PACE))
				, 'subtext' => 'How hard the computer drivers push.'
				, 'get' => fn(): string => ucfirst($session->cpuDifficulty)
				, 'set' => fn(string $choice): bool => $value('cpuDifficulty', strtolower($choice))
			];
		}

		if($session->canWatchDriver() && !$session->watchingDriver())
			$rows['cpu-demo'] = $this->guarded($act('Watch CPU racer', 'cpu-demo', 'A computer driver laps while you watch.'), $lost);
		if($session->canWatchJourney() && !$session->watchingJourney())
			$rows['journey-cpu'] = $this->guarded($act('Watch journey driver', 'journey-cpu'), $lost);
		if($session->delivery === null && !$session->cpuRace() && !$session->watchingDriver() && !$session->watchingJourney()
			&& in_array($session->mode, ['fly', 'car'], true)) {
			$rows['delivery'] = $this->guarded($act('Package run', 'delivery'), $lost);
			if($session->race->state !== 'running') {
				$rows['delivery-match'] = $this->guarded($act('Delivery vs CPU', 'delivery-match', 'Steal the box on contact. First to three deliveries wins.'), $lost);
				$rows['delivery-two-goals'] = $this->guarded($act('Two-goal delivery', 'delivery-two-goals', 'Race for the neutral box. Deliver to your red goal.'), $lost);
			}
			if($session->race->state !== 'running') $rows['delivery-cpu'] = $this->guarded($act('Watch delivery driver', 'delivery-cpu'), $lost);
		}

		if($session->mode === 'jet')
		{
			$rows['balloons'] = $act('Balloon practice', 'balloon-practice');
			$rows['reset-balloons'] = $act('Reset balloons', 'balloons-reset');
		}

		$rows['online'] = [
			'label' => 'Online racing'
			, 'subtext' => 'Race another driver through the lobby.'
			, 'callback' => function(): void {
				($this->page)('online');
				$this->close(true);
			}
		];

		return $rows;
	}

	/**
	 * Every vehicle but the one in use, and free flight from any of them.
	 * @param Session $session The running sandbox.
	 * @param \Closure $act Makes a row that sends one session action and closes the menu.
	 * @param ?string $lost What cutting the current run short would cost, from atStake().
	 * @return array<string, array> The Vehicle page's rows.
	 */
	private function vehicleItems(Session $session, \Closure $act, ?string $lost): array
	{
		$rows = [];

		foreach(['car' => 'Drive car', 'craft' => 'Watercraft', 'jet' => 'Fly F5', 'fly' => 'Free flight'] as $mode => $label)
		if($mode !== $session->mode) $rows[$mode] = $this->guarded($act($label, $mode), $lost);

		return $rows;
	}

	/**
	 * Ways out: the main menu when there is one, and the examples page.
	 * @param ?string $lost What leaving would cost the current run, from atStake().
	 * @return array<string, array> The Leave page's rows. Choosing one here confirms it. Back keeps playing.
	 */
	private function leaveItems(?string $lost): array
	{
		$rows = [];

		if($this->mainMenu !== null) $rows['main-menu'] = [
			'label' => 'Main menu'
			, 'subtext' => $lost ?? 'Choose a race, a journey or the lobby.'
			, 'callback' => function(): void {
				$this->close();
				($this->mainMenu)();
			}
		];

		$rows['quit'] = [
			'label' => 'Quit to examples'
			, 'subtext' => 'Unsaved landscape edits are lost.'
			, 'callback' => fn() => ($this->page)('quit')
		];

		return $rows;
	}

	/**
	 * Tell what leaving the current run would cost.
	 * @param Session $session The running sandbox.
	 * @return ?string A sentence for a confirmation, or null when nothing is under way.
	 */
	private function atStake(Session $session): ?string
	{
		return match(true)
		{
			// A CPU race counts from the grid: its race stays idle until the player crosses the start line.
			$session->race->state === 'running'
				|| ($session->race->state === 'idle' && $session->cpuRace() !== null) => 'This abandons the race in progress.',
			$session->delivery !== null => 'This ends the package run.',
			default => null,
		};
	}

	/**
	 * Ask before a row that would cut a run short, and act at once otherwise.
	 * @param array $row The row as it acts.
	 * @param ?string $lost What it would cost, from atStake(), or null when nothing would be lost.
	 * @return array The row itself, or a page whose one row confirms it. The menu adds Back below.
	 */
	private function guarded(array $row, ?string $lost): array
	{
		if($lost === null) return $row;

		return ['label' => $row['label'], 'children' => ['confirm' => ['subtext' => $lost] + $row]];
	}

	/**
	 * The Controls page: what the controls do now, then the engine's pages that change the keyboard's and the
	 * gamepad's.
	 * @param Session $session The running sandbox.
	 * @return array A row whose page lists the controls and opens the binding pages.
	 */
	private function controlsItem(Session $session): array
	{
		$item = $this->bindingMenu->item('Controls');
		$pages = $item['children'];

		/**
		 * Put the list of controls first among the binding pages' rows, after the pages' hidden rows.
		 * @return array<string,array> The Controls page's rows.
		 */
		$item['children'] = function() use ($pages, $session): array {
			$rows = $pages();
			$hidden = array_filter($rows, static fn(array $row): bool => !empty($row['hidden']));

			return $hidden + ['list' => ['label' => 'Show controls', 'text' => $this->controlsPage($session)]] + $rows;
		};

		return $item;
	}

	/**
	 * List the current mode's controls for the device in use, button art beside each action.
	 * @param Session $session The running sandbox.
	 * @return list<string|array> Text page blocks.
	 */
	public function controlsPage(Session $session): array
	{
		$theme = $session->inputTheme;
		$blocks = [['heading' => self::MODES[$session->mode] ?? 'Controls']];
		// Names of rebound keys and buttons, which may be words such as Home.
		$bound = array_flip(explode(' ', implode(' ', $session->hintNames[$theme] ?? [])));

		foreach($session->hint() as $entry)
		{
			// An entry leads with its buttons, each one character, a short gesture or a rebound key's name, then names
			// the action.
			$words = explode(' ', $entry);
			$buttons = [];

			while(count($words) > 1 && (preg_match('/^\X$/u', $words[0]) || $words[0] === 'Right-drag' || isset($bound[$words[0]])))
				$buttons[] = array_shift($words);

			$blocks[] = ['name' => implode(' ', $words), 'value' => implode(' ', $buttons)];
		}

		$blocks[] = ['heading' => 'Anywhere'];
		$blocks[] = match($theme)
		{
			'touch' => ['name' => 'Pause menu', 'value' => 'Menu button'],
			'keyboard' => ['name' => 'Pause menu', 'value' => 'Esc'],
			default => ['name' => 'Pause menu', 'value' => '❾'],
		};

		if($theme === 'keyboard')
		{
			$blocks[] = ['name' => 'Freeze the world', 'value' => 'P'];
			$blocks[] = ['name' => 'Landscape Lab', 'value' => 'H'];
		}

		elseif($theme !== 'touch')
		{
			$blocks[] = ['name' => 'Previous track', 'value' => '❽ + ❹'];
			$blocks[] = ['name' => 'Next track', 'value' => '❽ + ❺'];
		}

		return $blocks;
	}

	/**
	 * Audio rows: the level for everything, the track, then a level for music, the engine, the tires and thunder.
	 * @return array<string, array> Rows reading and writing the page's audio settings.
	 */
	private function audioItems(): array
	{
		$tracks = json_decode((string)($this->audioGet)('tracks'), true) ?: ['Off'];
		$level = fn(string $name, string $label, string $note): array => [
			'label' => $label
			, 'input' => 'number'
			, 'subType' => 'range'
			, 'min' => 0
			, 'max' => 100
			, 'step' => 5
			, 'valueAlign' => 'right'
			, 'subtext' => $note
			, 'get' => fn(): int => (int)($this->audioGet)($name)
			, 'set' => fn(float $value): bool => (bool)($this->audioSet)($name, $value)
		];

		return [
			'master' => $level('master', 'Master level', 'Everything together.')
			, 'track' => [
				'label' => 'Music'
				, 'input' => 'select'
				, 'options' => $tracks
				, 'subtext' => 'A song from the soundtrack, or Off.'
				, 'get' => fn(): string => (string)($this->audioGet)('track')
				, 'set' => fn(string $value): bool => (bool)($this->audioSet)('track', $value)
			]
			, 'music' => $level('music', 'Music level', 'The chosen track.')
			, 'engine' => $level('engine', 'Engine level', 'The car\'s flat twelve.')
			, 'tires' => $level('tires', 'Tire level', 'Squeal and scrub.')
			, 'thunder' => $level('thunder', 'Thunder level', 'After each lightning strike.')
		];
	}

	/**
	 * Options: the audio page and the controls, then the car's, the F5's and free flight's settings, then the picture.
	 * @param Session $session The running sandbox, read for current values.
	 * @return array<string, array> Rows whose changes reach the session as input values, and the page's fullscreen.
	 */
	private function optionsItems(Session $session): array
	{
		$set = function(string $name, mixed $value): bool {
			$this->pending['values'][$name] = $value;
			return true;
		};

		return [
			'audio' => ['label' => 'Audio', 'children' => $this->audioItems()]
			, 'controls' => $this->controlsItem($session)
			, 'headlights' => [
				'label' => 'Car headlights'
				, 'input' => 'select'
				, 'options' => ['Auto', 'On', 'Off']
				, 'subtext' => 'Auto turns them on in low light.'
				, 'get' => fn(): string => ucfirst($session->headlights)
				, 'set' => fn(string $value): bool => $set('headlights', strtolower($value))
			]
			, 'jetControls' => [
				'label' => 'Jet handling'
				, 'input' => 'select'
				, 'options' => ['Novice', 'Expert']
				, 'subtext' => 'Novice banks to turn and levels itself.'
				, 'get' => fn(): string => ucfirst($session->jetControls)
				, 'set' => fn(string $value): bool => $set('jetControls', strtolower($value))
			]
			, 'invertPitch' => [
				'label' => 'Invert pitch'
				, 'input' => 'boolean'
				, 'subtext' => 'Push the stick forward to climb.'
				, 'get' => fn(): bool => $session->invertPitch
				, 'set' => fn(bool $value): bool => $set('invertPitch', $value)
			]
			, 'speed' => [
				'label' => 'Flight speed (kts)'
				, 'input' => 'number'
				, 'subType' => 'range'
				, 'min' => 10
				, 'max' => 300
				, 'step' => 5
				, 'valueAlign' => 'right'
				, 'subtext' => 'Free flight with Shift held goes faster.'
				, 'get' => fn(): int => (int)round($session->settings['speed'] / DisplayUnits::KNOT)
				, 'set' => fn(float $value): bool => $set('speed', $value * DisplayUnits::KNOT)
			]
			, 'grass' => [
				'label' => 'Grass detail'
				, 'input' => 'select'
				, 'options' => self::GRASS
				, 'subtext' => 'Grass near you. High traces finer blades.'
				, 'get' => fn(): string => self::GRASS[(int)round($session->settings['grass'])]
				, 'set' => fn(string $value): bool => $set('grass', (float)array_search($value, self::GRASS, true))
			]
			, 'quality' => [
				'label' => 'Rendering detail'
				, 'input' => 'select'
				, 'options' => array_values(self::QUALITY)
				, 'subtext' => 'Economical draws less to keep the frame rate.'
				, 'get' => fn(): string => self::QUALITY[(string)(float)$session->settings['quality']] ?? 'Balanced'
				, 'set' => fn(string $value): bool => $set('quality', (float)array_search($value, self::QUALITY, true))
			]
			, 'fullscreen' => [
				'label' => 'Fullscreen'
				, 'input' => 'output'
				, 'disabled' => ($this->page)('fullscreen-state') === 'Unavailable'
				, 'get' => fn(): string => (string)($this->page)('fullscreen-state')
				, 'callback' => fn() => ($this->page)('fullscreen')
			]
		];
	}

	/**
	 * Close the menu. The next update unfreezes the world unless asked to stay paused.
	 * @param bool $keepPaused Whether the world stays frozen, as when the Landscape Lab opens.
	 * @return void Leaves pending choices for the next input.
	 */
	public function close(bool $keepPaused = false): void
	{
		$this->keepPaused = $keepPaused;
		$this->menu->close();
	}

	/**
	 * Hand over the choices made since the last call.
	 * @return array{actions?: list<string>, values?: array<string, mixed>} An input packet for Session::input().
	 */
	public function takePending(): array
	{
		[$pending, $this->pending] = [$this->pending, []];
		return $pending;
	}

	/**
	 * Feed one frame of menu input and finish closing when the player leaves.
	 * @param Engine $engine Engine whose SDL input carries keys, pads and pointer events.
	 * @param Session $session The running sandbox.
	 * @param float $elapsed Real seconds since the previous frame.
	 * @param array $pad The page's pad as menu buttons, in PAD order. The page reads pads itself, as SDL may not.
	 * @return bool Whether the menu looks different and needs drawing.
	 */
	public function update(Engine $engine, Session $session, float $elapsed, array $pad = []): bool
	{
		if(!$this->menu->isOpen) return false;

		$dt = min(.25, max(0., $elapsed));
		$frame = $engine->input->uiFrame($this->menu->editor !== null, true);
		$this->time += $dt;

		// On a slow frame, letting go of Enter and pressing it again can both happen between two looks at the
		// keyboard. The menu then sees one long hold and never a second press. A fresh key press starts over.
		foreach($frame['events'] as $event)
		if(($event['type'] ?? '') === 'key' && !($event['repeat'] ?? false)
			&& in_array($event['key'] ?? '', self::SINGLE_PRESS_KEYS, true)
		){
			$this->controls->reset();
			break;
		}

		$regions = $this->renderer?->regions ?? [];
		if($this->screenshotView())
		{
			// Ctrl is normally Back. Leave it available for the operating system's screenshot shortcuts.
			$frame['buttons']['back'] = $engine->input->gamepads->button(SDL_CONTROLLER_BUTTON_B)
				|| in_array('Escape', array_column($frame['events'], 'key'), true);
			// The entire canvas is the screenshot page's Back row, including on touchscreens.
			$regions = [['id' => '@back', 'rect' => [0, 0, INF, INF]]];
		}
		// While a binding page waits for a key or button, that press belongs to it and not to the menu.
		$this->bindingMenu->theme = $session->inputTheme === 'touch' ? 'keyboard' : $session->inputTheme;

		if($this->bindingMenu->update($this->menu, $this->bindings->input, true))
		{
			$this->show($session);

			return true;
		}

		$this->controls->update($this->menu, $this->withPad($frame['buttons'], $pad), $dt, $frame['events'], $regions);

		if($this->finish($session))
		{
			// The button that closed the menu must not also act in the world.
			$engine->input->suppressHeldUi();

			return true;
		}

		// A row of buttons redraws as its chosen button, its label or a button's icon changes.
		$shown = json_encode([$this->menu->selected, $this->menu->column, $this->menu->depth(), $this->menu->title,
			$this->menu->text !== null, array_map(static fn(array $row): mixed => isset($row['columns'])
				? [$row['label'], array_map(static fn(array $column): array => [$column['label'], $column['glyph']]
					, $row['columns'])]
				: $row['value'] ?? null, $this->menu->rows())], JSON_PARTIAL_OUTPUT_ON_ERROR);

		// Scrolling eases for a moment after the selection moves.
		if($shown !== $this->shown) $this->settle = .5;
		else $this->settle = max(0., $this->settle - $dt);

		$this->shown = (string)$shown;
		$this->show($session);

		return $this->settle > 0.;
	}

	/**
	 * Add the page's pad to SDL's menu buttons. A button held when the menu opened counts once it is let go.
	 * @param array $buttons SDL's menu buttons for this frame.
	 * @param array $pad The page's pad as menu buttons, in PAD order.
	 * @return array The buttons with the pad's added.
	 */
	public function withPad(array $buttons, array $pad): array
	{
		$held = [];

		foreach(self::PAD as $i => $name)
		{
			$value = is_numeric($pad[$i] ?? null) ? max(0., min(1., (float)$pad[$i])) : 0.;

			if($value >= .5) $held[$name] = true;
		}

		// SDL also maps the shoulders to page navigation. A soundtrack chord consumes that press.
		if(!empty($pad[7])) $buttons['pageUp'] = 0;
		if(!empty($pad[8])) $buttons['pageDown'] = 0;

		$this->blocked ??= $held;
		$this->blocked = array_intersect_key($this->blocked, $held);

		foreach(array_diff_key($held, $this->blocked) as $name => $_) $buttons[$name] = max($buttons[$name] ?? 0, 1);

		return $buttons;
	}

	/**
	 * Hand the world back once a row or Back has closed the menu.
	 * @param Session $session The running sandbox.
	 * @return bool Whether the menu had just closed.
	 */
	public function finish(Session $session): bool
	{
		if($this->menu->isOpen || !$session->menu) return false;

		$session->menu = false;
		$session->paused = $this->keepPaused || $session->demo->playhead !== null;
		$this->keepPaused = false;
		$this->show($session);

		return true;
	}

	/** The screenshot page keeps the world paused and its HUD visible. */
	public function screenshotView(): bool { return $this->menu->isOpen && $this->menu->title === self::SCREENSHOT; }

	/**
	 * Draw the menu over the finished frame.
	 * @param int $width Drawing-buffer width in pixels.
	 * @param int $height Drawing-buffer height in pixels.
	 * @param string $theme The session's input theme, which picks the button art.
	 * @return void Draws nothing while the menu is closed.
	 */
	public function render(int $width, int $height, string $theme): void
	{
		if(!$this->menu->isOpen || $this->screenshotView()) return;

		if($this->renderer === null)
		{
			$this->renderer = new MenuRenderer(self::font());
			$this->renderer->style['width'] = self::WIDTH;
			// The panel takes at most seven tenths of the screen's height, and longer pages scroll.
			$this->renderer->style['maxHeight'] = .7;
			// Each line has a little room above and below it.
			$this->renderer->style['rowHeight'] = self::ROW_HEIGHT;
		}

		$this->renderer->font->theme = $theme === 'touch' ? 'keyboard' : $theme;

		// A controller's binding page draws pad buttons, even right after the keyboard was used.
		if(in_array($theme, ['keyboard', 'touch'], true))
		foreach($this->menu->rows() as $row)
		if(($row['bindingDevice'] ?? null) === \Phonics\Input\Source::CONTROLLER)
		{
			$this->renderer->font->theme = 'generic';
			break;
		}
		glDisable(GL_DEPTH_TEST);
		glEnable(GL_BLEND);
		glBlendFunc(GL_SRC_ALPHA, GL_ONE_MINUS_SRC_ALPHA);
		$this->renderer->render($this->menu, $width, $height, $this->time);
	}

	/**
	 * The pause menu's lettering: the game's own menu face, its capitals as tall as the core font's, so its rows keep
	 * their height. The core font draws the few characters the face lacks, and the controller buttons are the core's.
	 * @return BitmapFont A font for MenuRenderer, and for measuring the menu's text.
	 */
	public static function font(): BitmapFont
	{
		return new BitmapFont(
			new Loader
			, dirname(__DIR__) . '/assets/fonts/' . self::FONT
			, [Resource::framework('resources/buttons.tsj')]
			, ['capHeight' => 12
				, 'fill' => [dirname(__DIR__) . '/assets/fonts/' . self::MEDIA, Resource::framework('resources/font.tsj')]]
		);
	}

	/**
	 * Rebuild the menu's graphics after the WebGL context comes back.
	 * @return void Keeps the menu's pages and selection.
	 */
	public function restore(): void { $this->renderer?->restore(); }

	/**
	 * Release the menu's graphics.
	 * @return void A later draw creates them again.
	 */
	public function release(): void
	{
		$this->renderer?->close();
		$this->renderer = null;
	}
}
