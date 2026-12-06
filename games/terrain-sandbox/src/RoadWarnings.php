<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;

/** Advance warnings on the drivable spline. An instance follows one road between junctions, or one closed lap. */
final class RoadWarnings
{
	public const CURVE=2, HAIRPIN=3, SWERVE=4, KINK=5, MERGE=6, HILL=7, DIP=8;
	public const LEAD=400*DisplayUnits::FOOT;
	private const WRONG_WAY_MARGIN=.25*JourneySigns::MILE;
	private const POLE_SPACING=100*DisplayUnits::FOOT;
	private const FACE_WIDTH=5.30; // Keep separate turn diamonds clear of one another.
	private const PAIR_DISTANCE=200*DisplayUnits::FOOT;
	private const MIN_APPROACH_TURN=M_PI/24; // A 7.5 degree bend is visible even when it needs no sign of its own.
	private const STEP=6.; // Survey interval in meters; vertical grades use a two-interval wheel path on either side.
	private array $sections=[], $starts=[], $features=[], $posts=[];
	private float $length=0.;
	private bool $closed=false;
	/** Actual pavement surveyed inwards from either end of this path. */
	private float $surveyedStart=0., $surveyedEnd=0.;
	private array $junctionCrests=[];
	private string $entrance, $exit;

	private function append(array $road,int $direction,int $id): void
	{
		$stations=$road['_road']['stations'];
		$length=$stations[array_key_last($stations)];
		$this->starts[]=$this->length;
		$this->sections[]=[$road,$direction,$length,$id];
		$this->length+=$length;
	}

	private function pose(float $at): array
	{
		if($this->closed) $at=fmod(fmod($at,$this->length)+$this->length,$this->length);
		else $at=max(0.,min($this->length,$at));
		$i=JourneySigns::atOrBefore($this->starts,$at);
		[$road,$direction,$length]=$this->sections[$i];
		$local=$at-$this->starts[$i];
		$pose=JourneySigns::pose($road,$direction>0 ? $local : $length-$local);
		if($direction<0) $pose['heading']=[-$pose['heading'][0],-$pose['heading'][1]];
		return $pose;
	}

	/** Join editable road chunks in geometric order, including chunks authored in reverse. */
	private static function paths(array $roads): \Generator
	{
		$nodes=$ends=$seen=$paths=[]; $roots=[];
		foreach($roads as $id=>$road) {
			$p=$road['points'];
			$a=JourneySigns::node($p[0]); $b=JourneySigns::node($p[array_key_last($p)]);
			$ends[$id]=[1=>$b,-1=>$a]; $nodes[$a][]=[$id,1]; $nodes[$b][]=[$id,-1];
			yield null;
		}
		foreach($nodes as $edges) if(count($edges)!==2) foreach($edges as $edge) $roots[]=$edge;
		foreach($roads as $id=>$_) $roots[]=[$id,1]; // Remaining components have no endpoints.
		foreach($roots as [$id,$dir]) {
			if(isset($seen[$id])) continue;
			$sections=[]; $votes=0;
			$first=$ends[$id][-$dir];
			// Walk through degree-two joins. A fork, a merge or a road end terminates this approach.
			do {
				$seen[$id]=true; $sections[]=[$id,$dir]; $votes+=$dir;
				$last=$ends[$id][$dir]; $links=$nodes[$last];
				if(count($links)!==2) break;
				[$id,$dir]=$links[$links[0][0]===$id ? 1 : 0];
				yield null;
			} while(!isset($seen[$id]));
			// Generated highways and circuit chunks are authored in driving order. The
			// topology walk may have started at the far end or met a reversed edit.
			$forward=$votes<=>0 ?: $sections[0][1];
			if($forward<0) { $sections=array_reverse($sections); [$first,$last]=[$last,$first]; }
			$path=new self;
			foreach($sections as [$roadId,$orientation]) $path->append($roads[$roadId],$orientation*$forward,$roadId);
			if($path->length<.01) continue;
			$path->entrance=$first; $path->exit=$last;
			$path->closed=$last===$first && count($nodes[$first])===2;
			$paths[]=$path;
		}
		return $paths;
	}

