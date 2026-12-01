<?php
declare(strict_types=1);
namespace TerrainSandbox;

use Phonics\Render\Program;
use TerrainPhonics\Camera;
use TerrainPhonics\Landscape;

/**
 * Draws the blasts of projectile impacts: a white-hot flash, a lumpy fireball that cools from white through orange
 * into soot, and smoke that rises and drifts with the wind for several seconds.
 *
 * Each blast is one instanced draw of camera-facing squares built in the vertex shader from the blast's center and
 * age: the flash, five fireball lobes, and twenty-four smoke puffs. About a third of the puffs form a sooty column that
 * keeps rising; the rest are dust thrown out low that spreads and settles. Their lumpy edges come from a tiling noise
 * table drawn once on the GPU. Every particle fades out over the last meter and a half above the ground under the
 * blast, so none is cut off by the terrain. The flash's light on the land comes from the scene (Scene::$flashes).
 *
 * At the scene's economical detail a blast has twelve smoke puffs, two fifths larger so the cloud keeps its size, and
 * each smoke pixel reads the noise table once instead of three times: about half the cost, with a coarser cloud.
 */
final class BlastRenderer
{
	private const NOISE = 256;
	private int $puffs;
	private Program $program;
	private array $vao = [], $noise = [];
	/** @var array<string,float> Ground height under each blast, looked up once per place. */
	private array $grounds = [];

