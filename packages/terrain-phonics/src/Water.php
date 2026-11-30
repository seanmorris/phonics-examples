<?php
declare(strict_types=1);
namespace TerrainPhonics;

/** Analytic directional waves and bounded expanding wakes, shared with water-functions.glsl. */
final class Water implements WaterSurface
{
	/** Limits shared by the shader include. */
	public const MAX_WAVES = 8, MAX_WAKES = 16, WAKE_LIFETIME = 8.0;
	/** Short waves drawn on the surface for shading alone, and the steepness each is drawn at. */
	public const CHOP_WAVES = 16, CHOP_STEEPNESS = .07;
	/** Render configuration shared with the scene and its opaque objects. */
	public WaterAppearance $appearance;
	/** Authored waves and their current amplitude-scaled values used by both samplers. */
	private array $baseWaves, $waves = [];
	private float $waveScale = 1.0;
	/** Wake centers, amplitudes, and creation times. */
	private array $wakes = [];
	/** Time-dependent wake terms reused by the hull probes within a physics substep. */
	private ?float $sampleTime = null;
	private array $sampleWakes = [];
	/** Time sent to the renderer and monotonic edit revision. */
	private float $time = 0;
	private int $revision = 0;

	/**
	 * Construct a water plane with optional explicit waves; an empty list is flat water.
	 * @param float $level Mean world-space surface height in meters.
	 * @param array $waves Records with amplitude, wavelength, direction [x,z], optional angularSpeed and phase.
	 * Angular speed defaults to the deep-water dispersion relation sqrt(9.81 * wavenumber).
	 * @param float $chop Strength of the short chop drawn on the surface for shading alone, 0 for none and 1 for the
	 *   usual. It runs with the first wave's direction and scales with the waves. Nothing floats on it.
	 * @return void Retains validated, normalized parameters for CPU and GPU use.
	 */
	public function __construct(private float $level = 0, array $waves = [], private float $chop = 0.)
	{
		if(!is_finite($level) || count($waves) > self::MAX_WAVES)
		throw new \InvalidArgumentException('Water requires a finite level and at most eight waves');

		if(!is_finite($chop) || $chop < 0)
		throw new \InvalidArgumentException('Water chop must be finite and nonnegative');

		$this->appearance = new WaterAppearance;

		foreach($waves as $wave)
		{
			$amplitude = (float)($wave['amplitude'] ?? .15);
			$wavelength = (float)($wave['wavelength'] ?? 12);
			$direction = $wave['direction'] ?? [1,0];
			$x = (float)($direction[0] ?? 0);
			$z = (float)($direction[1] ?? 0);
			$length = hypot($x, $z);
			$phase = (float)($wave['phase'] ?? 0);

			if(!is_finite($amplitude) || !is_finite($wavelength) || $wavelength <= 0
				|| !is_finite($length) || $length < 1e-9 || !is_finite($phase)
			)
			throw new \InvalidArgumentException('Invalid directional water wave');

			$k = 2 * M_PI / $wavelength;
			$omega = (float)($wave['angularSpeed'] ?? sqrt(9.81 * $k));

			if(!is_finite($omega)) throw new \InvalidArgumentException('Invalid wave angular speed');

			$this->waves[] = [
				'direction' => [$x / $length,$z / $length]
				, 'amplitude' => $amplitude
				, 'wavenumber' => $k
				, 'angularSpeed' => $omega
				, 'phase' => $phase
			];
		}

		$this->baseWaves = $this->waves;
	}

