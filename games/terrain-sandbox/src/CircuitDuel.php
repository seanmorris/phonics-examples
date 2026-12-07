<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;

/**
 * A local standing-start opponent. The race system scores its motion just as it scores the human car.
 *
 * A race may have several. The first is built with its own driver, which plans the racing line. The rest are built
 * from the first and share that plan, each with its own place on the road.
 */
final class CircuitDuel
{
	/** Meters between the rows of a starting grid, and how far each side of the road's middle a car stands. */
	private const ROW = 9., LANE = 2.25;
	public readonly Car $car;
	public readonly Race $race;
	public readonly RacerMotion $motion;
	public readonly CircuitDriver $driver;
	public readonly CarLamps $lamps;
	public float $green;
	private bool $retired = false;
	private array $before = [], $now = [];
	private readonly CircuitStation $line;
	private array $positions = [];
	private bool $parked = false;
	private CarContact $contact;
	private float $nextComparison = 0.;
	private int $place = 1;
	/** The segment this rival was nearest when its place was last compared, or -1 before that. */
	private int $stationHint = -1;
	/** The rivals on one grid share the player's last projection onto their circuit. */
	private array $playerStation = [];

	/**
	 * @param self|null $template A rival already in this race. The new one drives its planned line instead of
	 *        planning the lap again, which is most of the work of setting a rival up.
	 */
	public function __construct(Circuit $circuit, Course $course, Landscape $land, string $difficulty, ?self $template = null)
	{
		$this->car = new Car;
		$this->race = new Race;
		$this->motion = new RacerMotion('car');
		$this->driver = $template ? clone $template->driver : new CircuitDriver($circuit,$course,$land,$difficulty);
		$this->lamps = new CarLamps;
		$this->line = $template->line ?? new CircuitStation($circuit->points);
		if($template) $this->playerStation =& $template->playerStation;
	}

	/** Find two supported lanes on the same row before moving either car. */
	public static function grid(Car $car, Circuit $circuit, Course $course, Landscape $land, float $water, float $aspect): ?array
	{
		$gate = $course->start();
		if($gate === null) return null;
		$yaw = $gate['yaw']; $s = sin($yaw); $c = cos($yaw);
		$size = $course->measure($gate);
		$room = $size['window']['halfWidth'] - Car::BODY_HALF_WIDTH;
		if($room < 1.35) return null;
		$posts = $course->posts();
		// Leave enough room for the chase camera to see the whole banner. Follow the incoming pavement
		// and try closer rows if a bend, water, or the edge of the map prevents a two-car start.
		$back = min($circuit->length * .2, max(32., $size['extent']['halfWidth'] * 2.2 / max(.25,$aspect), $size['extent']['top'] * 3.5));
		$rows = $circuit->stations(array_map(fn($distance) => $circuit->length - $distance,
			[$back, .75*$back, .5*$back, 12., 8., 4.]));
		// An abrupt corner or an offset gantry can leave every upstream tangent facing away from the line.
		foreach([14.,8.,4.,2.] as $backstop) $rows[] = [$gate['x']-$backstop*$s,$gate['z']-$backstop*$c,$yaw];
		foreach($rows as [$x,$z,$heading]) {
			$toX = $gate['x']-$x; $toZ = $gate['z']-$z;
			if($toX*$s + $toZ*$c <= 1. || $toX*sin($heading)+$toZ*cos($heading) < .85*hypot($toX,$toZ)) continue;
			$dx = cos($heading); $dz = -sin($heading);
			foreach([min(2.25,$room),1.35] as $side) {
				$left = $car->checkedSite($land,$water,$x-$side*$dx,$z-$side*$dz,$heading,$posts);
				$right = $car->checkedSite($land,$water,$x+$side*$dx,$z+$side*$dz,$heading,$posts);
				if($left && $right) return [$left,$right];
			}
		}
		return null;
	}

