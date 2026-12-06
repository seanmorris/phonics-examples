<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Landscape;

/** Contact between the two simulated circuit cars. Both use the same chassis mass and dimensions. */
final class CarContact
{
	private const HALF = [Car::BODY_HALF_WIDTH, Car::BODY_HEIGHT/2, (Car::BODY_FRONT+Car::BODY_REAR)/2];
	private const BOUNCE = .12, FRICTION = .32;
	// Inverse moments per unit mass. Pitch and roll match the four-wheel suspension.
	private const INVERSE_INERTIA = [.64, 12/(4*(self::HALF[0]**2 + self::HALF[2]**2)), 2.7];
	private array $yawRate = [0.,0.];
	private ?int $steadyBody = null;
	private float $rubTime = 0.;
	private ?float $touchGap = null;
	private ?int $follower = null;

	/** Keep a recorded collision from counting as a fresh steal when control resumes mid-contact. */
	public function motion(): array
	{
		return [...$this->yawRate,$this->touchGap ?? -1.,$this->steadyBody ?? -1];
	}

	public function resume(array $state): void
	{
		[$this->yawRate[0],$this->yawRate[1],$gap,$steady] = $state;
		$this->touchGap = $gap < 0. ? null : $gap;
		$this->steadyBody = $steady < 0. ? null : (int)$steady;
	}

	/** Which car trails during sustained body contact. The first car keeps its line when level. */
	public function rubbingFollower(array $first, array $second): ?int
	{
		if($this->touchGap !== 0. || $this->rubTime < .22
			|| $first['motion'] !== 'driving' || $second['motion'] !== 'driving'
			|| cos($first['yaw']-$second['yaw']) < .5) return null;

		if($this->follower !== null) return $this->follower;
		// Pick once per bout, so small changes of heading or position cannot make both lift.
		$dx = $first['x']-$second['x']; $dz = $first['z']-$second['z'];
		$ahead = $dx*(sin($first['yaw'])+sin($second['yaw'])) + $dz*(cos($first['yaw'])+cos($second['yaw']));
		return $this->follower = $ahead < -.8 ? 0 : 1;
	}

	private static function dot(array $a, array $b): float { return $a[0]*$b[0]+$a[1]*$b[1]+$a[2]*$b[2]; }

	private static function offset(array $p, array $v, float $scale): array
	{
		return [$p[0]+$scale*$v[0],$p[1]+$scale*$v[1],$p[2]+$scale*$v[2]];
	}

	private static function cross(array $a, array $b): array
	{
		return [$a[1]*$b[2]-$a[2]*$b[1],$a[2]*$b[0]-$a[0]*$b[2],$a[0]*$b[1]-$a[1]*$b[0]];
	}

	private static function center(array $pose,array $axes): array
	{
		$p = [$pose['x'],$pose['y'],$pose['z']];
		return self::offset(self::offset($p,$axes[1],self::HALF[1]),$axes[2],(Car::BODY_FRONT-Car::BODY_REAR)/2);
	}

	private static function radius(array $axes,array $direction): float
	{
		return self::HALF[0]*abs(self::dot($axes[0],$direction)) + self::HALF[1]*abs(self::dot($axes[1],$direction))
			+ self::HALF[2]*abs(self::dot($axes[2],$direction));
	}

	/** A car-width gap along either chassis's axes makes the next delivery hit a fresh steal. */
	private static function clearForNextSteal(array $first,array $second): bool
	{
		$a = array_chunk(VehicleModel::basis($first),3);
		$b = array_chunk(VehicleModel::basis($second),3);
		$between = self::offset(self::center($second,$b),self::center($first,$a),-1.);
		foreach([...$a,...$b] as $axis) {
			$gap = abs(self::dot($between,$axis))-self::radius($a,$axis)-self::radius($b,$axis);
			if($gap >= 2*Car::BODY_HALF_WIDTH) return true;
		}
		return false;
	}

	/** Closest point to $near on the supporting face, edge or corner normal to $direction. */
	private static function support(array $center,array $axes,array $direction,array $near): array
	{
		$point = $center;
		$local = self::offset($near,$center,-1.);
		foreach($axes as $i=>$axis) {
			$d = self::dot($direction,$axis);
			$extent = self::HALF[$i];
			$along = abs($d) > 1e-6 ? ($d <=> 0)*$extent : max(-$extent,min($extent,self::dot($local,$axis)));
			$point = self::offset($point,$axis,$along);
		}
		return $point;
	}

