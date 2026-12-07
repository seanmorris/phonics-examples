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
	private const POINTS = 512, PATH_STEP = .25, CYCLE = 720., WARM_UP = 150.;
	/** The strings step 60 times a second of scene time, on ticks counted from time zero. */
	private const TICKS_PER_SECOND = 60;
	/** A jump forward longer than this, or any jump back, starts the strings again from a warm-up. */
	private const LONGEST_CATCH_UP = 10.;
	/** The ray clock's integration step, in seconds. */
	private const RAY_STEP = .5;
	private const NEAR_END = 600., FAR_START = 700., NEAR_BLUR = 11., FAR_BLUR = 3.;
	/**
	 * The blur, in screen pixels, of light from near curtains where they turn edge-on: about the width of a sheet a
	 * few kilometers thick seen from the side a couple of hundred kilometers away. It runs at an eighth of the
	 * screen's resolution.
	 */
	private const EDGE_ON_BLUR = 48.;
	/** Straight pieces drawn between neighboring points of the curve, on screen and in the panorama. */
	private const SCREEN_PIECES = 4, MAP_PIECES = 4;
	/** The panorama of the sky that water reflects: 1024 pixels around, 256 from the horizon to the zenith. */
	private const MAP_WIDTH = 1024, MAP_HEIGHT = 256;
	/**
	 * The panorama's blur in its own pixels. The rays lean, and a thin leaning line drawn this coarsely comes out as a
	 * staircase that the ripples then stretch; blurring as the screen's light is blurred rounds the steps off.
	 */
	private const MAP_BLUR = 1.5;

	/**
	 * The curtains: where each rests, its length and placement in kilometers, how bright it is and how hard the
	 * pushes swing it, how far it turns off past the eye and how fast it morphs, and whether it runs the other way.
	 * The first one drifts overhead now and then.
	 */
	private const CURTAINS = [
		[
			'distance' => 100.
			, 'length' => 2600.
			, 'offset' => 0.
			, 'gain' => 1.3
			, 'push' => 3.5
			, 'turn' => .85
			, 'phase' => 0.
			, 'period' => 260.
			, 'mirror' => 0.
			, 'overhead' => ['period' => 300., 'window' => .3, 'span' => 140., 'offset' => 235.]
		]
		, [
			'distance' => 180.
			, 'length' => 3200.
			, 'offset' => -300.
			, 'gain' => .45
			, 'push' => 1.8
			, 'turn' => 1.
			, 'phase' => 2.2
			, 'period' => 340.
			, 'mirror' => 1.
		]
		, [
			'distance' => 500.
			, 'length' => 4200.
			, 'offset' => 400.
			, 'gain' => .3
			, 'push' => 1.2
			, 'turn' => .75
			, 'phase' => 4.1
			, 'period' => 420.
			, 'mirror' => 0.
		]
	];

	/** @var array<string,Program> */
	private array $programs = [];
	/** @var array<string,array{texture:int,framebuffer:int,width:int,height:int}> */
	private array $targets = [];
	/** @var list<array{texture:int,framebuffer:int,width:int,height:int}> State ping-pong, scan ping-pong. */
	private array $state = [], $scan = [];
	/** @var list<array{layer:int,framebuffer:int,width:int,height:int}> The three layers of the path texture. */
	private array $paths = [];
	/** @var list<float> The time each of the three path layers describes. */
	private array $pathTimes = [0., 0., 0.];
	/** @var list<\Closure> Passes building the next path, spread over the frames before it is needed. */
	private array $queue = [];
	/** @var list<int> */
	private array $vao = [];
	/** Texture arrays: the column strips, one layer for each of their three outputs, and the resting paths. */
	private int $strips = 0, $pathLayers = 0;
	private int $noise = 0, $stripFramebuffer = 0, $lightFramebuffer = 0, $columns = 0;
	private string $size = '';
	/**
	 * Scene time of the strings' last tick, the scene time drawn, and the ray clock. Everything is a function of
	 * scene time alone, so a saved moment reloaded later shows the same display.
	 */
	private float $time = 0., $clock = 0., $rayTime = 0.;
	private int $tick = 0;
	/** @var array<int,float> The ray clock at the start of each activity cycle. */
	private array $rayCycles = [];
	/** @var array{0:int,1:int,2:float} Activity cycle, whole ray steps summed into it, and their sum. */
	private array $raySum = [-1, 0, 0.];
	private bool $closed = false, $ready = false;

	/**
	 * Choose how much the aurora draws.
	 *
	 * @param bool $economical True for the scene's economical detail: light drawn at a quarter of the viewport's
	 * resolution instead of half, no separate blur for far light, edge-on light blurred with the near light instead of
	 * a layer of its own, and a column strip half as long. False draws everything at full detail.
	 * @return void No value.
	 */
	public function __construct(private readonly bool $economical = false)
	{
	}

	/**
	 * Whether this renderer draws at economical detail.
	 *
	 * @return bool True for economical detail.
	 */
	public function economical(): bool { return $this->economical; }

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
		glDisable(GL_DEPTH_TEST);
		glDisable(GL_CULL_FACE);
		glDisable(GL_SCISSOR_TEST);
		glDisable(GL_BLEND);
		glBindVertexArray(0);
		glActiveTexture(GL_TEXTURE0);

		// Without float targets to draw into, the aurora turns itself off rather than stop the scene.
		try
		{
			if(!$this->ready) $this->create();

			$this->resize($width, $height);
		}
		catch(\RuntimeException)
		{
			$this->close();
			glBindFramebuffer(GL_FRAMEBUFFER, $parent);

			return;
		}

		$this->advance(max(0., $time));
		$this->draw($camera, $width, $height, $reflect);

		glBindFramebuffer(GL_FRAMEBUFFER, $parent);
	}

	/**
	 * Add the aurora's light over the sky.
	 *
	 * The caller sets a less-or-equal depth test with depth writes off: the pass sits on the far plane, so the land
	 * and anything else already drawn hide it.
	 *
	 * Like `prepare()`, it uses only texture units 0 and 2 to 5, which the scene binds again for each of its own
	 * programs, and leaves them changed.
	 *
	 * @param float $visibility Night visibility times the display's strength; zero draws nothing.
	 * @param float $skyDim Share of the sky's own light hidden behind the brightest aurora, from 0 to 1.
	 * @param float $warmth How far the green leans toward yellow-green, from 0 to 1.
	 * @return void No value.
	 */
	public function composite(float $visibility, float $skyDim = 0., float $warmth = 0.): void
	{
		if($this->closed || !$this->ready || $visibility <= 0.) return;

		$p = $this->programs['composite'];
		$p->use();
		glActiveTexture(GL_TEXTURE2);
		glBindTexture(GL_TEXTURE_2D, $this->targets['quarter1']['texture']);

		if(!$this->economical)
		{
			glActiveTexture(GL_TEXTURE3);
			glBindTexture(GL_TEXTURE_2D, $this->targets['edgeOn1']['texture']);
		}

		glActiveTexture(GL_TEXTURE0);
		glBindTexture(GL_TEXTURE_2D, $this->targets['light0']['texture']);
		glUniform1f($p->location('uVisibility'), $visibility);
		glUniform1f($p->location('uSkyDim'), $skyDim);
		glUniform1f($p->location('uWarmth'), $warmth);
		glEnable(GL_BLEND);
		glBlendFuncSeparate(GL_ONE, GL_ONE_MINUS_SRC_ALPHA, GL_ZERO, GL_ONE);
		glBindVertexArray($this->vao[0]);
		glDrawArrays(GL_TRIANGLES, 0, 3);
		glBlendFuncSeparate(GL_SRC_ALPHA, GL_ONE_MINUS_SRC_ALPHA, GL_ONE, GL_ONE_MINUS_SRC_ALPHA);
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

	/**
	 * Compile the programs, allocate the simulation and the noise table, and let the folds develop.
	 *
	 * @return void No value.
	 */
	private function create(): void
	{
		$root = dirname(__DIR__) . '/shaders/';
		$this->columns = min($this->economical ? 8192 : 16384, (int)glGetIntegerv(GL_MAX_TEXTURE_SIZE));
		$tokens = [
			'{{CURTAINS}}' => (string)count(self::CURTAINS)
			, '{{COLUMNS_MINUS_1}}' => (string)($this->columns - 1)
			, '{{COLUMNS}}' => (string)$this->columns
			, '{{NEAR_END}}' => sprintf('%.1f', self::NEAR_END)
			, '{{FAR_START}}' => sprintf('%.1f', self::FAR_START)
			, '{{CURL_SPEED}}' => '2.000'
			, '{{CURL_WIDTH}}' => '30.000'
			, '{{CURL_TURN}}' => '1.400'
			, '{{SPRING}}' => '0.004000'
			, '{{DAMPING}}' => '0.050000'
		];

		/**
		 * Expand simulation constants in a shader.
		 *
		 * @param string $name Shader filename relative to the aurora shader directory.
		 * @return string Shader source with its configured dimensions and coefficients.
		 */
		$read = fn(string $name): string => strtr(file_get_contents($root . $name), $tokens);
		$pass = $read('aurora-pass.vert');

		foreach(['step','steps','scan','nearest','place','columns'] as $name)
		$this->programs[$name] = new Program($pass, $read("aurora-$name.frag"));

		// Every blur pass is its own program with its blur compiled in, so drawing it sets no uniforms.
		foreach($this->blurs() as $name => [$sigma, $radius, $direction, $shrink])
		$this->programs[$name] = new Program(
			$pass
			, str_replace(
				'// BLUR'
				, sprintf(
					"#define SIGMA %.4f\n#define RADIUS %d\n#define STEP vec2(%d., %d.)\n"
					, $sigma
					, $radius
					, ...$direction
				) . ($shrink ? "#define SHRINK\n" : '')
				, $read('aurora-blur.frag')
			)
		);

		$this->programs['curtain'] = new Program($read('aurora.vert'), $read('aurora.frag'));

		/**
		 * Enable the panoramic projection in a shader.
		 *
		 * @param string $source Vertex or fragment shader source to compile for the sky map.
		 * @return string Shader source with sky-map projection enabled.
		 */
		$map = static fn(string $source): string => preg_replace(
			'/^#version 300 es\n/'
			, "#version 300 es\n#define SKY_MAP\n"
			, $source
		);

		$this->programs['map'] = new Program($map($read('aurora.vert')), $map($read('aurora.frag')));
		$this->programs['composite'] = new Program($read('aurora-composite.vert'), $read('aurora-composite.frag'));

		$n = count(self::CURTAINS);
		$this->state = [$this->target(self::POINTS, $n, GL_RGBA32F), $this->target(self::POINTS, $n, GL_RGBA32F)];
		$this->scan = [$this->target(self::POINTS, $n, GL_RGBA32F), $this->target(self::POINTS, $n, GL_RGBA32F)];
		$this->targets['nearest'] = $this->target(1, $n, GL_RGBA32F);
		// The resting paths: three layers of one texture, so a curtain reads any two of them from one unit.
		$this->pathLayers = $this->layered(self::POINTS, $n, 3, GL_RGBA32F, GL_NEAREST);
		$this->paths = [];

		for($layer = 0; $layer < 3; $layer++)
		{
			$ids = [];
			glGenFramebuffers(1, $ids);
			glBindFramebuffer(GL_FRAMEBUFFER, $ids[0]);
			glFramebufferTextureLayer(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, $this->pathLayers, 0, $layer);
			$this->paths[] = ['layer' => $layer, 'framebuffer' => $ids[0], 'width' => self::POINTS, 'height' => $n];
		}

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

		// The column strips: what varies only along each curtain and with time, worked out once per frame. One
		// texture with a layer for each of the pass's three outputs.
		$this->strips = $this->layered($this->columns, $n, 3, GL_RGBA16F, GL_LINEAR);
		$ids = [];
		glGenFramebuffers(1, $ids);
		$this->stripFramebuffer = $ids[0];
		glBindFramebuffer(GL_FRAMEBUFFER, $this->stripFramebuffer);

		for($layer = 0; $layer < 3; $layer++)
		glFramebufferTextureLayer(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0 + $layer, $this->strips, 0, $layer);

		glDrawBuffers(3, [GL_COLOR_ATTACHMENT0, GL_COLOR_ATTACHMENT1, GL_COLOR_ATTACHMENT2]);

		if(glCheckFramebufferStatus(GL_FRAMEBUFFER) !== GL_FRAMEBUFFER_COMPLETE)
		throw new \RuntimeException('Aurora column strips are not renderable');

		$this->vao = [];
		glGenVertexArrays(1, $this->vao);

		foreach(['step','steps','place'] as $name) $this->curtainUniforms($this->programs[$name]);

		$p = $this->programs['step'];
		$p->use();
		glUniform1f($p->location('uFold'), 1.2);
		$this->constants();
		$this->ready = true;
		$this->tick = PHP_INT_MIN;
	}

	/**
	 * Start the strings from rest a warm-up before the given tick and step them to it. The strings forget how they
	 * started within about 20 seconds, so after the warm-up their shape depends only on the time.
	 *
	 * @param int $tick Simulation tick to prepare.
	 * @return void No value.
	 */
	private function warm(int $tick): void
	{
		foreach($this->state as $target)
		{
			glBindFramebuffer(GL_FRAMEBUFFER, $target['framebuffer']);
			glClearColor(0, 0, 0, 0);
			glClear(GL_COLOR_BUFFER_BIT);
		}

		for($this->tick = $tick - (int)(self::WARM_UP * self::TICKS_PER_SECOND); $this->tick < $tick;)
		{
			$this->tick++;
			$this->time = $this->tick / self::TICKS_PER_SECOND;
			$this->step(1. / self::TICKS_PER_SECOND);
		}

		// Resting paths a step before, at and after the time, on steps counted from time zero.
		$base = floor($this->time / self::PATH_STEP) * self::PATH_STEP;

		foreach([-1, 0, 1] as $offset)
		{
			$this->queuePath($base + $offset * self::PATH_STEP);
			$this->rotate();
		}
	}

	/**
	 * Allocate a float texture and a framebuffer drawing into it.
	 *
	 * @param int $width Target width in pixels.
	 * @param int $height Target height in pixels.
	 * @param int $format OpenGL internal texture format.
	 * @return array{texture:int,framebuffer:int,width:int,height:int} GL handles and dimensions.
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

	/**
	 * Set the bound texture's filter, clamped at its edges.
	 *
	 * @param int $filter OpenGL texture sampling mode.
	 * @return void No value.
	 */
	private function filter(int $filter): void
	{
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, $filter);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, $filter);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, GL_CLAMP_TO_EDGE);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_T, GL_CLAMP_TO_EDGE);
	}

	/**
	 * Give a simulation program each curtain's fixed values.
	 *
	 * @param Program $p Shader program receiving the uniforms.
	 * @return void No value.
	 */
	private function curtainUniforms(Program $p): void
	{
		$p->use();

		foreach(['spacing','length','distance','push','seed','offset','turn','phase','period','mirror'] as $key)
		{
			$values = [];

			foreach(self::CURTAINS as $n => $c)
			$values[] = match($key)
			{
				'spacing' => $c['length'] / (self::POINTS - 1),
				'seed' => 1.7 * $n + .3,
				default => $c[$key],
			};

			glUniform1fv($p->location('u' . ucfirst($key) . '[0]'), count($values), $values);
		}
	}

	/**
	 * Make the light layers match the render target: half its size, or a quarter at economical detail, and half
	 * that again for the near light's blur.
	 *
	 * @param int $width Target width in pixels.
	 * @param int $height Target height in pixels.
	 * @return void No value.
	 */
	private function resize(int $width, int $height): void
	{
		$size = $width . 'x' . $height;

		if($size === $this->size) return;

		$this->releaseLight();
		$this->size = $size;
		$scale = $this->economical ? 4 : 2;
		$w = (int)ceil($width / $scale);
		$h = (int)ceil($height / $scale);
		$half = [(int)ceil($w / 2), (int)ceil($h / 2)];
		$quarter = [(int)ceil($w / 4), (int)ceil($h / 4)];
		$layers = ['light0' => [$w, $h], 'near' => [$w, $h], 'quarter0' => $half, 'quarter1' => $half];

		if(!$this->economical)
		$layers += [
			'light1' => [$w, $h]
			, 'edgeOn' => [$w, $h]
			, 'edgeOnQuarter' => $half
			, 'edgeOn0' => $quarter
			, 'edgeOn1' => $quarter
		];

		foreach($layers as $name => [$tw, $th]) $this->targets[$name] = $this->target($tw, $th, GL_R11F_G11F_B10F);

		// Far, near and edge-on light from one draw, through three outputs; two at economical detail.
		$ids = [];
		glGenFramebuffers(1, $ids);
		$this->lightFramebuffer = $ids[0];
		glBindFramebuffer(GL_FRAMEBUFFER, $this->lightFramebuffer);

		glFramebufferTexture2D(
			GL_FRAMEBUFFER
			, GL_COLOR_ATTACHMENT0
			, GL_TEXTURE_2D
			, $this->targets['light0']['texture']
			, 0
		);

		glFramebufferTexture2D(
			GL_FRAMEBUFFER
			, GL_COLOR_ATTACHMENT1
			, GL_TEXTURE_2D
			, $this->targets['near']['texture']
			, 0
		);

		if($this->economical) glDrawBuffers(2, [GL_COLOR_ATTACHMENT0, GL_COLOR_ATTACHMENT1]);
		else
		{
			glFramebufferTexture2D(
				GL_FRAMEBUFFER
				, GL_COLOR_ATTACHMENT2
				, GL_TEXTURE_2D
				, $this->targets['edgeOn']['texture']
				, 0
			);

			glDrawBuffers(3, [GL_COLOR_ATTACHMENT0, GL_COLOR_ATTACHMENT1, GL_COLOR_ATTACHMENT2]);
		}

		if(glCheckFramebufferStatus(GL_FRAMEBUFFER) !== GL_FRAMEBUFFER_COMPLETE)
		throw new \RuntimeException('Aurora light layers are not renderable');
	}

	/**
	 * Step the strings to the last tick at or before this scene time, and set the clocks drawn with.
	 *
	 * @param float $time Scene time in seconds.
	 * @return void No value.
	 */
	private function advance(float $time): void
	{
		$tick = (int)floor($time * self::TICKS_PER_SECOND + 1e-6);
		$dt = max(0., $time - $this->clock);

		if($tick < $this->tick || $tick - $this->tick > self::LONGEST_CATCH_UP * self::TICKS_PER_SECOND)
		$this->warm($tick);
		else
		while($this->tick < $tick)
		{
			$this->tick++;
			$this->time = $this->tick / self::TICKS_PER_SECOND;

			while($this->time >= $this->pathTimes[1]) $this->rotate();

			$this->step(1. / self::TICKS_PER_SECOND);
		}

		$this->clock = $time;
		$this->rayTime = $this->rayClock($time);

		// Spread the next path's passes over the frames left before it is needed.
		$framesLeft = $dt > 0. ? ($this->pathTimes[1] - $this->time) / $dt : 1.;
		$this->runQueued((int)ceil(count($this->queue) / max(1., $framesLeft)));
	}

	/**
	 * The rays' own clock, which runs faster while the display is active so their drift speeds up and slows down
	 * smoothly. It is the integral of that rate from time zero, summed in half-second steps from the start of each
	 * activity cycle, so it is the same however the scene reached the time.
	 *
	 * @param float $time Scene time in seconds.
	 * @return float Integrated phase used to animate the auroral rays.
	 */
	private function rayClock(float $time): float
	{

		/**
		 * Sample the ray drift rate.
		 *
		 * @param float $t Simulation time in seconds.
		 * @return float Ray clock speed at this simulation time.
		 */
		$rate = fn(float $t): float => .5 + .8 * $this->activity($t)[0];
		$cells = (int)round(self::CYCLE / self::RAY_STEP);
		$cycle = (int)floor(($time + 66.) / self::CYCLE);
		$start = $cycle * self::CYCLE - 66.;

		// The clock at the start of each cycle, from the full cycles before it.
		if(!isset($this->rayCycles[$cycle]))
		{
			$this->rayCycles[0] ??= 0.;

			for($c = max(array_keys($this->rayCycles)); $c < $cycle; $c++)
			{
				$sum = 0.;

				for($n = 0; $n < $cells; $n++)
				$sum += self::RAY_STEP * $rate($c * self::CYCLE - 66. + $n * self::RAY_STEP);

				$this->rayCycles[$c + 1] = $this->rayCycles[$c] + $sum;
			}
		}

		[$at, $steps, $sum] = $this->raySum;

		if($at !== $cycle || $start + $steps * self::RAY_STEP > $time) [$steps, $sum] = [0, 0.];

		for(; $start + ($steps + 1) * self::RAY_STEP <= $time; $steps++)
		$sum += self::RAY_STEP * $rate($start + $steps * self::RAY_STEP);

		$this->raySum = [$cycle, $steps, $sum];
		$within = $start + $steps * self::RAY_STEP;

		return $this->rayCycles[$cycle] + $sum + ($time - $within) * $rate($within);
	}

	/**
	 * One step of every string: read one state texture, write the other.
	 *
	 * @param float $dt Duration of the integration step in seconds.
	 * @return void No value.
	 */
	private function step(float $dt): void
	{
		$p = $this->programs['step'];
		$p->use();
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

	/**
	 * Draw a full-target triangle into a target, reading one texture on unit 0, which must be the active unit.
	 *
	 * @param array $target Destination texture and framebuffer descriptor.
	 * @param ?int $source Source texture name, or null when the pass does not sample a texture.
	 * @return void No value.
	 */
	private function run(array $target, ?int $source = null): void
	{
		glBindFramebuffer(GL_FRAMEBUFFER, $target['framebuffer']);
		glViewport(0, 0, $target['width'], $target['height']);

		if($source !== null) glBindTexture(GL_TEXTURE_2D, $source);

		glDrawArrays(GL_TRIANGLES, 0, 3);
	}

	/**
	 * Queue the passes that build the resting path for time t into the third path texture: each point's step
	 * along the path, a running sum over the steps in nine doublings, the nearest point, then the placed path.
	 *
	 * @param float $t Simulation time in seconds.
	 * @return void No value.
	 */
	private function queuePath(float $t): void
	{
		$this->queue = [
			/**
			 * Write the first step of the resting path.
			 *
			 * @return void No value.
			 */
			function() use($t): void {
				$p = $this->programs['steps'];
				$p->use();
				glUniform1f($p->location('uTime'), $t);
				glUniform1f($p->location('uForm'), -1.);
				$this->run($this->scan[0]);
			}
		];

		for($reach = 1; $reach < self::POINTS; $reach *= 2)
		/**
		 * Accumulate distances for this scan stride.
		 *
		 * @return void No value.
		 */
		$this->queue[] = function() use($reach): void {
			$p = $this->programs['scan'];
			$p->use();
			glUniform1i($p->location('uReach'), $reach);
			$this->run($this->scan[1], $this->scan[0]['texture']);
			$this->scan = [$this->scan[1], $this->scan[0]];
		};

		/**
		 * Find the nearest sample along the scanned curtain.
		 *
		 * @return void No value.
		 */
		$this->queue[] = function(): void {
			$this->programs['nearest']->use();
			$this->run($this->targets['nearest'], $this->scan[0]['texture']);
		};

		/**
		 * Place the path at its current resting distance.
		 *
		 * @return void No value.
		 */
		$this->queue[] = function() use($t): void {
			$p = $this->programs['place'];
			$p->use();

			$distances = array_map(
				/**
				 * Sample the resting distance for one curtain.
				 *
				 * @param array $c Parameters of one aurora curtain.
				 * @return float Signed distance for this curtain.
				 */
				fn(array $c): float => $this->restDistance($c, $t)
				, self::CURTAINS
			);

			glUniform1fv($p->location('uDistance[0]'), count($distances), $distances);
			glActiveTexture(GL_TEXTURE2);
			glBindTexture(GL_TEXTURE_2D, $this->targets['nearest']['texture']);
			glActiveTexture(GL_TEXTURE0);
			$this->run($this->paths[2], $this->scan[0]['texture']);
			$this->pathTimes[2] = $t;
		};
	}

	/**
	 * Run up to this many queued path passes.
	 *
	 * @param int $count Maximum number of passes to execute.
	 * @return void No value.
	 */
	private function runQueued(int $count): void
	{
		while($count-- > 0 && $this->queue) array_shift($this->queue)();
	}

	/**
	 * Once time passes the second path, the third takes its place and the next one starts building.
	 *
	 * @return void No value.
	 */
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
	 *
	 * @param array $c Parameters of one aurora curtain.
	 * @param float $t Simulation time in seconds.
	 * @return float Signed resting distance of the curtain from the observer.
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
	 * @param float $t Simulation time in seconds.
	 * @return array{0:float,1:float} Activity, about 0.3 quiet to 1.6 at a surge's peak, and how far into recovery
	 * it is, from 0 to 1.
	 */
	private function activity(float $t): array
	{
		$shifted = $t + 66.;
		$index = floor($shifted / self::CYCLE);
		$into = $shifted / self::CYCLE - $index;

		/**
		 * Hash the activity cycle deterministically.
		 *
		 * @param float $x Input to the activity curve.
		 * @return float Pseudorandom fraction for this cycle.
		 */
		$hash = static function(float $x): float {
			$v = sin($x * 12.9898 + 78.233) * 43758.5453;

			return $v - floor($v);
		};

		/**
		 * Ease between two activity levels.
		 *
		 * @param float $a Start of the easing interval.
		 * @param float $b End of the easing interval.
		 * @param float $x Input to the activity curve.
		 * @return float Smooth interpolation factor.
		 */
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
	 *
	 * @param Camera $camera Camera supplying the eye position and projection.
	 * @param int $width Target width in pixels.
	 * @param int $height Target height in pixels.
	 * @param bool $reflect Whether the water pass needs a reflection panorama.
	 * @return void No value.
	 */
	private function draw(Camera $camera, int $width, int $height, bool $reflect): void
	{
		[$level, $recovery] = $this->activity($this->clock);

		// The textures the strip pass and the curtains read: the random table, the strips, the paths and the swing.
		glActiveTexture(GL_TEXTURE3);
		glBindTexture(GL_TEXTURE_2D, $this->noise);
		glActiveTexture(GL_TEXTURE4);
		glBindTexture(GL_TEXTURE_2D_ARRAY, $this->strips);
		glActiveTexture(GL_TEXTURE5);
		glBindTexture(GL_TEXTURE_2D_ARRAY, $this->pathLayers);
		glActiveTexture(GL_TEXTURE2);
		glBindTexture(GL_TEXTURE_2D, $this->state[0]['texture']);
		glActiveTexture(GL_TEXTURE0);

		$p = $this->programs['columns'];
		$p->use();
		glBindFramebuffer(GL_FRAMEBUFFER, $this->stripFramebuffer);
		glViewport(0, 0, $this->columns, count(self::CURTAINS));
		glUniform1f($p->location('uTime'), $this->clock);
		glUniform1f($p->location('uRayTime'), $this->rayTime);
		glUniform1f($p->location('uActivity'), $level);
		glUniform1f($p->location('uRecovery'), $recovery);
		glBindVertexArray($this->vao[0]);
		glDrawArrays(GL_TRIANGLES, 0, 3);

		glEnable(GL_BLEND);
		glBlendFunc(GL_ONE, GL_ONE);
		$light = $this->targets['light0'];
		glBindFramebuffer(GL_FRAMEBUFFER, $this->lightFramebuffer);
		glViewport(0, 0, $light['width'], $light['height']);
		glClearColor(0, 0, 0, 0);
		glClear(GL_COLOR_BUFFER_BIT);

		$this->curtains(
			$this->programs['curtain']
			, $camera->viewProjection($width, $height)
			, $level
			, $recovery
			, self::SCREEN_PIECES
		);

		if($reflect)
		{
			$map = $this->targets['map'] ??= $this->panorama();
			$this->targets['mapBlur'] ??= $this->panorama();
			glBindFramebuffer(GL_FRAMEBUFFER, $map['framebuffer']);
			glViewport(0, 0, $map['width'], $map['height']);
			glClear(GL_COLOR_BUFFER_BIT);
			$this->curtains($this->programs['map'], null, $level, $recovery, self::MAP_PIECES);
		}

		glDisable(GL_BLEND);
		$t = $this->targets;
		$passes = [
			['blur:shrink', $t['near'], $t['quarter1']]
			, ['blur:near-x', $t['quarter1'], $t['quarter0']]
			, ['blur:near-y', $t['quarter0'], $t['quarter1']]
		];

		// At economical detail a quarter-resolution pixel is already about as soft as the far blur.
		if(!$this->economical)
		array_push(
			$passes
			, ['blur:far-x', $t['light0'], $t['light1']]
			, ['blur:far-y', $t['light1'], $t['light0']]
			, ['blur:shrink', $t['edgeOn'], $t['edgeOnQuarter']]
			, ['blur:shrink', $t['edgeOnQuarter'], $t['edgeOn1']]
			, ['blur:edge-x', $t['edgeOn1'], $t['edgeOn0']]
			, ['blur:edge-y', $t['edgeOn0'], $t['edgeOn1']]
		);

		if($reflect)
		array_push($passes, ['blur:map-x', $t['map'], $t['mapBlur']], ['blur:map-y', $t['mapBlur'], $t['map']]);

		$current = null;

		foreach($passes as [$name, $from, $to])
		{
			if($name !== $current) $this->programs[$name]->use();

			$current = $name;
			$this->run($to, $from['texture']);
		}
	}

	/**
	 * The blur passes, each compiled as its own program.
	 *
	 * Far light: across then down, about three screen pixels, so distant rays stay separate strands. Near light:
	 * shrink to quarter resolution first, one read averaging each 2 by 2 block, then blur across and down between
	 * neighboring texels, which the paired reads need; about eleven screen pixels. Edge-on light: shrink twice to an
	 * eighth, then blur across and down. The panorama: across, wrapping, then down.
	 *
	 * @return array<string,array{0:float,1:int,2:array{0:int,1:int},3:bool}> Sigma and radius in source texels,
	 * direction, and whether the pass halves the size.
	 */
	private function blurs(): array
	{
		// The near blur runs at a quarter of the screen's resolution, or an eighth at economical detail.
		$nearSigma = self::NEAR_BLUR / ($this->economical ? 8 : 4);
		$near = min(16, (int)ceil(3 * $nearSigma));

		return [
			'blur:far-x' => [self::FAR_BLUR / 2, 6, [1, 0], false]
			, 'blur:far-y' => [self::FAR_BLUR / 2, 6, [0, 1], false]
			, 'blur:shrink' => [1., 0, [0, 0], true]
			, 'blur:near-x' => [$nearSigma, $near, [1, 0], false]
			, 'blur:near-y' => [$nearSigma, $near, [0, 1], false]
			, 'blur:edge-x' => [self::EDGE_ON_BLUR / 8, 16, [1, 0], false]
			, 'blur:edge-y' => [self::EDGE_ON_BLUR / 8, 16, [0, 1], false]
			, 'blur:map-x' => [self::MAP_BLUR, 4, [1, 0], false]
			, 'blur:map-y' => [self::MAP_BLUR, 4, [0, 1], false]
		];
	}

	/**
	 * A panorama target, whose azimuth repeats around it.
	 *
	 * @return array Texture, framebuffer and dimensions of the wrapping reflection target.
	 */
	private function panorama(): array
	{
		$target = $this->target(self::MAP_WIDTH, self::MAP_HEIGHT, GL_R11F_G11F_B10F);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, GL_REPEAT);

		return $target;
	}

	/**
	 * Allocate a texture array.
	 *
	 * @param int $width Target width in pixels.
	 * @param int $height Target height in pixels.
	 * @param int $layers Number of array texture layers.
	 * @param int $format OpenGL internal texture format.
	 * @param int $filter OpenGL texture sampling mode.
	 * @return int GL texture name.
	 */
	private function layered(int $width, int $height, int $layers, int $format, int $filter): int
	{
		$ids = [];
		glGenTextures(1, $ids);
		glBindTexture(GL_TEXTURE_2D_ARRAY, $ids[0]);
		glTexStorage3D(GL_TEXTURE_2D_ARRAY, 1, $format, $width, $height, $layers);
		glTexParameteri(GL_TEXTURE_2D_ARRAY, GL_TEXTURE_MIN_FILTER, $filter);
		glTexParameteri(GL_TEXTURE_2D_ARRAY, GL_TEXTURE_MAG_FILTER, $filter);
		glTexParameteri(GL_TEXTURE_2D_ARRAY, GL_TEXTURE_WRAP_S, GL_CLAMP_TO_EDGE);
		glTexParameteri(GL_TEXTURE_2D_ARRAY, GL_TEXTURE_WRAP_T, GL_CLAMP_TO_EDGE);

		return $ids[0];
	}

	/**
	 * Set the uniforms that never change once, when the programs are made. The aurora uses texture units 0 and 2 to
	 * 5 only: the scene binds those again for each of its own programs, so nothing it keeps bound is disturbed.
	 *
	 * @return void No value.
	 */
	private function constants(): void
	{
		$seeds = $lengths = $spacings = $gains = [];

		foreach(self::CURTAINS as $i => $c)
		{
			$seeds[] = 1.7 * $i + .3;
			$lengths[] = $c['length'];
			$spacings[] = $c['length'] / (self::POINTS - 1);
			$gains[] = $c['gain'] * .35;
		}

		$n = count(self::CURTAINS);
		$p = $this->programs['columns'];
		$p->use();
		glUniform1fv($p->location('uSeeds[0]'), $n, $seeds);
		glUniform1fv($p->location('uLengths[0]'), $n, $lengths);
		glUniform1i($p->location('uNoise'), 3);
		$p = $this->programs['place'];
		$p->use();
		glUniform1i($p->location('uNearest'), 2);

		foreach(['curtain' => self::SCREEN_PIECES, 'map' => self::MAP_PIECES] as $name => $pieces)
		{
			$p = $this->programs[$name];
			$p->use();
			glUniform1i($p->location('uState'), 2);
			glUniform1i($p->location('uNoise'), 3);
			glUniform1i($p->location('uColumns'), 4);
			glUniform1i($p->location('uPaths'), 5);
			glUniform1i($p->location('uCount'), self::POINTS);
			glUniform1i($p->location('uSmooth'), $pieces);
			glUniform1fv($p->location('uSpacing[0]'), $n, $spacings);
			glUniform1fv($p->location('uLength[0]'), $n, $lengths);
			glUniform1fv($p->location('uSeed[0]'), $n, $seeds);
			glUniform1fv($p->location('uGain[0]'), $n, $gains);
		}

		glUniform2f($this->programs['map']->location('uMapSize'), self::MAP_WIDTH, self::MAP_HEIGHT);
		$p = $this->programs['composite'];
		$p->use();
		glUniform1i($p->location('uNear'), 2);
		glUniform1i($p->location('uEdgeOn'), 3);
		glUniform1f($p->location('uEdgeOnShown'), $this->economical ? 0. : 1.);
		$p = $this->programs['curtain'];
		$p->use();
		glUniform1f($p->location('uEdgeOnLayer'), $this->economical ? 0. : 1.);
	}

	/**
	 * Draw every curtain, one instance each, with one of the two curtain programs; the textures they read are bound.
	 *
	 * @param Program $p The screen program, or the panorama program.
	 * @param ?array $matrix Eye-relative view and projection for the screen program; null for the panorama.
	 * @param float $level Display activity.
	 * @param float $recovery How far into recovery the display is.
	 * @param int $pieces Straight pieces drawn between neighboring points.
	 * @return void No value.
	 */
	private function curtains(Program $p, ?array $matrix, float $level, float $recovery, int $pieces): void
	{
		$p->use();

		if($matrix !== null) glUniformMatrix4fv($p->location('uViewProjection'), 1, false, $matrix);

		glUniform1f($p->location('uTime'), $this->clock);
		glUniform1f($p->location('uActivity'), $level);
		glUniform1f($p->location('uRecovery'), $recovery);
		glUniform1f($p->location('uRayTime'), $this->rayTime);
		$span = $this->pathTimes[1] - $this->pathTimes[0];

		glUniform1f(
			$p->location('uBlend')
			, $span > 0. ? max(0., min(1., ($this->clock - $this->pathTimes[0]) / $span)) : 1.
		);

		glUniform1i($p->location('uPathA'), $this->paths[0]['layer']);
		glUniform1i($p->location('uPathB'), $this->paths[1]['layer']);
		glDrawArraysInstanced(GL_TRIANGLE_STRIP, 0, ((self::POINTS - 1) * $pieces + 1) * 2, count(self::CURTAINS));
	}

	/**
	 * Delete the light layers, which follow the render target's size.
	 *
	 * @return void No value.
	 */
	private function releaseLight(): void
	{
		foreach(['light0','light1','near','quarter0','quarter1','edgeOn','edgeOnQuarter','edgeOn0','edgeOn1'] as $name)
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

	/**
	 * Delete everything.
	 *
	 * @return void No value.
	 */
	private function release(): void
	{
		$this->releaseLight();

		foreach($this->programs as $program) $program->close();

		foreach([...$this->state, ...$this->scan, ...array_values($this->targets)] as $target)
		{
			glDeleteFramebuffers(1, [$target['framebuffer']]);
			glDeleteTextures(1, [$target['texture']]);
		}

		foreach($this->paths as $path) glDeleteFramebuffers(1, [$path['framebuffer']]);

		foreach([$this->strips, $this->pathLayers] as $texture) if($texture) glDeleteTextures(1, [$texture]);

		if($this->noise) glDeleteTextures(1, [$this->noise]);

		if($this->stripFramebuffer) glDeleteFramebuffers(1, [$this->stripFramebuffer]);

		if($this->vao) glDeleteVertexArrays(1, $this->vao);

		$this->programs = $this->targets = $this->state = $this->scan = $this->paths = $this->vao = [];
		$this->queue = [];
		$this->noise = $this->stripFramebuffer = $this->strips = $this->pathLayers = 0;
		$this->ready = false;
	}
}
