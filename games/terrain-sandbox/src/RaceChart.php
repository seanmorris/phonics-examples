<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;
use TerrainPhonics\Scene;
use TerrainPhonics\TerrainAppearance;

/**
 * The race lobby's circuit maps, drawn with the minimap's colors: the landscape's own ground and water, over the
 * window the page frames a circuit in. A map is drawn into the corner of the game's canvas between frames, and the
 * page copies it out at once, as the journey editor does its maps. One map is drawn a frame.
 */
final class RaceChart
{
	/** @var list<array{int, array, array}> Requests waiting: the page's ID, the race, and the window. */
	private array $queue = [];

	/** @param \Closure $reply Answers the page: a request's ID and a JSON reply. */
	public function __construct(private \Closure $reply) {}

	/** Whether a map is waiting to be drawn, which needs a frame. */
	public function waiting(): bool { return $this->queue !== []; }

	/**
	 * Ask for a race's map.
	 * @param int $id The page's request ID.
	 * @param array $spec The race, as checked by CircuitTrial::document().
	 * @param array $window 'x' and 'z' of the corner with the smallest coordinates, and 'width' and 'height' in
	 *        meters, twice as wide as it is tall.
	 * @return void
	 */
	public function request(int $id, array $spec, array $window): void
	{
		$world = CircuitTrial::document($spec);
		$values = array_map(static fn(mixed $value): float => is_numeric($value) ? (float)$value : NAN,
			[$window['x'] ?? null, $window['z'] ?? null, $window['width'] ?? null, $window['height'] ?? null]);
		[, , $width, $height] = $values;

		if(array_filter($values, static fn(float $value): bool => !is_finite($value)) || $width < 10. || $width > 200000.
			|| abs(2 * $height - $width) > .01 * $width)
			throw new \InvalidArgumentException('A preview window is a finite area twice as wide as it is tall.');

		if(count($this->queue) >= 8) ($this->reply)(array_shift($this->queue)[0], json_encode(['error' => 'Map cancelled.'], JSON_THROW_ON_ERROR));

		$this->queue[] = [$id, $world, $values];
	}

	/**
	 * Draw the next map into the canvas's lower left corner and tell the page its size, for the page to copy now.
	 * @param Scene $scene The game's scene, which keeps a chart of its own for landscapes that are not loaded.
	 * @param int $width Canvas width in pixels.
	 * @param int $height Canvas height in pixels.
	 * @return void
	 */
	public function draw(Scene $scene, int $width, int $height): void
	{
		$next = array_shift($this->queue);

		if($next === null) return;

		[$id, $world, [$x, $z, $span]] = $next;
		$land = null;

		try
		{
			// A map shows the land as generated, as the minimap's overview does. Roads are drawn over it by the page.
			$land = new Landscape($world['landscape']['recipe']);
			$hex = $world['settings']['waterColor'] ?? null;
			$water = TerrainAppearance::linear(is_string($hex) && preg_match('/^#[0-9a-f]{6}$/i', $hex) === 1
				? $hex : Session::presetWaterColor($land->recipe()['preset']));
			$size = min(512, $width - 10, $height - 10);

			if($size < 64 || $scene->drawRecipeChart($land, $width, $height, $size, $water, [$x + $span / 2, $z + $span / 4], $span) === null)
				throw new \RuntimeException('The map could not be drawn.');

			($this->reply)($id, json_encode(['chart' => ['size' => $size, 'inset' => 10]], JSON_THROW_ON_ERROR));
		}
		catch(\Throwable $error)
		{
			($this->reply)($id, json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR));
		}
		finally
		{
			$land?->close();
		}
	}
}