	/** Swept separating axes catch oblique and opposing cars even if the two end poses are clear. */
	private static function sweep(array $from,array $to): ?array
	{
		$axes = $centers = $travel = [];
		foreach($to as $i=>$pose) {
			$axes[$i] = array_chunk(VehicleModel::basis($pose),3);
			$centers[$i] = self::center($from[$i],array_chunk(VehicleModel::basis($from[$i]),3));
			$end = self::center($pose,$axes[$i]);
			$travel[$i] = self::offset($end,$centers[$i],-1.);
		}
		$separation = self::offset($centers[1],$centers[0],-1.);
		$relative = self::offset($travel[1],$travel[0],-1.);
		$directions = [...$axes[0],...$axes[1]];
		foreach($axes[0] as $a) foreach($axes[1] as $b) $directions[] = self::cross($a,$b);
		$entry = -INF; $exit = 1.; $minimum = INF;
		$entryNormal = $overlapNormal = null;
		foreach($directions as $axis) {
			$length = sqrt(self::dot($axis,$axis));
			if($length < 1e-7) continue;
			$n = [$axis[0]/$length,$axis[1]/$length,$axis[2]/$length];
			$r = self::radius($axes[0],$n)+self::radius($axes[1],$n);
			$d = self::dot($separation,$n); $v = self::dot($relative,$n);
			$depth = $r-abs($d);
			if($depth < $minimum) {
				$minimum = $depth;
				$overlapNormal = $d >= 0. ? $n : [-$n[0],-$n[1],-$n[2]];
			}
			if(abs($v) < 1e-9) {
				if($depth < 0.) return null;
				continue;
			}
			$t0 = (-$r-$d)/$v; $t1 = ($r-$d)/$v;
			$first = min($t0,$t1);
			if($first > $entry) {
				$entry = $first;
				$entryNormal = $v < 0. ? $n : [-$n[0],-$n[1],-$n[2]];
			}
			$exit = min($exit,max($t0,$t1));
			if($exit < max(0.,$entry)) return null;
		}
		$t = max(0.,$entry);
		$n = $entry > 0. ? $entryNormal : $overlapNormal;
		$opposite = [-$n[0],-$n[1],-$n[2]];
		$a = self::offset($centers[0],$travel[0],$t);
		$b = self::offset($centers[1],$travel[1],$t);
		$mid = self::offset($a,self::offset($b,$a,-1.),.5);
		// A face-to-face strike acts through the middle of their overlap. A corner strike acts at that corner.
		for($pass=0;$pass<2;$pass++) {
			$pa = self::support($a,$axes[0],$n,$mid);
			$pb = self::support($b,$axes[1],$opposite,$pa);
			$mid = self::support($a,$axes[0],$n,$pb);
		}
		$point = self::offset($mid,self::offset($pb,$mid,-1.),.5);
		$arms = [];
		foreach([$a,$b] as $i=>$center) {
			$mass = self::offset($center,$axes[$i][1],Car::CENTER_OF_MASS_HEIGHT-self::HALF[1]);
			$mass = self::offset($mass,$axes[$i][2],-(Car::BODY_FRONT-Car::BODY_REAR)/2);
			$arms[] = self::offset($point,$mass,-1.);
		}
		$depth = self::radius($axes[0],$n)+self::radius($axes[1],$n)-self::dot(self::offset($separation,$relative,1.),$n);
		return [$n,$arms,$depth,$t];
	}

	/** Recover world momentum from the same complete pose and motion that the demo system resumes. */
	private static function body(Car $car,array $pose,float $spin,float $steerRate): array
	{
		$m = $car->motion();
		$tumble = count($m)>=26;
		$yaw = $pose['yaw']; $s = sin($yaw); $c = cos($yaw);
		if($tumble) {
			[$ahead,$up,$pitchRate,$rollRate,$side] = array_slice($m,20,5);
			$v = [$s*$ahead+$c*$side,$up,$c*$ahead-$s*$side];
		} else {
			$horizontal = $pose['speed']*cos($m[0]);
			$heading = $yaw-$pose['drift'];
			[$up,$pitchRate,$rollRate] = array_slice($m,15,3);
			$v = [sin($heading)*$horizontal,$up,cos($heading)*$horizontal];
		}
		// Positive pitch lifts the nose and positive roll lowers the right sill.
		$cp = cos($pose['pitch']);
		$axes = [[-$c,0.,$s],[0.,1.,0.],[-$s*$cp,-sin($pose['pitch']),-$c*$cp]];
		return ['v'=>$v,'rates'=>[$pitchRate,$spin+$steerRate,$rollRate],'axes'=>$axes,'m'=>$m,'tumble'=>$tumble];
	}

	private static function contactVelocity(array $body,array $arm): array
	{
		$v = $body['v'];
		foreach($body['axes'] as $k=>$axis)
			$v = self::offset($v,self::cross($axis,$arm),$body['rates'][$k]);
		return $v;
	}

