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

	/**
	 * Builds with the gyro tumble model and the same race physics. A change that left the physics alone still
	 * changed each one's fingerprint: delivery-only recovery, a name for the unchanged rest threshold, and last
	 * the fingerprint itself, which took in gravity (moved into Car), CanyonBeds, the gate shapes and a revision.
	 * tests/races holds races recorded by 6fd67dd5 that every later build must replay exactly.
	 */
	private const GYRO_BUILDS = [
		self::WITH_TUMBLE_GYRO,
		'6fd67dd5e90fb60bc722c9a4900cb66422cdb3b903b1937fb482c9080b861f5e',
		'5231d905ef579c13ca220ab536a5732db61f0ef16c80bd4671b2cd4ba9784493',
		'f92cd9c3000adb890c671c46e01856ead932eb23654e010c0298088d8e3df1b4',
		'ab1938a4eeed8e65f7d8d9e10e0934e82491c34f5dbbf694b07b0f749d6fc635',
		'ebca486c176d8ad3d741bcbe1517b32dc2945087afd842838a12bd850a02aff7',
		// Grid lanes for two drivers. A run with no lane starts where every earlier run did.
		'72e760b1ee6eb2af15eac65fdf901461d8adb6cffdaddbaf237765bc589166a0',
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
	private bool $retired = false;

	private ?array $parkedRun = null;

	/**
	 * @param Session $game The player's sandbox.
	 * @param \Closure $reply Answers a page command: its ID and a JSON reply.
	 * @param \Closure $frame Reports the local drive to the page as JSON.
	 * @param string|null $circuits The directory of packaged circuits, which a table may name instead of sending one.
	 */
	public function __construct(private Session $game, private \Closure $reply, private \Closure $frame, private ?string $circuits = null)
	{
		$this->chart = new RaceChart($reply);
	}

	/** The lobby's circuit maps, which the game draws between its frames. */
	public readonly RaceChart $chart;

	/** Set when leaving a race puts the sandbox back. */
	private bool $left = false;

	/** Whether a race was left and the sandbox put back since this was last asked. */
	public function takeLeft(): bool
	{
		[$left, $this->left] = [$this->left, false];

		return $left;
	}

	/** The builds this one can race against and replay, itself first. */
	public static function accepted(): array
	{
		$current = CircuitTrial::simulator();
		return in_array($current,self::GYRO_BUILDS,true) ? array_values(array_unique([$current,...self::GYRO_BUILDS])) : [$current];
	}

	/** A packaged circuit's save. Its ID is its file's name without the extension, as on the front menu. */
	private function packagedFile(mixed $id): string
	{
		if($this->circuits === null || !is_string($id) || preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/',$id) !== 1)
			throw new \InvalidArgumentException('Unknown packaged circuit.');
		foreach(['.json.gz','.json'] as $extension)
			if(is_file($this->circuits.'/'.$id.$extension)) return $this->circuits.'/'.$id.$extension;
		throw new \InvalidArgumentException('This version of the game does not have the circuit '.$id.'.');
	}

	/** What a table needs to offer the packaged circuits: this build, the builds it accepts, and each circuit. */
	private function catalog(): array
	{
		$circuits = [];
		if($this->circuits !== null) foreach(MenuLevels::read(dirname($this->circuits))['circuits'] as $level)
			$circuits[] = ['id'=>$level['id'],'name'=>ucwords(strtolower($level['name']))];
		return ['simulator'=>CircuitTrial::simulator(),'accepts'=>self::accepted(),'circuits'=>$circuits];
	}

	/**
	 * Identify a packaged circuit as raced: the digest of its save and the laps, without building the race.
	 * @param mixed $laps Laps to race, or null or 0 for the laps the circuit was saved with.
	 */
	private function packagedIdentity(mixed $id, mixed $laps): array
	{
		$file = $this->packagedFile($id);
		if($laps === null || $laps === 0) $laps = MenuLevels::document($file)['course']['gates'][0]['laps'] ?? null;
		return ['source'=>hash_file('sha256',$file),'laps'=>CircuitTrial::laps($laps)];
	}

	/** Build the race on a packaged circuit, as raceSpec does for the circuit the player has open. */
	private function packagedSpec(mixed $id, mixed $laps): array
	{
		$file = $this->packagedFile($id);
		$identity = $this->packagedIdentity($id,$laps);
		$session = new Session;
		try {
			$session->load(json_encode(MenuLevels::document($file),JSON_THROW_ON_ERROR));
			return ['spec'=>$session->raceSpec($identity['laps'])] + $identity;
		} finally { $session->close(); }
	}

	/** End the local drive without a finish, as when the other driver's finish started a countdown that ran out. */
	private function retire(mixed $reason): bool
	{
		$trial = $this->game->trial;
		if($trial === null) throw new \RuntimeException('Prepare the starting grid first.');
		if($trial->race->state === 'finished' || $trial->dnf !== null) return false;
		$trial->dnf = is_string($reason) && $reason !== '' ? substr($reason,0,80) : 'Did not finish.';
		$this->retired = true;
		return true;
	}

	/** Drop the replay being checked and any waiting behind it. The lobby stays as it is. */
	private function cancel(): bool
	{
		if($this->verification !== null) {
			$this->error($this->request,new \RuntimeException('Verification cancelled.'));
			$this->verification = null;
		}
		foreach($this->jobs as [$id]) $this->error($id,new \RuntimeException('Verification cancelled.'));
		$this->jobs = [];
		return true;
	}

	public function update(?array $command): void
	{
		if($command !== null) {
			$id = $command['id'];
			try {
				$result = match($command['type']) {
					'spec' => $this->game->raceSpec(isset($command['laps']) ? CircuitTrial::laps($command['laps']) : null),
					'catalog' => $this->catalog(),
					'packaged-id' => $this->packagedIdentity($command['circuit'] ?? null,$command['laps'] ?? null),
					'packaged' => $this->packagedSpec($command['circuit'] ?? null,$command['laps'] ?? null),
					'retire' => $this->retire($command['reason'] ?? null),
					'cancel' => $this->cancel(),
					'prepare' => $this->prepare($command['spec'],self::lane($command['lane'] ?? null)),
					'start' => $this->start(),
					'leave' => $this->leave(),
					'verify' => $this->verify($id,$command),
					'preview' => $this->preview($id,$command['spec'],is_array($command['window'] ?? null) ? $command['window'] : []),
					default => throw new \InvalidArgumentException('Unexpected race command.')
				};
				if(!in_array($command['type'],['verify','preview'],true)) ($this->reply)($id,json_encode(['value'=>$result],JSON_THROW_ON_ERROR));
			} catch(\Throwable $e) { $this->error($id,$e); }
		}
		$trial = $this->game->trial;
		if($trial === null || $this->reported || (!$trial->running && !$this->retired)) return;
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
				// A replay shares each frame with the driver's own car. With no car to step it takes most of the frame,
				// which is what keeps the wait between the races of a match short.
				$trial = $this->game->trial;
				$driving = $trial !== null && $trial->running && $trial->dnf === null && $trial->race->state !== 'finished';
				$end = hrtime(true)+($driving ? 2500000 : 8000000);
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

	/** A grid lane named by the page, or null for the middle. */
	private static function lane(mixed $lane): ?string
	{
		if($lane === null) return null;
		if(!is_string($lane) || !isset(CircuitTrial::LANES[$lane])) throw new \InvalidArgumentException('A grid lane is left or right.');
		return $lane;
	}

	/**
	 * Tell the page how the local driver's car looks, when it changes, for the other driver's game to draw it.
	 * @param array $look 'car', and 'paint' and 'tint' when the player chose them; with 'ready' once the player has
	 *        chosen on the screen before a match.
	 * @return void
	 */
	public function reportLook(array $look): void
	{
		if($look === $this->look) return;
		$this->look = $look;
		($this->frame)(json_encode(['look'=>$look],JSON_THROW_ON_ERROR));
	}

	private ?array $look = null;

	private function prepare(array $spec, ?string $lane = null): bool
	{
		if($this->game->demo->recording || $this->game->demo->playhead !== null)
			throw new \RuntimeException('Stop the current demo before joining a race.');
		if($this->parked === null) {
			$this->parkedTime = $this->game->time;
			$this->parkedPause = $this->game->paused;
			$this->parkedRun = $this->game->timedRun;
			$this->parked = $this->game->save(true);
		}
		try { $this->game->driveTrial($spec,$lane); }
		catch(\Throwable $e) { $this->leave(); throw $e; }
		$this->lastFrame = -1;
		$this->reported = $this->retired = false;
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
			// Loading clears the run the front menu was timing. The race the player left is the one they come back to.
			$this->game->timedRun = $this->parkedRun;
			$this->parked = $this->parkedRun = null;
			$this->left = true;
		}
		return true;
	}

	/** Map the land under a race's circuit, in the window the page frames the circuit in, as the minimap colors it. */
	private function preview(int $id,array $spec,array $window): void
	{
		$this->chart->request($id,$spec,$window);
	}

	private function verify(int $id,array $command): void
	{
		$this->jobs[] = [$id,(static function() use ($command): \Generator {
			$session = new Session;
			try {
				// A run that names a grid lane started there. Older runs started in the middle.
				$trial = $session->prepareTrial($command['spec'],self::lane($command['run']['lane'] ?? null));
				return yield from $trial->verify($command['run']);
			} finally { $session->close(); }
		})()];
	}
}
