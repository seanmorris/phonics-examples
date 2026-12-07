<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;

/** Immutable course geometry with per-run guidance and an optional exhibition driver. */
final class OffroadRun
{
	use DriverControls;

	/** Extra room behind a wide gantry lets the driver see both smoke columns at the start. */
	public const START_DISTANCES = [40.,30.,20.,10.,5.,3.];
	public bool $driving = false;
	private array $index = [], $activeSmoke = [], $tails = [];
	private ?int $emitter = null,$leg = null;
	private int $cursor = 0;
	private array $tileByPosition = [];
	private float $centerCol,$centerRow;

	public function occupied(float $x, float $z): bool
	{
		$span = $this->data['layout']['span'];
		$col = (int)floor($x / $span + $this->centerCol + .5);
		$row = (int)floor($z / $span + $this->centerRow + .5);

		return isset($this->tileByPosition["$col,$row"]);
	}

	public readonly bool $rally;
	public readonly Course $course;
	public readonly array $data;

	public function __construct(OffroadRace $planner, array $plan, ?Landscape $groundLand = null, ?GateShapes $shapes = null)
	{
		$this->rally = ($plan['format'] ?? null) === 'phonics-rally';
		$line = $plan['line'] ?? [];
		$indices = $plan['gates'] ?? [];

		if(!is_array($line) || !array_is_list($line) || count($line) < 3 || count($line) > 30000
			|| !is_array($indices) || !array_is_list($indices) || count($indices) < 2 || count(
				$indices
			) > Course::MAX_CHECKPOINTS + ($this->rally ? 2 : 1)
			|| $indices[0] !== 0
		) throw new \InvalidArgumentException('Invalid off-road course.');

		if($this->rally) {
			if($planner->layout['loop'] || !is_array($plan['pins'] ?? null))
				throw new \InvalidArgumentException('A rally needs an open route and its authoring points.');
			(new RallyStage($planner))->points($plan['pins']);
			$road=RallyStage::roadSettings($plan['road'] ?? []);
		}
		$land = ($this->rally ? $groundLand : null) ?? $planner->land;
		$limit = $land->recipe()['worldSize'] / 2 - 4;
		$length = 0.;

		foreach($line as $i => $point)
		{
			if(!is_array($point) || !array_is_list($point) || count($point) !== 2)
			throw new \InvalidArgumentException('Invalid guide point.');

			foreach($point as $n)
			if((!is_int($n) && !is_float($n)) || !is_finite((float)$n) || abs($n) > $limit)
			throw new \InvalidArgumentException('Guide point outside landscape.');

			if($planner->cell(...$point) === null) throw new \InvalidArgumentException('Guide point in an empty tile.');

			if($i) $length += hypot($point[0] - $line[$i - 1][0], $point[1] - $line[$i - 1][1]);
		}

		$loop = $planner->layout['loop'];

		if($loop ? $line[0] !== end($line) : end($indices) !== array_key_last($line))
		throw new \InvalidArgumentException('Invalid off-road finish.');

		$course = new Course($shapes);
		$height = $this->rally ? $course->shapes->roadRaceHeight() : OffroadRace::HEIGHT;
		$prev = -1;

		$ground = static fn(float $x, float $z) => $land->height($x, $z);

		foreach($indices as $i => $n)
		{
			if(!is_int($n) || $n <= $prev || !isset($line[$n]) || ($loop && $n === array_key_last($line)))
			throw new \InvalidArgumentException('Invalid gate order.');

			$prev = $n;
			[$x,$z] = $line[$n];
			$in = $n > 0?$line[$n - 1]:($loop?$line[count($line) - 2]:null);
			$out = $line[$n + 1] ?? null;
			$yaw = $in ? atan2($x - $in[0], $z - $in[1]) : atan2($out[0] - $x, $out[1] - $z);
			$role = $i === 0?'start':(!$loop && $i === array_key_last($indices)?'finish':'checkpoint');

			$row = $course->place(
				$role
				, 'road'
				, $x
				, $ground($x, $z)
				, $z
				, $yaw
				, 1
				, $this->rally ? $road['width'] + 2. : OffroadRace::WIDTH
				, $height
				, $ground
				, $this->rally
			);

			if(!isset($row['gate']) || !empty($row['merged']))
			throw new \InvalidArgumentException('Checkpoint openings overlap. Move them farther apart.');

			$this->index[$row['gate']['id']] = $n;
		}

		$tiles = $planner->layout['tiles'];
		$xs = array_column($tiles, 'col');
		$zs = array_column($tiles, 'row');
		$this->centerCol = (min($xs) + max($xs)) / 2;
		$this->centerRow = (min($zs) + max($zs)) / 2;

		foreach($tiles as $tile) $this->tileByPosition[$tile['col'] . ',' . $tile['row']] = true;

		if(!$this->rally && count(array_unique(array_map(fn($i) => $planner->cell(...$line[$i]), $indices))) !== count($tiles))
		throw new \InvalidArgumentException('Each landscape needs a checkpoint.');

		$this->course = $course;
		$this->data = [
			'format' => $this->rally ? 'phonics-rally' : 'phonics-offroad'
			, 'version' => 1
			, 'layout' => $planner->layout
			, 'line' => $line
			, 'gates' => $indices
			, 'length' => $length
		] + ($this->rally ? ['pins'=>$plan['pins'],'road'=>$road] : []);
	}

