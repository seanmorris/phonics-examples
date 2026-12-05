<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;
use TerrainPhonics\Recipe;

/** Choose unseen boxes from the depot's connected ground, preferably across a natural obstacle. */
final class PickupSearch
{
	private array $regions = [];
	private array $lastPath = [];
	private ?array $pickupExit = null;
	private ?DriveRegion $lastRegion = null;
	private ?\Closure $floor;
	private float $range;
	private float $plateauRise;
	private const GOLDEN_ANGLE = 2.39996323;
	private const MAX_CORNER_TRIM = 42.;
	private array $recent = [];
	private array $observer = [], $sightLines = [];

	public function __construct(private Landscape $land, public readonly float $water, private array $depot)
	{
		$r = $land->recipe();
		$half = $r['worldSize']/2-6;
		$farthestCorner = hypot($half+abs($depot['x']),$half+abs($depot['z']));
		$this->range = min(DeliveryRun::MAX_LEG,$farthestCorner,max(1.25*DeliveryRun::MIN_LEG,$half*.91));
		$this->floor = self::floorTest($land);
		// Tall, steep-sided valley walls can screen an entire plume and force a drive around the mesa.
		$relief = $r['wallHeight']*$r['heightScale'];
		$this->plateauRise = $this->range >= 2000. && $relief >= 250. && $r['wallWidth'] <= $r['floorWidth']
			? max(125.,.30*$relief) : 0.;
	}

	/** Recheck routes on the new surface while retaining the locations of recent deliveries. */
	public function refitted(Landscape $land, float $water, array $depot): self
	{
		$next = new self($land,$water,$depot);
		$next->recent = $this->recent;
		return $next;
	}

	/** Both ends of a canyon delivery use the same seed-specific valley floor, including its strata and detail. */
	public static function floorTest(Landscape $land): ?\Closure
	{
		$r = $land->recipe();
		$wall = $r['wallHeight']*$r['heightScale'];
		if($wall <= 0) return null;
		$allowance = min(24.,.12*$wall);
		$floor = new Recipe(['wallHeight'=>0.] + $r);
		return static fn(float $x, float $z, float $y): bool => $y <= $floor->height($x,$z)+$allowance;
	}

	/** Only boxes actually published in the world influence the next delivery. */
	public function placed(array $site): void
	{
		$x = $site['x']-$this->depot['x']; $z = $site['z']-$this->depot['z'];
		array_unshift($this->recent,['site'=>$site,'bearing'=>atan2($x,$z),'radius'=>hypot($x,$z)]);
		if(count($this->recent)>3) array_pop($this->recent);
	}

	/** Start in the largest unused arc, then wind around the depot with golden-angle probes. */
	private function searchPhase(float $phase): float
	{
		if(!$this->recent) return $phase;
		$angles = [];
		foreach($this->recent as $p) $angles[] = atan2(sin($p['bearing']-$phase),cos($p['bearing']-$phase));
		sort($angles,SORT_NUMERIC);
		$angles[] = $angles[0]+2*M_PI;
		$largest = 0.; $middle = 0.;
		for($i=1; $i<count($angles); $i++)
		{
			$gap = $angles[$i]-$angles[$i-1];
			if($gap > $largest) { $largest = $gap; $middle = $angles[$i-1]+$gap/2; }
		}
		return $phase+$middle+.15*$largest*sin($phase)-self::GOLDEN_ANGLE;
	}

	/** Full preference needs separation from the last three boxes and a 60-degree turn from the latest. */
	private function spread(array $site): float
	{
		if(!$this->recent) return 1.;
		$x = $site['x']-$this->depot['x']; $z = $site['z']-$this->depot['z'];
		$radius = hypot($x,$z);
		$gap = 1.;
		foreach($this->recent as $p)
		{
			$spacing = min(.30*$this->range,.60*max(24.,$radius,$p['radius']));
			$gap = min($gap,hypot($site['x']-$p['site']['x'],$site['z']-$p['site']['z'])/$spacing);
		}
		$turn = min(1.,2*abs(sin((atan2($x,$z)-$this->recent[0]['bearing'])/2)));
		return $gap*(.5+.5*$turn);
	}

