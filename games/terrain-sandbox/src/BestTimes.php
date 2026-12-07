<?php
declare(strict_types=1);
namespace TerrainSandbox;

/**
 * The player's best times on the front menu's levels, kept by the page between visits.
 *
 * A circuit's best is kept for each number of laps raced, and a journey's for each destination reached: the end
 * landscape's ID in the journey's network, whatever road led there. Only runs the front menu started count.
 */
final class BestTimes
{
	/** @var array<string,array<int,float>> Seconds by circuit level ID, then by laps. */
	private array $circuits = [];
	/** @var array<string,array<string,float>> Seconds by journey level ID, then by destination. */
	private array $journeys = [];

	/**
	 * Read times the page kept. Anything that is not a time is left out, so a damaged entry costs only itself.
	 * @param string|null $json What save() wrote, or null or an empty string for none.
	 * @return self The times.
	 */
	public static function load(?string $json): self
	{
		$times = new self;
		$data = $json === null || $json === '' ? null : json_decode($json, true);

		if(!is_array($data)) return $times;

		foreach(['circuits', 'journeys'] as $kind)
		{
			foreach(is_array($data[$kind] ?? null) ? $data[$kind] : [] as $level => $entries)
			{
				if(!is_string($level) || $level === '' || !is_array($entries)) continue;

				foreach($entries as $key => $seconds)
				{
					if(!self::seconds($seconds)) continue;

					if($kind === 'circuits' && is_numeric($key) && (int)$key >= 1) $times->circuits[$level][(int)$key] = (float)$seconds;
					elseif($kind === 'journeys' && is_string($key) && $key !== '') $times->journeys[$level][$key] = (float)$seconds;
				}
			}
		}

		return $times;
	}

	/**
	 * Tell whether a value is a time a run could take.
	 * @param mixed $seconds The value.
	 * @return bool True for a finite number of seconds above zero.
	 */
	private static function seconds(mixed $seconds): bool
	{
		return (is_int($seconds) || is_float($seconds)) && is_finite((float)$seconds) && $seconds > 0;
	}

	/**
	 * Write the times for the page to keep.
	 * @return string JSON that load() reads back.
	 */
	public function save(): string
	{
		return json_encode(['circuits' => $this->circuits, 'journeys' => $this->journeys]
			, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT | JSON_PRESERVE_ZERO_FRACTION);
	}

	/**
	 * The best time on a circuit over so many laps.
	 * @param string $level The circuit's level ID.
	 * @param int $laps Laps raced.
	 * @return float|null Seconds, or null when the player has not finished it.
	 */
	public function circuit(string $level, int $laps): ?float
	{
		return $this->circuits[$level][$laps] ?? null;
	}

	/**
	 * The best time from a journey's start to one of its destinations.
	 * @param string $level The journey's level ID.
	 * @param string $destination The end landscape's ID in the journey's network.
	 * @return float|null Seconds, or null when the player has not reached it.
	 */
	public function journey(string $level, string $destination): ?float
	{
		return $this->journeys[$level][$destination] ?? null;
	}

	/**
	 * Keep a finished run's time when it is the best yet.
	 * @param array $run From Session::takeFinishedRuns(): 'kind' 'circuit' with 'level', 'laps' and 'seconds', or
	 *        'journey' with 'level', 'destination' and 'seconds'.
	 * @return bool Whether it is a new best.
	 */
	public function record(array $run): bool
	{
		$seconds = $run['seconds'] ?? null;
		$level = $run['level'] ?? null;

		if(!self::seconds($seconds) || !is_string($level) || $level === '') return false;

		if(($run['kind'] ?? null) === 'circuit' && is_int($run['laps'] ?? null) && $run['laps'] >= 1)
		{
			$best = $this->circuits[$level][$run['laps']] ?? null;
			if($best !== null && $best <= $seconds) return false;
			$this->circuits[$level][$run['laps']] = (float)$seconds;

			return true;
		}

		if(($run['kind'] ?? null) === 'journey' && is_string($run['destination'] ?? null) && $run['destination'] !== '')
		{
			$best = $this->journeys[$level][$run['destination']] ?? null;
			if($best !== null && $best <= $seconds) return false;
			$this->journeys[$level][$run['destination']] = (float)$seconds;

			return true;
		}

		return false;
	}

	/**
	 * Write a time as the menu shows it: minutes, seconds and hundredths, as 4:12.31.
	 * @param float $seconds The time.
	 * @return string The lettering.
	 */
	public static function clock(float $seconds): string
	{
		$hundredths = (int)round($seconds * 100);

		return sprintf('%d:%02d.%02d', intdiv($hundredths, 6000), intdiv($hundredths % 6000, 100), $hundredths % 100);
	}
}
