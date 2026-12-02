#version 300 es
precision highp float;
// Adds the aurora's light over the sky already drawn. Its light is in the same units the prototype was tuned in, so
// it has its own exposure: brightness is compressed while each pixel keeps its color ratios, so a bright pink fringe
// stays pink, and only the brightest cores lean slightly toward white, as a camera's do.
in vec2 vScreen;
out vec4 color;
uniform sampler2D uLight, uNear, uEdgeOn;
uniform float uVisibility;
uniform float uEdgeOnShown; // 1 while the edge-on layer is drawn
// How much the sky behind the brightest light dims, from 0 to 1, and how far the green leans toward yellow-green.
uniform float uSkyDim, uWarmth;
vec3 srgb(vec3 c) { return mix(c * 12.92, 1.055 * pow(c, vec3(1. / 2.4)) - .055, step(.0031308, c)); }
void main() {
	vec3 x = texture(uLight, vScreen).rgb + texture(uNear, vScreen).rgb;
	if(uEdgeOnShown > .5) x += texture(uEdgeOn, vScreen).rgb;
	// Fade the finished curtains into the sky. At low strength, exposing their HDR cores first
	// would make them appear bright almost as soon as the journey leaves zero.
	float opacity = min(1., uVisibility);
	x *= max(1., uVisibility);
	float g = x.g;
	x.r += .22 * uWarmth * g;
	x.b = max(x.b - .18 * uWarmth * g, 0.);
	float peak = max(x.r, max(x.g, x.b));
	vec3 mapped = peak > 0. ? x * (1. - exp(-peak * 1.4)) / peak : vec3(0.);
	mapped = mix(mapped, vec3(max(mapped.r, max(mapped.g, mapped.b))), smoothstep(.85, 1., peak * .6) * .15);
	// The dim glow spans only a few of the screen's 256 levels, and the steps between them read as crawling contour
	// lines. A fixed offset per pixel, the sum of two random values (about half a level either way), hides them
	// without visible grain. Pixels with no aurora get none, so the sky's own dither is left alone.
	vec2 pixel = gl_FragCoord.xy;
	float dither = (fract(sin(dot(pixel, vec2(12.9898, 78.233))) * 43758.5453)
		+ fract(sin(dot(pixel, vec2(39.3468, 11.1353))) * 24634.6345) - 1.) / 255.;
	// Alpha dims what is already drawn behind the light; zero adds the light alone.
	float cover = uSkyDim * smoothstep(0., .35, max(mapped.r, max(mapped.g, mapped.b)));
	color = vec4(max(srgb(mapped) + dither * smoothstep(0., .004, peak), 0.), cover) * opacity;
}
