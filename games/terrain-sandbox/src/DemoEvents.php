<?php
declare(strict_types=1);
namespace TerrainSandbox;

/** Changes to race, delivery and balloon presentation, keyed to the same sample as the vehicle. */
final class DemoEvents
{
	private const OPPONENT_POSE = ['x','y','z','yaw','pitch','roll','steering','wheelSpin','rearWheelSpin'];
	private const OPPONENT_LAMPS = ['brake','reverse','headlamps','pods'];
	private array $changes = [], $last = [], $shown = [];
	private array $anchors = [];
	private int $cursor = 0, $sample = -1;
	public int $bytes = 0;
	public bool $hasSkids = false;

	public function capture(Session $s, ?array $vehicle, int $index, int $budget): bool
	{
		$race = $s->race->status($s->course,$s->time,$s->mode,$s->water->level());
		if($race['state'] === 'running') $race['time'] = round($race['time']-$s->time,5);
		$range = $s->balloons->status();
		if($s->mode === 'jet') $range['elapsed'] = round($range['elapsed']-$s->time,5);
		$shots = [];
		foreach($s->balloons->shots as $shot) $shots[] = [(int)$shot['tracer'],...$shot['position'],...$shot['direction'],$shot['roll'],$shot['speed'],$shot['expires'],$shot['target'] ?? -1];
		$dynamics = match($s->mode) {
			'car'=>$s->car->motion(), 'jet'=>$s->jet->motion(), 'craft'=>$s->craft->angularMotion(), default=>[]
		};
		$stars = $s->atmosphere->stars;
		$state = ['stars'=>$stars->snapshot($s->time),'weather'=>$s->weather->snapshot(),'motion'=>base64_encode(pack('g*',...$dynamics)),
			'airPatrol'=>$s->mode==='car' ? $s->airPatrol->snapshot() : null,
			'raceDistance'=>$s->race->distanceFromStart(), 'rangeTimers'=>$s->mode==='jet' ? $s->balloons->timers() : null,
			'journeyClock'=>$s->journeyClock ? get_object_vars($s->journeyClock) : null,
			'race'=>$race,'target'=>$s->navigationTarget($vehicle),
			'sites'=>$s->delivery?->beacons($s->time) ?? $s->offroad?->beacons($s->race,$s->landscape,$s->time) ?? [],
			'packageNotice'=>$s->delivery?->notice,
			'delivery'=>$s->delivery ? ['delivered'=>$s->delivery->delivered,'carrying'=>$s->delivery->carrying,'target'=>$s->delivery->target()] : null,
			'beachBalls'=>$s->balloons->beachBalls->states(),'balloons'=>$s->balloons->targets(),'slots'=>$s->balloons->readySlots(),'shots'=>$shots,'range'=>$range,
			'contacts'=>$s->mode === 'car' ? $s->car->dustContacts : []];
		if($s->delivery?->match) {
			if($s->delivery->twoGoals) $state['delivery']['twoGoals']=true;
			$state['delivery']['match'] = $s->delivery->match->status($s->delivery->delivered);
			$state['courierMotion'] = $s->delivery->match->recordedMotion();
		} elseif(isset($this->last['courierMotion'])) $state['courierMotion'] = null;

		if($s->circuitWeather()) $state['circuitLight'] = array_intersect_key($s->settings,JourneyClimate::LIGHT);
		elseif(isset($this->last['circuitLight'])) $state['circuitLight'] = null;
		if(($opponent = $s->opponentPose(1.)) !== null) {
			$values = [];
			foreach(self::OPPONENT_POSE as $key) $values[] = $opponent[$key];
			array_push($values,...$opponent['wheelTravel']);
			foreach(self::OPPONENT_LAMPS as $key) $values[] = $opponent['lamps'][$key];
			if($opponent['roadHold'] > 0.) $values[] = $opponent['roadHold'];
			$state['opponent'] = base64_encode(pack('g*',...$values));
			$state['duelClock'] = $s->delivery === null ? $s->runningClock() : null;
			if($state['duelClock'] !== null) {
				$order = $s->mapDriverOrder();
				// The tape carries only the first opponent, even when the live field was larger.
				$state['duelPlace'] = array_search(0,$order,true) > array_search(1,$order,true) ? 1 : 2;
			} elseif(isset($this->last['duelPlace'])) $state['duelPlace'] = null;
		} elseif(isset($this->last['opponent'])) {
			$state['opponent'] = $state['duelClock'] = $state['duelPlace'] = null;
		}
		// Four four-bit strengths. Wheel positions are already in the resolved car pose.
		$skids=0;
		if($s->mode==='car') foreach($s->car->skidContacts as [$wheel,,,,$strength])
			$skids|=(int)round(15*$strength) << (4*$wheel);
		if($skids || isset($this->last['skids'])) $state['skids']=$skids;
		$delta = [];
		foreach($state as $key=>$value) if(!array_key_exists($key,$this->last) || $this->last[$key] !== $value) $delta[$key]=$value;
		if(!$delta) return true;
		$encoded = json_encode($delta,JSON_THROW_ON_ERROR);
		if(strlen($encoded)+24>$budget) return false;
		$this->append($index,$encoded,$delta);
		return true;
	}

