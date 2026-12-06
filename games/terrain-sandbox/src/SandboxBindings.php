<?php
declare(strict_types=1);
namespace TerrainSandbox;

use Phonics\Input\ActionFrame;
use Phonics\Input\ActionInput;
use Phonics\Input\Bindings;
use Phonics\Input\InputCode;
use Phonics\Input\Key;
use Phonics\Input\Pad;
use Phonics\Input\Source;

/**
 * The player's keys and gamepad controls, kept in the engine's Bindings profile.
 *
 * The page reads the keyboard and the pads and sends what is held, by key code and by place on a standard pad. This
 * feeds those into the engine's ActionInput, where a profile says which key or button plays each role, and gives the
 * session back the input it has always read: the usual key codes, the pad as sticks, triggers and button bits, and
 * the commands that single presses and button combinations send. Each role keeps one meaning in every vehicle, the
 * way the keys and buttons always have: W is forward in flight and accelerate in the car.
 *
 * Escape and Start are not roles. They always open the pause menu, which moves with the arrow keys, Enter and the
 * pad as it always has, so no binding can lock the player out.
 */
final class SandboxBindings
{
	/** Keyboard roles. Axes are negative then positive: back and forward, left and right, down and up. */
	public const MOVE = InputCode::GAME_START, SIDE = InputCode::GAME_START + 1, RISE = InputCode::GAME_START + 2;
	public const FAST = InputCode::GAME_START + 3, BRAKE = InputCode::GAME_START + 4, RUDDER = InputCode::GAME_START + 5;
	public const FIRE = InputCode::GAME_START + 6;
	/** Keyboard commands. */
	public const FLY = InputCode::GAME_START + 7, CAR = InputCode::GAME_START + 8, CRAFT = InputCode::GAME_START + 9;
	public const JET = InputCode::GAME_START + 10, LIGHTS = InputCode::GAME_START + 11;
	public const RESTART = InputCode::GAME_START + 12, MAP = InputCode::GAME_START + 13;
	public const WIDE_MAP = InputCode::GAME_START + 14, VIEW = InputCode::GAME_START + 15;
	public const TARGET = InputCode::GAME_START + 16, CAMERA = InputCode::GAME_START + 17;
	public const FREEZE = InputCode::GAME_START + 18, LAB = InputCode::GAME_START + 19;
	/** Gamepad roles: the sticks and triggers, then the buttons by their usual place. */
	public const STICK_X = InputCode::GAME_START + 20, STICK_Y = InputCode::GAME_START + 21;
	public const LOOK_X = InputCode::GAME_START + 22, LOOK_Y = InputCode::GAME_START + 23;
	public const LEFT_TRIGGER = InputCode::GAME_START + 24, RIGHT_TRIGGER = InputCode::GAME_START + 25;
	public const PAD_A = InputCode::GAME_START + 26, PAD_B = InputCode::GAME_START + 27;
	public const PAD_X = InputCode::GAME_START + 28, PAD_Y = InputCode::GAME_START + 29;
	public const PAD_LB = InputCode::GAME_START + 30, PAD_RB = InputCode::GAME_START + 31;
	public const PAD_BACK = InputCode::GAME_START + 32, PAD_LS = InputCode::GAME_START + 33;
	public const PAD_RS = InputCode::GAME_START + 34, PAD_UP = InputCode::GAME_START + 35;
	public const PAD_DOWN = InputCode::GAME_START + 36, PAD_LEFT = InputCode::GAME_START + 37;
	public const PAD_RIGHT = InputCode::GAME_START + 38;
	/** Keyboard roles for what the pad does alone: return to the road, the F5's handling, songs and looking around. */
	public const ROAD = InputCode::GAME_START + 39, HANDLING = InputCode::GAME_START + 40;
	public const PREVIOUS_SONG = InputCode::GAME_START + 41, KEY_LOOK_X = InputCode::GAME_START + 42;
	public const KEY_LOOK_Y = InputCode::GAME_START + 43, NEXT_SONG = InputCode::GAME_START + 44;

