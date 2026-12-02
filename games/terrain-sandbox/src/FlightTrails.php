<?php
declare(strict_types=1);
namespace TerrainSandbox;

/** Short-lived world-space paths laid down by the F5 and its game projectiles. */
final class FlightTrails
{
	// Two vec4 endpoints (position and birth time), followed by kind, lifetime and opacity.
	public const STRIDE = 44;
	public const SMOKE_LIFE = 1.85;
	private const VAPOR_LIFE = .78;
	/** A blast's flash, fireball and smoke: its last smoke puffs fade by seven and a half seconds. */
	public const BLAST_LIFE = 7.5;
	private array $smoke = [], $vapor = [], $bursts = [];
	private float $now = 0.0, $stepStart = 0.0, $density = 0.0;
	private int $tick = 0;
	private array $newBursts = [];

	/** Consume impact births once, independently of redraws or the moving car flash. */
	public function takeBursts(): array
	{
		$points=$this->newBursts;
		$this->newBursts=[];
		return $points;
	}
	private const FLASH_HOLD = .080;
	/** How long a seeker stays lodged in the car after its blast, unless the car leaves the fireball first. */
	public const LODGED_LIFE = .87;

	public function showsLodgedSeeker(): bool { return $this->carFlash!==null; }

	/** Birth tick, birth time and last seated nose position of the car flash. */
	private ?array $carFlash = null;
	public int $revision = 0;

	public function active(): bool { return (bool)($this->vapor || $this->smoke || $this->bursts); }

	/** Every live record: smoke, vapor, then bursts, each STRIDE bytes. */
	public function instances(): string
	{
		return $this->trailInstances() . implode('',array_column($this->bursts,1));
	}

	/** The smoke and vapor records the trail renderer draws; blasts are drawn on their own. */
	public function trailInstances(): string
	{
		return implode('',array_column($this->smoke,1)) . implode('',array_column($this->vapor,1));
	}

	/**
	 * The blasts alive at a point within the last step: where each is now, a car flash moving with the car until it
	 * lets go, how long ago it went off, and whether it hit the car. Only a car hit is carried, so only its record
	 * spans time.
	 *
	 * @param float $alpha Share of the last step elapsed.
	 * @return list<array{0:float,1:float,2:float,3:float,4:bool}> X, height, Z, age in seconds, and car hit.
	 */
	public function blasts(float $alpha): array
	{
		$clock = $this->timeAt($alpha);
		$blasts = [];

		foreach(array_column($this->bursts,1) as $bytes)
		foreach(str_split($bytes,self::STRIDE) as $record)
		{
			[,$x,$y,$z,$birth,$ex,$ey,$ez,$end,,,$start] = unpack('g*',$record);
			$age = $clock - $birth;

			if($age < 0. || $age >= self::BLAST_LIFE) continue;

			$car = $end > $start;

			if($car)
			{
				$t = max(0.,min(1.,($clock-$start)/($end-$start)));
				[$x,$y,$z] = [$x+($ex-$x)*$t,$y+($ey-$y)*$t,$z+($ez-$z)*$t];
			}

			$blasts[] = [$x,$y,$z,$age,$car];
		}

		return $blasts;
	}

	public function timeAt(float $alpha): float
	{
		return $this->stepStart + $alpha * ($this->now - $this->stepStart);
	}

	private function expire(array &$frames, float $life): void
	{
		while(($key = array_key_first($frames)) !== null && $this->stepStart - $frames[$key][0] >= $life)
		{
			unset($frames[$key]);
			$this->revision++;
		}
	}

	private function advance(float $dt): void
	{
		$this->stepStart = $this->now;
		$this->now += $dt;
		$this->tick++;
		$this->expire($this->vapor,self::VAPOR_LIFE);
		$this->expire($this->smoke,self::SMOKE_LIFE);
		$this->expire($this->bursts,self::BLAST_LIFE);

	}

	/** Build the same exhaust segments from the arcade prop's visible poses, in live play or a replay. */
	public function seeker(float $dt, ?array $before, ?array $after, ?array $impact, ?array $mount, array $car, float $impactAge=0., ?array $previousCar=null,
		?array $previousPlane=null, ?array $plane=null): void
	{
		if($dt<=0.) return;
		$this->step($dt,$previousPlane,$plane);
		if($after!==null) {
			$before ??= $after;
			$this->exhaust([$before['x'],$before['y'],$before['z']],[$after['x'],$after['y'],$after['z']],
				array_slice(VehicleModel::basis($before),6),array_slice(VehicleModel::basis($after),6),$dt);
		}
		if($impact!==null) {
			$age=min($dt,max(0.,$impactAge));
			$point=$impact;
			if($mount!==null) {
				$point=SeekerMount::point($mount,$car);
				if($age>0. && $previousCar!==null) {
					$old=SeekerMount::point($mount,$previousCar);
					foreach($old as $i=>$v) $point[$i]+=($v-$point[$i])*$age/$dt;
				}
				$this->carFlash=[$this->tick,$this->now-$age,$point];
			}
			$this->burst($point,$dt-$age);
		}
		if($mount===null) $this->carFlash=null;
		elseif($this->carFlash!==null) $this->carryFlash(SeekerMount::point($mount,$car));
	}