	private function append(int $index, string $encoded, array $delta): void
	{
		$this->hasSkids = $this->hasSkids || !empty($delta['skids']);
		$n = count($this->changes);
		if($n % 256 === 0) $this->anchors[$n] = $this->last;
		$this->last = $delta + $this->last;
		$this->changes[] = [$index,$encoded];
		$this->bytes += strlen($encoded)+24;
	}

	public function at(int $index, float $clock, string $mode, float $fraction = 0.): array
	{
		if($index < $this->sample || ($this->changes[$this->cursor+256][0] ?? PHP_INT_MAX) <= $index) {
			$lo=0; $hi=count($this->anchors);
			while($lo+1<$hi) {
				$mid=intdiv($lo+$hi,2);
				if($this->changes[$mid*256][0]<=$index) $lo=$mid;
				else $hi=$mid;
			}
			$this->cursor=$lo*256; $this->shown=$this->anchors[$this->cursor] ?? [];
		}
		while(isset($this->changes[$this->cursor]) && $this->changes[$this->cursor][0] <= $index) {
			$this->shown = json_decode($this->changes[$this->cursor++][1],true,32,JSON_THROW_ON_ERROR) + $this->shown;
		}
		$this->sample=$index;
		$view=$this->shown;
		if($fraction>0. && isset($view['airPatrol']) && ($this->changes[$this->cursor][0] ?? -1)===$index+1) {
			$next=json_decode($this->changes[$this->cursor][1],true,32,JSON_THROW_ON_ERROR)['airPatrol'] ?? null;
			if($next!==null && (isset($view['airPatrol']['glance']) || isset($next['glance']))) {
				$from=$view['airPatrol']['glance'] ?? [0.,0.]; $to=$next['glance'] ?? [0.,0.];
				$view['airPatrol']['glance']=AirPatrol::interpolateGlance($from,$to,$fraction);
			}
			if($view['airPatrol']['phase']==='glide' && ($next['phase'] ?? null)==='glide')
				$view['airPatrol']['flight'][0]+=$fraction*($next['flight'][0]-$view['airPatrol']['flight'][0]);
			if(isset($view['airPatrol']['pose'],$next['pose'])) $view['airPatrol']['pose']=AirPatrol::interpolate($view['airPatrol']['pose'],$next['pose'],$fraction);
			if(isset($view['airPatrol']['seeker']['pose'],$next['seeker']['pose'])) {
				$view['airPatrol']['seeker']['pose']=AirPatrol::interpolate($view['airPatrol']['seeker']['pose'],$next['seeker']['pose'],$fraction);
				if(isset($view['airPatrol']['seeker']['airtime'],$next['seeker']['airtime']))
					$view['airPatrol']['seeker']['airtime']+=$fraction*($next['seeker']['airtime']-$view['airPatrol']['seeker']['airtime']);
			}
		}
		if(isset($view['opponent'])) {
			$values = array_values(unpack('g*',base64_decode($view['opponent'])));
			$pose = array_combine(self::OPPONENT_POSE,array_slice($values,0,9));
			$pose['wheelTravel'] = array_slice($values,9,4);
			$pose['lamps'] = array_combine(self::OPPONENT_LAMPS,array_slice($values,13,4));
			$pose['roadHold'] = $values[17] ?? 0.;
			$view['opponent'] = $pose;
		}
		if(($view['race']['state'] ?? null) === 'running') $view['race']['time'] += $clock;
		if($mode === 'jet' && isset($view['range'])) $view['range']['elapsed'] += $clock;
		return $view;
	}

