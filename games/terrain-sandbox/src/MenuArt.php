<?php
declare(strict_types=1);
namespace TerrainSandbox;

use Phonics\Asset\Resource;
use Phonics\Render\Program;

/**
 * Draws the front menu's look: the title art, chrome-bordered boxes, small cream shapes and the menu lettering.
 *
 * The menu is laid out on a 1280 by 720 page that is fitted inside the canvas, and every position given here is in
 * that page's pixels with Y down. Boxes are drawn first, then shapes, then lettering and pictures from the atlas.
 *
 * One fragment shader draws every box. It measures each pixel's distance to the box's outline, which is a slanted
 * rounded bar, a panel with two cut corners or a thin rule. The border is shaded as a tube with a bright rail each
 * side of a dark groove. The rail that faces up takes the title art's sky and the one that faces down its road.
 */
final class MenuArt
{
	public const WIDTH = 1280., HEIGHT = 720.;
	/** How far a box's top edge sits to the right of its bottom edge, per pixel of height. The lettering leans the same. */
	public const SLANT = .42;
	/**
	 * Pairs the lettering's own spacing leaves too far apart, closed up by these fractions of a capital's height: their
	 * diagonals and overhangs leave three times the gap of straight-sided pairs. The narrow 1 stands in a digit's full
	 * width, so it closes up to whatever comes before it and after it.
	 */
	/** Letter pairs that close up, in capital heights. The race HUD draws the same face and kerns it the same. */
	public const KERN = ['LT' => -.24, 'AT' => -.25, 'RY' => -.11];
	private const ONE_AFTER = -.30, ONE_BEFORE = -.15;
	/** The period's and colon's width, and the gap from the letter before to their dot, as fractions of a capital. */
	private const DOT_WIDTH = .23, DOT_LEAD = .08;
	public const CREAM = [.992, .925, .745];
	/** Box outlines. */
	public const BAR = 0, PANEL = 1, RULE = 2;
	/** Box fills: the focused red, navy, a panel's plum, or none. */
	public const RED = 0, NAVY = 1, PLUM = 2, CLEAR = 3;
	/**
	 * Shapes: a triangle, a pair of chevrons, a ten-segment slider, a disk, a key cap, a direction pad and a
	 * controller's four face buttons with one lit, and a plain rectangle.
	 */
	public const TRIANGLE = 0, CHEVRONS = 1, SLIDER = 2, DISK = 3, KEY = 4, PAD = 5, FACE = 6, RECTANGLE = 7;

	private const QUAD = <<<'GLSL'
#version 300 es
uniform vec4 uRect, uView, uUv;
out vec2 vPos, vUv;
const vec2 corners[6] = vec2[6](vec2(-1,-1), vec2(1,-1), vec2(1,1), vec2(-1,-1), vec2(1,1), vec2(-1,1));
void main(){
	vec2 corner = corners[gl_VertexID];
	vPos = uRect.xy + corner * uRect.zw;
	vUv = mix(uUv.xy, uUv.zw, corner * .5 + .5);
	gl_Position = vec4(vPos * uView.xy + uView.zw, 0., 1.);
}
GLSL;

	private const BACKDROP = <<<'GLSL'
#version 300 es
precision highp float;
in vec2 vPos, vUv;
uniform sampler2D uArt;
uniform float uWash, uSide, uLight;
out vec4 color;
void main(){
	vec3 art = texture(uArt, vUv).rgb;
	vec3 plum = mix(vec3(.245,.05,.30), vec3(.17,.03,.225), smoothstep(100., 720., vPos.y));
	// Selection screens: flat plum under a strip of the art's sky.
	vec3 washed = mix(plum, art * vec3(.80,.62,.98), smoothstep(190., 40., vPos.y) * .92);
	// Menu screens: the art stays on the right, where its car is, and the left darkens for the buttons.
	float left = smoothstep(1010., 330., vPos.x);
	vec3 sided = mix(art * (.9 - .12 * smoothstep(0., 720., vPos.y)), mix(art * .30, plum, .62), left * .94);
	color = vec4(mix(mix(art, sided, uSide), washed, uWash) * uLight, 1.);
}
GLSL;