	/**
	 * Find places for more rivals on the grid: two to a row, in rows ahead of the first row as far as the start
	 * line leaves room, then in rows behind it.
	 * @param array $from The site of a car on the first row, from grid().
	 * @param int $count How many places are wanted.
	 * @return list<array> Up to that many sites, nearest the first row first. Fewer where the road gives no dry, clear place.
	 */
	public function rows(Car $car, Landscape $land, float $water, array $from, int $count): array
	{
		$circuit = $this->driver->circuit;
		$posts = $this->driver->course->posts();
		// How far round the lap the first row stands. The lap begins and ends at the start line.
		$base = 0.; $walked = 0.; $best = INF;
		foreach($this->line->segments as [$ax,$az,$dx,$dz,$inverse]) {
			$t = max(0.,min(1.,(($from[0]-$ax)*$dx+($from[1]-$az)*$dz)*$inverse));
			$error = ($ax+$t*$dx-$from[0])**2 + ($az+$t*$dz-$from[1])**2;
			$length = hypot($dx,$dz);
			if($error < $best) { $best = $error; $base = $walked+$t*$length; }
			$walked += $length;
		}
		// A row ahead keeps a car's length and a little more short of the line.
		$room = $circuit->length-$base;
		$ahead = $room < $circuit->length/2 ? max(0,(int)floor(($room-7.)/self::ROW)) : 0;
		$distances = [];
		for($row = 1; count($distances) < 2*$count+4 && $row <= 40; $row++) {
			if($row <= $ahead) { $distances[] = $base+$row*self::ROW; continue; }
			$back = $base-($row-$ahead)*self::ROW;
			$distances[] = $back < 0 ? $back+$circuit->length : $back;
		}
		// stations() takes its distances in rising order.
		$order = $distances; sort($order);
		$found = array_combine(array_map('strval',$order),$circuit->stations($order) + array_fill(0,count($order),null));
		$sites = [];
		foreach($distances as $distance) {
			$station = $found[(string)$distance] ?? null;
			if($station === null) continue;
			[$x,$z,$heading] = $station;
			$dx = cos($heading); $dz = -sin($heading);
			foreach([-self::LANE,self::LANE] as $side) {
				$site = $car->checkedSite($land,$water,$x+$side*$dx,$z+$side*$dz,$heading,$posts);
				if($site) $sites[] = $site;
				if(count($sites) === $count) return $sites;
			}
		}
		return $sites;
	}

	public function stage(array $site, Landscape $land, float $water, float $now): void
	{
		$this->car->spawn($site,$land,$water);
		$this->driver->restart($site[0],$site[1]);
		$this->race->reset();
		$this->motion->take();
		$this->lamps->reset();
		$this->now = $this->before = $this->car->state();
		$this->retired = $this->parked = false;
		$this->contact = new CarContact;
		$this->green = $now + 3.;
		$this->positions = [];
		$this->nextComparison = $now;
		$this->place = 1;
		$this->stationHint = -1;
		$this->playerStation = [];
	}

	public function holding(float $now): bool { return $now + 1e-8 < $this->green; }

	public function drive(float $dt, Landscape $land, float $water, bool $lights): bool
	{
		if($this->retired) return false;
		$this->before = $this->now;
		if($this->parked) return $this->lamps->step($dt,false,false,$lights);
		[$gas,$steer,$brake,$boost] = $this->driver->controls($this->before,$dt,$this->race->state === 'finished');
		$course = $this->driver->course;
		$ok = $this->car->step($dt,$gas,$steer,$land,$water,$brake,$course->posts(),$boost);
		$rescue = $ok && $this->car->tumbleRecoveryDue($dt,$land,$this->race->state !== 'finished',$this->driver->circuit,$course);
		if(!$ok || $rescue) {
			if($this->race->state === 'finished') { $this->parked = true; return true; }
			$site = RoadRecovery::site($this->car,$land,$water,$course,$this->race,$this->driver->circuit,!$ok,$rescue);
			if($site !== null) {
				$this->car->recoverToRoad($site,$land,$water,!$ok);
				$this->driver->restart($site[0],$site[1]);
			} elseif(!$ok) { $this->retired = true; return true; }
		}
		$this->now = $this->car->state();
		$this->motion->publish($this->before,$this->now,!$ok);
		$relocated = $this->before['recoveries'] !== $this->now['recoveries'];
		if($relocated) {
			$this->before = $this->now;
			$this->stationHint = -1;
		}
		$this->parked = $this->race->state === 'finished' && abs($this->now['speed']) < .01 && $this->now['motion'] === 'driving';
		return $this->lamps->step($dt,$this->now['braking'],$this->now['reversing'],$lights) || $relocated || $this->now !== $this->before;
	}

	public function collide(Car $player,array $before,array $after,float $dt,Landscape $land,float $water): bool
	{
		if($this->retired) return false;
		$changed = $this->contact->step($player,$before,$after,$this->car,$this->before,$this->now,
			$dt,$land,$water,$this->driver->course->posts());
		if($this->contact->rubbingFollower($after,$this->now) === 1) $this->driver->giveRoom($this->now,$after);
		if(!$changed) return false;
		$this->parked = false;
		$this->now = $this->car->state();
		$this->motion->publish($this->before,$this->now);
		return true;
	}