	public function find(array $car, float $phase): \Generator
	{
		if($this->range < DeliveryRun::MIN_LEG) return null;
		if($this->plateauRise > 0.) {
			$site = yield from $this->search($car,$phase,true);
			if($site !== null) return $site;
		}
		// An enclosed branch may have no route around a plateau. Lower terrain can still conceal a full-length delivery.
		return yield from $this->search($car,$phase,false);
	}

	private function search(array $car, float $phase, bool $mesa): \Generator
	{
		if($this->floor !== null && !($this->floor)($this->depot['x'],$this->depot['z'],$this->depot['y'])) return null;
		// Without elevation relief there is nowhere to hide the crate on any grid.
		if($this->region(192.)->isLevel()) return null;
		$observer = [$car['x'],$car['y'],$car['z']];
		if($observer !== $this->observer)
		{
			$this->observer = $observer;
			$this->sightLines = [];
		}
		// Different caps can round to the same terrain lattice. Check the car once per actual grid.
		$access = []; $alternates = [];
		$phase = $this->searchPhase($phase);

		// Try both route resolutions in the chosen sector before accepting a long leg elsewhere.
		// A coarse grid commonly misses the bend into a narrower branch of the canyon.
		$passes = $mesa ? [[true,[1.]], [false,[1.]]]
			: [[true,[1.,.70,.45]], [false,[1.,.72,.45]]];
		foreach($passes as [$sector,$bands])
		{
			$visited = [];
			foreach($mesa && !$sector ? [192.,96.,48.] : [192.,96.] as $cap)
			{
				$region = $this->region($cap);
				$key = spl_object_id($region);
				if(isset($visited[$key])) continue;
				$visited[$key] = true;
				$access[$key] ??= yield from $region->containsPosition($car['x'],$car['z']);
				if(!$access[$key]) continue;
				$site = yield from $this->distantSite($region,$car,$phase,$alternates,$sector,$bands,$mesa);
				if($site !== null) return $site;
				if($mesa && $sector) {
					// The verified route can pass excellent sites between the radial probes.
					$site = yield from $this->choosePoint($region->remainingPoints(),$this->range,$car,$alternates,true,
						$phase+self::GOLDEN_ANGLE);
					if($site !== null) return $site;
				}
			}
		}
		// Walk narrow branches past the one-mile boundary. Keep the fine-grid work bounded
		// to the number of sites its old 384 m disk could visit on open ground.
		$nearby = $mesa ? [] : [[96.,2400.,null],[16.,1920.,1800]];
		foreach($nearby as [$cap,$radius,$limit])
		{
			$region = $this->region($cap);
			$key = spl_object_id($region);
			$access[$key] ??= yield from $region->containsPosition($car['x'],$car['z']);
			if(!$access[$key]) continue;
			$radius = min($radius,$this->range);
			$site = yield from $this->choosePoint($region->nearby($radius),$radius,$car,$alternates,$mesa,limit:$limit);
			if($site !== null) return $site;
		}
		// A thin, winding road can fall between radial probes. Its already verified bends are pickup sites too.
		foreach($this->regions as $region)
		{
			if(!($access[spl_object_id($region)] ?? false)) continue;
			$site = yield from $this->choosePoint($region->remainingPoints(),$this->range,$car,$alternates,$mesa);
			if($site !== null) return $site;
		}
		// A narrow valley may offer only one heading. Take the best separated reachable alternative.
		usort($alternates,static fn($a,$b) => $b[0] <=> $a[0]);
		foreach($alternates as [$score,$site,$region,$id])
			if($id === null || (yield from $region->connect($id))) return $site;
		return null;
	}

