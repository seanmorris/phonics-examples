<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;

/** A closed horizontal racing line, shared by the road gates and floating arches. */
final class Circuit
{
	public const MIN_LENGTH = 120.;
	public const MAX_POINTS = 1024;
	private const MIN_GATE_SPACING = 150 * DisplayUnits::FOOT;
	private const TARGET_GATE_SPACING = 5280 * DisplayUnits::FOOT;
	private const DISTANCE_GATE_LAYOUT = 2;
	private const MIN_WAYPOINT_SPACING = 100 * DisplayUnits::FOOT;
	public readonly float $length;
	private array $vertexStations = [];
	private ?array $stationDistances = null;
	private array $forkStations = [];
	private ?array $waypoints = null;
	private ?array $gatePlan = null;
	/** Distance along the route of each scored gate, by waypoint index, for the current and the older siting. */
	private array $gateSites = [];
	/** Guidance points in travel order for each numbered gate's approach, with zero for the lap line. */
	private array $guideLegs = [];
	/** Only the active waypoint needs a pavement fit as the vehicle moves inside its lane. */
	private ?\WeakMap $waypointRoadFits = null;

	/** @param list<array{float,float}> $points Ordered X/Z points without a duplicate closing point. */
	public function __construct(
		public readonly array $points,
		public readonly float $dryLevel,
		public readonly ?float $floodedLevel,
		public readonly array $junctions = [],
		public readonly ?float $featureArea = null,
		public readonly array $road = [],
		public readonly ?float $heightDifference = null,
		public readonly ?float $startHeight = null,
		private readonly int $gateLayout = self::DISTANCE_GATE_LAYOUT
	)
	{
		$length = 0.0;
		foreach($points as $i => [$x,$z])
		{
			$this->vertexStations[] = $length;
			[$nx,$nz] = $points[($i+1)%count($points)];
			$length += hypot($nx-$x,$nz-$z);
		}
		$this->length = $length;
	}

	/** Distances along the former full gate layout, including its adjustments for corridor forks. */
	private function waypointStations(): array
	{
		if($this->stationDistances !== null) return $this->stationDistances;
		$count = min(Course::MAX_CHECKPOINTS+1, max(8, (int)ceil($this->length/240)));
		$spacing = $this->length/$count;
		$stations = [0.];
		for($i = 1; $i<$count; $i++)
		{
			$station = $i*$spacing;
			$best = $station;
			$gap = .3*$spacing;
			foreach($this->junctions as $junction)
			{
				$after = $junction+30;
				if(abs($after-$station)>=$gap) continue;
				$best = $after;
				$gap = abs($after-$station);
				$this->forkStations[$i] = true;
			}
			$stations[] = $best;
		}
		return $this->stationDistances = $stations;
	}

	/** Original route stations, used as waypoint anchors and to validate historical saves. */
	public function waypoints(): array
	{
		return $this->waypoints ??= $this->stations($this->waypointStations());
	}

	/**
	 * Whether a road gate at this distance along the route would stand both posts off the route's pavement, with
	 * no sharp corner within 24 m either side. Just before or after such a corner the inside post lands on the next
	 * leg of road, and the pavement fit runs along that leg instead of across this one.
	 */
	public function clearSite(float $at): bool
	{
		$headings = [];
		for($offset = -24.; $offset <= 24.; $offset += 8.) {
			$headings[] = $this->stations([fmod($at+$offset+$this->length,$this->length)])[0][2];
		}
		// A turn of more than 30 degrees inside 16 m is tighter than about a 30 m radius.
		foreach($headings as $i => $heading) {
			$turn = ($headings[$i+2] ?? $heading) - $heading;
			if(abs(atan2(sin($turn),cos($turn))) > M_PI/6) return false;
		}
		[[$x,$z,$yaw]] = $this->stations([$at]);
		$reach = CircuitRoad::WIDTH/2 + CircuitRoad::POST_CLEARANCE;
		$count = count($this->points);
		foreach([-1,1] as $side) {
			$px = $x + $side*$reach*cos($yaw);
			$pz = $z - $side*$reach*sin($yaw);
			foreach($this->points as $i => [$ax,$az]) {
				[$bx,$bz] = $this->points[($i+1)%$count];
				$dx = $bx-$ax; $dz = $bz-$az;
				$t = max(0., min(1., (($px-$ax)*$dx+($pz-$az)*$dz)/max(1e-12,$dx*$dx+$dz*$dz)));
				if(hypot($ax+$t*$dx-$px,$az+$t*$dz-$pz) < $reach-.25) return false;
			}
		}
		return true;
	}