	public function through(int $index): self
	{
		$this->at($index,0.,'fly');
		$copy = clone $this;
		$copy->changes = array_slice($this->changes,0,$this->cursor);
		$copy->anchors = array_filter($this->anchors,fn($key)=>$key<$this->cursor,ARRAY_FILTER_USE_KEY);
		$copy->last = $this->shown;
		$copy->bytes = 0;
		foreach($copy->changes as [, $encoded]) $copy->bytes += strlen($encoded)+24;
		return $copy;
	}

	public function export(): array { return $this->changes; }

	private static function vector(mixed $p, int $n): bool
	{
		if(!is_array($p) || !array_is_list($p) || count($p)!==$n) return false;
		foreach($p as $v) if((!is_int($v) && !is_float($v)) || !is_finite($v) || abs($v)>1e9) return false;
		return true;
	}

	private static function site(mixed $p): bool
	{
		return is_array($p) && self::vector([$p['x']??null,$p['y']??null,$p['z']??null],3)
			&& in_array($p['kind']??null,['pickup','drop','smoke','checkpoint','rival'],true)
			&& (!isset($p['team']) || ($p['kind']==='drop' && $p['team']==='blue'))
			&& is_string($p['color']??null) && preg_match('/^#[0-9a-f]{6}$/iD',$p['color'])
			&& (!isset($p['puffs']) || (is_int($p['puffs']) && $p['puffs']>=0 && $p['puffs']<=DeliveryRun::PUFF_COUNT));
	}

