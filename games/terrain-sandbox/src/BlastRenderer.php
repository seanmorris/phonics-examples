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
 * Each blast also throws what it hit, as twenty-four streaks drawn from where each particle was a moment ago to where
 * it is now, flying under gravity and air drag:
 * - On the ground, broad dark jets of soil spike out of the fireball in its first quarter second and spread into the
 *   dust, and clods fly out in arcs and land over two seconds.
 * - On water, thick jets make a white column of spray that rises for a second and falls back, while thinner ones fan
 *   out. The fireball is smaller and shorter, its smoke is white spray, and a low mist rolls out as the column falls.
 *   All of it is gone in about three seconds.
 * - On the car, sparks fly out fast, some downward, yellow-white cooling to orange. Its smoke is mostly soot, with
 *   little dust.
 *
 * At the scene's economical detail a blast has twelve smoke puffs, two fifths larger so the cloud keeps its size, and
 * twelve streaks, and each smoke pixel reads the noise table once instead of three times: about half the cost, with a
 * coarser cloud.
 */
final class BlastRenderer
{
	private const NOISE = 256;
	/** What a blast hit, which sets what it throws. */
	public const GROUND = 0, WATER = 1, CAR = 2, AIR = 3;
	private int $puffs, $streaks;
	private Program $program;
	private array $vao = [], $noise = [];
	/** @var array<string,array{0:float,1:int}> Ground height and surface under each blast, looked up once per place. */
	private array $grounds = [];

