<?php
declare(strict_types=1);
namespace TerrainPhonics;

/** An analytic weather timeline. Each edit anchors the current state so a replay can sample it in either direction. */
final class Weather
{
	public const DEFAULTS = [
		'coverage' => 0
		, 'altitude' => 3500
		, 'shadow' => 45
		, 'cloudLight' => 50
		, 'stormDark' => 0
		, 'wind' => 12
		, 'heading' => 90
		, 'kind' => 'none'
		, 'intensity' => 0
		, 'roadSnow' => 100
		, 'hold' => 0
		, 'lightning' => 0
		, 'boltSeconds' => .8
		, 'flashDark' => 70
		, 'flashGlow' => 100
		, 'flashLight' => 0
		, 'boltWidth' => 100
		, 'boltZigzag' => 100
		, 'boltForks' => 100
		, 'boltReach' => 800
		, 'boltColor' => '#80a3ff'
		, 'fireworks' => 0
		, 'fireworkSize' => 100
		, 'fireworkHeight' => 200
		, 'fireworkX' => 0
		, 'fireworkZ' => 0
		, 'iceCloud' => 0
		, 'sunHalo' => 100
		, 'sunDogs' => 100
		, 'milkyWay' => 100
		, 'sunRays' => 100
		, 'rayShadow' => 50
		, 'raySpread' => 100
		, 'rainbow' => 100
		, 'rainbowSecond' => 100
		, 'blowSnow' => 60
		, 'blowSand' => 0
		, 'blowTurbulence' => 100
		, 'blowEddy' => 8
		, 'blowHeight' => .4
		, 'sandColor' => '#c9a876'
		, 'fogBanks' => 50
		, 'lampHalos' => 100
		, 'mist' => 100
		, 'mistRise' => 1.2
		, 'mistSeconds' => 1.4
		, 'mistNear' => 6
		, 'thunder' => 100
		, 'thunderStrike' => 2500
		, 'thunderCarry' => 1200
		, 'thunderMuffle' => 900
		, 'thunderBass' => 4
		, 'thunderRoll' => 100
	];
	public const PRESETS = [
		'clear' => ['coverage' => 0,'kind' => 'none','intensity' => 0,'lightning' => 0,'stormDark' => 0]
		, 'cloudy' => ['coverage' => 55,'kind' => 'none','intensity' => 0,'lightning' => 0,'stormDark' => 0]
		, 'rain' => ['coverage' => 88,'kind' => 'rain','intensity' => 100,'lightning' => 0,'stormDark' => 0]
		, 'snow' => ['coverage' => 78,'kind' => 'snow','intensity' => 100,'lightning' => 0,'stormDark' => 0]
		, 'storm' => ['coverage' => 96,'kind' => 'rain','intensity' => 100,'lightning' => 60,'stormDark' => 65]
	];
	private const LIMITS = [
		'coverage' => [0,100]
		, 'altitude' => [100,30000]
		, 'shadow' => [0,100]
		, 'cloudLight' => [0,100]
		, 'stormDark' => [0,100]
		, 'wind' => [0,150]
		, 'heading' => [0,360]
		, 'intensity' => [0,100]
		, 'roadSnow' => [0,100]
		, 'hold' => [0,1]
		, 'lightning' => [0,100]
		, 'boltSeconds' => [.3,2]
		, 'flashDark' => [0,100]
		, 'flashGlow' => [0,200]
		, 'flashLight' => [0,100]
		, 'boltWidth' => [25,400]
		, 'boltZigzag' => [0,200]
		, 'boltForks' => [0,100]
		, 'boltReach' => [0,1500]
		, 'fireworks' => [0,120]
		, 'fireworkSize' => [50,300]
		, 'fireworkHeight' => [80,500]
		, 'fireworkX' => [-65536,65536]
		, 'fireworkZ' => [-65536,65536]
	] + self::EFFECT_LIMITS;
	/** Numeric weather effects that can be authored along a journey or between circuit laps. */
	public const EFFECT_LIMITS = [
		'iceCloud' => [0,100]
		, 'sunHalo' => [0,300]
		, 'sunDogs' => [0,300]
		, 'milkyWay' => [0,300]
		, 'sunRays' => [0,300]
		, 'rayShadow' => [0,100]
		, 'raySpread' => [20,250]
		, 'rainbow' => [0,300]
		, 'rainbowSecond' => [0,200]
		, 'blowSnow' => [0,100]
		, 'blowSand' => [0,100]
		, 'blowTurbulence' => [0,250]
		, 'blowEddy' => [4,64]
		, 'blowHeight' => [.05,1.5]
		, 'fogBanks' => [0,100]
		, 'lampHalos' => [0,200]
		, 'mist' => [0,250]
		, 'mistRise' => [.3,3]
		, 'mistSeconds' => [.3,3]
		, 'mistNear' => [0,20]
		, 'thunder' => [0,200]
		, 'thunderStrike' => [500,8000]
		, 'thunderCarry' => [300,5000]
		, 'thunderMuffle' => [300,3000]
		, 'thunderBass' => [-6,14]
		, 'thunderRoll' => [0,200]
	];
	/** Controls a saved state may leave out, having been saved before they existed. */
	private const LATER = [
		'roadSnow' => true
		, 'hold' => true
		, 'cloudLight' => true
		, 'stormDark' => true
		, 'lightning' => true
		, 'boltSeconds' => true
		, 'flashDark' => true
		, 'flashGlow' => true
		, 'flashLight' => true
		, 'boltWidth' => true
		, 'boltZigzag' => true
		, 'boltForks' => true
		, 'boltReach' => true
		, 'boltColor' => true
		, 'fireworks' => true
		, 'fireworkSize' => true
		, 'fireworkHeight' => true
		, 'fireworkX' => true
		, 'fireworkZ' => true
		, 'iceCloud' => true
		, 'sunHalo' => true
		, 'sunDogs' => true
		, 'milkyWay' => true
		, 'sunRays' => true
		, 'rayShadow' => true
		, 'raySpread' => true
		, 'rainbow' => true
		, 'rainbowSecond' => true
		, 'blowSnow' => true
		, 'blowSand' => true
		, 'blowTurbulence' => true
		, 'blowEddy' => true
		, 'blowHeight' => true
		, 'sandColor' => true
		, 'fogBanks' => true
		, 'lampHalos' => true
		, 'mist' => true
		, 'mistRise' => true
		, 'mistSeconds' => true
		, 'mistNear' => true
		, 'thunder' => true
		, 'thunderStrike' => true
		, 'thunderCarry' => true
		, 'thunderMuffle' => true
		, 'thunderBass' => true
		, 'thunderRoll' => true
	];
	private array $controls = self::DEFAULTS;
	private float $start = 0., $wet = 0., $snow = 0., $x = 0., $z = 0.;
	/** One strike of lightning called down by hand: the X and Z it leaves the cloud at, its start and its seed. */
	private array $called = [];
	/** One firework shell fired by hand: when it left the ground and its seed. */
	private array $fired = [];
	/** A finite display independent of the editable weather show: time, world XYZ, burst rise, shell seed. */
	private array $finale = [];

