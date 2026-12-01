<?php
declare(strict_types=1);
namespace TerrainPhonics;

use Phonics\Render\Program;

/**
 * Northern lights: three curtains of light, 70 to 330 kilometers up, whose lower edges are heavy, slack strings.
 *
 * Each curtain is a string of 512 points simulated on the GPU: tension, a weak spring back to a resting path, light
 * damping and slow travelling pushes, so folds take tens of seconds to roll along it. The resting paths morph between
 * crossing the sky and snaking off over the northern horizon, and the nearest arc drifts overhead every five minutes
 * or so. Nothing of the simulation is read back: the vertex shader draws a smooth curve through the points.
 *
 * Light goes to two half-resolution layers, split by distance, and each is blurred: a sheet a few kilometers thick
 * spans a degree or two up close, so near light is softened much more than far. `composite()` then adds the light
 * over the sky. A display cycles through quiet, growth, a surge and a pulsing recovery about every 12 minutes.
 *
 * Positions are in kilometers relative to the eye, and only directions reach the screen, so the eye's own height and
 * the landscape's size make no difference. The simulation runs on its own clock, fed by the scene's time.
 */
final class AuroraRenderer
{
	private const POINTS = 512, SMOOTH = 4, PATH_STEP = .25, CYCLE = 720., WARM_UP = 150., SUBSTEP = 1. / 30.;
	private const NEAR_END = 600., FAR_START = 700., NEAR_BLUR = 11., FAR_BLUR = 3.;
	/** The panorama of the sky that water reflects: 1024 pixels around, 256 from the horizon to the zenith. */
	private const MAP_WIDTH = 1024, MAP_HEIGHT = 256;

	/**
	 * The curtains: where each rests, its length and placement in kilometers, how bright it is and how hard the
	 * pushes swing it, how far it turns off past the eye and how fast it morphs, and whether it runs the other way.
	 * The first one drifts overhead now and then.
	 */
	private const CURTAINS = [
		['distance' => 100., 'length' => 2600., 'offset' => 0., 'gain' => 1.3, 'push' => 3.5, 'turn' => .85, 'phase' => 0.,
			'period' => 260., 'mirror' => 0., 'overhead' => ['period' => 300., 'window' => .3, 'span' => 140., 'offset' => 235.]],
		['distance' => 180., 'length' => 3200., 'offset' => -300., 'gain' => .45, 'push' => 1.8, 'turn' => 1., 'phase' => 2.2,
			'period' => 340., 'mirror' => 1.],
		['distance' => 500., 'length' => 4200., 'offset' => 400., 'gain' => .3, 'push' => 1.2, 'turn' => .75, 'phase' => 4.1,
			'period' => 420., 'mirror' => 0.],
	];

	/** @var array<string,Program> */
	private array $programs = [];
	/** @var array<string,array{texture:int,framebuffer:int,width:int,height:int}> */
	private array $targets = [];
	/** @var list<array{texture:int,framebuffer:int,width:int,height:int}> State ping-pong, scan ping-pong, paths. */
	private array $state = [], $scan = [], $paths = [];
	/** @var list<float> The time each of the three path textures describes. */
	private array $pathTimes = [0., 0., 0.];
	/** @var list<\Closure> Passes building the next path, spread over the frames before it is needed. */
	private array $queue = [];
	/** @var list<int> */
	private array $strips = [], $vao = [];
	private int $noise = 0, $stripFramebuffer = 0, $lightFramebuffer = 0, $columns = 0;
	private string $size = '';
	private float $time = 0., $rayTime = 0.;
	private ?float $sceneTime = null;
	private bool $closed = false, $ready = false;

