<?php
declare(strict_types=1);

namespace TerrainSandbox;

use Phonics\Render\Program;
use TerrainPhonics\Atmosphere;
use TerrainPhonics\AtmosphereRenderer;
use TerrainPhonics\Camera;
use TerrainPhonics\Water;
use TerrainPhonics\WaterAppearance;

/** A baked vehicle, drawn against the landscape and water depth buffer. */
final class VehicleModel
{
	/** Surface tags from 250 up turn about the hinges in the uniform arrays of model.vert, which hold this many. */
	public const FIRST_SURFACE = 250, SURFACES = 5;
	/**
	 * Lamp tags in model.vert: LAMPS tags from FIRST_LAMP up glow, and the last of them and the tag after it turn with
	 * the pop-up headlights. In order: the tail and brake lamps, the high brake lamp, the reversing lamps, the bumper
	 * lamps, the headlamps in the pods, and the pods' covers.
	 */
	public const FIRST_LAMP = 2, LAMPS = 5;
	/** Linear colors of the lamps' light: red lenses, and halogen bulbs behind clear ones. */
	public const RED = [1.0, .012, .003], WHITE = [1.0, .88, .7];
	/**
	 * Radiance of each lamp at full brightness in the shader's linear units, in which full sunlight on a white surface
	 * facing it gives up to 20 / π. A tail lamp glows at TAIL while the headlights are on, and at BRAKE while braking.
	 */
	public const BRAKE = 12.0, TAIL = .48, REVERSE = 7.0, HEADLAMP = 3.5;
	/**
	 * Each headlamp's beam on the ground and water, in the units of the terrain package's SpotLights: candela on the
	 * axis at full brightness, the range in meters, and the cone's inner and outer half-angles in radians.
	 */
	public const BEAM_INTENSITY = 80000.0, BEAM_RANGE = 120.0, BEAM_INNER = .1, BEAM_OUTER = .3;
	/**
	 * Openings of the pods, as Session::carLamps() gives them, between which the rising headlamps clear the car's
	 * nose. Below the first the nose stops all of each beam, and above the second it stops less than 1%.
	 * tests/lamps.php measures both by casting rays over the beams' cones against the Testarossa's mesh.
	 */
	public const BEAM_CLEAR = [.6, .76];
	private Program $program;
	private BakedMesh $mesh;
	/** Pose key driving each hinge slot, and every slot's hinge point and unit axis, flattened for the shader. */
	private array $controls = [], $hingePoints = [], $hingeAxes = [];
	/** The pods and headlamps from lamps.json, or null for a model without lamps. */
	private ?array $lamps;

	/** Upload the baked model once on boarding, or again when the context is restored. */
	/** A chosen paint color from paint(), or null to draw the car in its own. */
	public ?array $paint = null;
	/** The cabin glass's tint and where to find the glass, from glass(), or null for a model without any. */
	public ?array $glass = null;
	/** The window tint cars start with, and the brightest any channel of a tint may be, so glass stays close to black. */
	public const TINT = '#0b0d10', TINT_LIMIT = 64 / 255;

