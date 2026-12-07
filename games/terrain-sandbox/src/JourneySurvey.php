<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\{JoinedTerrain,Landscape};

/** Least-cost crossings on successively narrower terrain surveys. All distances and heights are meters. */
final class JourneySurvey
{
	public const DIRECT = 0;
	public const BORDER_PASS = 1;
	public const CONTOUR_DETOURS = 2;

	private const DISTANCE_COST = .4;
	private const TARGET_GRADE = .09;
	private const DETOUR_ERROR = 14.; // Meters of estimated cut or fill.
	private const VERGE = JourneyRoad::WIDTH/2;

	private JoinedTerrain|Landscape $ground;
	private float $sea;
	private int $span;
	private array $cache = [];
	private bool $mountainPass=false;
	/** Centers of the marine squares in this junction. */
	private array $coasts = [];

	public function __construct(array|Landscape $recipe)
	{
		if($recipe instanceof Landscape) {
			$this->ground=$recipe;
			$this->sea=$recipe->recipe()['waterLevel'];
			$this->span=(int)$recipe->recipe()['worldSize'];
			return;
		}
		$this->ground = new JoinedTerrain($recipe);
		$this->sea = $recipe['waterLevel'];
		$this->span=$recipe['join']['span'];
		$east=$recipe['join']['destinations'];
		$origins=JoinedTerrain::origins($this->span,count($east));
		foreach([$recipe,...$east] as $i=>$form)
		if(in_array($form['preset'], \TerrainPhonics\Recipe::COASTS, true)) $this->coasts[]=$origins[$i];
	}

	private function height(float $x, float $z): float
	{
		$i = (int)round($x); $j = (int)round($z);
		return $this->cache[$i][$j] ??= $this->ground instanceof Landscape
			? $this->ground->sceneryHeight($i,$j) : $this->ground->height($i,$j);
	}

	/** Distance to sampled water on either side of each road candidate. Reuse the terrain survey's
	 * height cache and stop at the edge of each landscape so a neighboring valley cannot bias the road. */
	private function shoreCosts(float $x,float $first,float $spacing,int $count): \Generator
	{
		$cost=[];
		$half=$this->span/2;
		foreach($this->coasts as [$cx,$cz]) {
			if(abs($x-$cx)>$half) continue;
			$lo=max(0,(int)ceil(($cz-$half-$first)/$spacing));
			$hi=min($count-1,(int)floor(($cz+$half-$first)/$spacing));
			$water=[];
			for($k=$lo;$k<=$hi;$k++) {
				if($this->height($x,$first+$k*$spacing)<=$this->sea) $water[]=$k;
				if(($k&15)===0) yield;
			}
			if(!$water) continue;
			$j=0; $last=count($water)-1;
			for($k=$lo;$k<=$hi;$k++) {
				while($j<$last && abs($water[$j+1]-$k)<abs($water[$j]-$k)) $j++;
				$distance=abs($water[$j]-$k)*$spacing;
				// No preference within a beach-width of water. Grade and flooding still set the cost of a cliff or marsh.
				$cost[$k]=min(6.,max(0.,($distance-320.)/320.));
			}
		}
		return $cost;
	}

	/** Keep the survey inside the selected pair of landscape tiles. */
	public function rallyLeg(array $start, array $end, array $bounds, array $road = RallyStage::DEFAULT_ROAD, int $surveyLevel=self::CONTOUR_DETOURS,
		bool &$usedPass=false, bool $startGrid=true, bool $finishGrid=true): \Generator
	{
		[$left,$top,$right,$bottom]=$bounds;
		$path=yield from $this->contourCrossing($start,$end,12,$left,$right,null,1,null,[$top,$bottom],$road);
		if(!$path) {
			if($surveyLevel===self::CONTOUR_DETOURS) {
				$detour=yield from $this->terrainDetour($start,$end,$bounds,$road,$startGrid,$finishGrid);
				if($detour) { $usedPass=true; return $detour; }
			}
			throw new \RuntimeException('No road corridor here. Move a route point farther inside its tile.');
		}
		// A shared edge between two occupied tiles can connect terrain at very different elevations.
		$dx=$right-$left; $dz=$bottom-$top;
		if($surveyLevel===self::DIRECT) return $path;
		$candidate=$path;
		if($dx!==$dz) {
			$axis=$dx>$dz ? 0 : 1;
			$span=min($dx,$dz);
			$border=$axis===0 ? .5*($left+$right) : .5*($top+$bottom);
			$candidate=yield from $this->borderPass($path,$axis,$border,$span,$bounds,$road,$surveyLevel===self::CONTOUR_DETOURS,$startGrid,$finishGrid);
		}
		$baseline=$candidate===$path ? $path : (yield from self::fitRallyPath($candidate,$road));
		if($candidate!==$path) $usedPass=true;
		if($surveyLevel===self::CONTOUR_DETOURS) {
			[$cost,$peak]=yield from $this->rallyCost($baseline,$road,$startGrid,$finishGrid);
			if($peak>self::DETOUR_ERROR) {
				$step=abs($this->height(...$end)-$this->height(...$start));
				// On a cliff, the elevation difference across a single graded bed can
				// exceed the budget for a hairpin. Also survey around the upper tile.
				if($candidate!==$path && $step*($road['width']+2.*$road['shoulder'])>.12*$span*self::DETOUR_ERROR*2.) {
					$rim=yield from $this->flankPass($start,$end,$bounds,$axis,$span,$road,$startGrid,$finishGrid);
					if($rim) {
						[$rimCost]=yield from $this->rallyCost($rim,$road,$startGrid,$finishGrid);
						if($rimCost<$cost) { $baseline=$rim;$cost=$rimCost; }
					}
				}
				$detour=yield from $this->terrainDetour($start,$end,$bounds,$road,$startGrid,$finishGrid);
				if($detour) {
					[$newCost]=yield from $this->rallyCost($detour,$road,$startGrid,$finishGrid);
					if($newCost<.97*$cost) { $usedPass=true; return $detour; }
				}
			}
		}
		return $baseline;
	}

	/** Try following a continuous contour around either flank of the higher square. */
	private function flankPass(array $start,array $end,array $bounds,int $axis,float $span,array $road,bool $startGrid,bool $finishGrid): \Generator
	{
		$reverse=$this->height(...$start)<$this->height(...$end);
		[$high,$low]=$reverse ? [$end,$start] : [$start,$end];
		$sign=$low[$axis]>$high[$axis] ? 1.:-1.;
		$h0=$this->height(...$high);
		$side=1-$axis; $margin=.5*$road['width']+$road['shoulder']+3.;
		$best=[]; $bestCost=INF;
		$endPin=$low;
		foreach([-.42,.42] as $exitSide) {
			$low[$axis]=.5*($bounds[$axis]+$bounds[$axis+2])+$sign*.13*$span;
			$low[$side]=.5*($bounds[$side]+$bounds[$side+2])+$exitSide*$span;
			$dh=$this->height(...$low)-$h0;
			$box=$bounds;
			if($sign>0) $box[$axis]=min($low[$axis],$endPin[$axis]); else $box[$axis+2]=max($low[$axis],$endPin[$axis]);
			$exit=yield from $this->crossCountry($endPin,$low,$box,$road,true,$reverse ? $startGrid : $finishGrid);
			if(!$exit) continue;
			$exit=yield from self::roundPass($exit);
			foreach([.35,.52] as $offset) {
				$cx=.5*($bounds[$axis]+$bounds[$axis+2])-$sign*$span*$offset;
				$cz=.5*($bounds[$side]+$bounds[$side+2]);
				$ta=atan2($high[$side]-$cz,$sign*($high[$axis]-$cx));
				$tb=atan2($low[$side]-$cz,$sign*($low[$axis]-$cx));
				$hand=$exitSide>0?1.:-1.;
				$angle=$tb-$ta;
				while($hand*$angle<=.01) $angle+=$hand*2.*M_PI;
				$count=max(48,(int)ceil(abs($angle)*$span*.6/22.));
				$ra=hypot($high[$side]-$cz,$high[$axis]-$cx); $rb=hypot($low[$side]-$cz,$low[$axis]-$cx);
				$previous=$ra; $path=[$high];
				for($i=1;$i<$count;$i++) {
					$t=$i/$count; $theta=$ta+$angle*$t;
					$dx=$sign*cos($theta);$dz=sin($theta);
					$rx=$dx>0 ? $bounds[$axis+2]-$margin-$cx : $bounds[$axis]+$margin-$cx;
					$rz=$dz>0 ? $bounds[$side+2]-$margin-$cz : $bounds[$side]+$margin-$cz;
					$limit=min(abs($dx)>.0001 ? $rx/$dx : INF,abs($dz)>.0001 ? $rz/$dz : INF);
					$target=$h0+$t*$dh;$hint=$ra*(1.-$t)+$rb*$t;
					$n=max(4,(int)ceil($limit/24.));$pick=$previous;$cost=INF;$old=null;$oldR=0.;
					for($j=1;$j<=$n;$j++) {
						$r=$limit*$j/$n;$x=$cx+$r*$dx;$z=$cz+$r*$dz;
						$h=$axis===0 ? $this->height($x,$z) : $this->height($z,$x);
						$v=abs($h-$target); $rad=$r;
						if($old!==null && ($old-$target)*($h-$target)<=0 && $old!=$h) {
							$rad=$oldR+($r-$oldR)*($target-$old)/($h-$old);$v=0.;
						}
						$v+=.1*abs($rad-$previous)+.008*abs($rad-$hint);
						if($v<$cost) { $cost=$v;$pick=$rad; }
						$old=$h;$oldR=$r;
						if(($j&63)===0) yield;
					}
					$previous=$pick;$x=$cx+$pick*$dx;$z=$cz+$pick*$dz;
					$path[]=$axis===0 ? [$x,$z] : [$z,$x];
					yield;
				}
				$path[]=$low; array_push($path,...array_slice(array_reverse($exit),1)); if($reverse)$path=array_reverse($path);
				$path=yield from self::fitRallyPath($path,$road);
				if($reverse ? $finishGrid : $startGrid) {
					if($reverse) $path=array_reverse($path);
					$path=yield from $this->fitDeparture($path,$road);
					if($reverse) $path=array_reverse($path);
				}
				[$cost]=yield from $this->rallyCost($path,$road,$startGrid,$finishGrid);
				if($cost<$bestCost) { $best=$path; $bestCost=$cost; }
			}
		}
		return $best;
	}

