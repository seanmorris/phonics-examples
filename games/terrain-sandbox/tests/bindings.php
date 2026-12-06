<?php
declare(strict_types=1);
// The player's bindings turn the page's raw keys and pad into the input the session has always read.
require dirname(__DIR__, 3) . '/packages/terrain-phonics/autoload.php';
require dirname(__DIR__) . '/autoload.php';

use Phonics\Input\Key;
use Phonics\Input\Pad;
use Phonics\Input\Source;
use TerrainSandbox\ControlHints;
use TerrainSandbox\SandboxBindings;
use TerrainSandbox\Session;

$checks = 0;

/**
 * Count a check, or stop with its message.
 * @param bool $condition What must hold.
 * @param string $message What it means.
 * @return void Throws when the condition fails.
 */
function expect(bool $condition, string $message): void
{
	global $checks;

	if(!$condition) throw new RuntimeException($message);

	$checks++;
}

/**
 * Feed one read of the page and step once.
 * @param SandboxBindings $bindings The player's bindings.
 * @param list<string> $keys Key codes held.
 * @param array $pad 'axes' and 'buttons' as the page sends them.
 * @param list<string> $taps Keys pressed and let go since the last read.
 * @param bool $gameplay Whether the world takes input.
 * @return array What step() gives.
 */
function read(SandboxBindings $bindings, array $keys = [], array $pad = [], array $taps = [], bool $gameplay = true): array
{
	$bindings->feed(['keys' => $keys, 'taps' => $taps, 'pad' => $pad + ['axes' => [], 'buttons' => []]]);

	return $bindings->step($gameplay);
}

$b = new SandboxBindings;
$out = read($b, ['KeyW', 'KeyA', 'ShiftRight', 'Space', 'KeyQ']);
expect($out['keys'] == ['KeyW' => true, 'KeyA' => true, 'KeyQ' => true, 'ShiftLeft' => true, 'Space' => true],
	'The usual keys reach the session as their usual codes, either Shift as the left one');
expect($out['actions'] === ['jet-launch'] && $out['pad'] === [0., 0., 0., 0., 0., 0., 0], 'Space launches once, on its press');
$out = read($b, ['KeyW', 'KeyA', 'ShiftRight', 'Space', 'KeyQ']);
expect($out['actions'] === [] && isset($out['keys']['Space']), 'Holding a key sends no second command');
$out = read($b, [], [], ['KeyL', 'KeyH']);
expect($out['actions'] === ['headlights'] && $out['page'] === ['lab-slide'] && $out['keys'] === [],
	'A tap between two reads still sends its command, and H asks the page to slide the Lab');
$out = read($b, ['KeyF', 'KeyC', 'KeyB', 'KeyJ', 'KeyR', 'KeyM', 'KeyN', 'KeyV', 'KeyT', 'Home', 'KeyP', 'KeyG', 'KeyZ']);
expect($out['actions'] === ['fly', 'car', 'craft', 'jet', 'race-reset', 'vehicle-map', 'vehicle-wide-map', 'jet-view', 'jet-target',
	'reset-camera', 'pause'] && isset($out['keys']['KeyG'], $out['keys']['KeyZ']), 'Every command key sends its usual command');
read($b);

// The keyboard also does what the pad alone did: return to the road, switch the F5's handling, skip songs and look.
$out = read($b, [], [], ['KeyK', 'KeyY', 'BracketLeft', 'BracketRight']);
expect($out['actions'] === ['recover-road', 'jet-controls'] && $out['page'] === ['music-previous', 'music-next'],
	'K returns to the road, Y switches the handling, and the brackets skip songs');
$out = read($b, ['ArrowLeft', 'ArrowDown']);
expect($out['pad'][2] === -1. && $out['pad'][3] === 1. && $out['keys'] === [], 'The arrows look left and back through the pad\'s look');
$out = read($b, ['ArrowLeft'], ['axes' => [0, 0, .4, 0]]);
expect($out['pad'][2] === .4, 'The right stick wins over the look keys while it is moved');
read($b);
expect(ControlHints::entries('car', 'keyboard', roadRecovery: true)[6] === 'K Return to road', 'The car\'s hints name K for the road');

// The pad: sticks and triggers as they are, buttons as bits, and the usual presses as commands.
$out = read($b, [], ['axes' => [.5, -1, .25, 0, .3, .8], 'buttons' => [0, 4]]);
expect($out['pad'] === [.5, -1., .25, 0., .3, .8, Session::PAD_A | Session::PAD_LB] && $out['actions'] === ['jet-launch'],
	'The pad reaches the session as sticks, triggers and button bits, and A launches on its press');
$out = read($b, [], ['buttons' => [12, 13, 14, 15, 2, 3, 10, 11]]);
expect($out['actions'] === ['pad-up', 'car', 'craft', 'pad-down', 'pad-y', 'pad-x', 'vehicle-wide-map', 'pad-rs'],
	'D-pad, face and stick buttons send their usual commands');