	/**
	 * Choose how much each blast draws.
	 *
	 * @param bool $economical True for the scene's economical detail: half the smoke puffs, larger, with one noise
	 * lookup each. False draws twenty-four puffs.
	 */
	public function __construct(private readonly bool $economical = false)
	{
		$this->puffs = $economical ? 12 : 24;
		$define = $economical ? "#define ECONOMY\n" : '';
		$this->program = new Program(str_replace('// ECONOMY', $define, <<<'GLSL'
#version 300 es
// ECONOMY
// One instance per particle, drawn last to first: 0 the flash, 1 to 5 fireball lobes, then smoke puffs.
uniform mat4 uViewProjection;
uniform vec3 uEye, uRight, uUp, uWind, uCenter;
uniform float uAge;
uniform int uCount;
out vec2 vDisk; out vec3 vWorld; flat out int vKind; flat out float vSeed, vColumn; out float vLife;
float hash(float n) { return fract(sin(n * 12.9898 + 4.1414) * 43758.5453); }
vec3 dome(float n, float lift) {
	// A direction on the upper half sphere, leaning up by lift.
	float a = 6.2832 * hash(n), y = mix(lift, 1., hash(n + 7.)), r = sqrt(1. - y * y);
	return vec3(r * cos(a), y, r * sin(a));
}
void main() {
	int id = uCount - 1 - gl_InstanceID, kind = id == 0 ? 0 : id <= 5 ? 1 : 2;
	float seed = float(id) * 1.7 + 3.;
	vec2 corner = vec2(float(gl_VertexID & 1), float((gl_VertexID >> 1) & 1)) * 2. - 1.;
	vec3 center; float radius, life;
	vColumn = 0.;
	if(kind == 0) {
		life = uAge / .11;
		center = uCenter + vec3(0., 1., 0.);
		radius = 2.5 + 7. * (1. - exp(-uAge / .03));
	} else if(kind == 1) {
		life = uAge / .55;
		float grow = 1. - exp(-uAge / .07);
		center = uCenter + dome(seed, .25) * 3.2 * grow + vec3(0., 1.5 + 3.5 * uAge, 0.);
		radius = (2.5 + 3.3 * grow) * mix(.75, 1.2, hash(seed + 3.));
	} else {
		float delay = .04 + .12 * hash(seed + 11.), t = max(uAge - delay, 0.);
		bool column = hash(seed + 13.) < .35;
		life = (uAge - delay) / mix(4., 7., hash(seed + 5.));
		float grow = 1. - exp(-t / .35);
		vec3 reach = column ? vec3(2.5, 6., 2.5) : vec3(9., 2.2, 9.);
		float climb = column ? 1.6 * t : .35 * t;
		center = uCenter + dome(seed, column ? .75 : .02) * reach * grow + vec3(0., 1.2 + climb, 0.)
			+ uWind * t * (column ? 1. : .7);
		radius = (column ? 2.4 + 2.8 * grow + .5 * t : 1.8 + 3.4 * grow + .8 * t) * mix(.6, 1.35, hash(seed + 9.));
		#ifdef ECONOMY
		radius *= 1.4; // half the puffs, each larger, so the cloud keeps its size
		#endif
		vColumn = column ? 1. : 0.;
	}
	// Fireball and smoke squares are a third wider than the shape, so lumps reaching past its edge still fit.
	float room = kind == 0 ? 1. : 1.35;
	vKind = kind; vSeed = seed; vLife = life; vDisk = corner * room;
	if(life < 0. || life >= 1.) { gl_Position = vec4(2., 2., 2., 1.); return; }
	vWorld = center + (corner.x * uRight + corner.y * uUp) * radius * room;
	gl_Position = uViewProjection * vec4(vWorld - uEye, 1.);
}
GLSL), str_replace('// ECONOMY', $define, <<<'GLSL'
#version 300 es
// ECONOMY
precision highp float;
in vec2 vDisk; in vec3 vWorld; flat in int vKind; flat in float vSeed, vColumn; in float vLife;
uniform float uAge, uGround, uSkyLight;
uniform vec3 uSmokeLit;
// Four octaves of smooth noise, drawn once into a tiling texture sixteen noise cells across.
uniform sampler2D uNoise;
out vec4 color;
float fbm(vec2 p) { return texture(uNoise, p / 16.).r; }
void main() {
	float r = length(vDisk);
	if(r > 1.3) discard; // outside every shape, before any noise
	// Soft against the ground: fade out over the last meter and a half above it instead of cutting off.
	float ground = smoothstep(0., 1.5, vWorld.y - uGround);
	if(vKind == 0) {
		float core = exp(-r * r * 6.), halo = exp(-r * 2.6) * .35 * (1. - smoothstep(.75, 1., r));
		color = vec4(vec3(1., .93, .78) * (core * 3. + halo) * (1. - smoothstep(.2, 1., vLife)) * ground, 0.);
		return;
	}
	// Lumpy edges: noise that boils slowly outward. Nothing reaches the square's edge, however far a lump bulges.
	vec2 p = vDisk * 1.7 + vSeed * 3.7;
	float edge = 1. - smoothstep(1.05, 1.3, r);
	#ifdef ECONOMY
	float boil = vKind == 1 ? fbm(p * .9 - vec2(0., uAge * 2.2) + fbm(p * 1.6 + uAge * .2) * .8)
		: fbm(p * .9 - vec2(0., uAge * .35));
	#else
	float boil = fbm(p * .9 - vec2(0., uAge * (vKind == 1 ? 2.2 : .35)) + fbm(p * 1.6 + uAge * .2) * .8);
	#endif
	float body = 1. - r + .55 * (boil - .5);
	if(vKind == 1) {
		float density = smoothstep(.02, .3, body) * edge;
		// Hot at the heart early, cooling outward and over its short life into dark smoke.
		float heat = clamp(body * 1.6 + .25 - vLife * 1.35 + (boil - .5) * .5, 0., 1.);
		vec3 fire = mix(vec3(.55, .07, .01), vec3(1., .42, .05), smoothstep(.1, .45, heat));
		fire = mix(fire, vec3(1., .9, .6), smoothstep(.55, .9, heat));
		float glow = smoothstep(.05, .35, heat) * 2.4 * (1. - smoothstep(.5, 1., vLife));
		vec3 soot = vec3(.07, .06, .055) * (.4 + .6 * uSkyLight);
		float a = density * mix(.55, .9, vLife) * (1. - smoothstep(.75, 1., vLife)) * ground;
		color = vec4((fire * glow + soot * (1. - min(glow, 1.))) * a, a);
		return;
	}
	// Smoke: larger billows with a sharper edge, lit from above by the sky. Economical detail reuses one lookup.
	#ifdef ECONOMY
	float lumps = boil - .5;
	#else
	float lumps = fbm(p * .6 + vec2(0., uAge * .12)) - .5;
	#endif
	body = 1. - r + .6 * (boil - .5) + .5 * lumps;
	float density = smoothstep(0., .3, body) * edge;
	float shade = .5 + .4 * vDisk.y + .55 * lumps + .25 * (boil - .5);
	// The column is soot, the low cloud is dust, browner near the ground.
	vec3 dark = mix(vec3(.17, .15, .12), vec3(.09, .085, .08), vColumn);
	vec3 light = mix(vec3(.55, .5, .42), vec3(.42, .41, .4), vColumn);
	vec3 smoke = uSmokeLit * mix(dark, light, clamp(shade, 0., 1.));
	float fadeIn = smoothstep(0., .04, vLife), fadeOut = 1. - smoothstep(.3, 1., vLife);
	float a = density * mix(.55, .75, vColumn) * fadeIn * fadeOut * ground;
	color = vec4(smoke * a, a);
}
GLSL));
		glGenVertexArrays(1, $this->vao);
	}

