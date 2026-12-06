<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\{Atmosphere,JoinedTerrain,TerrainAppearance,Weather};

/** A spatial weather timeline. Each named square inherits the last conditions on the road actually taken. */
final class JourneyClimate
{
	public const SKY_DEFAULTS = ['diskSize'=>100., 'horizonMagnification'=>0.] + self::NIGHT_DEFAULTS;
	public const NIGHT_DEFAULTS = ['moonPhase'=>Atmosphere::DEFAULT_MOON_PHASE, 'moonGlow'=>100., 'moonHalo'=>0.,
		'aurora'=>0., 'auroraSkyDim'=>0., 'auroraWarmth'=>0.];
	public const LIGHT = ['skyLight'=>[0,3], 'exposure'=>[.1,4], 'nightGlow'=>[0,1],
		'diskSize'=>[25,300], 'horizonMagnification'=>[0,200],
		'moonPhase'=>[0,Atmosphere::SYNODIC_MONTH], 'moonGlow'=>[0,200], 'moonHalo'=>[0,200],
		'aurora'=>[0,200], 'auroraSkyDim'=>[0,100], 'auroraWarmth'=>[0,100]];
	private const PERIODS = ['azimuth'=>360., 'heading'=>360., 'moonPhase'=>Atmosphere::SYNODIC_MONTH];
	public const SKY = ['azimuth'=>[0,360], 'elevation'=>[-90,88], 'starBrightness'=>[0,200],
		'starTwinkle'=>[0,300], 'shootingStars'=>[0,300]] + self::LIGHT;
	public const WEATHER = ['coverage'=>[0,100], 'altitude'=>[100,30000], 'shadow'=>[0,100],
		'cloudLight'=>[0,100], 'stormDark'=>[0,100], 'wind'=>[0,150], 'heading'=>[0,360],
		'intensity'=>[0,100], 'lightning'=>[0,100]] + Weather::EFFECT_LIMITS;

	public readonly array $initial, $stages;

	/** The editor, save files and recorded worlds all use the same validation path. */
	public function __construct(array $plan, array $ids, array $settings = [])
	{
		$this->initial = self::conditions($plan['initial'] ?? [], $settings);
		$stages = $plan['stages'] ?? [];
		if(!is_array($stages) || array_diff(array_keys($stages), $ids))
			throw new \InvalidArgumentException('Unknown weather boundary landscape.');
		foreach($stages as &$rows) {
			if(!is_array($rows) || !array_is_list($rows)) throw new \InvalidArgumentException('Invalid weather boundaries.');
			$last = 0.;
			$previous = $this->initial;
			foreach($rows as &$row) {
				$at = $row['at'] ?? null;
				if((!is_float($at) && !is_int($at)) || !is_finite($at) || $at <= $last || $at > 100.)
					throw new \InvalidArgumentException('Weather boundaries need distinct positions above 0% and up to 100%, in order.');
				$last = (float)$at;
				$previous = self::conditions($row['state'] ?? [], $previous);
				$row = ['at'=>$last, 'state'=>$previous];
			}
			unset($row);
		}
		unset($rows);
		$this->stages = $stages;
	}

	public static function conditions(mixed $state, array $fallback = []): array
	{
		if(!is_array($state) || !in_array($state['kind'] ?? null,['none','rain','snow'],true))
			throw new \InvalidArgumentException('Choose a precipitation type.');
		// Older files kept these controls in the landscape instead of each boundary.
		$defaults = self::SKY_DEFAULTS + array_intersect_key(Weather::DEFAULTS, Weather::EFFECT_LIMITS + ['sandColor'=>true]);
		$state += array_intersect_key($fallback,$defaults) + $defaults;
		if(!is_string($state['sandColor']) || !preg_match('/^#[0-9a-f]{6}$/iD',$state['sandColor']))
			throw new \InvalidArgumentException('Choose a six-digit sand color.');
		$values=['kind'=>$state['kind']];
		foreach(self::SKY + self::WEATHER as $k=>[$low,$high]) {
			$v=$state[$k] ?? null;
			if((!is_float($v) && !is_int($v)) || !is_finite($v) || $v<$low || $v>$high)
				throw new \InvalidArgumentException("Invalid weather value for $k.");
			$values[$k]=(float)$v;
		}
		$values['sandColor'] = strtolower($state['sandColor']);
		return $values;
	}

	public function plan(): array { return ['initial'=>$this->initial,'stages'=>$this->stages]; }
	/** Remember the road actually driven, including when weather is enabled later in the journey. */
	public static function checkedArrivals(mixed $route,?JourneyNetwork $network): array
	{
		if(!is_array($route)) throw new \InvalidArgumentException('Invalid journey weather arrivals.');
		foreach($route as $to=>$from)
			if(!in_array($from,$network?->parents[$to] ?? [],true))
				throw new \InvalidArgumentException('Invalid journey weather arrival road.');
		return $route;
	}

	private function exitState(string $id,array $before): array
	{
		$rows=$this->stages[$id] ?? [];
		return $rows ? $rows[array_key_last($rows)]['state'] : $before;
	}