	/** Fit a level grid onto the high approach before the flank turns onto the slope. */
	private function fitDeparture(array $path,array $road): \Generator
	{
		// Evaluate the same anchored profile used to bake the grid. A smooth curve
		// leaving the pin can still bury the runout on its other side.
		$gradeError=function(array $curve) {
			[$x,$z]=$curve[0]; [$u,$v]=$curve[1];
			$len=hypot($x-$u,$z-$v);
			if($len<.001) return INF;
			$grid=[$x+RallyStage::RUNOUT*($x-$u)/$len,$z+RallyStage::RUNOUT*($z-$v)/$len];
			array_unshift($curve,$grid);$curve[]=end($curve);
			$raw=[]; foreach($curve as $p) $raw[]=max($this->sea+2.,$this->height(...$p));
			$y=JourneyRoad::landingProfile($curve,$raw,true,false);
			$error=$d=0.;
			foreach($curve as $i=>$p) {
				if($i) $d+=hypot($p[0]-$curve[$i-1][0],$p[1]-$curve[$i-1][1]);
				if($d>280.) break;
				$error=max($error,abs($y[$i]-$raw[$i]));
			}
			return $error;
		};
		$bestPath=$path; $best=$gradeError($path);
		if($best<4.) return $path;
		foreach([200.,340.,480.] as $reach) {
			$at=min((int)ceil($reach/max(8.,min(18.,$road['turnRadius']))),count($path)-2);
			if($at<3) continue;
			[$x,$z]=$path[0]; [$u,$v]=$path[$at];
			$chord=hypot($u-$x,$v-$z); $heading=atan2($u-$x,$v-$z);
			$tangent=atan2($path[$at+1][0]-$u,$path[$at+1][1]-$v);
			foreach([0.,-.20,.20,-.40,.40,-.60,.60,-.8,.8,-1.,1.] as $angle) {
				$dx=$chord*sin($heading+$angle); $dz=$chord*cos($heading+$angle);
				$curve=[$path[0]];
				for($i=1;$i<$at;$i++) {
					$t=$i/$at; $w=1.-$t; $blend=$t*$t*(3.-2.*$t);
					$curve[]=[$x+$blend*($u-$x)+$t*$w*($w*$dx-$t*$chord*sin($tangent)),
						$z+$blend*($v-$z)+$t*$w*($w*$dz-$t*$chord*cos($tangent))];
				}
				array_push($curve,...array_slice($path,$at));
				$cost=$gradeError($curve);
				if($cost<$best) { $bestPath=$curve; $best=$cost; }
				yield;
			}
		}
		return $bestPath;
	}

	private function terrainDetour(array $start,array $end,array $bounds,array $road,bool $startGrid,bool $finishGrid): \Generator
	{
		$detour=yield from $this->crossCountry($start,$end,$bounds,$road,true,$startGrid,$finishGrid);
		if(!$detour) return [];
		// A lattice edge may lead into an almost complete reversal before taking a
		// longer stride back past itself. Trim the spike when the chord is driveable.
		for($i=count($detour)-2;$i>0;$i--) {
			[$ax,$az]=$detour[$i-1]; [$bx,$bz]=$detour[$i]; [$cx,$cz]=$detour[$i+1];
			$ab=hypot($bx-$ax,$bz-$az); $bc=hypot($cx-$bx,$cz-$bz);
			if(($bx-$ax)*($cx-$bx)+($bz-$az)*($cz-$bz)>-.82*$ab*$bc) continue;
			$run=hypot($cx-$ax,$cz-$az);
			$ha=$this->height($ax,$az); $hc=$this->height($cx,$cz);
			$hm=$this->height(.5*($ax+$cx),.5*($az+$cz));
			if(abs($hc-$ha)<=.16*$run && abs($hm-.5*($ha+$hc))<self::DETOUR_ERROR)
				array_splice($detour,$i,1);
		}
		$detour=yield from self::roundPass($detour);
		$detour=yield from self::fitRallyPath($detour,$road);
		if($startGrid) $detour=yield from $this->fitDeparture($detour,$road);
		if($finishGrid) $detour=array_reverse(yield from $this->fitDeparture(array_reverse($detour),$road));
		return $detour;
	}

	private static function fitRallyPath(array $candidate,array $road): \Generator
	{
		// Fillet the survey corners before fitting the spline, including both splices into the pass.
		for($pass=0;$pass<2;$pass++) {
			$rounded=[$candidate[0]];
			for($i=1;$i<count($candidate)-1;$i++) {
				[$x,$z]=$candidate[$i];
				foreach([$candidate[$i-1],$candidate[$i+1]] as [$u,$v]) $rounded[]=[$x+.30*($u-$x),$z+.30*($v-$z)];
				if(($i&63)===0) yield;
			}
			$rounded[]=end($candidate); $candidate=$rounded;
		}
		return yield from self::evenKnots($candidate,max(8.,min(18.,$road['turnRadius'])));
	}

