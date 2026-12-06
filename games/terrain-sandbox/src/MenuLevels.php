<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\TerrainAppearance;

/**
 * The front menu's levels, read from two directories of sandbox saves.
 *
 * A circuit is a save from the Lab with a circuit applied, in assets/circuits. A journey is a save of a built
 * journey, in assets/journeys. Saves may be plain .json, as the Lab's Save writes them, or gzipped .json.gz. Each
 * directory's manifest.json lists its levels in the order the menu shows them and holds what a save does not: the
 * name on the menu, and for a circuit its rivals. A save that the manifest does not list still appears, after the
 * listed ones, in name order. Everything else the menu shows comes from the save itself, read when the level is
 * first shown: the lap's length, the landscapes of a journey, and the picture of the land with its road.
 */
final class MenuLevels
{
	/** Longest manifest or save the menu reads, unpacked, in bytes. */
	private const MAX_BYTES = 16777216;

	/**
	 * List the levels.
	 * @param string $assets The game's assets directory.
	 * @return array{circuits: list<array>, journeys: list<array>} For each level its 'id', the 'name' the menu
	 *         shows in capitals, the save's 'file', and for a circuit its 'rivals': null for one rival of the game's
	 *         choosing, or a list with a 'car', 'paint' and 'tint' for each, any of which may be null.
	 */
	public static function read(string $assets): array
	{
		return ['circuits' => self::directory($assets . '/circuits', 'circuits'), 'journeys' => self::directory($assets . '/journeys', 'journeys')];
	}