	/** Apply one equal-and-opposite impulse, including the moment around each car's own center of mass. */
	private static function impulse(array &$bodies,array $arms,array $direction,float $delta,float $limit): float
	{
		$inverseMass = 2.; $torque = [];
		foreach($bodies as $i=>$body) {
			$moment = self::cross($arms[$i],$direction);
			foreach($body['axes'] as $k=>$axis) {
				$lever = self::dot($moment,$axis);
				$torque[$i][$k] = $lever*self::INVERSE_INERTIA[$k];
				$inverseMass += $lever*$torque[$i][$k];
			}
		}
		$j = min($limit,$delta/$inverseMass);
		foreach($bodies as $i=>&$body) {
			$signed = $i===0 ? -$j : $j;
			$body['v'] = self::offset($body['v'],$direction,$signed);
			foreach($torque[$i] as $k=>$moment) $body['rates'][$k] += $signed*$moment;
		}
		return $j;
	}

	/** Keep separation and spin constrained by the same solid posts and world edge as ordinary driving. */
	private static function fit(array $pose,array $shift,float $turn,Landscape $land,array $posts): array
	{
		$edge = $land->recipe()['worldSize']/2-2.6;
		$fraction = 1.;
		for($i=0;$i<9;$i++) {
			$p = $pose;
			$p['x'] = max(-$edge,min($edge,$p['x']+$fraction*$shift[0]));
			$p['y'] += $fraction*$shift[1];
			$p['z'] = max(-$edge,min($edge,$p['z']+$fraction*$shift[2]));
			$p['yaw'] += $fraction*$turn;
			foreach($posts as $post) {
				if(abs($p['x']-$post[0])>3.+1.5*$post[2] || abs($p['z']-$post[1])>3.+1.5*$post[2]
					|| $p['y']+Car::BODY_HEIGHT <= $post[5] || $p['y'] >= $post[6]) continue;
				if(Car::penetration($p['x'],$p['z'],$p['yaw'],$post)!==null) { $fraction *= .5; continue 2; }
			}
			return $p;
		}
		return $pose;
	}

	private static function write(Car $car,array $p,array $body,Landscape $land,float $water,bool $wakeWreck): void
	{
		[$vx,$up,$vz] = $body['v'];
		[$pitchRate,,$rollRate] = $body['rates'];
		$m = $body['m'];
		$s = sin($p['yaw']); $c = cos($p['yaw']);
		$ahead = $vx*$s+$vz*$c; $side = $vx*$c-$vz*$s;
		if($body['tumble']) {
			array_splice($m,20,5,[$ahead,$up,$pitchRate,$rollRate,$side]);
			if($wakeWreck) {
				$m[25] = 0.; // Time spent at rest on the ground.
				$m[2] = 0.;  // Righting delay.
			}
			$p['speed'] = $ahead;
		} else {
			// A nearly sideways hit has no meaningful gear direction. Keep the previous sign through that band.
			$backward = abs($ahead)<.1*abs($side) ? $p['speed']<0. : $ahead<0.;
			$sign = $backward ? -1. : 1.;
			$p['speed'] = $sign*hypot($ahead,$side)/max(.1,cos($m[0]));
			$p['drift'] = ($ahead==0. && $side==0.) ? 0. : atan2(-$sign*$side,$sign*$ahead);
			[$m[15],$m[16],$m[17]] = [$up,$pitchRate,$rollRate];
			$m[19] = 0; // Wake the springs, retaining wheel travel and drivetrain state.
		}
		// The tire contacts emitted earlier in this tick still produce dust and skid marks.
		$dust = $car->dustContacts;
		$skids = $car->skidContacts;
		$car->resume($p,$m,$land,$water);
		$car->dustContacts = $dust;
		$car->skidContacts = $skids;
	}