	public function __construct(string $meshFile)
	{
		$hinges = self::hinges($meshFile);
		if($hinges)
		{
			$points = $axes = array_fill(0, self::SURFACES, [0.0, 0.0, 0.0]);
			foreach($hinges as $slot => $hinge)
			{
				$this->controls[$slot] = $hinge['control'];
				$points[$slot] = $hinge['point'];
				$axes[$slot] = $hinge['axis'];
			}
			$this->hingePoints = array_merge(...$points);
			$this->hingeAxes = array_merge(...$axes);
		}
		$this->lamps = self::lamps($meshFile);
		$this->mesh = new BakedMesh($meshFile);
		try
		{
			$this->program = self::program();
			if($this->lamps !== null)
			{
				$this->program->use();
				if(isset($this->lamps['reverseHousing']))
					glUniform4f($this->program->location('uReverseHousing'), ...$this->lamps['reverseHousing']);
				if(isset($this->lamps['brakeHousing']))
					glUniform4f($this->program->location('uBrakeHousing'), ...$this->lamps['brakeHousing']);
				if(isset($this->lamps['lensApertures']))
					glUniform4fv($this->program->location('uLensApertures[0]'), 4, array_merge(...$this->lamps['lensApertures']));
				if(isset($this->lamps['headLenses']))
					glUniform4fv($this->program->location('uHeadLens[0]'), 2,
						array_slice(array_merge(array_merge(...$this->lamps['headLenses']), array_fill(0, 8, 0.)), 0, 8));
				if(isset($this->lamps['tailLens'])) glUniform4f($this->program->location('uTailLens'), ...$this->lamps['tailLens']);
			}
		}
		catch(\Throwable $error)
		{
			$this->mesh->close();
			if(isset($this->program)) $this->program->close();
			throw $error;
		}
	}

	/**
	 * Compile the model shaders, which light the vehicles and the race gates alike.
	 * @return Program A new program in the current context.
	 */
	public static function program(): Program
	{
		$root = dirname(__DIR__) . '/assets/vehicles/';
		$fragment = str_replace(['// OPTICS','// NIGHT LIGHT','// RETROREFLECTION'],
			[WaterAppearance::shaderSource(), AtmosphereRenderer::nightLightingSource(), file_get_contents($root.'../roads/retroreflection.glsl')],
			file_get_contents($root . 'model.frag'));
		return new Program(file_get_contents($root . 'model.vert'), $fragment);
	}

	/**
	 * Bind a model program and set the uniforms that every model drawn this frame shares.
	 * @param Program $p A program from program().
	 * @param Camera $camera Viewing camera.
	 * @param Atmosphere $sky Sunlight and sky state.
	 * @param Water $water Water level and appearance, for models below the surface.
	 * @param int $width Viewport width in pixels.
	 * @param int $height Viewport height in pixels.
	 * @param float $altitude Height in meters at which to measure the sunlight's path through the atmosphere.
	 * @return void Leaves the program in use.
	 */
	public static function light(Program $p, Camera $camera, Atmosphere $sky, Water $water, int $width, int $height,
		float $altitude, ?ModelLight $shared = null): void
	{
		// Several models drawn in one frame can share the lighting they have in common. One drawn alone works it out.
		if($shared === null)
		{
			$environment = $sky->uniforms();
			$transmission = $sky->transmittance($altitude, $environment['sunDirection'][1], 8);
			$view = $camera->viewProjection($width, $height);
		}
		else
		{
			$environment = $shared->environment;
			$transmission = $shared->sunlight($altitude);
			$view = $shared->viewProjection($camera, $width, $height);
		}
		$sun = $environment['sunDirection'];
		$intensity = $environment['sunIntensity'] / M_PI;
		$p->use();
		$water->appearance->bind($p);
		glUniform2f($p->location('uEyeAndWaterHeight'), $camera->position[1], $water->level());
		glUniformMatrix4fv($p->location('uViewProjection'), 1, false, $view);
		glUniform3f($p->location('uSunDirection'), ...$sun);
		glUniform3f($p->location('uSunlight'), $transmission[0]*$intensity, $transmission[1]*$intensity, $transmission[2]*$intensity);
		glUniform1f($p->location('uDaylight'), min(1.0, max(0.0, ($sun[1] + .10)/.15)) * $environment['sunIntensity']/20);
		glUniform3f($p->location('uNightAmbient'), ...$environment['nightAmbient']);
		glUniform1f($p->location('uExposure'), $environment['exposure']);
		glUniform1i($p->location('uDashboard'), 0);
	}