	/**
	 * Step the curtains to the scene's time and draw their light into the blurred layers.
	 *
	 * Call before the frame's own drawing starts: it binds its own framebuffers and returns to the one bound before.
	 *
	 * @param Camera $camera Camera defining the viewpoint and projection.
	 * @param int $width Render target width in pixels.
	 * @param int $height Render target height in pixels.
	 * @param float $time Scene time in seconds; a jump backward or a long pause steps nothing.
	 * @param bool $reflect Whether to draw the panorama water reflects, from `reflection()`.
	 * @return void No value.
	 */
	public function prepare(Camera $camera, int $width, int $height, float $time, bool $reflect = false): void
	{
		if($this->closed) return;

		$parent = glGetIntegerv(GL_FRAMEBUFFER_BINDING);
		$parent = is_array($parent) ? (int)$parent[0] : $parent;
		$bound = $this->bindings(7);
		glDisable(GL_DEPTH_TEST);
		glDisable(GL_CULL_FACE);
		glDisable(GL_SCISSOR_TEST);
		glDisable(GL_BLEND);
		glBindVertexArray(0);

		if(!$this->ready) $this->create();

		$this->resize($width, $height);
		$dt = $this->sceneTime === null ? 0. : max(0., min(.05, $time - $this->sceneTime));
		$this->sceneTime = $time;
		$this->advance($dt);
		$this->draw($camera, $width, $height, $reflect);

		glBindFramebuffer(GL_FRAMEBUFFER, $parent);
		$this->restoreBindings($bound);
	}

	/**
	 * Read the 2D textures bound on the first units: the scene leaves some bound across frames.
	 *
	 * @param int $units How many units, from the first.
	 * @return list<int> Texture name per unit.
	 */
	private function bindings(int $units): array
	{
		$bound = [];

		for($i = 0; $i < $units; $i++)
		{
			glActiveTexture(GL_TEXTURE0 + $i);
			$name = glGetIntegerv(GL_TEXTURE_BINDING_2D);
			$bound[] = is_array($name) ? (int)$name[0] : $name;
		}

		return $bound;
	}

	/**
	 * Put back the textures `bindings()` read, leaving the first unit active.
	 *
	 * @param list<int> $bound Texture name per unit.
	 * @return void No value.
	 */
	private function restoreBindings(array $bound): void
	{
		for($i = count($bound) - 1; $i >= 0; $i--)
		{
			glActiveTexture(GL_TEXTURE0 + $i);
			glBindTexture(GL_TEXTURE_2D, $bound[$i]);
		}
	}

	/**
	 * Add the aurora's light over the sky.
	 *
	 * The caller sets a less-or-equal depth test with depth writes off: the pass sits on the far plane, so the land
	 * and anything else already drawn hide it.
	 *
	 * @param float $visibility Night visibility times the display's strength; zero draws nothing.
	 * @param float $skyDim Share of the sky's own light hidden behind the brightest aurora, from 0 to 1.
	 * @param float $warmth How far the green leans toward yellow-green, from 0 to 1.
	 * @return void No value.
	 */
	public function composite(float $visibility, float $skyDim = 0., float $warmth = 0.): void
	{
		if($this->closed || !$this->ready || $visibility <= 0.) return;

		$bound = $this->bindings(2);
		$p = $this->programs['composite'];
		$p->use();
		glActiveTexture(GL_TEXTURE0);
		glBindTexture(GL_TEXTURE_2D, $this->targets['light0']['texture']);
		glUniform1i($p->location('uLight'), 0);
		glActiveTexture(GL_TEXTURE1);
		glBindTexture(GL_TEXTURE_2D, $this->targets['quarter1']['texture']);
		glUniform1i($p->location('uNear'), 1);
		glActiveTexture(GL_TEXTURE0);
		glUniform1f($p->location('uVisibility'), $visibility);
		glUniform1f($p->location('uSkyDim'), $skyDim);
		glUniform1f($p->location('uWarmth'), $warmth);
		glEnable(GL_BLEND);
		glBlendFuncSeparate(GL_ONE, GL_ONE_MINUS_SRC_ALPHA, GL_ZERO, GL_ONE);
		glBindVertexArray($this->vao[0]);
		glDrawArrays(GL_TRIANGLES, 0, 3);
		glBlendFuncSeparate(GL_SRC_ALPHA, GL_ONE_MINUS_SRC_ALPHA, GL_ONE, GL_ONE_MINUS_SRC_ALPHA);
		$this->restoreBindings($bound);
	}

