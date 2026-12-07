<?php
declare(strict_types=1);
namespace TerrainSandbox;

use Phonics\Render\Program;

/**
 * Draws the two models the front menu shows in its panels, each into a texture the panel then frames: the chosen
 * car turning on a dark floor in front of the title art's sunset, and a relief block of the chosen track.
 *
 * Both are baked meshes. The car is the one the sandbox drives, lit here by a low sun and a soft light from the
 * viewer's side. The relief is built by MenuRelief while the menu is up.
 */
final class MenuModels
{
	/** Relief vertex tags, as the bake script writes them: the road's dark edge and its cream middle. */
	private const EDGE = 10, ROAD = 11;

	private const SKY = <<<'GLSL'
vec3 sunsetSky(vec3 d, vec3 sun){
	vec3 c = mix(vec3(1.25,.62,.34), vec3(.62,.28,.62), smoothstep(0., .25, d.y));
	c = mix(c, vec3(.16,.09,.38), smoothstep(.25, .9, d.y));
	c = mix(vec3(.07,.05,.10), c, smoothstep(-.06, .02, d.y));
	return c + vec3(3.,1.6,.6) * pow(max(dot(d, sun), 0.), 90.);
}
GLSL;

	private const ART_VERTEX = <<<'GLSL'
#version 300 es
uniform vec4 uRegion; // left, top, width and height of the art to show, as fractions of it
out vec2 vUv, vScreen;
const vec2 corners[6] = vec2[6](vec2(-1,-1), vec2(1,-1), vec2(1,1), vec2(-1,-1), vec2(1,1), vec2(-1,1));
void main(){
	vScreen = corners[gl_VertexID];
	vUv = uRegion.xy + (vScreen * vec2(.5, -.5) + .5) * uRegion.zw;
	gl_Position = vec4(vScreen, 0., 1.);
}
GLSL;

	private const ART = <<<'GLSL'
#version 300 es
precision highp float;
in vec2 vUv, vScreen;
uniform sampler2D uArt;
uniform vec4 uTint; // color, then how far the corners darken
out vec4 color;
void main(){ color = vec4(texture(uArt, vUv).rgb * uTint.rgb * (1. - uTint.a * dot(vScreen, vScreen) * .5), 1.); }
GLSL;

	private const CAR_VERTEX = <<<'GLSL'
#version 300 es
layout(location=0) in vec3 aPosition;
layout(location=1) in vec3 aNormal;
layout(location=2) in vec2 aUv;
layout(location=3) in vec4 aPaint;
layout(location=4) in vec2 aSurface;
uniform mat4 uViewProjection;
uniform mat3 uRotation;
uniform float uMirror;
uniform vec4 uPaintFrom; // the car's own paint, then 1 for a vertex color or 2 for one printed in the texture
uniform vec3 uPaintTo;   // the color chosen in its place
uniform vec4 uGlassTint, uGlassFrom; // the cabin glass's tint and how the glass is found, as in the sandbox's car shader
out vec3 vWorld, vNormal, vLocal;
flat out float vGlass;
out vec2 vUv;
flat out vec4 vPaint;
flat out vec2 vSurface;
void main(){
	vLocal = aPosition;
	vWorld = uRotation * aPosition; vNormal = uRotation * aNormal;
	vWorld.y *= uMirror; vNormal.y *= uMirror;
	vUv = aUv; vPaint = aPaint; vSurface = aSurface;
	if(uPaintFrom.w == 1. && distance(aPaint.rgb, uPaintFrom.rgb) < .02) vPaint.rgb = uPaintTo;
	int tag = int(aSurface.y * 255. + .5);
	vGlass = tag == 231 ? 1. : 0.;
	if(uGlassTint.w == 2. && distance(aPaint.rgb, uGlassFrom.rgb) < .02) vGlass = 1.;
	// Deep red lens plastic, as the sandbox's own car shader has it.
	if(tag == 2 || tag == 3) vPaint.rgb *= .48;
	gl_Position = uViewProjection * vec4(vWorld, 1.);
}
GLSL;