	/**
	 * Read the current fireworks event for playback or serialization.
	 *
	 * @return array Current display state, or an empty array between displays.
	 */
	public function finale(): array { return $this->finale; }

	/**
	 * End the previous journey’s celebration when starting a fresh run.
	 *
	 * @return void No value.
	 */
	public function stopFinale(): void { $this->finale = []; }

	/**
	 * Start a seeded celebration at a world-space launch site.
	 *
	 * @param float $time Scene time in seconds.
	 * @param float $x Position along the world X axis in meters.
	 * @param float $y Launch elevation in world meters.
	 * @param float $z Position along the world Z axis in meters.
	 * @param float $rise Burst height above the launch site in meters.
	 * @param bool $directed Whether individual launch sites follow the viewer.
	 * @return void No value.
	 */
	public function startFinale(float $time, float $x, float $y, float $z, float $rise, bool $directed = false): void
	{
		$event = [$time,$x,$y,$z,$rise,crc32(pack('e', $time)) & 0xFFFFFF];

		if($directed)
		{
			$event[] = -1;
			$event[] = [];
		}

		if(!self::validFinale($event)) throw new \InvalidArgumentException('Invalid fireworks display.');

		$this->finale = $event;
	}

	/**
	 * Sample the launch view once per scheduled shell. Null means no launch site is visible.
	 *
	 * @param float $time Scene time in seconds.
	 * @param callable $site Launch-site callback receiving the shell index and seed.
	 * @return void No value.
	 */
	public function advanceFinale(float $time, callable $site): void
	{
		if(!isset($this->finale[6])) return;

		$elapsed = $time - $this->finale[0];

		if($elapsed >= Fireworks::JOURNEY_LIFE)
		{
			$this->finale = [];

			return;
		}

		$seed = $this->finale[5];

		for($i = $this->finale[6] + 1; $i < Fireworks::JOURNEY_COUNT; $i++)
		{
			$at = Fireworks::journeyDelay($seed, $i);

			if($at > $elapsed) break;

			$this->finale[6] = $i;
			$sites = &$this->finale[7];
			$life = Fireworks::CLIMB + Fireworks::BURN;

			while($sites && $elapsed - Fireworks::journeyDelay($seed, $sites[0][0]) >= $life) array_shift($sites);

			if($elapsed - $at >= $life) continue;

			$pose = $site($i, Fireworks::journeySeed($seed, $i));

			if($pose !== null) $sites[] = [$i,...$pose];
		}
	}