	private const BOX = <<<'GLSL'
#version 300 es
precision highp float;
in vec2 vPos;
uniform vec2 uCenter, uHalf;
uniform vec4 uShape;  // corner radius, slant, border width, cut-corner size
uniform vec4 uState;  // focus, time, half a device pixel in page pixels, opacity
uniform vec2 uEdges;  // fade toward the ends, shadow strength
uniform int uKind, uFill;
uniform vec4 uGlint[4]; // position from the center, length, strength
uniform sampler2D uArt, uPicture;
uniform vec4 uPictureRect;
out vec4 color;

float parallelogram(vec2 p, float wi, float he, float sk){
	vec2 e = vec2(sk, he);
	p = p.y < 0. ? -p : p;
	vec2 w = p - e; w.x -= clamp(w.x, -wi, wi);
	vec2 d = vec2(dot(w, w), -w.y);
	float s = p.x * e.y - p.y * e.x;
	p = s < 0. ? -p : p;
	vec2 v = p - vec2(wi, 0.); v -= e * clamp(dot(v, e) / dot(e, e), -1., 1.);
	d = min(d, vec2(dot(v, v), wi * he - abs(s)));
	return sqrt(d.x) * sign(-d.y);
}
float smoothMax(float a, float b, float k){ float h = max(k - abs(a - b), 0.) / k; return max(a, b) + h * h * k * .25; }
// Distance in page pixels to the box's outline, negative inside.
float outline(vec2 p){
	if(uKind == 2) return length(vec2(max(abs(p.x) - uHalf.x, 0.), p.y)) - uHalf.y;
	if(uKind == 1){
		vec2 q = abs(p) - (uHalf - uShape.x);
		float d = length(max(q, 0.)) + min(max(q.x, q.y), 0.) - uShape.x;
		// Cut the top-left and bottom-right corners.
		float topLeft = (-(p.x + uHalf.x) - (p.y + uHalf.y) + uShape.w) * .7071;
		float bottomRight = ((p.x - uHalf.x) + (p.y - uHalf.y) + uShape.w) * .7071;
		return smoothMax(smoothMax(d, topLeft, 7.), bottomRight, 7.);
	}
	float r = min(uShape.x, uHalf.y - 1.), he = uHalf.y - r;
	return parallelogram(vec2(p.x, -p.y), uHalf.x - r - abs(uShape.y) * uHalf.y, he, uShape.y * he) - r;
}
// Across the border: a bright rail on each side of a dark groove.
vec3 tube(float s, float facing, vec3 sky, vec3 ground, vec3 groove){
	float a = abs(s);
	float rail = smoothstep(.10, .46, a) * (1. - .30 * smoothstep(.72, 1., a));
	return mix(groove, mix(ground, sky, smoothstep(-.35, .35, facing * sign(s))), rail);
}
void main(){
	vec2 p = vPos - uCenter;
	float border = uShape.z, time = uState.y, aa = uState.z;
	float d = outline(p);
	vec2 g = vec2(outline(p + vec2(.75, 0.)) - outline(p - vec2(.75, 0.)), outline(p + vec2(0., .75)) - outline(p - vec2(0., .75)));
	g /= max(length(g), 1e-4);
	float inside = 1. - smoothstep(-aa, aa, d);
	float t = clamp(-d / border, 0., 1.);
	float band = inside * smoothstep(-border - aa, -border + aa, d);

	// +1 at the border's outer edge, -1 at its inner. The groove wanders a little along the length.
	float along = dot(p, vec2(.9, .45)) + uCenter.x * .7;
	float s = 1. - 2. * t + .30 * sin(along * .013 + time * .7) + .12 * sin(along * .041 - time * .4);
	float hue = .5 + .5 * sin(along * .0075 + time * .3);
	float u = .5 + (vPos.x - 640.) / 1280. * .8 + g.x * .06;
	vec3 sky = textureLod(uArt, vec2(u, .30 - .10 * hue), 4.).rgb, road = textureLod(uArt, vec2(u, .56), 3.).rgb;
	vec3 chrome = tube(s, dot(g, normalize(vec2(.28, -1.))), sky * 1.25 + .42, road * road * 1.6 + .20, sky * sky * .30);
	chrome *= mix(.30, 1., smoothstep(0., .07, t) * smoothstep(1., .93, t));
	// Light from the upper left catches the outer rail, most of all round the corners.
	chrome += vec3(1., .97, 1.) * pow(max(dot(g, normalize(vec2(-.55, -.84))), 0.), 6.) * smoothstep(.2, .7, s) * .55;
	chrome += vec3(1., .80, .92) * pow(max(dot(g, normalize(vec2(.55, .84))), 0.), 6.) * smoothstep(-.2, -.7, s) * .35;
	chrome *= 1. + .20 * uState.x;

	vec3 fill = vec3(0.); float filled = 1.;
	float fromMiddle = abs(p.y) / uHalf.y, shade = 1.06 - .12 * p.y / uHalf.y;
	if(uFill == 0) fill = mix(vec3(.80,.025,.035), vec3(.47,.0,.03), smoothstep(.15, 1.1, fromMiddle)) * shade;
	else if(uFill == 1) fill = mix(vec3(.088,.062,.275), vec3(.045,.03,.165), smoothstep(.1, 1.1, fromMiddle)) * shade;
	else if(uFill == 2) fill = vec3(.215,.035,.245);
	else filled = 0.;
	// A sheen crossing the focused box, parallel to its slanted ends.
	float across = (p.x + p.y * uShape.y) / uHalf.x * .5 + .5;
	fill += exp(-pow((across - (fract(time * .4) * 3. - 1.)) * 6., 2.)) * uState.x * .20;
	fill *= mix(.42, 1., smoothstep(0., 7., -d - border));
	if(uPictureRect.z > uPictureRect.x){
		vec2 at = (p - uPictureRect.xy) / (uPictureRect.zw - uPictureRect.xy);
		if(at.x > 0. && at.x < 1. && at.y > 0. && at.y < 1.){
			vec2 margin = min(p - uPictureRect.xy, uPictureRect.zw - p);
			fill = mix(vec3(.05,.01,.07), texture(uPicture, vec2(at.x, 1. - at.y)).rgb, smoothstep(0., 1.5, min(margin.x, margin.y)));
		}
	}

	float shadow = (1. - smoothstep(-1.5, 2., outline(p - vec2(6., 7.)))) * .80 * uEdges.y;
	vec4 acc = vec4(vec3(.02,.0,.04) * shadow, shadow);
	acc = mix(acc, vec4(fill, 1.), inside * filled);
	acc = mix(acc, vec4(chrome, 1.), band);
	// Warm glints: a long thin streak, a halo and a white core over everything.
	for(int i = 0; i < 4; i++){
		vec4 q = uGlint[i];
		if(q.w <= 0.) continue;
		vec2 v = p - q.xy;
		float twinkle = .8 + .2 * sin(time * 2.3 + float(i) * 1.7 + uCenter.x * .01);
		float streak = exp(-abs(v.x) / q.z * 2.6) * exp(-v.y * v.y / 3.2);
		float core = exp(-dot(v * vec2(.5, 1.), v * vec2(.5, 1.)) / (q.z * q.z * .0035));
		vec2 wide = v * vec2(.36, 1.);
		float halo = exp(-dot(wide, wide) / (q.z * q.z * .040));
		float warm = clamp((streak * .9 + halo * .75) * q.w * twinkle, 0., 1.);
		acc.rgb = mix(acc.rgb, vec3(1., .52, .10), warm * .88) + (vec3(1., .80, .42) * streak * streak * .6 + vec3(1., .95, .82) * core) * q.w * twinkle;
	}
	float fade = uEdges.x > 0. ? smoothstep(1., 1. - uEdges.x, abs(p.x) / uHalf.x) : 1.;
	color = acc * uState.w * fade;
}
GLSL;