	private const CAR = <<<'GLSL'
#version 300 es
precision highp float;
in vec3 vWorld, vNormal, vLocal;
in vec2 vUv;
flat in vec4 vPaint;
flat in vec2 vSurface;
uniform sampler2D uAtlas;
uniform vec4 uLensApertures[4]; // printed lamp openings: tail, reverse, then two at the front, as |x|, y and half sizes
uniform vec3 uEye, uSun;
uniform float uMirror;
uniform vec4 uPaintFrom;
uniform vec3 uPaintTo;
uniform vec4 uGlassTint, uGlassFrom;
flat in float vGlass;
out vec4 color;
// SKY
vec3 linearColor(vec3 c){ return mix(c / 12.92, pow((c + .055) / 1.055, vec3(2.4)), step(vec3(.04045), c)); }
// Swap a car's own paint for a chosen color in one texel of its printed texture. A texel is paint when it has the
// paint's hue and is not gray. Its brightness carries over, so printed shading stays, and a texel where the paint
// blends into a white stripe or a dark edge keeps the same share of white or dark.
vec3 repaint(vec3 print, vec3 from, vec3 to)
{
	float high = max(print.r, max(print.g, print.b)), low = min(print.r, min(print.g, print.b)), chroma = high - low;
	float fromHigh = max(from.r, max(from.g, from.b)), fromLow = min(from.r, min(from.g, from.b)), fromChroma = fromHigh - fromLow;
	float sameHue = smoothstep(.80, .95, dot(normalize((print - low) / max(chroma, 1e-4) + 1e-4), normalize((from - fromLow) / max(fromChroma, 1e-4) + 1e-4)));
	float share = clamp(chroma / max(high, 1e-4) * fromHigh / max(fromChroma, 1e-4), 0., 1.);
	vec3 painted = mix(vec3(high), to * high / max(fromHigh, 1e-4), share);
	return mix(print, min(painted, vec3(1.)), sameHue * smoothstep(.08, .16, chroma));
}
void main(){
	vec3 n = normalize(gl_FrontFacing ? vNormal : -vNormal), v = normalize(uEye - vWorld);
	// The mirrored copy's triangles wind the other way.
	if(uMirror < 0.) n = -n;
	vec3 base = linearColor(vPaint.rgb);
	int tag = int(vSurface.y * 255. + .5);
	if(vSurface.y > .5){
		vec3 print = texture(uAtlas, vUv).rgb;
		// The body and the panels around printed lamps carry the car's paint, as in the sandbox's own car shader.
		if(uPaintFrom.w == 2. && (tag == 224 || tag == 229)){
			// A printed lamp is not paint, even where its lens is the paint's own red.
			float lens = 0.;
			if(tag == 229){
				vec2 pos = vec2(abs(vLocal.x), vLocal.y);
				for(int i = vLocal.z < 0. ? 0 : 2; i < (vLocal.z < 0. ? 2 : 4); i++){
					vec4 a = uLensApertures[i];
					if(a.z <= 0.) continue;
					vec2 d = abs((pos - a.xy) / (a.zw * 1.06)), sq = d * d;
					lens = max(lens, 1. - smoothstep(.75, 1., dot(sq, sq)));
				}
			}
			print = mix(repaint(print, uPaintFrom.rgb, uPaintTo), print, lens);
		}
		base *= linearColor(print);
	}
	// Cabin glass is opaque and takes the car's tint, found as the sandbox finds it.
	bool cabinGlass = uGlassTint.w > 0. && vGlass > .5;
	if(uGlassTint.w == 3. && !cabinGlass && tag == 224){
		vec3 raw = texture(uAtlas, vUv).rgb;
		float high = max(raw.r, max(raw.g, raw.b)), low = min(raw.r, min(raw.g, raw.b));
		cabinGlass = high - low < .07 && high > uGlassFrom.x && high < uGlassFrom.y && vLocal.y > uGlassFrom.z && vLocal.z > uGlassFrom.w;
	}
	if(cabinGlass) base = linearColor(uGlassTint.rgb) * .3;
	float rough = cabinGlass ? .08 : max(vPaint.a, .08), metal = cabinGlass ? 0. : vSurface.x, gloss = mix(96., 3., rough);
	vec3 f0 = mix(vec3(.04), base, metal), diffuse = base * (1. - metal);
	float shine = pow(max(dot(n, normalize(v + uSun)), 0.), gloss) * (gloss + 2.) / 8.;
	vec3 light = mix(vec3(.10,.06,.15), vec3(.44,.32,.58), n.y * .5 + .5) * (diffuse + metal * f0)
		+ vec3(2.7,1.6,.98) * max(dot(n, uSun), 0.) * (diffuse + f0 * shine);
	// A soft light from the viewer's side, so the near flank is not a silhouette.
	vec3 fillFrom = normalize(vec3(-.35, .55, -.76));
	light += vec3(.95,.80,.92) * max(dot(n, fillFrom), 0.) * (diffuse + f0 * pow(max(dot(n, normalize(v + fillFrom)), 0.), gloss) * (gloss + 2.) / 8.);
	float fresnel = pow(1. - max(dot(n, v), 0.), 5.);
	light += sunsetSky(reflect(-v, n), uSun) * mix(f0, vec3(1.), fresnel) * (1. - rough) * .55;
	if(tag == 2 || tag == 226) light += vec3(1.5,.10,.04) * .5;
	color = vec4(pow(light / (1. + light * .55), vec3(1. / 2.2)), 1.);
}
GLSL;

