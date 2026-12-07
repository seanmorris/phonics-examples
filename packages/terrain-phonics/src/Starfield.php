<?php
declare(strict_types=1);
namespace TerrainPhonics;

/** Celestial effects sampled from simulation time so pause, seeking, and camera turns keep the same sky. */
final class Starfield
{
	public const DEFAULTS = ['starBrightness' => 100., 'starTwinkle' => 0., 'shootingStars' => 0.];
	/** The most shooting stars a minute. Each lane flies at most one a second, so past 60 several cross at once. */
	public const MAX_PER_MINUTE = 300.;
	private const LANES = 5;

	/**
	 * Validate brightness, twinkle strength and meteor frequency.
	 *
	 * @param float $brightness Star brightness as a percentage of the default.
	 * @param float $twinkle Star brightness variation in percent, up to 300. Past 100 a star flares higher at the
	 * top of its swing and dims no further at the bottom.
	 * @param float $perMinute Mean shooting-star frequency per minute, up to MAX_PER_MINUTE.
	 * @param int|null $scheduledSecond Second whose admission was decided before a rate change.
	 * @param float|null $scheduledRate Rate in force when that second began.
	 * @return void No value.
	 */
	public function __construct(
		public readonly float $brightness = 100.
		, public readonly float $twinkle = 0.
		, public readonly float $perMinute = 0.
		, private readonly ?int $scheduledSecond = null
		, private readonly ?float $scheduledRate = null
	){
		foreach([[$brightness,200.],[$twinkle,300.],[$perMinute,self::MAX_PER_MINUTE]] as [$value,$limit])
		if(!is_finite($value) || $value < 0. || $value > $limit)
		throw new \InvalidArgumentException('Star field control outside its range.');

		if(($scheduledSecond === null) !== ($scheduledRate === null) || $scheduledSecond < 0
			|| ($scheduledRate !== null && (!is_finite($scheduledRate) || $scheduledRate < 0.
				|| $scheduledRate > self::MAX_PER_MINUTE
			))
		)
		throw new \InvalidArgumentException('Invalid shooting-star schedule.');
	}

	/**
	 * Apply a live edit. Keep the current second's decision even when the rate changes every simulation tick.
	 *
	 * @param float $brightness Star brightness in percent.
	 * @param float $twinkle Amplitude of the stars' brightness variation.
	 * @param float $perMinute Mean number of meteors per minute.
	 * @param float $time Scene time in seconds.
	 * @return self Starfield with the new controls and the current second's scheduling decision.
	 */
	public function withControls(float $brightness, float $twinkle, float $perMinute, float $time): self
	{
		$second = (int)floor($time);
		$rate = $this->rateAt($second);

		if($rate === $perMinute || $time <= 0.) return new self($brightness, $twinkle, $perMinute);

		return new self($brightness, $twinkle, $perMinute, $second, $rate);
	}

	/**
	 * Choose the rate that was in effect when this second began.
	 *
	 * @param int $second Simulation second in which the meteor may start.
	 * @return float Meteor rate used when scheduling the given second.
	 */
	private function rateAt(int $second): float
	{
		return $this->scheduledSecond === $second ? $this->scheduledRate : $this->perMinute;
	}

	/**
	 * Save the admission decision only while it can still affect the current streak.
	 *
	 * @param float $time Scene time in seconds.
	 * @return array Serializable controls and any pending meteor admission decision.
	 */
	public function snapshot(float $time): array
	{
		$state = [$this->brightness, $this->twinkle, $this->perMinute];

		if($this->scheduledSecond === (int)floor($time))
		array_push($state, $this->scheduledSecond, $this->scheduledRate);

		return $state;
	}

	/**
	 * Fade stars in as the sun descends through twilight.
	 *
	 * @param float $sunY Vertical component of the solar direction.
	 * @return float Normalized star visibility at the given solar elevation.
	 */
	public function visibility(float $sunY): float
	{
		if($this->brightness <= 0.) return 0.;

		// At 100% retain the usual sunset to −10° fade. Double brightness starts the fade at +6°.
		$start = ($this->brightness * .01 - 1.) * .10452846;
		$t = min(1., max(0., ($start - $sunY) / .17364818));

		return $t * $t * (3. - 2. * $t);
	}

	/**
	 * The first lane's meteor: at most one in each time slot, with a stable offset, duration and path for that slot.
	 * At 60 a minute or fewer it is the only one flying.
	 *
	 * @param float $time Simulation time in seconds.
	 * @return ?array Active meteor ID and progress data, or null between streaks.
	 */
	public function meteor(float $time): ?array { return $this->flight(0, $time); }

	/**
	 * Every meteor in flight. The first 60 a minute fly in the first lane, the next 60 in the second, and so on, so
	 * raising the rate past a lane's 60 adds flights without moving the ones already scheduled.
	 *
	 * @param float $time Simulation time in seconds.
	 * @return list<array{int, float}> Each active meteor's ID and progress, at most one per lane.
	 */
	public function meteors(float $time): array
	{
		$flying = [];

		for($lane = 0; $lane < self::LANES; $lane++)
		{
			$flight = $this->flight($lane, $time);

			if($flight !== null) $flying[] = $flight;
		}

		return $flying;
	}

	/**
	 * One lane's meteor at this moment.
	 *
	 * @param int $lane Lane number from zero. Each lane takes the next 60 a minute of the rate.
	 * @param float $time Simulation time in seconds.
	 * @return ?array Active meteor ID and progress data, or null between streaks.
	 */
	private function flight(int $lane, float $time): ?array
	{
		$slot = (int)floor($time);
		$rate = min(60., $this->rateAt($slot) - 60. * $lane);

		if($rate <= 0. || $time < 0.) return null;

		// Each second has a fixed path and birth time. Permute the 60 candidate ranks once per minute.
		// A whole-number rate admits exactly that many. The fractional part admits one additional candidate
		// with that probability. Changing the threshold never moves an existing flight along the timeline.
		// Later lanes mix their number into both draws, so each has its own minute and its own paths.
		$minute = intdiv($slot, 60);
		$rank = (23 * ($slot % 60) + (crc32($lane ? pack('VV', $minute, $lane) : pack('V', $minute)) & 65535)) % 60;
		$hash = crc32($lane ? pack('VV', $slot, $lane) : pack('V', $slot));

		if($rank + (($hash >> 8) & 65535) / 65536. >= $rate) return null;

		$duration = .48 + .38 * (($hash >> 16) & 65535) / 65535.;
		$offset = (1. - $duration) * ($hash & 65535) / 65535.;
		$age = ($time - $slot) - $offset;

		// The ID picks the path in the shader. 16777619 keeps the lanes' IDs apart for any session's length.
		return $age >= 0. && $age < $duration ? [($slot + 16777619 * $lane) & 0x7fffffff, $age / $duration] : null;
	}
}