	/** The key code the session reads for each keyboard role and direction. */
	private const KEY_CODES = [
		self::MOVE => [-1 => 'KeyS', 1 => 'KeyW'], self::SIDE => [-1 => 'KeyA', 1 => 'KeyD']
		, self::RISE => [-1 => 'KeyQ', 1 => 'KeyE'], self::FAST => [1 => 'ShiftLeft'], self::BRAKE => [1 => 'Space']
		, self::RUDDER => [-1 => 'KeyZ', 1 => 'KeyX'], self::FIRE => [1 => 'KeyG']
	];
	/** The command each keyboard command role sends. */
	private const KEY_COMMANDS = [
		self::FLY => 'fly', self::CAR => 'car', self::CRAFT => 'craft', self::JET => 'jet', self::LIGHTS => 'headlights'
		, self::RESTART => 'race-reset', self::MAP => 'vehicle-map', self::WIDE_MAP => 'vehicle-wide-map'
		, self::VIEW => 'jet-view', self::TARGET => 'jet-target', self::CAMERA => 'reset-camera', self::FREEZE => 'pause'
		, self::ROAD => 'recover-road', self::HANDLING => 'jet-controls'
	];
	/** Pad button roles and the bit each sets in the session's pad. */
	private const BUTTON_BITS = [
		self::PAD_A => Session::PAD_A, self::PAD_B => Session::PAD_B, self::PAD_X => Session::PAD_X
		, self::PAD_Y => Session::PAD_Y, self::PAD_LB => Session::PAD_LB, self::PAD_RB => Session::PAD_RB
		, self::PAD_LS => Session::PAD_LS, self::PAD_RS => Session::PAD_RS
	];
	/** The command each pad role sends when pressed. Back changes D-pad down and Y. */
	private const PAD_COMMANDS = [
		self::PAD_UP => 'pad-up', self::PAD_LEFT => 'car', self::PAD_RIGHT => 'craft', self::PAD_DOWN => 'pad-down'
		, self::PAD_Y => 'pad-y', self::PAD_X => 'pad-x', self::PAD_A => 'jet-launch', self::PAD_LS => 'vehicle-wide-map'
		, self::PAD_RS => 'pad-rs'
	];
	/** Standard-layout button indices, as the page reads them, by the engine's pad button. Triggers arrive as axes. */
	private const STANDARD_BUTTONS = [
		0 => Pad::A, 1 => Pad::B, 2 => Pad::X, 3 => Pad::Y, 4 => Pad::LB, 5 => Pad::RB, 8 => Pad::BACK, 9 => Pad::START
		, 10 => Pad::LEFT_STICK, 11 => Pad::RIGHT_STICK, 12 => Pad::UP, 13 => Pad::DOWN, 14 => Pad::LEFT
		, 15 => Pad::RIGHT, 16 => Pad::GUIDE
	];
	/** The page's pad axes in order: both sticks, then the triggers. */
	private const AXES = [Pad::LEFT_X, Pad::LEFT_Y, Pad::RIGHT_X, Pad::RIGHT_Y, Pad::LT, Pad::RT];

	public Bindings $bindings;
	public ActionInput $input;
	/** Sources the page last said were held, by id. */
	private array $held = [];
	/** How far each role was held at the last step, and whether Back has done something since it went down. */
	private array $was = [];
	private bool $backUsed = false, $viewChord = false;
	/** Shoulder bits a Back combination took for music, kept from the game until released. */
	public int $musicShoulders = 0;

	/** Build the default profile. */
	public function __construct()
	{
		$this->bindings = new Bindings(self::defaults());
		$this->input = new ActionInput($this->bindings);
	}

