<?php
declare(strict_types=1);
namespace TerrainPhonics;

use Phonics\Render\Program;

/**
 * Light the sky and the weather bend on its way to the eye: a halo round the sun, the galaxy at night, rays of
 * sunlight through broken cloud, and rainbows.
 *
 * The halo and the galaxy are part of the open sky and cost its shader one texture read each, nothing when off. The
 * rays and the rainbow are laid over the finished picture after the cloud deck, each in one pass that leaves alone
 * everything nearer than a set distance. Each is skipped outright when the sky cannot show it.
 */
final class SkyOptics
{
	/** Texture units kept for these pictures. Nothing else in the package binds them. */
	public const TABLE_UNIT = 20, GALAXY_UNIT = 21, RAYS_UNIT = 22, RING_UNIT = 23, BOW_UNIT = 24, DEPTH_UNIT = 25;
	/** The table's columns and rows, and the galaxy picture's width and height. */
	private const TABLE = [1024, 3], GALAXY = [1024, 256];
	/** How far off, in meters, anything must be for rays to show in front of it. */
	private const RAYS_BEGIN = 1200.;
	/**
	 * Rays are spread and thinned by their distance from the sun in screen heights of a 60 degree view with the sun
	 * at its middle, which is how they were first tuned. This is one such height as a tangent: twice the tangent of
	 * 30 degrees. A direction that far from the sun's stands 49 degrees from it.
	 */
	private const RAY_SCALE = 1.1547005384;
	/** How far off, in meters, a bow's rain is asked whether cloud shades it. */
	private const RAIN = 800.;
	/**
	 * A bow fades toward land that stands close behind it. It begins this many meters off, and this depth of rain
	 * shows about two thirds of it: half at about 920 meters (3,000 feet), all of it by 3,700 meters (2.3 miles). The
	 * bow itself is drawn once, into a picture a third of the canvas's size each way.
	 *
	 * Where the depth of the picture being drawn can be copied into a texture, one pass reads how far off each pixel
	 * is and adds that share of the bow. Where it cannot, the bow is laid down as sheets of rain at growing
	 * distances, each tested against the depth: three at full detail and two at economical, because each sheet covers
	 * the screen once and that is most of what a bow costs.
	 */
	private const BOW_SHEETS = 3, BOW_BEGIN = 150., BOW_DEPTH = 1200., BOW_SHRINK = 3;
	/**
	 * The two bands of the view a bow's light falls in, as degrees from the point opposite the sun: the first bow with
	 * the light it spills inward, then the second bow. The table holds no light between them or outside them, at any
	 * strength a bow can be shown, so a pass that draws only the bands loses none of a bow's soft edges.
	 */
	public const BOW_BANDS = [[20.5, 44.2], [48.8, 62.5]];
	/** How many pieces the outline of a bow's part of the screen is measured in, and rainbow-ring.vert's strip has. */
	private const BOX_STEPS = 24, RING_PIECES = 64;

	private array $table = [], $galaxy = [], $vao = [];
	/** The spoke picture and its ring averages: texture, framebuffer, width and height each. */
	private array $spokes = [], $ring = [];
	/** The rainbow's picture: texture, framebuffer, width and height. */
	private array $bowPicture = [];
	/** The copy of the scene's depth a bow reads: texture, framebuffer, width and height. */
	private array $sceneDepth = [];
	/** Whether each target's depth could be copied, by its framebuffer and size, once that has been tried. */
	private array $copies = [];
	/** The framebuffer the frame is being drawn into, as prepare() found it. */
	private int $parent = 0;
	private ?Program $spokeProgram = null, $ringProgram = null, $rayProgram = null, $bowProgram = null;
	private ?Program $sheetProgram = null, $depthProgram = null;
	private bool $closed = false, $unsupported = false;
	/** What each program was last given, so nothing is sent twice. */
	private \WeakMap $sent;
	/**
	 * This frame's rays, or empty: two directions square to the sun's and to each other, the outermost ring's
	 * distance from the sun, how far the rays run, their color as shown times their strength with how hard the
	 * shadows dim.
	 */
	private array $rays = [];
	/** This frame's rainbow, or empty: its strength as shown, the second bow's share, and the sunlight's color. */
	private array $bow = [];
	/** How many sheets this frame's rainbow is drawn in. */
	private int $sheets = self::BOW_SHEETS;
	private array $sun = [0., 1., 0.];

	/**
	 * Start with nothing allocated.
	 *
	 * @return void No value.
	 */
	public function __construct()
	{
		$this->sent = new \WeakMap;
	}

