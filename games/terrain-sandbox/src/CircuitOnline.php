<?php
declare(strict_types=1);
namespace TerrainSandbox;

/** Browser commands run on the input boundary; replay verification yields between physics ticks. */
final class CircuitOnline
{
	/** These exact builds replay identical inputs on unversioned courses. A physics update needs its own verification. */
	public const PREVIOUS_GATE_SIMULATORS = [
		'713db238b92dfdea08896e72d1b3947dbeee17ea84445dee46a6968aef41f995' => 'dc59f6012ec355d6eebe32fe0f75daaec42362db9d8cd1d9b5ef52585e0edb67',
	];

	/**
	 * Builds whose race physics match an earlier build's exactly: a change elsewhere in a fingerprinted file altered
	 * the fingerprint. Each entry was checked by replaying the same tape on both builds: same finish tick, splits and
	 * final car state. The earlier build's own compatibility then applies as well.
	 */
	public const SAME_PHYSICS = [
		// Tire marks and dust remember whether each wheel is on pavement until it moves far enough to change.
		'51d5a7739c399e0baad9139f52894730e7afc6345166a4eb759895b92969d26a' => 'a7def766be178e8316de0b6a89a5a3690ec749dcf32ba4be53673a4f1606eabb',
	];

	/** The preceding simulator used the same field and physics for ordinary, unreflected terrain. */
	public const BEFORE_ORIENTATION = [
		'a7def766be178e8316de0b6a89a5a3690ec749dcf32ba4be53673a4f1606eabb' => '713db238b92dfdea08896e72d1b3947dbeee17ea84445dee46a6968aef41f995',
	];

	public const BEFORE_TUMBLE_GYRO = '51d5a7739c399e0baad9139f52894730e7afc6345166a4eb759895b92969d26a';
	private const WITH_TUMBLE_GYRO = '56192ab220ff3498f6ab28421bb80491224d92e913d7031ec80ee2e5728c0436';

	// Delivery-only recovery and naming the unchanged rest threshold changed the source fingerprint.
	private const GYRO_BUILDS = [
		self::WITH_TUMBLE_GYRO,
		'6fd67dd5e90fb60bc722c9a4900cb66422cdb3b903b1937fb482c9080b861f5e',
		'5231d905ef579c13ca220ab536a5732db61f0ef16c80bd4671b2cd4ba9784493',
		'f92cd9c3000adb890c671c46e01856ead932eb23654e010c0298088d8e3df1b4',
	];

	public static function supportsEarlierSimulator(string $current,mixed $published,mixed $world): bool
	{
		if(!is_string($published) || !is_array($world)) return false;
		// These challenges choose the former tumble model for both the driver and the verifier.
		if(in_array($current,self::GYRO_BUILDS,true)) {
			if(in_array($published,self::GYRO_BUILDS,true)) return true;
			$current=self::BEFORE_TUMBLE_GYRO;
		}
		if($published===$current) return true;
		$current=self::SAME_PHYSICS[$current] ?? $current;
		if($published===$current) return true;
		$recipe=$world['landscape']['recipe'] ?? [];
		if(!is_array($recipe) || !is_array($recipe['join']['destinations'] ?? [])) return false;
		foreach([$recipe,...($recipe['join']['destinations'] ?? [])] as $form)
			if(!is_array($form) || !empty($form['flipNorthSouth'])) return false;
		$previous=self::BEFORE_ORIENTATION[$current] ?? $current;
		return $previous===$published || (!isset($world['circuit']['route']['gateLayout'])
			&& (self::PREVIOUS_GATE_SIMULATORS[$previous] ?? null)===$published);
	}

	private ?string $parked = null;
	private ?\Generator $verification = null;
	private ?int $request = null;
	private array $jobs = [];
	private int $progress = -10;
	private int $lastFrame = -1;
	private float $parkedTime = 0.;
	private bool $parkedPause = false;
	private bool $reported = false;

	public function __construct(private Session $game, private \Closure $reply, private \Closure $frame) {}