	private const FLOOR_VERTEX = <<<'GLSL'
#version 300 es
uniform mat4 uViewProjection;
out vec3 vWorld;
const vec2 corners[6] = vec2[6](vec2(-1,-1), vec2(1,-1), vec2(1,1), vec2(-1,-1), vec2(1,1), vec2(-1,1));
void main(){ vWorld = vec3(corners[gl_VertexID].x * 70., 0., corners[gl_VertexID].y * 70.); gl_Position = uViewProjection * vec4(vWorld, 1.); }
GLSL;

	private const FLOOR = <<<'GLSL'
#version 300 es
precision highp float;
in vec3 vWorld;
uniform vec3 uEye, uSun;
uniform vec4 uShadow; // car half width, half length, sine and cosine of its turn
uniform float uSheen; // 0 draws the solid floor, 1 the layer that dims the mirrored car
out vec4 color;
// SKY
void main(){
	float dist = length(vWorld.xz);
	vec3 v = normalize(uEye - vWorld), r = reflect(-v, vec3(0., 1., 0.));
	float grazing = pow(1. - v.y, 5.);
	vec3 c = vec3(.040,.026,.060) + sunsetSky(r, uSun) * (.03 + .20 * grazing) + vec3(1.4,.62,.24) * pow(max(dot(r, uSun), 0.), 40.) * .7;
	vec2 q = vec2(vWorld.x * uShadow.w - vWorld.z * uShadow.z, vWorld.x * uShadow.z + vWorld.z * uShadow.w) / uShadow.xy;
	c *= 1. - .8 * smoothstep(1.3, .5, length(q));
	c += vec3(.9,.8,1.) * smoothstep(.035, .0, abs(dist - 3.25)) * .22;
	c = pow(c / (1. + c * .55), vec3(1. / 2.2));
	// The floor fades into the art's sea well before the horizon.
	float a = mix(1., mix(.62, .97, smoothstep(2.5, 9., dist)), uSheen) * smoothstep(50., 18., dist);
	color = vec4(c * a, a);
}
GLSL;

	private const RELIEF_VERTEX = <<<'GLSL'
#version 300 es
layout(location=0) in vec3 aPosition;
layout(location=1) in vec3 aNormal;
layout(location=2) in vec2 aUv;
layout(location=3) in vec4 aPaint;
layout(location=4) in vec2 aSurface;
uniform mat4 uViewProjection;
uniform vec3 uEye;
out vec3 vNormal, vColor;
out vec2 vAlong;
out float vDistance;
flat out int vTag;
void main(){
	vNormal = aNormal; vColor = aPaint.rgb; vAlong = aUv;
	vTag = int(aSurface.y * 255. + .5);
	vDistance = distance(aPosition, uEye);
	gl_Position = uViewProjection * vec4(aPosition, 1.);
}
GLSL;

	private const RELIEF = <<<'GLSL'
#version 300 es
precision highp float;
in vec3 vNormal, vColor;
in vec2 vAlong;
in float vDistance;
flat in int vTag;
uniform vec3 uSun;
uniform float uAlpha;
out vec4 color;
void main(){
	vec3 c = vColor;
	// The first stretch of the road is checkered, to mark the start.
	if(vTag == 11 && vAlong.x < .035) c = mix(vec3(.08,.05,.10), vec3(1.), mod(floor(vAlong.x / .035 * 4.) + floor(vAlong.y * 2.), 2.));
	if(vTag < 10){
		vec3 n = normalize(vNormal);
		c *= vec3(.36,.28,.50) * (.55 + .45 * n.y) + vec3(1.55,1.08,.72) * max(dot(n, uSun), 0.);
		c = mix(c, vec3(.42,.22,.50), smoothstep(3., 5.5, vDistance) * .4);
	}
	color = vec4(c * uAlpha, uAlpha);
}
GLSL;