	/** A departure can start across or away from the finish to get around the back of a dune.
	 * Search bearings across the dry approach instead of requiring progress on every step. */
	private function crossCountry(array $start,array $end,array $bounds,array $road,bool $priceEarth,bool $startGrid,bool $finishGrid=false): \Generator
	{
		$cols=max(4,min(70,(int)ceil(($bounds[2]-$bounds[0])/42.)));
		$rows=max(4,min(70,(int)ceil(($bounds[3]-$bounds[1])/42.)));
		$stepX=($bounds[2]-$bounds[0])/$cols; $stepZ=($bounds[3]-$bounds[1])/$rows;
		if($stepX<=0. || $stepZ<=0.) return [];
		$cell=static fn($p)=>(int)round(($p[0]-$bounds[0])/$stepX)*($rows+1)+(int)round(($p[1]-$bounds[1])/$stepZ);
		$from=$cell($start); $to=$cell($end);
		if($from===$to) return [];
		$neighbors=[[1,0],[0,1],[-1,0],[0,-1]];
		foreach([-1,1] as $x) foreach([-1,1] as $z) array_push($neighbors,[$x,$z],[$x,2*$z],[2*$x,$z]);
		$sites=[$from=>[...$start,$this->height(...$start)],$to=>[...$end,$this->height(...$end)]];
		$queue=new \SplPriorityQueue; $queue->insert($from,0.);
		$cost=[$from=>0.]; $parent=$closed=[];
		$gradeAdjustment=$road['gradePreference']-RallyStage::DEFAULT_ROAD['gradePreference'];
		$lengthCost=$priceEarth ? self::DISTANCE_COST : 1.;
		$verge=.5*$road['width']+.25*$road['shoulder'];
		while(!$queue->isEmpty()) {
			$k=$queue->extract();
			if($k===$to) break;
			if(isset($closed[$k])) continue;
			$closed[$k]=true; $i=intdiv($k,$rows+1); $j=$k%($rows+1); [$x,$z,$h]=$sites[$k];
			foreach($neighbors as [$dx,$dz]) {
				$a=$i+$dx; $b=$j+$dz;
				if($a<0 || $a>$cols || $b<0 || $b>$rows) continue;
				$n=$a*($rows+1)+$b;
				if(isset($closed[$n])) continue;
				if(!isset($sites[$n])) {
					$u=$bounds[0]+$a*$stepX; $v=$bounds[1]+$b*$stepZ; $sites[$n]=[$u,$v,$this->height($u,$v)];
				}
				[$u,$v,$y]=$sites[$n];
				$run=hypot($u-$x,$v-$z); $m=$this->height(.5*($x+$u),.5*($z+$v));
				$value=$cost[$k]+$lengthCost*$run+self::climb($m-$h,.5*$run)+self::climb($y-$m,.5*$run)
					+$run*max(0.,$this->sea+2.-min($m,$y))+$gradeAdjustment*(($m-$h)**2+($y-$m)**2)/(.5*$run);
				if($value>=($cost[$n]??INF)) continue;
				if($priceEarth) {
					$mx=.5*($x+$u); $mz=.5*($z+$v);
					$nx=$verge*($v-$z)/$run; $nz=$verge*($x-$u)/$run;
					$deck=max($this->sea+2.,.5*($y+$h));
					$leftDepth=abs($deck-$this->height($mx+$nx,$mz+$nz));
					$rightDepth=abs($deck-$this->height($mx-$nx,$mz-$nz));
					$value+=$run*(.5*self::excavationCost(abs($deck-$m))+.25*(self::excavationCost($leftDepth)+self::excavationCost($rightDepth)));
				}
				if(($startGrid && $k===$from) || ($finishGrid && $n===$to)) {
					$rx=$k===$from ? $x+RallyStage::RUNOUT*($x-$u)/$run : $u+RallyStage::RUNOUT*($u-$x)/$run;
					$rz=$k===$from ? $z+RallyStage::RUNOUT*($z-$v)/$run : $v+RallyStage::RUNOUT*($v-$z)/$run;
					if($rx<$bounds[0] || $rx>$bounds[2] || $rz<$bounds[1] || $rz>$bounds[3]) continue;
					$gateHeight=$k===$from ? $h : $y;
					$value+=($priceEarth ? 70. : 12.)*($this->height($rx,$rz)-$gateHeight)**2;
				}
				if($value>=($cost[$n]??INF)) continue;
				$cost[$n]=$value; $parent[$n]=$k;
				$queue->insert($n,-($value+$lengthCost*hypot($u-$end[0],$v-$end[1])+3.*abs($y-$sites[$to][2])));
			}
			yield;
		}
		if(!isset($parent[$to])) return [];
		$path=[];
		for($i=$to;;$i=$parent[$i]) {
			$path[]=array_slice($sites[$i],0,2);
			if($i===$from) break;
		}
		return array_reverse($path);
	}

	/** Lay out long traverses with a semicircular turn between the opposing arms. Each
	 * station gives a lateral position, offset across the slope, and distance from the start. */
	private static function traverseStations(float $startAt,float $endAt,float $lo,float $hi,float $radius,
		float $requiredRun,bool $towardHigh): array
	{
		$points=[$startAt];
		$run=0.;
		for($i=0;$i<8;$i++) {
			$next=$towardHigh ? $hi : $lo;
			$run+=abs($next-end($points)); $points[]=$next; $towardHigh=!$towardHigh;
			if($run+abs($endAt-$next)>=$requiredRun) break;
		}
		$points[]=$endAt;
		// Plan the turns in road distance. A half-circle separates the incoming and returning arms.
		$guide=[[$startAt,0.,0.,0]]; $station=0.;
		for($i=1;$i<count($points);$i++) {
			$start=$points[$i-1]; $finish=$points[$i]; $leg=abs($finish-$start);
			$steps=max(1,(int)ceil($leg/22.)); $sign=$finish>$start ? 1. : -1.;
			for($j=1;$j<=$steps;$j++) {
				$d=$leg*$j/$steps;
				$lead=$i>1 ? max(0.,1.-$d/(6.*$radius)) : 0.;
				$tail=$i<count($points)-1 ? max(0.,1.-($leg-$d)/(6.*$radius)) : 0.;
				$guide[]=[$start+$sign*$d,$radius*($lead*$lead-$tail*$tail),$station+$d,$i-1];
			}
			$station+=$leg;
			if($i===count($points)-1) break;
			for($j=1;$j<=8;$j++) {
				$t=M_PI*$j/8.;
				$guide[]=[$finish+$sign*$radius*sin($t),-$radius*cos($t),$station+$radius*$t,$j===8 ? $i : null];
			}
			$station+=$radius*M_PI;
		}
		return $guide;
	}

	/** Try sustained traverses on either side of a large step in sea-relative terrain height.
	 * Follow successive terrain contours during the descent and keep every authored endpoint. */
	private function borderPass(array $path,int $axis,float $border,float $span,array $bounds,array $road,bool $priceEarth,bool $startGrid,bool $finishGrid): \Generator
	{
		$end=array_key_last($path); $direction=$path[$end][$axis]>$path[0][$axis] ? 1. : -1.;
		if($direction*($border-$path[0][$axis])<=0. || $direction*($path[$end][$axis]-$border)<=0.) return $path;
		$a=0; $b=$end; $margin=.10*$span;
		while($a+1<$b && ($border-$path[$a+1][$axis])*$direction>$margin) $a++;
		while($b-1>$a && ($path[$b-1][$axis]-$border)*$direction>$margin) $b--;
		$from=$path[$a]; $to=$path[$b];
		$h0=$this->height(...$from); $h1=$this->height(...$to);
		$rise=abs($h1-$h0);
		if($rise<max(45.,self::TARGET_GRADE*abs($to[$axis]-$from[$axis]))) return $path;
		$old=array_slice($path,$a,$b-$a+1);
		[, $bestCost,$bestPeak]=yield from $this->earthworks($old,.5*$road['width']);
		if($bestPeak<self::DETOUR_ERROR) return $path;
		$best=$old;
		$cross=1-$axis;
		// Allow the full graded footprint of both arms plus a strip of undisturbed ground.
		// Vary the turnaround stations and climbing distance in either direction.
		$pitch=$road['width']+2.*$road['shoulder']+max(4.,.3*$road['width']);
		$profiles=$priceEarth ? [[.09,.085],[.06,.095],[.16,.085]] : [[.09,.085]];
		if($priceEarth) [$bestCost]=yield from $this->rallyCost($old,$road);
		foreach($profiles as [$inset,$grade]) {
			$radius=max(.65*$pitch,2.5*$road['turnRadius']);
			// Use enough hillside to lose the elevation. On large squares the opposite
			// edge can be several miles beyond the end of a useful traverse.
			$reach=max(4.*$radius,.48*$rise/$grade);
			$lo=max($bounds[$cross]+$inset*$span+$radius,min($from[$cross],$to[$cross])-$reach);
			$hi=min($bounds[$cross+2]-$inset*$span-$radius,max($from[$cross],$to[$cross])+$reach);
			if($hi-$lo<6.*$radius || min($from[$cross],$to[$cross])<=$lo || max($from[$cross],$to[$cross])>=$hi) continue;
			foreach([true,false] as $towardHigh) {
				$guide=self::traverseStations($from[$cross],$to[$cross],$lo,$hi,$radius,$rise/$grade,$towardHigh);
				$proposed=yield from $this->followContours($from,$to,$axis,$guide);
				$proposed=yield from RallyTerrace::spread($proposed,$guide,$axis,$direction,$pitch);
				if($priceEarth) {
					[$cost,$peak]=yield from $this->rallyCost($proposed,$road);
				} else {
					[, $cost,$peak]=yield from $this->earthworks($proposed,.5*$road['width']);
				}
				if($cost<$bestCost && ($priceEarth || $peak<$bestPeak)) {
					$best=$proposed; $bestCost=$cost; $bestPeak=$peak;
				}
			}
		}
		if($best===$old) return $path;
		$before=array_slice($path,0,$a+1); $after=array_reverse(array_slice($path,$b));
		foreach([&$before,&$after] as $side=>&$entry) {
			if(count($entry)<3) continue;
			$box=$bounds;
			if($entry[0][$axis]<$border) $box[$axis+2]=end($entry)[$axis]; else $box[$axis]=end($entry)[$axis];
			$grid=$side===0 ? $startGrid : $finishGrid;
			$legacy=yield from $this->crossCountry($entry[0],end($entry),$box,$road,false,$grid);
			if($legacy) $entry=yield from self::roundPass($legacy);
			if($priceEarth) {
				$alternative=yield from $this->crossCountry($entry[0],end($entry),$box,$road,true,$grid);
				if(!$alternative) continue;
				$alternative=yield from self::roundPass($alternative);
				[$oldCost]=yield from $this->rallyCost($entry,$road,$grid);
				[$newCost]=yield from $this->rallyCost($alternative,$road,$grid);
				if($newCost<$oldCost) $entry=$alternative;
			}
		}
		unset($entry);
		return [...$before,...array_slice($best,1,-1),...array_reverse($after)];
	}

