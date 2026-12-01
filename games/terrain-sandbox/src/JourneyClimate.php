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
			$delta=$b[$k]-$v;
			if($k==='azimuth' || $k==='heading') {
				$delta=fmod($delta+540.,360.)-180.;
				$out[$k]=fmod($v+$delta*$t+360.,360.);
			} else $out[$k]=$v+$delta*$t;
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
