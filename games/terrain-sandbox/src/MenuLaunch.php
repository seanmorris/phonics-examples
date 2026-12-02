<?php
declare(strict_types=1);
namespace TerrainSandbox;

/**
 * Takes the sandbox from the front menu's choices to a race under way.
 *
 * Each step is an input the Lab or the pause menu could have sent. A track that ships with a save loads it, which
 * brings the surveyed road with it, then puts the cars on the grid or starts the drive. Without a save, or when the
 * save will not load, the launch builds the landscape, finds its default circuit and paves it, or builds a journey's
 * highway. The launch sends one step, waits for the session to finish the work behind it, then sends the next.
 */
final class MenuLaunch
{
	/** Longest any one step may take, in seconds, before the launch gives up. */
	private const PATIENCE = 240.;
	/**
	 * What the loading screen says: LOADING while a stored track loads and its cars are placed, which is over too
	 * soon for steps to be read, and the name of each step when a track has to be built from nothing. The menu's
	 * lettering has capitals and digits only.
	 */
	public string $message = 'LOADING';
	public bool $done = false;
	public ?string $error = null;
	/**
	 * Whether the world must be drawn behind the loading screen. Paving and placing the cars finish only once the
	 * scene has taken up the new land, which it does as it draws. Building the land and surveying need no frames.
	 */
	public bool $world = false;
	private int $step = 0;
	private float $waited = 0.;
	/** The track's save file, until it has been tried. */
	private ?string $save;
	/** Whether the load has been sent and its settings are still to follow. */
	private bool $loaded = false;
	/** Whether the track is being built from nothing, when the loading screen names each step. */
	private bool $building = false;

	/**
	 * @param array $choice For a circuit: event 'circuit', preset, laps and rival as 'easy', 'normal', 'hard' or null
	 *        for none. For a journey: event 'journey', west and destinations. Either may name a gzipped sandbox
	 *        save of the finished track as save.
	 */
	public function __construct(private readonly array $choice)
	{
		$this->save = $choice['save'] ?? null;
	}

	/**
	 * The session refused the last input. A save that will not load is set aside and the track is built from
	 * nothing instead. Anything else ends the launch.
	 */
	public function rejected(string $reason): void
	{
		if($this->loaded && $this->step <= 3)
		{
			$this->loaded = false;
			$this->step = 0;
			$this->world = false;
			$this->waited = 0.;
			$this->building = true;

			return;
		}

		$this->error = 'COULD NOT START THE RACE';
	}

	/** Load the track's save, when it has one that reads. */
	private function load(): ?array
	{
		$file = $this->save;
		$this->save = null;
		$json = $file !== null && is_file($file) ? gzdecode((string)file_get_contents($file)) : false;
		if($json === false) { $this->building = true; return null; }
		$this->loaded = $this->world = true;

		return ['actions' => [['type' => 'load', 'json' => $json]]];
	}

	/**
	 * Move the launch on.
	 * @param Session $session The running sandbox.
	 * @param float $seconds Time since the last call.
	 * @return array|null The next input for the session, or null while a step is still running or the launch is over.
	 */
	public function advance(Session $session, float $seconds): ?array
	{
		if($this->done || $this->error !== null) return null;
		$this->waited += $seconds;
		if($this->waited > self::PATIENCE) return $this->fail('THAT TOOK TOO LONG');
		$packet = $this->choice['event'] === 'journey' ? $this->journey($session) : $this->circuit($session);
		if($packet !== null) $this->waited = 0.;

		return $packet;
	}

	private function fail(string $error): ?array
	{
		$this->error = $error;

		return null;
	}

	/** Send one action and move to the next step. */
	private function send(string|array $action, string $message, array $values = []): array
	{
		$this->step++;
		if($this->building) $this->message = $message;

		return ['actions' => [$action]] + ($values ? ['values' => $values] : []);
	}

	private function circuit(Session $session): ?array
	{
		$rival = $this->choice['rival'] ?? null;

		switch($this->step)
		{
			case 0:
				// Loading and finding a circuit both start from free flight.
				if($session->mode !== 'fly') return ['actions' => ['fly']];
				// A loaded course keeps its own lap count, so the chosen laps and pace follow the load.
				$settings = ['gateLaps' => $this->choice['laps']] + ($rival === null ? [] : ['cpuDifficulty' => $rival]);
				if($this->loaded)
				{
					// A save the session could not read leaves no circuit behind.
					if(($session->status()['circuit']['active'] ?? null) === null) { $this->rejected('The save holds no circuit.'); return null; }
					$this->step = 3;
					return ['values' => $settings];
				}
				if(($packet = $this->load()) !== null) return $packet;
				return $this->send(['type' => 'generate', 'preset' => $this->choice['preset']], 'BUILDING THE LAND', $settings);
			case 1:
				return $this->send('circuit-find', 'SURVEYING THE CIRCUIT');
			case 2:
				if($session->findingCircuit()) return null;
				if(!($session->status()['circuit']['preview'] ?? false)) return $this->fail('NO CIRCUIT FOUND HERE');
				$this->world = true;
				return $this->send('circuit-dry', 'PAVING THE ROAD');
			case 3:
				if(!$session->canRaceCpu()) return null;
				// The CPU race grids both cars. A solo run boards the car, then goes to the start line.
				if($rival !== null) { $this->step++; return $this->send('cpu-race', 'TO THE GRID'); }
				return $this->send('car', 'TO THE START');
			case 4:
				if($session->mode !== 'car' || $session->findingCarSite()) return null;
				return $this->send('race-reset', 'TO THE START');
			default:
				if($session->mode === 'car') $this->done = true;
				return null;
		}
	}

	private function journey(Session $session): ?array
	{
		switch($this->step)
		{
			case 0:
				if($session->mode !== 'fly') return ['actions' => ['fly']];
				if($this->loaded)
				{
					if(!$session->preparingRoad() && !isset($session->landscape->recipe()['join'])) { $this->rejected('The save holds no journey.'); return null; }
					$this->step = 1;
					return null;
				}
				if(($packet = $this->load()) !== null) return $packet;
				$this->world = true;
				return $this->send(['type' => 'journey-build', 'west' => $this->choice['west'], 'destinations' => $this->choice['destinations']],
					'SURVEYING THE HIGHWAY');
			case 1:
				if($session->preparingRoad() || !isset($session->landscape->recipe()['join'])) return null;
				if($session->mode === 'car') { $this->done = true; return null; }
				return $this->send('journey-drive', 'TO THE START');
			default:
				if($session->mode === 'car' && !$session->preparingRoad()) $this->done = true;
				return null;
		}
	}
}