	/** Move the existing burst, then freeze its center at the release instant, even midway through a tick. */
	private function carryFlash(array $nose): void
	{
		[$tick,$birth,$from]=$this->carFlash;
		$start=max($birth,$this->stepStart);
		$end=min($this->now,$birth+self::FLASH_HOLD);
		$center=$from;
		if($end>$start) {
			$t=($end-$start)/($this->now-$start);
			foreach($nose as $i=>$v) $center[$i]+=$t*($v-$from[$i]);
			$this->bursts[$tick][1]=pack('g*',$from[0],$from[1],$from[2],$birth,$center[0],$center[1],$center[2],$end,2.,self::BLAST_LIFE,$start);
			$this->revision++;
		}
		// At speed the driver can leave the fireball well before its last puff fades.
		$outside=($nose[0]-$center[0])**2+($nose[1]-$center[1])**2+($nose[2]-$center[2])**2>8.**2;
		$this->carFlash=$outside || $this->now-$birth>=self::LODGED_LIFE ? null : [$tick,$birth,$center];
	}

	public function step(float $dt, ?array $before, ?array $after): void
	{
		if($dt<=0.) return;
		$this->advance($dt);
		if($before===null || $after===null) { $this->density=0.; return; }
		// The vertical component of the span stays well behaved through inverted flight and loops.
		$bank = abs(sin($after['roll']) * cos($after['pitch']));
		if($bank < .15 && $this->density === 0.0) return;
		$oldAxes = VehicleModel::basis($before);
		$axes = VehicleModel::basis($after);
		$bend = 0.0;
		for($i = 6; $i < 9; $i++) $bend += ($axes[$i] - $oldAxes[$i]) ** 2;
		// Visual load follows the change in flight direction at the current airspeed.
		// Early patrol recordings stored only the aircraft pose.
		$speed = $after['speed'] ?? hypot(hypot($after['x']-$before['x'],$after['z']-$before['z']),$after['y']-$before['y'])/$dt;
		$turnLoad = sqrt($bend) * $speed / $dt;
		$demand = min(1.0,max(0.0,($bank - .15) / .65)) * min(1.0,max(0.0,($turnLoad - 2.0) / 24.0));
		$this->density += ($demand - $this->density) * (1 - exp(-$dt / .13));
		if($this->density < .012) { if($demand === 0.0) $this->density = 0.0; return; }

		$bytes = '';
		foreach([-1,1] as $side)
		{
			$a = self::wingtip($before,$oldAxes,$side);
			$b = self::wingtip($after,$axes,$side);
			$bytes .= pack('g*',$a[0],$a[1],$a[2],$this->stepStart, $b[0],$b[1],$b[2],$this->now,
				0.0,self::VAPOR_LIFE,$this->density);
		}
		$this->vapor[$this->tick] = [$this->now,$bytes];
		$this->revision++;
	}

	/** Aft end of each wingtip rail in the baked gear-up mesh, in its balance-point frame. */
	private static function wingtip(array $pose, array $axes, int $side): array
	{
		$tip = [$pose['x'],$pose['y'],$pose['z']];
		for($i = 0; $i < 3; $i++) $tip[$i] += $side*4.17*$axes[$i] - .48*$axes[3+$i] - 2.16*$axes[6+$i];
		return $tip;
	}

	/** Leave one cooling puff at the exhaust on each cough of the failed engine. */
	public function damagedExhaust(array $before,array $after,float $glideAge,float $dt): void
	{
		$interval=Jet::EXHAUST_PUFF_INTERVAL;
		$puffTime=floor(($glideAge+1.e-7)/$interval)*$interval;
		if($puffTime<=0. || $puffTime<=$glideAge-$dt+1.e-7) return;
		$f=min(1.,max(0.,1.-($glideAge-$puffTime)/$dt));
		$pose=AirPatrol::interpolate($before,$after,$f);
		$axes=VehicleModel::basis($pose);
		$point=[$pose['x'],$pose['y'],$pose['z']];
		foreach($point as $i=>$v) $point[$i]=$v-.23*$axes[3+$i]-6.30*$axes[6+$i];
		$sample=[...$point,$this->stepStart+$f*$dt];
		$this->smoke[$this->tick] ??= [$this->now,''];
		$this->smoke[$this->tick][1].=pack('g*',...array_merge($sample,$sample,[5.,1.35,.70]));
		$this->revision++;
	}

	public function exhaust(array $a, array $b, array $oldDirection, array $direction, float $duration): void
	{
		// The exhaust leaves the back of the four-meter game model.
		for($i = 0; $i < 3; $i++)
		{
			$a[$i] -= 2.0 * $oldDirection[$i];
			$b[$i] -= 2.0 * $direction[$i];
		}
		$this->smoke[$this->tick] ??= [$this->now,''];
		$this->smoke[$this->tick][1] .= pack('g*',$a[0],$a[1],$a[2],$this->stepStart,
			$b[0],$b[1],$b[2],min($this->now,$this->stepStart+$duration),1.0,self::SMOKE_LIFE,1.0);
		$this->revision++;
	}

	/** A world-space flash and smoke bloom born at the instant of contact within this step. */
	public function burst(array $point, float $duration): void
	{
		if(count($this->newBursts)>=8) array_shift($this->newBursts);
		$this->newBursts[]=$point;
		[$x,$y,$z] = $point;
		$birth = min($this->now,$this->stepStart+$duration);
		$this->bursts[$this->tick] ??= [$this->now,''];
		$this->bursts[$this->tick][1] .= pack('g*',$x,$y,$z,$birth,$x,$y,$z,$birth,2.0,self::BLAST_LIFE,$birth);
		$this->revision++;
	}
}