	private static function valid(string $key, mixed $v): bool
	{
		if($key==='packageNotice') return $v===null || (is_array($v)
			&& in_array($v['kind'] ?? null,['acquired','stolen','lost','delivered','destroyed'],true) && self::vector([$v['at'] ?? null],1));
		if($key==='courierMotion') {
			if($v===null) return true;
			if(!is_string($v) || strlen($v)>200) return false;
			$bytes=base64_decode($v,true);
			if($bytes===false || !in_array(strlen($bytes),[120,144,148],true)) return false;
			$values=array_values(unpack('g*',$bytes));
			return self::vector($values,count($values)) && in_array($values[9],[-1.,0.,1.],true);
		}
		if($key==='opponent') {
			if($v===null) return true;
			if(!is_string($v) || !in_array(strlen($v),[92,96],true)) return false;
			$bytes = base64_decode($v,true);
			return $bytes!==false && in_array(strlen($bytes),[68,72],true) && self::vector(array_values(unpack('g*',$bytes)),intdiv(strlen($bytes),4));
		}
		// Older recordings also stored the placing at intermediate gates.
		if($key==='duelPlace') return in_array($v,[null,1,2],true);
		if($key==='duelClock') return $v===null || (is_array($v)
			&& (count($v)===4 || (count($v)===5 && self::vector([$v['green'] ?? null],1)))
			&& self::vector([$v['time'] ?? null],1) && $v['time']>=0.
			&& is_int($v['lap'] ?? null) && $v['lap']>=1 && is_int($v['laps'] ?? null) && $v['laps']>=0
			&& in_array($v['standing'] ?? null,['READY 3','READY 2','READY 1','GO','POS 1 OF 2','POS 2 OF 2','YOU WIN','CPU WINS','TIE','CPU DNF'],true));
		if($key==='skids') return is_int($v) && $v>=0 && $v<=65535;
		if($key==='stars') {
			if(!self::vector($v,3) && !(self::vector($v,5) && is_int($v[3]))) return false;
			try { new \TerrainPhonics\Starfield(...$v); }
			catch(\InvalidArgumentException) { return false; }
			return true;
		}
		if($key==='circuitLight') {
			if($v === null) return true;
			if(!is_array($v) || count($v) !== count(JourneyClimate::LIGHT)) return false;
			foreach(JourneyClimate::LIGHT as $name=>[$min,$max]) {
				$n = $v[$name] ?? null;
				if((!is_float($n) && !is_int($n)) || !is_finite($n) || $n < $min || $n > $max) return false;
			}
			return true;
		}
		if($key==='weather') return \TerrainPhonics\Weather::valid($v);
		if($key==='motion') {
			if(!is_string($v) || strlen($v)>144) return false;
			$bytes=base64_decode($v,true);
			if($bytes===false || !in_array(strlen($bytes),[0,12,40,80,104,108],true)) return false;
			foreach(unpack('g*',$bytes) as $value) if(!is_finite($value) || abs($value)>1e9) return false;
			return true;
		}
		if($key==='airPatrol') {
			if($v===null) return true;
			if(!is_array($v) || !array_key_exists('pose',$v) || (isset($v['rivalDriver']) && !is_bool($v['rivalDriver']))) return false;
			$legacy=self::vector($v['flight'] ?? null,9);
			if(isset($v['laneYaw']) && ($legacy || !in_array($v['phase'] ?? null,['arrival','escort'],true)
				|| !self::vector([$v['laneYaw']],1) || abs($v['laneYaw'])>M_PI)) return false;
			if(isset($v['roadGuide']) && ($legacy || !in_array($v['phase'] ?? null,['idle','arrival','escort'],true)
				|| !self::vector($v['roadGuide'],2) || abs($v['roadGuide'][0])>M_PI || $v['roadGuide'][1]<=0.
				|| $v['roadGuide'][1]>AirPatrol::ROAD_MEMORY)) return false;
			if(isset($v['sweepRoom']) && ($legacy || !in_array($v['phase'] ?? null,['arrival','escort'],true)
				|| !self::vector([$v['sweepRoom']],1) || $v['sweepRoom']<0. || $v['sweepRoom']>1.)) return false;
			if(isset($v['laneBearing']) && ($legacy || !in_array($v['phase'] ?? null,['arrival','escort'],true)
				|| !self::vector([$v['laneBearing']],1) || abs($v['laneBearing'])>1.4)) return false;
			if(isset($v['glance']) && (!self::vector($v['glance'],2) || max(abs($v['glance'][0]),abs($v['glance'][1]))>M_PI+.00001)) return false;
			if(isset($v['repelled']) && (!is_bool($v['repelled']) || !in_array($v['phase'] ?? null,['departure','glide','slide','idle'],true))) return false;
			if(in_array($v['phase'] ?? null,['glide','slide'],true) && ($legacy || !($v['repelled'] ?? false))) return false;
			if(isset($v['arrivalPeek']) && (!self::vector([$v['arrivalPeek']],1) || $v['arrivalPeek']<0. || $v['arrivalPeek']>.5)) return false;
			if(!$legacy && !self::vector($v['flight'] ?? null,6)) return false;
			$keys=['x','y','z','yaw','pitch','roll'];
			if(isset($v['seeker'])) {
				$s=$v['seeker'];
				if($legacy || !is_array($s) || !self::vector([$s['clock'] ?? null,$s['passSpeed'] ?? null],2)
					|| (array_key_exists('slot',$s) && !in_array($s['slot'],[0,1],true))
					|| (isset($s['airtime']) && (!isset($s['pose']) || !self::vector([$s['airtime']],1) || $s['airtime']<0.))
					|| (isset($s['flickSide']) && (!in_array($s['flickSide'],[-1,1],true) || ($s['phase'] ?? null)!=='missed'
						|| ($s['driftPass'] ?? false)!==true || isset($s['rearPassGap'])))
					|| (isset($s['tumbleClose']) && (!in_array($s['phase'] ?? null,['drop','chase'],true)
						|| !self::vector([$s['tumbleClose']],1) || $s['tumbleClose']<=0. || $s['tumbleClose']>1.))
					|| (isset($s['rearPassGap']) && (!in_array($s['phase'] ?? null,['missed','return'],true) || !self::vector([$s['rearPassGap']],1) || $s['rearPassGap']<0))
					|| (isset($s['driftPass']) && ($s['driftPass']!==true || !in_array($s['phase'] ?? null,['missed','return'],true)
						|| ($s['phase']==='return' && !isset($s['rearPassGap']))))
					|| (isset($s['passGap']) && (($s['phase'] ?? null)!=='missed' || !self::vector([$s['passGap']],1) || $s['passGap']<0))
					|| (isset($s['mount']) && (!self::vector($s['mount'],5) || !isset($s['impact']) || ($s['phase'] ?? null)!=='reload'))
					|| (isset($s['carFrames']) && !self::vector($s['carFrames'],12))
					|| (isset($s['impact']) && !self::vector($s['impact'],3))
					|| (isset($s['velocity']) && !self::vector($s['velocity'],3)) || !array_key_exists('pose',$s)) return false;
				if(in_array($s['phase'] ?? null,['mounted','reload'],true)) {
					if($s['pose']!==null || ($s['start'] ?? null)!==[]) return false;
				} elseif(!in_array($s['phase'] ?? null,['drop','chase','missed','return'],true)
					|| !(self::vector($s['start'] ?? null,6)
						|| (in_array($s['phase'],['drop','chase'],true) && self::vector($s['start'] ?? null,7) && $s['start'][6]>=0. && $s['start'][6]<=5.)
						|| ($s['phase']==='return' && isset($s['rearPassGap']) && (self::vector($s['start'] ?? null,9)
							|| ((self::vector($s['start'] ?? null,10) || (self::vector($s['start'] ?? null,11) && $s['start'][10]>0. && $s['start'][10]<=1.)) && $s['start'][9]>=.05 && $s['start'][9]<=1.))))
					|| !is_array($s['pose']) || count($s['pose'])!==6 ||
					!self::vector(array_map(fn($k)=>$s['pose'][$k] ?? null,$keys),6)) return false;
			}
			if(($v['phase'] ?? null)==='idle') return $v['pose']===null && (!isset($v['seeker']) || !$legacy);
			if(!in_array($v['phase'] ?? null,['arrival','escort','departure','glide','slide'],true) || !is_array($v['pose'])) return false;
			if(!$legacy) {
				if(!self::vector($v['direction'] ?? null,3)) return false;
				[$x,$y,$z]=$v['direction'];
				if(abs($x*$x+$y*$y+$z*$z-1.)>.001) return false;
				array_push($keys,'speed','power','vx','vy','vz','aileron','stabilator','rudder');
			}
			$p=$v['pose'];
			return count($p)===count($keys) && self::vector(array_map(fn($k)=>$p[$k] ?? null,$keys),count($keys));
		}
		if($key==='beachBalls') return BeachBalls::valid($v);
		if($key==='rangeTimers') return $v===null || self::vector($v,7);
		if($key==='raceDistance') return self::vector([$v],1);
		if(in_array($key,['contacts','shots','balloons','slots','sites'],true)) {
			$limit = match($key) { 'contacts'=>4, 'slots'=>2, 'balloons'=>33, default=>1024 };
			if(!is_array($v) || count($v)>$limit) return false;
			foreach($v as $item) {
				$ok = match($key) {
					'contacts'=>self::vector($item,5), 'shots'=>self::vector($item,8) || self::vector($item,11),
					'balloons'=>self::vector($item,3), 'slots'=>in_array($item,[0,1],true),
					default=>self::site($item)
				};
				if(!$ok) return false;
			}
			return true;
		}
		if($key==='target') {
			if($v===null) return true;
			if(!self::site($v)) return false;
			if($v['kind'] !== 'checkpoint') return !isset($v['waypoint']);
			$a = $v['waypoint'] ?? $v;
			return is_array($a) && self::vector([$a['x']??null,$a['z']??null,$a['yaw']??null,$a['halfWidth']??null],4);
		}
		if($key==='journeyClock') {
			if($v===null) return true;
			if(!is_array($v) || !array_key_exists('start',$v) || !is_array($v['passed'] ?? null)) return false;
			if($v['start'] !== null && !self::vector([$v['start']],1)) return false;
			foreach($v['passed'] as $flag) if($flag !== true) return false;
			$split=$v['split'] ?? null;
			return $split===null || (is_array($split) && in_array($split['label'] ?? '', ['Journey split','Journey finish'],true)
				&& self::vector([$split['at'] ?? null],1) && array_key_exists('seconds',$split)
				&& ($v['start'] === null ? $split['seconds'] === null : self::vector([$split['seconds']],1)));
		}
		if($key==='race') {
			if(!is_array($v) || !is_array($v['splits'] ?? null) || !is_array($v['lapTimes'] ?? null)
				|| !is_string($v['message'] ?? '') || !array_is_list($v['splits']) || !array_is_list($v['lapTimes'])) return false;
			foreach($v['splits'] as $split) if(!is_array($split) || !is_int($split['gate'] ?? null) || !self::vector([$split['time'] ?? null],1)) return false;
			foreach($v['lapTimes'] as $t) if(!self::vector([$t],1)) return false;
			return in_array($v['state']??null,['idle','running','finished'],true)
				&& ($v['state']==='idle' || self::vector([$v['time']??null],1));
		}
		if($key==='range') return is_array($v) && (!isset($v['selected']) || is_int($v['selected']))
			&& self::vector([$v['elapsed']??null,$v['ground']??null,$v['ready']??null,$v['lockProgress']??null],4);
		if($key==='delivery' && isset($v['twoGoals']) && (!is_bool($v['twoGoals']) || !isset($v['match']))) return false;
		if($key==='delivery' && isset($v['match'])) {
			$m=$v['match'];
			if(!is_array($m) || ($m['goal'] ?? null)!==DeliveryMatch::TO_WIN
				|| !is_int($m['cpuScore'] ?? null) || !is_int($v['delivered'] ?? null)
				|| min($v['delivered'],$m['cpuScore'])<0 || max($v['delivered'],$m['cpuScore'])>DeliveryMatch::TO_WIN
				|| !is_bool($m['cpuCarrying'] ?? null) || !is_bool($v['carrying'] ?? null)
				|| ($m['cpuCarrying'] && $v['carrying'])) return false;
			$winner=$v['delivered']===DeliveryMatch::TO_WIN ? 'player' : ($m['cpuScore']===DeliveryMatch::TO_WIN ? 'cpu' : null);
			if(!array_key_exists('winner',$m) || $m['winner']!==$winner || ($winner && ($m['cpuCarrying'] || $v['carrying']))) return false;
		}
		if($key==='delivery') return $v===null || (is_array($v) && is_bool($v['carrying']??null) && is_int($v['delivered']??null)
			&& (!isset($v['target']) || self::site($v['target'])));
		return $key==='driver' && is_bool($v);
	}