read($b);
$out = read($b, [], ['buttons' => [8]]);
expect($out['actions'] === [], 'Back does nothing on its press');
$out = read($b);
expect($out['actions'] === ['jet-controls'], 'Back let go alone switches the F5 handling');
read($b, [], ['buttons' => [8]]);
$out = read($b, [], ['buttons' => [8, 13, 3]]);
expect($out['actions'] === ['fly', 'race-reset'] && $out['pad'][6] === 0, 'Back with D-pad down flies, with Y restarts, and masks Y');
$out = read($b);
expect($out['actions'] === [], 'Back let go after a combination does not switch the handling');
read($b, [], ['buttons' => [8]]);
$out = read($b, [], ['buttons' => [8, 5]]);
expect($out['page'] === ['music-next'] && $b->musicShoulders === Session::PAD_RB && $out['pad'][6] === 0, 'Back with RB skips a song');
$out = read($b, [], ['buttons' => [5]]);
expect($out['page'] === [] && $out['pad'][6] === 0 && $b->musicShoulders === Session::PAD_RB, 'RB stays the music\'s until let go');
$out = read($b);
expect($b->musicShoulders === 0 && $out['actions'] === [], 'Letting go returns RB, and the combination keeps the handling');
$out = read($b, [], ['buttons' => [3, 1]]);
expect(in_array('jet-view', $out['actions'], true) && $out['pad'][6] === 0, 'Y and B together change the view and hold back their speed');
$out = read($b, [], ['buttons' => [3]]);
expect($out['pad'][6] === 0 && !in_array('jet-view', $out['actions'], true), 'Y stays held back until both are up');
read($b);

// A menu takes presses: they do nothing in the world, then or afterward.
$out = read($b, ['KeyF'], [], [], false);
expect($out['actions'] === [] && $out['keys'] === [], 'While a menu is open the world gets nothing');
$out = read($b, ['KeyF']);
expect($out['actions'] === [] && $out['keys'] === [], 'A key pressed in the menu does not act when the menu closes');
read($b);

// Rebinding moves a role to another key, and the usual key stops playing it.
$b->bindings->remove(SandboxBindings::MOVE, 1, new Source(Source::KEY, ord('w')));
$b->bindings->bind(SandboxBindings::MOVE, 1, new Source(Source::KEY, ord('i')));
$out = read($b, ['KeyI']);
expect($out['keys'] === ['KeyW' => true], 'I now drives forward');
$out = read($b, ['KeyW']);
expect($out['keys'] === [], 'W no longer does');
$b->bindings->remove(SandboxBindings::PAD_DOWN, 1, new Source(Source::PAD_BUTTON, Pad::DOWN));
$b->bindings->bind(SandboxBindings::PAD_DOWN, 1, new Source(Source::PAD_AXIS, Pad::RIGHT_Y, 1), 'replace');
read($b);
$out = read($b, [], ['axes' => [0, 0, 0, .7]]);
expect(in_array('pad-down', $out['actions'], true), 'A command bound to a stick fires as the stick passes halfway');
$out = read($b, [], ['axes' => [0, 0, 0, .9]]);
expect(!in_array('pad-down', $out['actions'], true), 'and only once while it stays there');
read($b);

$names = $b->hintNames('keyboard');
expect(($names['🡩'] ?? '') === 'I' && ($names['⬲'] ?? '') === 'I A S D' && !isset($names['🡫']), 'The hints name the rebound key');
expect(ControlHints::entries('car', 'keyboard', names: $names)[0] === 'I Accelerate'
	&& ControlHints::entries('fly', 'keyboard', names: $names)[0] === 'I A S D Fly', 'Hint entries show the rebound key');
expect(($b->hintNames('xbox')['↓'] ?? '') === '🡳' && !isset($b->hintNames('xbox')['⓿']), 'The pad hints show D-pad down now on the right stick, and nothing else changed');

// The page keeps the bindings; Escape and Start never play a role.
$saved = $b->save();
$restored = new SandboxBindings;
$restored->load($saved);
expect(read($restored, ['KeyI'])['keys'] === ['KeyW' => true], 'Bindings restored from the page drive the same way');
$tampered = json_decode($saved, true);
$tampered[SandboxBindings::FLY][1][Source::KEYBOARD] = [['kind' => Source::KEY, 'code' => Key::ESCAPE, 'sign' => 1]];
$guarded = new SandboxBindings;
$guarded->load(json_encode($tampered));
expect($guarded->bindings->sources(SandboxBindings::FLY, 1, Source::KEYBOARD)[0]->code === ord('f'), 'A saved Escape binding is refused');
expect(!SandboxBindings::allowed(new Source(Source::PAD_BUTTON, Pad::START)) && SandboxBindings::allowed(new Source(Source::PAD_BUTTON, Pad::BACK)),
	'Start is the menu\'s; Back can be rebound');