	private Program $artProgram, $carProgram, $floorProgram, $reliefProgram;
	/** Render targets by name: framebuffers, renderbuffers, the resolved texture and its size. */
	private array $targets = [];
	/** @var array<string, BakedMesh> Loaded meshes by file. */
	private array $meshes = [];
	/** Half width, half length and height of each loaded car, for its shadow. */
	private array $extents = [];
	/** Each loaded car's printed lamp openings, as sixteen numbers. */
	private array $apertures = [];
	private array $vao = [];

	/** @param int $art The title art's texture, drawn behind both models. */
	public function __construct(private readonly int $art)
	{
		$this->artProgram = new Program(self::ART_VERTEX, self::ART);
		$this->carProgram = new Program(self::CAR_VERTEX, str_replace('// SKY', self::SKY, self::CAR));
		$this->floorProgram = new Program(self::FLOOR_VERTEX, str_replace('// SKY', self::SKY, self::FLOOR));
		$this->reliefProgram = new Program(self::RELIEF_VERTEX, self::RELIEF);
		glGenVertexArrays(1, $this->vao);
	}

	/** Make or reuse a multisampled target of this size, with a plain texture to resolve it into. */
	private function target(string $name, int $width, int $height): array
	{
		$target = $this->targets[$name] ?? null;
		if($target !== null && $target['width'] === $width && $target['height'] === $height) return $target;
		if($target !== null) $this->free($target);
		$framebuffers = $renderbuffers = $texture = [];
		glGenFramebuffers(2, $framebuffers);
		glGenRenderbuffers(2, $renderbuffers);
		glGenTextures(1, $texture);
		$samples = max(1, min(4, (int)glGetIntegerv(GL_MAX_SAMPLES)));
		glBindRenderbuffer(GL_RENDERBUFFER, $renderbuffers[0]);
		glRenderbufferStorageMultisample(GL_RENDERBUFFER, $samples, GL_RGBA8, $width, $height);
		glBindRenderbuffer(GL_RENDERBUFFER, $renderbuffers[1]);
		glRenderbufferStorageMultisample(GL_RENDERBUFFER, $samples, GL_DEPTH_COMPONENT24, $width, $height);
		glBindFramebuffer(GL_FRAMEBUFFER, $framebuffers[0]);
		glFramebufferRenderbuffer(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_RENDERBUFFER, $renderbuffers[0]);
		glFramebufferRenderbuffer(GL_FRAMEBUFFER, GL_DEPTH_ATTACHMENT, GL_RENDERBUFFER, $renderbuffers[1]);
		glActiveTexture(GL_TEXTURE0);
		glBindTexture(GL_TEXTURE_2D, $texture[0]);
		glTexStorage2D(GL_TEXTURE_2D, 1, GL_RGBA8, $width, $height);
		foreach([GL_TEXTURE_MIN_FILTER => GL_LINEAR, GL_TEXTURE_MAG_FILTER => GL_LINEAR, GL_TEXTURE_WRAP_S => GL_CLAMP_TO_EDGE, GL_TEXTURE_WRAP_T => GL_CLAMP_TO_EDGE] as $key => $value)
			glTexParameteri(GL_TEXTURE_2D, $key, $value);
		glBindFramebuffer(GL_FRAMEBUFFER, $framebuffers[1]);
		glFramebufferTexture2D(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_TEXTURE_2D, $texture[0], 0);
		$target = ['framebuffers' => $framebuffers, 'renderbuffers' => $renderbuffers, 'texture' => $texture, 'width' => $width, 'height' => $height];
		if(glCheckFramebufferStatus(GL_FRAMEBUFFER) !== GL_FRAMEBUFFER_COMPLETE)
		{
			$this->free($target);
			throw new \RuntimeException('Cannot create the menu model target.');
		}

		return $this->targets[$name] = $target;
	}