	/**
	 * Make the waves of a sea raised by one steady wind: eight waves from about 50 m down to 5 m long, in uneven
	 * steps, each heading within about 40 degrees of the wind and starting at its own phase. Shorter waves are less
	 * steep. No two wavelengths divide evenly, and no two directions repeat, so the sum does not settle into a
	 * pattern the eye can follow. The heights are scaled together to the given root mean square.
	 * @param array $wind Direction the waves travel, as [x,z].
	 * @param float $height Root mean square of the surface height in meters.
	 * @param int $seed Picks the jitter of the lengths and directions and the phases.
	 * @return array Wave records for the constructor.
	 */
	public static function windSea(array $wind, float $height = .38, int $seed = 1): array
	{
		$x = (float)($wind[0] ?? 1);
		$z = (float)($wind[1] ?? 0);

		if(!is_finite($x) || !is_finite($z) || hypot($x, $z) < 1e-9 || !is_finite($height) || $height < 0)
		throw new \InvalidArgumentException('A wind sea needs a direction and a nonnegative height');

		$heading = atan2($z, $x);
		$state = 1. + fmod(abs((float)$seed) * 48271., 2147483646.);
		$waves = [];
		$sum = 0.;

		for($i = 0; $i < self::MAX_WAVES; $i++)
		{
			$wavelength = 48 * (5 / 48) ** ($i / (self::MAX_WAVES - 1)) * (.9 + .2 * self::random($state));
			// Every other wave turns to the other side of the wind, by up to 40 degrees.
			$angle = $heading + ($i % 2 ? 1 : -1) * deg2rad(5 + 35 * self::random($state));
			$amplitude = .08 * $wavelength / (2 * M_PI) * ($wavelength / 48) ** .25;
			$sum += $amplitude * $amplitude / 2;
			$waves[] = [
				'amplitude' => $amplitude
				, 'wavelength' => $wavelength
				, 'direction' => [cos($angle), sin($angle)]
				, 'phase' => 2 * M_PI * self::random($state)
			];
		}

		$scale = $sum > 0 ? $height / sqrt($sum) : 0.;

		foreach($waves as &$wave) $wave['amplitude'] *= $scale;

		return $waves;
	}

	/**
	 * Step a Lehmer generator, the minimal standard one. It keeps to whole numbers below 2^53 in floating point, so it
	 * gives the same numbers in the browser's 32-bit PHP as in 64-bit PHP.
	 * @param float $state Generator state from 1 to 2^31 - 2, updated in place.
	 * @return float The next number, above 0 and below 1.
	 */
	private static function random(float &$state): float
	{
		$state = fmod($state * 16807., 2147483647.);

		return $state / 2147483647.;
	}

	/**
	 * Work out the short chop's waves at the current time: sixteen from 5 m down to 30 cm, each within 70 degrees of
	 * the wind at its own phase. Each is packed as its wavenumber vector, its phase now, wrapped to one turn, and one
	 * over its wavenumber. The shader then spends one dot product, one cosine and a filter on each.
	 * @return array Packed waves, or none when there is no chop.
	 */
	private function chopWaves(): array
	{
		if($this->chop * $this->waveScale <= 0) return [];

		[$x,$z] = $this->baseWaves[0]['direction'] ?? [1.,0.];
		$heading = atan2($z, $x);
		$state = 2463534.;
		$waves = [];

		for($i = 0; $i < self::CHOP_WAVES; $i++)
		{
			$wavelength = 5 * .06 ** ($i / (self::CHOP_WAVES - 1));
			$k = 2 * M_PI / $wavelength;
			$turn = $heading + deg2rad(70) * (2 * self::random($state) - 1);
			$phase = fmod(2 * M_PI * self::random($state) - sqrt(9.81 * $k) * $this->time, 2 * M_PI);
			$waves[] = [$k * cos($turn), $k * sin($turn), $phase, 1 / $k];
		}

		return $waves;
	}

	/**
	 * Scale the amplitudes of the authored waves. Wakes retain their own strengths.
	 * @param float $scale Nonnegative multiplier. Zero gives calm water between wakes.
	 * @return void Updates the physical samples, shader inputs and visibility bounds together.
	 */
	public function setWaveScale(float $scale): void
	{
		if(!is_finite($scale) || $scale < 0)
		throw new \InvalidArgumentException('Wave scale must be finite and nonnegative');

		if($this->waveScale === $scale) return;

		$waves = [];

		if($scale > 0)
		{
			foreach($this->baseWaves as $wave)
			{
				$wave['amplitude'] *= $scale;

				if(!is_finite($wave['amplitude']))
				throw new \InvalidArgumentException('Scaled wave amplitude must be finite');

				$waves[] = $wave;
			}
		}

		$this->waves = $waves;
		$this->waveScale = $scale;
		$this->revision++;
	}

	/**
	 * Read the amplitude multiplier of the directional waves.
	 * @return float Current scale relative to the authored waves.
	 */
	public function waveScale(): float { return $this->waveScale; }