	/**
	 * Make the pictures this frame needs, and work out what is laid over it.
	 *
	 * Call before the frame's own drawing starts: the pictures are drawn into their own framebuffers, and the one
	 * bound before is bound again afterward. The viewport and the depth, cull, blend and scissor state are left for
	 * the caller to set.
	 *
	 * @param Camera $camera Camera defining the viewpoint and projection.
	 * @param int $width Render target width in pixels.
	 * @param int $height Render target height in pixels.
	 * @param array $sun The unit direction to the sun.
	 * @param bool $ice Whether a halo will be drawn.
	 * @param bool $galaxy Whether the galaxy will be drawn.
	 * @param ?array $controls The weather's controls, or null with no weather.
	 * @param ?WeatherRenderer $weather The weather prepared for this frame, which knows the cloud deck.
	 * @param bool $economical Whether to draw the rays' picture smaller and with fewer samples.
	 * @return void No value.
	 */
	public function prepare(
		Camera $camera
		, int $width
		, int $height
		, array $sun
		, bool $ice
		, bool $galaxy
		, ?array $controls = null
		, ?WeatherRenderer $weather = null
		, bool $economical = false
	): void {
		$this->rays = $this->bow = [];
		$this->sun = $sun;
		$this->sheets = $economical ? 2 : self::BOW_SHEETS;

		if($this->closed) return;

		$deck = $controls && $weather ? $weather->deck() : [];

		if($deck)
		{
			$this->planBow($camera, $controls, $sun, $deck);
			$this->planRays($camera, $width, $height, $controls, $sun, $deck);
		}

		if(($ice || $this->bow) && !$this->table) $this->loadTable();

		if(($galaxy && !$this->galaxy && !$this->unsupported) || $this->rays || $this->bow)
		{
			$parent = glGetIntegerv(GL_FRAMEBUFFER_BINDING);
			$parent = is_array($parent) ? (int)$parent[0] : $parent;
			$this->parent = (int)$parent;
			glDisable(GL_DEPTH_TEST);
			glDisable(GL_CULL_FACE);
			glDisable(GL_SCISSOR_TEST);
			glDisable(GL_BLEND);

			if(!$this->vao) glGenVertexArrays(1, $this->vao);

			glBindVertexArray($this->vao[0]);

			if($galaxy && !$this->galaxy && !$this->unsupported) $this->drawGalaxy();

			if($this->rays) $this->drawSpokes($camera, $width, $height, $weather, $economical);

			if($this->bow) $this->drawBow($camera, $width, $height, $weather);

			glBindVertexArray(0);
			glBindFramebuffer(GL_FRAMEBUFFER, $parent);
			glActiveTexture(GL_TEXTURE0);
		}
	}

	/**
	 * Decide whether this frame can show a rainbow, and how strong.
	 *
	 * It needs rain, and a sun above the horizon but no more than 42 degrees up: higher, and the whole bow is below
	 * the horizon. Looking toward the sun, the bow is behind the eye.
	 *
	 * @param Camera $camera The eye.
	 * @param array $c The weather's controls.
	 * @param array $sun The unit direction to the sun.
	 * @param array $deck The cloud deck: its coverage from 0 to 1, its height, its shadow strength and the daylight.
	 * @return void No value.
	 */
	private function planBow(Camera $camera, array $c, array $sun, array $deck): void
	{
		if($c['rainbow'] <= 0 || $c['kind'] !== 'rain' || $c['intensity'] <= 0 || $c['coverage'] >= 98) return;

		$forward = $camera->basis()[0];
		$behind = -($forward[0] * $sun[0] + $forward[1] * $sun[1] + $forward[2] * $sun[2]);
		$up = self::ramp(-.02, .08, $sun[1]) * (1. - self::ramp(.62, .7, $sun[1]));

		if($up <= 0. || $behind < -.4) return;

		// Light drizzle fades to dry, and the last gaps close as cover approaches complete overcast.
		$rain = (.35 + .65 * $c['intensity'] / 100.) * self::ramp(0., 8., $c['intensity']);
		$gaps = 1. - self::ramp(90., 98., $c['coverage']);
		$this->bow = [
			.55 * $c['rainbow'] / 100. * $rain * $up * $gaps
			, $c['rainbowSecond'] / 100.
			, self::tint($sun[1], $deck[3])
		];
	}

	/**
	 * Decide whether this frame can show rays, and how far from the sun they run.
	 *
	 * Rays need broken cloud, an eye below it and the sun up. They are laid out round the sun's direction in the
	 * world, so they stay where they are in the sky when the view turns. The view only decides whether any of them
	 * is in sight.
	 *
	 * @param Camera $camera The eye.
	 * @param int $width Width of the picture in pixels.
	 * @param int $height Height of the picture in pixels.
	 * @param array $c The weather's controls.
	 * @param array $sun The unit direction to the sun.
	 * @param array $deck The cloud deck: its coverage from 0 to 1, its height, its shadow strength and the daylight.
	 * @return void No value.
	 */
	private function planRays(Camera $camera, int $width, int $height, array $c, array $sun, array $deck): void
	{
		if($c['sunRays'] <= 0 || $c['coverage'] < 5 || $c['coverage'] > 97 || $sun[1] < -.035
			|| $camera->position[1] > $deck[1] - 30.
		) return;

		// They fade in as the sun rises and as the cloud breaks, and out as it closes.
		$shown = self::ramp(-.035, .03, $sun[1])
			* self::ramp(5., 10., $c['coverage']) * (1. - self::ramp(90., 97., $c['coverage']));

		if($shown <= 0.) return;

		// Rays have thinned to a fiftieth this far from the sun, and nothing is drawn beyond.
		$spread = $c['raySpread'] / 100.;
		$far = min(4., 1.98 * $spread);

		// With the whole view farther from the sun than that, there is nothing to draw.
		$forward = $camera->basis()[0];
		$ahead = $forward[0] * $sun[0] + $forward[1] * $sun[1] + $forward[2] * $sun[2];
		$corner = atan(tan($camera->fov / 2) * hypot(1., $width / max(1, $height)));

		if(acos(max(-1., min(1., $ahead))) > atan($far * self::RAY_SCALE) + $corner) return;

		// Level and to the sun's right, then square to both. Neither turns with the view.
		$across = self::unit(hypot($sun[0], $sun[2]) > 1e-6 ? [-$sun[2], 0., $sun[0]] : [1., 0., 0.]);
		$over = [
			$across[1] * $sun[2] - $across[2] * $sun[1]
			, $across[2] * $sun[0] - $across[0] * $sun[2]
			, $across[0] * $sun[1] - $across[1] * $sun[0]
		];

		$level = $c['sunRays'] / 100.;
		$strength = 1.2 * $level * $shown;
		$shadow = 2. * $c['rayShadow'] / 100. * $shown * min(1., $level);
		$tint = self::tint($sun[1], $deck[3]);

		$this->rays = [
			[$across, $over]
			, $far
			, $spread
			, [$tint[0] * $strength, $tint[1] * $strength, $tint[2] * $strength, $shadow]
		];
	}