	/**
	 * Visible shells and their fixed launch sites at the current playback time.
	 *
	 * @param float $time Scene time in seconds.
	 * @return array Active shells with their age and any fixed launch site.
	 */
	public function finaleShells(float $time): array
	{
		$event = $this->finale;

		if(!$event || $time < $event[0] || $time >= $event[0] + $this->finaleLife()) return [];

		if(!isset($event[6])) return Fireworks::finale($event[0], $time, $event[5]);

		$flying = [];

		foreach($event[7] as [$index,$x,$y,$z,$rise])
		{
			$age = $time - $event[0] - Fireworks::journeyDelay($event[5], $index);

			if($age >= 0. && $age < Fireworks::CLIMB + Fireworks::BURN)
			$flying[] = [Fireworks::journeySeed($event[5], $index),$age,[$x,$y,$z,$rise]];
		}

		return $flying;
	}

	/**
	 * Choose the lifetime of the active display including its last burst.
	 *
	 * @return float Duration in seconds including the final shell's burn.
	 */
	private function finaleLife(): float
	{
		return isset($this->finale[6]) ? Fireworks::JOURNEY_LIFE : Fireworks::FINALE_LIFE;
	}

	/**
	 * Validate a fireworks event before restoring it.
	 *
	 * @param mixed $event Serialized finale state.
	 * @return bool True when the saved event can be restored.
	 */
	private static function validFinale(mixed $event): bool
	{
		if(!is_array($event) || !array_is_list($event) || !in_array(count($event), [6,8], true)) return false;

		/**
		 * Check a numeric field in a saved fireworks display.
		 *
		 * @param mixed $v Value from the serialized event.
		 * @return bool True for a finite number in the supported range.
		 */
		$finite = static fn($v) => (is_int($v) || is_float($v)) && is_finite($v) && abs($v) <= 1e12;

		foreach(array_slice($event, 0, 6) as $value) if(!$finite($value)) return false;

		if($event[4] <= 0. || !is_int($event[5]) || $event[5] < 0 || $event[5] > 0xFFFFFF) return false;

		if(count($event) === 6) return true;

		if(!is_int($event[6]) || $event[6] < -1 || $event[6] >= Fireworks::JOURNEY_COUNT
			|| !is_array($event[7]) || !array_is_list($event[7]) || count($event[7]) > Fireworks::JOURNEY_COUNT
		)
		return false;

		$previous = -1;

		foreach($event[7] as $row)
		{
			if(!is_array($row) || !array_is_list($row) || count($row) !== 5 || !is_int($row[0])
				|| $row[0] <= $previous || $row[0] > $event[6]
			) return false;

			foreach(array_slice($row, 1) as $value) if(!$finite($value)) return false;

			if($row[4] <= 0.) return false;

			$previous = $row[0];
		}

		return true;
	}