	/** Resolve both already-integrated cars before checkpoint scoring, camera following and pose capture. */
	public function step(Car $a,array $a0,array $a1,Car $b,array $b0,array $b1,float $dt,Landscape $land,float $water,array $posts, ?\Closure $onFirstTouch = null): bool
	{
		$before = [$a0,$b0]; $after = [$a1,$b1];
		$near = true;
		foreach($after as $i=>$p) {
			if($before[$i]['recoveries']!==$p['recoveries'] || $p['roadHold']>0.) {
				$this->yawRate[$i] = 0.;
				$near = false; // Skip the relocated body's sweep, but let the other car keep spinning.
			}
		}
		if($dt<=0.) return false;
		foreach(['x','y','z'] as $k) {
			if(max($a0[$k],$a1[$k])+6. < min($b0[$k],$b1[$k]) || max($b0[$k],$b1[$k])+6. < min($a0[$k],$a1[$k])) { $near=false; break; }
		}
		$hit = $near ? self::sweep($before,$after) : null;
		// The solver separates bodies on impact. Count brief gaps between actual touches,
		// but never count the free yaw that a single impact can leave behind.
		if($this->touchGap !== null) {
			$this->touchGap += $dt;
			$clear = !$near || $this->touchGap > .15;
			if($this->steadyBody !== null) {
				// A jolt can open a narrow gap for many ticks while the same two cars trade paint.
				// On a swept hit, check the approach so a genuinely separate second hit counts immediately.
				$clear = $hit === null ? self::clearForNextSteal($a1,$b1)
					: ($hit[3] > 0. && self::clearForNextSteal($a0,$b0));
			}
			if($clear) {
				$this->touchGap = $this->steadyBody = null;
				$this->rubTime = 0.;
				$this->follower = null;
			}
		}
		if($hit !== null) {
			if($this->touchGap === null) $this->steadyBody = $onFirstTouch?->__invoke($hit[3]);
			$this->rubTime += $this->touchGap ?? 0.;
			$this->touchGap = 0.;
		}
		if(!$hit && $this->yawRate===[0.,0.]) return false;
		$steerRates = $bodies = [];
		foreach([$a,$b] as $i=>$car) {
			$angle = $after[$i]['yaw']-$before[$i]['yaw'];
			$steerRates[$i] = atan2(sin($angle),cos($angle))/$dt;
			$bodies[] = self::body($car,$after[$i],$this->yawRate[$i],$steerRates[$i]);
		}
		$shift = [[0.,0.,0.],[0.,0.,0.]];
		$impacted = false;
		if($hit) {
			[$normal,$arms,$depth,$fraction] = $hit;
			$remaining = (1.-$fraction)*$dt;
			$relative = static fn(array $bodies): array => self::offset(self::contactVelocity($bodies[1],$arms[1]),self::contactVelocity($bodies[0],$arms[0]),-1.);
			$closing = -self::dot($relative($bodies),$normal);
			if($closing > 0.) {
				$initial = [$bodies[0]['v'],$bodies[1]['v']];
				$j = self::impulse($bodies,$arms,$normal,$closing*(1.+($closing>1. ? self::BOUNCE : 0.)),INF);
				$v = $relative($bodies);
				$tangent = self::offset($v,$normal,-self::dot($v,$normal));
				$slip = sqrt(self::dot($tangent,$tangent));
				if($slip > .0001) self::impulse($bodies,$arms,[-$tangent[0]/$slip,-$tangent[1]/$slip,-$tangent[2]/$slip],$slip,self::FRICTION*$j);
				// Integrate the velocity changes only over the part of the step after contact.
				foreach($bodies as $i=>$body) $shift[$i] = self::offset($shift[$i],self::offset($body['v'],$initial[$i],-1.),$remaining);
				$depth -= self::dot(self::offset($shift[1],$shift[0],-1.),$normal);
				$impacted = true;
			}
			if($depth > 0.) {
				foreach([-.5,.5] as $i=>$share) $shift[$i] = self::offset($shift[$i],$normal,$share*($depth+.0001));
				$impacted = true;
			}
		}
		$changed = false;
		foreach([$a,$b] as $i=>$car) {
			if(!$impacted && $after[$i]['motion']==='overturned') $this->yawRate[$i] = 0.;
			if(!$impacted && $this->yawRate[$i]===0.) continue;
			// The driver who stole the box keeps most steering authority throughout this contact.
			// Both cars still receive the collision's linear impulse.
			if($hit && $this->steadyBody === $i) {
				$bodies[$i]['rates'][0] *= .12;
				$bodies[$i]['rates'][1] = $steerRates[$i] + .12*($bodies[$i]['rates'][1]-$steerRates[$i]);
				$bodies[$i]['rates'][2] *= .12;
			}
			$spin = $bodies[$i]['rates'][1]-$steerRates[$i];
			$turn = $hit ? $this->yawRate[$i]*($dt-$remaining)+$spin*$remaining : $spin*$dt;
			$p = self::fit($after[$i],$shift[$i],$turn,$land,$posts);
			// A resting wreck also has ground friction, even with all four tires off the ground.
			$resting = $bodies[$i]['tumble'] && $bodies[$i]['m'][25]>0.;
			$grip = $resting ? 1. : $p['wheelContacts']/4;
			$this->yawRate[$i] = abs($spin)<.008 ? 0. : $spin*exp(-$dt*(.12+4.5*$grip));
			self::write($car,$p,$bodies[$i],$land,$water,$impacted || abs($spin)>=CarTumble::REST_ANGULAR_SPEED);
			$changed = true;
		}
		return $changed;
	}
}