	/**
	 * Keep this rival and another apart, as collide() keeps a rival and the player apart.
	 * @param CarContact $pair The contact kept for this pair of rivals from one step to the next.
	 * @return bool Whether either car was moved.
	 */
	public function touch(self $other, CarContact $pair, float $dt, Landscape $land, float $water): bool
	{
		if($this->retired || $other->retired) return false;
		$changed = $pair->step($this->car,$this->before,$this->now,$other->car,$other->before,$other->now,
			$dt,$land,$water,$this->driver->course->posts());
		// After sustained rubbing the car behind lifts and takes another line.
		$follower = $pair->rubbingFollower($this->now,$other->now);
		if($follower === 0) $this->driver->giveRoom($this->now,$other->now);
		elseif($follower === 1) $other->driver->giveRoom($other->now,$this->now);
		if(!$changed) return false;
		foreach([$this,$other] as $rival) {
			$rival->parked = false;
			$rival->now = $rival->car->state();
			$rival->motion->publish($rival->before,$rival->now);
		}
		return true;
	}

	public function pose(float $alpha): array
	{
		return CarChase::rivalPose($this->before,$this->now,$alpha) + ['lamps'=>$this->lamps->view($alpha)];
	}

	/** Completed gates take precedence over distance along the circuit between them. */
	private static function passed(Race $race): array
	{
		$split = $race->lastCrossing('car');
		if(!$split) return [$race->state === 'idle' ? 0 : 1,0];
		return $split['role'] === 'start' ? [$split['lap']+1,0] : [$split['lap'],$split['number']];
	}

	private function playerStation(array $pose): float
	{
		$last = $this->playerStation;
		$continuous = ($last['recoveries'] ?? null) === $pose['recoveries'];
		if($continuous && $last['x'] === $pose['x'] && $last['z'] === $pose['z']) return $last['station'];

		$hint = $continuous ? $last['hint'] : -1;
		$station = $this->line->stationNear($pose,$hint);
		$this->playerStation = ['x'=>$pose['x'],'z'=>$pose['z'],'recoveries'=>$pose['recoveries'],'station'=>$station,'hint'=>$hint];
		return $station;
	}

	/**
	 * Comparable keys for the player and this rival. Distance breaks ties only within the same lap and gate.
	 * Reuse the HUD's five standings samples per second, even when several markers share a map pixel.
	 */
	public function positions(Race $human, Car $car, float $now): array
	{
		if(!$this->positions || $now >= $this->nextComparison) {
			$pose = $car->state();
			$yaw = $this->driver->course->start()['yaw'];
			$this->positions = [
				[1,...self::passed($human),$human->state === 'idle' ? CircuitStation::grid($pose,$yaw) : $this->playerStation($pose)],
				[1,...self::passed($this->race),$this->race->state === 'idle' ? CircuitStation::grid($this->now,$yaw) : $this->line->stationNear($this->now,$this->stationHint)]
			];
			// Quantize a photo tie once so the ordering stays transitive across the entire field.
			foreach([0,1] as $i) $this->positions[$i][3] = round($this->positions[$i][3],6);
			$this->nextComparison = $now + .20;
		}
		// A finish or retirement takes effect on the crossing tick, including between samples.
		[$player,$cpu] = $this->positions;
		if($human->state === 'finished') $player = [2,0,0,-round($human->lastCrossing('car')['at'],8)];
		if($this->retired) $cpu = [0,0,0,0.];
		elseif($this->race->state === 'finished') $cpu = [2,0,0,-round($this->race->lastCrossing('car')['at'],8)];
		return [$player,$cpu];
	}

	public function standing(Race $human, Car $car, float $now): array
	{
		$player = $human->state === 'finished' ? $human->lastCrossing('car')['at']-$this->green : null;
		$cpu = $this->race->state === 'finished' ? $this->race->lastCrossing('car')['at']-$this->green : null;
		$countdown = $this->holding($now) ? (int)ceil($this->green-$now-1e-8) : 0;
		$winner = null;
		if($player !== null || $cpu !== null || $this->retired) {
			$winner = $player !== null && $cpu !== null && abs($player-$cpu)<1e-8 ? 'tie'
				: ($this->retired || ($player ?? INF)<($cpu ?? INF) ? 'player' : 'cpu');
			$this->place = $winner === 'cpu' ? 2 : 1;
		} elseif(!$countdown) {
			[$a,$b] = $this->positions($human,$car,$now);
			$this->place = $a < $b ? 2 : 1;
		}
		return ['difficulty'=>$this->driver->difficulty,'countdown'=>$countdown,'place'=>$this->place,'winner'=>$winner,'playerTime'=>$player,'cpuTime'=>$cpu,'cpuDnf'=>$this->retired];
	}
}