	/**
	 * Scored stations by waypoint index. Space them by driving distance around the whole lap, including the
	 * return to start. The older layout used one gate per three waypoint anchors.
	 * @param bool $legacySites True repeats the sites used before November 2026, which ignored the posts.
	 */
	private function gateStations(bool $legacySites = false): array
	{
		if(isset($this->gateSites[$legacySites])) return $this->gateSites[$legacySites];
		if($this->length <= 0.) return [];
		$stations = $this->waypointStations();
		$count = count($stations);
		$minimum = self::MIN_GATE_SPACING;
		$gates = max(1, min((int)round($count/3), (int)floor($this->length/$minimum)));
		// Scoring fewer gates must not pull a fork from farther down the road into a split.
		$forkWindow = .45*($this->length/$gates);
		$byDistance = $this->gateLayout === self::DISTANCE_GATE_LAYOUT;
		if($byDistance) {
			// Keep a start and two checkpoints on short loops when room allows.
			$gates = min($gates,max(3,(int)round($this->length/self::TARGET_GATE_SPACING)));
			$minimum = max($minimum,min(self::TARGET_GATE_SPACING/2,$this->length/4));
		}
		$spacing = $this->length/$gates;
		$sites = [0 => 0.];
		$last = 0.;
		for($i = 1; $i < $gates; $i++) {
			$best = null; $bestGap = INF; $bestFork = false;
			foreach($stations as $index=>$at) {
				$gap = abs($at-$i*$spacing);
				if($gap > $forkWindow || $at-$last < $minimum || $this->length-$at < $minimum) continue;
				$fork = isset($this->forkStations[$index]);
				if(($bestFork && !$fork) || ($fork === $bestFork && $gap >= $bestGap)) continue;
				$best = $index; $bestGap = $gap; $bestFork = $fork;
			}
			if($best === null) continue;
			$at = $stations[$best];
			if(!$legacySites && !$this->clearSite($at)) {
				// Stay between the adjacent waypoints and on the far side of a fork.
				$ways = isset($this->forkStations[$best]) ? [1] : [-1,1];
				for($step = 8.; $step <= 64.; $step += 8.) {
					foreach($ways as $way) {
						$moved = $at+$way*$step;
						if($moved <= $stations[$best-1]+8. || $moved >= ($stations[$best+1] ?? $this->length)-8.) continue;
						if($byDistance && ($moved-$last < $minimum || $this->length-$moved < $minimum)) continue;
						if(!$this->clearSite($moved)) continue;
						$at = $moved;
						break 2;
					}
				}
			}
			$sites[$best] = $at;
			$last = $byDistance ? $at : $stations[$best];
		}
		return $this->gateSites[$legacySites] = $sites;
	}

	/** Waypoint anchors that carry a physical gate. All other anchors still guide the driver. */
	public function gateWaypointIndices(): array
	{
		return array_keys($this->gateStations());
	}

	/** @return list<array{float,float,float}> X, Z and the heading through each scored gate in race order. */
	public function gates(bool $legacySites = false): array
	{
		if($legacySites) return $this->stations(array_values($this->gateStations(true)));
		return $this->gatePlan ??= $this->stations(array_values($this->gateStations()));
	}

	private function guideLeg(int $nextGate): array
	{
		$indices = $this->gateWaypointIndices();
		// Each leg ends where its gate stands, which can be a little off the gate's waypoint.
		$stations = array_replace($this->waypointStations(),$this->gateStations());
		$first = $indices[$nextGate === 0 ? count($indices)-1 : $nextGate-1];
		$end = $nextGate === 0 ? count($stations) : $indices[$nextGate];
		$points = $this->stations($stations);
		$stations[] = $this->length;
		$from = $stations[$first]; $to = $stations[$end];
		$line = [[$from, $points[$first][0], $points[$first][1]]];
		foreach($this->vertexStations as $i=>$at) {
			if($at >= $to) break;
			if($at > $from) $line[] = [$at, ...$this->points[$i]];
		}
		$finish = $points[$indices[$nextGate]];
		$line[] = [$to, $finish[0], $finish[1]];

		// Target 600 ft at one mile and 200 ft at ten miles. One spacing per interval lets even
		// an endurance lap locate its next waypoint without precomputing every opening.
		$miles = $this->length/(5280*DisplayUnits::FOOT);
		$spacing = (600.-400.*max(0.,min(1.,($miles-1.)/9.)))*DisplayUnits::FOOT;
		$spans = [];
		for($i = $first+1; $i <= $end; $i++) {
			$at = $stations[$i];
			$span = $at-$from;
			if($i < $end && min($span,$to-$at) < self::MIN_WAYPOINT_SPACING) continue;
			$pieces = max(1, min((int)round($span/$spacing), (int)floor($span/self::MIN_WAYPOINT_SPACING)));
			$spans[] = [$from, $at, $span/$pieces];
			$from = $at;
		}
		return [$line,$spans];
	}

