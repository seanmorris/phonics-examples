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
	public const TABLE_UNIT = 20, GALAXY_UNIT = 21, RAYS_UNIT = 22, RING_UNIT = 23;
	/** The table's columns and rows, and the galaxy picture's width and height. */
	private const TABLE = [1024, 3], GALAXY = [1024, 256];
	/** How far off, in meters, anything must be for rays to show in front of it. */
	private const RAYS_BEGIN = 1200.;
	/**
	 * How far off, in meters, the sheet of rain stands that a bow is drawn beyond. One sheet, not several at growing
	 * distances: a second pass over the screen cost as much again for a difference that was hard to see.
	 */
	private const RAIN = 800.;

	private array $table = [], $galaxy = [], $vao = [];
	/** The spoke picture and its ring averages: texture, framebuffer, width and height each. */
	private array $spokes = [], $ring = [];
	private ?Program $spokeProgram = null, $ringProgram = null, $rayProgram = null, $bowProgram = null;
	private bool $closed = false, $unsupported = false;
	/** What each program was last given, so nothing is sent twice. */
	private \WeakMap $sent;
	/**
	 * This frame's rays, or empty: the sun's place on the screen, the outermost ring's distance, how far they run,
	 * their color as shown times their strength, and how hard the shadows dim.
	 */
	private array $rays = [];
	/** This frame's rainbow, or empty: its strength as shown, the second bow's share, and the sunlight's color. */
	private array $bow = [];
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

		if($this->closed) return;

		$deck = $controls && $weather ? $weather->deck() : [];

		if($deck)
		{
			$this->planBow($camera, $controls, $sun, $deck);
			$this->planRays($camera, $width, $height, $controls, $sun, $deck);
		}

		if(($ice || $this->bow) && !$this->table) $this->loadTable();

		if(($galaxy && !$this->galaxy && !$this->unsupported) || $this->rays)
		{
			$parent = glGetIntegerv(GL_FRAMEBUFFER_BINDING);
			$parent = is_array($parent) ? (int)$parent[0] : $parent;
			glDisable(GL_DEPTH_TEST);
			glDisable(GL_CULL_FACE);
			glDisable(GL_SCISSOR_TEST);
			glDisable(GL_BLEND);

			if(!$this->vao) glGenVertexArrays(1, $this->vao);

			glBindVertexArray($this->vao[0]);

			if($galaxy && !$this->galaxy && !$this->unsupported) $this->drawGalaxy();

			if($this->rays) $this->drawSpokes($camera, $width, $height, $weather, $economical);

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
	 * Decide whether this frame can show rays, and where the sun sits on the screen.
	 *
	 * Rays need broken cloud, an eye below it, and the sun up and on the screen or just off it.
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

		[$forward, $right, $up] = $camera->basis();
		$ahead = $forward[0] * $sun[0] + $forward[1] * $sun[1] + $forward[2] * $sun[2];

		if($ahead <= .05) return;

		$aspect = $width / max(1, $height);
		$tangent = tan($camera->fov / 2);
		$x = ($right[0] * $sun[0] + $right[1] * $sun[1] + $right[2] * $sun[2]) / ($ahead * $tangent * $aspect);
		$y = ($up[0] * $sun[0] + $up[1] * $sun[1] + $up[2] * $sun[2]) / ($ahead * $tangent);
		// They fade out as the sun leaves the screen, and in again as it rises.
		$shown = (1. - self::ramp(1.2, 2., max(abs($x), abs($y)))) * self::ramp(-.035, .03, $sun[1])
			* self::ramp(5., 10., $c['coverage']) * (1. - self::ramp(90., 97., $c['coverage']));

		if($shown <= 0.) return;

		$at = [.5 + .5 * $x, .5 + .5 * $y];
		$far = .5;

		// The farthest corner of the screen from the sun sets the outermost ring.
		foreach([[0, 0], [1, 0], [0, 1], [1, 1]] as [$cx, $cy])
		$far = max($far, hypot(($cx - $at[0]) * $aspect, $cy - $at[1]));

		$level = $c['sunRays'] / 100.;
		$strength = 1.2 * $level * $shown;
		$shadow = 2. * $c['rayShadow'] / 100. * $shown * min(1., $level);
		$tint = self::tint($sun[1], $deck[3]);

		$this->rays = [
			$at
			, min($far, 4.)
			, $c['raySpread'] / 100.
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

		[$at, $far] = $this->rays;
		[$forward, $right, $up] = $camera->basis();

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

		glUniform3f($p->location('uForward'), ...$forward);
		glUniform3f($p->location('uRight'), ...$right);
		glUniform3f($p->location('uUp'), ...$up);
		glUniform3f($p->location('uEye'), ...$camera->position);
		glUniform2f($p->location('uScreen'), $width / max(1, $height), tan($camera->fov / 2));
		glUniform2f($p->location('uSunAt'), ...$at);
		glUniform2f($p->location('uSpokes'), $far, $economical ? 16. : 24.);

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
			[$at, $far, $spread, $light] = $this->rays;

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
			glUniform2f($p->location('uSunAt'), ...$at);
			glUniform3f($p->location('uRayLook'), $aspect, $far, $spread);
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

		if($this->bow)
		{
			[$strength, $second, $tint] = $this->bow;

			$p = $this->bowProgram ??= new Program(
				file_get_contents($root . 'overlay.vert')
				, str_replace(
					'// WEATHER'
					, file_get_contents($root . 'weather.glsl')
					, file_get_contents($root . 'rainbow.frag')
				)
			);

			$p->use();
			$weather->bind($p);
			glActiveTexture(GL_TEXTURE0 + self::TABLE_UNIT);
			glBindTexture(GL_TEXTURE_2D, $this->table[0]);

			if(!isset($this->sent[$p]))
			{
				glUniform1i($p->location('uSkyTable'), self::TABLE_UNIT);
				$this->sent[$p] = true;
			}

			glUniform3f($p->location('uForward'), ...$forward);
			glUniform3f($p->location('uRight'), ...$right);
			glUniform3f($p->location('uUp'), ...$up);
			glUniform3f($p->location('uEye'), ...$camera->position);
			glUniform3f($p->location('uSun'), ...$this->sun);
			glUniform2f($p->location('uScreen'), $aspect, tan($camera->fov / 2));
			glUniform3f($p->location('uBowTint'), ...$tint);
			glBlendFuncSeparate(GL_ONE_MINUS_DST_COLOR, GL_ONE, GL_ZERO, GL_ONE);

			glUniform1f($p->location('uDepth'), $depth(self::RAIN));
			glUniform3f($p->location('uBow'), $strength, $second, self::RAIN);
			glDrawArrays(GL_TRIANGLES, 0, 3);
		}

		glBlendFuncSeparate(GL_SRC_ALPHA, GL_ONE_MINUS_SRC_ALPHA, GL_ONE, GL_ONE_MINUS_SRC_ALPHA);
		glActiveTexture(GL_TEXTURE0);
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
		$this->spokeProgram?->close();
		$this->ringProgram?->close();
		$this->rayProgram?->close();
		$this->bowProgram?->close();

		if($this->table) glDeleteTextures(1, $this->table);

		if($this->galaxy) glDeleteTextures(1, $this->galaxy);

		if($this->vao) glDeleteVertexArrays(1, $this->vao);

		$this->table = $this->galaxy = $this->vao = $this->rays = $this->bow = [];
	}
}