	/**
	 * Read the hinges of the moving surfaces that the importer writes beside a mesh as surfaces.json.
	 * @param string $meshFile Path of the baked mesh.
	 * @return array Hinge slot (the surface tag minus FIRST_SURFACE) => pose key that drives it, a point on the hinge
	 * and its unit axis in model meters. Empty for a mesh without moving surfaces.
	 */
	public static function hinges(string $meshFile): array
	{
		$file = dirname($meshFile) . '/surfaces.json';
		if(!is_file($file)) return [];
		$hinges = [];

		foreach(json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['surfaces'] as $surface)
		{
			$slot = $surface['tag'] - self::FIRST_SURFACE;
			[$x, $y, $z] = $surface['axis'];
			$length = sqrt($x*$x + $y*$y + $z*$z);
			if($slot < 0 || $slot >= self::SURFACES || isset($hinges[$slot]) || !$length)
				throw new \RuntimeException('Invalid vehicle surface');
			$hinges[$slot] = ['control' => $surface['control'], 'point' => array_map('floatval', $surface['point']),
				'axis' => [$x / $length, $y / $length, $z / $length]];
		}

		return $hinges;
	}

	/**
	 * Read the pop-up headlights and the headlamps that the importer writes beside a car's mesh as lamps.json.
	 * @param string $meshFile Path of the baked mesh.
	 * @return array|null 'pods': the hinge's 'point' in model meters, its 'axis', which is +X, and the 'angle' in
	 * radians that opens the pods, with 'covers' set where only covers turn and the headlamps beneath them stay put;
	 * 'headlamps': one beam per pod with the pods open, each a 'position' in model meters and a unit 'direction'.
	 * Null for a mesh without lamps.
	 */
	public static function lamps(string $meshFile): ?array
	{
		$file = dirname($meshFile) . '/lamps.json';
		if(!is_file($file)) return null;
		$lamps = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
		$vector = static fn(mixed $v): bool => is_array($v) && array_is_list($v) && count($v) === 3
			&& count(array_filter($v, static fn($n): bool => is_int($n) || is_float($n))) === 3;
		$pods = $lamps['pods'] ?? null;
		if(!$vector($pods['point'] ?? null) || ($pods['axis'] ?? null) !== [1, 0, 0]
			|| !is_float($pods['angle'] ?? null) || !is_array($lamps['headlamps'] ?? null))
			throw new \RuntimeException('Invalid vehicle lamps');
		foreach($lamps['headlamps'] as $beam)
			if(!$vector($beam['position'] ?? null) || !$vector($beam['direction'] ?? null))
				throw new \RuntimeException('Invalid vehicle headlamp');
		return $lamps;
	}

	/**
	 * Work out the light each lamp gives off for model.vert's uLampGlow.
	 * @param array $lamps Levels from Session::carLamps(): 'brake', 'reverse' and 'headlamps', from 0 to 1.
	 * @return list<float> Linear RGB radiance for each lamp tag from FIRST_LAMP, flattened.
	 */
	public static function lampGlow(array $lamps): array
	{
		$light = static fn(array $color, float $radiance): array => array_map(
			static fn(float $channel): float => $channel * $radiance, $color);
		$headlamps = $light(self::WHITE, self::HEADLAMP * $lamps['headlamps']);
		return array_merge($light(self::RED, max(self::BRAKE * $lamps['brake'], self::TAIL * $lamps['headlamps'])),
			$light(self::RED, self::BRAKE * $lamps['brake']), $light(self::WHITE, self::REVERSE * $lamps['reverse']),
			$headlamps, $headlamps);
	}

