<?php
declare(strict_types=1);
namespace TerrainSandbox;

/** Time a drive at the same gantries the player sees, across forks and landscape handoffs. */
final class JourneyClock
{
	public const BRAKE_SECONDS = 2., HOLD_SECONDS = 4.;
	public array $passed = [];
	public ?array $split = null;
	public function __construct(public ?float $start = null) {}

	public function holdingControls(float $now): bool
	{
		return $this->remaining($now,self::HOLD_SECONDS) > 0.;
	}

	public function brakingTime(float $now): float
	{
		return $this->remaining($now,self::BRAKE_SECONDS);
	}

	private function remaining(float $now, float $duration): float
	{
		return ($this->split['label'] ?? null) === 'Journey finish'
			? max(0., $this->split['at'] + $duration - $now) : 0.;
	}

	public function advance(array $gates, array $stages, array $from, array $to, float $now, float $dt): ?array
	{
		if(($this->split['label'] ?? null) === 'Journey finish') return null;
		foreach($gates as $gate) {
			[$x,,$z] = $gate['position'];
			[$hx,$hz] = $gate['heading'];
			$dx = $to['x']-$x; $dz = $to['z']-$z;
			$a = ($from['x']-$x)*$hx + ($from['z']-$z)*$hz;
			$b = $dx*$hx + $dz*$hz;
			if($a >= 0. || $b < 0.) continue;
			$t = -$a/($b-$a);
			$across = ($from['x']-$x + $t*($to['x']-$from['x']))*$hz
				- ($from['z']-$z + $t*($to['z']-$from['z']))*$hx;
			if(abs($across) > .5*$gate['width']) continue;
			$kind = $gate['kind'];
			$square = $gate['square'] ?? 0;
			$key = ($stages[$square] ?? $square).'/'.($gate['fraction'] ?? $kind);
			if(isset($this->passed[$key])) continue;
			$at = $now + $t*$dt;
			if($kind === 'start') {
				if($this->start === null) {
					$this->start = $at;
					$this->passed = [$key => true];
					$this->split = null;
				}
				continue;
			}
			$this->passed[$key] = true;
			$this->split = ['label'=>$kind === 'finish' ? 'Journey finish' : 'Journey split',
				'at'=>$at,'seconds'=>$this->start === null ? null : $at-$this->start];
			if($kind === 'finish') return $gate;
		}
		return null;
	}
}