	/**
	 * The panorama of the aurora's light that water reflects, drawn by the last `prepare()` asked to reflect.
	 *
	 * Azimuth runs across it with north in the middle and south at both edges, so it repeats across; elevation runs
	 * up from the horizon at the bottom to the zenith at the top. Its light is in the units `composite()` maps.
	 *
	 * @return int GL texture name, or zero before the first reflecting frame.
	 */
	public function reflection(): int
	{
		return $this->ready ? ($this->targets['map']['texture'] ?? 0) : 0;
	}

	/**
	 * Release every GL object for good.
	 *
	 * @return void No value.
	 */
	public function close(): void
	{
		if($this->closed) return;

		$this->closed = true;
		$this->release();
	}

	/** Compile the programs, allocate the simulation and the noise table, and let the folds develop. */
	private function create(): void
	{
		$root = dirname(__DIR__) . '/shaders/';
		$this->columns = min(16384, (int)glGetIntegerv(GL_MAX_TEXTURE_SIZE));
		$tokens = [
			'{{CURTAINS}}' => (string)count(self::CURTAINS), '{{COLUMNS_MINUS_1}}' => (string)($this->columns - 1),
			'{{COLUMNS}}' => (string)$this->columns, '{{NEAR_END}}' => sprintf('%.1f', self::NEAR_END),
			'{{FAR_START}}' => sprintf('%.1f', self::FAR_START), '{{CURL_SPEED}}' => '2.000', '{{CURL_WIDTH}}' => '30.000',
			'{{CURL_TURN}}' => '1.400', '{{SPRING}}' => '0.004000', '{{DAMPING}}' => '0.050000',
		];
		$read = fn(string $name): string => strtr(file_get_contents($root . $name), $tokens);
		$pass = $read('aurora-pass.vert');

		foreach(['step','steps','scan','nearest','place','columns','blur'] as $name)
		$this->programs[$name] = new Program($pass, $read("aurora-$name.frag"));

		$this->programs['curtain'] = new Program($read('aurora.vert'), $read('aurora.frag'));
		$map = static fn(string $source): string => preg_replace('/^#version 300 es\n/', "#version 300 es\n#define SKY_MAP\n", $source);
		$this->programs['map'] = new Program($map($read('aurora.vert')), $map($read('aurora.frag')));
		$this->programs['composite'] = new Program($read('aurora-composite.vert'), $read('aurora-composite.frag'));

		$n = count(self::CURTAINS);
		$this->state = [$this->target(self::POINTS, $n, GL_RGBA32F), $this->target(self::POINTS, $n, GL_RGBA32F)];
		$this->scan = [$this->target(self::POINTS, $n, GL_RGBA32F), $this->target(self::POINTS, $n, GL_RGBA32F)];
		$this->targets['nearest'] = $this->target(1, $n, GL_RGBA32F);
		$this->paths = [];

		for($i = 0; $i < 3; $i++) $this->paths[] = $this->target(self::POINTS, $n, GL_RGBA32F);

		foreach([...$this->state, ...$this->scan] as $target)
		{
			glBindFramebuffer(GL_FRAMEBUFFER, $target['framebuffer']);
			glClearColor(0, 0, 0, 0);
			glClear(GL_COLOR_BUFFER_BIT);
		}

		// Random values come from a table of 4096 instead of a sine per lookup. A float generator, so 32-bit PHP
		// makes the same table.
		$values = [];
		$seed = 2463534242.;

		for($i = 0; $i < 4096; $i++)
		{
			$seed = fmod($seed * 16807., 2147483647.);
			$values[] = $seed / 2147483647.;
		}

		$ids = [];
		glGenTextures(1, $ids);
		$this->noise = $ids[0];
		glBindTexture(GL_TEXTURE_2D, $this->noise);
		glTexStorage2D(GL_TEXTURE_2D, 1, GL_R32F, 4096, 1);
		glTexSubImage2D(GL_TEXTURE_2D, 0, 0, 0, 4096, 1, GL_RED, GL_FLOAT, pack('f*', ...$values));
		$this->filter(GL_NEAREST);

		// The column strips: what varies only along each curtain and with time, worked out once per frame.
		$this->strips = [];
		glGenTextures(3, $this->strips);

		foreach($this->strips as $strip)
		{
			glBindTexture(GL_TEXTURE_2D, $strip);
			glTexStorage2D(GL_TEXTURE_2D, 1, GL_RGBA16F, $this->columns, $n);
			$this->filter(GL_LINEAR);
		}

		$ids = [];
		glGenFramebuffers(1, $ids);
		$this->stripFramebuffer = $ids[0];
		glBindFramebuffer(GL_FRAMEBUFFER, $this->stripFramebuffer);

		foreach($this->strips as $i => $strip)
		glFramebufferTexture2D(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0 + $i, GL_TEXTURE_2D, $strip, 0);

		glDrawBuffers(3, [GL_COLOR_ATTACHMENT0, GL_COLOR_ATTACHMENT1, GL_COLOR_ATTACHMENT2]);

		if(glCheckFramebufferStatus(GL_FRAMEBUFFER) !== GL_FRAMEBUFFER_COMPLETE)
		throw new \RuntimeException('Aurora column strips are not renderable');

		$this->vao = [];
		glGenVertexArrays(1, $this->vao);

		foreach(['step','steps','place'] as $name) $this->curtainUniforms($this->programs[$name]);

		$p = $this->programs['step'];
		$p->use();
		glUniform1f($p->location('uFold'), 1.2);
		$this->ready = true;

		// Let the folds develop before the first frame.
		for($t = self::SUBSTEP; $t <= self::WARM_UP; $t += self::SUBSTEP)
		{
			$this->time = $t;
			$this->step(self::SUBSTEP);
		}

		$this->rayTime = 0.;

		foreach([-1, 0, 1] as $offset)
		{
			$this->queuePath($this->time + $offset * self::PATH_STEP);
			$this->rotate();
		}
	}

