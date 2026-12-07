<?php
declare(strict_types=1);
namespace TerrainPhonics;

/** A world-anchored road proximity mask, evaluated in 128 m tiles as the driver approaches. */
final class RoadsideDetail
{
	public const CELL = 16;
	private const TILE = 8;
	private array $segments = [], $buckets = [], $tiles = [];

	/**
	 * Index the road segments used to extend terrain detail beside the pavement.
	 *
	 * @param array $roads Road records in terrain edit order.
	 * @return void No value.
	 */
	public function __construct(array $roads)
	{
		foreach($this->index($roads) as $_)
		{
		}
	}

	/**
	 * Build the segment index without doing a whole landscape of splines in one frame.
	 *
	 * @param array $roads Committed road operations with their surveyed paths.
	 * @return \Generator Yields while indexing roads and returns the completed detail index.
	 */
	public static function prepare(array $roads): \Generator
	{
		$detail = new self([]);
		yield from $detail->index($roads);

		return $detail;
	}

	/**
	 * Index the road segments used by the roadside detail mask.
	 *
	 * @param array $roads Committed road operations with their surveyed paths.
	 * @return \Generator Yields while indexing segments.
	 */
	private function index(array $roads): \Generator
	{
		foreach($roads as $road)
		{
			$samples = $road['_road']['samples'];
			[$ax,,$az] = $samples[0];
			// Include the whole authored grading shoulder, even on a wide embankment.
			$inner = max($road['width'] / 2 + 24., $road['_road']['radius']);
			$outer = $inner + 24.;
			// Short chords follow bends without indexing every grading kernel.
			$last = array_key_last($samples);

			foreach($samples as $i => [$bx,,$bz])
			{
				if(($i & 127) === 0) yield;

				$dx = $bx - $ax;
				$dz = $bz - $az;
				$squared = $dx * $dx + $dz * $dz;

				if($squared == 0. || ($squared < 12 ** 2 && $i !== $last)) continue;

				$segment = count($this->segments);
				$this->segments[] = [$ax,$az,$dx,$dz,1. / $squared,$inner,$outer];
				$scale = self::CELL * self::TILE;
				$x0 = (int)floor((min($ax, $bx) - $outer) / $scale);
				$x1 = (int)floor((max($ax, $bx) + $outer) / $scale);
				$z0 = (int)floor((min($az, $bz) - $outer) / $scale);
				$z1 = (int)floor((max($az, $bz) + $outer) / $scale);

				for($z = $z0; $z <= $z1; $z++)
				for($x = $x0; $x <= $x1; $x++)
				$this->buckets[$z][$x][] = $segment;
				$ax = $bx;
				$az = $bz;
			}
		}
	}

