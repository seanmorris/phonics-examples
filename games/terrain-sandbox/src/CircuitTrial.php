<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;

/** A standing-start race. The interactive driver and the verifier use the very same step. */
final class CircuitTrial
{
	public const RULES = 'terrain-car-circuit-v1';
	public const HZ = 60;
	public const MAX_TICKS = 864000;
	public readonly Car $car;
	public readonly Race $race;
	public int $tick = 0;
	public ?array $lastSplit = null;
	public bool $running = false;
	public ?string $dnf = null;
	private string $inputs = '';

	/**
	 * Raise this when a change outside the fingerprinted files alters how a recorded race replays: for example how
	 * Session::load builds the world, or the PHP runtime. tests/races holds recorded races that show it.
	 */
	private const REVISION = 1;

	/**
	 * Identify this build's race simulation: the rules, the revision above, and the packaged manifests' digests of
	 * every source and data file that decides a race. The PHAR and the native tests read the same manifests.
	 */
	public static function simulator(): string
	{
		static $id = null;
		if($id !== null) return $id;
		$terrain = dirname((new \ReflectionClass(Landscape::class))->getFileName(),2);
		$source = static fn(string ...$classes): array => array_map(static fn(string $class): string => 'src/'.$class.'.php',$classes);
		$packages = [
			// The gate shapes decide each gate's width and where its solid posts stand.
			[dirname(__DIR__), [...$source('CircuitTrial','Race','Car','CarSuspension','CarTumble','CarGearbox','Course','Circuit',
				'CircuitRoad','GateShapes','RoadRecovery','DisplayUnits'),'assets/gates/gates.json']],
			[$terrain, $source('Landscape','Edits','EditIndex','RoadAtlas','RoadFill','TerrainSurface','HeightTile','JoinedTerrain',
				'Noise','Recipe','CanyonBeds','Water','WaterSurface')]
		];
		$hash = hash_init('sha256');
		hash_update($hash,self::RULES.'/'.self::REVISION);
		foreach($packages as [$directory,$files]) {
			$manifest = json_decode(file_get_contents($directory.'/phonics.json'),true,64,JSON_THROW_ON_ERROR);
			foreach($files as $file) {
				$signature = $manifest['integrity'][$file] ?? null;
				if(!is_string($signature)) throw new \RuntimeException('Missing race simulation manifest entry for '.$file);
				hash_update($hash,$file.$signature);
			}
		}
		return $id = hash_final($hash);
	}

	public static function laps(mixed $laps): int
	{
		if(!is_int($laps) || $laps < 1 || $laps > Course::MAX_LAPS)
			throw new \InvalidArgumentException('Choose a finite race of 1 to '.Course::MAX_LAPS.' laps.');
		return $laps;
	}

	public static function document(array $spec): array
	{
		$world = $spec['world'] ?? [];
		$current = self::simulator();
		$published = $spec['simulator'] ?? null;
		$compatible = $published === $current || CircuitOnline::supportsEarlierSimulator($current,$published,$world);
		if(($spec['rules'] ?? null) !== self::RULES || !$compatible) throw new \InvalidArgumentException('Incompatible race rules.');
		$laps = self::laps($spec['laps'] ?? null);
		$gates = $world['course']['gates'] ?? [];
		if(!is_array($gates) || count($gates) < 2 || ($gates[0]['role'] ?? '') !== 'start'
			|| ($gates[0]['laps'] ?? null) !== $laps || array_diff(array_column($gates,'kind'),['road'])
			|| ($laps !== 1 && in_array('finish',array_column($gates,'role'),true))
			|| ($world['circuit']['variant'] ?? 'dry') !== 'dry' || isset($world['journeyNetwork'])
			|| isset($world['offroad']) || isset($world['landscape']['recipe']['grid']))
			throw new \InvalidArgumentException('A dry road course with a start and at least one more gate is required.');
		return $world;
	}

	/**
	 * The lanes two drivers start in, beside the one place a lone driver starts: the factor of the start gate's
	 * across-the-road direction (cos yaw, -sin yaw) that each moves along.
	 */
	public const LANES = ['left' => 1., 'right' => -1.];
	/** Meters from the middle place to each lane's: the CPU grid's spacing, two car widths and more apart. */
	private const LANE_OFFSET = 2.25;

	/**
	 * @param string|null $lane 'left' or 'right' for one of two drivers side by side, or null for the middle, where
	 *        every race recorded before the lanes started.
	 */
	public function __construct(private readonly Landscape $land, private readonly Course $course,
		private readonly float $water, private readonly ?Circuit $circuit = null, bool $tumbleGyro = true,
		public readonly ?string $lane = null)
	{
		self::laps($course->laps());
		if($lane !== null && !isset(self::LANES[$lane])) throw new \InvalidArgumentException('A grid lane is left or right.');
		$gate = $course->start();
		$this->car = new Car($tumbleGyro);
		$this->race = new Race;
		$yaw = $gate['yaw'];
		$positions = $circuit ? [$circuit->approach()] : [];
		$offset = $course->measure($gate)['window']['halfWidth'] * .45;
		$sides = [0.,$offset,-$offset];
		if($lane !== null) {
			// The two lanes stand either side of the middle place, as the CPU racers' grid does.
			$side = self::LANES[$lane] * self::LANE_OFFSET;
			$positions = array_map(static fn(array $at): array => [$at[0] + $side*cos($at[2]), $at[1] - $side*sin($at[2]), $at[2]], $positions);
			$sides = [$side, $side * .6];
		}
		foreach([20.,10.,5.,3.] as $back) foreach($sides as $side)
			$positions[] = [$gate['x'] - $back*sin($yaw) + $side*cos($yaw),
				$gate['z'] - $back*cos($yaw) - $side*sin($yaw),$yaw];
		foreach($positions as [$x,$z,$heading]) {
			if(($x-$gate['x'])*sin($yaw)+($z-$gate['z'])*cos($yaw) >= -1.) continue;
			$site = $this->car->checkedSite($land,$water,$x,$z,$heading,$course->posts());
			if($site === null) continue;
			$this->car->spawn($site,$land,$water);
			return;
		}
		throw new \RuntimeException('There is no dry grid position behind the start.');
	}