	/**
	 * Find where a car's headlamps shine from and toward, for lighting the ground and water ahead.
	 * @param array $lamps The car's pods and headlamps from lamps().
	 * @param array $pose Pose as draw() takes it, with the levels from Session::carLamps() under 'lamps'.
	 * @return list<array> One beam per pod: its 'position' and unit 'direction' in world meters, and its 'level' from
	 * 0 to 1, the headlamps' brightness scaled by how much of the beam clears the nose as the pods open (BEAM_CLEAR).
	 * The beams swing with pods that carry their lamps, stay put behind covers that drop away from fixed lamps, and
	 * turn with the body, so a car on its side or roof shines them wherever its nose points.
	 */
	public static function beams(array $lamps, array $pose): array
	{
		$basis = self::basis($pose);
		// The headlamps are listed with the pods open. Turn them back about +X to the pods' current angle, unless
		// only the covers move.
		$angle = empty($lamps['pods']['covers']) ? $lamps['pods']['angle'] * ($pose['lamps']['pods'] - 1) : 0.0;
		$c = cos($angle); $s = sin($angle);
		[, $hingeY, $hingeZ] = $lamps['pods']['point'];

		// The nose hides the headlamps until the pods lift them clear, so no light reaches the ground through the body.
		[$hidden, $clear] = self::BEAM_CLEAR;
		$rise = $lamps['pods']['angle'] === 0.0 ? 1.0
			: max(0.0, min(1.0, ($pose['lamps']['pods'] - $hidden) / ($clear - $hidden)));
		$level = $pose['lamps']['headlamps'] * $rise * $rise * (3 - 2 * $rise);

		$world = static fn(array $v): array => [$basis[0]*$v[0] + $basis[3]*$v[1] + $basis[6]*$v[2],
			$basis[1]*$v[0] + $basis[4]*$v[1] + $basis[7]*$v[2], $basis[2]*$v[0] + $basis[5]*$v[1] + $basis[8]*$v[2]];

		$beams = [];
		foreach($lamps['headlamps'] as ['position' => [$x, $y, $z], 'direction' => [$dx, $dy, $dz]])
		{
			$y -= $hingeY; $z -= $hingeZ;
			$at = $world([$x, $hingeY + $y*$c - $z*$s, $hingeZ + $y*$s + $z*$c]);
			$beams[] = ['position' => [$pose['x'] + $at[0], $pose['y'] + $at[1], $pose['z'] + $at[2]],
				'direction' => $world([$dx, $dy*$c - $dz*$s, $dy*$s + $dz*$c]),
				'level' => $level];
		}

		return $beams;
	}

	/**
	 * Build the spot lights for Scene::setSpotLights() from a car's headlamps.
	 * @param array $lamps The car's pods and headlamps from lamps().
	 * @param array $pose Pose as draw() takes it, with the levels from Session::carLamps() under 'lamps'.
	 * @return list<array> One light per beam from beams(), its intensity scaled by the beam's level. Empty while the
	 * headlamps are dark or the nose still hides them. By day the beams keep their physical brightness: they barely
	 * show in sunlight but light the ground in a shadow.
	 */
	public static function spotLights(array $lamps, array $pose): array
	{
		$beams = self::beams($lamps, $pose);
		if(!$beams || $beams[0]['level'] <= 0) return [];

		$lights = [];
		foreach($beams as $beam)
			$lights[] = ['position' => $beam['position'], 'direction' => $beam['direction'], 'color' => self::WHITE,
				'intensity' => self::BEAM_INTENSITY * $beam['level'], 'range' => self::BEAM_RANGE,
				'inner' => self::BEAM_INNER, 'outer' => self::BEAM_OUTER];
		return $lights;
	}

	/**
	 * Turn a vehicle pose into its rotation.
	 * @param array $pose 'yaw', 'pitch' and 'roll' in radians. Positive pitch raises the nose and positive roll
	 * lowers local +X.
	 * @return list<float> Column-major 3x3 basis: the world directions of local +X, +Y and +Z.
	 */
	public static function basis(array $pose): array
	{
		$cy = cos($pose['yaw']);   $sy = sin($pose['yaw']);
		$cp = cos($pose['pitch']); $sp = sin($pose['pitch']);
		$cr = cos($pose['roll']);  $sr = sin($pose['roll']);
		return [
			$cy*$cr + $sy*$sp*$sr, -$cp*$sr, -$sy*$cr + $cy*$sp*$sr,
			$cy*$sr - $sy*$sp*$cr,  $cp*$cr, -$sy*$sr - $cy*$sp*$cr,
			$sy*$cp,                 $sp,      $cy*$cp
		];
	}