	private static function legacyPackageEvent(array $before,array $after): ?string
	{
		if($after['delivered']>$before['delivered']) return 'delivered';
		if($before['carrying'] === $after['carrying']) return null;
		if(!$after['carrying']) return !empty($after['match']['cpuCarrying']) ? 'lost' : null;
		return !empty($before['match']['cpuCarrying']) ? 'stolen' : 'acquired';
	}

	public static function import(mixed $changes, int $samples, ?\Closure $sampleClock=null): self
	{
		if(!is_array($changes) || !array_is_list($changes)) throw new \InvalidArgumentException('Invalid demo events.');
		$events = new self;
		$previous = 0;
		$explicitNotices = false;
		foreach($changes as $change) {
			if(!is_array($change) || !array_is_list($change) || count($change)!==2 || !is_int($change[0])
				|| $change[0]<$previous || $change[0]>=$samples || !is_string($change[1])) throw new \InvalidArgumentException('Invalid demo event order.');
			[$previous,$encoded] = $change;
			$delta = json_decode($encoded,true,32,JSON_THROW_ON_ERROR);
			if(!is_array($delta)) throw new \InvalidArgumentException('Invalid demo event.');
			foreach($delta as $key=>$value)
				if(!self::valid((string)$key,$value)) throw new \InvalidArgumentException('Invalid demo event field.');
			// Earlier tapes stored possession and score. Reconstruct notices on import so seeks use the same clock.
			if(array_key_exists('packageNotice',$delta)) $explicitNotices=true;
			if(!$explicitNotices && $sampleClock!==null && array_key_exists('delivery',$delta)) {
				$before=$events->last['delivery'] ?? null;
				$after=$delta['delivery'];
				$kind=$before!==null && $after!==null ? self::legacyPackageEvent($before,$after) : null;
				if($kind!==null || ($after===null && isset($events->last['packageNotice']))) {
					$delta['packageNotice']=$kind===null ? null : ['kind'=>$kind,'at'=>$sampleClock($previous)];
					$encoded=json_encode($delta,JSON_THROW_ON_ERROR);
				}
			}
			// Older recordings used boarding time until they recorded an actual start-gate crossing.
			if(isset($delta['journeyClock']['start']) && !preg_grep('~/start$~D',array_keys($delta['journeyClock']['passed']))) {
				$delta['journeyClock']['start'] = null;
				if(isset($delta['journeyClock']['split'])) $delta['journeyClock']['split']['seconds'] = null;
				$encoded = json_encode($delta,JSON_THROW_ON_ERROR);
			}
			$events->append($previous,$encoded,$delta);
		}
		return $events;
	}
}