	/** Next unscored station as [x, z, approach yaw]. A recovery can rejoin ahead of skipped stations. */
	public function waypointAhead(int $nextGate, float $x, float $z): ?array
	{
		[$line,$spans] = $this->guideLegs[$nextGate] ??= $this->guideLeg($nextGate);
		$last = count($line)-1;
		$nearest = INF;
		$segment = 0; $progress = $line[0][0];
		for($i = 0; $i < $last; $i++) {
			[$a,$ax,$az] = $line[$i];
			[$b,$bx,$bz] = $line[$i+1];
			$dx = $bx-$ax; $dz = $bz-$az;
			$length2 = $dx*$dx+$dz*$dz;
			if($length2 < 1e-12) continue;
			$t = max(0., min(1., (($x-$ax)*$dx+($z-$az)*$dz)/$length2));
			$distance2 = ($ax+$t*$dx-$x)**2+($az+$t*$dz-$z)**2;
			if($distance2 >= $nearest) continue;
			$nearest = $distance2;
			$segment = $i;
			$progress = $a+$t*($b-$a);
		}
		// Hand off at the crossing. The tolerance covers roundoff when projecting a station back onto its segment.
		$ahead = $progress+1e-7;
		foreach($spans as [$from,$to,$step]) {
			if($ahead >= $to) continue;
			$at = min($to, $from+(floor(($ahead-$from)/$step)+1)*$step);
			if($at >= $line[$last][0]-1e-8) return null;
			for($i = $segment; $i < $last; $i++) {
				[$a,$ax,$az] = $line[$i];
				[$b,$bx,$bz] = $line[$i+1];
				if($b < $at || $b <= $a) continue;
				$t = ($at-$a)/($b-$a);
				return [$ax+$t*($bx-$ax), $az+$t*($bz-$az), atan2($bx-$ax,$bz-$az)];
			}
			break;
		}
		return null;
	}

	/** Fit the horizontal crossing plane to the local road, shared by scored gates and unmarked waypoints. */
	private function roadSpan(Landscape $land, float $x, float $z, float $yaw, bool $legacyPavementFit = false,
		bool $legacySites = false): array
	{
		$regional = $this->featureArea !== null;
		[$x,$z,$width] = CircuitRoad::gateSpan($land,$x,$z,$yaw,$regional,$pavement,!$legacySites);
		$fitted = $pavement !== null && (!$regional || (!$legacyPavementFit && $pavement !== CircuitRoad::WIDTH));
		return [$x,$z,$width,$fitted];
	}

	/** Return the fitted center and half-width a road checkpoint would have at this waypoint. */
	public function waypointRoadSpan(array $station, Landscape $land, GateShapes $shapes): array
	{
		$this->waypointRoadFits ??= new \WeakMap;
		$key = [$land->revision(),$station,$shapes];
		$last = $this->waypointRoadFits[$land] ?? null;
		if($last !== null && $last[0] === $key) return $last[1];
		[$x,$z,$width,$fitted] = $this->roadSpan($land,...$station);
		$size = $shapes->fit('road',$width,null,$fitted);
		$span = [$x,$z,$size['width']/2];
		$this->waypointRoadFits[$land] = [$key,$span];
		return $span;
	}

	/** Sample X, Z and heading at ordered distances along the centerline. */
	public function stations(array $stations): array
	{
		$result = [];
		$distance = 0.0;
		foreach($this->points as $i => [$x,$z])
		{
			[$nx,$nz] = $this->points[($i+1)%count($this->points)];
			$dx = $nx-$x;
			$dz = $nz-$z;
			$segment = hypot($dx,$dz);
			if($segment === 0.0) continue;
			while(isset($stations[count($result)]) && $stations[count($result)] < $distance+$segment)
			{
				$fraction = ($stations[count($result)]-$distance)/$segment;
				$result[] = [$x+$fraction*$dx,$z+$fraction*$dz,atan2($dx,$dz)];
			}
			$distance += $segment;
		}
		return $result;
	}