	/**
	 * Choose how much each blast draws.
	 *
	 * @param bool $economical True for the scene's economical detail: half the smoke puffs, larger, with one noise
	 * lookup each, and half the streaks. False draws twenty-four of each.
	 */
	public function __construct(private readonly bool $economical = false)
	{
		$this->puffs = $this->streaks = $economical ? 12 : 24;
		$define = $economical ? "#define ECONOMY\n" : '';
		$this->program = new Program(str_replace('// ECONOMY', $define, <<<'GLSL'
#version 300 es
// ECONOMY
// One instance per particle, drawn last to first: smoke puffs, five fireball lobes, the streaks the surface throws,
// then the flash.
uniform mat4 uViewProjection;
uniform vec3 uEye, uRight, uUp, uWind, uCenter;
uniform float uAge, uPixel;
uniform int uCount, uStreaks, uSurface; // surface: 0 ground, 1 water, 2 car, 3 air, which throws nothing
out vec2 vDisk; out vec3 vWorld; flat out int vKind; flat out float vSeed, vColumn, vJet; out float vLife, vFade;
float hash(float n) { return fract(sin(n * 12.9898 + 4.1414) * 43758.5453); }
// Where a thrown particle is after t seconds: launched at v, slowed by air drag k, pulled down by gravity.
vec3 thrown(vec3 v, float k, float t) {
	float e = (1. - exp(-k * t)) / k;
	return vec3(v.x * e, (v.y + 9.8 / k) * e - 9.8 * t / k, v.z * e);
}
vec3 dome(float n, float lift) {
	// A direction on the upper half sphere, leaning up by lift.
	float a = 6.2832 * hash(n), y = mix(lift, 1., hash(n + 7.)), r = sqrt(1. - y * y);
	return vec3(r * cos(a), y, r * sin(a));
}
void main() {
	int order = uCount - 1 - gl_InstanceID;
	int kind = order == 0 ? 0 : order <= uStreaks ? 3 : order <= uStreaks + 5 ? 1 : 2;
	// Fireball lobes are numbered 1 to 5 and puffs from 6, streaks from 0 with seeds of their own.
	int id = kind == 3 ? order - 1 : kind == 0 ? 0 : order - uStreaks;
	float seed = float(id) * 1.7 + (kind == 3 ? 101. : 3.);
	vec2 corner = vec2(float(gl_VertexID & 1), float((gl_VertexID >> 1) & 1)) * 2. - 1.;
	vec3 center; float radius, life;
	vColumn = 0.; vJet = 0.; vFade = 1.;
	if(kind == 3) {
		float h = hash(seed + 21.), h2 = hash(seed + 25.), t = uAge - .01 * hash(seed + 27.);
		vec3 v; float k, tail, width, span;
		if(uSurface == 2) {
			// Sparks: fast, thin, short-lived, some thrown downward.
			v = dome(seed, -.35) * mix(22., 50., h); k = 1.8; tail = .06; width = .045; span = mix(.4, 1.2, h2);
		} else if(uSurface == 1) {
			// Water: thick jets that make the column, spreading into spray as they rise and fall, and thinner ones.
			bool thick = id < uStreaks / 2;
			v = dome(seed, thick ? .95 : .6) * (thick ? mix(12., 21., h) : mix(8., 16., h));
			k = thick ? .45 : .9; tail = thick ? .9 : .25; width = thick ? mix(1.6, 2.8, h2) : mix(.3, .5, h2);
			span = thick ? mix(1.6, 2.3, h2) : mix(1.4, 2.2, h2);
			if(thick) { width *= 1. + .9 * max(t, 0.); vJet = 1.; }
		} else {
			// Ground: broad dark jets of soil that spread into the dust, then clods thrown out in arcs.
			bool jet = id < uStreaks / 3;
			v = dome(seed, jet ? .5 : .3) * (jet ? mix(15., 24., h) : mix(8., 18., h));
			k = jet ? .9 : .35; tail = jet ? .35 : .07; width = jet ? mix(.9, 1.6, h2) : mix(.2, .35, h2);
			span = jet ? mix(.55, .85, h2) : mix(1.6, 2.8, h2);
			if(jet) { width *= 1. + 1.5 * max(t, 0.); vJet = 1.; }
		}
		life = uSurface == 3 ? -1. : t / span;
		vKind = 3; vSeed = seed; vLife = life; vDisk = corner;
		if(life < 0. || life >= 1.) { gl_Position = vec4(2., 2., 2., 1.); return; }
		vec3 start = uCenter + vec3(0., uSurface == 2 ? 0. : .3, 0.);
		vec3 head = start + thrown(v, k, t), back = start + thrown(v, k, max(t - tail, 0.));
		vec3 axis = head - back, toEye = head - uEye;
		if(length(axis) < 1e-3) axis = normalize(v) * 1e-3;
		vec3 side = normalize(cross(axis, toEye)), along = normalize(axis);
		// Never thinner than a pixel and a half: a thinner streak draws that wide, fainter.
		float w = max(width, 1.6 * uPixel * length(toEye));
		vFade = width / w;
		vWorld = mix(back, head, corner.y * .5 + .5) + (along * corner.y + side * corner.x) * w * .5;
		gl_Position = uViewProjection * vec4(vWorld - uEye, 1.);
		return;
	}
	if(kind == 0) {
		life = uAge / .11;
		center = uCenter + vec3(0., 1., 0.);
		radius = 2.5 + 7. * (1. - exp(-uAge / .03));
	} else if(kind == 1) {
		// On water the surface takes much of the blast: a smaller fireball, sooner gone.
		bool water = uSurface == 1;
		float scale = water ? .65 : 1.;
		life = uAge / (water ? .385 : .55);
		float grow = 1. - exp(-uAge / .07);
		center = uCenter + dome(seed, .25) * 3.2 * grow * scale + vec3(0., (1.5 + 3.5 * uAge) * scale, 0.);
		radius = (2.5 + 3.3 * grow) * mix(.75, 1.2, hash(seed + 3.)) * scale;
	} else {
		// On water the column is spray that rises with the jets and falls back after its first half second, and the
		// low cloud is mist that rolls out as it falls. A car throws little dust, so most of its puffs are soot.
		bool water = uSurface == 1, column = hash(seed + 13.) < (uSurface == 2 ? .7 : water ? .5 : .35);
		float delay = water && !column ? .5 + .5 * hash(seed + 11.) : .04 + .12 * hash(seed + 11.);
		float t = max(uAge - delay, 0.), fall = max(t - .6, 0.);
		life = (uAge - delay) / (mix(4., 7., hash(seed + 5.)) * (water ? (column ? .35 : .55) : 1.));
		float grow = 1. - exp(-t / (water && column ? .6 : .35));
		vec3 reach = column ? (water ? vec3(2., 11., 2.) : vec3(2.5, 6., 2.5))
			: (uSurface == 2 ? vec3(4., 1.5, 4.) : water ? vec3(11., .8, 11.) : vec3(9., 2.2, 9.));
		float climb = column ? (water ? -4. * fall * fall : 1.6 * t) : .35 * t;
		center = uCenter + dome(seed, column ? .75 : .02) * reach * grow + vec3(0., 1.2 + climb, 0.)
			+ uWind * t * (column ? 1. : .7);
		radius = (column ? 2.4 + 2.8 * grow + .5 * t : 1.8 + 3.4 * grow + .8 * t) * mix(.6, 1.35, hash(seed + 9.))
			* (water ? (column ? .75 : .8) : 1.);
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
in vec2 vDisk; in vec3 vWorld; flat in int vKind; flat in float vSeed, vColumn, vJet; in float vLife, vFade;
uniform float uAge, uGround, uSkyLight;
uniform vec3 uSmokeLit;
uniform highp int uSurface;
// Four octaves of smooth noise, drawn once into a tiling texture sixteen noise cells across.
uniform sampler2D uNoise;
out vec4 color;
float fbm(vec2 p) { return texture(uNoise, p / 16.).r; }
void main() {
	// Soft against the ground: fade out over the last meter and a half above it instead of cutting off.
	float ground = smoothstep(0., 1.5, vWorld.y - uGround);
	if(vKind == 3) {
		// A streak: across is the distance from its middle line, along runs from its tail (0) to its head (1).
		float across = abs(vDisk.x), along = vDisk.y * .5 + .5;
		if(uSurface == 2) {
			// A spark: brightest at its head, yellow-white cooling to orange. Added, occludes nothing.
			float core = (1. - smoothstep(0., 1., across)) * mix(.1, 1., along) * smoothstep(1., .8, vDisk.y);
			vec3 hot = mix(vec3(1., .78, .4), vec3(1., .34, .05), smoothstep(.1, .7, vLife));
			color = vec4(hot * core * 9. * vFade * (1. - smoothstep(.6, 1., vLife)) * smoothstep(0., .3, vWorld.y - uGround), 0.);
			return;
		}
		// Water and soil: lumpy along the streak, thinning toward its tail, gone at both ends, and the jets break up
		// as they age.
		float n = fbm(vec2(vDisk.x * .9, vDisk.y * 3.) + vSeed * 3.7 + vec2(0., uAge * .7));
		float body = (1. - across) * mix(.25, 1., along) + (.5 + .6 * vLife) * (n - .5) * vJet - .1 - .35 * vLife * vJet;
		float ends = smoothstep(-1., -.2, vDisk.y) * smoothstep(1., .6, vDisk.y);
		float shade = clamp(.6 + .35 * vDisk.x + .4 * (n - .5), 0., 1.);
		vec3 tint = uSurface == 1 ? mix(vec3(.55, .6, .65), vec3(.93, .95, .97), shade)
			: mix(vec3(.06, .05, .04), vec3(.2, .16, .12), shade);
		float a = smoothstep(0., .3, body) * ends * vFade * (uSurface == 1 ? mix(.55, .8, vJet) : .9)
			* (1. - smoothstep(mix(.65, .35, vJet), 1., vLife)) * ground;
		color = vec4(uSmokeLit * tint * a, a);
		return;
	}
	float r = length(vDisk);
	if(r > 1.3) discard; // outside every shape, before any noise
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
		// Over water the fireball's smoke is steam and spray.
		vec3 soot = (uSurface == 1 ? vec3(.5, .52, .55) : vec3(.07, .06, .055)) * (.4 + .6 * uSkyLight);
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
	// Spray and mist are white, a little gray where shaded, and thinner.
	if(uSurface == 1) { dark = vec3(.55, .58, .62); light = vec3(.92, .93, .95); }
	vec3 smoke = uSmokeLit * mix(dark, light, clamp(shade, 0., 1.));
	float fadeIn = smoothstep(0., .04, vLife), fadeOut = 1. - smoothstep(.3, 1., vLife);
	float a = density * mix(.55, .75, vColumn) * fadeIn * fadeOut * ground * (uSurface == 1 ? mix(.35, .7, vColumn) : 1.);
	color = vec4(smoke * a, a);
}
GLSL));
		glGenVertexArrays(1, $this->vao);
	}

	/**
	 * Draw the blasts after the opaque scene, depth-tested against it.
	 *
	 * @param list<array{0:float,1:float,2:float,3:float,4?:bool}> $blasts Where each blast is, its age, and whether it
	 * hit the car, from FlightTrails::blasts().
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
		$count = 6 + $this->puffs + $this->streaks;
		glUniform1i($p->location('uCount'), $count);
		glUniform1i($p->location('uStreaks'), $this->streaks);
		// Meters per pixel at a meter's distance, so a thin streak never draws thinner than a pixel and a half.
		glUniform1f($p->location('uPixel'), 2 * tan($camera->fov / 2) / max(1, $height));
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

		foreach($blasts as $blast)
		{
			[$x, $y, $z, $age] = $blast;
			$key = round($x) . ':' . round($z);
			[$ground, $surface] = $live[$key] = $this->grounds[$key] ??= $this->ground($land, $water, $x, $z, $y);
			glUniform3f($p->location('uCenter'), $x, $y, $z);
			glUniform1f($p->location('uAge'), $age);
			glUniform1f($p->location('uGround'), $ground);
			glUniform1i($p->location('uSurface'), ($blast[4] ?? false) ? self::CAR : $surface);
			glDrawArraysInstanced(GL_TRIANGLE_STRIP, 0, 4, $count);
		}

		$this->grounds = $live;
		glDisable(GL_BLEND);
		glDepthMask(true);
		glBindVertexArray(0);
	}

	/**
	 * The ground under a blast and what it hit: water where the water is above the land there, otherwise the ground.
	 * One well above it, such as a balloon popping, hit nothing: it throws nothing and its ground is far below.
	 *
	 * @return array{0:float,1:int} Ground height and surface.
	 */
	private function ground(Landscape $land, float $water, float $x, float $z, float $y): array
	{
		$half = $land->recipe()['worldSize'] / 2;
		$land = $land->height(max(-$half, min($half, $x)), max(-$half, min($half, $z)));
		$ground = max($water, $land);

		return $y - $ground > 6. ? [-1e6, self::AIR] : [$ground, $water >= $land ? self::WATER : self::GROUND];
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