	/**
	 * Replace the common water level without changing any wave phase.
	 * @param float $level Mean surface height in meters.
	 * @return void Increments the revision only when the level changes.
	 */
	public function setLevel(float $level): void
	{
		if(!is_finite($level)) throw new \InvalidArgumentException('Water level must be finite');

		if($this->level !== $level)
		{
			$this->level = $level;
			$this->revision++;
		}
	}

	/**
	 * Read the common water-plane elevation.
	 * @return float Mean surface height in meters.
	 */
	public function level(): float { return $this->level; }

	/**
	 * Bound the vertical displacement of the water surface.
	 *
	 * @return array Conservative height interval for the displaced mesh including every wake.
	 */
	public function heightRange(): array
	{
		$span = 0.0;

		foreach($this->waves as $wave) $span += abs($wave['amplitude']);

		foreach($this->wakes as $wake) $span += abs($wake[2]);

		return [$this->level - $span,$this->level + $span];
	}

	/**
	 * Read the revision of explicit water level, wave scale and wake edits.
	 * @return int Structural revision, separate from time.
	 */
	public function revision(): int { return $this->revision; }

	/**
	 * Advance renderer time and discard expired wakes. Sampling remains explicitly time-indexed.
	 * @param float $time Finite simulation time in seconds.
	 * @return void Keeps only the bounded live wake records.
	 */
	public function update(float $time): void
	{
		if(!is_finite($time)) throw new \InvalidArgumentException('Water time must be finite');

		$this->time = $time;
		$live = [];

		foreach($this->wakes as $wake)
		if($time - $wake[3] < self::WAKE_LIFETIME) $live[] = $wake;

		if(count($live) !== count($this->wakes))
		{
			$this->wakes = $live;
			$this->sampleTime = null;
		}
	}

	/**
	 * Add an expanding wave packet; oldest packets are evicted at the fixed capacity.
	 * @param float $x World X in meters.
	 * @param float $z World Z in meters.
	 * @param float $strength Signed amplitude in meters, clamped to two meters.
	 * @param float $time Creation time in seconds.
	 * @param float $vx Emitter X velocity for a directional foam trail, in meters per second.
	 * @param float $vz Emitter Z velocity for a directional foam trail, in meters per second.
	 * @return void Adds one bounded wake and advances the edit revision.
	 */
	public function wake(float $x, float $z, float $strength, float $time, float $vx = 0, float $vz = 0): void
	{
		foreach([$x,$z,$strength,$time,$vx,$vz] as $value)
		if(!is_finite($value)) throw new \InvalidArgumentException('Wake parameters must be finite');

		$this->wakes[] = [$x,$z,max(-2.0, min(2.0, $strength)),$time,$vx,$vz];
		$this->sampleTime = null;

		if(count($this->wakes) > self::MAX_WAKES) array_shift($this->wakes);

		$this->revision++;
	}

