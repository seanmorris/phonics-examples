<?php
declare(strict_types=1);
namespace TerrainSandbox;

use Phonics\Render\Program;
use TerrainPhonics\{Camera, Landscape};

/**
 * The fine spray that cars lift from a wet road, hanging behind each one as a low mist.
 *
 * Every car driving fast enough on wet pavement leaves pairs of soft puffs behind its rear wheels. A puff stays
 * where it was left, apart from the short way the air behind the car drags it along. It rises a little, spreads,
 * sways from side to side and thins away. All of them are drawn in one call, each as a flat patch facing the eye.
 * No mist is drawn within a set distance of the eye: the driver's own spray never covers the view, and no large
 * patch is ever drawn across the screen.
 */
final class RoadMist
{
	/** Bytes that describe one puff. */
	private const STRIDE = 44;
	/** Seconds between the pairs of puffs a car leaves, at full and at economical detail. */
	private const INTERVAL = .035, SPARSE = .07;
	/** How much of what lies behind it a car's whole trail hides: the puffs in the air share this out between them. */
	private const DENSITY = 6.;
	/** A car farther from the eye than this many meters raises none: its mist would cover a few pixels. */
	private const REACH = 350.;
	/** Meters a second below which tires lift no spray, and the further speed over which they come to lift all. */
	private const SLOWEST = 8., FULL = 27.;

	private const VERTEX = <<<'GLSL'
		#version 300 es
		layout(location=0) in vec2 corner;
		// Where and when a puff left the car: X, height and Z in meters, and the mist's clock in seconds.
		layout(location=1) in vec4 born;
		// The car's speed east and south in meters a second, its heading, and the puff's place across the car.
		layout(location=2) in vec4 carried;
		// How long the puff lasts in seconds, how strong it is, and a number from 0 to 1 that is its own.
		layout(location=3) in vec3 kind;
		uniform mat4 viewProjection;
		uniform vec3 eye, sun, shade, sunlight, lamp;
		uniform vec2 projectionScale;
		// The clock, how high the mist rises, the distance from the eye within which none is drawn, one puff's opacity.
		uniform vec4 look;
		out vec2 disk;
		out float opacity, seed;
		out vec3 light;
		void main() {
			float age = look.x - born.w, life = age / kind.x;
			gl_Position = vec4(2., 2., 2., 1.);
			if (age < 0. || life >= 1.) return;
			float own = kind.z, other = fract(kind.z * 7.31 + .17);
			vec3 p = born.xyz;
			// The air behind a car is dragged along with it and soon stops: a puff travels on a tenth of a second
			// of the car's speed, then hangs.
			p.xz += carried.xy * .1 * (1. - exp(-2.5 * age));
			// It spreads across the road and sways as the air behind the car tumbles.
			float sway = .38 * sin(look.x * (1.3 + 2. * own) + 40. * own) + .2 * sin(look.x * (2.9 + 3. * other) + 68. * own);
			p.xz += vec2(cos(carried.z), -sin(carried.z)) * (.9 * carried.w + sway) * life;
			p.y += look.y * (1. - exp(-2.2 * life)) * (.3 + .7 * own);
			vec3 from = p - eye;
			float range = length(from);
			opacity = look.w * kind.y * pow(1. - life, 1.3) * smoothstep(0., .035, age)
				* smoothstep(look.z, 1.5 * look.z + .01, range);
			if (opacity < .003) return;
			// Mist scatters light forward, so it brightens a little when the eye looks through it toward the sun.
			// At night the tail lamps of the car that raised it redden what is just behind them.
			float glow = pow(max(dot(from / range, sun), 0.), 5.);
			light = shade + sunlight * (.08 + .3 * glow) + lamp * exp(-.25 * age * length(carried.xy));
			disk = corner;
			seed = 7. * own + other;
			// Wider than it is tall, so the puffs lie together as one low cloud.
			float size = mix(.7, 1.9 + .6 * look.y, sqrt(life));
			vec4 at = viewProjection * vec4(from, 1.);
			at.xy += corner * projectionScale * size * vec2(1., .6);
			gl_Position = at;
		}
		GLSL;

	private const FRAGMENT = <<<'GLSL'
		#version 300 es
		precision mediump float;
		in vec2 disk;
		in float opacity, seed;
		in vec3 light;
		out vec4 color;
		void main() {
			// Each puff is ragged instead of a round ball, and thins toward its foot so it leaves no line on the road.
			float ragged = .7 + .6 * (.5 + .5 * sin(5.3 * disk.x + seed) * sin(4.1 * disk.y - 1.7 * seed));
			float a = min(1., opacity * pow(max(0., 1. - dot(disk, disk)), 1.6) * ragged * smoothstep(-1., -.3, disk.y));
			color = vec4(light * a, a);
		}
		GLSL;

	private ?Program $program = null;
	private array $vao = [], $buffers = [];
	/** Puffs still in the air, by the pair they left in: the clock time the pair is gone by, and its bytes. */
	private array $pairs = [];
	/** For each car, the seconds until it leaves its next pair and where it was a frame ago. */
	private array $due = [], $last = [];
	/** For each car: where it last asked about pavement, the answer, the squared distance it holds for, and the land's revision. */
	private array $paved = [];
	private float $clock = 0.;
	private int $count = 0, $serial = 0;
	private bool $stale = false;