	public function reset(): void
	{
		$this->leg = $this->emitter = null;
		$this->cursor = 0;
		$this->activeSmoke = $this->tails = [];
	}

	public function beacons(Race $race, Landscape $land, float $time): array
	{
		if($this->rally) return [];

		$gate = $race->state === 'finished'?null:$race->nextGate($this->course);
		$id = $gate['id'] ?? null;
		$cycle = (int)floor($time * DeliveryRun::PUFFS_PER_SECOND);

		if($id !== $this->emitter)
		{
			foreach($this->activeSmoke as $site) $this->tails[] = [$site,$cycle];
			$this->activeSmoke = [];
			$this->emitter = $id;

			if($gate)
			foreach([-1,1] as $sign)
			{
				$d = $sign * (.5 * $gate['width'] + 2.);
				$x = $gate['x'] + $d * cos($gate['yaw']);
				$z = $gate['z'] - $d * sin($gate['yaw']);
				$this->activeSmoke[] = [
					'kind' => 'smoke'
					, 'color' => DeliveryRun::COLORS['pickup']
					, 'x' => $x
					, 'z' => $z
					, 'y' => $land->height($x, $z)
				];
			}
		}

		$sites = $this->activeSmoke;

		foreach($this->tails as $i => [$s,$when])
		{
			$n = DeliveryRun::PUFF_COUNT - ($cycle - $when);

			if($n > 0) $sites[] = $s + ['puffs' => $n];
			else unset($this->tails[$i]);
		}

		return $sites;
	}

	public function recovery(Car $car, Landscape $land, Race $race, float $water, bool $flooded = false): ?array
	{
		if($this->rally) {
			if($race->state !== 'running')
				return RoadRecovery::nearestPavement($car,$land,$water,$this->course->posts(),$flooded);

			$site = RoadRecovery::site($car,$land,$water,$this->course,$race,null,$flooded);
			if($site !== null && $this->driving) {
				// Resume pursuit at the recovered station, even when the old target is behind the car.
				$this->leg = $race->nextGate($this->course)['id'];
				$end = $this->index[$this->leg];
				$first = $this->index[$race->previousGate($this->course)['id']];
				$nearest = INF;
				for($i = $first; $i <= $end; $i++) {
					[$x,$z] = $this->data['line'][$i];
					$distance = ($site[0]-$x)**2 + ($site[1]-$z)**2;
					if($distance < $nearest) {
						$nearest = $distance;
						$this->cursor = min($i+1,$end);
					}
				}
			}
			return $site;
		}

		$gate = $race->previousGate($this->course) ?? $this->course->start();
		$n = $this->index[$gate['id']];
		$line = $this->data['line'];
		[$x,$z] = $line[$n];
		[$a,$b] = $line[$n + 1] ?? [$x,$z];
		$yaw = $race->state === 'running'?atan2($a - $x, $b - $z):$gate['yaw'];

		foreach(($race->state === 'running'?[4.,1.,8.]:[-16.,-8.,-4.]) as $d)
		{
			$site = $car->checkedSite($land, $water, $x + $d * sin($yaw), $z + $d * cos($yaw), $yaw, $this->course->posts());

			if($site !== null)
			{
				$this->leg = null;

				return $site;
			}
		}

		return null;
	}

	public function controls(array $car, Race $race): ?array
	{
		if(!$this->driving) return null;

		if($race->state === 'finished')
		{
			$this->driving = false;

			return [0.,0.,true,false];
		}

		$gate = $race->nextGate($this->course);
		$id = $gate['id'];
		$line = $this->data['line'];
		$end = $this->index[$id];

		if(!$end && $race->state === 'running') $end = count($line) - 1;

		if($this->leg !== $id)
		{
			$this->leg = $id;
			$prev = $race->previousGate($this->course);
			$this->cursor = $prev ? $this->index[$prev['id']] + 1 : 0;
		}

		$reach = max(8., min(25., abs($car['speed']) * .65));
		$bend = 0.;

		while($this->cursor < $end)
		{
			[$x,$z] = $line[$this->cursor];

			if(hypot($x - $car['x'], $z - $car['z']) > $reach) break;

			$this->cursor++;
		}

		if($this->cursor >= $end)
		{
			// Aim through the gate. If we missed the posts, approach the correct side again.
			$sin = sin($gate['yaw']);
			$cos = cos($gate['yaw']);
			$ahead = ($car['x'] - $gate['x']) * $sin + ($car['z'] - $gate['z']) * $cos;
			$d = $ahead > 2.?-18.:10.;
			$x = $gate['x'] + $d * $sin;
			$z = $gate['z'] + $d * $cos;
		} else
		{
			[$x,$z] = $line[$this->cursor];
			[$a,$b] = $line[$this->cursor + 1];
			$bend = abs(self::angle(atan2($a - $x, $b - $z) - atan2($x - $car['x'], $z - $car['z'])));
		}

		[$steer,,$error] = self::pursuit($car, $x - $car['x'], $z - $car['z']);

		if(abs($error) > .7) $steer = $error > 0?-1.:1.;

		$limit = max(8., 32. / (1. + 1.8 * abs($error) + $bend));

		return [$this->pedal($car['speed'], $limit),$steer,false,false];
	}
}