	/**
	 * Render the current vehicle pose in meters, with local +Z pointing forward.
	 * @param array $pose Position, orientation and moving parts. A car with lamps also reads the levels from
	 * Session::carLamps() under 'lamps'; without them its lamps keep the last levels drawn, dark at first.
	 */
	/**
	 * Read a paint color the player typed for a car.
	 * @param array $car The car's catalog entry, with its own paint and where the mesh keeps it.
	 * @param string $hex Six hexadecimal digits, with or without a leading #.
	 * @return array{float,float,float,float,float,float,float}|null The car's own color and how to find it (1 for a
	 *         vertex color, 2 for a color printed in the texture), then the chosen color, each channel 0 to 1 in
	 *         sRGB. Null when the value is not a color, the car has no paint to change or it is the car's own color.
	 */
	public static function paint(array $car, string $hex): ?array
	{
		$channels = static fn(string $value): ?array => preg_match('/^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', trim($value), $m) === 1
			? [hexdec($m[1]) / 255, hexdec($m[2]) / 255, hexdec($m[3]) / 255] : null;
		$from = $channels((string)($car['paint'] ?? ''));
		$to = $channels($hex);
		$where = ['vertex' => 1., 'texture' => 2.][$car['paintIn'] ?? ''] ?? null;
		if($from === null || $to === null || $where === null || $from === $to) return null;

		return [...$from, $where, ...$to];
	}

	/**
	 * Work out how a car's cabin glass is drawn.
	 * @param array $car The car's catalog entry, which says where the mesh keeps its glass.
	 * @param string|null $hex A tint the player chose, as six hexadecimal digits, or null for the usual one.
	 * @return array{float,float,float,float,float,float,float,float}|null The tint in sRGB, darkened until no channel
	 *         passes TINT_LIMIT; then 1 for window parts alone, 2 for those and a vertex color, or 3 for those and gray
	 *         printed in the texture; then the four numbers that color or gray is found by. Null when the catalog
	 *         names no glass.
	 */
	public static function glass(array $car, ?string $hex = null): ?array
	{
		$channels = static fn(string $value): ?array => preg_match('/^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', trim($value), $m) === 1
			? [hexdec($m[1]) / 255, hexdec($m[2]) / 255, hexdec($m[3]) / 255] : null;
		$tint = $channels($hex ?? '') ?? $channels(self::TINT);
		$brightest = max($tint);
		if($brightest > self::TINT_LIMIT) $tint = array_map(static fn(float $c): float => $c * self::TINT_LIMIT / $brightest, $tint);

		return match($car['glassIn'] ?? null) {
			'tag' => [...$tint, 1., 0., 0., 0., 0.],
			'vertex' => ($from = $channels((string)($car['glass'] ?? ''))) === null ? null : [...$tint, 2., ...$from, 0.],
			'print' => count($car['glassPrint'] ?? []) === 4 ? [...$tint, 3., ...array_map('floatval', array_values($car['glassPrint']))] : null,
			default => null,
		};
	}