	/**
	 * Draw the blasts after the opaque scene, depth-tested against it.
	 *
	 * @param list<array{0:float,1:float,2:float,3:float}> $blasts Where each blast is and its age, from
	 * FlightTrails::blasts().
	 * @param Camera $camera Camera defining the viewpoint and projection.
	 * @param int $width Render target width in pixels.
	 * @param int $height Render target height in pixels.
	 * @param float $night Night visibility, from 0 by day to 1 at night.
	 * @param array{0:float,1:float,2:float} $wind Wind velocity in meters per second, which the smoke drifts with.
	 * @param Landscape $land Landscape whose ground the particles fade against.
	 * @param float $water Water level, the ground over water.
	 * @return void No value.
	 */
	public function draw(array $blasts, Camera $camera, int $width, int $height, float $night, array $wind,
		Landscape $land, float $water): void
	{
		if(!$blasts) return;

		$this->noise();
		$p = $this->program;
		$p->use();
		[, $right, $up] = $camera->basis();
		glUniformMatrix4fv($p->location('uViewProjection'), 1, false, $camera->viewProjection($width, $height));
		glUniform3f($p->location('uEye'), ...$camera->position);
		glUniform3f($p->location('uRight'), ...$right);
		glUniform3f($p->location('uUp'), ...$up);
		glUniform3f($p->location('uWind'), ...$wind);
		glUniform1i($p->location('uCount'), 6 + $this->puffs);
		glUniform1f($p->location('uSkyLight'), 1. - .9 * $night);
		glUniform3f($p->location('uSmokeLit'), 1. - .91 * $night, 1. - .9 * $night, 1. - .87 * $night);
		glActiveTexture(GL_TEXTURE0);
		glBindTexture(GL_TEXTURE_2D, $this->noise[0]);
		glUniform1i($p->location('uNoise'), 0);
		glBindVertexArray($this->vao[0]);
		glDepthMask(false);
		glEnable(GL_BLEND);
		// Premultiplied: smoke covers what is behind it, the flash and fire add light.
		glBlendFuncSeparate(GL_ONE, GL_ONE_MINUS_SRC_ALPHA, GL_ZERO, GL_ONE);
		$live = [];

		foreach($blasts as [$x, $y, $z, $age])
		{
			$key = round($x) . ':' . round($z);
			$live[$key] = $this->grounds[$key] ??= $this->ground($land, $water, $x, $z, $y);
			glUniform3f($p->location('uCenter'), $x, $y, $z);
			glUniform1f($p->location('uAge'), $age);
			glUniform1f($p->location('uGround'), $live[$key]);
			glDrawArraysInstanced(GL_TRIANGLE_STRIP, 0, 4, 6 + $this->puffs);
		}

		$this->grounds = $live;
		glDisable(GL_BLEND);
		glDepthMask(true);
		glBindVertexArray(0);
	}