	/**
	 * Step smoothly from 0 to 1 between two values.
	 *
	 * @param float $from Where the step begins, at 0.
	 * @param float $to Where it ends, at 1.
	 * @param float $value The value to place on the step.
	 * @return float From 0 to 1.
	 */
	private static function ramp(float $from, float $to, float $value): float
	{
		$t = min(1., max(0., ($value - $from) / ($to - $from)));

		return $t * $t * (3. - 2. * $t);
	}

	/**
	 * Tell the sunlight's color as it shows: white with the sun well up, warm near the horizon, dimmer at dusk.
	 *
	 * @param float $sunY The upward part of the unit direction to the sun.
	 * @param float $daylight How much daylight is left, from 0 to 1.
	 * @return array Red, green and blue, each from 0 to 1.
	 */
	private static function tint(float $sunY, float $daylight): array
	{
		$high = self::ramp(0., .35, $sunY);
		$day = .35 + .65 * $daylight;

		return [$day, $day * (.62 + .38 * $high), $day * (.38 + .62 * $high)];
	}

	/**
	 * Load the table of what sunlight does in a raindrop and in an ice crystal.
	 *
	 * @return void No value.
	 */
	private function loadTable(): void
	{
		glGenTextures(1, $this->table);
		glActiveTexture(GL_TEXTURE0 + self::TABLE_UNIT);
		glBindTexture(GL_TEXTURE_2D, $this->table[0]);

		glTexImage2D(
			GL_TEXTURE_2D
			, 0
			, GL_RGBA8
			, self::TABLE[0]
			, self::TABLE[1]
			, 0
			, GL_RGBA
			, GL_UNSIGNED_BYTE
			, file_get_contents(dirname(__DIR__) . '/textures/sky-optics.rgba8')
		);

		self::filter(GL_LINEAR, GL_CLAMP_TO_EDGE);
		glActiveTexture(GL_TEXTURE0);
	}