	/**
	 * Validate and normalize editable weather controls.
	 *
	 * @param array $controls Weather control values keyed by setting.
	 * @return array Validated weather settings.
	 */
	private static function checked(array $controls): array
	{
		foreach($controls as $key => $value)
		{
			if($key === 'kind' && in_array($value, ['none','rain','snow'], true)) continue;

			$color = in_array($key, ['boltColor','sandColor'], true) && is_string($value);

			if($color && preg_match('/^#[0-9a-f]{6}$/i', $value)) continue;

			if(!isset(self::LIMITS[$key]) || (!is_int($value) && !is_float($value)) || !is_finite($value)
				|| $value < self::LIMITS[$key][0] || $value > self::LIMITS[$key][1]
			)
			throw new \InvalidArgumentException('Invalid weather control: ' . $key);
		}

		return $controls;
	}

	/**
	 * Read the active weather controls.
	 *
	 * @return array Current weather settings.
	 */
	public function controls(): array { return $this->controls; }

	/** True when geographic north points along local +Z. Authored headings stay compass bearings. */
	public bool $reverseNorth = false;

	/**
	 * Wind heading in the local simulation frame.
	 * @return float Degrees clockwise from local -Z.
	 */
	public function localHeading(): float
	{
		return $this->reverseNorth ? fmod($this->controls['heading'] + 180., 360.) : $this->controls['heading'];
	}

	/**
	 * Evaluate precipitation accumulation and drying at a simulation time.
	 *
	 * @param float $time Simulation time in seconds.
	 * @return array Wetness and snow cover fractions.
	 */
	public function ground(float $time): array
	{
		// A held ground keeps its wetness and snow whatever the weather.
		if($this->controls['hold'] >= 1) return [$this->wet,$this->snow];

		$t = max(0., $time - $this->start);
		$rate = $this->controls['intensity'] * .01;

		if($rate > 0 && $this->controls['kind'] === 'snow') return [$this->wet,min(1., $this->snow + $t * $rate / 60.)];

		if($rate > 0 && $this->controls['kind'] === 'rain')
		return [min(1., $this->wet + $t * $rate / 20.),max(0., $this->snow - $t * $rate / 60.)];

		$melt = min($this->snow, $t / 120.);

		return [
			max(0., min(1., $this->wet + $melt) - max(0., $t - 120. * $this->snow) / 90.)
			, max(0., $this->snow - $melt)
		];
	}

	/**
	 * Advance the cloud field with the wind from its last anchored position.
	 *
	 * @param float $time Simulation time in seconds.
	 * @return array Horizontal cloud displacement.
	 */
	public function offset(float $time): array
	{
		$a = deg2rad($this->localHeading());
		$distance = ($time - $this->start) * $this->controls['wind'] * .44704;

		// Heading zero is north (local −Z). The two cloud scales and the particle volume repeat within this period.
		return [fmod($this->x + $distance * sin($a), 65536.),fmod($this->z - $distance * cos($a), 65536.)];
	}

	/**
	 * Capture weather settings and accumulated state for replay or saving.
	 *
	 * @param ?float $time Simulation time in seconds.
	 * @return array Portable weather state at the requested time.
	 */
	public function snapshot(?float $time = null): array
	{
		// A called strike is kept only while it is still lit, so a state saved later does not carry a spent one.
		$strike = $this->called && ($time ?? $this->start) - $this->called[2] < $this->controls['boltSeconds']
			? ['strike' => $this->called]
			: [];

		// A fired shell is kept while it is in the air, for the same reason.
		$shell = $this->fired && ($time ?? $this->start) - $this->fired[0] < Fireworks::CLIMB + Fireworks::BURN
			? ['shell' => $this->fired]
			: [];

		return [
			'controls' => $this->controls
			, 'time' => $time ?? $this->start
			, 'ground' => $time === null ? [$this->wet,$this->snow] : $this->ground($time)
			, 'offset' => $time === null ? [$this->x,$this->z] : $this->offset($time)
		] + $strike + $shell + ($this->finale && ($time ?? $this->start) < $this->finale[0] + $this->finaleLife()
			? ['finale' => $this->finale]
			: []
		);
	}