	/**
	 * The usual keys and buttons for every role.
	 * @return array<int,array<int,list<Source>>> Each role's sources by direction.
	 */
	public static function defaults(): array
	{
		/**
		 * A key by its letter or its engine constant.
		 * @param int|string $key A letter or a Key constant.
		 * @return Source The key.
		 */
		$key = static fn(int|string $key): Source => new Source(Source::KEY, is_string($key) ? ord($key) : $key);

		/**
		 * A pad button.
		 * @param int $button A Pad button constant.
		 * @return Source The button.
		 */
		$button = static fn(int $button): Source => new Source(Source::PAD_BUTTON, $button);

		/**
		 * One half of a pad axis.
		 * @param int $axis A Pad axis constant.
		 * @param int $sign -1 or 1.
		 * @return Source The half.
		 */
		$axis = static fn(int $axis, int $sign): Source => new Source(Source::PAD_AXIS, $axis, $sign);

		return [
			self::MOVE => [-1 => [$key('s')], 1 => [$key('w')]]
			, self::SIDE => [-1 => [$key('a')], 1 => [$key('d')]]
			, self::RISE => [-1 => [$key('q')], 1 => [$key('e')]]
			, self::FAST => [1 => [$key(Key::LEFT_SHIFT), $key(Key::RIGHT_SHIFT)]]
			, self::BRAKE => [1 => [$key(Key::SPACE)]]
			, self::RUDDER => [-1 => [$key('z')], 1 => [$key('x')]]
			, self::FIRE => [1 => [$key('g')]]
			, self::FLY => [1 => [$key('f')]], self::CAR => [1 => [$key('c')]], self::CRAFT => [1 => [$key('b')]]
			, self::JET => [1 => [$key('j')]], self::LIGHTS => [1 => [$key('l')]], self::RESTART => [1 => [$key('r')]]
			, self::MAP => [1 => [$key('m')]], self::WIDE_MAP => [1 => [$key('n')]], self::VIEW => [1 => [$key('v')]]
			, self::TARGET => [1 => [$key('t')]], self::CAMERA => [1 => [$key(Key::HOME)]]
			, self::FREEZE => [1 => [$key('p')]], self::LAB => [1 => [$key('h')]]
			, self::ROAD => [1 => [$key('k')]], self::HANDLING => [1 => [$key('y')]]
			, self::PREVIOUS_SONG => [1 => [$key('[')]], self::NEXT_SONG => [1 => [$key(']')]]
			, self::KEY_LOOK_X => [-1 => [$key(Key::LEFT)], 1 => [$key(Key::RIGHT)]]
			, self::KEY_LOOK_Y => [-1 => [$key(Key::UP)], 1 => [$key(Key::DOWN)]]
			, self::STICK_X => [-1 => [$axis(Pad::LEFT_X, -1)], 1 => [$axis(Pad::LEFT_X, 1)]]
			, self::STICK_Y => [-1 => [$axis(Pad::LEFT_Y, -1)], 1 => [$axis(Pad::LEFT_Y, 1)]]
			, self::LOOK_X => [-1 => [$axis(Pad::RIGHT_X, -1)], 1 => [$axis(Pad::RIGHT_X, 1)]]
			, self::LOOK_Y => [-1 => [$axis(Pad::RIGHT_Y, -1)], 1 => [$axis(Pad::RIGHT_Y, 1)]]
			, self::LEFT_TRIGGER => [1 => [$axis(Pad::LT, 1)]], self::RIGHT_TRIGGER => [1 => [$axis(Pad::RT, 1)]]
			, self::PAD_A => [1 => [$button(Pad::A)]], self::PAD_B => [1 => [$button(Pad::B)]]
			, self::PAD_X => [1 => [$button(Pad::X)]], self::PAD_Y => [1 => [$button(Pad::Y)]]
			, self::PAD_LB => [1 => [$button(Pad::LB)]], self::PAD_RB => [1 => [$button(Pad::RB)]]
			, self::PAD_BACK => [1 => [$button(Pad::BACK)]], self::PAD_LS => [1 => [$button(Pad::LEFT_STICK)]]
			, self::PAD_RS => [1 => [$button(Pad::RIGHT_STICK)]], self::PAD_UP => [1 => [$button(Pad::UP)]]
			, self::PAD_DOWN => [1 => [$button(Pad::DOWN)]], self::PAD_LEFT => [1 => [$button(Pad::LEFT)]]
			, self::PAD_RIGHT => [1 => [$button(Pad::RIGHT)]]
		];
	}