	/** Try the placement search's existing paths before exploring new ground for a mid-leg takeover. */
	public function drivingPath(array $car, array $goal, ?\Closure $needsGround=null, ?\Closure $routeFound=null, bool $fromExit=false): \Generator
	{
		$return=yield from $this->knownReturn($car,$goal,$fromExit);
		if($return!==null) {
			$routeFound?->__invoke();
			yield from $return;
			return $return;
		}
		foreach($this->regions as $region) {
			$path=yield from $this->regionalPath($region,$car,$goal,[],true,$needsGround,$routeFound);
			if($path!==null) return $path;
		}
		// A mid-leg takeover can start away from the cached route. Try the ground toward the box first.
		$from=[$car['x'],$car['z'],$this->land->height($car['x'],$car['z'])];
		$dx=$goal['x']-$car['x']; $dz=$goal['z']-$car['z']; $range=hypot($dx,$dz);
		$region=$this->region(96.); $tip=$from; $start=$car;
		$bound=$this->land->recipe()['worldSize']/2-6.;
		$inside=max(abs($car['x']),abs($car['z']),abs($goal['x']),abs($goal['z']))<=$bound;
		if($inside && $range>1. && $dx*sin($car['yaw'])+$dz*cos($car['yaw'])>.65*$range) {
			// Check a car-width corridor a few lengths at a time. A moving car
			// can follow each piece while the next is being probed.
			for($d=36.;$d<=$range+36.;$d+=36.) {
				$t=min(1.,$d/$range);
				$x=$car['x']+$t*$dx; $z=$car['z']+$t*$dz;
				$lead=[$x,$z,$this->land->height($x,$z)];
				if(!(yield from $region->driveEdge($tip,$lead))) break;
				if($tip===$from) yield $from;
				yield $lead;
				$tip=$lead; $start=['x'=>$x,'z'=>$z,'y'=>$lead[2]];
				if($t===1.) {
					$this->lastRegion=$region;
					$routeFound?->__invoke();
					return $this->lastPath=[$from,$lead];
				}
				// A clear distant preview lets us keep extending the verified strip.
				// An obvious wall or bay calls for the graph while this lead is still short.
				if($d===180. && !(yield from $region->coarseEdge($lead,[$goal['x'],$goal['z'],$goal['y']]))) break;
			}
		}
		foreach($tip!==$from ? [$start,$car] : [$car] as $anchor) {
			// If the leading tip cannot be connected, retrace the verified lead to
			// the original anchor. The rounded path must never bridge untested ground.
			$prefix=[];
			if($tip!==$from) {
				$prefix=[$from];
				if($anchor===$car) { $prefix[]=$tip; yield $from; }
			}
			$tried = [];
			foreach([192.,96.,48.,16.] as $cap) {
				$region = $this->region($cap); $key = spl_object_id($region);
				if(isset($tried[$key])) continue;
				$tried[$key] = true;
				$path=yield from $this->regionalPath($region,$anchor,$goal,$prefix,false,$needsGround,$routeFound);
				if($path!==null) return $path;
			}
		}
		return null;
	}

	/** Reverse the surveyed route from the point where the pickup maneuver actually rejoins it. */
	private function knownReturn(array $car, array $goal, bool $fromExit): \Generator
	{
		if(count($this->lastPath)<2) return null;
		$a=[$car['x'],$car['z'],$this->land->height($car['x'],$car['z'])];
		$b=[$goal['x'],$goal['z'],$goal['y']];
		$home=$this->lastPath[0]; $reverse=array_reverse($this->lastPath); $away=$reverse[0];
		if(hypot($away[0]-$a[0],$away[1]-$a[1])>=320. || hypot($home[0]-$b[0],$home[1]-$b[1])>=16.) return null;
		while(isset($reverse[1]) && hypot($reverse[1][0]-$away[0],$reverse[1][1]-$away[1])<.02) array_shift($reverse);
		if(isset($reverse[1])) {
			$dx=$reverse[1][0]-$away[0]; $dz=$reverse[1][1]-$away[1]; $length=hypot($dx,$dz);
			$along=(($a[0]-$away[0])*$dx+($a[1]-$away[1])*$dz)/$length;
			$aside=abs(($a[0]-$away[0])*$dz-($a[1]-$away[1])*$dx)/$length;
			if($along>=0. && $along<=$length+.001 && $aside<.02) $reverse[0]=$a;
			elseif($fromExit) return null; // Already turned directly toward the depot, away from the old route.
		}
		if(!(yield from $this->lastRegion->driveEdge($a,$reverse[0])) || !(yield from $this->lastRegion->driveEdge($home,$b))) return null;
		return [$a,...$reverse,$b];
	}