	/**
	 * Choose triangle diagonals in world space, once per road layout. A texel describes
	 * the road's direction and the containing quads at four coarser spacings. The
	 * renderer can then refine a parent face without ever cutting across its diagonal.
	 *
	 * @param float $spacing Terrain sample spacing in meters.
	 * @return \Generator Yields during rasterization and returns the diagonal map, or null for an empty footprint.
	 */
	public function diagonalMap(float $spacing): \Generator
	{
		$level = max(0, (int)round(log(64. / $spacing, 2)));
		$tile = $spacing * (2 ** $level);
		$votes = [];

		foreach($this->segments as $index => [$ax, $az, $dx, $dz, $inverseLength2, $radius])
		{
			if(($index & 63) === 0) yield;

			// The signed vote is weighted by chord length. Reversing a road leaves it unchanged.
			$vote = 2. * $dx * $dz * sqrt($inverseLength2);

			if(abs(2. * $dx * $dz * $inverseLength2) < .01) continue;

			$reach = $radius + .5 * M_SQRT2 * $tile;
			$x0 = (int)floor(($ax + min(0., $dx) - $radius) / $tile);
			$x1 = (int)floor(($ax + max(0., $dx) + $radius) / $tile);
			$z0 = (int)floor(($az + min(0., $dz) - $radius) / $tile);
			$z1 = (int)floor(($az + max(0., $dz) + $radius) / $tile);

			for($z = $z0; $z <= $z1; $z++)
			for($x = $x0; $x <= $x1; $x++)
			{
				$vx = ($x + .5) * $tile - $ax;
				$vz = ($z + .5) * $tile - $az;
				$t = max(0., min(1., ($vx * $dx + $vz * $dz) * $inverseLength2));
				$weight = 1. - hypot($vx - $t * $dx, $vz - $t * $dz) / $reach;

				if($weight > 0.) $votes[0][$z][$x] = ($votes[0][$z][$x] ?? 0.) + $weight * $vote;
			}
		}

		// A 16-by-16 tile region meets the unmodified coarse grid along all four edges.
		$roots = [];

		for($i = 0; $i < 4; $i++)
		{
			foreach($votes[$i] ?? [] as $z => $row)
			{
				yield;

				foreach($row as $x => $vote)
				{
					if($i === 0 && $vote > 0.) $roots[$z >> 4][$x >> 4] = true;

					if($i < 3) $votes[$i + 1][$z >> 1][$x >> 1] = ($votes[$i + 1][$z >> 1][$x >> 1] ?? 0.) + $vote;
				}
			}
		}

		if(!$roots) return null;

		$left = PHP_INT_MAX;
		$right = PHP_INT_MIN;

		foreach($roots as $row)
		{
			$columns = array_keys($row);
			$left = min($left, min($columns) * 16);
			$right = max($right, (max($columns) + 1) * 16);
		}

		$top = min(array_keys($roots)) * 16;
		$height = (max(array_keys($roots)) + 1) * 16 - $top;
		$width = $right - $left;
		$bytes = str_repeat("\0", $width * $height);

		foreach($roots as $rz => $row)
		foreach($row as $rx => $_)
		{
			for($z = $rz * 16; $z < ($rz + 1) * 16; $z++)
			{
				yield;

				for($x = $rx * 16; $x < ($rx + 1) * 16; $x++)
				{
					$code = (int)(($votes[0][$z][$x] ?? 0.) > 0.);
					$ascending = false;

					for($i = 3; $i >= 0; $i--)
					{
						$cx = $x >> $i;
						$cz = $z >> $i;
						$preferred = ($votes[$i][$cz][$cx] ?? 0.) > 0.;
						// The two children bisected by the parent diagonal must inherit it.
						$ascending = (($cx ^ $cz) & 1) ? ($ascending && $preferred) : ($ascending || $preferred);
						$code |= (int)$ascending << ($i + 1);
					}

					$bytes[($z - $top) * $width + $x - $left] = chr($code);
				}
			}
		}

		return [
			'origin' => [$left, $top]
			, 'width' => $width
			, 'height' => $height
			, 'level' => $level
			, 'bytes' => $bytes
		];
	}

	/**
	 * Rasterize occupied tiles in small turns before the display needs this window.
	 *
	 * @param array $window World-space bounds of the detail window to prepare.
	 * @return \Generator Yields while preparing tiles in the requested window.
	 */
	public function prepareWindow(array $window): \Generator
	{
		[$x,$z,$size] = $window;
		$left = (int)floor($x / self::TILE);
		$right = (int)floor(($x + $size - 1) / self::TILE);
		$bottom = (int)floor(($z + $size - 1) / self::TILE);

		for($row = (int)floor($z / self::TILE); $row <= $bottom; $row++)
		{
			foreach($this->buckets[$row] ?? [] as $col => $_)
			{
				if($col < $left || $col > $right || isset($this->tiles[$row][$col])) continue;

				$this->tiles[$row][$col] = $this->tile($col, $row);
				yield;
			}
		}
	}

	/**
	 * Rasterize road coverage for one cached tile.
	 *
	 * @param int $x Horizontal X coordinate.
	 * @param int $z Horizontal Z coordinate.
	 * @return string Packed coverage bytes for the tile.
	 */