	private static function directory(string $directory, string $kind): array
	{
		$manifest = is_file($directory . '/manifest.json')
			? json_decode((string)file_get_contents($directory . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR) : [];
		$entries = [];

		foreach(is_array($manifest[$kind] ?? null) ? $manifest[$kind] : [] as $entry)
		{
			// An entry is a file name alone, or an object with the file and what the menu should know about it.
			if(is_string($entry)) $entry = ['file' => $entry];

			if(!is_array($entry) || !is_string($entry['file'] ?? null) || !self::save($entry['file']) || isset($entries[$entry['file']])) continue;

			if(is_file($directory . '/' . $entry['file'])) $entries[$entry['file']] = $entry;
		}

		// Saves the manifest does not mention follow the listed ones.
		$found = array_values(array_filter(@scandir($directory) ?: [], self::save(...)));
		sort($found, SORT_STRING);

		foreach($found as $file) $entries[$file] ??= ['file' => $file];

		$levels = [];

		foreach($entries as $file => $entry)
		{
			$id = preg_replace('/\.json(\.gz)?$/', '', $file);
			$level = ['id' => $id, 'name' => self::lettering(is_string($entry['name'] ?? null) ? $entry['name'] : str_replace(['-', '_'], ' ', $id)),
				'file' => $directory . '/' . $file];

			if($kind === 'circuits') $level['rivals'] = self::rivals($entry['rivals'] ?? null);

			$levels[] = $level;
		}

		return $levels;
	}

	/** Whether a file name is a save: a .json or .json.gz file in the directory itself, other than the manifest. */
	private static function save(string $file): bool
	{
		return $file !== 'manifest.json' && preg_match('/^[^\/\\\\]+\.json(\.gz)?$/', $file) === 1;
	}

	/** The menu's lettering has capitals, digits and ( ) - + & !. Anything else becomes a space. */
	private static function lettering(string $name): string
	{
		return trim((string)preg_replace('/\s+/', ' ', (string)preg_replace('/[^A-Z0-9 ()&!+-]/', ' ', strtoupper($name)))) ?: 'TRACK';
	}

	/**
	 * Read a circuit's rivals from its manifest entry.
	 * @return list<array{car: ?string, paint: ?string, tint: ?string}>|null Null when the entry names none.
	 */
	private static function rivals(mixed $rivals): ?array
	{
		if(!is_array($rivals)) return null;

		$color = static fn(mixed $hex): ?string => is_string($hex) && preg_match('/^#?([0-9a-f]{6})$/i', trim($hex), $match) ? '#' . strtolower($match[1]) : null;
		$list = [];

		foreach($rivals as $rival)
		{
			// A rival is a car's ID alone, or an object with any of its car, paint and window tint.
			if(is_string($rival)) $rival = ['car' => $rival];

			if(!is_array($rival)) continue;

			$list[] = ['car' => is_string($rival['car'] ?? null) ? $rival['car'] : null, 'paint' => $color($rival['paint'] ?? null), 'tint' => $color($rival['tint'] ?? null)];
		}

		return $list;
	}

	/**
	 * Choose the car a rival drives.
	 * @param list<string> $cars The catalog's car IDs.
	 * @param string $player The player's car.
	 * @param int $index The rival's place in the level's list, from 0.
	 * @param string|null $wanted The car the level names for it, if any.
	 * @return string The named car when the catalog has it. Otherwise a car the player is not driving: the Viper
	 *         first, then the Testarossa, then the rest in catalog order, one after another down the list.
	 */
	public static function rivalCar(array $cars, string $player, int $index, ?string $wanted): string
	{
		if($wanted !== null && in_array($wanted, $cars, true)) return $wanted;

		$pool = array_values(array_diff(array_unique(['srt-viper', 'testarossa', ...$cars]), [$player])) ?: [$player];

		return $pool[$index % count($pool)];
	}

	/** Read a save, gzipped or plain. */
	public static function document(string $file): array
	{
		$data = (string)file_get_contents($file);

		if(str_starts_with($data, "\x1f\x8b")) $data = (string)gzdecode($data, self::MAX_BYTES);

		$document = json_decode($data, true, flags: JSON_THROW_ON_ERROR);

		if(!is_array($document) || !is_array($document['landscape']['recipe'] ?? null)) throw new \RuntimeException('Not a sandbox save: ' . basename($file));

		return $document;
	}

	/**
	 * Work out what the menu shows for a level, from its save.
	 * @param array $level A level from read().
	 * @param bool $journey Whether the level is a journey.
	 * @return array For a circuit its lap length in 'miles'. For a journey the name of the landscape it starts in
	 *         as 'first' and how many 'landscapes' it crosses. For both, the 'picture' that MenuRelief draws.
	 */
	public static function describe(array $level, bool $journey): array
	{
		$document = self::document($level['file']);
		$recipe = $document['landscape']['recipe'];
		$settings = is_array($document['settings'] ?? null) ? $document['settings'] : [];
		$water = (float)($settings['waterLevel'] ?? $recipe['waterLevel'] ?? -1e9);
		$style = (string)($document['surface']['preset'] ?? $recipe['preset'] ?? '');
		$look = self::look($style, $settings, is_array($document['surface'] ?? null) ? $document['surface'] : []);

		if($journey)
		{
			// The picture is the journey's first landscape, the whole of it.
			$first = array_diff_key($recipe, ['join' => 1]);
			$name = (string)($recipe['preset'] ?? $style);
			$landscapes = isset($document['journeyNetwork']['plan'])
				? count((new JourneyNetwork($document['journeyNetwork']['plan']))->nodes)
				: 1 + count($recipe['join']['destinations'] ?? []);

			return ['first' => self::lettering(str_replace('-', ' ', $name)), 'landscapes' => $landscapes,
				'picture' => ['recipe' => $first, 'water' => $water, 'center' => [0., 0.], 'half' => (float)($first['worldSize'] ?? 32768.) / 2, 'road' => [], 'look' => $look]];
		}

		$route = $document['circuit']['route']['points'] ?? [];
		$road = self::centerline($route);

		if(count($road) < 3) throw new \RuntimeException('The save holds no circuit: ' . basename($level['file']));

		// The lap's length is the route's own, measured before the picture's line is rounded off.
		$length = 0.;

		foreach($route as $k => $p)
		{
			$next = $route[($k + 1) % count($route)];
			$length += hypot((float)$next[0] - (float)$p[0], (float)$next[1] - (float)$p[1]);
		}

		[$xs, $zs] = [array_column($road, 0), array_column($road, 1)];
		// The block is the land the road runs through, with room around it.
		$half = max(max($xs) - min($xs), max($zs) - min($zs)) / 2 * 1.45;

		return ['miles' => $length / 1609.344,
			'picture' => ['recipe' => $recipe, 'water' => $water, 'center' => [(min($xs) + max($xs)) / 2, (min($zs) + max($zs)) / 2], 'half' => max(64., $half), 'road' => $road, 'look' => $look]];
	}

	/**
	 * Even out a circuit's route into a smooth closed centerline, starting where the route starts.
	 *
	 * The route follows the survey's grid, so it steps from cell to cell. Drawn as it is, the menu's wide ribbon
	 * would wobble with every step. Points every 40 meters, then rounded off, give a line that turns as the road does.
	 * @param mixed $points The save's route: world X and Z pairs round the loop.
	 * @return list<array{float,float}>
	 */
	private static function centerline(mixed $points): array
	{
		$route = [];

		foreach(is_array($points) ? $points : [] as $point)
			if(is_array($point) && is_numeric($point[0] ?? null) && is_numeric($point[1] ?? null)) $route[] = [(float)$point[0], (float)$point[1]];

		$count = count($route);

		if($count < 3) return [];

		$even = [];
		$step = 40.;
		$carry = 0.;

		for($k = 0; $k < $count; $k++)
		{
			[$a, $b] = [$route[$k], $route[($k + 1) % $count]];
			$span = hypot($b[0] - $a[0], $b[1] - $a[1]);

			for($at = $carry; $at < $span; $at += $step) $even[] = [$a[0] + ($b[0] - $a[0]) * $at / $span, $a[1] + ($b[1] - $a[1]) * $at / $span];

			$carry = $at - $span;
		}

		$count = count($even);

		if($count < 8) return $route;

		for($pass = 0; $pass < 3; $pass++)
		{
			$round = [];

			for($k = 0; $k < $count; $k++)
			{
				[$a, $p, $b] = [$even[($k - 1 + $count) % $count], $even[$k], $even[($k + 1) % $count]];
				$round[] = [.25 * $a[0] + .5 * $p[0] + .25 * $b[0], .25 * $a[1] + .5 * $p[1] + .25 * $b[1]];
			}

			$even = $round;
		}

		return $even;
	}

	/**
	 * Choose the colors of a level's picture.
	 * @param string $style The landscape's surface preset. Three of them keep the colors their pictures began with.
	 * @param array $settings The save's settings, which hold the water's color.
	 * @param array $surface The save's surface: its 'layers' from the bottom of the stack up, and the 'fields' that
	 *        say where forest, tundra, rock and snow begin.
	 * @return array The 'style', and for the rest the sRGB color of 'water', the 'fields', and the 'layers' that
	 *        MenuRelief lays over one another: for each its 'color', whether it 'paints' the ground at all, and
	 *        the limits of height and slope it keeps to.
	 */
	private static function look(string $style, array $settings, array $surface): array
	{
		if(in_array($style, ['canyon', 'limestone', 'rolling-prairie'], true)) return ['style' => $style];

		$color = static function(mixed $hex, string $fallback): array
		{
			$hex = is_string($hex) && preg_match('/^#[0-9a-f]{6}$/i', $hex) ? $hex : $fallback;

			return [hexdec(substr($hex, 1, 2)) / 255, hexdec(substr($hex, 3, 2)) / 255, hexdec(substr($hex, 5, 2)) / 255];
		};
		$defaults = TerrainAppearance::DEFAULTS;
		$fields = [];

		foreach(['snowline', 'snowTransition', 'snowSlopeStart', 'snowSlopeEnd', 'treeline', 'rockSlopeStart', 'rockSlopeEnd', 'beachHeight', 'beachWidth'] as $key)
			$fields[$key] = (float)(is_numeric($surface['fields'][$key] ?? null) ? $surface['fields'][$key] : (is_numeric($settings[$key] ?? null) ? $settings[$key] : $defaults[$key]));

		// The beach in the game is a few meters high, too thin to see at this scale, so the picture widens it.
		$fields['beachHeight'] = max(6., 2 * $fields['beachHeight']);
		$fields['beachWidth'] = max(10., $fields['beachWidth']);
		$fields['snowTransition'] = max(1., $fields['snowTransition']);
		$rows = array_values(array_filter(is_array($surface['layers'] ?? null) ? $surface['layers'] : [], 'is_array'));
		// A layer names its parent by ID in a save.
		$places = array_flip(array_map(static fn(array $row): string => (string)($row['id'] ?? ''), $rows));
		$layers = [];

		foreach($rows as $row)
		{
			$number = static fn(string $key, float $fallback): float => is_numeric($row[$key] ?? null) ? (float)$row[$key] : $fallback;
			$parent = $row['parent'] ?? -1;
			$layers[] = ['color' => $color($row['color'] ?? null, '#808080'), 'paints' => ($row['channel'] ?? 'color') !== 'relief', 'mask' => (string)($row['mask'] ?? 'all'),
				'opacity' => $number('opacity', 1.), 'low' => $number('low', -1e6), 'high' => $number('high', 1e6), 'fade' => max(1e-4, $number('fade', 10.)),
				'slopeLow' => $number('slopeLow', 0.), 'slopeHigh' => $number('slopeHigh', 1.), 'slopeFade' => max(1e-5, $number('slopeFade', .05)),
				'datum' => (string)($row['datum'] ?? 'absolute'), 'period' => $number('period', 0.),
				'parent' => is_string($parent) ? ($places[$parent] ?? -1) : (is_int($parent) ? $parent : -1)];
			// Most layers are limited by height or by slope, seldom both, so MenuRelief skips the limit that is not there.
			$last = array_key_last($layers);
			$layers[$last]['banded'] = $layers[$last]['low'] > -1e6 || $layers[$last]['high'] < 1e6;
			$layers[$last]['sloped'] = $layers[$last]['slopeLow'] > 0. || $layers[$last]['slopeHigh'] < 1.;
		}

		// A save without layers is drawn in the plain colors of its settings: grass, with rock on the slopes.
		if(!$layers)
			$layers = [['color' => $color($settings['grassColor'] ?? null, $defaults['grassColor'])], ['color' => $color($settings['rockColor'] ?? null, $defaults['rockColor']), 'paints' => true,
				'mask' => 'slabs', 'opacity' => 1., 'low' => -1e6, 'high' => 1e6, 'fade' => 10., 'slopeLow' => 0., 'slopeHigh' => 1., 'slopeFade' => .05, 'datum' => 'absolute', 'period' => 0., 'parent' => -1,
				'banded' => false, 'sloped' => false]];

		return ['style' => 'layers', 'water' => $color($settings['waterColor'] ?? null, '#2f6f8f'), 'fields' => $fields, 'layers' => $layers];
	}
}