	public static function controls(float $throttle,float $steer,bool $brake,bool $boost,bool $recover): string
	{
		return pack('ccC',(int)round(max(-1.,min(1.,$throttle))*127),(int)round(max(-1.,min(1.,$steer))*127),
			(int)$brake | ((int)$boost << 1) | ((int)$recover << 2));
	}

	private function recover(bool $flooded, bool $gateFallback = false): bool
	{
		$site = RoadRecovery::site($this->car,$this->land,$this->water,$this->course,$this->race,$this->circuit,$flooded,$gateFallback);
		if($site === null) return false;
		$this->car->recoverToRoad($site,$this->land,$this->water,$flooded);
		return true;
	}

	public function step(string $input,bool $record = true): void
	{
		if($this->dnf !== null || $this->race->state === 'finished') throw new \RuntimeException('The attempt has ended.');
		if(strlen($input) !== 3) throw new \InvalidArgumentException('Incomplete race input.');
		['throttle'=>$gas,'steer'=>$steer,'flags'=>$flags] = unpack('cthrottle/csteer/Cflags',$input);
		if($gas < -127 || $steer < -127 || $flags > 7) throw new \InvalidArgumentException('Invalid driving input.');
		if($flags & 4 && $this->race->state === 'running') $this->recover(false);
		$before = $this->car->state();
		$dt = 1/self::HZ;
		$drivable = $this->car->step($dt,$gas/127,$steer/127,$this->land,$this->water,(bool)($flags&1),
			$this->course->posts(),(bool)($flags&2),$before['motion'] === 'tumbling' ? $steer/127 : 0.);
		if($drivable && $this->car->tumbleRecoveryDue($dt,$this->land,true,$this->circuit,$this->course)) $this->recover(false,true);
		if(!$drivable && !($this->car->engineFlooded($this->water) && $this->recover(true))) $this->dnf = 'No safe recovery.';
		$after = $this->car->state();
		if($drivable && $before['recoveries'] === $after['recoveries']) {
			$event = $this->race->advance($this->course,[$before['x'],$before['y'],$before['z']],[$after['x'],$after['y'],$after['z']],
				$this->tick / self::HZ,$dt,'car',0);
			if($event !== null) {
				$splits = $this->race->status($this->course,$this->tick/self::HZ)['splits'];
				if($splits) $this->lastSplit = ['index'=>count($splits)-1,'at'=>end($splits)['at']];
			}
		}
		if($record) $this->inputs .= $input;
		$this->tick++;
		if($this->tick >= self::MAX_TICKS && $this->race->state !== 'finished') $this->dnf = 'Race time limit reached.';
	}

	/** Only a finish derived from the fixed-step simulation can produce a competitive tape. */
	public function result(): array
	{
		if($this->race->state !== 'finished' || $this->dnf !== null) throw new \RuntimeException('Finish every lap first.');
		return ['ticks'=>$this->tick,'inputs'=>base64_encode($this->inputs),
			'splits'=>$this->race->status($this->course,$this->tick/self::HZ)['splits']] + ($this->lane === null ? [] : ['lane'=>$this->lane]);
	}

	public function inputsSince(int $tick): string
	{
		return base64_encode(substr($this->inputs, max(0,$tick)*3));
	}

	public function pose(): array
	{
		$p = $this->car->state();
		$pose = [$p['x'],$p['y'],$p['z'],$p['yaw'],$p['pitch'],$p['roll']];
		if($p['roadHold'] > 0.) $pose[] = $p['roadHold'];
		return $pose;
	}

	/** Verified poses are derived locally. Network poses never determine checkpoint crossings or a win. */
	public function verify(array $run): \Generator
	{
		$ticks = $run['ticks'] ?? null;
		$encoded = $run['inputs'] ?? null;
		if(($run['lane'] ?? null) !== $this->lane) throw new \InvalidArgumentException('The recording started in another grid lane.');
		if(!is_int($ticks) || $ticks < 1 || $ticks > self::MAX_TICKS || !is_string($encoded) || strlen($encoded) !== $ticks*4)
			throw new \InvalidArgumentException('Invalid race recording length.');
		$bytes = base64_decode($encoded,true);
		if($bytes === false || strlen($bytes) !== $ticks*3) throw new \InvalidArgumentException('Invalid race recording.');
		$poses = [[0,...$this->pose()]];
		for($i=0;$i<$ticks;$i++) {
			$this->step(substr($bytes,3*$i,3),false);
			if($this->tick % 12 === 0 || $this->tick === $ticks) $poses[] = [$this->tick,...$this->pose()];
			yield intdiv(($i+1)*100,$ticks);
		}
		$result = $this->result();
		return ['ticks'=>$this->tick,'splits'=>$result['splits'],'poses'=>$poses];
	}
}
