<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\JoinedTerrain;
use TerrainPhonics\Recipe;
use TerrainPhonics\TerrainGrid;

/**
 * A shaded picture of the land under a circuit, for the race lobby's previews. It covers only the window it is given,
 * the circuit and some ground around it, so a short circuit on a large landscape still shows its hills and water.
 * Rows run from the window's smallest z down, as the in-game map draws the world.
 */
final class CircuitRelief
{
	/** Cells across and down, for a window twice as wide as it is tall. */
	public const WIDTH = 192, HEIGHT = 96;

	/**
	 * Survey the window in short slices.
	 * @param array $recipe The landscape's recipe.
	 * @param float $water The water level in meters.
	 * @param array $window 'x' and 'z' of its corner with the smallest coordinates, and its 'width' and 'height' in
	 *        meters.
	 * @return \Generator Yields between groups of samples; returns 'width' and 'height' in cells and 'rgb', the
	 *         picture's pixels as base64, row by row.
	 */
	public static function survey(array $recipe, float $water, array $window): \Generator
	{
		$values = array_map(static fn(mixed $value): float => is_numeric($value) ? (float)$value : NAN,
			[$window['x'] ?? null, $window['z'] ?? null, $window['width'] ?? null, $window['height'] ?? null]);
		[$x0, $z0, $width, $height] = $values;

		if(array_filter($values, static fn(float $value): bool => !is_finite($value)) || $width < 10. || $width > 200000.
			|| abs($height * self::WIDTH / self::HEIGHT - $width) > .01 * $width || !is_finite($water))
			throw new \InvalidArgumentException('A preview window is a finite area twice as wide as it is tall.');

		$field = isset($recipe['grid']) ? new TerrainGrid($recipe) : (isset($recipe['join']) ? new JoinedTerrain($recipe) : new Recipe($recipe));
		$step = $width / self::WIDTH;
		$heights = [];

		for($j = 0; $j < self::HEIGHT; $j++)
		{
			for($i = 0; $i < self::WIDTH; $i++)
			{
				$heights[] = $field->height($x0 + ($i + .5) * $step, $z0 + ($j + .5) * $step);

				if(($i & 7) === 7) yield;
			}
		}

		$min = min($heights);
		$relief = max(1., max($heights) - $min);
		$pixels = '';

		for($j = 0; $j < self::HEIGHT; $j++)
		{
			for($i = 0; $i < self::WIDTH; $i++)
			{
				$at = static fn(int $ii, int $jj): float => $heights[max(0, min(self::HEIGHT - 1, $jj)) * self::WIDTH + max(0, min(self::WIDTH - 1, $ii))];
				$h = $at($i, $j);
				$dx = ($at($i + 1, $j) - $at($i - 1, $j)) / (2 * $step);
				$dz = ($at($i, $j + 1) - $at($i, $j - 1)) / (2 * $step);
				// Light from the upper left, as the landscape thumbnails are lit, with the low ground a little darker.
				$light = max(.18, min(1., .3 + .7 * (.62 - .6 * $dx - .5 * $dz) / sqrt(1 + $dx * $dx + $dz * $dz)));
				$tint = .63 + .37 * ($h - $min) / $relief;
				$rgb = $h > $water ? [218 * $tint, 215 * $tint, 175 * $tint] : [81, 148, 189];
				$pixels .= pack('C3', (int)($rgb[0] * $light), (int)($rgb[1] * $light), (int)($rgb[2] * $light));
			}

			yield;
		}

		return ['width' => self::WIDTH, 'height' => self::HEIGHT, 'rgb' => base64_encode($pixels)];
	}
}