	private function followContours(array $from,array $to,int $axis,array $guide): \Generator
	{
		$h0=$this->height(...$from); $h1=$this->height(...$to);
		$direction=$to[$axis]>$from[$axis] ? 1. : -1.;
		$station=end($guide)[2];
		$proposed=[$from]; $previous=$from[$axis];
		$width=$to[$axis]-$from[$axis];
		foreach(array_slice($guide,1,-1) as [$z,$offset,$d]) {
			$t=$d/$station; $target=$h0+($h1-$h0)*$t;
			$hint=$from[$axis]+$width*$t;
			$cost=INF; $bestX=$hint; $lastX=$from[$axis]; $lastHeight=null;
			// Look for the requested contour across the slope, favoring the branch we arrived on.
			for($j=0;$j<=48;$j++) {
				$x=$from[$axis]+$width*$j/48.;
				$h=$axis===0 ? $this->height($x,$z) : $this->height($z,$x);
				$pick=$x; $err=abs($h-$target);
				if($lastHeight!==null && ($h-$target)*($lastHeight-$target)<=0. && $lastHeight!=$h) {
					$pick=$lastX+($x-$lastX)*($target-$lastHeight)/($h-$lastHeight);
					$err=0.;
				}
				$v=$err+.06*abs($previous-$pick)+.015*abs($hint-$pick);
				if($v<$cost) { $cost=$v; $bestX=$pick; }
				$lastX=$x; $lastHeight=$h;
			}
			$previous=$bestX;
			$x=$bestX+$direction*$offset;
			$proposed[]=$axis===0 ? [$x,$z] : [$z,$x];
			yield;
		}
		$proposed[]=$to;
		for($pass=0;$pass<2;$pass++) {
			$smooth=$proposed;
			for($i=1;$i<count($proposed)-1;$i++)
				$smooth[$i][$axis]=.25*($proposed[$i-1][$axis]+2.*$proposed[$i][$axis]+$proposed[$i+1][$axis]);
			$proposed=$smooth;
		}
		return $proposed;
	}

	/** Search across the slope as well as along the highway. Multiple lanes per forward step
	 * allow long traverses with a gradual climb. Sample the grade halfway along each edge
	 * and the ground under both verges before choosing a lane. */
	private function contourCrossing(array $start,array $end,int $radius,
		float $minX,float $maxX,?float $divider,int $side,?array $access=null,?array $zBounds=null,?array $road=null): \Generator
	{
		$freeEnds=$access!==null;
		$verge=self::VERGE;
		$bendCost=240.;
		$gradeAdjustment=0.;
		if($road!==null) {
			$defaults=RallyStage::DEFAULT_ROAD;
			$verge+=.5*($road['width']-$defaults['width']);
			$bendCost*=sqrt($road['turnRadius']/$defaults['turnRadius']);
			// The original survey already penalizes climbs. Adjust the quadratic grade cost around that baseline.
			$gradeAdjustment=$road['gradePreference']-$defaults['gradePreference'];
		}
		[$x0,$z0]=$start;
		$dx=$end[0]-$x0; $dz=$end[1]-$z0;
		$length=hypot($dx,$dz); $ux=$dx/$length; $uz=$dz/$length;
		$rows=max(4,(int)ceil($length/96.)); $step=$length/$rows;
		$lateral=$zBounds ? min(80.,$step) : 80.; $half=$this->span+JoinedTerrain::GAP*.5;
		$sites=$cost=$parents=[];
		for($i=0;$i<=$rows;$i++) {
			$row=$next=[];
			$cx=$x0+$dx*$i/$rows; $cz=$z0+$dz*$i/$rows;
			$width=$freeEnds ? $radius : min($radius,4*min($i,$rows-$i));
			for($k=-$width;$k<=$width;$k++) {
				if(($k&3)===0) yield;
				$x=$cx-$uz*$k*$lateral; $z=$cz+$ux*$k*$lateral;
				if($x<$minX-.001 || $x>$maxX+.001 || ($zBounds
					? $z<$zBounds[0]-.001 || $z>$zBounds[1]+.001 : abs($z)>$half)) continue;
				if($divider!==null && $side*($z-self::branchLimit($x,$minX,$divider,$side,$this->span))<0.) continue;
				$h=$this->height($x,$z);
				$row[$k]=[$x,$z,$h];
				if(!$i) {
					$next[$k]=$freeEnds ? $this->approachCost($x,$z,-1)+.15*abs($k)*$lateral+self::accessCost($access,$z) : 0.;
					continue;
				}
				$bank=max(abs($this->height($x-$verge*$uz,$z+$verge*$ux)-$h),
					abs($this->height($x+$verge*$uz,$z-$verge*$ux)-$h));
				$reach=$freeEnds && ($i===1 || $i===$rows) ? 0 : 4;
				for($j=$k-$reach;$j<=$k+$reach;$j++) {
					if(!isset($cost[$j])) continue;
					[$a,$b,$old]=$sites[$i-1][$j];
					$run=hypot($step,($k-$j)*$lateral);
					$m=$this->height(.5*($x+$a),.5*($z+$b));
					$bend=$i<2 ? 0. : atan2(($k-$j)*$lateral,$step)
						-atan2(($j-$parents[$i-1][$j])*$lateral,$step);
					$score=$cost[$j]+$run*(1.+.002*max(0.,$h-$this->sea)+.035*max(0.,$bank-2.)**2
						+.25*max(0.,$this->sea+5.-min($h,$old,$m)))+$bendCost*$bend*$bend
						+self::climb($h-$m,.5*$run)+self::climb($m-$old,.5*$run);
					if($gradeAdjustment!=0.) $score+=$gradeAdjustment*(($h-$m)**2+($m-$old)**2)/(.5*$run);
					if($score<($next[$k]??INF)) { $next[$k]=$score; $parents[$i][$k]=$j; }
				}
			}
			$sites[]=$row; $cost=$next;
		}
		if(!$cost) return [];
		if($freeEnds) foreach($cost as $k=>&$score) {
			[$x,$z]=$sites[$rows][$k];
			$score+=.15*abs($k)*$lateral+$this->approachCost($x,$z,1);
			yield;
		}
		unset($score);
		$k=array_search(min($cost),$cost,true); $path=[];
		for($i=$rows;$i>=0;$i--) {
			$path[]=array_slice($sites[$i][$k],0,2);
			if($i) $k=$parents[$i][$k];
		}
		$path=array_reverse($path);
		if(!$freeEnds) { $path[0]=$start; $path[$rows]=$end; }
		// Round lane changes without smoothing the common eastward tangent of the last mile.
		$rounded=$path;
		for($i=$freeEnds ? 2 : 1;$i<=$rows-($freeEnds ? 2 : 1);$i++) foreach([0,1] as $axis)
			$rounded[$i][$axis]=.2*$path[$i-1][$axis]+.6*$path[$i][$axis]+.2*$path[$i+1][$axis];
		// Keep the vertical grader's station spacing comparable on long diagonal traverses.
		$stations=[$rounded[0]];
		for($i=1;$i<=$rows;$i++) {
			[$a,$b]=$rounded[$i-1]; [$x,$z]=$rounded[$i];
			$n=(int)ceil(hypot($x-$a,$z-$b)/64.);
			for($j=1;$j<$n;$j++) $stations[]=[$a+($x-$a)*$j/$n,$b+($z-$b)*$j/$n];
			$stations[]=$rounded[$i];
		}
		return $stations;
	}