	public static function sites(Landscape $land): \Generator
	{
		$roads=array_filter($land->roads(),static fn($r)=>$r['material']==='road');
		$paths=yield from self::paths($roads);
		$approaches=$incoming=[];
		foreach($paths as $path) if(!$path->closed) {
			$approaches[$path->entrance][]=[$path,-1];
			$approaches[$path->exit][]=[$path,1];
			$incoming[$path->exit][]=$path;
		}
		foreach($approaches as $arms) {
			if(count($arms)<3) continue;
			$before=$after=[];
			foreach($arms as [$path,$travel]) {
				if($travel>0) $before[]=$path; else $after[]=$path;
			}
			if(!$before || !$after) continue;
			// Sample the shared trunk once, however many arms meet it.
			$outgoing=[];
			foreach($after as $next) $outgoing[]=yield from $next->junctionSurface($land,false);
			foreach($before as $previous) {
				$approach=yield from $previous->junctionSurface($land,true);
				foreach($after as $i=>$next) self::junctionProfile($previous,$next,$approach+$outgoing[$i]);
				yield null;
			}
		}
		foreach($paths as $path) yield from $path->survey();

		// Two incoming arms join a departing trunk. A fork has an arriving trunk and needs no merge warning.
		foreach($approaches as $arms) {
			if(count($arms)!==3) continue;
			$poses=$headings=[]; $pair=[]; $best=.15;
			foreach($arms as [$path,$travel]) {
				$end=$travel>0 ? $path->length : 0.;
				$p=$path->pose($end-$travel*self::PAIR_DISTANCE); $poses[]=$p;
				$join=$path->pose($end)['position'];
				$dx=$join[0]-$p['position'][0]; $dz=$join[2]-$p['position'][2]; $length=max(.001,hypot($dx,$dz));
				// The two converging arms approach from the same side, even if an editor reversed one spline.
				foreach($headings as $j=>[$x,$z]) {
					$dot=($dx*$x+$dz*$z)/$length;
					if($dot>$best) { $best=$dot; $pair=[$j,count($headings)]; }
				}
				$headings[]=[$dx/$length,$dz/$length];
			}
			if(!$pair) continue;
			[$trunk]=array_values(array_diff(array_keys($arms),$pair));
			if($arms[$trunk][1]!==-1) continue;
			foreach($pair as $k=>$index) {
				[$path,$travel]=$arms[$index]; $end=$travel>0 ? $path->length : 0.;
				$p=$poses[$index]; $q=$poses[$pair[1-$k]];
				[$tx,$tz]=$p['heading'];
				$side=$travel*(-$tz*($q['position'][0]-$p['position'][0])+$tx*($q['position'][2]-$p['position'][2]));
				if(abs($side)>.1) $path->feature($end,$end,$travel,self::MERGE*($side>0 ? 1 : -1));
			}
		}
		// Survey all branches before resolving upstream warnings across a junction.
		foreach($paths as $path) {
			foreach($path->features as &$families) foreach($families as &$features)
				usort($features,static fn($a,$b)=>$a[0]<=>$b[0]);
			unset($families,$features);
			yield null;
		}
		foreach($paths as $path) foreach($path->features as $travel=>$families) foreach($families as $family=>$features)
			foreach($features as $i=>[$start,,$symbol]) yield from $path->schedule($start,$travel,$family,$i,$symbol,$incoming);
		$turnPosts=[];
		foreach($paths as $path) {
			$approaches=[];
			foreach($path->posts as [$hazard,$at,$travel,$symbol,$minimum,$onward]) {
				$placed=$path->post($at,$travel,$symbol,$minimum,$hazard,$roads);
				if($placed!==null) {
					$placed['symbol']=$path->approachSymbol($placed,$onward);
					$approaches[$travel][]=$placed;
				}
				yield null;
			}
			foreach($approaches as $travel=>$approach) yield from $path->sharedPoles($approach,$travel,$roads,$turnPosts);
		}
	}