	/**
	 * Set the bound texture's filters and how it wraps across. It never wraps up and down.
	 *
	 * @param int $shrunk The filter used when the picture is drawn smaller than it is.
	 * @param int $across How the picture repeats from side to side.
	 * @return void No value.
	 */
	private static function filter(int $shrunk, int $across): void
	{
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, $shrunk);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, GL_LINEAR);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, $across);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_T, GL_CLAMP_TO_EDGE);
	}

	/**
	 * Allocate a picture on its own texture unit, with a framebuffer that draws into it.
	 *
	 * @param int $unit The texture unit the picture stays bound to.
	 * @param int $width Its width in pixels.
	 * @param int $height Its height in pixels.
	 * @param int $format How each pixel is stored.
	 * @param bool $blurred Whether smaller, blurred copies are kept as well.
	 * @param int $across How the picture repeats from side to side.
	 * @return array{texture:int,framebuffer:int,width:int,height:int} Empty when it cannot be drawn into.
	 */
	private function target(int $unit, int $width, int $height, int $format, bool $blurred, int $across): array
	{
		$texture = $framebuffer = [];
		glGenTextures(1, $texture);
		glActiveTexture(GL_TEXTURE0 + $unit);
		glBindTexture(GL_TEXTURE_2D, $texture[0]);
		// Smaller, blurred copies are kept when a pass reads an average of a wide stretch.
		$levels = $blurred ? (int)floor(log(max($width, $height), 2)) + 1 : 1;
		glTexStorage2D(GL_TEXTURE_2D, $levels, $format, $width, $height);
		self::filter($blurred ? GL_LINEAR_MIPMAP_LINEAR : GL_LINEAR, $across);
		glGenFramebuffers(1, $framebuffer);
		glBindFramebuffer(GL_FRAMEBUFFER, $framebuffer[0]);
		glFramebufferTexture2D(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_TEXTURE_2D, $texture[0], 0);

		if(glCheckFramebufferStatus(GL_FRAMEBUFFER) !== GL_FRAMEBUFFER_COMPLETE)
		{
			glDeleteFramebuffers(1, $framebuffer);
			glDeleteTextures(1, $texture);

			return [];
		}

		return ['texture' => $texture[0], 'framebuffer' => $framebuffer[0], 'width' => $width, 'height' => $height];
	}

	/**
	 * Draw the rainbow's picture: the whole bow as it shows against the sky, a third of the canvas's size each way.
	 *
	 * @param Camera $camera Camera defining the viewpoint and projection.
	 * @param int $width Render target width in pixels.
	 * @param int $height Render target height in pixels.
	 * @param WeatherRenderer $weather The weather prepared for this frame, which knows the cloud deck.
	 * @return void No value. The frame has no bow if the picture cannot be made.
	 */
	private function drawBow(Camera $camera, int $width, int $height, WeatherRenderer $weather): void
	{
		$root = dirname(__DIR__) . '/shaders/';
		$size = [
			max(1, intdiv($width + self::BOW_SHRINK - 1, self::BOW_SHRINK))
			, max(1, intdiv($height + self::BOW_SHRINK - 1, self::BOW_SHRINK))
		];

		if($this->bowPicture && [$this->bowPicture['width'], $this->bowPicture['height']] !== $size)
		$this->releaseBow();

		$this->bowPicture = $this->bowPicture ?: $this->target(
			self::BOW_UNIT
			, $size[0]
			, $size[1]
			, GL_RGBA8
			, false
			, GL_CLAMP_TO_EDGE
		);

		if(!$this->bowPicture)
		{
			$this->bow = [];

			return;
		}

		[$strength, $second, $tint] = $this->bow;
		[$forward, $right, $up] = $camera->basis();

		$p = $this->bowProgram ??= new Program(
			file_get_contents($root . 'overlay.vert')
			, str_replace(
				'// WEATHER'
				, file_get_contents($root . 'weather.glsl')
				, file_get_contents($root . 'rainbow.frag')
			)
		);

		glBindFramebuffer(GL_FRAMEBUFFER, $this->bowPicture['framebuffer']);
		glViewport(0, 0, ...$size);
		$p->use();
		$weather->bind($p);
		glActiveTexture(GL_TEXTURE0 + self::TABLE_UNIT);
		glBindTexture(GL_TEXTURE_2D, $this->table[0]);

		if(!isset($this->sent[$p]))
		{
			glUniform1i($p->location('uSkyTable'), self::TABLE_UNIT);
			glUniform1f($p->location('uDepth'), 0.);
			$this->sent[$p] = true;
		}

		glUniform3f($p->location('uForward'), ...$forward);
		glUniform3f($p->location('uRight'), ...$right);
		glUniform3f($p->location('uUp'), ...$up);
		glUniform3f($p->location('uEye'), ...$camera->position);
		glUniform3f($p->location('uSun'), ...$this->sun);
		glUniform2f($p->location('uScreen'), $width / max(1, $height), tan($camera->fov / 2));
		glUniform3f($p->location('uBowTint'), ...$tint);
		glUniform3f($p->location('uBow'), $strength, $second, self::RAIN);
		glDrawArrays(GL_TRIANGLES, 0, 3);
	}

	/**
	 * Draw the galaxy's picture: one pass over 1,024 by 256 pixels, each following a line of sight through the model.
	 *
	 * @return void No value.
	 */
	private function drawGalaxy(): void
	{
		$root = dirname(__DIR__) . '/shaders/';
		// Longitude runs all the way round the sky and joins up with itself.
		$made = $this->target(self::GALAXY_UNIT, self::GALAXY[0], self::GALAXY[1], GL_RGBA8, false, GL_REPEAT);

		// Without a target to draw into, the galaxy stays off rather than stop the scene.
		if(!$made)
		{
			$this->unsupported = true;

			return;
		}

		$program = new Program(file_get_contents($root . 'sky.vert'), file_get_contents($root . 'galaxy.frag'));
		glViewport(0, 0, ...self::GALAXY);
		$program->use();
		glDrawArrays(GL_TRIANGLES, 0, 3);
		// The picture never changes, so its program and framebuffer are not kept.
		$program->close();
		$framebuffer = [$made['framebuffer']];
		glDeleteFramebuffers(1, $framebuffer);
		$this->galaxy = [$made['texture']];
	}

	/**
	 * Draw the rays' spoke picture for this frame and the average of each of its rings.
	 *
	 * Each point of the spoke picture reads the cloud deck along its spoke to the sun, two texture reads a sample.
	 *
	 * @param Camera $camera The eye.
	 * @param int $width Width of the picture in pixels.
	 * @param int $height Height of the picture in pixels.
	 * @param WeatherRenderer $weather The weather, which holds the cloud's noise picture and its settings.
	 * @param bool $economical Whether to draw a smaller spoke picture with fewer samples.
	 * @return void No value.
	 */
	private function drawSpokes(
		Camera $camera
		, int $width
		, int $height
		, WeatherRenderer $weather
		, bool $economical
	): void {
		$root = dirname(__DIR__) . '/shaders/';
		$size = $economical ? [512, 64] : [768, 96];

		if($this->spokes && $this->spokes['width'] !== $size[0]) $this->releaseSpokes();

		if(!$this->spokes)
		{
			// The way round the sun joins up with itself.
			$this->spokes = $this->target(self::RAYS_UNIT, $size[0], $size[1], GL_RG8, true, GL_REPEAT);
			$this->ring = $this->spokes
				? $this->target(self::RING_UNIT, 1, $size[1], GL_RG8, true, GL_CLAMP_TO_EDGE)
				: [];

			if(!$this->ring)
			{
				$this->releaseSpokes();
				$this->rays = [];

				return;
			}
		}

		[[$across, $over], $far] = $this->rays;

		$p = $this->spokeProgram ??= new Program(
			file_get_contents($root . 'sky.vert')
			, str_replace(
				'// WEATHER'
				, file_get_contents($root . 'weather.glsl')
				, file_get_contents($root . 'rays-spokes.frag')
			)
		);

		glBindFramebuffer(GL_FRAMEBUFFER, $this->spokes['framebuffer']);
		glViewport(0, 0, $this->spokes['width'], $this->spokes['height']);
		$p->use();
		$weather->bind($p);

		glUniform3f($p->location('uEye'), ...$camera->position);
		glUniform3f($p->location('uSun'), ...$this->sun);
		glUniform3f($p->location('uSunAcross'), ...$across);
		glUniform3f($p->location('uSunOver'), ...$over);
		glUniform3f($p->location('uSpokes'), $far, $economical ? 16. : 24., self::RAY_SCALE);

		glDrawArrays(GL_TRIANGLES, 0, 3);
		glActiveTexture(GL_TEXTURE0 + self::RAYS_UNIT);
		glBindTexture(GL_TEXTURE_2D, $this->spokes['texture']);
		glGenerateMipmap(GL_TEXTURE_2D);

		$p = $this->ringProgram ??= new Program(
			file_get_contents($root . 'sky.vert')
			, file_get_contents($root . 'rays-ring.frag')
		);

		glBindFramebuffer(GL_FRAMEBUFFER, $this->ring['framebuffer']);
		glViewport(0, 0, 1, $this->ring['height']);
		$p->use();
		glUniform1i($p->location('uRays'), self::RAYS_UNIT);
		glDrawArrays(GL_TRIANGLES, 0, 3);
		glActiveTexture(GL_TEXTURE0 + self::RING_UNIT);
		glBindTexture(GL_TEXTURE_2D, $this->ring['texture']);
		glGenerateMipmap(GL_TEXTURE_2D);
	}

	/**
	 * Give the sky's program in use this frame's halo and galaxy.
	 *
	 * @param Program $program The sky program, which includes sky-phenomena.glsl.
	 * @param array{0:float,1:float,2:float} $ice The thin ice cloud from 0 to 1, and the strengths of the ring and of
	 * the sun dogs, 1 for a typical display.
	 * @param float $galaxy The galaxy's brightness: zero by day, 1 for a typical dark night.
	 * @return void No value.
	 */
	public function bind(Program $program, array $ice, float $galaxy): void
	{
		if(!$this->table) $ice = [0., 0., 0.];

		if(!$this->galaxy) $galaxy = 0.;

		// Live and replay scenes share a GL context. Texture bindings belong to that context.
		if($ice[0] > 0.)
		{
			glActiveTexture(GL_TEXTURE0 + self::TABLE_UNIT);
			glBindTexture(GL_TEXTURE_2D, $this->table[0]);
		}

		if($galaxy > 0.)
		{
			glActiveTexture(GL_TEXTURE0 + self::GALAXY_UNIT);
			glBindTexture(GL_TEXTURE_2D, $this->galaxy[0]);
		}

		if($ice[0] > 0. || $galaxy > 0.) glActiveTexture(GL_TEXTURE0);

		$next = [$ice, $galaxy, (bool)$this->table, (bool)$this->galaxy];

		if(($this->sent[$program] ?? null) === $next) return;

		$previous = $this->sent[$program] ?? [[0., 0., 0.], 0., false, false];

		// A sampler is pointed at its unit once its picture exists; until then the shader never reads it.
		if($next[2] && !$previous[2]) glUniform1i($program->location('uSkyTable'), self::TABLE_UNIT);

		if($next[3] && !$previous[3]) glUniform1i($program->location('uGalaxyMap'), self::GALAXY_UNIT);

		if($ice !== $previous[0]) glUniform3f($program->location('uIce'), ...$ice);

		if($galaxy !== $previous[1]) glUniform1f($program->location('uGalaxy'), $galaxy);

		$this->sent[$program] = $next;
	}

	/**
	 * Lay this frame's rays and rainbow over the picture.
	 *
	 * Call after the cloud deck is drawn, with the depth test on, depth writes off and blending on. Each pass is one
	 * triangle over the screen standing at a set distance, so it covers only what lies beyond: the sky, the cloud and
	 * far land. The blend state is put back to the usual one afterward.
	 *
	 * @param Camera $camera Camera defining the viewpoint and projection.
	 * @param int $width Render target width in pixels.
	 * @param int $height Render target height in pixels.
	 * @param WeatherRenderer $weather The weather prepared for this frame, which knows the cloud deck.
	 * @return void No value.
	 */
	public function over(Camera $camera, int $width, int $height, WeatherRenderer $weather): void
	{
		if($this->closed || (!$this->rays && !$this->bow)) return;

		$root = dirname(__DIR__) . '/shaders/';
		$matrix = $camera->viewProjection($width, $height);
		[$forward, $right, $up] = $camera->basis();
		// The projection's depth coefficient, read from whichever row of the matrix has the largest forward part.
		$axis = abs($forward[0]) > abs($forward[1])
			? (abs($forward[0]) > abs($forward[2]) ? 0 : 2)
			: (abs($forward[1]) > abs($forward[2]) ? 1 : 2);

		$scale = $matrix[4 * $axis + 2] / $matrix[4 * $axis + 3];

		/**
		 * Tell the depth at which a full-screen patch covers only what lies farther than a distance.
		 *
		 * @param float $meters The distance from the eye.
		 * @return float The depth to draw at, as the projection gives it.
		 */
		$depth = static fn(float $meters): float => $scale + $matrix[14] / $meters;
		$aspect = $width / max(1, $height);

		if($this->rays)
		{
			[[$across, $over], $far, $spread, $light] = $this->rays;

			$p = $this->rayProgram ??= new Program(
				file_get_contents($root . 'overlay.vert')
				, file_get_contents($root . 'rays.frag')
			);

			$p->use();

			if(!isset($this->sent[$p]))
			{
				glUniform1i($p->location('uRays'), self::RAYS_UNIT);
				glUniform1i($p->location('uRayRing'), self::RING_UNIT);
				$this->sent[$p] = true;
			}

			glUniform1f($p->location('uDepth'), $depth(self::RAYS_BEGIN));
			glUniform3f($p->location('uForward'), ...$forward);
			glUniform3f($p->location('uRight'), ...$right);
			glUniform3f($p->location('uUp'), ...$up);
			glUniform2f($p->location('uScreen'), $aspect, tan($camera->fov / 2));

			glUniform3f($p->location('uSun'), ...$this->sun);
			glUniform3f($p->location('uSunAcross'), ...$across);
			glUniform3f($p->location('uSunOver'), ...$over);
			glUniform3f($p->location('uRayLook'), self::RAY_SCALE, $far, $spread);
			glUniform4f($p->location('uRayLight'), ...$light);
			glActiveTexture(GL_TEXTURE0 + self::RAYS_UNIT);
			glBindTexture(GL_TEXTURE_2D, $this->spokes['texture']);
			glActiveTexture(GL_TEXTURE0 + self::RING_UNIT);
			glBindTexture(GL_TEXTURE_2D, $this->ring['texture']);
			// What is drawn is added, less the brighter the picture already is, and what is there is dimmed by the
			// shadows.
			glBlendFuncSeparate(GL_ONE_MINUS_DST_COLOR, GL_SRC_ALPHA, GL_ZERO, GL_ONE);
			glDrawArrays(GL_TRIANGLES, 0, 3);
		}

		// Everything a bow can light lies within the outer band's far edge of the point opposite the sun.
		$bands = $this->bow && ($this->bow[1] ?? 0.) > 0. ? self::BOW_BANDS : [self::BOW_BANDS[0]];
		$axis = [-$this->sun[0], -$this->sun[1], -$this->sun[2]];
		$across = self::unit([$axis[2], 0., -$axis[0]]);
		$over = [
			$across[1] * $axis[2] - $across[2] * $axis[1]
			, $across[2] * $axis[0] - $across[0] * $axis[2]
			, $across[0] * $axis[1] - $across[1] * $axis[0]
		];

		$lens = [$aspect, tan($camera->fov / 2)];
		$frame = [$axis, $across, $over];
		$box = $this->bow && $this->bowPicture
			? self::bowBox([$forward, $right, $up], $frame, $lens, end($bands)[1], [$width, $height])
			: null;

		$copied = $box !== null && $this->copyDepth($width, $height, $box);

		if($copied)
		{
			$p = $this->depthProgram ??= new Program(
				file_get_contents($root . 'rainbow-ring.vert')
				, file_get_contents($root . 'rainbow-depth.frag')
			);

			$p->use();
			glActiveTexture(GL_TEXTURE0 + self::BOW_UNIT);
			glBindTexture(GL_TEXTURE_2D, $this->bowPicture['texture']);
			glActiveTexture(GL_TEXTURE0 + self::DEPTH_UNIT);
			glBindTexture(GL_TEXTURE_2D, $this->sceneDepth['texture']);

			if(!isset($this->sent[$p]))
			{
				glUniform1i($p->location('uBowPicture'), self::BOW_UNIT);
				glUniform1i($p->location('uSceneDepth'), self::DEPTH_UNIT);
				glUniform2f($p->location('uBowDepth'), self::BOW_BEGIN, self::BOW_DEPTH);
				$this->sent[$p] = true;
			}

			glUniform3f($p->location('uForward'), ...$forward);
			glUniform3f($p->location('uRight'), ...$right);
			glUniform3f($p->location('uUp'), ...$up);
			glUniform2f($p->location('uScreen'), ...$lens);

			glUniform3f($p->location('uAxis'), ...$axis);
			glUniform3f($p->location('uAcross'), ...$across);
			glUniform3f($p->location('uOver'), ...$over);
			glUniform2f($p->location('uPixel'), 1 / max(1, $width), 1 / max(1, $height));

			// The bands stand where the bow begins, so nothing nearer is touched or even looked at.
			glUniform1f($p->location('uDepth'), $depth(self::BOW_BEGIN));
			glUniform2f($p->location('uDepthMap'), $scale, $matrix[14]);

			glBlendFuncSeparate(GL_ONE_MINUS_DST_COLOR, GL_ONE, GL_ZERO, GL_ONE);

			foreach($bands as [$inner, $outer])
			{
				glUniform2f($p->location('uBand'), deg2rad($inner), deg2rad($outer));
				glDrawArrays(GL_TRIANGLE_STRIP, 0, 2 * self::RING_PIECES + 2);
			}
		}

		if($box !== null && !$copied)
		{
			$p = $this->sheetProgram ??= new Program(
				file_get_contents($root . 'overlay.vert')
				, file_get_contents($root . 'rainbow-sheet.frag')
			);

			$p->use();
			glActiveTexture(GL_TEXTURE0 + self::BOW_UNIT);
			glBindTexture(GL_TEXTURE_2D, $this->bowPicture['texture']);

			if(!isset($this->sent[$p]))
			{
				glUniform1i($p->location('uBowPicture'), self::BOW_UNIT);
				glUniform2f($p->location('uBowDepth'), self::BOW_BEGIN, self::BOW_DEPTH);
				// Each sheet sets its own depth for every pixel, so the triangle's own does not matter.
				glUniform1f($p->location('uDepth'), 0.);
				$this->sent[$p] = true;
			}

			glBlendFuncSeparate(GL_ONE_MINUS_DST_COLOR, GL_ONE, GL_ZERO, GL_ONE);

			for($sheet = 0; $sheet < $this->sheets; $sheet++)
			{
				glUniform4f($p->location('uSheet'), $sheet, $this->sheets, $scale, $matrix[14]);
				glDrawArrays(GL_TRIANGLES, 0, 3);
			}
		}

		glBlendFuncSeparate(GL_SRC_ALPHA, GL_ONE_MINUS_SRC_ALPHA, GL_ONE, GL_ONE_MINUS_SRC_ALPHA);
		glActiveTexture(GL_TEXTURE0);
	}

	/**
	 * Scale a direction to length one.
	 *
	 * @param array{0:float,1:float,2:float} $v The direction.
	 * @return array{0:float,1:float,2:float} The same direction, one long.
	 */
	private static function unit(array $v): array
	{
		$length = sqrt($v[0] ** 2 + $v[1] ** 2 + $v[2] ** 2) ?: 1.;

		return [$v[0] / $length, $v[1] / $length, $v[2] / $length];
	}

	/**
	 * Tell which part of the screen a bow's light can fall in: the box around everything within an angle of the
	 * point opposite the sun.
	 *
	 * The edge of that part is a cone about the eye, which shows on screen as an oval, or as an open curve running off
	 * the screen where the cone passes beside the eye. Points round the cone are placed on the screen and boxed. Where
	 * the curve runs off, the box is carried to the screen's edge on that side.
	 *
	 * @param array $camera The camera's forward, right and up directions.
	 * @param array $frame The direction opposite the sun, and two more square to it and to each other.
	 * @param array{0:float,1:float} $lens The picture's width over its height, and the tangent of half the view angle.
	 * @param float $degrees The cone's angle from the point opposite the sun.
	 * @param array{0:int,1:int} $size Render target width and height in pixels.
	 * @return ?array{0:int,1:int,2:int,3:int} Left, bottom, right and top in pixels, or null with none of it on screen.
	 */
	private static function bowBox(array $camera, array $frame, array $lens, float $degrees, array $size): ?array
	{
		[$forward, $right, $up] = $camera;
		[$axis, $across, $over] = $frame;
		[$aspect, $tan] = $lens;
		[$width, $height] = $size;

		$along = cos(deg2rad($degrees));
		$out = sin(deg2rad($degrees));
		$low = [INF, INF];
		$high = [-INF, -INF];
		$before = null;

		for($i = 0; $i <= self::BOX_STEPS; $i++)
		{
			$turn = 2 * M_PI * $i / self::BOX_STEPS;
			$a = $out * cos($turn);
			$b = $out * sin($turn);

			$ray = [
				$axis[0] * $along + $across[0] * $a + $over[0] * $b
				, $axis[1] * $along + $across[1] * $a + $over[1] * $b
				, $axis[2] * $along + $across[2] * $a + $over[2] * $b
			];

			// Across and up as the screen measures them, times how far ahead the point is, and that distance.
			$point = [
				($ray[0] * $right[0] + $ray[1] * $right[1] + $ray[2] * $right[2]) / ($aspect * $tan)
				, ($ray[0] * $up[0] + $ray[1] * $up[1] + $ray[2] * $up[2]) / $tan
				, $ray[0] * $forward[0] + $ray[1] * $forward[1] + $ray[2] * $forward[2]
			];

			if($before !== null && ($before[2] > 1e-4) !== ($point[2] > 1e-4))
			{
				// Between these two the curve passes beside the eye and runs off the screen, this way.
				$t = ($before[2] - 1e-4) / ($before[2] - $point[2]);

				foreach([0, 1] as $k)
				{
					$side = $before[$k] + $t * ($point[$k] - $before[$k]);

					if($side < 0) $low[$k] = -INF;

					if($side > 0) $high[$k] = INF;
				}
			}

			if($point[2] > 1e-4)
			foreach([0, 1] as $k)
			{
				$low[$k] = min($low[$k], $point[$k] / $point[2]);
				$high[$k] = max($high[$k], $point[$k] / $point[2]);
			}

			$before = $point;
		}

		// A little more all round covers the curve bulging between the points.
		$x = [max(-1., $low[0] - .03), min(1., $high[0] + .03)];
		$y = [max(-1., $low[1] - .03), min(1., $high[1] + .03)];

		if($x[0] >= $x[1] || $y[0] >= $y[1]) return null;

		return [
			(int)floor(($x[0] * .5 + .5) * $width)
			, (int)floor(($y[0] * .5 + .5) * $height)
			, (int)ceil(($x[1] * .5 + .5) * $width)
			, (int)ceil(($y[1] * .5 + .5) * $height)
		];
	}

	/**
	 * Copy the depth of the picture being drawn into a texture a bow can read.
	 *
	 * A pass cannot read the depth of the picture it is drawing into, only be tested against it. The copy is what
	 * lets one pass know how far off each pixel is. Not every browser and target allows it: the two depths must be
	 * stored the same way, and no call tells how a canvas stores its own. So the first copy from each target is
	 * followed by one question to the driver, and its answer is kept.
	 *
	 * @param int $width Render target width in pixels.
	 * @param int $height Render target height in pixels.
	 * @param array{0:int,1:int,2:int,3:int} $box The part to copy: its left, bottom, right and top in pixels. The
	 * rest of the texture keeps whatever an earlier frame left there.
	 * @return bool Whether the texture now holds this frame's depth there.
	 */
	private function copyDepth(int $width, int $height, array $box): bool
	{
		$target = $this->parent . ':' . $width . 'x' . $height;

		if(($this->copies[$target] ?? null) === false || !function_exists('glBlitFramebuffer')) return false;

		if($this->sceneDepth && [$this->sceneDepth['width'], $this->sceneDepth['height']] !== [$width, $height])
		$this->releaseDepth();

		if(!$this->sceneDepth)
		{
			$texture = $framebuffer = [];
			glGenTextures(1, $texture);
			glActiveTexture(GL_TEXTURE0 + self::DEPTH_UNIT);
			glBindTexture(GL_TEXTURE_2D, $texture[0]);
			// The one way of storing depth a canvas's own was found to match.
			glTexStorage2D(GL_TEXTURE_2D, 1, GL_DEPTH24_STENCIL8, $width, $height);

			// Depth is read pixel for pixel. A depth texture set to blend its neighbors reads as nothing at all.
			glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, GL_NEAREST);
			glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, GL_NEAREST);
			glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, GL_CLAMP_TO_EDGE);
			glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_T, GL_CLAMP_TO_EDGE);

			glGenFramebuffers(1, $framebuffer);
			glBindFramebuffer(GL_FRAMEBUFFER, $framebuffer[0]);
			glFramebufferTexture2D(GL_FRAMEBUFFER, GL_DEPTH_STENCIL_ATTACHMENT, GL_TEXTURE_2D, $texture[0], 0);
			$complete = glCheckFramebufferStatus(GL_FRAMEBUFFER) === GL_FRAMEBUFFER_COMPLETE;
			glBindFramebuffer(GL_FRAMEBUFFER, $this->parent);

			$this->sceneDepth = [
				'texture' => $texture[0]
				, 'framebuffer' => $framebuffer[0]
				, 'width' => $width
				, 'height' => $height
			];

			if(!$complete)
			{
				$this->releaseDepth();

				return $this->copies[$target] = false;
			}
		}

		$known = $this->copies[$target] ?? null;

		// Errors from earlier in the frame are not this copy's. Zero is no error.
		if($known === null) while(glGetError() !== 0);

		glBindFramebuffer(GL_READ_FRAMEBUFFER, $this->parent);
		glBindFramebuffer(GL_DRAW_FRAMEBUFFER, $this->sceneDepth['framebuffer']);
		glBlitFramebuffer(...$box, ...$box, ...[GL_DEPTH_BUFFER_BIT, GL_NEAREST]);
		glBindFramebuffer(GL_FRAMEBUFFER, $this->parent);

		return $this->copies[$target] = $known ?? glGetError() === 0;
	}

	/**
	 * Release the copy of the scene's depth, which is made again at another size when the canvas changes.
	 *
	 * @return void No value.
	 */
	private function releaseDepth(): void
	{
		if($this->sceneDepth)
		{
			$texture = [$this->sceneDepth['texture']];
			$framebuffer = [$this->sceneDepth['framebuffer']];
			glDeleteTextures(1, $texture);
			glDeleteFramebuffers(1, $framebuffer);
		}

		$this->sceneDepth = [];
	}

	/**
	 * Release the rainbow's picture, which is made again at another size when the canvas changes.
	 *
	 * @return void No value.
	 */
	private function releaseBow(): void
	{
		if($this->bowPicture)
		{
			$texture = [$this->bowPicture['texture']];
			$framebuffer = [$this->bowPicture['framebuffer']];
			glDeleteTextures(1, $texture);
			glDeleteFramebuffers(1, $framebuffer);
		}

		$this->bowPicture = [];
	}

	/**
	 * Release the rays' pictures, which are made again at another size when the detail setting changes.
	 *
	 * @return void No value.
	 */
	private function releaseSpokes(): void
	{
		foreach([$this->spokes, $this->ring] as $target)
		{
			if(!$target) continue;

			$texture = [$target['texture']];
			$framebuffer = [$target['framebuffer']];
			glDeleteTextures(1, $texture);
			glDeleteFramebuffers(1, $framebuffer);
		}

		$this->spokes = $this->ring = [];
	}

	/**
	 * Release the pictures and the programs.
	 *
	 * @return void No value.
	 */
	public function close(): void
	{
		if($this->closed) return;

		$this->closed = true;
		$this->releaseSpokes();
		$this->releaseBow();
		$this->releaseDepth();
		$this->spokeProgram?->close();
		$this->ringProgram?->close();
		$this->rayProgram?->close();
		$this->bowProgram?->close();
		$this->sheetProgram?->close();
		$this->depthProgram?->close();

		if($this->table) glDeleteTextures(1, $this->table);

		if($this->galaxy) glDeleteTextures(1, $this->galaxy);

		if($this->vao) glDeleteVertexArrays(1, $this->vao);

		$this->table = $this->galaxy = $this->vao = $this->rays = $this->bow = [];
	}
}