	/** Cost of reaching each exit lane from the far edge of a square. A flat mesa top
	 * scores well locally even when every road to it must climb a cliff. Share this
	 * coarse survey between all candidate mouths, then survey the chosen road finely. */
	private function accessProfiles(float $from,float $to,float $center,array $stations,?float $entry=null,?float $endCenter=null): \Generator
	{
		$radius=min(72,(int)ceil($this->span/600.));
		$dz=$this->span/(2*$radius);
		// Hit each requested cross section exactly, including when surveying east to west.
		$stops=array_unique([...$stations,$to],SORT_REGULAR);
		if($to<$from) rsort($stops,SORT_NUMERIC); else sort($stops,SORT_NUMERIC);
		$xs=[$from]; $a=$from;
		foreach($stops as $stop) {
			$n=(int)ceil(abs($stop-$a)/$dz);
			for($j=1;$j<=$n;$j++) $xs[]=$j===$n ? $stop : $a+($stop-$a)*$j/$n;
			$a=$stop;
		}
		$previous=$cost=$profiles=[];
		$drift=$to===$from ? 0. : (($endCenter??$center)-$center)/($to-$from);
		$entryLane=$entry===null ? null : (int)round(($entry-$center)/$dz);
		$entryHeight=$entry===null ? 0. : $this->height($from,$entry);
		foreach($xs as $i=>$at) {
			$dx=$i ? $at-$xs[$i-1] : 0.;
			$x=round($at); $midX=round($at-.5*$dx); $shift=$drift*$dx;
			$rowCenter=$center+$drift*($at-$from);
			$heights=$next=$across=$midpoints=[];
			for($k=-$radius;$k<=$radius;$k++) {
				$z=$rowCenter+$k*$dz; $h=$heights[$k]=$this->ground->height($x,round($z));
				if(!$i) {
					$next[$k]=0.;
					if($entry!==null) $next[$k]=$k===$entryLane ? self::climb($h-$entryHeight,max(1.,abs($z-$entry))) : INF;
				} else {
					$next[$k]=INF;
					for($j=max(-$radius,$k-1);$j<=min($radius,$k+1);$j++) {
						$run=hypot($dx,$shift+($k-$j)*$dz);
						$m=$midpoints[$k+$j] ??= $this->ground->height($midX,round($rowCenter-.5*$shift+.5*($j+$k)*$dz));
						$next[$k]=min($next[$k],$cost[$j]+$this->accessEdge($previous[$j],$m,$h,$run,$endCenter!==null));
					}
				}
				if($k>-$radius) $across[$k]=$this->accessEdge($heights[$k-1],$this->ground->height($x,round($z-.5*$dz)),$h,$dz,$endCenter!==null);
				if(($k&3)===0) yield;
			}
			for($k=1-$radius;$k<=$radius;$k++) $next[$k]=min($next[$k],$next[$k-1]+$across[$k]);
			for($k=$radius-1;$k>=-$radius;$k--) $next[$k]=min($next[$k],$next[$k+1]+$across[$k+1]);
			$cost=$next; $previous=$heights;
			$id=array_search($at,$stations,true);
			if($id!==false) $profiles[$id]=[$rowCenter,$dz,$cost];
		}
		return $profiles;
	}

	private function accessEdge(float $a,float $mid,float $b,float $run,bool $divided): float
	{
		$depth=max(0.,$this->sea+6.-min($a,$mid,$b));
		return $run*(1.+.004*max(0.,$mid-$this->sea)+.25*$depth+($divided ? .012*$depth*$depth : 0.))
			+self::climb($mid-$a,.5*$run)+self::climb($b-$mid,.5*$run);
	}

	private static function accessCost(array $survey,float $z): float
	{
		[$center,$spacing,$cost]=$survey;
		$t=max(array_key_first($cost),min(array_key_last($cost),($z-$center)/$spacing));
		$k=(int)floor($t);
		return $cost[$k]+($t-$k)*(($cost[$k+1]??$cost[$k])-$cost[$k]);
	}

	/** The whole arrival road belongs to the destination. Choose its two landings together
	 * so different parents meet the same dry, low-grade route across the map edge. */
	public function arrivalRoad(float $from,float $to,float $center): \Generator
	{
		// Screen the full edge first: the valley mouth can be miles from the map center.
		[$access]=yield from $this->accessProfiles(JoinedTerrain::GAP*.5,$from,$center,[$from]);
		$best=INF; $landing=$center;
		$reach=$this->span/2-1024.;
		$shore=$this->coasts ? yield from $this->shoreCosts($from,$center-$reach,128.,(int)floor(2*$reach/128.)+1) : [];
		for($offset=-$reach;$offset<=$reach;$offset+=128.) {
			$z=$center+$offset; $cost=.20*abs($offset)+self::accessCost($access,$z);
			if($shore) $cost+=($to-$from)*($shore[(int)round(($offset+$reach)/128.)]??0.);
			$old=$this->height($from-512.,$z);
			for($x=$from-384.;$x<=$to;$x+=128.) {
				$h=$this->height($x,$z);
				$cost+=self::climb($h-$old,128.)+.65*max(0.,$h-$this->sea)+32.*max(0.,$this->sea+6.-$h);
				$old=$h;
				if($cost>=$best) break;
			}
			if($cost<$best) { $best=$cost; $landing=$z; }
			yield;
		}
		return yield from $this->contourCrossing([$from,$landing],[$to,$landing],12,$from,$to,null,0,$access);
	}

	/** A shelf overlooking much lower dry ground needs a long approach even if the
	 * junction itself is level. Estimate the rise its surroundings cannot absorb. */
	private function shelfCost(float $x,float $z,int $direction): float
	{
		$h=$this->height($x,$z); $excess=0.;
		foreach([512.,1280.,2560.] as $run) foreach([-1.,0.,1.] as $side) {
			$ground=max($this->sea+6.,$this->height($x+$direction*$run,$z+$side*$run));
			$excess=max($excess,$h-$ground-self::TARGET_GRADE*hypot($run,$side*$run));
		}
		return 12.*$excess*$excess;
	}

	/** Survey the straight run outside a junction too. A flat landing on a cliff lip makes a deep cut. */
	private function approachCost(float $x,float $z,int $direction): float
	{
		$last=$this->height($x,$z); $cost=0.;
		for($i=1;$i<=12;$i++) {
			$at=$x+$direction*48.*$i;
			$h=$this->height($at,$z);
			$bank=abs($this->height($at,$z+16.)-$this->height($at,$z-16.));
			$cost+=self::climb($h-$last,48.)+4.*$bank+10.*max(0.,$this->sea+6.-$h);
			$last=$h;
		}
		return $cost;
	}

	/** Find a common landing from the approach and every destination's terrain access costs. */
	public function junction(?array $entry,array $arrivals): \Generator
	{
		$f=JourneyRoad::FORK; $incoming=$entry[2]??null; $center=$incoming??0.;
		$reach=$incoming!==null ? 128. : min($this->span/2-512.,1.5*JoinedTerrain::GAP);
		$half=$this->span+JoinedTerrain::GAP*.5;
		// Evaluate the approach once for each candidate landing. A fork can start
		// earlier if the two destination passes lie far apart.
		$earliest=$entry ? max($f-2560.,$entry[0]+320.) : $f-2560.;
		$xs=[$earliest,($earliest+$f)*.5,$f];
		$approach=yield from $this->accessProfiles($entry[0]??-$half,$f,$center,$xs,$incoming,$center);
		$exits=[];
		foreach($arrivals as [$cz,$route]) {
			[$tailX,$tailZ]=$route[0];
			$exits[]=yield from $this->accessProfiles($tailX,$earliest,$cz,$xs,$tailZ,$center);
		}
		$best=INF; $junction=[];
		foreach($xs as $i=>$x) for($z=$center-$reach;$z<=$center+$reach;$z+=128.) {
			$cost=$this->approachCost($x,$z,-1)+$this->shelfCost($x,$z,-1);
			$cost+=self::accessCost($approach[$i],$z);
			foreach($exits as $arm) $cost+=self::accessCost($arm[$i],$z);
			if($cost<$best) { $best=$cost; $junction=[$x,$z]; }
			yield;
		}
		return $junction;
	}

	/** Local relief visible from the road. A shelf above a valley scores even if a higher peak exists. */
	private function outlook(float $x,float $z,float $h): float
	{
		if($h < $this->sea+6.) return 0.;
		$views=[];
		foreach([[1,0],[.707,.707],[0,1],[-.707,.707],[-1,0],[-.707,-.707],[0,-1],[.707,-.707]] as [$dx,$dz]) {
			$near = $this->height($x+384.*$dx,$z+384.*$dz);
			$far = $this->height($x+1152.*$dx,$z+1152.*$dz);
			// An intervening ridge hides the drop beyond it.
			$views[] = max(0.,min($h-$far,3.*($h+2.-$near)));
		}
		rsort($views,SORT_NUMERIC);
		return .5*$views[0]+.3*$views[1]+.2*$views[2];
	}

	/** Select a view from the finished deck, excluding road cuts that block the view. */
	public function roadsideView(array $points,array $origin): \Generator
	{
		$best=-INF; $site=null;
		foreach($points as $i=>[$x,$y,$z]) {
			if($i%3 || max(abs($x-$origin[0]),abs($z-$origin[1]))>$this->span*.5-500.) continue;
			$natural=$this->height($x,$z);
			$relief=$this->outlook($x,$z,$y+2.);
			$score=$relief-4.*abs($y-$natural)+.012*($natural-$this->sea);
			if($score>$best) { $best=$score; $site=[$x,$z,$relief]; }
			yield;
		}
		return $site;
	}

	private static function climb(float $rise,float $run): float
	{
		$rise=abs($rise);
		$excess=max(0.,$rise-.07*$run);
		return 3.*$rise + 30.*$excess + 3200.*$excess*$excess/$run;
	}