	/** Place the circuit's gates in one go; placing() spreads the same work out. */
	public function course(Landscape $landscape, GateShapes $shapes, int $laps, bool $flooded, ?float $legacyWidth = null,
		bool $legacyPavementFit = false, bool $legacyDensity = false, bool $legacySites = false): Course
	{
		$placing = $this->placing($landscape, $shapes, $laps, $flooded, $legacyWidth, $legacyPavementFit, $legacyDensity, $legacySites);
		foreach($placing as $_) {}
		return $placing->getReturn();
	}

	/**
	 * Courses the search placed on its graded copy, keyed by variant and laps, so applying the circuit can take them
	 * rather than place every gate again.
	 */
	public array $placed = [];

	/** Graded preview for the source landscape and revision the survey sampled. */
	private ?\WeakMap $grading = null;

	public function rememberGrading(Landscape $source, Landscape $graded): void
	{
		$this->grading = new \WeakMap;
		$this->grading[$source] = [$source->revision(), $graded->fork()];
	}

	public function takeGrading(Landscape $source): ?Landscape
	{
		$entry = $this->grading[$source] ?? null;
		if($entry === null) return null;
		$this->grading = null;
		return $entry[0] === $source->revision() ? $entry[1] : null;
	}

	/**
	 * Place the circuit's gates one at a time, yielding after each, so a search or a frame can pause between them.
	 * Placing a graded circuit's gates took 0.7 s in one step.
	 * @return \Generator Returns the Course.
	 */
	public function placing(Landscape $landscape, GateShapes $shapes, int $laps, bool $flooded, ?float $legacyWidth = null,
		bool $legacyPavementFit = false, bool $legacyDensity = false, bool $legacySites = false): \Generator
	{
		if($flooded && $this->floodedLevel === null) throw new \RuntimeException('This circuit has no flooded variant.');
		$course = new Course($shapes);
		$ground = $landscape->height(...);
		$kind = $flooded ? 'water' : 'road';
		$regional = $this->featureArea !== null;
		$width = $flooded ? ($regional ? 24. : null) : $legacyWidth;
		$fitPavement = !$flooded && $legacyWidth === null;
		$height = $flooded ? null : 2 * $shapes->kind('road')['size']['default'][1];
		foreach(($legacyDensity ? $this->waypoints() : $this->gates($legacySites)) as $i => [$x,$z,$yaw])
		{
			// Keep the original footing over a stock generated road. An edited section uses its own pavement span.
			$fittedSpan = false;
			if($fitPavement)
				[$x,$z,$width,$fittedSpan] = $this->roadSpan($landscape,$x,$z,$yaw,$legacyPavementFit,$legacySites);
			$opening = $legacyPavementFit && $fittedSpan ? max($width,$shapes->kind('road')['size']['width'][0]) : $width;
			$size = $shapes->fit($kind,$opening,$height,$fittedSpan);
			$role = $i === 0 ? 'start' : 'checkpoint';
			$base = $flooded ? $this->floodedLevel : $ground($x,$z);
			// High ground outside the deck must not lift the banner off a road that cuts into a wall.
			$pavementHalfWidth = $fittedSpan ? $width/2 - CircuitRoad::POST_CLEARANCE : CircuitRoad::WIDTH/2;
			$deck = ($pavementHalfWidth + 1)**2;
			$fit = $flooded ? $ground : static fn(float $px, float $pz): float
				=> ($px-$x)**2 + ($pz-$z)**2 <= $deck ? $ground($px,$pz) : min($ground($px,$pz), $base);
			$placed = $course->place($role, $kind, $x, $base, $z, $yaw, $laps, $size['width'], $size['height'], $fit, $fittedSpan);
			if($placed['refused'] !== null) throw new \RangeException('The circuit needs more room between its gates.');
			yield;
		}
		return $course;
	}