	/** Red roadside signs fill gaps between the wrong-way faces already mounted on gantries. */
	public static function wrongWaySigns(Landscape $land,array $gantries=[]): \Generator
	{
		$roads=array_filter($land->roads(),static fn($r)=>$r['material']==='road');
		$paths=yield from self::paths($roads);
		$pending=$outgoing=$queue=$since=$done=$sites=[];
		foreach($paths as $i=>$path) {
			$outgoing[$path->entrance][]=$i;
			$pending[$path->exit]=($pending[$path->exit] ?? 0)+1;
		}
		foreach($paths as $i=>$path) if(!isset($pending[$path->entrance])) $queue[]=$i;
		// Start at real entrances, then seed any remaining cyclic components. Each common tail is signed once.
		$seed=0;
		while($queue || $seed<count($paths)) {
			$i=$queue ? array_pop($queue) : $seed++;
			if(isset($done[$i])) continue;
			$done[$i]=true; $path=$paths[$i];
			$distance=yield from $path->repeatWrongWay($land,$roads,$gantries,$since[$path->entrance] ?? 0.,$sites);
			$end=$path->exit;
			// Keep the longer unsigned approach within the spacing limit when two routes rejoin.
			$since[$end]=max($since[$end] ?? 0.,$distance);
			if(--$pending[$end]===0) array_push($queue,...($outgoing[$end] ?? []));
			yield;
		}
		return $sites;
	}

	private function repeatWrongWay(Landscape $land,array $roads,array $gantries,float $since,array &$sites): \Generator
	{
		$spacing=3.*JourneySigns::MILE;
		$last=-min($since,$spacing);
		$fixed=[];
		foreach($this->sections as $i=>[, $direction,$length,$id]) foreach($gantries[$id] ?? [] as $station)
			$fixed[]=$this->starts[$i]+($direction>0 ? $station : $length-$station);
		sort($fixed,SORT_NUMERIC);
		// On a lap the final gap crosses the start line. Distribute its posts like every other gap.
		if($this->closed) {
			if(!$fixed && $this->length<$spacing) return 0.;
			$last=$fixed ? end($fixed)-$this->length : 0.;
			if(!$fixed) {
				$count=max(1,(int)round($this->length/$spacing));
				for($i=0;$i<$count;$i++) {
					yield from $this->wrongWayPost(($i+.5)*$this->length/$count,$land,$roads,$sites);
					yield;
				}
				return 0.;
			}
		}
		foreach($fixed as $at) {
			$gap=$at-$last;
			// Allow a quarter mile of leeway so a gantry just past the three-mile mark serves both purposes.
			$intervals=max(1,(int)ceil($gap/($spacing+self::WRONG_WAY_MARGIN)));
			for($i=1;$i<$intervals;$i++) {
				$station=$last+$gap*$i/$intervals;
				yield from $this->wrongWayPost($this->closed ? $station : max(0.,$station),$land,$roads,$sites);
				yield;
			}
			$last=$at;
		}
		if($this->closed) return 0.;
		for($due=$last+$spacing;$due<=$this->length+1.e-6;$due=($placed ?? $due)+$spacing) {
			$placed=yield from $this->wrongWayPost($due,$land,$roads,$sites);
			if($placed!==null) $last=$placed;
			yield;
		}
		return max(0.,$this->length-$last);
	}

	private function wrongWayPost(float $station,Landscape $land,array $roads,array &$sites): \Generator
	{
		// Search both shoulders near the planned station if other pavement covers the normal footing.
		for($offset=0.;$offset<=self::WRONG_WAY_MARGIN;$offset+=12.) {
			foreach($offset===0. ? [0.] : [-$offset,$offset] as $shift) {
				$at=$station+$shift;
				if(!$this->closed && ($at<0. || $at>$this->length+1.e-6)) continue;
				$pose=$this->shoulder($at,-1,$roads);
				if($pose===null) continue;
				[$x,$z,$tx,$tz]=$pose;
				$sites[]=['kind'=>'wrongWay','position'=>[$x,$land->height($x,$z),$z],'heading'=>[$tx,$tz]];
				return $at;
			}
			yield;
		}
		return null;
	}

