<?php
declare(strict_types=1);
namespace TerrainSandbox;

/** Project drivers onto the same directed road for standings and minimap overlaps. */
final class CircuitStation
{
	public readonly array $segments;

	public function __construct(array $points)
	{
		$segments = [];
		foreach($points as $i => [$x,$z]) {
			[$nextX,$nextZ] = $points[($i+1)%count($points)];
			$dx = $nextX-$x; $dz = $nextZ-$z;
			$segments[] = [$x,$z,$dx,$dz,1./max(1e-9,$dx*$dx+$dz*$dz)];
		}
		$this->segments = $segments;
	}

	/** Before crossing the start, compare how far forward each grid row has travelled. */
	public static function grid(array $pose, float $yaw): float
	{
		return $pose['x']*sin($yaw) + $pose['z']*cos($yaw);
	}

	/**
	 * Find a position's station, looking first at the few segments round the one it was nearest last time.
	 * Between comparisons a car moves under a segment's length, so the nearest segment is nearly always among
	 * them. When the nearest found lies at the edge of that stretch, or more than 20 meters off, or nothing is known
	 * yet, every segment is searched. Where two parts of the track pass close together this follows the part the
	 * car has been driving on, as a search of the whole track would not.
	 * @param array $pose The car's state.
	 * @param int $hint The segment it was nearest last time, or -1; updated to the nearest now.
	 * @return float Segment index plus the fraction along it.
	 */
	public function stationNear(array $pose, int &$hint): float
	{
		$count = count($this->segments);
		if($hint >= 0 && $hint < $count && $count > 16) {
			$best = INF; $at = 0.; $nearest = -1; $offset = 0;
			for($k = -4; $k <= 4; $k++) {
				$i = ($hint + $k + $count) % $count;
				[$ax,$az,$dx,$dz,$inverseLengthSquared] = $this->segments[$i];
				$x = $pose['x']-$ax; $z = $pose['z']-$az;
				$t = max(0.,min(1.,($x*$dx+$z*$dz)*$inverseLengthSquared));
				$error = ($x-$t*$dx)**2+($z-$t*$dz)**2;
				if($error < $best) { $best = $error; $at = $i+$t; $nearest = $i; $offset = $k; }
			}
			if($best < 400. && abs($offset) < 4) { $hint = $nearest; return $at; }
		}
		$at = $this->station($pose);
		$hint = ((int)floor($at)) % max(1,$count);
		return $at;
	}

	/** On a directed polyline, segment index plus fraction orders positions without computing arc lengths. */
	private function station(array $pose): float
	{
		$best = INF; $at = 0.;
		foreach($this->segments as $i=>[$ax,$az,$dx,$dz,$inverseLengthSquared]) {
			$x = $pose['x']-$ax; $z = $pose['z']-$az;
			$t = max(0.,min(1.,($x*$dx+$z*$dz)*$inverseLengthSquared));
			$error = ($x-$t*$dx)**2+($z-$t*$dz)**2;
			if($error < $best) { $best = $error; $at = $i+$t; }
		}
		return $at;
	}
}
