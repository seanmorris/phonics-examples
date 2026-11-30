<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\JoinedTerrain;

/** A spatial weather timeline. Each named square inherits the last conditions on the road actually taken. */
final class JourneyClimate
{
	public const LIGHT = ['skyLight'=>[0,3], 'exposure'=>[.1,4], 'nightGlow'=>[0,1]];
	public const SKY = ['azimuth'=>[0,360], 'elevation'=>[-12,88], 'starBrightness'=>[0,200],
		'starTwinkle'=>[0,100], 'shootingStars'=>[0,60]] + self::LIGHT;
	public const WEATHER = ['coverage'=>[0,100], 'altitude'=>[100,30000], 'shadow'=>[0,100],
		'cloudLight'=>[0,100], 'stormDark'=>[0,100], 'wind'=>[0,150], 'heading'=>[0,360],
		'intensity'=>[0,100], 'lightning'=>[0,100]];

	public readonly array $initial, $stages;

	/** The editor, save files and recorded worlds all use the same validation path. */
	public function __construct(array $plan, array $ids)
	{
		$this->initial = self::state($plan['initial'] ?? []);
		$stages = $plan['stages'] ?? [];
		if(!is_array($stages) || array_diff(array_keys($stages), $ids))
			throw new \InvalidArgumentException('Unknown weather boundary landscape.');
		foreach($stages as &$rows) {
			if(!is_array($rows) || !array_is_list($rows)) throw new \InvalidArgumentException('Invalid weather boundaries.');
			$last = 0.;
			foreach($rows as &$row) {
				$at = $row['at'] ?? null;
				if((!is_float($at) && !is_int($at)) || !is_finite($at) || $at <= $last || $at > 100.)
					throw new \InvalidArgumentException('Weather boundaries need distinct positions above 0% and up to 100%, in order.');
				$last = (float)$at;
				$row = ['at'=>$last, 'state'=>self::state($row['state'] ?? [])];
			}
			unset($row);
		}
		unset($rows);
		$this->stages = $stages;
	}

	private static function state(mixed $state): array
	{
		if(!is_array($state) || !in_array($state['kind'] ?? null,['none','rain','snow'],true))
			throw new \InvalidArgumentException('Choose a precipitation type.');
		$values=['kind'=>$state['kind']];
		foreach(self::SKY + self::WEATHER as $k=>[$low,$high]) {
			$v=$state[$k] ?? null;
			if((!is_float($v) && !is_int($v)) || !is_finite($v) || $v<$low || $v>$high)
				throw new \InvalidArgumentException("Invalid journey weather value for $k.");
			$values[$k]=(float)$v;
		}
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

	private static function mix(array $a,array $b,float $t): array
	{
		if($t<=0.) return $a;
		if($t>=1.) return $b;
		$t=$t*$t*(3.-2.*$t);
		$out=$a;
		foreach($a as $k=>$v) {
			if($v===$b[$k] || $k==='kind') continue;
			$delta=$b[$k]-$v;
			if($k==='azimuth' || $k==='heading') {
				$delta=fmod($delta+540.,360.)-180.;
				$out[$k]=fmod($v+$delta*$t+360.,360.);
			} else $out[$k]=$v+$delta*$t;
		}
		if($a['kind']!==$b['kind']) {
			if($a['kind']==='none' || $b['kind']==='none') {
				$out['kind']=$a['kind']==='none' ? $b['kind'] : $a['kind'];
				$out['intensity']=$a['kind']==='none' ? $b['intensity']*$t : $a['intensity']*(1.-$t);
			} else {
				// Switch particle sprites only at zero opacity when changing rain into snow or vice versa.
				$out['kind']=$t<.5 ? $a['kind'] : $b['kind'];
				$out['intensity']=$t<.5 ? $a['intensity']*(1.-2.*$t) : $b['intensity']*(2.*$t-1.);
			}
		}
		return $out;
	}

	private function along(string $id,array $before,float $position): array
	{
		$last=0.;
		foreach($this->stages[$id] ?? [] as $row) {
			if($position <= $row['at']) return self::mix($before,$row['state'],($position-$last)/($row['at']-$last));
			$before=$row['state']; $last=$row['at'];
		}
		return $before;
	}

	public static function exits(int $count): array { return $count===2 ? ['L','R'] : ['E']; }

	public function at(string $id,array $exits,array $recipe,array $entry,float $x,float $z): array
	{
		$span=$recipe['join']['span'] ?? $recipe['worldSize'];
		$half=$recipe['worldSize']/2;
		$position=100.*($x+$half)/$span;
		if(!$exits || $position<=100.) return $this->along($id,$entry,$position);
		$before=$this->exitState($id,$entry);
		$edge=JoinedTerrain::GAP/2;
		if($x<=$edge) return $before;
		$p=100.*($x-$edge)/$span;
		if(count($exits)===1 || $z<=-$edge) return $this->along($exits[0],$before,$p);
		if($z>=$edge) return $this->along($exits[1],$before,$p);
		return self::mix($this->along($exits[0],$before,$p),$this->along($exits[1],$before,$p),($z+$edge)/(2.*$edge));
	}
}