	/**
	 * The rows of the Controls pages, each a role, a direction, what it does and the one device it belongs to.
	 * @return array<string,array> BindingMenu rows.
	 */
	public static function rows(): array
	{
		$keys = [Source::KEYBOARD];
		$pad = [Source::CONTROLLER];

		return [
			'move-forward' => [self::MOVE, 1, 'Forward, accelerate', $keys]
			, 'move-back' => [self::MOVE, -1, 'Back, brake', $keys]
			, 'side-left' => [self::SIDE, -1, 'Left, steer left', $keys]
			, 'side-right' => [self::SIDE, 1, 'Right, steer right', $keys]
			, 'rise-down' => [self::RISE, -1, 'Down, dive', $keys]
			, 'rise-up' => [self::RISE, 1, 'Up, climb', $keys]
			, 'fast' => [self::FAST, 1, 'Fast, nitrous', $keys]
			, 'brake' => [self::BRAKE, 1, 'Handbrake, launch', $keys]
			, 'rudder-left' => [self::RUDDER, -1, 'Rudder left', $keys]
			, 'rudder-right' => [self::RUDDER, 1, 'Rudder right', $keys]
			, 'fire' => [self::FIRE, 1, 'Vulcan', $keys]
			, 'fly' => [self::FLY, 1, 'Free flight', $keys]
			, 'car' => [self::CAR, 1, 'Drive car', $keys]
			, 'craft' => [self::CRAFT, 1, 'Watercraft', $keys]
			, 'jet' => [self::JET, 1, 'Fly F5', $keys]
			, 'lights' => [self::LIGHTS, 1, 'Lights', $keys]
			, 'restart' => [self::RESTART, 1, 'Restart race', $keys]
			, 'map' => [self::MAP, 1, 'Map', $keys]
			, 'wide-map' => [self::WIDE_MAP, 1, 'Wide map', $keys]
			, 'view' => [self::VIEW, 1, 'F5 view', $keys]
			, 'target' => [self::TARGET, 1, 'Next target', $keys]
			, 'camera' => [self::CAMERA, 1, 'Reset camera', $keys]
			, 'freeze' => [self::FREEZE, 1, 'Freeze the world', $keys]
			, 'lab' => [self::LAB, 1, 'Landscape Lab', $keys]
			, 'road' => [self::ROAD, 1, 'Return to road', $keys]
			, 'handling' => [self::HANDLING, 1, 'F5 handling', $keys]
			, 'song-previous' => [self::PREVIOUS_SONG, 1, 'Previous song', $keys]
			, 'song-next' => [self::NEXT_SONG, 1, 'Next song', $keys]
			, 'key-look-left' => [self::KEY_LOOK_X, -1, 'Look left', $keys]
			, 'key-look-right' => [self::KEY_LOOK_X, 1, 'Look right', $keys]
			, 'key-look-up' => [self::KEY_LOOK_Y, -1, 'Look ahead', $keys]
			, 'key-look-down' => [self::KEY_LOOK_Y, 1, 'Look back', $keys]
			, 'stick-left' => [self::STICK_X, -1, 'Left, steer left', $pad]
			, 'stick-right' => [self::STICK_X, 1, 'Right, steer right', $pad]
			, 'stick-forward' => [self::STICK_Y, -1, 'Forward, dive', $pad]
			, 'stick-back' => [self::STICK_Y, 1, 'Back, climb', $pad]
			, 'look-left' => [self::LOOK_X, -1, 'Look left', $pad]
			, 'look-right' => [self::LOOK_X, 1, 'Look right', $pad]
			, 'look-up' => [self::LOOK_Y, -1, 'Look ahead', $pad]
			, 'look-down' => [self::LOOK_Y, 1, 'Look back', $pad]
			, 'left-trigger' => [self::LEFT_TRIGGER, 1, 'Brake, down', $pad]
			, 'right-trigger' => [self::RIGHT_TRIGGER, 1, 'Accelerate, up', $pad]
			, 'pad-a' => [self::PAD_A, 1, 'Handbrake, launch', $pad]
			, 'pad-b' => [self::PAD_B, 1, 'Slower, expert F5', $pad]
			, 'pad-x' => [self::PAD_X, 1, 'Lights, vulcan', $pad]
			, 'pad-y' => [self::PAD_Y, 1, 'Faster, expert F5', $pad]
			, 'pad-lb' => [self::PAD_LB, 1, 'Nitrous', $pad]
			, 'pad-rb' => [self::PAD_RB, 1, 'Next song with Back', $pad]
			, 'pad-back' => [self::PAD_BACK, 1, 'F5 handling', $pad]
			, 'pad-ls' => [self::PAD_LS, 1, 'Fast, wide map', $pad]
			, 'pad-rs' => [self::PAD_RS, 1, 'F5 view, back to road', $pad]
			, 'pad-up' => [self::PAD_UP, 1, 'Board F5, next target', $pad]
			, 'pad-down' => [self::PAD_DOWN, 1, 'Wide map, free flight', $pad]
			, 'pad-left' => [self::PAD_LEFT, 1, 'Drive car', $pad]
			, 'pad-right' => [self::PAD_RIGHT, 1, 'Watercraft', $pad]
		];
	}