	/** Keep a complete way home even if the refined outbound line is interrupted by a handover. */
	private function regionalPath(DriveRegion $region, array $start, array $goal, array $prefix,
		bool $knownOnly, ?\Closure $needsGround, ?\Closure $routeFound): \Generator
	{
		$remember=function(array $verified) use ($region,$prefix,$routeFound): void {
			$this->lastRegion=$region;
			$this->lastPath=[...$prefix,...$verified];
			$routeFound?->__invoke();
		};
		$path=yield from $region->drivingPath($start,$goal,$knownOnly,$needsGround,$remember);
		if($path===null) return null;
		return $this->lastPath=[...$prefix,...$path];
	}

	/** Start each straight immediately, reserving just its end until the outgoing direction is known. */
	private function roundedPath(\Generator $route): \Generator
	{
		$a=$b=null;
		foreach($route as $c) {
			if($c===null) { yield; continue; }
			if($b===null) { yield $c; $b=$c; continue; }
			$dx=$c[0]-$b[0]; $dz=$c[1]-$b[1]; $length=hypot($dx,$dz);
			if($length<.02) continue;
			if($a!==null) {
				$arc=yield from $this->cornerArc($a,$b,$c);
				foreach($arc as $point) yield $point;
			}
			// Both neighboring corners can reserve at most 40% of the same straight.
			$reserve=min(self::MAX_CORNER_TRIM,.4*$length)/$length;
			$x=$c[0]-$dx*$reserve; $z=$c[1]-$dz*$reserve;
			yield [$x,$z,$this->land->height($x,$z)];
			$a=$b; $b=$c;
		}
		if($b!==null) yield $b;
		return $route->getReturn();
	}

	/** Round a grid bend only if the inside route passes the same tire-width tests as the original. */
	private function cornerArc(array $a, array $b, array $c): \Generator
	{
		$ix=$b[0]-$a[0]; $iz=$b[1]-$a[1]; $in=hypot($ix,$iz);
		$ox=$c[0]-$b[0]; $oz=$c[1]-$b[1]; $out=hypot($ox,$oz);
		$ix/=$in; $iz/=$in; $ox/=$out; $oz/=$out;
		$turn=atan2($ix*$oz-$iz*$ox,$ix*$ox+$iz*$oz);
		if(abs($turn)<.08 || abs($turn)>2.45) return [$b];
		$tangent=tan(.5*abs($turn)); $cut=min(.4*$in,.4*$out,self::MAX_CORNER_TRIM,40.*$tangent);
		$side=$turn<=>0.; $grid=$this->region(96.);
		// If the open line cuts a bank, try a tighter arc nearer the surveyed vertex.
		for(;$cut>=3.;$cut*=.5) {
			$radius=$cut/$tangent; $pieces=(int)ceil(abs($turn)*$radius/6.);
			$x=$b[0]-$ix*$cut; $z=$b[1]-$iz*$cut;
			$arc=[[$x,$z,$this->land->height($x,$z)]];
			for($j=1;$j<=$pieces;$j++) {
				$angle=$j*$turn/$pieces;
				$along=$side*$radius*sin($angle); $across=$side*$radius*(1.-cos($angle));
				$px=$x+$ix*$along-$iz*$across; $pz=$z+$iz*$along+$ix*$across;
				$point=[$px,$pz,$this->land->height($px,$pz)];
				if(!(yield from $grid->driveEdge($arc[$j-1],$point))) continue 2;
				$arc[]=$point;
				yield;
			}
			$exit=[$b[0]+$ox*$cut,$b[1]+$oz*$cut,atan2($ox,$oz)];
			for($i=0;$i<$pieces;$i++) $arc[$i]['exit']=$exit;
			return $arc;
		}
		return [$b];
	}

	/** The last sampled turn is scoped to its box; terrain refits construct a fresh pickup search. */
	public function exitAt(array $pickup): ?array
	{
		return ($this->pickupExit['box']??null)===$pickup ? $this->pickupExit['points'] : null;
	}

