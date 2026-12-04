<?php
declare(strict_types=1);
namespace TerrainSandbox;

/** Authored lap conditions, with one continuous transition for the vehicle the player is racing. */
final class CircuitClimate
{
	public const FADE_SECONDS = 2.;
	private array $laps = [];
	private ?array $ambient = null, $shown = null, $from = null, $target = null;
	private float $since = 0.;

	public function plan(): array { return $this->laps; }
	public function ambient(): ?array { return $this->ambient; }
	public function hasFirst(int $lap): bool { return isset($this->laps[$lap]['first']); }

	public static function read(mixed $plan, ?self $previous = null, array $fallback = []): ?self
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
		if($previous && $previous->laps === $laps) return $previous;
		$next = $previous ? clone $previous : new self;
		$next->laps = $laps;
		return $next;
	}

	/** Only shared laps and their regular conditions belong to a live or ghost challenge. */
	public function shared(int $laps): array
	{
		$rows = [];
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
	public function sample(int $lap, bool $first, float $time, callable $conditions): ?array
	{
		$row = $this->laps[$lap] ?? null;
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