	private function free(array $target): void
	{
		glDeleteFramebuffers(2, $target['framebuffers']);
		glDeleteRenderbuffers(2, $target['renderbuffers']);
		glDeleteTextures(1, $target['texture']);
	}

	/** Bind a target's multisampled side and clear it. */
	private function open(array $target): void
	{
		glBindFramebuffer(GL_FRAMEBUFFER, $target['framebuffers'][0]);
		glViewport(0, 0, $target['width'], $target['height']);
		glDepthMask(true);
		glClearColor(0, 0, 0, 1);
		glClear(GL_COLOR_BUFFER_BIT | GL_DEPTH_BUFFER_BIT);
		glDisable(GL_CULL_FACE);
	}

	/** Copy a target's samples into its texture and return to the framebuffer drawn before it. */
	private function resolve(array $target, int $previous): int
	{
		glBindFramebuffer(GL_READ_FRAMEBUFFER, $target['framebuffers'][0]);
		glBindFramebuffer(GL_DRAW_FRAMEBUFFER, $target['framebuffers'][1]);
		glBlitFramebuffer(0, 0, $target['width'], $target['height'], 0, 0, $target['width'], $target['height'], GL_COLOR_BUFFER_BIT, GL_NEAREST);
		glBindFramebuffer(GL_FRAMEBUFFER, $previous);
		glBindVertexArray(0);
		glDepthFunc(GL_LESS);
		glDepthMask(true);

		return $target['texture'][0];
	}

	/** Fill the open target with a region of the title art. */
	private function art(array $region, array $tint): void
	{
		glDisable(GL_DEPTH_TEST);
		glDisable(GL_BLEND);
		$p = $this->artProgram;
		$p->use();
		glUniform1i($p->location('uArt'), 0);
		glUniform4f($p->location('uRegion'), ...$region);
		glUniform4f($p->location('uTint'), ...$tint);
		glActiveTexture(GL_TEXTURE0);
		glBindTexture(GL_TEXTURE_2D, $this->art);
		glBindVertexArray($this->vao[0]);
		glDrawArrays(GL_TRIANGLES, 0, 6);
	}

	private function mesh(string $file): BakedMesh { return $this->meshes[$file] ??= new BakedMesh($file); }

	/** Column-major perspective matrix times a look-at view. */
	private static function camera(array $eye, array $at, float $fovY, float $aspect, float $near, float $far, float $shift = 0., float $zoom = 1.): array
	{
		$z = self::unit([$eye[0] - $at[0], $eye[1] - $at[1], $eye[2] - $at[2]]);
		$x = self::unit([$z[2], 0., -$z[0]]);
		$y = [$z[1] * $x[2] - $z[2] * $x[1], $z[2] * $x[0] - $z[0] * $x[2], $z[0] * $x[1] - $z[1] * $x[0]];
		$dot = static fn(array $a): float => -($a[0] * $eye[0] + $a[1] * $eye[1] + $a[2] * $eye[2]);
		$view = [$x[0], $y[0], $z[0], 0., $x[1], $y[1], $z[1], 0., $x[2], $y[2], $z[2], 0., $dot($x), $dot($y), $dot($z), 1.];
		$f = $zoom / tan($fovY / 2);
		// The shift slides the picture down, which keeps the horizon low without looking down on the roof.
		$projection = [$f / $aspect, 0., 0., 0., 0., $f, 0., 0., 0., -$shift, ($far + $near) / ($near - $far), -1., 0., 0., 2 * $far * $near / ($near - $far), 0.];
		$out = [];
		for($c = 0; $c < 4; $c++) for($r = 0; $r < 4; $r++)
			$out[] = $projection[$r] * $view[$c * 4] + $projection[4 + $r] * $view[$c * 4 + 1] + $projection[8 + $r] * $view[$c * 4 + 2] + $projection[12 + $r] * $view[$c * 4 + 3];

		return $out;
	}

	private static function unit(array $v): array
	{
		$length = sqrt($v[0] ** 2 + $v[1] ** 2 + $v[2] ** 2) ?: 1.;

		return [$v[0] / $length, $v[1] / $length, $v[2] / $length];
	}

