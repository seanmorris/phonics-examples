<?php
declare(strict_types=1);
namespace TerrainPhonics;

/** A square-cell mosaic. Adjacent fields share a sea level and a smooth transition on both axes. */
final class TerrainGrid
{
	// Seven complete 2,176-byte surface palettes fit WebGL 2's minimum 16 KiB uniform block.
	public const MAX_TILES = 7;
	private array $forms = [], $origins, $parameters, $range;


	/**
	 * Normalize occupied cells around one sea level.
	 *
	 * @param array $recipe Grid span and landscape recipes.
	 * @return void Initializes the normalized fields and their bounds.
	 */
	public function __construct(array $recipe)
	{
		$grid = $recipe['grid'];
		$span = $grid['span'] ?? null;
		$tiles = $grid['tiles'] ?? null;

		if(!in_array($span, [1024,2048,4096,8192,16384], true) || !is_array($tiles) || !array_is_list($tiles)
			|| !$tiles || count($tiles) > self::MAX_TILES
		)
		throw new \InvalidArgumentException('Invalid off-road tile grid.');

		$seen = [];
		$lo = INF;
		$hi = -INF;

		foreach($tiles as $tile)
		{
			$x = $tile['col'] ?? null;
			$z = $tile['row'] ?? null;

			if(!is_int($x) || !is_int($z) || abs($x) > 32 || abs($z) > 32 || isset($seen["$x,$z"]) || !is_array($tile[
				'recipe'
			] ?? null
			))
			throw new \InvalidArgumentException('Invalid or overlapping landscape cells.');

			$seen["$x,$z"] = true;
			$field = new Recipe(['worldSize' => $span] + $tile['recipe']);
			$r = $field->values();
			$sea ??= $r['waterLevel'];
			$this->forms[] = [$field,$sea - $r['waterLevel']];
			$clean[] = ['col' => $x,'row' => $z,'recipe' => $r];
			[$a,$b] = $field->bounds();
			$lo = min($lo, $a + $sea - $r['waterLevel']);
			$hi = max($hi, $b + $sea - $r['waterLevel']);
		}

		$grid = ['span' => $span,'tiles' => $clean];
		$cols = array_column($clean, 'col');
		$rows = array_column($clean, 'row');
		$size = $span * (1 + max(max($cols) - min($cols), max($rows) - min($rows)));
		$r = $clean[0]['recipe'];

		if($size > 131072 || $size / 2 / ($r['spacing'] * $r['tileSize']) > Landscape::TILE_REACH)
		throw new \InvalidArgumentException('The landscape cells are too far apart.');

		$r['worldSize'] = $size;
		$r['surround'] = 'natural';
		$r['grid'] = $grid;
		$this->parameters = $r;
		$this->range = [min($lo, $sea - 32.),max($hi, $sea - 32.)];
		$this->origins = self::origins($grid);
	}

	/**
	 * Center the occupied rectangle in world space.
	 *
	 * @param array $grid Tile coordinates and cell span.
	 * @return array X/Z center of each cell in input order.
	 */
	public static function origins(array $grid): array
	{
		$cols = array_column($grid['tiles'], 'col');
		$rows = array_column($grid['tiles'], 'row');
		$x = (min($cols) + max($cols)) * .5;
		$z = (min($rows) + max($rows)) * .5;
		$origins = [];

		foreach($grid['tiles'] as $tile)
		$origins[] = [($tile['col'] - $x) * $grid['span'],($tile['row'] - $z) * $grid['span']];

		return $origins;
	}

	/**
	 * Weight one coordinate across the shared transition.
	 *
	 * @param float $d Offset from the cell center in meters.
	 * @param float $span Cell width in meters.
	 * @return float Weight from zero to one.
	 */
	private static function fade(float $d, float $span): float
	{
		$t = max(0., min(1., (.56 * $span - abs($d)) / (.12 * $span)));

		return $t * $t * (3. - 2. * $t);
	}

	/**
	 * Blend the local height fields at a world position.
	 *
	 * @param float $x World easting.
	 * @param float $z World southing.
	 * @return float Elevation relative to the common datum.
	 */
	public function height(float $x, float $z): float
	{
		$span = $this->parameters['grid']['span'];
		$floor = $this->parameters['waterLevel'] - 32.;
		$height = $floor;

		foreach($this->origins as $i => [$cx,$cz])
		{
			$dx = $x - $cx;
			$dz = $z - $cz;

			if(abs($dx) >= .56 * $span || abs($dz) >= .56 * $span) continue;

			$w = self::fade($dx, $span) * self::fade($dz, $span);
			[$field,$offset] = $this->forms[$i];
			$height += $w * ($field->height($dx, $dz) + $offset - $floor);
		}

		return $height;
	}

	/**
	 * Export the normalized landscape and its grid.
	 *
	 * @return array Serializable terrain parameters.
	 */
	public function values(): array { return $this->parameters; }

	/**
	 * Bound the mosaic including unoccupied cells.
	 *
	 * @return array Minimum and maximum elevation.
	 */
	public function bounds(): array { return $this->range; }

	/**
	 * Bound a rectangle for ray and visibility queries.
	 *
	 * @param array $box Minimum X/Z and maximum X/Z.
	 * @return array Conservative elevation interval.
	 */
	public function regionalBounds(array $box): array
	{
		$span = $this->parameters['grid']['span'];

		foreach($this->origins as $i => [$x,$z])
		{
			$bounds = [$box[0] - $x,$box[1] - $z,$box[2] - $x,$box[3] - $z];

			if(max(array_map('abs', $bounds)) > .44 * $span) continue;

			[$field,$offset] = $this->forms[$i];
			[$min,$max] = $field->regionalBounds($bounds);

			return [$min + $offset,$max + $offset];
		}

		return $this->range;
	}
}