	/**
	 * The ground under a blast: the land or water there, or far below for one well above it, such as an airburst.
	 */
	private function ground(Landscape $land, float $water, float $x, float $z, float $y): float
	{
		$half = $land->recipe()['worldSize'] / 2;
		$ground = max($water, $land->height(max(-$half, min($half, $x)), max(-$half, min($half, $z))));

		return $y - $ground > 6. ? -1e6 : $ground;
	}

	/** Draw the noise table once: value noise on a lattice of 16 cells and three finer octaves, all tiling. */
	private function noise(): void
	{
		if($this->noise) return;

		$fill = new Program(<<<'GLSL'
#version 300 es
void main() { vec2 p = vec2(float((gl_VertexID << 1) & 2), float(gl_VertexID & 2)); gl_Position = vec4(p * 2. - 1., 0., 1.); }
GLSL, <<<'GLSL'
#version 300 es
precision highp float;
out vec4 color;
float lattice(vec2 i, float cells) { i = mod(i, cells); return fract(sin(dot(i, vec2(127.1, 311.7)) + cells * 1.7) * 43758.5453); }
float noise(vec2 p, float cells) {
	vec2 i = floor(p), f = fract(p); f = f * f * (3. - 2. * f);
	return mix(mix(lattice(i, cells), lattice(i + vec2(1., 0.), cells), f.x),
		mix(lattice(i + vec2(0., 1.), cells), lattice(i + 1., cells), f.x), f.y);
}
void main() {
	vec2 uv = gl_FragCoord.xy / 256.;
	color = vec4(.5 * noise(uv * 16., 16.) + .28 * noise(uv * 32., 32.) + .15 * noise(uv * 64., 64.)
		+ .07 * noise(uv * 128., 128.), 0., 0., 1.);
}
GLSL);
		glGenTextures(1, $this->noise);
		glBindTexture(GL_TEXTURE_2D, $this->noise[0]);
		glTexStorage2D(GL_TEXTURE_2D, 9, GL_R8, self::NOISE, self::NOISE);
		$framebuffer = [];
		$parent = glGetIntegerv(GL_FRAMEBUFFER_BINDING);
		$viewport = glGetIntegerv(GL_VIEWPORT);
		glGenFramebuffers(1, $framebuffer);
		glBindFramebuffer(GL_FRAMEBUFFER, $framebuffer[0]);
		glFramebufferTexture2D(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_TEXTURE_2D, $this->noise[0], 0);
		glViewport(0, 0, self::NOISE, self::NOISE);
		glDisable(GL_DEPTH_TEST);
		glDisable(GL_BLEND);
		$fill->use();
		glBindVertexArray($this->vao[0]);
		glDrawArrays(GL_TRIANGLES, 0, 3);
		glBindFramebuffer(GL_FRAMEBUFFER, is_array($parent) ? (int)$parent[0] : $parent);
		glViewport(...(is_array($viewport) ? $viewport : [0, 0, 1, 1]));
		glEnable(GL_DEPTH_TEST);
		glDeleteFramebuffers(1, $framebuffer);
		$fill->close();
		glGenerateMipmap(GL_TEXTURE_2D);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, GL_LINEAR_MIPMAP_LINEAR);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, GL_LINEAR);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, GL_REPEAT);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_T, GL_REPEAT);
	}

	/**
	 * Whether this renderer draws at economical detail.
	 *
	 * @return bool True for economical detail.
	 */
	public function economical(): bool { return $this->economical; }

	/** Release the GL objects. */
	public function close(): void
	{
		if($this->noise) glDeleteTextures(1, $this->noise);

		glDeleteVertexArrays(1, $this->vao);
		$this->program->close();
		$this->noise = [];
	}
}