	/** Vertical separation from a tangent launch at the given speed, after gravity acts across the measured span. */
	public static function launchGap(array $before,array $top,array $after,float $mph=Car::TOP_SPEED_MPH): float
	{
		$a=hypot($top[0]-$before[0],$top[2]-$before[2]); $b=hypot($after[0]-$top[0],$after[2]-$top[2]);
		if(min($a,$b)<.1 || $mph<=0.) return 0.;
		$up=($top[1]-$before[1])/$a; $down=($after[1]-$top[1])/$b;
		$distance=.5*($a+$b); $grade=.5*($up+$down); $speed=$mph*Car::MPS_PER_MPH;
		return .5*$distance*($up-$down)-.5*Session::DRIVING_GRAVITY*$distance**2*(1.+$grade**2)/$speed**2;
	}

	/** Both tire tracks on the finished pavement, including neighboring road shoulders and endcaps. */
	private function junctionSurface(Landscape $land,bool $arriving): \Generator
	{
		$section=$arriving ? $this->sections[array_key_last($this->sections)] : $this->sections[0];
		$road=$section[0];
		$reach=6.*$road['width']+$road['shoulder'];
		if($arriving) $this->surveyedEnd=$reach; else $this->surveyedStart=$reach;
		$samples=[];
		// Leave six survey intervals on either side for the broad-crest measurement.
		$count=(int)floor(min($this->length,$reach+6*self::STEP)/self::STEP);
		for($i=0;$i<=$count;$i++) {
			$pose=$this->pose($arriving ? $this->length-$i*self::STEP : $i*self::STEP);
			[$x,,$z]=$pose['position']; [$tx,$tz]=$pose['heading'];
			foreach([-.5*Car::REAR_TRACK,.5*Car::REAR_TRACK] as $track=>$side) {
				$px=$x+$side*$tz; $pz=$z-$side*$tx;
				$samples[$arriving ? -$i : $i][$track]=[$px,$land->height($px,$pz),$pz];
			}
			if(($i&3)===0) yield null;
		}
		return $samples;
	}

	/** Survey a continuous driving line through the node. Keep a crest at the node on the affected approach. */
	private static function junctionProfile(self $before,self $after,array $samples): void
	{
		$firstSample=min(array_keys($samples));
		$start=max($firstSample,(int)ceil(-$before->surveyedEnd/self::STEP));
		$end=min(max(array_keys($samples)),(int)floor($after->surveyedStart/self::STEP));
		$first=null;
		for($i=$start;$i<=$end+1;$i++) {
			$gap=0.;
			if($i<=$end) foreach([1,2,6] as $span) {
				if(!isset($samples[$i-$span],$samples[$i+$span])) continue;
				foreach($samples[$i] as $track=>$top) {
					$gap=max($gap,self::launchGap($samples[$i-$span][$track],$top,$samples[$i+$span][$track]));
				}
			}
			if($gap>CarSuspension::SAG) { $first??=$i; continue; }
			if($first===null) continue;
			$last=$i-1;
			$at=$last-$first<4 ? (int)round(($first+$last)/2) : $first;
			$a=$samples[max($firstSample,$at-4)][0]; $b=$samples[$at][0];
			$kind=$b[1]-$a[1]>.015*hypot($b[0]-$a[0],$b[2]-$a[2]) ? self::HILL : self::DIP;
			$path=$first<=0 ? $before : $after;
			$offset=$first<=0 ? $before->length : 0.;
			$from=min($path->length,$offset+$at*self::STEP);
			$to=min($path->length,$offset+$last*self::STEP);
			// Both branches may measure the same crest on their common pavement.
			$path->junctionCrests[(string)$from]=[$from,$to,$kind];
			$first=null;
		}
	}