	/**
	 * The same loop of points, starting from a distance along the route instead of from its first point.
	 * @return list<array{float,float}> Points for a circuit whose lap line stands at that distance.
	 */
	public function startingAt(float $at): array
	{
		$count = count($this->points);
		foreach($this->points as $i => [$x,$z]) {
			$next = $this->vertexStations[$i+1] ?? $this->length;
			if($at >= $next) continue;
			[$nx,$nz] = $this->points[($i+1)%$count];
			$fraction = ($at-$this->vertexStations[$i])/max(1e-9,$next-$this->vertexStations[$i]);
			$rest = [...array_slice($this->points,$i+1),...array_slice($this->points,0,$i+1)];
			// Starting on a vertex would list it twice.
			if($fraction < 1e-6) array_pop($rest);
			return [[$x+$fraction*($nx-$x),$z+$fraction*($nz-$z)],...$rest];
		}
		return $this->points;
	}

	/** A boarding point upstream of the start gate. */
	public function approach(): array
	{
		[$x,$z] = $this->points[0];
		[$nx,$nz] = $this->points[1];
		$yaw = atan2($nx-$x,$nz-$z);
		$remaining = 20.;
		for($i=count($this->points)-1;$i>=0;$i--)
		{
			[$px,$pz] = $this->points[$i];
			$length = hypot($px-$x,$pz-$z);
			if($length >= $remaining)
				return [$x+($px-$x)*$remaining/$length,$z+($pz-$z)*$remaining/$length,$yaw];
			$remaining -= $length;
			[$x,$z] = [$px,$pz];
		}
		return [$x,$z,$yaw];
	}

	public function export(): array
	{
		$record = ['points'=>$this->points, 'dryLevel'=>$this->dryLevel, 'floodedLevel'=>$this->floodedLevel];
		if($this->gateLayout === self::DISTANCE_GATE_LAYOUT) $record['gateLayout'] = $this->gateLayout;
		if($this->featureArea !== null)
			$record += ['featureArea'=>$this->featureArea, 'junctions'=>$this->junctions];
		if($this->heightDifference !== null) $record['heightDifference'] = $this->heightDifference;
		if($this->startHeight !== null) $record['startHeight'] = $this->startHeight;
		return $record;
	}

	public static function import(mixed $record, float $half): self
	{
		$invalid = static fn() => new \InvalidArgumentException('Invalid saved circuit.');
		$number = static fn(mixed $value): bool => (is_float($value) || is_int($value)) && is_finite((float)$value);
		if(!is_array($record) || array_diff(array_keys($record),
			['points','dryLevel','floodedLevel','junctions','featureArea','heightDifference','startHeight','gateLayout'])) throw $invalid();
		// Unversioned routes keep their original gates and split order in demos and multiplayer challenges.
		$layout = array_key_exists('gateLayout',$record) ? $record['gateLayout'] : 1;
		if(!in_array($layout,[1,self::DISTANCE_GATE_LAYOUT],true)) throw $invalid();
		$points = $record['points'] ?? [];
		$dry = $record['dryLevel'] ?? null;
		$wet = $record['floodedLevel'] ?? null;
		if(!is_array($points) || !array_is_list($points) || count($points)<3 || count($points)>self::MAX_POINTS
			|| !$number($dry) || abs($dry)>10000 || $wet !== null && (!$number($wet) || $wet<=$dry || $wet>10000)) throw $invalid();
		foreach($points as $point)
			if(!is_array($point) || !array_is_list($point) || count($point)!==2 || !$number($point[0]) || !$number($point[1])
				|| max(abs($point[0]),abs($point[1]))>$half) throw $invalid();
		$area = $record['featureArea'] ?? null;
		$junctions = $record['junctions'] ?? [];
		$relief = $record['heightDifference'] ?? null;
		$startHeight = $record['startHeight'] ?? null;
		if($area !== null && (!$number($area) || $area<=0 || $area>(2*$half)**2)
			|| !is_array($junctions) || !array_is_list($junctions) || count($junctions)>self::MAX_POINTS
			|| $area === null && $junctions || $relief !== null && !$number($relief)
			|| $startHeight !== null && !$number($startHeight)) throw $invalid();
		$circuit = new self($points, (float)$dry, $wet === null ? null : (float)$wet, $junctions, $area, [], $relief,$startHeight,$layout);
		if($circuit->length<self::MIN_LENGTH) throw $invalid();
		foreach($junctions as $junction)
			if(!$number($junction) || $junction<0 || $junction>=$circuit->length) throw $invalid();
		return $circuit;
	}
}