	private function tile(int $x, int $z): string
	{
		$bytes = str_repeat("\0", self::TILE ** 2);

		foreach($this->buckets[$z][$x] as $index)
		{
			[$ax,$az,$dx,$dz,$inv,$inner,$outer] = $this->segments[$index];
			$inner2 = $inner * $inner;
			$outer2 = $outer * $outer;

			for($j = 0; $j < self::TILE; $j++)
			{
				$vz = ($z * self::TILE + $j) * self::CELL - $az;

				for($i = 0; $i < self::TILE; $i++)
				{
					$k = $j * self::TILE + $i;

					if($bytes[$k] === "\xff") continue;

					$vx = ($x * self::TILE + $i) * self::CELL - $ax;
					$t = max(0., min(1., ($vx * $dx + $vz * $dz) * $inv));
					$d2 = ($vx - $t * $dx) ** 2 + ($vz - $t * $dz) ** 2;

					if($d2 >= $outer2) continue;

					$w = $d2 <= $inner2 ? 255 : (int)round(255. * ($outer - sqrt($d2)) / ($outer - $inner));

					if($w > ord($bytes[$k])) $bytes[$k] = chr($w);
				}
			}
		}

		return $bytes;
	}

	/**
	 * The window moves in 64 m increments and includes an interpolation border on every side.
	 *
	 * @param array $focus World position around which road detail is needed.
	 * @param float $radius World radius around the focus point.
	 * @return array Snapped mask origin and width in cells.
	 */
	public static function window(array $focus, float $radius): array
	{
		$pad = (int)ceil($radius / self::CELL) + 2;
		$x = 4 * (int)floor($focus[0] / (4 * self::CELL)) - $pad;
		$z = 4 * (int)floor($focus[1] / (4 * self::CELL)) - $pad;

		return [$x,$z,4 * (int)ceil((2 * $pad + 5) / 4)];
	}

	/**
	 * Single-channel texture and conservative world bounds of its bilinear support.
	 *
	 * @param array $window Snapped road-coverage grid bounds.
	 * @return array Coverage texture bytes and world bounds of the active road mask.
	 */
	public function sampleWindow(array $window): array
	{
		[$x,$z,$size] = $window;
		$bytes = '';
		$left = $top = $size;
		$right = $bottom = -1;
		$empty = str_repeat("\0", $size);

		// Copy the cached tiles a row at a time. A midrange window can cover a kilometer,
		// most of which contains no road.
		for($j = 0; $j < $size; $j++)
		{
			$row = $z + $j;
			$tz = (int)floor($row / self::TILE);

			if(!isset($this->buckets[$tz]))
			{
				$bytes .= $empty;
				continue;
			}

			for($i = 0; $i < $size; $i += $count)
			{
				$col = $x + $i;
				$tx = (int)floor($col / self::TILE);
				$offset = $col - $tx * self::TILE;
				$count = min(self::TILE - $offset, $size - $i);

				if(!isset($this->buckets[$tz][$tx]))
				{
					$bytes .= str_repeat("\0", $count);
					continue;
				}

				$tile = $this->tiles[$tz][$tx] ??= $this->tile($tx, $tz);
				$strip = substr($tile, ($row - $tz * self::TILE) * self::TILE + $offset, $count);
				$bytes .= $strip;
				$first = strspn($strip, "\0");

				if($first === $count) continue;

				$left = min($left, $i + $first);
				$right = max($right, $i + strlen(rtrim($strip, "\0")) - 1);
				$top = min($top, $j);
				$bottom = $j;
			}
		}

		return [
			$bytes
			, $right < 0
				? null
				: [
					($x + $left - 1) * self::CELL
					, ($z + $top - 1) * self::CELL
					, ($x + $right + 1) * self::CELL,($z + $bottom + 1) * self::CELL
				]
		];
	}
}