	/**
	 * Tell whether a key or button may play a role. Escape, Start and Guide always belong to the pause menu.
	 * @param Source $source A key or button pressed on a Controls page.
	 * @return bool False for Escape, Start and Guide.
	 */
	public static function allowed(Source $source): bool
	{
		return !($source->kind === Source::KEY && $source->code === Key::ESCAPE)
			&& !($source->kind === Source::PAD_BUTTON && in_array($source->code, [Pad::START, Pad::GUIDE], true));
	}

	/**
	 * Translate a KeyboardEvent code to the engine's key, as on a US keyboard.
	 * @param string $code A KeyboardEvent code, such as KeyW or ArrowUp.
	 * @return ?int The key, or null for one the sandbox does not take.
	 */
	public static function key(string $code): ?int
	{
		if(preg_match('/^Key([A-Z])$/', $code, $match)) return ord(strtolower($match[1]));
		if(preg_match('/^Digit([0-9])$/', $code, $match)) return ord($match[1]);
		if(preg_match('/^F([1-9]|1[0-2])$/', $code, $match)) return Key::F1 + (int)$match[1] - 1;
		if(preg_match('/^Numpad([0-9])$/', $code, $match)) return Key::KEYPAD_1 + ((int)$match[1] + 9) % 10;

		return [
			'Space' => Key::SPACE, 'Enter' => Key::ENTER, 'NumpadEnter' => Key::KEYPAD_ENTER, 'Escape' => Key::ESCAPE
			, 'Tab' => Key::TAB, 'Backspace' => Key::BACKSPACE, 'ArrowLeft' => Key::LEFT, 'ArrowRight' => Key::RIGHT
			, 'ArrowUp' => Key::UP, 'ArrowDown' => Key::DOWN, 'ShiftLeft' => Key::LEFT_SHIFT
			, 'ShiftRight' => Key::RIGHT_SHIFT, 'ControlLeft' => Key::LEFT_CTRL, 'ControlRight' => Key::RIGHT_CTRL
			, 'AltLeft' => Key::LEFT_ALT, 'AltRight' => Key::RIGHT_ALT, 'CapsLock' => Key::CAPS_LOCK
			, 'Insert' => Key::INSERT, 'Delete' => Key::DELETE, 'Home' => Key::HOME, 'End' => Key::END
			, 'PageUp' => Key::PAGE_UP, 'PageDown' => Key::PAGE_DOWN, 'Minus' => ord('-'), 'Equal' => ord('=')
			, 'BracketLeft' => ord('['), 'BracketRight' => ord(']'), 'Backslash' => ord('\\'), 'Semicolon' => ord(';')
			, 'Quote' => ord('\''), 'Backquote' => ord('`'), 'Comma' => ord(','), 'Period' => ord('.')
			, 'Slash' => ord('/')
		][$code] ?? null;
	}