	private const SHAPE = <<<'GLSL'
#version 300 es
precision highp float;
in vec2 vPos;
uniform vec2 uCenter, uHalf;
uniform int uKind;
uniform vec4 uOptions; // direction, slider value, half a device pixel in page pixels, opacity
uniform vec3 uColor;
out vec4 color;
const float slant = .42;
float box(vec2 p, vec2 b, float r){ vec2 q = abs(p) - b + r; return length(max(q, 0.)) + min(max(q.x, q.y), 0.) - r; }
float outline(vec2 p){
	if(uKind == 0){ p.x *= uOptions.x; vec2 n = normalize(vec2(uHalf.y, 2. * uHalf.x)); return max(-(p.x + uHalf.x), dot(vec2(p.x - uHalf.x, abs(p.y)), n)); }
	if(uKind == 1){
		float x = p.x + p.y * slant, w = uHalf.x * .5, d = 1e9;
		for(int i = 0; i < 2; i++){
			float q = x - (float(i) - .5) * w * 1.2 + abs(p.y) * (w * .85 / uHalf.y) - w * .5;
			d = min(d, max(abs(q) - uHalf.x * .19, abs(p.y) - uHalf.y));
		}
		return d;
	}
	if(uKind == 3) return length(p) - uHalf.x;
	if(uKind == 4) return box(p, uHalf, 4.);
	if(uKind == 5) return min(box(p, vec2(uHalf.x, uHalf.y * .34), 1.5), box(p, vec2(uHalf.x * .34, uHalf.y), 1.5));
	return box(p, uHalf, 0.);
}
void main(){
	vec2 p = vPos - uCenter;
	float aa = uOptions.z;
	if(uKind == 2){
		// Ten slanted segments, uOptions.y of them lit.
		float x = p.x + p.y * slant + uHalf.x, segment = 2. * uHalf.x / 10.;
		float i = floor(x / segment), f = fract(x / segment);
		float a = (1. - smoothstep(uHalf.y - aa, uHalf.y + aa, abs(p.y))) * step(0., x) * step(x, 2. * uHalf.x) * smoothstep(0., .05, f) * smoothstep(.90, .85, f);
		float lit = smoothstep(-.5, .5, uOptions.y - i - .5);
		a *= mix(.8, 1., lit);
		color = vec4(mix(vec3(.36,.20,.44), uColor, lit) * a, a) * uOptions.w;
		return;
	}
	if(uKind == 6){
		// Four face buttons in a diamond. The lit one is the lowest when uOptions.x is 0 and the right one when 1.
		float r = uHalf.x * .30, reach = uHalf.x - r;
		vec2 chosen = uOptions.x < .5 ? vec2(0., reach) : vec2(reach, 0.);
		float all = min(min(length(p - vec2(0., reach)), length(p + vec2(0., reach))), min(length(p - vec2(reach, 0.)), length(p + vec2(reach, 0.)))) - r;
		float a = 1. - smoothstep(-aa, aa, all), lit = 1. - smoothstep(-aa, aa, length(p - chosen) - r);
		color = vec4(mix(vec3(.45,.30,.52), uColor, lit) * a, a) * uOptions.w;
		return;
	}
	float a = 1. - smoothstep(-aa, aa, outline(p)), shadow = (1. - smoothstep(-aa, aa, outline(p - vec2(1.6, 1.8)))) * .85;
	color = mix(vec4(vec3(.13,.07,.16) * shadow, shadow), vec4(uColor, 1.), a) * uOptions.w;
}
GLSL;