	/** Detect lateral turns and downward changes of vertical grade in the same, time-sliced sampling pass. */
	private function survey(): \Generator
	{
		$n=max(1,(int)ceil($this->length/self::STEP)); $step=$this->length/$n;
		$bends=$crests=$window=[]; $bend=null; $crest=null;
		$start=$this->closed ? -2 : 0; $end=$n+($this->closed ? 1 : 0);
		for($i=$start;$i<=$end;$i++) {
			if(($i&31)===0) yield null;
			$p=$this->pose($i*$step);
			if($i>0 && $i<=$n) {
				[$ax,$az]=$previous['heading']; [$bx,$bz]=$p['heading'];
				$turn=atan2($ax*$bz-$az*$bx,$ax*$bx+$az*$bz);
				$horizontal=hypot($p['position'][0]-$previous['position'][0],$p['position'][2]-$previous['position'][2]);
				$side=abs($turn)*CurveSigns::MAX_RADIUS>=$horizontal && $horizontal>.01 ? ($turn<=>0.) : 0;
				if($bend!==null && $side!==$bend['side']) { $bends[]=$bend; $bend=null; }
				if($side!==0) {
					$bend??=['start'=>($i-1)*$step,'end'=>0.,'angle'=>0.,'side'=>$side];
					$bend['end']=$i*$step; $bend['angle']+=abs($turn);
				}
			}
			$previous=$p;
			$window[]=$p['position'];
			if(count($window)<5) continue;
			[$before,,$top,,$after]=$window; array_shift($window);
			$at=($i-2)*$step;
			if(($this->surveyedStart>0. && $at<=$this->surveyedStart) ||
				($this->surveyedEnd>0. && $this->length-$at<=$this->surveyedEnd)) continue;
			$gap=self::launchGap($before,$top,$after);
			// A broad convex crest can exceed gravity before the wheels use their full droop.
			// Only extend the measurement where the local curvature already permits a launch.
			$span=6*$step;
			if($gap>0. && $gap<=CarSuspension::SAG && ($this->closed || ($at>=$span && $at+$span<=$this->length))) {
				$gap=self::launchGap($this->pose($at-$span)['position'],$top,$this->pose($at+$span)['position']);
			}
			if($gap>CarSuspension::SAG) {
				if($crest!==null && $at-$crest['end']>2.5*self::STEP) { $crests[]=$crest; $crest=null; }
				$crest??=['start'=>$at];
				$crest['end']=$at;
			}
		}
		if($bend!==null) $bends[]=$bend;
		if($crest!==null) $crests[]=$crest;
		if($this->closed && count($bends)>1) {
			$last=array_key_last($bends); $first=$bends[0];
			if($first['start']<.01 && $bends[$last]['end']>$this->length-.01 && $first['side']===$bends[$last]['side']) {
				$bends[$last]['end']=$this->length+$first['end']; $bends[$last]['angle']+=$first['angle'];
				array_shift($bends);
			}
		}
		$this->turns(array_values(array_filter($bends,static fn($b)=>$b['angle']>=CurveSigns::MIN_TURN)));
		if($this->closed && count($crests)>1 && $crests[0]['start']+$this->length-end($crests)['end']<2.5*self::STEP) {
			$last=array_pop($crests);
			$crests[0]['start']=$last['start']-$this->length;
		}
		foreach($this->junctionCrests as [$at,$end,$kind]) $this->feature($at,$end,1,$kind);
		foreach($crests as $c) {
			$at=$c['end']-$c['start']<4*self::STEP ? .5*($c['start']+$c['end']) : $c['start'];
			$here=$this->pose($at)['position'];
			$before=$this->pose($at-24.)['position'];
			$rise=$here[1]-$before[1];
			$kind=$rise>.015*hypot($here[0]-$before[0],$here[2]-$before[2]) ? self::HILL : self::DIP;
			$this->feature($at,$c['end'],1,$kind);
		}
	}