	/**
	 * Take what the page holds: keys by code, keys tapped and let go between two reads, and the pad.
	 * @param mixed $raw The packet's raw section: 'keys' and 'taps' as lists of KeyboardEvent codes, and 'pad' with
	 * 'axes', both sticks then both triggers, and 'buttons', the held standard-layout indices. Null leaves things held.
	 * @return void Updates ActionInput, releasing whatever is no longer held.
	 */
	public function feed(mixed $raw): void
	{
		if(!is_array($raw)) return;

		$this->input->beginPoll();
		$now = [];

		foreach(is_array($raw['keys'] ?? null) ? $raw['keys'] : [] as $code)
		if(is_string($code) && ($key = self::key($code)) !== null) $now[(new Source(Source::KEY, $key))->id()] = [new Source(Source::KEY, $key), 1.];

		$pad = is_array($raw['pad'] ?? null) ? $raw['pad'] : [];

		foreach(is_array($pad['buttons'] ?? null) ? $pad['buttons'] : [] as $index)
		if(is_int($index) && isset(self::STANDARD_BUTTONS[$index]))
		{
			$source = new Source(Source::PAD_BUTTON, self::STANDARD_BUTTONS[$index]);
			$now[$source->id()] = [$source, 1.];
		}

		foreach(self::AXES as $i => $axis)
		{
			$value = $pad['axes'][$i] ?? 0;

			if(!(is_int($value) || is_float($value)) || !is_finite((float)$value) || $value == 0) continue;

			$source = new Source(Source::PAD_AXIS, $axis, $value < 0 ? -1 : 1);
			$now[$source->id()] = [$source, min(1., abs((float)$value))];
		}

		foreach($this->held as $id => [$source]) if(!isset($now[$id])) $this->input->hold($source, 0.);

		// A key pressed and let go between two reads still counts as one press.
		foreach(is_array($raw['taps'] ?? null) ? $raw['taps'] : [] as $code)
		if(is_string($code) && ($key = self::key($code)) !== null)
		{
			$source = new Source(Source::KEY, $key);

			if(isset($now[$source->id()])) continue;

			$this->input->hold($source, 1.);
			$this->input->hold($source, 0.);
		}

		foreach($now as [$source, $value]) $this->input->hold($source, $value);

		$this->held = $now;
	}