	/**
	 * Validate a saved weather state before applying it.
	 *
	 * @param mixed $s Proposed saved weather state.
	 * @return bool Whether the snapshot can be restored.
	 */
	public static function valid(mixed $s): bool
	{
		if(!is_array($s) || !is_array($s['controls'] ?? null)
			|| array_diff_key(self::DEFAULTS, $s['controls'], self::LATER)
		)
		return false;

		try { self::checked($s['controls']); } catch(\InvalidArgumentException) { return false; }

		foreach(['time' => [-1e12,1e12],'ground' => [0.,1.],'offset' => [-65536.,65536.]] as $key => [$lo,$hi])
		{
			$v = $key === 'time' ? [$s[$key] ?? null] : ($s[$key] ?? null);

			if(!is_array($v) || !array_is_list($v) || count($v) !== ($key === 'time' ? 1 : 2)) return false;

			foreach($v as $n) if((!is_int($n) && !is_float($n)) || !is_finite($n) || $n < $lo || $n > $hi) return false;
		}

		if(isset($s['strike']))
		{
			if(!is_array($s['strike']) || !array_is_list($s['strike']) || count($s['strike']) !== 4) return false;

			foreach($s['strike'] as $n)
			if((!is_int($n) && !is_float($n)) || !is_finite($n) || abs($n) > 1e12)
			return false;
		}

		if(isset($s['finale']) && !self::validFinale($s['finale'])) return false;

		if(isset($s['shell']))
		{
			if(!is_array($s['shell']) || !array_is_list($s['shell']) || count($s['shell']) !== 2) return false;

			foreach($s['shell'] as $n)
			if((!is_int($n) && !is_float($n)) || !is_finite($n) || abs($n) > 1e12)
			return false;
		}

		return true;
	}

	/**
	 * Restore weather and align its clock with the destination session.
	 *
	 * @param array $s Weather snapshot to validate or restore.
	 * @param ?float $time Simulation time in seconds.
	 * @return void No value.
	 */
	public function restore(array $s, ?float $time = null): void
	{
		if(!self::valid($s)) throw new \InvalidArgumentException('Invalid saved weather.');

		$this->controls = $s['controls'] + self::DEFAULTS;
		$this->start = $time ?? $s['time'];
		[$this->wet,$this->snow] = $s['ground'];
		[$this->x,$this->z] = $s['offset'];
		$this->called = [];

		// A strike saved in flight keeps its age on the new clock.
		if(isset($s['strike']))
		{
			[$x, $z, $began, $seed] = $s['strike'];
			$this->called = [(float)$x, (float)$z, $began + $this->start - $s['time'], (int)$seed];
		}

		$this->finale = $s['finale'] ?? [];

		if($this->finale) $this->finale[0] += $this->start - $s['time'];

		$this->fired = isset($s['shell']) ? [$s['shell'][0] + $this->start - $s['time'], (int)$s['shell'][1]] : [];
	}

	/**
	 * Commit ground conditions and cloud position at the supplied time.
	 *
	 * @param float $time Simulation time in seconds.
	 * @return void No value.
	 */
	private function anchor(float $time): void
	{
		[$this->wet,$this->snow] = $this->ground($time);
		[$this->x,$this->z] = $this->offset($time);
		$this->start = $time;
	}

	/**
	 * Apply weather controls after advancing the previous conditions to the edit time.
	 *
	 * @param array $controls Weather control values keyed by setting.
	 * @param float $time Simulation time in seconds.
	 * @param bool $resetGround Clear accumulated wetness and snow during the edit.
	 * @return void No value.
	 */
	public function edit(array $controls, float $time, bool $resetGround = false): void
	{
		$next = self::checked($controls) + $this->controls;

		if(!$resetGround && $next === $this->controls) return;

		$this->anchor($time);
		$this->controls = $next;

		if($resetGround) $this->wet = $this->snow = 0.;
	}

	/**
	 * Set how much snow lies on the ground, as if it had already fallen.
	 *
	 * The weather goes on from there: snowfall adds to the cover, and rain or clear weather melts it.
	 *
	 * @param float $snow Snow cover from 0 to 1.
	 * @param float $time Simulation time in seconds.
	 * @return void No value.
	 */
	public function cover(float $snow, float $time): void
	{
		if(!is_finite($snow) || $snow < 0 || $snow > 1) throw new \InvalidArgumentException('Invalid snow cover.');

		$this->anchor($time);
		$this->snow = $snow;
	}