	/** Move an off-center fork toward the divide gradually. Both branch searches
	 * must agree on this boundary even when the incoming road is miles off-center. */
	public static function branchLimit(float $x,float $from,float $divider,int $side,int $span): float
	{
		$transition=min(.5*$span,max(JoinedTerrain::GAP*.5-$from,2.*abs($divider)));
		$t=max(0.,min(1.,($x-$from)/$transition));
		return $divider*(1.-$t*$t*(3.-2.*$t))+$side*(JourneyRoad::SPLIT_OFFSET+(384.-JourneyRoad::SPLIT_OFFSET)*$t);
	}

	/** Flood in eight directions so a valley can double back around the end of a wall. */
	private function crossing(array $guide,bool $freeStart,?float $divider,bool $sharedApproach,
		bool $canyonEntrance,bool $mountain=false): \Generator
	{
		[$from,$z0]=$guide[0]; [$to,$z1]=$guide[array_key_last($guide)];
		// A low-relief square needs fewer probes; keep the broad search for cliffs and ridges.
		$relief=0.;
		for($i=1;$i<17;$i++) {
			$t=$i/17.; $x=$from+($to-$from)*$t; $z=$z0+($z1-$z0)*$t;
			$h=$this->height($x,$z);
			$relief=max($relief,abs($this->height($x+160.,$z)-$h),abs($this->height($x,$z+160.)-$h));
		}
		$gentle=$relief<24.;
		$spacing=$mountain ? 144. : ($gentle ? 352. : 224.);
		$n=(int)ceil(($to-$from)/$spacing); $dx=($to-$from)/$n;
		$radius=$mountain ? 84 : ($gentle ? 18 : 60); $width=2*$radius+1; $edges=$nodes=[];
		$starts=[];
		$neighbors=[[-1,0],[0,-1],[-1,-1],[-1,1]];
		if($mountain) array_push($neighbors,[-1,-2],[-1,2],[-2,-1],[-2,1]);
		for($i=0;$i<=$n;$i++) {
			$x=$i===$n ? $to : $from+$i*$dx;
			$c=$z0+($z1-$z0)*$i/$n;
			// A flat connector can make it cheap to skirt the canyon for miles. Favor a nearer mouth,
			// then give the road its full freedom to follow the valley, including hairpins.
			$approachWeight=$canyonEntrance ? 6.*max(0.,min(1.,2.-$x/(JoinedTerrain::GAP*.5))) : 0.;
			$side=$z1<0 ? -1 : 1;
			if($divider!==null) {
				$limit=self::branchLimit($x,$from,$divider,$side,$this->span);
				if($side*($c-$limit)<0.) $c=$limit;
			}
			$shore=$this->coasts ? yield from $this->shoreCosts($x,$c-$radius*$spacing,$spacing,$width) : [];
			for($k=0;$k<$width;$k++) {
				$z=$c+($k-$radius)*$spacing; $id=$i*$width+$k;
				if(abs($z)>$this->span+JoinedTerrain::GAP*.5-32.) continue;
				if($divider!==null && $side*($z-$limit)<0.) continue;
				$h=$this->height($x,$z);
				$nodes[$id]=[$x,$z,$h,$shore[$k]??0.];
				if($i===0 && ($freeStart || $k===$radius)) $starts[$id]=.1*abs($z-$z0);
				foreach($neighbors as [$di,$dk]) {
					if($i+$di<0 || $k+$dk<0 || $k+$dk>=$width) continue;
					// The first and last stations must cross the map edge, rather than running along it.
					if(($i===0 || $i===$n) && $di===0) continue;
					if(($i+$di===0 || $i===$n) && $di!==0 && $dk!==0) continue;
					$j=$id+$di*$width+$dk; if(!isset($nodes[$j])) continue;
					[$a,$b,$old]=$nodes[$j];
					$run=hypot($x-$a,$z-$b);
					$mid=$this->height(($x+$a)*.5,($z+$b)*.5);
					$depth=max(0.,$this->sea+5.-min($h,$old,$mid));
					$cost=$run*(1.+.001*max(0.,min($h,$mid,$old)-$this->sea))+self::climb($h-$mid,$run*.5)+self::climb($mid-$old,$run*.5)
						+$run*(.20*$depth+($divider!==null ? .012*$depth*$depth : 0.));
					if($approachWeight>0.) $cost+=$approachWeight*abs($z-$b);
					if($this->coasts) $cost+=.5*$run*($nodes[$id][3]+$nodes[$j][3]);
					$edges[$id][$j]=$edges[$j][$id]=$cost;
				}
				if(($k&3)===0) yield;
			}
		}
		$end=$n*$width+$radius;
		[$forward,$back,$up]=yield from $this->flood($edges,$starts,$mountain ? $nodes : []);
		if(!isset($forward[$end])) throw new \RuntimeException('No connected highway corridor reaches the selected landing.');
		if($sharedApproach && !$mountain && $this->excessiveEarthworks($nodes,$back,$end)) {
			unset($edges,$nodes,$forward,$back);
			$this->mountainPass=true;
			return yield from $this->crossing($guide,$freeStart,$divider,true,$canyonEntrance,true);
		}
		[$reverse,$onward,$down]=yield from $this->flood($edges,[$end=>0.],$mountain ? $nodes : []);
		$best=INF; $view=null;
		$originZ=($divider===null) ? 0. : ($z1<0 ? -1 : 1)*($this->span+JoinedTerrain::GAP)*.5;
		foreach($nodes as $id=>[$x,$z,$h]) {
			if(!isset($forward[$id],$reverse[$id])) continue;
			$t=($x-$from)/($to-$from);
			if(abs($z-$originZ)>$this->span*.5-1200.) continue;
			if($t<.32 || $t>.72 || $forward[$id]+$reverse[$id]>$forward[$end]*1.14+1200.) continue;
			$bank=abs($this->height($x,$z+25.)-$this->height($x,$z-25.))/50.;
			if($mountain && abs($up[$id]-$down[$id])>48.) continue;
			$score=$forward[$id]+$reverse[$id]-min(9000.,30.*$this->outlook($x,$z,$h))+500.*$bank+150.*max(0.,$this->sea+5.-$h);
			if($score<$best) {
				// An overlook on a dead-end spur would force the highway to reverse along itself.
				$seen=[];
				for($j=$id;isset($back[$j]);) { $j=$back[$j]; $seen[$j]=true; }
				for($j=$id;isset($onward[$j]);) { $j=$onward[$j]; if(isset($seen[$j])) continue 2; }
				$best=$score; $view=$id;
			}
			yield;
		}
		$view ??= $end;
		$west=$east=[];
		for($at=$view;;$at=$back[$at]) {
			$west[]=array_slice($nodes[$at],0,2);
			if(!isset($back[$at])) break;
		}
		for($at=$view;;$at=$onward[$at]) {
			$east[]=array_slice($nodes[$at],0,2);
			if(!isset($onward[$at])) break;
		}
		return [array_reverse($west),$east];
	}

	/** Trigger the finer survey only when the coarse path would cut or fill over 120 meters. */
	private function excessiveEarthworks(array $nodes,array $parents,int $end): bool
	{
		$chain=[$end];
		for($id=$end;isset($parents[$id]);$id=$parents[$id]) $chain[]=$parents[$id];
		$chain=array_reverse($chain);
		[$x,$z,$h]=$nodes[$chain[0]]; $level=max($this->sea+6.,$h);
		foreach($chain as $id) {
			[$px,$pz,$h]=$nodes[$id];
			$cap=.095*hypot($px-$x,$pz-$z);
			$level=max($level-$cap,min($level+$cap,max($h,$this->sea+6.)));
			if($h>$this->sea && abs($h-$level)>120.) return true;
			$x=$px; $z=$pz;
		}
		return false;
	}

	/** On difficult ground, also price the earthworks at the elevation the approaching road can reach. */
	private function flood(array $edges,array $cost,array $nodes): \Generator
	{
		$q=new \SplPriorityQueue; $parent=$levels=[];
		$q->setExtractFlags(\SplPriorityQueue::EXTR_BOTH);
		foreach($cost as $id=>$c) {
			$q->insert($id,-$c);
			if($nodes) $levels[$id]=max($nodes[$id][2],$this->sea+6.);
		}
		$i=0;
		while(!$q->isEmpty()) {
			['data'=>$id,'priority'=>$p]=$q->extract();
			if(-$p>$cost[$id]) continue;
			foreach($edges[$id]??[] as $j=>$edge) {
				$c=$edge-$p;
				if($nodes) {
					[$x,$z]=$nodes[$id]; [$px,$pz,$h]=$nodes[$j]; $run=hypot($px-$x,$pz-$z);
					$cap=.095*$run;
					$level=max($levels[$id]-$cap,min($levels[$id]+$cap,max($h,$this->sea+6.)));
					$c+=.15*$run*($level-$h)**2;
				}
				if($c>=($cost[$j]??INF)) continue;
				if($nodes) $levels[$j]=$level;
				$parent[$j]=$id; $cost[$j]=$c; $q->insert($j,-$c);
			}
			if((++$i&31)===0) yield;
		}
		return [$cost,$parent,$levels];
	}