	/**
	 * Read the roles as the session has always read the page: the usual key codes, the pad, and the commands.
	 * @param bool $gameplay Whether the world takes input. While a menu is open, presses are used up and nothing
	 * else comes out, so a press in the menu does not act on the world afterward.
	 * @return array{keys:array<string,bool>,pad:list<float|int>,actions:list<string>,page:list<string>} Session
	 * input, and the requests for the page: the Lab to slide and songs to skip.
	 */
	public function step(bool $gameplay = true): array
	{
		$frame = $this->input->consume();
		$keys = $actions = $page = [];
		$keyboard = $frame->devices[Source::KEYBOARD] ?? [];
		$pad = $frame->devices[Source::CONTROLLER] ?? [];
		$was = $this->was;

		/**
		 * Tell whether a role was pressed since the last step: a counted press of a key or button, or a stick or
		 * trigger bound to it passing halfway.
		 * @param int $role A role.
		 * @return bool Whether it was pressed.
		 */
		$pressed = static fn(int $role): bool => ($frame->presses[$role] ?? 0) > 0
			|| (abs($frame->values[$role] ?? 0) >= .5 && ($was[$role] ?? 0) < .5);

		/**
		 * Tell whether a pad role is held at least halfway.
		 * @param int $role A pad role.
		 * @return bool Whether it is down.
		 */
		$down = static fn(int $role): bool => ($pad[$role] ?? 0) >= .5;

		foreach(self::KEY_CODES as $role => $codes)
		foreach($codes as $direction => $code)
		if(($keyboard[$role] ?? 0) * $direction >= .5) $keys[$code] = true;

		foreach(self::KEY_COMMANDS as $role => $command) if($pressed($role)) $actions[] = $command;

		if($pressed(self::BRAKE)) $actions[] = 'jet-launch';

		if($pressed(self::LAB)) $page[] = 'lab-slide';

		// The song keys skip as Back with a shoulder does.
		if($pressed(self::PREVIOUS_SONG)) $page[] = 'music-previous';

		if($pressed(self::NEXT_SONG)) $page[] = 'music-next';

		// Back with a shoulder skips a song, and that shoulder stays the music's until it is let go.
		$back = $down(self::PAD_BACK);
		$shoulders = ($down(self::PAD_LB) ? Session::PAD_LB : 0) | ($down(self::PAD_RB) ? Session::PAD_RB : 0);
		$this->musicShoulders &= $shoulders;

		if($back && ($was[self::PAD_BACK] ?? 0) < .5) $this->backUsed = false;

		if($back && $shoulders)
		{
			$fresh = $shoulders & ~$this->musicShoulders;

			if($fresh === Session::PAD_LB) $page[] = 'music-previous';

			if($fresh === Session::PAD_RB) $page[] = 'music-next';

			$this->musicShoulders = $shoulders;
			$this->backUsed = true;
		}

		foreach(self::PAD_COMMANDS as $role => $command)
		{
			if(!$pressed($role)) continue;

			if($back && ($role === self::PAD_DOWN || $role === self::PAD_Y))
			{
				$actions[] = $role === self::PAD_DOWN ? 'fly' : 'race-reset';
				$this->backUsed = true;
			}
			else $actions[] = $command;
		}

		// Back let go without a combination switches the F5's handling.
		if(!$back && ($was[self::PAD_BACK] ?? 0) >= .5 && !$this->backUsed) $actions[] = 'jet-controls';

		// Y and B together change the F5's view once, and keep their speed buttons released until both are up.
		if(!$down(self::PAD_Y) && !$down(self::PAD_B)) $this->viewChord = false;

		if(!$back && $down(self::PAD_Y) && $down(self::PAD_B) && !$this->viewChord)
		{
			$actions[] = 'jet-view';
			$this->viewChord = true;
		}

		$bits = 0;

		foreach(self::BUTTON_BITS as $role => $bit) if($down($role)) $bits |= $bit;

		$bits &= ~$this->musicShoulders;

		if($this->viewChord || $back) $bits &= ~(Session::PAD_Y | Session::PAD_B);

		$this->was = array_map('abs', $frame->values);

		/**
		 * Read a pad role's strength for the session's pad.
		 * @param int $role A pad role.
		 * @return float Its signed strength, to three places.
		 */
		$value = static fn(int $role): float => round((float)($pad[$role] ?? 0), 3);

		/**
		 * Read a look axis: the right stick, or the look keys while the stick rests.
		 * @param int $stick The pad's look role.
		 * @param int $keys The keyboard's look role.
		 * @return float Its signed strength, to three places.
		 */
		$look = static fn(int $stick, int $keys): float => round((float)(($pad[$stick] ?? 0) ?: ($keyboard[$keys] ?? 0)), 3);
		$out = [
			'keys' => $keys
			, 'pad' => [$value(self::STICK_X), $value(self::STICK_Y), $look(self::LOOK_X, self::KEY_LOOK_X)
				, $look(self::LOOK_Y, self::KEY_LOOK_Y)
				, $value(self::LEFT_TRIGGER), $value(self::RIGHT_TRIGGER), $bits]
			, 'actions' => $actions
			, 'page' => $page
		];

		return $gameplay ? $out : ['keys' => [], 'pad' => [0, 0, 0, 0, 0, 0, 0], 'actions' => [], 'page' => $page];
	}