	/**
	 * Evaluate exact heights and first derivatives of the analytic wave field.
	 * @param float $x World X in meters.
	 * @param float $z World Z in meters.
	 * @param float $time Simulation time in seconds.
	 * @return array{height:float,normal:array,velocity:float,dx:float,dz:float} Height and analytic derivatives.
	 */
	public function sample(float $x, float $z, float $time): array
	{
		foreach([$x,$z,$time] as $value)
		if(!is_finite($value)) throw new \InvalidArgumentException('Water coordinates must be finite');

		$height = $this->level;
		$dx = $dz = $velocity = 0.0;

		foreach($this->waves as $wave)
		{
			[$wx,$wz] = $wave['direction'];
			$k = $wave['wavenumber'];
			$omega = $wave['angularSpeed'];
			$phase = $k * ($wx * $x + $wz * $z) - $omega * $time + $wave['phase'];
			$slope = $wave['amplitude'] * cos($phase);
			$height += $wave['amplitude'] * sin($phase);
			$dx += $slope * $k * $wx;
			$dz += $slope * $k * $wz;
			$velocity -= $slope * $omega;
		}

		if($this->sampleTime !== $time)
		{
			$this->sampleTime = $time;
			$this->sampleWakes = [];

			foreach($this->wakes as [$wx,$wz,$strength,$start])
			{
				$age = $time - $start;

				if($age <= 0 || $age >= self::WAKE_LIFETIME) continue;

				$fade = sin(M_PI * $age / self::WAKE_LIFETIME) ** 2;
				$fadeRate = M_PI / self::WAKE_LIFETIME * sin(2 * M_PI * $age / self::WAKE_LIFETIME);
				$this->sampleWakes[] = [$wx,$wz,$strength,$age,$fade,$fadeRate,(3 * $age + 48) ** 2];
			}
		}

		foreach($this->sampleWakes as [$wx,$wz,$strength,$age,$fade,$fadeRate,$outerSquared])
		{
			// Smooth radial distance avoids an undefined derivative at the packet center.
			$distanceSquared = ($x - $wx) ** 2 + ($z - $wz) ** 2 + .04;

			// Beyond this radius exp(-.35 * 48²) already rounds to zero in a double.
			if($distanceSquared > $outerSquared) continue;

			$r = sqrt($distanceSquared);
			$q = $r - 3 * $age;
			$envelope = $strength * exp(-.45 * $age - .35 * $q * $q);
			$phase = 2.2 * $q;
			$sine = sin($phase);
			$radial = $envelope * $fade * (2.2 * cos($phase) - .7 * $q * $sine);
			$height += $envelope * $fade * $sine;
			$dx += $radial * ($x - $wx) / $r;
			$dz += $radial * ($z - $wz) / $r;
			$velocity += $envelope * ($fadeRate - .45 * $fade) * $sine - 3 * $radial;
		}

		$length = sqrt(1 + $dx * $dx + $dz * $dz);

		return [
			'height' => $height
			, 'normal' => [-$dx / $length,1 / $length,-$dz / $length]
			, 'velocity' => $velocity
			, 'dx' => $dx
			, 'dz' => $dz
		];
	}

	/**
	 * Supply packed vectors matching water-functions.glsl; unused slots need not be uploaded.
	 * @return array Level/time plus waveVectors vec4(dx,dz,k,amplitude), waveDynamics vec2(omega,phase),
	 * and wakeVectors vec4(x,z,strength,start), each represented as a list of vectors.
	 */
	public function uniforms(): array
	{
		$vectors = $dynamics = [];

		foreach($this->waves as $wave)
		{
			$vectors[] = [...$wave['direction'],$wave['wavenumber'],$wave['amplitude']];
			$dynamics[] = [$wave['angularSpeed'],$wave['phase']];
		}

		$raw = $packets = $jets = [];
		$bounds = null;

		foreach($this->wakes as [$x,$z,$strength,$birth,$vx,$vz])
		{
			$raw[] = [$x,$z,$strength,$birth];
			$age = $this->time - $birth;

			if($age < 0 || $age >= self::WAKE_LIFETIME) continue;

			$radius = 3 * $age;
			$packets[] = [$x,$z,$radius,$strength * exp(-.45 * $age) * sin(M_PI * $age / self::WAKE_LIFETIME) ** 2];
			$jets[] = [$vx,$vz];
			// The GPU Gaussian is zero past radius + 18 m. Include a float-rounding margin.
			$r = $radius + 18.02;
			$bounds = $bounds === null
				? [$x - $r,$z - $r,$x + $r,$z + $r]
				: [
					min($bounds[0], $x - $r)
					, min($bounds[1], $z - $r)
					, max($bounds[2], $x + $r)
					, max($bounds[3], $z + $r)
				];
		}

		$wind = $this->baseWaves[0]['direction'] ?? [1.,0.];

		return [
			'level' => $this->level
			, 'time' => $this->time
			, 'chop' => [...$wind, $this->chop * $this->waveScale]
			, 'chopWaves' => $this->chopWaves()
			, 'waveCount' => count($vectors)
			, 'waveVectors' => $vectors
			, 'waveDynamics' => $dynamics
			, 'wakeCount' => count($this->wakes)
			, 'wakeVectors' => $raw
			, 'frameWakes' => $packets
			, 'jetVelocities' => $jets
			, 'wakeBounds' => $bounds
			, 'waves' => $this->waves
			, 'wakes' => $raw
		];
	}
}