	/** Refine transversely to the corridor, including north/south runs and westbound bends. */
	private function refine(array $guide): \Generator
	{
		if(count($guide)<2) return $guide;
		// Fillet the coarse grid corners before offsetting the cross sections. Otherwise a
		// section on the inside of a bend can cross its neighbor and fold the spline back.
		$rounded=[$guide[0]];
		for($i=1;$i<count($guide)-1;$i++) {
			[$x,$z]=$guide[$i];
			foreach([$guide[$i-1],$guide[$i+1]] as [$a,$b]) $rounded[]=[$x+.38*($a-$x),$z+.38*($b-$z)];
		}
		$rounded[]=$guide[array_key_last($guide)];
		$guide=$rounded;
		$stations=[];
		foreach($guide as $i=>[$x,$z]) {
			if(!$i) { $stations[]=[$x,$z]; continue; }
			[$a,$b]=$guide[$i-1]; $n=(int)ceil(hypot($x-$a,$z-$b)/90.);
			for($j=1;$j<=$n;$j++) $stations[]=[$a+($x-$a)*$j/$n,$b+($z-$b)*$j/$n];
		}
		$cost=$prev=$parents=$sites=[]; $last=count($stations)-1;
		$room=array_fill(0,$last+1,2);
		for($i=1;$i<$last;$i++) {
			[$a,$b]=$stations[$i-1]; [$x,$z]=$stations[$i]; [$c,$d]=$stations[$i+1];
			$u=hypot($x-$a,$z-$b); $v=hypot($c-$x,$d-$z);
			$angle=acos(max(-1.,min(1.,(($x-$a)*($c-$x)+($z-$b)*($d-$z))/max(.01,$u*$v))));
			// The inside offset of a tight curve must stay well below its radius.
			$lanes=min(2,(int)(.22*min($u,$v)/max(.001,$angle)/32.));
			for($j=max(0,$i-2);$j<=min($last,$i+2);$j++) $room[$j]=min($room[$j],$lanes);
		}
		foreach($stations as $i=>[$x,$z]) {
			[$a,$b]=$stations[max(0,$i-1)]; [$c,$d]=$stations[min($last,$i+1)];
			$length=max(.01,hypot($c-$a,$d-$b)); $nx=($b-$d)/$length; $nz=($c-$a)/$length;
			$radius=$i===0 || $i===$last ? 0 : $room[$i]; $row=$next=[];
			for($k=-$radius;$k<=$radius;$k++) {
				$px=$x+32.*$k*$nx; $pz=$z+32.*$k*$nz; $h=$this->height($px,$pz);
				$row[$k]=[$px,$pz,$h];
				if($i===0) { $next[0]=0.; continue; }
				$side=abs($this->height($px+18.*$nx,$pz+18.*$nz)-$this->height($px-18.*$nx,$pz-18.*$nz));
				foreach($prev as $j=>[$ox,$oz,$old]) {
					if(!isset($cost[$j])) continue;
					$travel=($px-$ox)*$nz-($pz-$oz)*$nx;
					if(($j!==0 || $k!==0) && $travel<.25*hypot($x-$a,$z-$b)) continue;
					$run=max(1.,hypot($px-$ox,$pz-$oz));
					$m=$this->height(($px+$ox)*.5,($pz+$oz)*.5);
					$v=$cost[$j]+$run+3.*$side+12.*abs($k-$j)+4.*abs($k)
						+self::climb($h-$m,.5*$run)+self::climb($m-$old,.5*$run)+.2*$run*max(0.,$this->sea+5.-min($h,$m));
					if($v<($next[$k]??INF)) { $next[$k]=$v; $parents[$i][$k]=$j; }
				}
			}
			$sites[]=$row; $prev=$row; $cost=$next; yield;
		}
		$path=[]; $k=0;
		for($i=$last;$i>=0;$i--) {
			$path[]=array_slice($sites[$i][$k],0,2);
			if($i) $k=$parents[$i][$k];
		}
		$path=array_reverse($path);
		for($pass=0;$pass<2;$pass++) {
			$rounded=$path;
			for($i=1;$i<count($path)-1;$i++) foreach([0,1] as $axis)
				$rounded[$i][$axis]=.25*($path[$i-1][$axis]+2.*$path[$i][$axis]+$path[$i+1][$axis]);
			$path=$rounded;
		}
		return $path;
	}

	/** Price road length and the cut/fill implied by the Rally grader on the centerline,
	 * both pavement edges and the tapering shoulders. Integrate by meters of road. */
	private function rallyCost(array $path,array $road,bool $startGrid=false,bool $finishGrid=false): \Generator
	{
		$stations=[$path[0]]; $runs=[0.];
		for($i=1;$i<count($path);$i++) {
			[$x,$z]=$path[$i-1]; [$u,$v]=$path[$i]; $run=hypot($u-$x,$v-$z);
			if($run<.01) continue;
			$count=max(1,(int)ceil($run/24.));
			for($j=1;$j<=$count;$j++) {
				$stations[]=[$x+($u-$x)*$j/$count,$z+($v-$z)*$j/$count];
				$runs[]=$run/$count;
			}
		}
		$end=array_key_last($stations);
		if($end===0) return [INF,INF];
		$raw=[];
		foreach($stations as $i=>$point) {
			$raw[]=max($this->sea+2.,$this->height(...$point));
			if(($i&31)===0) yield;
		}
		// Duplicate endpoints to apply the road grade limit through the first and last real span.
		$deck=JourneyRoad::landingProfile([$stations[0],...$stations,$stations[$end]],[$raw[0],...$raw,$raw[$end]],$startGrid,$finishGrid);
		$half=.5*$road['width']; $shoulder=$half+.5*$road['shoulder'];
		$score=$peak=0.;
		$offsets=[[-$shoulder,.125],[-$half,.25],[0.,.25],[$half,.25],[$shoulder,.125]];
		foreach($stations as $i=>[$x,$z]) {
			[$a,$b]=$stations[max(0,$i-1)]; [$u,$v]=$stations[min($end,$i+1)];
			$run=max(.01,hypot($u-$a,$v-$b)); $nx=($v-$b)/$run; $nz=($a-$u)/$run;
			$y=$deck[$i+1]; $local=0.;
			foreach($offsets as [$offset,$weight]) {
				$depth=abs($y-$this->height($x+$offset*$nx,$z+$offset*$nz));
				$peak=max($peak,$depth);
				$local+=$weight*self::excavationCost($depth);
			}
			$score+=.5*($runs[$i]+($runs[$i+1]??0.))*(self::DISTANCE_COST+$local);
			if(($i&15)===0) yield;
		}
		// The grid and runout continue level past the two real gates. Via pins have no such extension.
		foreach([[0,1,$startGrid],[$end,$end-1,$finishGrid]] as [$i,$j,$extend]) {
			if(!$extend) continue;
			[$x,$z]=$stations[$i]; [$u,$v]=$stations[$j];
			$len=max(.01,hypot($x-$u,$z-$v)); $dx=($x-$u)/$len; $dz=($z-$v)/$len;
			for($step=1;$step<=3;$step++) {
				$d=RallyStage::RUNOUT*$step/3.;
				$depth=abs($deck[$i+1]-$this->height($x+$d*$dx,$z+$d*$dz));
				$score+=RallyStage::RUNOUT/3.*self::excavationCost($depth);
				$peak=max($peak,$depth);
			}
		}
		// A single extreme cross-section counts even when the rest of its route is cheap.
		return [$score+$road['width']*self::excavationCost($peak),$peak];
	}

	// Negligible grading is cheap. Deep sections grow quadratically expensive.
	private static function excavationCost(float $depth): float
	{
		$excess=max(0.,$depth-1.);
		return .18*$excess+.065*$excess*$excess;
	}

