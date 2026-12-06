<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;

/** Rows of chevrons on the outside of sustained bends in committed asphalt splines. */
final class CurveSigns
{
	public const MAX_RADIUS = 300 * DisplayUnits::FOOT;
	public const MIN_TURN = M_PI/6;
	public const SPACING = 18 * DisplayUnits::FOOT;
	private const SETBACK = 2.;

	/** Yield [x, z, tangent x/z, turn sign] or null while scanning straights. */
	public static function sites(Landscape $land): \Generator
	{
		$run = []; $side = 0; $angle = 0.; $last = null; $width = null;
		$roads=array_filter($land->roads(),static fn($road)=>$road['material']==='road');
		foreach($roads as $road) {
			$samples = $road['_road']['samples'];
			$first = $samples[0];
			if($last !== null && ($width !== $road['width'] || hypot($last[0]-$first[0],$last[2]-$first[2]) > .01)) {
				yield from self::row($run,$angle,$side,$roads);
				$run = []; $angle = 0.; $side = 0;
			}
			$width = $road['width'];
			for($i = 1, $count = count($samples); $i < $count; $i++) {
				if(($i & 63) === 1) yield null;
				$a = $samples[$i-1]; $b = $samples[$i];
				$length = hypot($b[0]-$a[0],$b[2]-$a[2]);
				if($length < 1e-6) continue;
				$turn = atan2($a[3]*$b[4]-$a[4]*$b[3], $a[3]*$b[3]+$a[4]*$b[4]);
				$next = abs($turn)*self::MAX_RADIUS >= $length ? ($turn > 0 ? 1 : -1) : 0;
				if($next !== $side) {
					yield from self::row($run,$angle,$side,$roads);
					$run = []; $angle = 0.; $side = $next;
				}
				if($side === 0) continue;
				$offset = $side*($width/2+self::SETBACK);
				if(!$run) $run[] = [$a[0]+$offset*$a[4],$a[2]-$offset*$a[3],$a[3],$a[4],0.];
				$x = $b[0]+$offset*$b[4]; $z = $b[2]-$offset*$b[3];
				$previous = $run[array_key_last($run)];
				$run[] = [$x,$z,$b[3],$b[4],$previous[4]+hypot($x-$previous[0],$z-$previous[1])];
				$angle += abs($turn);
			}
			$last = $samples[array_key_last($samples)];
		}
		yield from self::row($run,$angle,$side,$roads);
	}

	/** Measure spacing on the outside shoulder, which travels farther around a turn than the centerline. */
	private static function row(array $run, float $angle, int $side,array $roads): \Generator
	{
		if($angle < self::MIN_TURN || count($run) < 2) return;
		$length = $run[array_key_last($run)][4];
		if($length < self::SPACING) return;
		$count = max(1,(int)round($length/self::SPACING));
		$spacing = $length/$count;
		$segment = 1;
		for($i = 0; $i < $count; $i++) {
			$at = ($i+.5)*$spacing;
			while($run[$segment][4] < $at) $segment++;
			[$ax,$az,$atx,$atz,$start] = $run[$segment-1];
			[$bx,$bz,$btx,$btz,$end] = $run[$segment];
			$t = ($at-$start)/($end-$start);
			$x = $ax+($bx-$ax)*$t; $z = $az+($bz-$az)*$t;
			$tx = $atx+($btx-$atx)*$t; $tz = $atz+($btz-$atz)*$t;
			$norm = hypot($tx,$tz);
			if($norm < 1e-8) continue;
			// Keep the row on the outside of the bend. Leave a gap where another arm crosses it.
			yield self::clearOfPavement($roads,$x,$z,1.92) ? [$x,$z,$tx/$norm,$tz/$norm,$side] : null;
		}
	}

	/** The disk enclosing the sign face must clear every paved ribbon, including round road ends. */
	public static function clearOfPavement(array $roads,float $x,float $z,float $halfFace): bool
	{
		foreach($roads as $road) {
			$g=$road['_road'];
			[$west,$north,$east,$south]=$g['bounds'];
			if($x+$halfFace<$west || $x-$halfFace>$east || $z+$halfFace<$north || $z-$halfFace>$south) continue;
			$cell=$g['gridSize']; $reach=$g['half']+$halfFace;
			// The grid indexes segment starts within one cell. Include adjoining buckets for narrow roads.
			$step=min($road['stationSpacing'] ?? 4.,$road['width']/4.);
			$pad=max(0.,$reach+$step-$cell);
			for($ix=(int)floor(($x-$pad)/$cell);$ix<=floor(($x+$pad)/$cell);$ix++)
			for($iz=(int)floor(($z-$pad)/$cell);$iz<=floor(($z+$pad)/$cell);$iz++) {
				foreach($g['grid']["$ix,$iz"] ?? [] as $i) {
					[$ax,,$az]=$g['samples'][$i];
					[$bx,,$bz]=$g['samples'][$i+1] ?? $g['samples'][$i];
					$dx=$bx-$ax; $dz=$bz-$az;
					$t=max(0.,min(1.,(($x-$ax)*$dx+($z-$az)*$dz)/max(1.e-12,$dx*$dx+$dz*$dz)));
					if(($x-$ax-$t*$dx)**2+($z-$az-$t*$dz)**2 <= $reach*$reach) return false;
				}
			}
		}
		return true;
	}
}