	public function update(?array $command): void
	{
		if($command !== null) {
			$id = $command['id'];
			try {
				$result = match($command['type']) {
					'spec' => $this->game->raceSpec(isset($command['laps']) ? CircuitTrial::laps($command['laps']) : null),
					'prepare' => $this->prepare($command['spec']),
					'start' => $this->start(),
					'leave' => $this->leave(),
					'verify' => $this->verify($id,$command),
					'preview' => $this->preview($id,$command['spec']),
					default => throw new \InvalidArgumentException('Unexpected race command.')
				};
				if(!in_array($command['type'],['verify','preview'],true)) ($this->reply)($id,json_encode(['value'=>$result],JSON_THROW_ON_ERROR));
			} catch(\Throwable $e) { $this->error($id,$e); }
		}
		$trial = $this->game->trial;
		if($trial === null || !$trial->running || $this->reported) return;
		$end = $trial->dnf !== null || $trial->race->state === 'finished';
		if(!$end && $this->lastFrame >= 0 && $trial->tick-$this->lastFrame < 6) return;
		$from = max(0,$this->lastFrame);
		$this->lastFrame = $trial->tick;
		$data = ['tick'=>$trial->tick,'pose'=>$trial->pose(),'from'=>$from,'data'=>$trial->inputsSince($from),'split'=>$trial->lastSplit,'mapLeg'=>self::mapLeg($trial)];
		if($end) {
			$this->reported = true;
			if($trial->dnf) $data['dnf'] = $trial->dnf;
			else $data['run'] = $trial->result();
		}
		($this->frame)(json_encode($data,JSON_THROW_ON_ERROR));
	}

	/** HUD telemetry only. Higher is ahead: retired, grid, active gates, then a timed finish. */
	public static function mapLeg(CircuitTrial $trial): array
	{
		if($trial->dnf !== null) return [-1,0];
		if($trial->race->state === 'finished') return [2,-$trial->tick];
		if($trial->race->state === 'idle') return [0,0];
		return [1,($trial->lastSplit['index'] ?? -1)+1];
	}

	public function verifying(): bool
	{
		return $this->verification !== null || $this->jobs !== [];
	}

	/** A short, separately scheduled slice also works when drawing the terrain is slow. */
	public function advanceVerification(): void
	{
		if($this->verification === null && $this->jobs) {
			[$this->request,$this->verification] = array_shift($this->jobs);
			$this->progress = -10;
		}
		if($this->verification !== null) {
			try {
				$end = hrtime(true)+2500000;
				while($this->verification->valid() && hrtime(true)<$end) $this->verification->next();
				$percent = $this->verification->current();
				if(is_int($percent) && $percent >= $this->progress+10) {
					$this->progress = $percent;
					($this->reply)($this->request,json_encode(['progress'=>$percent],JSON_THROW_ON_ERROR));
				}
				if(!$this->verification->valid()) {
					($this->reply)($this->request,json_encode(['value'=>$this->verification->getReturn()],JSON_THROW_ON_ERROR));
					$this->verification = null;
				}
			} catch(\Throwable $e) {
				$this->error($this->request,$e);
				$this->verification = null;
			}
		}
	}

	private function error(int $id,\Throwable $error): void
	{
		($this->reply)($id,json_encode(['error'=>$error->getMessage()],JSON_THROW_ON_ERROR));
	}

	private function prepare(array $spec): bool
	{
		if($this->game->demo->recording || $this->game->demo->playhead !== null)
			throw new \RuntimeException('Stop the current demo before joining a race.');
		if($this->parked === null) {
			$this->parkedTime = $this->game->time;
			$this->parkedPause = $this->game->paused;
			$this->parked = $this->game->save(true);
		}
		try { $this->game->driveTrial($spec); }
		catch(\Throwable $e) { $this->leave(); throw $e; }
		$this->lastFrame = -1;
		$this->reported = false;
		return true;
	}

	private function start(): bool
	{
		if($this->game->trial === null) throw new \RuntimeException('Prepare the starting grid first.');
		$this->game->trial->running = true;
		return true;
	}

	private function leave(): bool
	{
		if($this->verification !== null) {
			$this->error($this->request,new \RuntimeException('Verification cancelled.'));
			$this->verification = null;
		}
		foreach($this->jobs as [$id]) $this->error($id,new \RuntimeException('Race preview cancelled.'));
		$this->jobs = [];
		if($this->parked !== null) {
			$this->game->leaveTrial();
			$this->game->time = $this->parkedTime;
			$this->game->load($this->parked);
			$this->game->paused = $this->parkedPause;
			$this->parked = null;
		}
		return true;
	}

	private function preview(int $id,array $spec): void
	{
		$world = CircuitTrial::document($spec);
		$survey = new \TerrainPhonics\LandformPreview($world['landscape']['recipe'],(float)$world['settings']['waterLevel'],32);
		$this->jobs[] = [$id,$survey->survey()];
	}

	private function verify(int $id,array $command): void
	{
		$this->jobs[] = [$id,(static function() use ($command): \Generator {
			$session = new Session;
			try {
				$trial = $session->prepareTrial($command['spec']);
				return yield from $trial->verify($command['run']);
			} finally { $session->close(); }
		})()];
	}
}