	/** Bound a driveable elevation from both ends of the proposed road. Measure the
	 * resulting cut or fill over the pavement width, including between survey stations. */
	private function earthworks(array $path,float $verge=self::VERGE): \Generator
	{
		$rows=$low=$high=[]; $risk=[]; $score=$peak=0.;
		for($i=1;$i<count($path);$i++) {
			[$a,$b]=$path[$i-1]; [$x,$z]=$path[$i];
			$dx=$x-$a; $dz=$z-$b; $run=hypot($dx,$dz);
			$n=max(1,(int)ceil($run/36.)); $ds=$run/$n;
			$nx=-$verge*$dz/max(.01,$run); $nz=$verge*$dx/max(.01,$run);
			for($j=$i===1 ? 0 : 1;$j<=$n;$j++) {
				$px=$a+$dx*$j/$n; $pz=$b+$dz*$j/$n;
				$h=$this->height($px,$pz);
				$left=$this->height($px+$nx,$pz+$nz); $right=$this->height($px-$nx,$pz-$nz);
				$deck=max($this->sea+6.,$h); $k=count($rows); $cap=self::TARGET_GRADE*$ds;
				$low[]=$k ? min($deck,$low[$k-1]+$cap) : $deck;
				$high[]=$k ? max($deck,$high[$k-1]-$cap) : $deck;
				$rows[]=[$i,$ds,$h,min($h,$left,$right),max($h,$left,$right)];
			}
			yield;
		}
		for($k=count($rows)-1;$k>=0;$k--) {
			[$i,$ds,$h,$a,$b]=$rows[$k];
			if(isset($rows[$k+1])) {
				$cap=self::TARGET_GRADE*$rows[$k+1][1];
				$low[$k]=min($low[$k],$low[$k+1]+$cap);
				$high[$k]=max($high[$k],$high[$k+1]-$cap);
			}
			$deck=.5*($low[$k]+$high[$k]);
			$error=max($deck-$a,$b-$deck);
			// Open water deliberately uses a raised causeway. Charge it to candidates,
			// but only trigger the hillside search on exposed ground.
			if($h >= $this->sea) $risk[$i]=max($risk[$i]??0.,$error);
			$peak=max($peak,$error);
			if($k) $score+=$ds*(1.+.035*max(0.,$error-3.)**2);
			if(($k&63)===0) yield;
		}
		return [$risk,$score,$peak];
	}

	/** A possible overlap with a retained stretch (including the other side of the
	 * overlook) keeps the original road. Include the full pavement width. */
	private static function clearOfRoad(array $path,int $a,int $b,array $proposed): \Generator
	{
		for($j=1;$j<count($proposed);$j++) {
			[$x,$z]=$proposed[$j-1]; [$u,$v]=$proposed[$j];
			$left=min($x,$u)-JourneyRoad::WIDTH; $right=max($x,$u)+JourneyRoad::WIDTH;
			$bottom=min($z,$v)-JourneyRoad::WIDTH; $top=max($z,$v)+JourneyRoad::WIDTH;
			for($i=1;$i<count($path);$i++) {
				if(($i&255)===0) yield;
				if($i>=$a && $i<=$b+1) continue;
				[$x1,$z1]=$path[$i-1]; [$x2,$z2]=$path[$i];
				if(max($x1,$x2)>$left && min($x1,$x2)<$right
					&& max($z1,$z2)>$bottom && min($z1,$z2)<$top) return false;
			}
			yield;
		}
		return true;
	}

	/** Give bad dry stretches room to traverse a hillside in either direction. Leave
	 * good pavement, the overlook and fork landings in place. */
	private function detours(array $path,float $minX,float $maxX,?float $divider,int $side,?int $overlook): \Generator
	{
		[$risk]=yield from $this->earthworks($path);
		$last=count($path)-1; $windows=[];
		$start=0;
		foreach(array_unique([$overlook??$last,$last]) as $end) {
			for($i=$start+1;$i<=$end;$i++) {
				if(($risk[$i]??0.)<self::DETOUR_ERROR) continue;
				$a=max($start,$i-6); $b=min($end,$i+6);
				for($j=$i+1;$j<=$b && $b<$end && $b<$a+48;$j++) {
					if(($risk[$j]??0.)>=self::DETOUR_ERROR) $b=min($j+6,$end,$a+48);
				}
				if($b-$a>=4) $windows[]=[$a,$b];
				$i=$start=$b;
			}
			$start=$end;
		}
		// Work backwards so each original window keeps its indices.
		foreach(array_reverse($windows) as [$a,$b]) {
			[$x,$z]=$path[$a]; [$u,$v]=$path[$b];
			$run=hypot($u-$x,$v-$z);
			if($run<180.) continue;
			$proposed=yield from $this->contourCrossing($path[$a],$path[$b],min(16,(int)ceil($run/110.)),$minX,$maxX,$divider,$side);
			if(!$proposed) continue;
			// Preserve direction at the splice. A detour doubling back into the incoming
			// pavement would be impossible to follow even with an excellent grade.
			foreach([[$a,$a-1,1],[$b,$b+1,count($proposed)-2]] as [$join,$outside,$inside]) {
				if(!isset($path[$outside])) continue;
				[$x,$z]=$path[$join]; [$u,$v]=$path[$outside]; [$p,$q]=$proposed[$inside];
				if(($x-$u)*($p-$x)+($z-$v)*($q-$z)<.1*hypot($x-$u,$z-$v)*hypot($p-$x,$q-$z)) continue 2;
			}
			$start=max(0,$a-4);
			$before=array_slice($path,$start,$a-$start); $after=array_slice($path,$b+1,4);
			[, $oldCost,$oldPeak]=yield from $this->earthworks(array_slice($path,$start,$b-$start+1+count($after)));
			[, $cost,$peak]=yield from $this->earthworks([...$before,...$proposed,...$after]);
			if($cost>=.9*$oldCost || $peak>$oldPeak) continue;
			if(!(yield from self::clearOfRoad($path,$a,$b,$proposed))) continue;
			array_splice($path,$a,$b-$a+1,$proposed);
		}
		return $path;
	}

	/** Remove a fold where offset contour stations double back into the pavement they just left.
	 * Then round the remaining bends within half a road width of their surveyed stations. */
	private static function roundPass(array $path): \Generator
	{
		$width=JourneyRoad::WIDTH;
		for($i=0;$i<count($path)-2;$i++) {
			$length=0.; $fold=null;
			for($j=$i+1;$j<count($path);$j++) {
				$length+=hypot($path[$j][0]-$path[$j-1][0],$path[$j][1]-$path[$j-1][1]);
				if($length>18.*$width) break;
				$d=hypot($path[$j][0]-$path[$i][0],$path[$j][1]-$path[$i][1]);
				if($d<2.5*$width && $length>3.*$d+2.*$width) $fold=$j;
			}
			if($fold!==null) array_splice($path,$i+1,$fold-$i-1);
			if(($i&31)===0) yield;
		}
		return yield from self::evenKnots($path,$width);
	}

	private static function evenKnots(array $path,float $width): \Generator
	{
		// Fit at even distances. A spline through alternating long and short survey steps
		// overshoots on the short side of a bend, sometimes folding back into a tire track.
		$stations=[0.];
		for($i=1;$i<count($path);$i++) $stations[]=$stations[$i-1]+hypot(
			$path[$i][0]-$path[$i-1][0],$path[$i][1]-$path[$i-1][1]);
		$total=end($stations); $count=max(1,(int)ceil($total/$width)); $segment=1;
		$knots=[$path[0]];
		for($i=1;$i<$count;$i++) {
			$d=$total*$i/$count;
			while($stations[$segment]<$d) $segment++;
			$f=($d-$stations[$segment-1])/($stations[$segment]-$stations[$segment-1]);
			[$x,$z]=$path[$segment-1]; [$u,$v]=$path[$segment];
			$knots[]=[$x+($u-$x)*$f,$z+($v-$z)*$f];
			if(($i&63)===0) yield;
		}
		$knots[]=end($path);
		for($pass=0;$pass<2;$pass++) {
			$rounded=$knots;
			for($i=1;$i<$count;$i++) foreach([0,1] as $axis)
				$rounded[$i][$axis]=.25*($knots[$i-1][$axis]+2.*$knots[$i][$axis]+$knots[$i+1][$axis]);
			$knots=$rounded;
		}
		return $knots;
	}

	/** Retain the scenic waypoint as a fixed tie while looking for gentler climbs. */
	public function route(array $guide,bool $freeStart=false,bool $scenic=false,?float $divider=null,
		?array &$view=null,bool $sharedApproach=false,bool $canyonEntrance=false): \Generator
	{
		$this->mountainPass=false;
		[$from]=$guide[0]; [$to,$endZ]=$guide[array_key_last($guide)];
		$overlook=$view=null;
		if($scenic) {
			[$west,$east]=yield from $this->crossing($guide,$freeStart,$divider,$sharedApproach,$canyonEntrance);
			$path=yield from $this->refine($west);
			$overlook=array_key_last($path); $view=$path[$overlook];
			$tail=yield from $this->refine($east);
			$path=[...$path,...array_slice($tail,1)];
		} else $path=yield from $this->refine($guide);
		$path=yield from $this->detours($path,$from,$to,$divider,$endZ<0 ? -1 : 1,$overlook);
		if($this->mountainPass) {
			$path=yield from self::roundPass($path);
			if($view!==null) {
				$nearest=INF;
				foreach($path as $p) {
					$d=hypot($p[0]-$view[0],$p[1]-$view[1]);
					if($d<$nearest) { $nearest=$d; $overlook=$p; }
				}
				$view=$overlook;
			}
		}
		$this->cache=[];
		return $path;
	}
}