	private static function compound(array $a,array $b): bool
	{
		return $a['side']!==$b['side'] && $b['start']-$a['end']<=self::PAIR_DISTANCE
			&& max($a['angle'],$b['angle'])<3*M_PI/4;
	}

	private function turns(array $bends): void
	{
		if($this->closed && count($bends)>1) {
			$first=$bends[0]; $first['start']+=$this->length; $first['end']+=$this->length;
			if(self::compound(end($bends),$first)) { array_shift($bends); $bends[]=$first; }
		}
		for($i=0;$i<count($bends);$i++) {
			$a=$bends[$i]; $end=$a['end']; $kind=$a['angle']>=3*M_PI/4 ? self::HAIRPIN : self::CURVE;
			if(isset($bends[$i+1]) && self::compound($a,$bends[$i+1])) {
				$b=$bends[++$i]; $end=$b['end'];
				$kind=min($a['angle'],$b['angle'])>=deg2rad(65.) ? self::KINK : self::SWERVE;
			}
			$this->feature($a['start'],$end,1,$kind*$a['side']);
		}
	}

	/** Keep road stations in driving order, including a compound bend spanning the lap seam. */
	private function feature(float $start,float $end,int $travel,int $symbol): void
	{
		$span=$end-$start;
		if($travel<0) $start=$this->length-$start;
		if($this->closed) $start=fmod(fmod($start,$this->length)+$this->length,$this->length);
		$family=abs($symbol)<=self::KINK ? 'turn' : abs($symbol);
		$this->features[$travel][$family][]=[$start,$start+$span,$symbol];
	}

	/** Follow the warning distance upstream. Compare against the previous feature on each actual approach. */
	private function schedule(float $start,int $travel,int|string $family,int $index,int $symbol,array $incoming): \Generator
	{
		if($this->closed && $this->length<self::LEAD) return;
		$pending=[[$this,$start,$index-1,[]]]; $seen=[];
		while($pending) {
			[$path,$hazard,$previous,$onward]=array_pop($pending);
			$id=spl_object_id($path);
			if(isset($seen[$id])) continue;
			$seen[$id]=true;
			$at=$hazard-self::LEAD; $minimum=-INF;
			$features=$path->features[$travel][$family] ?? [];
			$offset=0.;
			if($path->closed && $previous<0 && count($features)>1) {
				$previous=count($features)-1; $offset=-$path->length;
			}
			if($previous>=0) {
				[$priorStart,$end,$prior]=$features[$previous]; $end+=$offset;
				if($prior!==$symbol && $family==='turn') {
					// Even if the pole must move to find a clear shoulder, keep it past the previous bend.
					$minimum=$end+max(.1,min(self::STEP,.5*($hazard-$end)));
					$at=max($at,$minimum);
				} elseif($prior===$symbol && $at<=$end+self::STEP) {
					// A lap made entirely of overlapping identical warnings still needs its first sign.
					$covered=$path->closed || $priorStart>=self::LEAD || isset($incoming[$path->entrance]);
					if($covered && !($offset<0. && $path->oneCluster($features))) continue;
				}
			}
			if($travel>0 && !$path->closed && $at<0. && isset($incoming[$path->entrance])) {
				$onward[]=$path;
				foreach($incoming[$path->entrance] as $parent) {
					$last=count($parent->features[$travel][$family] ?? [])-1;
					$pending[]=[$parent,$parent->length+$hazard,$last,$onward];
				}
			} else {
				while($onward && $at>$path->length) {
					$at-=$path->length; $minimum-=$path->length; $hazard-=$path->length;
					$path=array_pop($onward);
				}
				$path->posts[]=[$hazard,$at,$travel,$symbol,$minimum,$onward];
			}
			yield null;
		}
	}