	private const GLYPH_VERTEX = <<<'GLSL'
#version 300 es
layout(location=0) in vec2 aPosition;
layout(location=1) in vec2 aUv;
layout(location=2) in vec4 aColor;
uniform vec4 uView;
out vec2 vUv;
out vec4 vColor;
void main(){ vUv = aUv; vColor = aColor; gl_Position = vec4(aPosition * uView.xy + uView.zw, 0., 1.); }
GLSL;

	private const GLYPH = <<<'GLSL'
#version 300 es
precision highp float;
in vec2 vUv;
in vec4 vColor;
uniform sampler2D uAtlas;
out vec4 color;
void main(){ color = texture(uAtlas, vUv) * vColor; }
GLSL;

	private Program $backdrop, $box, $shape, $glyph;
	/** Glyph and picture rectangles in the atlas, from menu.json. */
	private array $atlas;
	private array $textures = [], $vao = [], $buffer = [];
	private array $boxes = [], $shapes = [];
	private string $quads = '';
	private int $quadCount = 0;
	/** Page pixels to clip space: scale X and Y, then offset X and Y. */
	private array $view = [0., 0., 0., 0.];
	private float $scale = 1., $time = 0., $veil = 0.;
	private array $canvas = [1, 1];
	public readonly int $art;

	/** Load the title art and the atlas, and compile the four programs. */
	public function __construct()
	{
		$dir = dirname(__DIR__) . '/assets/menu/';
		$this->atlas = json_decode(file_get_contents($dir . 'menu.json'), true, flags: JSON_THROW_ON_ERROR);
		$this->backdrop = new Program(self::QUAD, self::BACKDROP);
		$this->box = new Program(self::QUAD, self::BOX);
		$this->shape = new Program(self::QUAD, self::SHAPE);
		$this->glyph = new Program(self::GLYPH_VERTEX, self::GLYPH);
		glGenTextures(2, $this->textures);
		glActiveTexture(GL_TEXTURE0);
		$this->art = $this->textures[0];
		$this->loadArt($dir . 'title.png');
		glBindTexture(GL_TEXTURE_2D, $this->textures[1]);
		glTexImage2D(GL_TEXTURE_2D, 0, GL_RGBA8, $this->atlas['width'], $this->atlas['height'], 0,
			GL_RGBA, GL_UNSIGNED_BYTE, gzdecode(file_get_contents($dir . 'menu.rgba.gz')));
		$this->filter();
		glGenVertexArrays(2, $this->vao);
		glGenBuffers(1, $this->buffer);
		// The second array holds the lettering's corners: a position, an atlas coordinate and a color each.
		glBindVertexArray($this->vao[1]);
		glBindBuffer(GL_ARRAY_BUFFER, $this->buffer[0]);
		foreach([[2, 0], [2, 8], [4, 16]] as $i => [$size, $offset])
		{
			glEnableVertexAttribArray($i);
			glVertexAttribPointer($i, $size, GL_FLOAT, false, 32, $offset);
		}
		glBindVertexArray(0);
	}

