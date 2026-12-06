<?php
declare(strict_types=1);
namespace TerrainSandbox;

/**
 * Takes the sandbox from the front menu's choices to a race under way.
 *
 * A level is a sandbox save with its road already surveyed. Each step is an input the Lab or the pause menu could
 * have sent: load the save, apply the chosen laps and pace, then put the cars on the grid or start the drive. The
 * launch sends one step, waits for the session to finish the work behind it, then sends the next.
 */
final class MenuLaunch
{
	/** Longest any one step may take, in seconds, before the launch gives up. */
	private const PATIENCE = 240.;
	/** What the loading screen says. The menu's lettering has capitals and digits only. */
	public string $message = 'LOADING';
	public bool $done = false;
	public ?string $error = null;
	/**
	 * Whether the world must be drawn behind the loading screen. Placing the cars finishes only once the scene has
	 * taken up the loaded land, which it does as it draws.
	 */
	public bool $world = false;
	private int $step = 0;
	private float $waited = 0.;
	/** Whether the load has been sent. */
	private bool $loaded = false;
	private ?array $journeyWindows = null;

	/**
	 * @param array $choice The level's 'save' file, gzipped or plain, and its 'event'. For 'circuit' also the 'laps',
	 *        the 'rival' pace as 'easy', 'normal', 'hard' or null for none, and how many 'rivals' race, one unless
	 *        given. For 'journey' nothing more.
	 */
	public function __construct(private readonly array $choice)
	{
	}

	/** The session refused the last input, which ends the launch. */
	public function rejected(string $reason): void
	{
		$this->error = $this->step === 0 ? 'COULD NOT LOAD THE TRACK' : 'COULD NOT START THE RACE';
	}

	/** Load the level's save. */
	private function load(): ?array
	{
		$file = $this->choice['save'] ?? null;
		$json = is_string($file) && is_file($file) ? (string)file_get_contents($file) : '';

		if(str_starts_with($json, "\x1f\x8b")) $json = (string)gzdecode($json);

		// The session takes any JSON without complaint, so a file that is not a sandbox save is turned away here.
		$document = $json === '' ? null : json_decode($json, true);

		if(!is_array($document) || ($document['schema'] ?? null) !== 'phonics-landscape-sandbox') return $this->fail('COULD NOT LOAD THE TRACK');

		if($this->choice['event'] === 'journey' && isset($document['journeyWindows']))
		{
			if(!is_array($document['journeyWindows'])) return $this->fail('INVALID JOURNEY ROADS');
			$this->journeyWindows = $document['journeyWindows'];
			unset($document['journeyWindows']);
			$json = json_encode($document, JSON_THROW_ON_ERROR);
		}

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
		$packet = match($this->choice['event']) {
			'delivery' => $this->delivery($session),
			'journey' => $this->journey($session),
			default => $this->circuit($session),
		};
		if($packet !== null) $this->waited = 0.;

		return $packet;
	}

	private function fail(string $error): ?array
	{
		$this->error = $error;

		return null;
	}

	private function delivery(Session $session): ?array
	{
		if($this->step === 0) {
			$this->step++;
			$this->world = true;
			$this->message = 'FINDING THE DEPOT';
			return ['actions'=>[['type'=>'generate','preset'=>$this->choice['preset'],'seed'=>'first-light','worldSize'=>32768],
				($this->choice['twoGoals'] ?? false) ? 'delivery-two-goals' : 'delivery-match']];
		}
		if($session->findingCarSite()) return null;
		if(!$session->delivery?->match || $session->mode !== 'car') return $this->fail('COULD NOT PLACE BOTH CARS');
		$this->done = true;
		return null;
	}

	private function circuit(Session $session): ?array
	{
		$rival = $this->choice['rival'] ?? null;

		switch($this->step)
		{
			case 0:
				// A load starts from free flight.
				if($session->mode !== 'fly') return ['actions' => ['fly']];
				if(!$this->loaded) return $this->load();
				if(($session->status()['circuit']['active'] ?? null) === null) return $this->fail('THIS TRACK HAS NO CIRCUIT');
				$this->step = 1;
				// A loaded course keeps its own lap count, so the chosen laps and pace follow the load.
				return ['values' => ['gateLaps' => $this->choice['laps']]
					+ ($rival === null ? [] : ['cpuDifficulty' => $rival, 'cpuRivals' => max(1, (int)($this->choice['rivals'] ?? 1))])];
			case 1:
				if(!$session->canRaceCpu()) return null;
				// The CPU race grids the cars. A solo run boards the car, then goes to the start line.
				$this->step = $rival === null ? 2 : 3;
				return ['actions' => [$rival === null ? 'car' : 'cpu-race']];
			case 2:
				if($session->mode !== 'car' || $session->findingCarSite()) return null;
				$this->step = 3;
				return ['actions' => ['race-reset']];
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
				if(!$this->loaded) return $this->load();
				if(!$session->preparingRoad() && !isset($session->landscape->recipe()['join'])) return $this->fail('THIS ROUTE HAS NO JOURNEY');
				$this->step = 1;
				return null;
			case 1:
				if($session->preparingRoad() || !isset($session->landscape->recipe()['join'])) return null;
				if($this->journeyWindows !== null)
				{
					$highways = $session->journeyHighways();
					if(!$highways) return $this->fail('INVALID JOURNEY ROADS');
					try { $highways->loadPackagedWindows($this->journeyWindows, $session->landscape); }
					catch(\InvalidArgumentException) { return $this->fail('INVALID JOURNEY ROADS'); }
					$this->journeyWindows = null;
				}
				if($session->mode === 'car') { $this->done = true; return null; }
				$this->step = 2;
				return ['actions' => ['journey-drive']];
			default:
				if($session->mode === 'car' && !$session->preparingRoad()) $this->done = true;
				return null;
		}
	}
}