	/**
	 * Allocate a float texture and a framebuffer drawing into it.
	 *
	 * @return array{texture:int,framebuffer:int,width:int,height:int}
	 */
	private function target(int $width, int $height, int $format): array
	{
		$texture = $framebuffer = [];
		glGenTextures(1, $texture);
		glBindTexture(GL_TEXTURE_2D, $texture[0]);
		glTexStorage2D(GL_TEXTURE_2D, 1, $format, $width, $height);
		$this->filter($format === GL_RGBA32F ? GL_NEAREST : GL_LINEAR);
		glGenFramebuffers(1, $framebuffer);
		glBindFramebuffer(GL_FRAMEBUFFER, $framebuffer[0]);
		glFramebufferTexture2D(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_TEXTURE_2D, $texture[0], 0);

		if(glCheckFramebufferStatus(GL_FRAMEBUFFER) !== GL_FRAMEBUFFER_COMPLETE)
		{
			glDeleteFramebuffers(1, $framebuffer);
			glDeleteTextures(1, $texture);
			throw new \RuntimeException('Aurora target is not renderable');
		}

		return ['texture' => $texture[0], 'framebuffer' => $framebuffer[0], 'width' => $width, 'height' => $height];
	}

	/** Set the bound texture's filter, clamped at its edges. */
	private function filter(int $filter): void
	{
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, $filter);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, $filter);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, GL_CLAMP_TO_EDGE);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_T, GL_CLAMP_TO_EDGE);
	}

	/** Give a simulation program each curtain's fixed values. */
	private function curtainUniforms(Program $p): void
	{
		$p->use();

		foreach(['spacing','length','distance','push','seed','offset','turn','phase','period','mirror'] as $key)
		{
			$values = [];

			foreach(self::CURTAINS as $n => $c)
			$values[] = match($key) {
				'spacing' => $c['length'] / (self::POINTS - 1),
				'seed' => 1.7 * $n + .3,
				default => $c[$key],
			};

			glUniform1fv($p->location('u' . ucfirst($key) . '[0]'), count($values), $values);
		}
	}

	/** Make the light layers match the render target: half its size, and a quarter for the near light's blur. */
	private function resize(int $width, int $height): void
	{
		$size = $width . 'x' . $height;

		if($size === $this->size) return;

		$this->releaseLight();
		$this->size = $size;
		$w = (int)ceil($width / 2);
		$h = (int)ceil($height / 2);

		foreach(['light0' => [$w, $h], 'light1' => [$w, $h], 'near' => [$w, $h],
			'quarter0' => [(int)ceil($w / 2), (int)ceil($h / 2)], 'quarter1' => [(int)ceil($w / 2), (int)ceil($h / 2)]]
			as $name => [$tw, $th])
		$this->targets[$name] = $this->target($tw, $th, GL_R11F_G11F_B10F);

		// Far light and near light from one draw, through two outputs.
		$ids = [];
		glGenFramebuffers(1, $ids);
		$this->lightFramebuffer = $ids[0];
		glBindFramebuffer(GL_FRAMEBUFFER, $this->lightFramebuffer);
		glFramebufferTexture2D(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_TEXTURE_2D, $this->targets['light0']['texture'], 0);
		glFramebufferTexture2D(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT1, GL_TEXTURE_2D, $this->targets['near']['texture'], 0);
		glDrawBuffers(2, [GL_COLOR_ATTACHMENT0, GL_COLOR_ATTACHMENT1]);

		if(glCheckFramebufferStatus(GL_FRAMEBUFFER) !== GL_FRAMEBUFFER_COMPLETE)
		throw new \RuntimeException('Aurora light layers are not renderable');
	}

	/** Run the simulation forward in steps of at most a thirtieth of a second. */
	private function advance(float $dt): void
	{
		$pieces = (int)ceil($dt / self::SUBSTEP);

		for($n = 0; $n < $pieces; $n++)
		{
			$this->time += $dt / $pieces;
			// Rays drift faster when the display is active; their own clock keeps the motion smooth as the pace changes.
			$this->rayTime += $dt / $pieces * (.5 + .8 * $this->activity($this->time)[0]);

			while($this->time >= $this->pathTimes[1]) $this->rotate();

			$this->step($dt / $pieces);
		}

		// Spread the next path's passes over the frames left before it is needed.
		$framesLeft = $dt > 0. ? ($this->pathTimes[1] - $this->time) / $dt : 1.;
		$this->runQueued((int)ceil(count($this->queue) / max(1., $framesLeft)));
	}

	/** One step of every string: read one state texture, write the other. */
	private function step(float $dt): void
	{
		$p = $this->programs['step'];
		$p->use();
		glUniform1i($p->location('uState'), 0);
		glUniform1f($p->location('uTime'), $this->time);
		glUniform1f($p->location('uDt'), $dt);
		$walls = [];

		foreach(self::CURTAINS as $c)
		{
			// The wall that keeps a resting curtain from swinging too close stands only while it rests more than
			// 60 kilometers away.
			$distance = $this->restDistance($c, $this->time);
			$walls[] = $distance > 60. ? -.3 * $distance : -1e9;
		}

		glUniform1fv($p->location('uWallAt[0]'), count($walls), $walls);
		$this->run($this->state[1], $this->state[0]['texture']);
		$this->state = [$this->state[1], $this->state[0]];
	}

	/** Draw a full-target triangle into a simulation target, reading one texture on unit 0. */
	private function run(array $target, ?int $source = null): void
	{
		glBindFramebuffer(GL_FRAMEBUFFER, $target['framebuffer']);
		glViewport(0, 0, $target['width'], $target['height']);
		glActiveTexture(GL_TEXTURE0);

		if($source !== null) glBindTexture(GL_TEXTURE_2D, $source);

		glDrawArrays(GL_TRIANGLES, 0, 3);
	}

	/**
	 * Queue the passes that build the resting path for time t into the third path texture: each point's step
	 * along the path, a running sum over the steps in nine doublings, the nearest point, then the placed path.
	 */
	private function queuePath(float $t): void
	{
		$this->queue = [function() use($t): void {
			$p = $this->programs['steps'];
			$p->use();
			glUniform1f($p->location('uTime'), $t);
			glUniform1f($p->location('uForm'), -1.);
			$this->run($this->scan[0]);
		}];

		for($reach = 1; $reach < self::POINTS; $reach *= 2)
		$this->queue[] = function() use($reach): void {
			$p = $this->programs['scan'];
			$p->use();
			glUniform1i($p->location('uSource'), 0);
			glUniform1i($p->location('uReach'), $reach);
			$this->run($this->scan[1], $this->scan[0]['texture']);
			$this->scan = [$this->scan[1], $this->scan[0]];
		};

		$this->queue[] = function(): void {
			$p = $this->programs['nearest'];
			$p->use();
			glUniform1i($p->location('uSource'), 0);
			$this->run($this->targets['nearest'], $this->scan[0]['texture']);
		};

		$this->queue[] = function() use($t): void {
			$p = $this->programs['place'];
			$p->use();
			glUniform1i($p->location('uSource'), 0);
			glUniform1i($p->location('uNearest'), 1);
			$distances = array_map(fn(array $c): float => $this->restDistance($c, $t), self::CURTAINS);
			glUniform1fv($p->location('uDistance[0]'), count($distances), $distances);
			glActiveTexture(GL_TEXTURE1);
			glBindTexture(GL_TEXTURE_2D, $this->targets['nearest']['texture']);
			$this->run($this->paths[2], $this->scan[0]['texture']);
			$this->pathTimes[2] = $t;
		};
	}

	/** Run up to this many queued path passes. */
	private function runQueued(int $count): void
	{
		while($count-- > 0 && $this->queue) array_shift($this->queue)();
	}

	/** Once time passes the second path, the third takes its place and the next one starts building. */
	private function rotate(): void
	{
		$this->runQueued(PHP_INT_MAX);
		$this->paths = [$this->paths[1], $this->paths[2], $this->paths[0]];
		$this->pathTimes = [$this->pathTimes[1], $this->pathTimes[2], $this->pathTimes[0]];
		$this->queuePath($this->pathTimes[1] + self::PATH_STEP);
	}

	/**
	 * Where a curtain rests. The near arc drifts in now and then, crosses straight overhead to about 40 kilometers
	 * south of the eye, and drifts back out: one smooth pass of about a minute and a half every five minutes.
	 */
	private function restDistance(array $c, float $t): float
	{
		$o = $c['overhead'] ?? null;

		if($o === null) return $c['distance'];

		$raw = ($t + $o['offset']) / $o['period'];
		$into = ($raw - floor($raw) - (.5 - $o['window'] / 2)) / $o['window'];
		$bump = $into > 0. && $into < 1. ? .5 - .5 * cos(2 * M_PI * $into) : 0.;

		return $c['distance'] - $o['span'] * $bump;
	}

	/**
	 * The display's activity, in a rough cycle of about 12 minutes that varies a little each time: quiet and dim, a
	 * slow build over a few minutes, a surge within about 30 seconds, then a recovery of several minutes in which it
	 * breaks into pulsing patches.
	 *
	 * @return array{0:float,1:float} Activity, about 0.3 quiet to 1.6 at a surge's peak, and how far into recovery
	 * it is, from 0 to 1.
	 */
	private function activity(float $t): array
	{
		$shifted = $t + 66.;
		$index = floor($shifted / self::CYCLE);
		$into = $shifted / self::CYCLE - $index;
		$hash = static function(float $x): float {
			$v = sin($x * 12.9898 + 78.233) * 43758.5453;

			return $v - floor($v);
		};
		$ease = static function(float $a, float $b, float $x): float {
			$k = max(0., min(1., ($x - $a) / ($b - $a)));

			return $k * $k * (3. - 2. * $k);
		};
		$peak = 1.2 + .5 * $hash($index);
		$quiet = .2 + .1 * $hash($index + 5.);
		$level = $quiet + (.6 - $quiet) * $ease(.35, .6, $into);
		$level += ($peak - .6) * $ease(.6, .64, $into);
		$level -= ($level - $quiet) * $ease(.72, 1., $into);
		$recovery = $ease(.7, .78, $into) * (1. - $ease(.92, 1., $into));

		return [$level, $recovery];
	}

	/**
	 * Fill the column strips, draw the curtains into the two light layers and, for water, into the panorama, and
	 * blur the light layers.
	 */
	private function draw(Camera $camera, int $width, int $height, bool $reflect): void
	{
		[$level, $recovery] = $this->activity($this->time);
		$n = count(self::CURTAINS);
		$seeds = $lengths = [];

		foreach(self::CURTAINS as $i => $c)
		{
			$seeds[] = 1.7 * $i + .3;
			$lengths[] = $c['length'];
		}

		glActiveTexture(GL_TEXTURE3);
		glBindTexture(GL_TEXTURE_2D, $this->noise);

		$p = $this->programs['columns'];
		$p->use();
		glBindFramebuffer(GL_FRAMEBUFFER, $this->stripFramebuffer);
		glViewport(0, 0, $this->columns, $n);
		glUniform1f($p->location('uTime'), $this->time);
		glUniform1f($p->location('uRayTime'), $this->rayTime);
		glUniform1f($p->location('uActivity'), $level);
		glUniform1f($p->location('uRecovery'), $recovery);
		glUniform1fv($p->location('uSeeds[0]'), $n, $seeds);
		glUniform1fv($p->location('uLengths[0]'), $n, $lengths);
		glUniform1i($p->location('uNoise'), 3);
		glBindVertexArray($this->vao[0]);
		glDrawArrays(GL_TRIANGLES, 0, 3);

		foreach($this->strips as $i => $strip)
		{
			glActiveTexture(GL_TEXTURE4 + $i);
			glBindTexture(GL_TEXTURE_2D, $strip);
		}

		glActiveTexture(GL_TEXTURE0);
		glBindTexture(GL_TEXTURE_2D, $this->paths[0]['texture']);
		glActiveTexture(GL_TEXTURE1);
		glBindTexture(GL_TEXTURE_2D, $this->paths[1]['texture']);
		glActiveTexture(GL_TEXTURE2);
		glBindTexture(GL_TEXTURE_2D, $this->state[0]['texture']);
		glEnable(GL_BLEND);
		glBlendFunc(GL_ONE, GL_ONE);

		$light = $this->targets['light0'];
		glBindFramebuffer(GL_FRAMEBUFFER, $this->lightFramebuffer);
		glViewport(0, 0, $light['width'], $light['height']);
		glClearColor(0, 0, 0, 0);
		glClear(GL_COLOR_BUFFER_BIT);
		$this->curtains($this->programs['curtain'], $camera->viewProjection($width, $height), $level, $recovery, $seeds);

		if($reflect)
		{
			$map = $this->targets['map'] ??= $this->target(self::MAP_WIDTH, self::MAP_HEIGHT, GL_R11F_G11F_B10F);
			// Azimuth repeats around the panorama.
			glBindTexture(GL_TEXTURE_2D, $map['texture']);
			glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, GL_REPEAT);
			glBindTexture(GL_TEXTURE_2D, $this->state[0]['texture']);
			glBindFramebuffer(GL_FRAMEBUFFER, $map['framebuffer']);
			glViewport(0, 0, $map['width'], $map['height']);
			glClear(GL_COLOR_BUFFER_BIT);
			$p = $this->programs['map'];
			$p->use();
			glUniform2f($p->location('uMapSize'), $map['width'], $map['height']);
			$this->curtains($p, null, $level, $recovery, $seeds);
		}

		glDisable(GL_BLEND);

		// Far light: across then down, about three screen pixels, so distant rays stay separate strands. Near light:
		// shrink to quarter resolution first, one read averaging each 2 by 2 block, then blur across and down
		// between neighboring texels, which the paired reads need; about eleven screen pixels.
		$p = $this->programs['blur'];
		$p->use();
		glActiveTexture(GL_TEXTURE0);
		glUniform1i($p->location('uSource'), 0);
		$t = $this->targets;
		$nearRadius = min(16, (int)ceil(3 * self::NEAR_BLUR / 4));

		foreach([
			[$t['light0'], $t['light1'], [1, 0], self::FAR_BLUR / 2, 6],
			[$t['light1'], $t['light0'], [0, 1], self::FAR_BLUR / 2, 6],
			[$t['near'], $t['quarter1'], [0, 0], self::NEAR_BLUR / 4, 0],
			[$t['quarter1'], $t['quarter0'], [1, 0], self::NEAR_BLUR / 4, $nearRadius],
			[$t['quarter0'], $t['quarter1'], [0, 1], self::NEAR_BLUR / 4, $nearRadius],
		] as [$from, $to, $direction, $sigma, $radius])
		{
			glUniform1f($p->location('uSigma'), $sigma);
			glUniform1i($p->location('uRadius'), $radius);
			glUniform2f($p->location('uTarget'), $to['width'], $to['height']);
			glUniform2f($p->location('uStep'), $direction[0], $direction[1]);
			$this->run($to, $from['texture']);
		}
	}

	/**
	 * Draw every curtain with one of the two curtain programs; the textures it reads are already bound.
	 *
	 * @param Program $p The screen program, or the panorama program.
	 * @param ?array $matrix Eye-relative view and projection for the screen program; null for the panorama.
	 * @param float $level Display activity.
	 * @param float $recovery How far into recovery the display is.
	 * @param list<float> $seeds Each curtain's seed.
	 * @return void No value.
	 */
	private function curtains(Program $p, ?array $matrix, float $level, float $recovery, array $seeds): void
	{
		$p->use();

		foreach($this->strips as $i => $strip) glUniform1i($p->location("uColumns$i"), 4 + $i);

		glUniform1i($p->location('uPathA'), 0);
		glUniform1i($p->location('uPathB'), 1);
		glUniform1i($p->location('uState'), 2);
		glUniform1i($p->location('uNoise'), 3);

		if($matrix !== null) glUniformMatrix4fv($p->location('uViewProjection'), 1, false, $matrix);

		glUniform1f($p->location('uTime'), $this->time);
		glUniform1f($p->location('uActivity'), $level);
		glUniform1f($p->location('uRecovery'), $recovery);
		glUniform1f($p->location('uRayTime'), $this->rayTime);
		$span = $this->pathTimes[1] - $this->pathTimes[0];
		glUniform1f($p->location('uBlend'), $span > 0. ? max(0., min(1., ($this->time - $this->pathTimes[0]) / $span)) : 1.);
		glUniform1i($p->location('uCount'), self::POINTS);
		glUniform1i($p->location('uSmooth'), self::SMOOTH);
		$drawn = (self::POINTS - 1) * self::SMOOTH + 1;

		foreach(self::CURTAINS as $i => $c)
		{
			glUniform1f($p->location('uSeed'), $seeds[$i]);
			glUniform1f($p->location('uGain'), $c['gain'] * .35);
			glUniform1i($p->location('uRow'), $i);
			glUniform1f($p->location('uSpacing'), $c['length'] / (self::POINTS - 1));
			glUniform1f($p->location('uLength'), $c['length']);
			glDrawArrays(GL_TRIANGLE_STRIP, 0, $drawn * 2);
		}
	}

	/** Delete the light layers, which follow the render target's size. */
	private function releaseLight(): void
	{
		foreach(['light0','light1','near','quarter0','quarter1'] as $name)
		{
			if(!isset($this->targets[$name])) continue;

			glDeleteFramebuffers(1, [$this->targets[$name]['framebuffer']]);
			glDeleteTextures(1, [$this->targets[$name]['texture']]);
			unset($this->targets[$name]);
		}

		if($this->lightFramebuffer) glDeleteFramebuffers(1, [$this->lightFramebuffer]);

		$this->lightFramebuffer = 0;
		$this->size = '';
	}

	/** Delete everything. */
	private function release(): void
	{
		$this->releaseLight();

		foreach($this->programs as $program) $program->close();

		foreach([...$this->state, ...$this->scan, ...$this->paths, ...array_values($this->targets)] as $target)
		{
			glDeleteFramebuffers(1, [$target['framebuffer']]);
			glDeleteTextures(1, [$target['texture']]);
		}

		if($this->strips) glDeleteTextures(3, $this->strips);

		if($this->noise) glDeleteTextures(1, [$this->noise]);

		if($this->stripFramebuffer) glDeleteFramebuffers(1, [$this->stripFramebuffer]);

		if($this->vao) glDeleteVertexArrays(1, $this->vao);

		$this->programs = $this->targets = $this->state = $this->scan = $this->paths = $this->strips = $this->vao = [];
		$this->queue = [];
		$this->noise = $this->stripFramebuffer = 0;
		$this->ready = false;
	}
}
