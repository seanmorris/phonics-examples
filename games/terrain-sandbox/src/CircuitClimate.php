<?php
declare(strict_types=1);
namespace TerrainSandbox;

/**
 * Authored lap conditions, with one continuous transition for the vehicle the player is racing.
 *
 * A spread schedule is written for a race as long as its last authored lap, and is stretched or squeezed to the race
 * actually run: its first lap always opens the race and its last lap always closes it. Laps in between take conditions
 * from the authored laps either side of their place in the race, blended in proportion.
 */
final class CircuitClimate
{
	public const FADE_SECONDS = 2.;
	private array $laps = [], $stretched = [];
	private bool $spread = false;
	private ?array $ambient = null, $shown = null, $from = null, $target = null;
	private float $since = 0.;

	public function plan(): array { return $this->laps; }
	public function spread(): bool { return $this->spread; }
	public function ambient(): ?array { return $this->ambient; }
	public function hasFirst(int $lap, int $laps = Course::ENDLESS): bool { return isset($this->row($lap,$laps)['first']); }

	/** @param ?bool $spread Null keeps the previous schedule's choice, so an editor that does not know of it keeps it. */
	public static function read(mixed $plan, ?self $previous = null, array $fallback = [], ?bool $spread = null): ?self
	{
		if(!is_array($plan)) throw new \InvalidArgumentException('Expected weather settings keyed by lap number.');
		if(!$plan) return null;
		$laps = [];
		foreach($plan as $lap=>$row) {
			if(!is_int($lap) || $lap < 1 || !is_array($row) || !isset($row['regular']))
				throw new \InvalidArgumentException('Each weather entry needs a positive lap number and regular conditions.');
			$laps[$lap] = ['regular'=>JourneyClimate::conditions($row['regular'],$fallback)];
			if(array_key_exists('first',$row)) $laps[$lap]['first'] = JourneyClimate::conditions($row['first'],$laps[$lap]['regular']);
		}
		ksort($laps,SORT_NUMERIC);
		$spread ??= $previous?->spread ?? false;
		if($previous && $previous->laps === $laps && $previous->spread === $spread) return $previous;
		$next = $previous ? clone $previous : new self;
		$next->laps = $laps;
		$next->spread = $spread;
		$next->stretched = [];
		return $next;
	}

	/**
	 * The conditions set for one lap of a race so many laps long. An endless race, or a schedule that is not spread,
	 * takes laps by their number.
	 */
	public function row(int $lap, int $laps = Course::ENDLESS): ?array
	{
		$last = array_key_last($this->laps);
		if(!$this->spread || $laps === Course::ENDLESS || $last === null) return $this->laps[$lap] ?? null;
		if($lap < 1) return null;
		$key = min($lap,$laps).'/'.$laps;
		if(array_key_exists($key,$this->stretched)) return $this->stretched[$key];
		// Where this lap falls in the authored race: the first lap at 1 and the last at the last authored lap.
		$at = $laps > 1 ? 1 + (min($lap,$laps) - 1) * ($last - 1) / ($laps - 1) : 1.;
		$below = $above = null;
		foreach($this->laps as $number=>$row) {
			if($number <= $at + 1e-9) $below = $number;
			if($number >= $at - 1e-9 && $above === null) $above = $number;
		}
		if($below === null) return $this->stretched[$key] = null;
		$fraction = $above === null || $above === $below ? 0. : ($at - $below) / ($above - $below);
		[$from,$to] = [$this->laps[$below],$this->laps[$above ?? $below]];
		$row = ['regular'=>JourneyClimate::transition($from['regular'],$to['regular'],$fraction)];
		if(isset($from['first']) || isset($to['first']))
			$row['first'] = JourneyClimate::transition($from['first'] ?? $from['regular'],$to['first'] ?? $to['regular'],$fraction);
		return $this->stretched[$key] = $row;
	}

	/** Only shared laps and their regular conditions belong to a live or ghost challenge. */
	public function shared(int $laps): array
	{
		$rows = [];
		if($this->spread) {
			// A challenge is a fixed number of laps, so it carries the schedule as stretched to that race.
			for($lap = 1; $lap <= $laps; $lap++)
				if($row = $this->row($lap,$laps)) $rows[$lap] = ['regular'=>$row['regular']];
			return $rows;
		}
		foreach($this->laps as $lap=>$row)
			if($lap <= $laps) $rows[$lap] = ['regular'=>$row['regular']];
		return $rows;
	}

	/** A branched demo keeps the world’s starting conditions while continuing from the visible sky. */
	public function resume(array $ambient, array $visible): void
	{
		$this->ambient = $ambient;
		$this->shown = $visible;
		$this->from = $this->target = null;
	}

	public function stop(): ?array
	{
		$restore = $this->ambient;
		$this->ambient = $this->shown = $this->from = $this->target = null;
		return $restore;
	}

	/** Sample only while a change is in progress. A lead swap starts at what is currently visible. */
	public function sample(int $lap, bool $first, float $time, callable $conditions, int $laps = Course::ENDLESS): ?array
	{
		$row = $this->row($lap,$laps);
		if(!$row && !$this->ambient) return null;
		$this->ambient ??= $conditions();
		$target = ($first ? ($row['first'] ?? null) : null) ?? $row['regular'] ?? $this->ambient;
		if($target !== $this->target) {
			$this->from = $this->shown ?? $this->ambient;
			$this->target = $target;
			$this->since = $time;
		}
		$elapsed = $time-$this->since;
		if($this->from === null || $this->from === $target || $elapsed >= self::FADE_SECONDS) {
			$value = $target;
			$this->from = null;
		} else {
			$value = JourneyClimate::transition($this->from,$target,max(0.,$elapsed/self::FADE_SECONDS));
		}
		$changed = $value !== $this->shown;
		$this->shown = $value;
		if(!$row && $this->from === null) $this->stop();
		return $changed ? $value : null;
	}
}