	/** Tell whether any mist is in the air. */
	public function active(): bool { return (bool)$this->pairs; }

	/**
	 * Tell how much spray a road this wet gives up.
	 *
	 * @param float $wet The road's wetness from 0 to 1.
	 * @param array $controls The weather's controls.
	 * @return float From 0 for none, to 1 on a soaked road, and past 1 when the mist is turned up.
	 */
	public static function strength(float $wet, array $controls): float
	{
		return $controls['mist'] / 100. * max(0., min(1., ($wet - .15) / .45));
	}

	/**
	 * Age the mist and let every car that is lifting spray leave more.
	 *
	 * @param float $seconds Seconds since the last frame.
	 * @param array $cars The cars to follow, by any name that stays the same from frame to frame: each one's
	 * X, height, Z, heading, pitch, speed and motion, as Car::state() gives them.
	 * @param Landscape $land The land, asked whether a car is on pavement.
	 * @param float $wet The road's wetness from 0 to 1.
	 * @param array $controls The weather's controls.
	 * @param array $eye The eye's position in meters.
	 * @param bool $economical Whether to leave fewer, denser puffs.
	 * @return void No value.
	 */
	public function step(float $seconds, array $cars, Landscape $land, float $wet, array $controls, array $eye, bool $economical): void
	{
		$seconds = max(0., min(.1, $seconds));
		$this->clock += $seconds;

		foreach($this->pairs as $key => [$until])
		if($this->clock >= $until)
		{
			unset($this->pairs[$key]);
			$this->stale = true;
		}

		// With nothing in the air the clock starts over, so it never grows past what a 32-bit number holds finely.
		if(!$this->pairs && $this->clock > 600.) $this->clock = 0.;

		$strength = self::strength($wet, $controls);
		$interval = $economical ? self::SPARSE : self::INTERVAL;
		$before = $this->last;
		$this->last = [];

		foreach($cars as $name => $pose)
		{
			$this->last[$name] = [$pose['x'], $pose['z']];
			$wait = max(0., ($this->due[$name] ?? 0.) - $seconds);
			$moved = isset($before[$name]) ? hypot($pose['x'] - $before[$name][0], $pose['z'] - $before[$name][1]) : 0.;
			// A pose that does not say how fast its car is going is timed over the frame.
			$pose['speed'] ??= $seconds > 0. ? $moved / $seconds : 0.;
			$speed = abs($pose['speed']);

			// A car put somewhere else between frames, as a replay being wound does, leaves nothing on the way.
			if($wait <= 1.e-6 && $strength > .01 && $speed >= self::SLOWEST && ($pose['motion'] ?? 'driving') === 'driving'
				&& $moved <= 4. + 3. * $speed * max($seconds, 1. / 60)
				&& hypot($pose['x'] - $eye[0], $pose['z'] - $eye[2]) <= self::REACH
			)
			{
				$wait = $interval;

				// Asking the landscape is slow, so each car keeps its answer until it has moved as far as it holds for.
				$known = $this->paved[$name] ?? null;

				if($known === null || $known[4] !== $land->revision()
					|| ($pose['x'] - $known[0]) ** 2 + ($pose['z'] - $known[1]) ** 2 >= $known[3]
				)
				{
					[$on, $reach] = Car::pavementAt($land, $pose['x'], $pose['z']);
					$this->paved[$name] = $known = [$pose['x'], $pose['z'], $on, $reach * $reach, $land->revision()];
				}

				if($known[2]) $this->leave($pose, $speed, $strength, $controls['mistSeconds']);
			}

			$this->due[$name] = $wait;
		}

		$this->due = array_intersect_key($this->due, $this->last);
		$this->paved = array_intersect_key($this->paved, $this->last);
	}

	/** Leave one pair of puffs behind a car's rear wheels. */
	private function leave(array $pose, float $speed, float $strength, float $life): void
	{
		$sin = sin($pose['yaw']);
		$cos = cos($pose['yaw']);
		$way = $pose['speed'] < 0. ? -1. : 1.;
		// Faster tires lift more water: nothing below about 18 miles an hour, all of it by about 80.
		$strength *= min(1., ($speed - self::SLOWEST) / self::FULL) ** 1.5;
		$bytes = '';
		$longest = 0.;

		for($i = 0; $i < 2; $i++)
		{
			$n = ++$this->serial;
			$own = fmod($n * .6180339887, 1.);
			$second = fmod($n * .7548776662, 1.);
			$third = fmod($n * .5698402910, 1.);
			// Just behind the tail, anywhere across the car's width.
			$behind = $way * (1.9 + 1.3 * $second);
			$across = ($third - .5) * 1.9;
			$lasts = $life * (.65 + .7 * $second);
			$longest = max($longest, $lasts);
			// A car's height is that of its middle, half a meter up, and the road behind it lies along its pitch.
			$bytes .= pack('g*'
				, $pose['x'] - $behind * $sin + $across * $cos
				, $pose['y'] - .2 + .3 * $own - $behind * sin($pose['pitch'] ?? 0.)
				, $pose['z'] - $behind * $cos - $across * $sin
				, $this->clock
				, $pose['speed'] * $sin, $pose['speed'] * $cos, $pose['yaw'], $across
				, $lasts, $strength, $own
			);
		}

		$this->pairs[] = [$this->clock + $longest, $bytes];
		$this->stale = true;
	}