	/**
	 * Name what plays each role in the hints, where it is not the usual key or button. The hints draw the usual ones
	 * as button art; ControlHints swaps in these names.
	 * @param string $theme keyboard, or a pad family.
	 * @return array<string,string> Replacements by hint symbol.
	 */
	public function hintNames(string $theme): array
	{
		$pad = $theme !== 'keyboard' && $theme !== 'touch';
		$symbols = $pad
			? ['⬲' => [[self::STICK_X, -1], [self::STICK_X, 1], [self::STICK_Y, -1], [self::STICK_Y, 1]]
				, '▦' => [[self::LOOK_X, -1], [self::LOOK_X, 1], [self::LOOK_Y, -1], [self::LOOK_Y, 1]]
				, '❻' => [[self::LEFT_TRIGGER, 1]], '❼' => [[self::RIGHT_TRIGGER, 1]], '⓿' => [[self::PAD_A, 1]]
				, '❶' => [[self::PAD_B, 1]], '❷' => [[self::PAD_X, 1]], '❸' => [[self::PAD_Y, 1]]
				, '❹' => [[self::PAD_LB, 1]], '❺' => [[self::PAD_RB, 1]], '❽' => [[self::PAD_BACK, 1]]
				, '❿' => [[self::PAD_LS, 1]], '⓫' => [[self::PAD_RS, 1]], '↑' => [[self::PAD_UP, 1]]
				, '↓' => [[self::PAD_DOWN, 1]]]
			: ['⬲' => [[self::MOVE, 1], [self::SIDE, -1], [self::MOVE, -1], [self::SIDE, 1]]
				, '🡩' => [[self::MOVE, 1]], '🡫' => [[self::MOVE, -1]], '🡨' => [[self::SIDE, -1]], '🡪' => [[self::SIDE, 1]]
				, '❹' => [[self::RISE, -1]], '❺' => [[self::RISE, 1]], '❷' => [[self::FAST, 1]], '⓿' => [[self::BRAKE, 1]]
				, 'Z' => [[self::RUDDER, -1]], 'X' => [[self::RUDDER, 1]], 'G' => [[self::FIRE, 1]], 'L' => [[self::LIGHTS, 1]]
				, 'F' => [[self::FLY, 1]], 'T' => [[self::TARGET, 1]], 'V' => [[self::VIEW, 1]], 'K' => [[self::ROAD, 1]]];
		$defaults = self::defaults();
		$device = $pad ? Source::CONTROLLER : Source::KEYBOARD;
		$names = [];

		foreach($symbols as $symbol => $roles)
		{
			$changed = false;
			$parts = [];

			foreach($roles as [$role, $direction])
			{
				$sources = $this->bindings->sources($role, $direction, $device);
				$usual = array_values(array_filter($defaults[$role][$direction], static fn(Source $s): bool => $s->device() === $device));
				$changed = $changed || array_map(static fn(Source $s): string => $s->id(), $sources)
					!== array_map(static fn(Source $s): string => $s->id(), $usual);
				$parts[] = $sources ? self::name($sources[0], $theme) : '-';
			}

			// An added alternative leaves the usual key or button first, and the hint as it was.
			if($changed && implode(' ', $parts) !== $symbol) $names[$symbol] = implode(' ', $parts);
		}

		return $names;
	}

	/**
	 * Name one key or button briefly, as button art where the font has it, and with no spaces.
	 * @param Source $source A key, button or axis half.
	 * @param string $theme The input family, for button names.
	 * @return string Button art, a letter or a short word.
	 */
	public static function name(Source $source, string $theme): string
	{
		if($source->kind === Source::KEY)
		return [
			Key::SPACE => '⓿', Key::LEFT_SHIFT => '❷', Key::RIGHT_SHIFT => '❷', Key::LEFT_CTRL => '❶'
			, Key::RIGHT_CTRL => '❶', Key::UP => '↑', Key::DOWN => '↓', Key::LEFT => '←', Key::RIGHT => '→'
		][$source->code] ?? str_replace(' ', '', $source->label($theme));

		return $source->hint() ?? str_replace(' ', '', $source->label($theme));
	}

	/**
	 * The profile as JSON for the page to keep.
	 * @return string The engine's serialized bindings.
	 */
	public function save(): string { return json_encode($this->bindings, JSON_THROW_ON_ERROR); }

	/**
	 * Restore bindings the page kept, skipping anything not allowed or not understood.
	 * @param ?string $json What save() gave, or null.
	 * @return void Leaves the defaults for anything missing.
	 */
	public function load(?string $json): void
	{
		$data = is_string($json) && $json !== '' ? json_decode($json, true) : null;

		if(is_array($data)) $this->bindings->restore($data, self::allowed(...));

		$this->input->reset();
		$this->held = [];
	}

	/**
	 * Restore one device's usual keys or buttons.
	 * @param string $device Source::KEYBOARD or Source::CONTROLLER.
	 * @return void Leaves the other device's bindings as they are.
	 */
	public function reset(string $device): void
	{
		$this->bindings->reset($device);
		$this->input->reset();
		$this->held = [];
	}
}