	/** Begin steering at the box. Check both shoulders and a tighter turn before using the narrow-road fallback. */
	private function pickupTurn(array $end, float $dx, float $dz, float $available): \Generator
	{
		$hx=$this->depot['x']-$end[0]; $hz=$this->depot['z']-$end[1];
		$error=atan2($hx*$dz-$hz*$dx,$hx*$dx+$hz*$dz);
		$side=$error>=0. ? 1 : -1;
		$bound=$this->land->recipe()['worldSize']/2-3.;
		$toward=abs($error)<.75*M_PI && (yield from $this->lastRegion->coarseEdge($end,
			[$this->depot['x'],$this->depot['z'],$this->depot['y']]));
		foreach([24.,12.,6.] as $radius) foreach([$side,-$side] as $sign) {
			$direct=$toward && $sign===$side;
			$sweep=$direct ? abs($error) : M_PI;
			$offsets=[]; $forward=0.; $across=0.; $angle=0.;
			while($angle<$sweep) {
				$r=$radius+min(180.,7.5*$radius)*exp(-$angle/.22);
				$next=min($sweep,$angle+min(.16,8./$r));
				$forward+=$r*(sin($next)-sin($angle));
				$across+=$r*(cos($angle)-cos($next));
				$offsets[]=[$forward,$across]; $angle=$next;
			}
			if($direct) {
				// A side-on approach may only need a quarter turn. Keep driving home.
				for($d=8.;$d<=40.;$d+=8.) $offsets[]=[$forward+$d*cos($angle),$across+$d*sin($angle)];
			} else {
				// Finish the U-turn tangent to the verified approach in the reverse direction.
				$settle=$forward+min($available,.95*$across);
				if($settle<1.4*$across) continue;
				$pieces=(int)ceil($settle/6.);
				for($j=1;$j<=$pieces;$j++) {
					$t=$j/$pieces;
					$offsets[]=[$forward-$settle*$t,$across*(1.-$t*$t*(3.-2.*$t))];
				}
			}
			$from=$end; $points=[];
			foreach($offsets as [$along,$aside]) {
				$x=$end[0]+$along*$dx+$sign*$aside*$dz;
				$z=$end[1]+$along*$dz-$sign*$aside*$dx;
				if(max(abs($x),abs($z))>$bound) continue 2;
				$point=[$x,$z,$this->land->height($x,$z)];
				if(!(yield from $this->lastRegion->driveEdge($from,$point))) continue 2;
				$points[]=$point; $from=$point;
				yield;
			}
			return $points;
		}
		return null;
	}

	/** Continue through the scoring site as far as the same tire-width grade and water checks permit. */
	public function drivingLine(array $car, array $goal, ?\Closure $needsGround=null, ?\Closure $routeFound=null,
		array $departure=[]): \Generator
	{
		if($goal['kind']==='pickup') $this->pickupExit=null;
		$fromExit=false;
		if($departure) {
			$from=[$car['x'],$car['z'],$this->land->height($car['x'],$car['z'])];
			// Ordinarily the two surveys meet at an exact turn vertex. Also check the
			// connection if the box was scored before that station had been profiled.
			if(yield from $this->region(96.)->driveEdge($from,$departure[0])) {
				$fromExit=true;
				yield $from;
				yield from $departure;
				$last=array_key_last($departure);
				[$car['x'],$car['z'],$car['y']]=$departure[$last];
				$previous=$departure[$last-1]??$from;
				$car['yaw']=atan2($car['x']-$previous[0],$car['z']-$previous[1]);
			}
		}
		$path=yield from $this->roundedPath($this->drivingPath($car,$goal,$needsGround,$routeFound,$fromExit));
		if(!$path) return false;
		if($goal['kind']==='cutoff') return true;
		$end=$path[array_key_last($path)];
		for($i=count($path)-2;$i>=0;$i--) {
			$dx=$end[0]-$path[$i][0]; $dz=$end[1]-$path[$i][1]; $length=hypot($dx,$dz);
			if($length>1.) break;
		}
		if($i<0) return true;
		$dx/=$length; $dz/=$length;
		if($goal['kind']==='pickup') {
			$turn=yield from $this->pickupTurn($end,$dx,$dz,$length);
			if($turn!==null) {
				$this->pickupExit=['box'=>$goal,'points'=>$turn];
				yield from $turn;
				return true;
			}
		}
		$bound=$this->land->recipe()['worldSize']/2-6.;
		// With no room to turn at the box, brake for a short overrun and back out.
		// The depot still needs room to carry speed toward the next pickup.
		$reach=$goal['kind']==='pickup' ? 24. : 576.;
		$from=$end;
		for($distance=12.;$distance<=$reach;$distance+=12.) {
			$x=$end[0]+$distance*$dx; $z=$end[1]+$distance*$dz;
			if(max(abs($x),abs($z))>$bound) break;
			$next=[$x,$z,$this->land->height($x,$z)];
			if(!(yield from $this->lastRegion->driveEdge($from,$next))) break;
			yield $next;
			$from=$next;
		}
		return true;
	}