$restored->reset(Source::KEYBOARD);
expect(read($restored, ['KeyW'])['keys'] === ['KeyW' => true], 'Restoring the keyboard brings W back');
$broken = new SandboxBindings;
$broken->load('{not json');
expect(read($broken, ['KeyW'])['keys'] === ['KeyW' => true], 'Unreadable saved bindings leave the usual ones');

// Every row names a role and direction the profile has, on one device.
$defaults = SandboxBindings::defaults();
// A row's label shares it with the keys or buttons bound, in 49% of the panel less its padding.
$menuFont = TerrainSandbox\SandboxMenu::font();
$room = (TerrainSandbox\SandboxMenu::WIDTH - 32) * .49 - 4;
foreach(SandboxBindings::rows() as $id => [$code, $direction, $label, $devices])
	expect(isset($defaults[$code][$direction]) && count($devices) === 1 && $label !== ''
		&& $menuFont->width('> ' . $label, 2) <= $room, "Row $id belongs to the profile and its label fits");
expect(SandboxBindings::key('KeyQ') === ord('q') && SandboxBindings::key('Numpad0') === Key::KEYPAD_1 + 9
	&& SandboxBindings::key('Numpad1') === Key::KEYPAD_1 && SandboxBindings::key('F12') === Key::F1 + 11
	&& SandboxBindings::key('IntlRo') === null, 'Key codes translate as on a US keyboard');

// The pause menu's Controls page lists the controls and opens the engine's binding pages, one for each device.
$stored = ['bindings' => ''];
$menu = new TerrainSandbox\SandboxMenu(static fn(string $name): mixed => $name === 'tracks' ? '["Off"]' : 50,
	static fn(): bool => true,
	static function(string $command) use (&$stored): ?string {
		$stored['requests'][] = $command;
		if($command === 'bindings-load') return $stored['bindings'];
		if(str_starts_with($command, 'bindings-save:')) $stored['bindings'] = substr($command, 14);
		return null;
	});
$session = new Session(['worldSize' => 256, 'heightScale' => 0, 'detailAmplitude' => 0]);
$menu->open($session);
$controls = ($menu->items($session)['options']['children']['controls']['children'])();
$visible = array_keys(array_filter($controls, static fn(array $row): bool => empty($row['hidden'])));
expect(array_slice($visible, 0, 3) === ['list', 'keyboard', 'controller'] && isset($controls['list']['text']),
	'Controls lists the controls, then the keyboard and gamepad pages');
expect($controls['pause-hint']['label'] === 'Pause menu: Escape / Start', 'The fixed pause controls are named');
$keyboardRows = ($controls['keyboard']['children'])();
$padRows = ($controls['controller']['children'])();
expect(isset($keyboardRows['move-forward'], $keyboardRows['lab']) && !isset($keyboardRows['stick-left'], $keyboardRows['pad-a'])
	&& isset($padRows['stick-left'], $padRows['pad-a']) && !isset($padRows['move-forward']), 'Each device page shows only its own roles');
$actions = ($keyboardRows['move-forward']['children'])();
$actions['add-binding']['callback']($menu->menu);
$stored['requests'] = [];
$menu->request(['lab-slide', 'music-next']);
expect($stored['requests'] === [], 'Keys entered during binding capture cannot toggle the Lab or skip a song');
// Restoring a device's defaults saves through the page, and a saved profile comes back with a new menu.
$menu->bindings->bindings->remove(SandboxBindings::FLY, 1, new Source(Source::KEY, ord('f')));
$menu->bindings->bindings->bind(SandboxBindings::FLY, 1, new Source(Source::KEY, ord('u')));
$keyboardRows['defaults']['callback']();
expect($stored['bindings'] !== '' && $menu->bindings->bindings->sources(SandboxBindings::FLY, 1, Source::KEYBOARD)[0]->code === ord('f'),
	'Restoring the keyboard defaults saves them in the page');
$menu->bindings->bindings->remove(SandboxBindings::FLY, 1, new Source(Source::KEY, ord('f')));
$menu->bindings->bindings->bind(SandboxBindings::FLY, 1, new Source(Source::KEY, ord('u')));
(new ReflectionMethod($menu, 'saveBindings'))->invoke($menu);
expect(($session->hintNames['keyboard']['F'] ?? '') === 'U', 'Saving shows the new key in the session\'s hints');
$session->mode = 'car';
expect(in_array('U Fly', $session->hint(), true), 'The car\'s hints name K for flying');
$session->inputTheme = 'keyboard';
$page = $menu->controlsPage($session);
expect(in_array(['name' => 'Fly', 'value' => 'U'], $page, true), 'The controls list names U for flying');
$again = new TerrainSandbox\SandboxMenu(static fn(string $name): mixed => $name === 'tracks' ? '["Off"]' : 50,
	static fn(): bool => true, static fn(string $command): ?string => $command === 'bindings-load' ? $stored['bindings'] : null);
expect($again->bindings->bindings->sources(SandboxBindings::FLY, 1, Source::KEYBOARD)[0]->code === ord('u'), 'A new menu loads the saved keys');

echo "Landscape sandbox bindings: $checks checks passed\n";