	/**
	 * Draw a car on its turntable.
	 * @param string $file The car's baked mesh.
	 * @param int $width Picture width in pixels.
	 * @param int $height Picture height in pixels.
	 * @param float $turn The turntable's angle in radians.
	 * @param array|null $paint A chosen paint color from VehicleModel::paint(), or null for the car's own.
	 * @param array|null $glass The cabin glass's tint and where it is, from VehicleModel::glass(), or null for none.
	 * @param string $slot Names the picture, so pictures of different cars can be drawn in the same frame.
	 * @return int The texture holding the picture.
	 */
	public function car(string $file, int $width, int $height, float $turn, ?array $paint = null, ?array $glass = null, string $slot = 'car'): int
	{
		$paint ??= [0., 0., 0., 0., 0., 0., 0.];
		$glass ??= [0., 0., 0., 0., 0., 0., 0., 0.];
		$previous = glGetIntegerv(GL_FRAMEBUFFER_BINDING);
		// Each slot keeps a picture of its own, so two cars can be shown at once.
		$target = $this->target($slot, $width, $height);
		$this->open($target);
		$fovY = deg2rad(22.); $eye = [0., 1.15, -6.6]; $at = [0., .55, 0.]; $shift = -.15;
		// Put the art's horizon, 55.3% of the way down it, on the camera's.
		$pitch = atan2($eye[1] - $at[1], hypot($eye[0] - $at[0], $eye[2] - $at[2]));
		$horizon = .5 - .5 * (tan($pitch) / tan($fovY / 2) + $shift); $span = .30;
		$this->art([.005, .553 - $horizon * $span, $span * 941 / 1672 * $width / $height, $span], [1., 1., 1., .12]);
		$matrix = self::camera($eye, $at, $fovY, $width / $height, .3, 200., $shift);
		$sun = self::unit([-.78, .16, .60]);
		[$s, $c] = [sin($turn), cos($turn)];
		$mesh = $this->mesh($file);
		$extent = $this->extents[$file] ??= self::extent($file);
		$apertures = $this->apertures[$file] ??= self::lampOpenings($file);
		$floor = function(float $sheen) use ($matrix, $eye, $sun, $extent, $s, $c): void
		{
			glDisable(GL_DEPTH_TEST);
			glEnable(GL_BLEND);
			glBlendFunc(GL_ONE, GL_ONE_MINUS_SRC_ALPHA);
			$p = $this->floorProgram;
			$p->use();
			glUniformMatrix4fv($p->location('uViewProjection'), 1, false, $matrix);
			glUniform3f($p->location('uEye'), ...$eye);
			glUniform3f($p->location('uSun'), ...$sun);
			glUniform4f($p->location('uShadow'), $extent[0] * 1.08, $extent[1] * 1.04, $s, $c);
			glUniform1f($p->location('uSheen'), $sheen);
			glBindVertexArray($this->vao[0]);
			glDrawArrays(GL_TRIANGLES, 0, 6);
		};
		$draw = function(float $mirror) use ($matrix, $eye, $sun, $mesh, $s, $c, $paint, $glass, $apertures): void
		{
			glEnable(GL_DEPTH_TEST);
			glDepthFunc(GL_LESS);
			glDisable(GL_BLEND);
			$p = $this->carProgram;
			$p->use();
			glUniformMatrix4fv($p->location('uViewProjection'), 1, false, $matrix);
			glUniformMatrix3fv($p->location('uRotation'), 1, false, [$c, 0., -$s, 0., 1., 0., $s, 0., $c]);
			glUniform1f($p->location('uMirror'), $mirror);
			glUniform4f($p->location('uPaintFrom'), ...array_slice($paint, 0, 4));
			glUniform3f($p->location('uPaintTo'), ...array_slice($paint, 4));
			glUniform4fv($p->location('uLensApertures[0]'), 4, $apertures);
			glUniform4f($p->location('uGlassTint'), ...array_slice($glass, 0, 4));
			glUniform4f($p->location('uGlassFrom'), ...array_slice($glass, 4));
			glUniform1i($p->location('uAtlas'), 0);
			glUniform3f($p->location('uEye'), ...$eye);
			glUniform3f($p->location('uSun'), ...$sun);
			$mesh->bind();
			$mesh->draw();
		};
		// The solid floor, the car's mirror image, a sheen over that, then the car itself.
		$floor(0.);
		$draw(-1.);
		$floor(1.);
		glClear(GL_DEPTH_BUFFER_BIT);
		$draw(1.);

		return $this->resolve($target, $previous);
	}

