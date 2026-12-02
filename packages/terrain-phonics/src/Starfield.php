<?php
declare(strict_types=1);
namespace TerrainPhonics;

/** Celestial effects sampled from simulation time so pause, seeking, and camera turns keep the same sky. */
final class Starfield
{
	public const DEFAULTS = ['starBrightness' => 100., 'starTwinkle' => 0., 'shootingStars' => 0.];

	/**
	 * Validate brightness, twinkle strength and meteor frequency.
	 *
	 * @param float $brightness Star brightness as a percentage of the default.
	 * @param float $twinkle Star brightness variation in percent.
	 * @param float $perMinute Mean shooting-star frequency per minute.
	 * @param int|null $scheduledSecond Second whose admission was decided before a rate change.
	 * @param float|null $scheduledRate Rate in force when that second began.
	 */
	public function __construct(
		public readonly float $brightness = 100.
		, public readonly float $twinkle = 0.
		, public readonly float $perMinute = 0.
		, private readonly ?int $scheduledSecond = null
		, private readonly ?float $scheduledRate = null
	){
		foreach([[$brightness,200.],[$twinkle,100.],[$perMinute,60.]] as [$value,$limit])
		if(!is_finite($value) || $value < 0. || $value > $limit)
		throw new \InvalidArgumentException('Star field control outside its range.');
		if(($scheduledSecond === null) !== ($scheduledRate === null) || $scheduledSecond < 0
			|| ($scheduledRate !== null && (!is_finite($scheduledRate) || $scheduledRate < 0. || $scheduledRate > 60.)))
			throw new \InvalidArgumentException('Invalid shooting-star schedule.');
	}

	/** Apply a live edit. Keep the current second's decision even when the rate changes every simulation tick. */
	public function withControls(float $brightness, float $twinkle, float $perMinute, float $time): self
	{
		$second = (int)floor($time);
		$rate = $this->rateAt($second);
		if($rate === $perMinute || $time <= 0.) return new self($brightness, $twinkle, $perMinute);

		return new self($brightness, $twinkle, $perMinute, $second, $rate);
	}

	private function rateAt(int $second): float
	{
		return $this->scheduledSecond === $second ? $this->scheduledRate : $this->perMinute;
	}

	/** Save the admission decision only while it can still affect the current streak. */
	public function snapshot(float $time): array
	{
		$state = [$this->brightness, $this->twinkle, $this->perMinute];
		if($this->scheduledSecond === (int)floor($time)) array_push($state, $this->scheduledSecond, $this->scheduledRate);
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
	 * At most one meteor in each time slot, with a stable offset, duration and path for that slot.
	 *
	 * @param float $time Simulation time in seconds.
	 * @return ?array Active meteor slot and progress data, or null between streaks.
	 */
	public function meteor(float $time): ?array
	{
		$slot = (int)floor($time);
		$rate = $this->rateAt($slot);
		if($rate <= 0. || $time < 0.) return null;

		// Each second has a fixed path and birth time. Permute the 60 candidate ranks once per minute.
		// A whole-number rate admits exactly that many. The fractional part admits one additional candidate
		// with that probability. Changing the threshold never moves an existing flight along the timeline.
		$minute = intdiv($slot, 60);
		$rank = (23 * ($slot % 60) + (crc32(pack('V', $minute)) & 65535)) % 60;
		$hash = crc32(pack('V', $slot));
		if($rank + (($hash >> 8) & 65535) / 65536. >= $rate) return null;

		$duration = .48 + .38 * (($hash >> 16) & 65535) / 65535.;
		$offset = (1. - $duration) * ($hash & 65535) / 65535.;
		$age = ($time - $slot) - $offset;

		return $age >= 0. && $age < $duration ? [$slot & 0x7fffffff, $age / $duration] : null;
	}
}