	public function draw(array $pose, Camera $camera, Atmosphere $sky, Water $water, int $width, int $height,
		?ModelLight $shared = null): void
	{
		$basis = $pose['basis'] ?? self::basis($pose);
		$p = $this->program;
		self::light($p, $camera, $sky, $water, $width, $height, $pose['y'], $shared);
		if(isset($pose['power']) && $this->controls)
			glUniform1f($p->location('uEngineThrust'), Jet::thrustLevel($pose['power']));
		if(isset($pose['wheelSpin']))
		{
			glUniform4f($p->location('uWheelTravel'), ...$pose['wheelTravel']);
			[$left,$right] = Car::frontWheelAngles($pose['steering']);
			glUniform4f($p->location('uWheelAngles'), $pose['wheelSpin'], $left, $right, $pose['rearWheelSpin']);
			$layout = $this->lamps['wheelLayout'] ?? [Car::FRONT_TRACK / 2, Car::REAR_TRACK / 2, Car::WHEELBASE / 2, Car::TIRE_RADIUS];
			glUniform4f($p->location('uWheelLayout'), ...$layout);
			glUniform1f($p->location('uRearHubHeight'), $this->lamps['rearHubHeight'] ?? $layout[3]);
		}
		if($this->controls)
		{
			$angles = array_fill(0, self::SURFACES, 0.0);
			foreach($this->controls as $slot => $control) $angles[$slot] = (float)($pose[$control] ?? 0.0);
			glUniform3fv($p->location('uHingePoint[0]'), self::SURFACES, $this->hingePoints);
			glUniform3fv($p->location('uHingeAxis[0]'), self::SURFACES, $this->hingeAxes);
			glUniform1fv($p->location('uHingeAngle[0]'), self::SURFACES, $angles);
		}
		if($this->lamps !== null && isset($pose['lamps']))
		{
			glUniform3fv($p->location('uLampGlow[0]'), self::LAMPS, self::lampGlow($pose['lamps']));
			glUniform2f($p->location('uPodHinge'), $this->lamps['pods']['point'][1], $this->lamps['pods']['point'][2]);
			glUniform1f($p->location('uPodAngle'), $this->lamps['pods']['angle'] * $pose['lamps']['pods']);
		}
		glUniformMatrix3fv($p->location('uRotation'), 1, false, $basis);
		glUniform3f($p->location('uOrigin'), $pose['x'] - $camera->position[0], $pose['y'] - $camera->position[1],
			$pose['z'] - $camera->position[2]);
		// The paint can change between frames, so it is set each time, to nothing when the car keeps its own.
		$paint = $this->paint ?? [0., 0., 0., 0., 0., 0., 0.];
		glUniform4f($p->location('uPaintFrom'), ...array_slice($paint, 0, 4));
		glUniform3f($p->location('uPaintTo'), ...array_slice($paint, 4));
		$tinted = $this->glass ?? [0., 0., 0., 0., 0., 0., 0., 0.];
		glUniform4f($p->location('uGlassTint'), ...array_slice($tinted, 0, 4));
		glUniform4f($p->location('uGlassFrom'), ...array_slice($tinted, 4));
		$this->mesh->bind();
		$glass = $this->lamps['glassIndices'] ?? 0;
		if($glass)
		{
			$opaque = $this->mesh->indexCount - $glass;
			$this->mesh->drawRange(0, $opaque);
			if($this->glass !== null)
			{
				// The glass parts hold the cabin windows and clear covers such as lamp lenses. The windows are
				// opaque, so they are drawn first and hide what is behind them. The covers stay see-through.
				glUniform1f($p->location('uGlassPass'), 1.);
				$this->mesh->drawRange($opaque, $glass);
				glUniform1f($p->location('uGlassPass'), 2.);
			}
			glDepthMask(false);
			glEnable(GL_BLEND);
			glBlendFuncSeparate(GL_SRC_ALPHA, GL_ONE_MINUS_SRC_ALPHA, GL_ZERO, GL_ONE);
			glUniform1f($p->location('uGlassTransparency'), 1 - $this->lamps['glassOpacity']);
			$this->mesh->drawRange($opaque, $glass);
			glUniform1f($p->location('uGlassTransparency'), 0.);
			glUniform1f($p->location('uGlassPass'), 0.);
			glDisable(GL_BLEND);
			glDepthMask(true);
		}
		else $this->mesh->draw();
		glBindVertexArray(0);
	}

	/** Release the context-local handles owned by the vehicle. */
	public function close(): void
	{
		$this->mesh->close();
		$this->program->close();
	}
}