	/** Decode the title art with SDL and upload it to the bound unit. */
	private function loadArt(string $path): void
	{
		$source = IMG_Load(Resource::native($path));
		if(!$source) throw new \RuntimeException('Cannot load the title art: ' . SDL_GetError());
		$surface = new \SDL_Surface(0, $source->w, $source->h, 32, 255, 65280, 16711680, -16777216);
		try
		{
			SDL_SetSurfaceBlendMode($source, SDL_BLENDMODE_NONE);
			$whole = new \SDL_Rect(0, 0, $source->w, $source->h);
			if(SDL_UpperBlit($source, null, $surface, $whole) !== 0) throw new \RuntimeException(SDL_GetError());
			glBindTexture(GL_TEXTURE_2D, $this->textures[0]);
			glTexImage2D(GL_TEXTURE_2D, 0, GL_RGBA8, $source->w, $source->h, 0, GL_RGBA, GL_UNSIGNED_BYTE, $surface);
			$this->filter();
		}
		finally
		{
			SDL_FreeSurface($surface);
			SDL_FreeSurface($source);
		}
	}

	/** Smooth the bound texture at every size and stop it repeating. */
	private function filter(): void
	{
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, GL_LINEAR_MIPMAP_LINEAR);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, GL_LINEAR);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, GL_CLAMP_TO_EDGE);
		glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_T, GL_CLAMP_TO_EDGE);
		glGenerateMipmap(GL_TEXTURE_2D);
	}

	/**
	 * Start a frame: fit the page inside the canvas and forget the last frame's drawing.
	 * @param int $width Canvas width in pixels.
	 * @param int $height Canvas height in pixels.
	 * @param float $time Seconds, for the moving sheen and the twinkling glints.
	 */
	public function begin(int $width, int $height, float $time): void
	{
		$this->canvas = [$width, $height];
		$this->scale = min($width / self::WIDTH, $height / self::HEIGHT);
		$left = ($width - self::WIDTH * $this->scale) / 2; $top = ($height - self::HEIGHT * $this->scale) / 2;
		$this->view = [2 * $this->scale / $width, -2 * $this->scale / $height, 2 * $left / $width - 1, 1 - 2 * $top / $height];
		$this->time = $time;
		$this->veil = 0.;
		$this->boxes = $this->shapes = [];
		$this->quads = '';
		$this->quadCount = 0;
	}

	/** Where the canvas's top-left corner falls in page pixels, left of and above the page on a wider or taller canvas. */
	public function corner(): array
	{
		return [-($this->canvas[0] / $this->scale - self::WIDTH) / 2, -($this->canvas[1] / $this->scale - self::HEIGHT) / 2];
	}

	/** Canvas pixels per page pixel. */
	public function scale(): float { return $this->scale; }

	/**
	 * Fill the canvas with the title art.
	 * @param float $wash 0 for the art, 1 for the selection screens' plum under a strip of sky.
	 * @param float $side 0 for the art, 1 to darken its left for a column of buttons.
	 * @param float $light 1 for the art as it is, down to 0 for black, as it fades in.
	 */
	public function backdrop(float $wash, float $side, float $light = 1.): void
	{
		[$width, $height] = $this->prepare();
		// The art covers the canvas whatever its shape. The page keeps its 16:9 frame inside it.
		$w = $width / $this->scale; $h = $height / $this->scale;
		$cover = max($w / self::WIDTH, $h / self::HEIGHT);
		$uw = $w / (self::WIDTH * $cover) / 2; $uh = $h / (self::HEIGHT * $cover) / 2;
		$p = $this->backdrop;
		$p->use();
		glUniform4f($p->location('uRect'), self::WIDTH / 2, self::HEIGHT / 2, $w / 2, $h / 2);
		glUniform4f($p->location('uView'), ...$this->view);
		glUniform4f($p->location('uUv'), .5 - $uw, .5 - $uh, .5 + $uw, .5 + $uh);
		glUniform1i($p->location('uArt'), 0);
		glUniform1f($p->location('uWash'), $wash);
		glUniform1f($p->location('uSide'), $side);
		glUniform1f($p->location('uLight'), max(0., min(1., $light)));
		glActiveTexture(GL_TEXTURE0);
		glBindTexture(GL_TEXTURE_2D, $this->textures[0]);
		glBindVertexArray($this->vao[0]);
		glDrawArrays(GL_TRIANGLES, 0, 6);
	}

	/**
	 * Set the whole canvas as the target, blending premultiplied colors without depth.
	 * @return array{int, int} The canvas's width and height in pixels.
	 */
	private function prepare(): array
	{
		[$width, $height] = $this->canvas;
		glViewport(0, 0, $width, $height);
		glDisable(GL_DEPTH_TEST);
		glDisable(GL_CULL_FACE);
		glEnable(GL_BLEND);
		glBlendFunc(GL_ONE, GL_ONE_MINUS_SRC_ALPHA);

		return [$width, $height];
	}

	/**
	 * Queue a chrome-bordered box.
	 * @param array $box x, y, w and h of the box in page pixels, with any of: kind, fill, radius, border, cut, focus,
	 *        alpha, fade, shadow, glints as [fraction along, -1 top / 1 bottom / 0 middle, length, strength] and
	 *        picture as [texture, left, top, right, bottom] measured from the box's center.
	 */
	public function box(array $box): void { $this->boxes[] = $box; }

	/**
	 * Queue a cream shape with a dark shadow.
	 * @param int $kind One of the shape constants.
	 * @param array $options Any of: dir (1 or -1 for the triangle, 0 or 1 for the lit face button), value (lit
	 *        slider segments), alpha, color.
	 */
	public function shape(int $kind, float $x, float $y, float $w, float $h, array $options = []): void
	{
		$this->shapes[] = [$kind, $x, $y, $w, $h, $options];
	}

	/** The atlas font that draws capitals this tall most cleanly. */
	private function font(float $size): string
	{
		foreach(['small', 'font'] as $name)
			if($this->atlas['metrics'][$name]['cap'] >= $size * $this->scale * .85) return $name;

		return 'large';
	}

	/**
	 * Width of a line of lettering in page pixels.
	 * @param float $size Height of its capitals in page pixels.
	 */
	public function measure(string $text, float $size): float
	{
		$name = $this->font($size);
		$metrics = $this->atlas['metrics'][$name];
		$width = 0.;

		$previous = null;

		foreach(preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) as $char)
		{
			$width += self::kern($previous, $char) * $metrics['cap'] + match(true) { $char === ' ' => $metrics['space'],
				$char === '.' || $char === ':' => $metrics['cap'] * self::DOT_WIDTH, $char === '•' => $metrics['cap'] * .8,
				default => $this->atlas['glyphs'][$name][$char][6] ?? 0 };
			$previous = $char;
		}

		return $width * $size / $metrics['cap'];
	}

	/**
	 * How far to close up two characters, beyond their own advances.
	 * @param string|null $previous The character before, or null at the start.
	 * @param string $char The character.
	 * @return float A fraction of a capital's height, negative to close up.
	 */
	private static function kern(?string $previous, string $char): float
	{
		if($previous === null || $previous === ' ' || $char === ' ') return 0.;

		return (self::KERN[$previous . $char] ?? 0.) + ($char === '1' ? self::ONE_AFTER : 0.) + ($previous === '1' ? self::ONE_BEFORE : 0.);
	}

	/**
	 * Queue a line of lettering. The atlas holds menu and prompt lettering. The period, colon and bullet are drawn as
	 * shapes.
	 * @param float $x Its left, middle or right in page pixels, by align.
	 * @param float $y The middle of its capitals.
	 * @param float $size Height of its capitals.
	 * @param array $options Any of: align ('left', 'center' or 'right'), alpha, color as a tint over the cream.
	 */
	public function text(string $text, float $x, float $y, float $size, array $options = []): void
	{
		$name = $this->font($size);
		$metrics = $this->atlas['metrics'][$name];
		$scale = $size / $metrics['cap'];
		$alpha = $options['alpha'] ?? 1.;
		$color = array_map(static fn(float $c): float => $c * $alpha, $options['color'] ?? [1., 1., 1.]);
		$color[] = $alpha;
		$pen = $x - match($options['align'] ?? 'center') { 'left' => 0., 'right' => 1., default => .5 } * $this->measure($text, $size);
		$top = $y - ($metrics['capTop'] + $metrics['cap'] / 2) * $scale;

		$previous = null;

		foreach(preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) as $char)
		{
			$pen += self::kern($previous, $char) * $size;
			$previous = $char;

			if($char === '•')
			{
				$wide = $metrics['cap'] * .8 * $scale; $r = $size * .19;
				$this->shape(self::DISK, $pen + $wide / 2, $y, 2 * $r, 2 * $r, ['alpha' => $alpha]);
				$pen += $wide;
				continue;
			}
			if($char === '.' || $char === ':')
			{
				// A dot sits on the line just after the letter before. A colon's upper dot stands higher and further
				// right by the lettering's lean.
				$r = $size * .10; $low = $pen + $size * self::DOT_LEAD + $r; $rise = $size * .52;
				$this->shape(self::DISK, $low, $y + $size / 2 - $r, 2 * $r, 2 * $r, ['alpha' => $alpha]);
				if($char === ':') $this->shape(self::DISK, $low + self::SLANT * $rise, $y + $size / 2 - $r - $rise, 2 * $r, 2 * $r, ['alpha' => $alpha]);
				$pen += $metrics['cap'] * self::DOT_WIDTH * $scale;
				continue;
			}
			if($char === ' ') { $pen += $metrics['space'] * $scale; continue; }
			$g = $this->atlas['glyphs'][$name][$char] ?? null;
			if($g === null) continue;
			$this->quad($pen + $g[4] * $scale, $top + $g[5] * $scale, $g[2] * $scale, $g[3] * $scale, $g, $color);
			$pen += $g[6] * $scale;
		}
	}

	/**
	 * Queue a picture from the atlas: the logo or the PRESS START prompt from the title overlay, or the SEAN MORRIS
	 * card and its glint.
	 * @param string $name 'logo', 'start', 'sean' or 'seanGlint'.
	 * @param float $x Left edge in page pixels.
	 * @param float $y Top edge.
	 * @param float $w Width; the height follows the picture's shape.
	 * @param array{float, float} $span The part of its width to draw, as fractions from its left edge.
	 * @return float The height it is drawn at.
	 */
	public function picture(string $name, float $x, float $y, float $w, float $alpha = 1., array $span = [0., 1.]): float
	{
		$rect = $this->atlas['images'][$name];
		$h = $w * $rect[3] / $rect[2];
		[$from, $to] = [max(0., $span[0]), min(1., $span[1])];
		if($to > $from) $this->quad($x + $from * $w, $y, ($to - $from) * $w, $h,
			[$rect[0] + $from * $rect[2], $rect[1], ($to - $from) * $rect[2], $rect[3]], [$alpha, $alpha, $alpha, $alpha]);

		return $h;
	}

	/** Fill the canvas with black instead of the title art, as behind the SEAN MORRIS card. */
	public function blank(): void
	{
		$this->prepare();
		glClearColor(0., 0., 0., 1.);
		glClear(GL_COLOR_BUFFER_BIT);
	}

	/**
	 * Darken the whole canvas over everything else drawn this frame, as the title fades to the demo and back.
	 * @param float $alpha 0 leaves the frame as drawn, 1 covers it in black.
	 */
	public function veil(float $alpha): void { $this->veil = max(0., min(1., $alpha)); }

	/** A picture's height for each unit of its width. */
	public function aspect(string $name): float { $rect = $this->atlas['images'][$name]; return $rect[3] / $rect[2]; }

	/** Where the title overlay holds a picture, as [left, top, width, height] fractions of the overlay. */
	public function overlayRect(string $name): array
	{
		[, , $w, $h, $left, $top] = $this->atlas['images'][$name];
		[$ow, $oh] = $this->atlas['overlay'];

		return [$left / $ow, $top / $oh, $w / $ow, $h / $oh];
	}

	/** Add one atlas rectangle to the lettering batch. */
	private function quad(float $x, float $y, float $w, float $h, array $rect, array $color): void
	{
		$u0 = $rect[0] / $this->atlas['width']; $v0 = $rect[1] / $this->atlas['height'];
		$u1 = ($rect[0] + $rect[2]) / $this->atlas['width']; $v1 = ($rect[1] + $rect[3]) / $this->atlas['height'];
		$x1 = $x + $w; $y1 = $y + $h;
		$this->quads .= pack('g48', ...[
			$x, $y, $u0, $v0, ...$color, $x1, $y, $u1, $v0, ...$color, $x, $y1, $u0, $v1, ...$color,
			$x1, $y, $u1, $v0, ...$color, $x1, $y1, $u1, $v1, ...$color, $x, $y1, $u0, $v1, ...$color,
		]);
		$this->quadCount++;
	}

	/** Draw everything queued since begin(): boxes, shapes, then lettering and pictures. */
	public function flush(): void
	{
		$this->prepare();
		$half = .75 / $this->scale;
		glActiveTexture(GL_TEXTURE0);
		glBindTexture(GL_TEXTURE_2D, $this->textures[0]);
		glBindVertexArray($this->vao[0]);
		$p = $this->box;
		$p->use();
		glUniform4f($p->location('uView'), ...$this->view);
		glUniform1i($p->location('uArt'), 0);
		glUniform1i($p->location('uPicture'), 1);

		foreach($this->boxes as $box)
		{
			$kind = $box['kind'] ?? self::BAR;
			$slant = $kind === self::BAR ? self::SLANT : 0.;
			[$x, $y, $w, $h] = [$box['x'], $box['y'], $box['w'], $box['h']];
			$border = $box['border'] ?? 6.;
			$glints = array_fill(0, 16, 0.);

			foreach($box['glints'] ?? [] as $i => [$along, $edge, $length, $strength])
			{
				$drift = 5 * sin($this->time * .55 + $i * 2.1 + $x * .01);
				// Along a slanted box the top edge sits to the right of the bottom one.
				array_splice($glints, $i * 4, 4, [($along - .5) * ($w - $slant * $h) - $edge * $slant * $h / 2 + $drift, $edge * ($h / 2 - $border / 2), $length, $strength]);
			}

			$picture = $box['picture'] ?? null;
			glUniform4f($p->location('uRect'), $x, $y, $w / 2 + 48, $h / 2 + 48);
			glUniform2f($p->location('uCenter'), $x, $y);
			glUniform2f($p->location('uHalf'), $w / 2, $h / 2);
			glUniform4f($p->location('uShape'), $box['radius'] ?? 11., $slant, $border, $box['cut'] ?? 0.);
			glUniform4f($p->location('uState'), $box['focus'] ?? 0., $this->time, $half, $box['alpha'] ?? 1.);
			glUniform2f($p->location('uEdges'), $box['fade'] ?? 0., $box['shadow'] ?? 1.);
			glUniform1i($p->location('uKind'), $kind);
			glUniform1i($p->location('uFill'), $box['fill'] ?? self::NAVY);
			glUniform4fv($p->location('uGlint[0]'), 4, $glints);
			glUniform4f($p->location('uPictureRect'), ...($picture ? array_slice($picture, 1) : [0., 0., 0., 0.]));
			glActiveTexture(GL_TEXTURE1);
			glBindTexture(GL_TEXTURE_2D, $picture ? $picture[0] : $this->textures[0]);
			glActiveTexture(GL_TEXTURE0);
			glDrawArrays(GL_TRIANGLES, 0, 6);
		}

		$p = $this->shape;
		$p->use();
		glUniform4f($p->location('uView'), ...$this->view);

		foreach($this->shapes as [$kind, $x, $y, $w, $h, $options])
		{
			glUniform4f($p->location('uRect'), $x, $y, $w / 2 + 6, $h / 2 + 6);
			glUniform2f($p->location('uCenter'), $x, $y);
			glUniform2f($p->location('uHalf'), $w / 2, $h / 2);
			glUniform1i($p->location('uKind'), $kind);
			glUniform4f($p->location('uOptions'), $options['dir'] ?? 1., $options['value'] ?? 0., $half, $options['alpha'] ?? 1.);
			glUniform3f($p->location('uColor'), ...($options['color'] ?? self::CREAM));
			glDrawArrays(GL_TRIANGLES, 0, 6);
		}

		if($this->quadCount)
		{
			$p = $this->glyph;
			$p->use();
			glUniform4f($p->location('uView'), ...$this->view);
			glUniform1i($p->location('uAtlas'), 0);
			glBindTexture(GL_TEXTURE_2D, $this->textures[1]);
			glBindVertexArray($this->vao[1]);
			glBindBuffer(GL_ARRAY_BUFFER, $this->buffer[0]);
			glBufferData(GL_ARRAY_BUFFER, strlen($this->quads), $this->quads, GL_DYNAMIC_DRAW);
			glDrawArrays(GL_TRIANGLES, 0, 6 * $this->quadCount);
		}

		if($this->veil > 0)
		{
			// One black rectangle over the whole canvas, which may hold the world rather than the menu.
			$p = $this->shape;
			$p->use();
			glBindVertexArray($this->vao[0]);
			$half = [$this->canvas[0] / $this->scale / 2 + 8, $this->canvas[1] / $this->scale / 2 + 8];
			glUniform4f($p->location('uView'), ...$this->view);
			glUniform4f($p->location('uRect'), self::WIDTH / 2, self::HEIGHT / 2, ...$half);
			glUniform2f($p->location('uCenter'), self::WIDTH / 2, self::HEIGHT / 2);
			glUniform2f($p->location('uHalf'), ...$half);
			glUniform1i($p->location('uKind'), self::RECTANGLE);
			glUniform4f($p->location('uOptions'), 1., 0., .75 / $this->scale, $this->veil);
			glUniform3f($p->location('uColor'), 0., 0., 0.);
			glDrawArrays(GL_TRIANGLES, 0, 6);
		}

		glBindVertexArray(0);
		glDisable(GL_BLEND);
		glEnable(GL_DEPTH_TEST);
	}

	/** Release the context's handles. */
	public function close(): void
	{
		foreach([$this->backdrop, $this->box, $this->shape, $this->glyph] as $program) $program->close();
		if($this->textures) glDeleteTextures(count($this->textures), $this->textures);
		if($this->vao) glDeleteVertexArrays(count($this->vao), $this->vao);
		if($this->buffer) glDeleteBuffers(count($this->buffer), $this->buffer);
		$this->textures = $this->vao = $this->buffer = [];
	}
}