	/** Check a low-speed U-turn on both sides before steering a returning car away from its known track. */
	public function turnaround(array $car, int $preferred): \Generator
	{
		$region=$this->region(96.);
		$x=$car['x']; $z=$car['z']; $sin=sin($car['yaw']); $cos=cos($car['yaw']);
		$radius=Car::WHEELBASE/tan(Car::steeringLimit(4.));
		$bound=$this->land->recipe()['worldSize']/2-3.;
		foreach([$preferred,-$preferred] as $side) {
			$from=[$x,$z,$this->land->height($x,$z)];
			for($i=1;$i<=8;$i++) {
				yield;
				$angle=$i*M_PI/8.;
				$forward=$radius*sin($angle); $offset=$side*$radius*(1.-cos($angle));
				$px=$x+$forward*$sin+$offset*$cos; $pz=$z+$forward*$cos-$offset*$sin;
				if(max(abs($px),abs($pz))>$bound) continue 2;
				$to=[$px,$pz,$this->land->height($px,$pz)];
				if(!(yield from $region->driveEdge($from,$to))) continue 2;
				$from=$to;
			}
			return $side;
		}
		return 0;
	}

	private function region(float $cap): DriveRegion
	{
		$key = (string)DriveRegion::cellSize($this->land->recipe(),$cap);
		return $this->regions[$key] ??= new DriveRegion($this->land,$this->water,$this->depot,$cap);
	}

	private function distantSite(DriveRegion $region, array $car, float $phase, array &$alternates, bool $sector, array $bands, bool $mesa): \Generator
	{
		if(!(yield from $region->hasDestinations())) return null;
		$attempt = 0; $approached = false;
		$seen = [];
		foreach($bands as $fraction)
		{
			$outer = $this->range*$fraction*($mesa ? .98 : 1.);
			if($outer < DeliveryRun::MIN_LEG) continue;
			$inner = max(DeliveryRun::MIN_LEG,$this->range*$fraction*($mesa ? .77 : .70));
			$open = []; $deferred = [];
			$count = $sector ? 16 : ($fraction === 1. ? 48 : 24);
			for($i=0; $i<$count; $i++)
			{
				yield;
				$attempt++;
				$angle = $sector
					? $phase+self::GOLDEN_ANGLE+1.5*(2*fmod($i*.61803399+.5,1.)-1.)
					: $phase+self::GOLDEN_ANGLE*$attempt;
				$radial = fmod($attempt*.75487767,1.);
				$distance = $inner+($outer-$inner)*$radial;
				$id = $region->nearest($this->depot['x']+sin($angle)*$distance,$this->depot['z']+cos($angle)*$distance,true);
				if($id === null || isset($seen[$id])) continue;
				$seen[$id] = true;
				$point = $region->point($id);
				if(abs($point[2]-$this->depot['y'])>min(140.,max(24.,$distance*.12))) continue;
				$site = yield from $this->site($point,$car,$mesa);
				if($site === null) continue;
				$score = $this->spread($site);
				if($score < 1.)
				{
					if(!$sector) $alternates[] = [$score,$site,$region,$id];
					continue;
				}
				if($sector || $mesa || (yield from $this->crossesObstacle($site)))
				{
					if($mesa && $sector && !$approached) {
						$approached = true;
						if(yield from $region->approach($id,$region === $this->region(96.) ? 256 : 16)) return $site;
					}
					if(yield from $region->connect($id,quick:true)) return $site;
					if(!$sector) $deferred[$id] = $site;
					continue;
				}
				$open[$id] = $site;
			}
			// Retry harder scenic routes with the full budget before leaving this distance band.
			foreach($deferred+$open as $id=>$site)
			{
				if(!(yield from $region->connect($id))) continue;
				return $site;
			}
		}
		return null;
	}