	/**
	 * Set how wet the ground is, as if the rain had already fallen.
	 *
	 * The weather goes on from there: rain and melting snow add to the wetness, and clear weather dries it.
	 *
	 * @param float $wet Wetness from 0 to 1.
	 * @param float $time Simulation time in seconds.
	 * @return void No value.
	 */
	public function soak(float $wet, float $time): void
	{
		if(!is_finite($wet) || $wet < 0 || $wet > 1) throw new \InvalidArgumentException('Invalid wetness.');

		$this->anchor($time);
		$this->wet = $wet;
	}

	/**
	 * Fire one firework shell from the launch site, whatever the fireworks rate.
	 *
	 * @param float $time Simulation time in seconds.
	 * @return void No value.
	 */
	public function launch(float $time): void
	{
		if(!is_finite($time) || abs($time) > 1e12) throw new \InvalidArgumentException('Invalid firework launch.');

		$this->fired = [$time, crc32(pack('e', $time)) & 0xFFFFFF];
	}

	/**
	 * Read the shell fired by hand.
	 *
	 * @return array When it left the ground, in seconds, and its seed, or an empty array when none was fired.
	 */
	public function fired(): array { return $this->fired; }

	/**
	 * Call one strike of lightning down, whatever the lightning rate.
	 *
	 * It leaves the cloud over the given place and lands on the highest ground nearby, as the storm's own do. The
	 * scene draws it only under cloud.
	 *
	 * @param float $x World X the strike leaves the cloud over, in meters.
	 * @param float $z World Z the strike leaves the cloud over, in meters.
	 * @param float $time Simulation time in seconds.
	 * @return void No value.
	 */
	public function strike(float $x, float $z, float $time): void
	{
		if(!is_finite($x) || !is_finite($z) || !is_finite($time) || max(abs($x), abs($z), abs($time)) > 1e12)
		throw new \InvalidArgumentException('Invalid lightning strike.');

		$this->called = [$x, $z, $time, crc32(pack('e3', $x, $z, $time)) & 0xFFFFFF];
	}

	/**
	 * Read the strike called down by hand.
	 *
	 * @return array Its X, Z, start in seconds and seed, or an empty array when none was called.
	 */
	public function called(): array { return $this->called; }

	/**
	 * Adjust the weather origin when moving between landscape coordinate frames.
	 *
	 * @param float $x Horizontal offset between landscape origins along X.
	 * @param float $z Horizontal offset between landscape origins along Z.
	 * @param float $time Simulation time in seconds.
	 * @return void No value.
	 */
	public function translate(float $x, float $z, float $time): void
	{
		$this->anchor($time);
		$this->x = fmod($this->x + $x, 65536.);
		$this->z = fmod($this->z + $z, 65536.);

		if($this->finale)
		{
			$this->finale[1] += $x;
			$this->finale[3] += $z;

			if(isset($this->finale[7]))
			foreach($this->finale[7] as &$site)
			{
				$site[1] += $x;
				$site[3] += $z;
			}

			unset($site);
		}

		if($this->called) [$this->called[0], $this->called[1]] = [$this->called[0] + $x, $this->called[1] + $z];
	}

	/**
	 * Check whether weather requires a new frame at the current time.
	 *
	 * @param float $time Simulation time in seconds.
	 * @param float $previous Simulation time of the previous frame in seconds.
	 * @return bool Whether wind, precipitation, lightning or ground accumulation can change the image.
	 */
	public function moving(float $time, float $previous): bool
	{
		if($time === $previous) return false;

		// A shell fired by hand keeps frames coming while it is in the air, and a called strike from a second before
		// it begins until it ends.
		$shell = $this->fired && $previous >= $this->fired[0]
			&& $previous - $this->fired[0] < Fireworks::CLIMB + Fireworks::BURN;

		$strike = $this->called && $previous >= $this->called[2] - 1.
			&& $previous - $this->called[2] < $this->controls['boltSeconds'];

		return ($this->controls['coverage'] > 0 && $this->controls['wind'] > 0)
			|| ($this->controls['kind'] !== 'none' && $this->controls['intensity'] > 0)
			|| ($this->controls['coverage'] > 0 && $this->controls['lightning'] > 0)
			|| $this->controls['fireworks'] > 0
			|| $shell
			|| ($this->finale && $time >= $this->finale[0] && $previous < $this->finale[0] + $this->finaleLife())
			|| $strike
			|| (($this->wet > 0. || $this->snow > 0.) && $this->ground($time) !== $this->ground($previous));
	}
}
