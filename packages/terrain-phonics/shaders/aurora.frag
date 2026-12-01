#version 300 es
precision highp float;
in vec3 vRelative; in vec3 vCoord; in vec2 vNormal; in float vColumnDistance;
flat in int vRow; flat in float vSeed, vGain;
layout(location = 0) out vec4 color;
layout(location = 1) out vec4 nearColor;
layout(location = 2) out vec4 edgeOnColor;
uniform float uTime, uActivity, uRecovery, uRayTime;
uniform float uEdgeOnLayer; // 1 while the edge-on layer is drawn; at 0 its light goes to the near layer
uniform sampler2D uNoise;
uniform highp sampler2DArray uColumns; // the column strips, one layer each
uniform vec2 uMapSize; // the panorama's size in pixels, when drawing it
// Random values come from a table of 4096 instead of a sine per lookup. Each curtain reads its own stretch of it.
float hash(float n) {
	return texelFetch(uNoise, ivec2(int(mod(n + vSeed * 977., 4096.)), 0), 0).r;
}
float noise(float x) { float i = floor(x), f = fract(x); return mix(hash(i), hash(i + 1.), f * f * (3. - 2. * f)); }
void main() {
	#ifdef SKY_MAP
	// A triangle whose corners lie on both sides of the seam would stretch across the whole panorama. Keep only the
	// pixels whose own direction lands where they are drawn.
	vec3 toward = normalize(vRelative);
	if(abs(atan(toward.x, -toward.z) / 3.14159265 - (gl_FragCoord.x / uMapSize.x * 2. - 1.)) > .05) discard;
	#endif
	float u = vCoord.x, altitude = vCoord.y, along = vCoord.z;
		float du = fwidth(u);
	// Everything that depends only on the position along the curtain and on time comes from the column strip,
	// worked out once per frame: brightness, lower edge, coarse rays, ray reach, tall rays, pink, ripples, blue.
	vec2 at = vec2((along * {{COLUMNS_MINUS_1}}. + .5) / {{COLUMNS}}., (float(vRow) + .5) / {{CURTAINS}}.);
	vec4 c0 = texture(uColumns, vec3(at, 0.)), c1 = texture(uColumns, vec3(at, 1.)), c2 = texture(uColumns, vec3(at, 2.));
	// Where a pixel covers several strip points, as at an edge-on fold or far away, one lookup would pick a value at
	// random and the columns would flicker. There the fine-grained patterns blend toward their averages instead.
	float crowd = smoothstep(1., 4., fwidth(along) * {{COLUMNS}}.);
	float strength = c0.r, hem = c0.g, pinkOn = c1.g;
	float reach = mix(c0.a, 72.5 * mix(.8, 1.35, clamp(uActivity - .3, 0., 1.)), crowd);
	float tall = mix(c1.r, .1, crowd), ripple = mix(c1.b, 1., crowd);
	float above = altitude - hem;
	// Rays: the coarse layers come from the strip; the finest, too fine for it, is added here and faded once it is
	// narrower than about a pixel.
	float fine = 1. - smoothstep(.25, 1., du * 1.1);
	float r = mix(c0.b, c2.g, crowd) + .12 * (noise(u * 1.1 + uRayTime * .5) - .5) * fine;
	r = max(r, 0.) * max(r, 0.) * 1.6;
	// The lower edge blends over several kilometers, with a faint glow hanging below it.
	// Every bit of light fades out well above the strip's own bottom at 70 km, so its outline never shows.
	float edge = (smoothstep(-7., 2., above) + .18 * exp(min(above, 0.) / 5.)) * smoothstep(78., 90., altitude);
	// Most of the light is a bright band within about 15 km of the lower edge, only lightly striated. Above it the
	// rays are sparse and uneven, and a few strong ones reach far up.
	float height = max(above, 0.);
	float green = edge * ((.7 + .5 * r) * 1.3 * exp(-height / 13.)
		+ r * (.2 * exp(-height / reach) + .45 * tall * exp(-height / 140.)));
	// A faint diffuse glow around the curtain, from scattered and unresolved emission.
	float glow = exp(-abs(above - 20.) / 60.) * .12;
	// Oxygen red: a dim haze above about 190 km, barely striated.
	float red = smoothstep(170., 250., altitude) * exp(-max(altitude - 250., 0.) / 60.) * (.5 + .5 * r) * .035 * c2.r;
	// The pink border: half on the lower edge, half hanging about 4 km below it, lit by the ripples racing along.
	float pinkBelow = exp(-(above + 4.) * (above + 4.) / 14.) * smoothstep(-13., -8., above) * .9 * (.6 + .4 * r)
		* smoothstep(78., 90., altitude);
	float pinkOnEdge = exp(-above * above / 40.) * edge * .55 * r;
	float lowerEdge = exp(-above * above / 60.);
	float pink = pinkOn * .5 * (pinkBelow + pinkOnEdge) * ripple;
	green *= (1. - .225 * pinkOn * exp(-above * above / 30.)) * mix(1., .7 + .3 * ripple, lowerEdge);
	float blue = c1.a * smoothstep(140., 240., altitude) * exp(-max(altitude - 270., 0.) / 50.) * .1;
	// Seen edge-on the sheet is thicker along the line of sight, so folds turned toward the eye glow brightest.
	vec3 view = normalize(vRelative);
	// Brightest edge-on, as 1 / sqrt(facing² + 0.1). Far away that peak is narrower than a pixel, so each pixel would
	// catch it or miss it from frame to frame, and distant folds would shimmer. Average it instead over the range of
	// angles the pixel covers: the integral is asinh, so this is exact and costs no extra samples.
	float facing = dot(view, vec3(vNormal.x, 0., vNormal.y));
	float spread = fwidth(facing) * .5;
	const float SOFT = .316227766; // sqrt(0.1)
	float path = spread > 1e-4
		? (asinh((facing + spread) / SOFT) - asinh((facing - spread) / SOFT)) / (2. * spread)
		: 1. / sqrt(facing * facing + .1);
	// Low in the sky the light crosses more air.
	float air = exp(-.1 / max(view.y + .03, .015));
	// Hues measured from photographs: green near 163 degrees, pink near 300; blue near 245 for the 427.8 nm band.
	vec3 light = (green + glow * edge) * vec3(.2, 1., .62) + red * vec3(1., .12, .16) + pink * vec3(1., .32, .85)
		+ blue * vec3(.4, .38, 1.);
	// Nothing reaches the strip's top edge.
	vec3 emitted = light * strength * path * air * vGain * smoothstep(330., 285., altitude);
	// A sheet a few kilometers thick spans a degree or two up close, so near light is blurred much more than far.
	// Decided per column, so a column is never blurred one way at its foot and another way higher up.
	float distance = vColumnDistance;
	float far = smoothstep({{NEAR_END}}, {{FAR_START}}, distance);
	// A real sheet is several kilometers thick, so where it turns edge-on its outline fades over that thickness
	// instead of stopping at a line. Leaning rays carry the outline from fold to fold going up, so a thin sheet's
	// outline steps. Light from the edge-on part goes one blur wider: near curtains to the widest layer, about the
	// thickness of a sheet seen from the side, and far ones to the near layer.
	float edgeOn = 1. - smoothstep(.08, .4, abs(facing));
	#ifdef SKY_MAP
	far = 1.;
	edgeOn = 0.;
	#endif
	color = vec4(emitted * far * (1. - edgeOn), 0.);
	nearColor = vec4(emitted * ((1. - far) * (1. - edgeOn * uEdgeOnLayer) + far * edgeOn), 0.);
	edgeOnColor = vec4(emitted * (1. - far) * edgeOn * uEdgeOnLayer, 0.);
}