	private function site(array $point, array $car, bool $mesa): \Generator
	{
		[$x,$z,$y] = $point;
		$distance = hypot($x-$car['x'],$z-$car['z']);
		$leg = hypot($x-$this->depot['x'],$z-$this->depot['z']);
		if($mesa && ($leg < .75*$this->range || $leg > $this->range)) return null;
		if($distance<12 || $distance>DeliveryRun::MAX_LEG || $leg<DeliveryRun::MIN_LEG
			|| $y<$this->water+1) return null;
		$site = ['x'=>$x,'z'=>$z,'y'=>$y,'kind'=>'pickup','color'=>DeliveryRun::COLORS['pickup']];
		if($this->floor !== null && !($this->floor)($x,$z,$y)) return null;
		$s = $this->land->sample($x,$z);
		if(hypot($s['dx'],$s['dz']) > .25) return null;
		$key = "$x:$z:".(int)$mesa;
		if(!array_key_exists($key,$this->sightLines)) {
			if($mesa) {
				$crest = yield from PickupCover::plateau($this->land,$this->depot,$site,$this->plateauRise);
				if($crest !== null && !PickupCover::hidesPlume($this->land,$car,$site,$crest))
					$crest = yield from PickupCover::plateau($this->land,$car,$site,$this->plateauRise);
				$this->sightLines[$key] = $crest === null ? null : array_fill(0,5,$crest);
			} else $this->sightLines[$key] = yield from PickupCover::find($this->land,$car,$site);
		}
		$cover = $this->sightLines[$key];
		if($cover === null) return null;
		if($mesa) $site['plumeCover'] = $cover[0];
		return $site+['cover'=>$cover];
	}

	private function choosePoint(\Generator $points, float $radius, array $car, array &$alternates, bool $mesa, ?float $bearing = null, ?int $limit = null): \Generator
	{
		$alternate = null;
		$best = null;
		$bestDistance = 0.;
		foreach($points as $point)
		{
			yield;
			if($point === null) continue;
			if($limit !== null && $limit-- <= 0) break;
			$distance = hypot($point[0]-$car['x'],$point[1]-$car['z']);
			if($distance <= $bestDistance) continue;
			if($bearing !== null && cos(atan2($point[0]-$this->depot['x'],$point[1]-$this->depot['z'])-$bearing)<.35) continue;
			$site = yield from $this->site($point,$car,$mesa);
			if($site === null) continue;
			$score = $this->spread($site);
			if($score < 1.)
			{
				if($alternate === null || $score > $alternate[0]) $alternate = [$score,$site,null,null];
				continue;
			}
			$best = $site; $bestDistance = $distance;
			if($distance >= .8*$radius) break;
		}
		if($alternate !== null) $alternates[] = $alternate;
		return $best;
	}

	/** This coarse chord only ranks scenery. Both placement paths require the same connected-ground check. */
	private function crossesObstacle(array $site): \Generator
	{
		$dx = $site['x']-$this->depot['x']; $dz = $site['z']-$this->depot['z'];
		$length = hypot($dx,$dz);
		$count = max(1,(int)ceil($length/64.));
		$recipe = $this->land->recipe();
		$spacing = $recipe['spacing'];
		$bound = floor($recipe['worldSize']/(2*$spacing))*$spacing;
		$last = $this->depot['y'];
		for($i=1; $i<=$count; $i++)
		{
			yield;
			$x = round(($this->depot['x']+$dx*$i/$count)/$spacing)*$spacing;
			$z = round(($this->depot['z']+$dz*$i/$count)/$spacing)*$spacing;
			$h = $this->land->height(max(-$bound,min($bound,$x)),max(-$bound,min($bound,$z)));
			if($h < $this->water+1 || abs($h-$last)>.46*($length/$count+$spacing)
				|| $h>max($site['y'],$this->depot['y'])+90) return true;
			$last = $h;
		}
		return false;
	}
}