	/** Warn of an unsigned bend between the pole and the main turn, along this driver's approach to a junction. */
	private function approachSymbol(array $site,array $onward): int
	{
		$symbol=$site['symbol'];
		if(!in_array(abs($symbol),[self::CURVE,self::HAIRPIN],true) || $site['lead']<=0.) return $symbol;
		$side=$symbol<=>0;
		$pole=$site['at']; $hazard=$pole+$site['lead'];
		// An advance sign can stand partway round the mild bend. Count its earlier sweep only
		// if the road is still turning that way after the driver reaches the pole.
		$from=$this->closed ? $pole-self::LEAD : max(0.,$pole-self::LEAD);
		$opposite=0.;
		foreach([$this,...array_reverse($onward)] as $path) {
			$end=$path->closed ? $hazard : min($hazard,$path->length);
			$heading=$path->pose($from)['heading'];
			while($from<$end) {
				$next=min($from+self::STEP,$from<$pole ? $pole : $end);
				[$ax,$az]=$heading;
				$heading=$path->pose($next)['heading'];
				[$bx,$bz]=$heading;
				$turn=-$side*atan2($ax*$bz-$az*$bx,$ax*$bx+$az*$bz);
				$opposite=$turn>1.e-5 ? $opposite+$turn : 0.;
				if($next>$pole && $opposite>=self::MIN_APPROACH_TURN) return -$side*self::SWERVE;
				$from=$next;
			}
			if($hazard<=$end) break;
			$hazard-=$path->length; $pole=$from=0.;
		}
		return $symbol;
	}

	private function oneCluster(array $features): bool
	{
		[, $end,$symbol]=end($features); $end-=$this->length;
		foreach($features as [$start,$next,$kind]) {
			if($kind!==$symbol || $start-self::LEAD>$end+self::STEP) return false;
			$end=$next;
		}
		return true;
	}

	/** Combine actual shoulder sites on one approach. Distances and sign order follow the pavement. */
	private function sharedPoles(array $sites,int $travel,array $roads,array &$turnPosts): \Generator
	{
		// At a symmetric fork, give the right-hand arrow first choice of the right shoulder.
		usort($sites,static fn($a,$b)=>($a['at']<=>$b['at']) ?: ($a['lead']<=>$b['lead']) ?: ($b['symbol']<=>$a['symbol']));
		if($this->closed && count($sites)>1) {
			// Cut the circular list at its widest gap so a lap line cannot separate a pair.
			$cut=0; $widest=$sites[0]['at']+$this->length-end($sites)['at'];
			foreach($sites as $i=>$site) if($i && $site['at']-$sites[$i-1]['at']>$widest) {
				$cut=$i; $widest=$site['at']-$sites[$i-1]['at'];
			}
			$wrapped=array_slice($sites,0,$cut);
			foreach($wrapped as &$site) $site['at']+=$this->length;
			unset($site);
			$sites=[...array_slice($sites,$cut),...$wrapped];
		}

		$symbols=[]; $turn=null; $minimum=-INF;
		foreach($sites as $i=>$site) {
			if(($i&31)===0) yield null;
			$at=$site['at'];
			$earliest=$at-$site['slack']; // Earliest legal position after a preceding, conflicting turn.
			$symbol=$site['symbol']; $isTurn=abs($symbol)<=self::KINK;
			$conflict=$isTurn && $turn!==null && $turn!==$symbol;
			if($symbols && ($conflict || $at-$first>self::POLE_SPACING+1.e-6 || ($earliest>$anchor['at'] && $at>=min($symbols)))) {
				yield $this->mount($anchor,$symbols,$turn,$minimum,$travel,$roads,$turnPosts);
				$symbols=[]; $turn=null; $minimum=-INF;
			}
			if(!$symbols) { $first=$at; $anchor=$site; }
			elseif($earliest>$anchor['at']) $anchor=$site;
			if($isTurn) $turn=$symbol;
			$minimum=max($minimum,$earliest);
			$symbols[$symbol]=min($symbols[$symbol] ?? INF,$at+$site['lead']);
		}
		if($symbols) yield $this->mount($anchor,$symbols,$turn,$minimum,$travel,$roads,$turnPosts);
	}