	/**
	 * Draw the mist over the finished scene.
	 *
	 * @param Camera $camera The eye.
	 * @param int $width Width of the picture in pixels.
	 * @param int $height Height of the picture in pixels.
	 * @param array $air The atmosphere's uniforms, read for the sun's direction and how far night has fallen.
	 * @param array $controls The weather's controls.
	 * @param bool $economical Whether the puffs were left sparsely, and so are each drawn denser.
	 * @return void No value.
	 */
	public function draw(Camera $camera, int $width, int $height, array $air, array $controls, bool $economical): void
	{
		if(!$this->pairs) return;

		if(!$this->program)
		{
			$this->program = new Program(self::VERTEX, self::FRAGMENT);
			glGenVertexArrays(1, $this->vao);
			glGenBuffers(2, $this->buffers);
			glBindVertexArray($this->vao[0]);
			glBindBuffer(GL_ARRAY_BUFFER, $this->buffers[0]);
			glBufferData(GL_ARRAY_BUFFER, 48, pack('g*', -1, -1, 1, -1, 1, 1, -1, -1, 1, 1, -1, 1), GL_STATIC_DRAW);
			glEnableVertexAttribArray(0);
			glVertexAttribPointer(0, 2, GL_FLOAT, false, 8, 0);
			glBindBuffer(GL_ARRAY_BUFFER, $this->buffers[1]);

			foreach([[4, 0], [4, 16], [3, 32]] as $i => [$size, $offset])
			{
				glEnableVertexAttribArray($i + 1);
				glVertexAttribPointer($i + 1, $size, GL_FLOAT, false, self::STRIDE, $offset);
				glVertexAttribDivisor($i + 1, 1);
			}

			$this->stale = true;
		}

		glBindVertexArray($this->vao[0]);

		if($this->stale)
		{
			$bytes = implode('', array_column($this->pairs, 1));
			$this->count = intdiv(strlen($bytes), self::STRIDE);
			glBindBuffer(GL_ARRAY_BUFFER, $this->buffers[1]);
			glBufferData(GL_ARRAY_BUFFER, strlen($bytes), $bytes, GL_DYNAMIC_DRAW);
			$this->stale = false;
		}

		$p = $this->program;
		$p->use();
		$focal = 1. / tan($camera->fov / 2);
		$night = $air['nightVisibility'];
		$sun = $air['sunDirection'];
		// Cloud keeps the sun off the mist, and under heavy cloud the whole scene is darker.
		$cover = $controls['coverage'] / 100.;
		$day = (1. - $night) * (1. - .3 * $cover);
		$lit = (1. - $night) * (1. - $cover) * max(0., min(1., ($sun[1] + .04) / .1));
		glUniform2f($p->location('projectionScale'), $focal * $height / $width, $focal);
		glUniformMatrix4fv($p->location('viewProjection'), 1, false, $camera->viewProjection($width, $height));
		glUniform3f($p->location('eye'), ...$camera->position);
		glUniform3f($p->location('sun'), ...$sun);
		glUniform3f($p->location('shade'), .03 + .55 * $day, .035 + .585 * $day, .05 + .63 * $day);
		glUniform3f($p->location('sunlight'), $lit, .93 * $lit, .8 * $lit);
		glUniform3f($p->location('lamp'), .27 * $night, .015 * $night, .009 * $night);
		// Fewer puffs are each drawn denser, so a trail looks as thick however many it is made of.
		glUniform4f($p->location('look'), $this->clock, $controls['mistRise'], $controls['mistNear']
			, self::DENSITY * ($economical ? self::SPARSE : self::INTERVAL) / $controls['mistSeconds']);

		// Land, cars and water have already filled the depth buffer, and the mist does not write to it. Its color
		// arrives already multiplied by its opacity.
		glDepthMask(false);
		glEnable(GL_BLEND);
		glBlendFuncSeparate(GL_ONE, GL_ONE_MINUS_SRC_ALPHA, GL_ZERO, GL_ONE);
		glDrawArraysInstanced(GL_TRIANGLES, 0, 6, $this->count);
		glDisable(GL_BLEND);
		glBlendFuncSeparate(GL_SRC_ALPHA, GL_ONE_MINUS_SRC_ALPHA, GL_ONE, GL_ONE_MINUS_SRC_ALPHA);
		glDepthMask(true);
		glBindVertexArray(0);
	}

	/** Free the mist's buffers and shader. */
	public function close(): void
	{
		if(!$this->program) return;

		glDeleteBuffers(2, $this->buffers);
		glDeleteVertexArrays(1, $this->vao);
		$this->program->close();
		$this->program = null;
		$this->vao = $this->buffers = [];
	}
}