	/** For a direct jump to an unvisited merge, follow the first incoming road in route order. */
	public function entrance(string $id,?JourneyNetwork $network,array $arrivals=[]): array
	{
		$path=[];
		while(isset($network->parents[$id][0])) {
			$id=$arrivals[$id] ?? $network->parents[$id][0];
			$path[]=$id;
		}
		$state=$this->initial;
		foreach(array_reverse($path) as $parent) $state=$this->exitState($parent,$state);
		return $state;
	}

	private static function ease(float $t): float
	{
		return $t*$t*(3.-2.*$t);
	}

	private static function mix(array $a,array $b,float $position): array
	{
		if($position<=0.) return $a;
		if($position>=1.) return $b;
		$t=self::ease($position);
		$out=$a;
		foreach($a as $k=>$v) {
			if($v===$b[$k] || $k==='kind') continue;
			$out[$k]=$k==='sandColor' ? self::sandColor($v,$b[$k],$t) : $v+($b[$k]-$v)*$t;
		}
		if($a['kind']!==$b['kind']) {
			$start=$a['kind']==='none' ? 0. : $a['intensity'];
			$end=$b['kind']==='none' ? 0. : $b['intensity'];
			if($start>0. && $end>0.) {
				// At a fork either input can itself be fading through zero. Weight the switch by
				// strength so changing type on a dry arm cannot erase rain or snow from the other.
				$switch=$start/($start+$end);
				$dry=.05*min($switch,1.-$switch);
				$outgoing=$position<$switch;
				$distance=$outgoing ? $position : 1.-$position;
				$leg=($outgoing ? $switch : 1.-$switch)-$dry;
				$out['kind']=$outgoing ? $a['kind'] : $b['kind'];
				$out['intensity']=($outgoing ? $start : $end)*self::ease(max(0.,1.-$distance/$leg));
			} else {
				$out['kind']=$start>0. ? $a['kind'] : $b['kind'];
				$out['intensity']=$start*(1.-$t)+$end*$t;
			}
		}
		return $out;
	}

	/** Mix reflected light before encoding the result for the color picker and saved files. */
	private static function sandColor(string $from, string $to, float $t): string
	{
		$a = TerrainAppearance::linear($from);
		$b = TerrainAppearance::linear($to);
		$rgb = [];
		foreach($a as $i=>$start) {
			$value = $start + ($b[$i] - $start) * $t;
			$channel = $value <= .0031308 ? 12.92 * $value : 1.055 * $value ** (1 / 2.4) - .055;
			$rgb[] = (int)round(255 * $channel);
		}
		return sprintf('#%02x%02x%02x', ...$rgb);
	}

	/** Blend two sky and weather settings along the shortest sun, moon and wind arcs. */
	public static function transition(array $from, array $to, float $fraction): array
	{
		if($fraction <= 0.) return $from;
		if($fraction >= 1.) return $to;
		return self::wrapped(self::mix($from,self::nearestAngles($from,$to),$fraction));
	}

	private static function nearestAngles(array $from, array $to): array
	{
		foreach(self::PERIODS as $key=>$period)
			$to[$key] -= $period*floor(($to[$key]-$from[$key])/$period+.5);
		return $to;
	}

	private function along(string $id,array $before,float $position): array
	{
		$last=0.;
		foreach($this->stages[$id] ?? [] as $row) {
			$after=$row['state'];
			// Keep both arms on continuous angles measured from their common entrance. Wrapping
			// each arm separately would let the lateral blend flip when the arms diverge by 180°.
			$after=self::nearestAngles($before,$after);
			if($position <= $row['at']) return self::mix($before,$after,($position-$last)/($row['at']-$last));
			$before=$after; $last=$row['at'];
		}
		return $before;
	}

	private static function wrapped(array $state): array
	{
		foreach(self::PERIODS as $key=>$period) {
			$value=$state[$key];
			if($value<0. || $value>=$period) {
				$value=fmod($value,$period);
				$state[$key]=$value<0. ? $value+$period : $value;
			}
		}
		return $state;
	}

	public static function exits(int $count): array { return $count===2 ? ['L','R'] : ['E']; }

	public function at(string $id,array $exits,array $recipe,array $entry,float $x,float $z): array
	{
		$span=$recipe['join']['span'] ?? $recipe['worldSize'];
		$half=$recipe['worldSize']/2;
		$position=100.*($x+$half)/$span;
		if(!$exits || $position<=100.) return self::wrapped($this->along($id,$entry,$position));
		$before=$this->exitState($id,$entry);
		$edge=JoinedTerrain::GAP/2;
		if($x<=$edge) return self::wrapped($before);
		$p=100.*($x-$edge)/$span;
		if(count($exits)===1 || $z<=-$edge) return self::wrapped($this->along($exits[0],$before,$p));
		if($z>=$edge) return self::wrapped($this->along($exits[1],$before,$p));
		return self::wrapped(self::mix($this->along($exits[0],$before,$p),$this->along($exits[1],$before,$p),($z+$edge)/(2.*$edge)));
	}
}
