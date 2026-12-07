<?php
declare(strict_types=1);
namespace TerrainPhonics;

/**
 * A fireworks show worked out from the clock, as lightning is.
 *
 * Shells leave one launch site at a steady rate, each a little early or late. A digest of a shell's number says how
 * long it climbs, how high it bursts, what kind of burst it is and its colors. Nothing is remembered, so a replay or
 * a second viewer sees the same show.
 */
final class Fireworks
{
	/** Seconds between the first and last launch in a short, one-shot display. */
	public const FINALE = 5.6;
	public const FINALE_LIFE = self::FINALE + self::CLIMB + self::BURN;

	/** Journey displays schedule five launches a second for 24 seconds. Only live shells need positions. */
	public const JOURNEY_COUNT = 120;
	public const JOURNEY_LIFE = 24. + self::CLIMB + self::BURN;

	/**
	 * Derive a reproducible seed for an individual shell.
	 *
	 * @param int $seed Deterministic seed for this fireworks display.
	 * @param int $index Zero-based index.
	 * @return int Reproducible 24-bit seed for the indexed shell.
	 */
	public static function journeySeed(int $seed, int $index): int
	{
		return crc32(pack('V2', $seed, $index)) & 0xFFFFFF;
	}

	/**
	 * Each second has a tighter or looser volley, with a variable pause between salvos.
	 *
	 * @param int $seed Deterministic seed for this fireworks display.
	 * @param int $index Zero-based index.
	 * @return float Seconds between the start of the display and this shell's launch.
	 */
	public static function journeyDelay(int $seed, int $index): float
	{
		$group = intdiv($index, 5);
		$slot = $index % 5;
		$pattern = crc32(pack('V2', $seed ^ 0x5A17, $group));
		$span = .26 + .62 * ($pattern & 1023) / 1023.;
		$start = $group === 0 ? 0. : (.96 - $span) * (($pattern >> 10) & 1023) / 1023.;
		$phase = $slot / 4.;

		if($slot > 0 && $slot < 4) $phase += .16 * ((self::journeySeed($seed, $index) & 1023) / 1023. - .5);

		return $group + $start + $span * $phase;
	}

	/**
	 * Horizontal displacement at burst height. Mix nearly vertical comets with visibly inclined ones.
	 *
	 * @param int $seed Deterministic seed for this fireworks display.
	 * @param float $height Height reached by the shell in meters.
	 * @return array Horizontal displacement in X and Z at the burst.
	 */
	public static function journeyDrift(int $seed, float $height): array
	{
		$slant = ($seed & 7) < 3 ? .3 + .38 * (($seed >> 3) & 255) / 255. : .025;
		$distance = min(180., $height * $slant);
		$angle = 2. * M_PI * (($seed >> 11) & 8191) / 8192.;

		return [$distance * cos($angle),$distance * sin($angle)];
	}

	/**
	 * Finite, clock-driven shells from a single event. Their tails expire independently.
	 *
	 * @param float $start Launch time of the first shell in seconds.
	 * @param float $time Scene time in seconds.
	 * @param int $seed Deterministic seed for this fireworks display.
	 * @return array Active shell seeds and ages in seconds.
	 */
	public static function finale(float $start, float $time, int $seed): array
	{
		$shells = [];

		foreach([0., .65, 1.45, 2.5, 3.65, 4.7, 5.15, self::FINALE] as $i => $delay)
		{
			$age = $time - $start - $delay;

			if($age >= 0. && $age < self::CLIMB + self::BURN)
			$shells[] = [crc32(pack('VC', $seed, $i)) & 0xFFFFFF, $age];
		}

		return $shells;
	}

	/** Kinds of burst: a round ball, a ball with tails, a drooping willow, a flat ring, a palm and a crackling ball. */
	public const PEONY = 0, CHRYSANTHEMUM = 1, WILLOW = 2, RING = 3, PALM = 4, CRACKLE = 5;
	/** Longest a shell climbs and longest its stars burn, in seconds. A shell is gone after their sum. */
	public const CLIMB = 2.4, BURN = 3.6;
	/** Shells drawn at once. */
	public const SHOWN = 12;
	/** Star colors as they display, each from 0 to 1. */
	private const COLORS = [
		[1., .22, .16]
		, [.25, 1., .35]
		, [.3, .5, 1.]
		, [1., .78, .3]
		, [.92, .95, 1.]
		, [.8, .35, 1.]
		, [1., .5, .12], [.3, .95, 1.], [1., .35, .65]
	];
	/** The gold of a willow's long tails. */
	private const GOLD = [1., .72, .28];

	/**
	 * List the shells in the air at one moment.
	 *
	 * @param Weather $weather Weather whose fireworks rate and fired shell decide the show.
	 * @param float $time Simulation time in seconds.
	 * @return array Shells as a seed and the seconds since each was launched, oldest first, at most SHOWN of them.
	 */
	public static function flying(Weather $weather, float $time): array
	{
		$rate = $weather->controls()['fireworks'];
		$life = self::CLIMB + self::BURN;
		$shells = [];

		if($rate > 0)
		{
			$between = 60. / $rate;

			for($n = (int)floor(($time - $life) / $between) - 1; $n <= (int)floor($time / $between); $n++)
			{
				// Each shell leaves up to three quarters of a gap after its turn, so the show has no beat.
				[, $late, $low, $high] = unpack('v3', md5(pack('l', $n) . 'shell', true));
				$age = $time - ($n + .75 * $late / 65536.) * $between;

				if($age >= 0. && $age < $life) $shells[] = [$low | ($high & 0xFF) << 16, $age];
			}
		}

		$fired = $weather->fired();

		if($fired && $time >= $fired[0] && $time - $fired[0] < $life) $shells[] = [$fired[1], $time - $fired[0]];

		array_multisort(array_column($shells, 1), SORT_DESC, $shells);

		return array_slice($shells, -self::SHOWN);
	}

	/**
	 * Describe one shell from its seed.
	 *
	 * @param int $seed The shell's seed from flying().
	 * @return array The shell's `climb` in seconds, its `height` as a share of the show's burst height, how far from
	 * the site it leaves as `aside` in meters along X and Z, its `kind`, its two `colors`, and how long its stars
	 * `burn` in seconds.
	 */
	public static function shell(int $seed): array
	{
		[, $a, $b, $c, $d, $e, $f] = unpack('v6', md5(pack('l', $seed) . 'look', true));
		// Three shells in ten are plain round balls, and the other kinds share the rest.
		$kind = [0, 0, 0, 1, 1, 2, 2, 3, 4, 5][$a % 10];
		$first = self::COLORS[$b % count(self::COLORS)];
		$second = self::COLORS[($b >> 8) % count(self::COLORS)];

		if($kind === self::WILLOW) $first = $second = self::GOLD;

		return [
			'climb' => 1.7 + .7 * $c / 65536.
			, 'height' => .8 + .4 * $d / 65536.
			, 'aside' => [60. * ($e / 65536. - .5), 60. * ($f / 65536. - .5)]
			, 'kind' => $kind
			, 'colors' => [$first, $second]
			, 'burn' => $kind === self::WILLOW ? self::BURN : 2.2 + .8 * ($a >> 8) / 256.
		];
	}

	/**
	 * Tell how brightly a burst lights what is around it, a given time after it bursts.
	 *
	 * @param float $since Seconds since the shell burst. Before the burst it sheds no light.
	 * @return float From 1 at the burst down to nothing about two seconds later.
	 */
	public static function light(float $since): float
	{
		return $since < 0. ? 0. : exp(-$since / .45) * max(0., 1. - $since / 2.);
	}
}