	/** A car's printed lamp openings, from the lamp file beside its mesh. A car with separate lamp parts has none. */
	private static function lampOpenings(string $file): array
	{
		$lamps = is_file(dirname($file) . '/lamps.json') ? json_decode(file_get_contents(dirname($file) . '/lamps.json'), true) : null;

		return array_pad(array_merge(...($lamps['lensApertures'] ?? [[]])), 16, 0.);
	}

	/** Half width and half length of a baked car, read from its vertices. */
	private static function extent(string $file): array
	{
		$data = gzdecode(file_get_contents($file), BakedMesh::MAX_BYTES);
		$count = unpack('V', $data)[1];
		$x = $z = 0.;
		// Every eighth vertex is plenty to find the car's outline.
		for($i = 0; $i < $count; $i += 8)
		{
			$p = unpack('g3', $data, 16 + $i * 28);
			$x = max($x, abs($p[1])); $z = max($z, abs($p[3]));
		}

		return [$x, $z];
	}

	/**
	 * Draw a relief block seen from above and to one side.
	 * @param BakedMesh|null $mesh The block from MenuRelief, or null to draw the backdrop alone until one is ready.
	 * @param array $ranges Its draw ranges: terrain, and edge and road when it has a road.
	 * @param float $yaw The angle the viewer has walked round it, in radians.
	 * @return int The texture holding the picture.
	 */
	public function relief(?BakedMesh $mesh, array $ranges, int $width, int $height, float $yaw): int
	{
		$previous = glGetIntegerv(GL_FRAMEBUFFER_BINDING);
		$target = $this->target('relief', $width, $height);
		$this->open($target);
		$this->art([.16, 0., .52, .52 * 1672 / 941 * $height / $width], [.55, .40, .72, .55]);

		if($mesh === null) return $this->resolve($target, $previous);

		$journey = !empty($ranges['journey']);
		$pitch = $journey ? .46 : .54;
		$distance = $journey ? 4.40 : 3.95;
		$fov = deg2rad($journey ? 13. : 18.5);
		// Center the foreshortened ground in the panel. The journey pivot favors the wider finish row.
		$nearOffset = $journey ? .32 : .22;
		$at = [sin($yaw) * $nearOffset, min(.12, $ranges['top'] * .3), cos($yaw) * $nearOffset - ($journey ? .09 : 0.)];
		$eye = [$at[0] + sin($yaw) * cos($pitch) * $distance, $at[1] + sin($pitch) * $distance, $at[2] + cos($yaw) * cos($pitch) * $distance];
		$p = $this->reliefProgram;
		$p->use();
		glUniformMatrix4fv($p->location('uViewProjection'), 1, false, self::camera($eye, $at, $fov, $width / $height, .2, 20., zoom: .90));
		glUniform3f($p->location('uEye'), ...$eye);
		glUniform3f($p->location('uSun'), ...self::unit([-.62, .42, .66]));
		glUniform1f($p->location('uAlpha'), 1.);
		$mesh->bind();
		glEnable(GL_DEPTH_TEST);
		glDepthFunc(GL_LEQUAL);
		glDisable(GL_BLEND);
		$mesh->drawRange(...$ranges['terrain']);

		if(isset($ranges['road']))
		{
			$mesh->drawRange(...$ranges['edge']);
			$mesh->drawRange(...$ranges['road']);
			// Where a ridge hides the road, show it faintly through the rock.
			glDepthFunc(GL_GREATER);
			glDepthMask(false);
			glEnable(GL_BLEND);
			glBlendFunc(GL_ONE, GL_ONE_MINUS_SRC_ALPHA);
			glUniform1f($p->location('uAlpha'), .28);
			$mesh->drawRange(...$ranges['road']);
		}

		return $this->resolve($target, $previous);
	}

	/** Release the context's handles. */
	public function close(): void
	{
		foreach($this->targets as $target) $this->free($target);
		foreach($this->meshes as $mesh) $mesh->close();
		foreach([$this->artProgram, $this->carProgram, $this->floorProgram, $this->reliefProgram] as $program) $program->close();
		if($this->vao) glDeleteVertexArrays(1, $this->vao);
		$this->targets = $this->meshes = $this->vao = [];
	}
}