	/** Separate even coincident requests on the common approach to a fork. */
	private function mount(array $anchor,array $symbols,?int $turn,float $minimum,int $travel,array $roads,array &$turnPosts): ?array
	{
		$pose=$anchor['pose'];
		if($turn!==null) {
			if(!self::clearFooting($pose[0],$pose[1],$turn,$turnPosts)) {
				$site=$this->post($anchor['at'],$travel,$turn,$minimum,min($symbols),$roads,$turnPosts);
				if($site===null) return null;
				$pose=$site['pose'];
			}
			[$x,$z]=$pose;
			// Index the footprint in every cell it touches so a placement only queries one cell.
			$left=(int)floor(($x-self::FACE_WIDTH)/self::POLE_SPACING);
			$right=(int)floor(($x+self::FACE_WIDTH)/self::POLE_SPACING);
			$near=(int)floor(($z-self::FACE_WIDTH)/self::POLE_SPACING);
			$far=(int)floor(($z+self::FACE_WIDTH)/self::POLE_SPACING);
			for($col=$left;$col<=$right;$col++) for($row=$near;$row<=$far;$row++) {
				$turnPosts[$col][$row][]=[$x,$z,$turn];
			}
		}
		asort($symbols,SORT_NUMERIC);
		return [...$pose,...array_keys($symbols)];
	}

	private static function clearFooting(float $x,float $z,int $turn,array $turnPosts): bool
	{
		foreach($turnPosts[(int)floor($x/self::POLE_SPACING)][(int)floor($z/self::POLE_SPACING)] ?? [] as [$px,$pz,$other])
			if($other!==$turn && hypot($x-$px,$z-$pz)<self::FACE_WIDTH) return false;
		return true;
	}

	/** Put a driver-facing diamond on the right shoulder. Try the other shoulder if the intersection covers it. */
	private function post(float $station,int $travel,int $symbol,float $minimum,float $hazard,array $roads,array $turnPosts=[]): ?array
	{
		$shifts=[0.,-5.,5.,-10.,10.];
		if($turnPosts) {
			for($distance=15.;$distance<=self::POLE_SPACING;$distance+=5.) {
				$shifts[]=-$distance; $shifts[]=$distance;
			}
		}
		foreach($shifts as $shift) {
			$along=$station+$shift;
			if($along<$minimum || ($turnPosts && $along>$hazard)) continue;
			if(!$this->closed && ($along<-.01 || $along>$this->length+.01)) continue;
			$at=$travel<0 ? $this->length-$along : $along;
			$pose=$this->shoulder($at,$travel,$roads,$symbol,$turnPosts);
			if($pose===null) continue;
			$wrapped=$this->closed ? fmod(fmod($along,$this->length)+$this->length,$this->length) : $along;
			return ['at'=>$wrapped,'lead'=>$hazard-$along,'slack'=>$along-$minimum,'pose'=>$pose,'symbol'=>$symbol];
		}
		return null;
	}

	private function shoulder(float $at,int $travel,array $roads,int $symbol=0,array $turnPosts=[]): ?array
	{
		$p=$this->pose($at); [$x,,$z]=$p['position']; [$tx,$tz]=$p['heading']; $tx*=$travel; $tz*=$travel;
		$halfFace=$symbol===0 ? 1.325 : self::FACE_WIDTH/2.;
		foreach([1,-1] as $side) {
			$offset=$side*($p['width']/2.+max(2.5,$halfFace+.35)); $sx=$x-$tz*$offset; $sz=$z+$tx*$offset;
			if(($turnPosts && !self::clearFooting($sx,$sz,$symbol,$turnPosts)) || !CurveSigns::clearOfPavement($roads,$sx,$sz,$halfFace)) continue;
			return [$sx,$sz,$tx,$tz];
		}
		return null;
	}
}
