#version 300 es
precision highp float;
// WEATHER
// Rays of sunlight through broken cloud, first pass.
//
// This picture is laid out around the sun as it sits on the screen: across it, the way round the sun; up it, the
// distance from the sun. Each point looks back along its own spoke to the sun and asks how much of the sky on the
// way is clear of cloud, counting most what lies close to the sun. A cloud edge near the sun therefore marks the
// whole spoke beyond it, which is what makes a ray.
in vec2 vScreen;
uniform vec3 uForward, uRight, uUp, uEye;
uniform vec2 uScreen; // the picture's width over its height, and the tangent of half the view angle
uniform vec2 uSunAt; // the sun's place on the screen, from 0 to 1 each way; it may lie a little outside
uniform vec2 uSpokes; // the outermost ring's distance from the sun in screen heights, and the samples along a spoke
out vec4 color;

// The deck's cover where a ray from the eye meets it, read at full detail. It follows cloudSample() and
// cloudsOnRay() in weather.glsl, which cannot be used inside a loop that skips samples.
float cover(vec3 ray)
{
	float t = (uDeck.y - uEye.y) / ray.y;

	if(t >= 60000.) return 0.;

	vec2 uv = (uEye.xz + t * ray.xz - uWeatherOffset) / 16384.;
	float field = textureLod(uCloudNoise, uv, 0.).r * .77 + textureLod(uCloudNoise, uv.yx * 4. + .37, 0.).r * .23;
	float cutoff = mix(.94, .12, uDeck.x);

	return smoothstep(cutoff - .13, cutoff + .13, field) * smoothstep(0., .11, uDeck.x) * (1. - smoothstep(35000., 60000., t));
}

void main()
{
	vec2 at = vScreen * .5 + .5;
	float turn = (at.x - .5) * 6.2831853, far = at.y * uSpokes.x;
	// One screen height of distance from the sun along this spoke, in screen coordinates.
	vec2 spoke = vec2(cos(turn) / uScreen.x, sin(turn));
	float lit = 0., full = 0.;
	// Each point starts its samples at a slightly different place, so their steps do not line up into ripples.
	float jitter = fract(52.9829189 * fract(dot(gl_FragCoord.xy, vec2(.06711056, .00583715))));

	for(float i = 0.; i < 32.; i++)
	{
		if(i >= uSpokes.y) break;

		// Samples crowd toward the sun, where the cloud edges that make the rays are.
		float s = (i + jitter) / uSpokes.y, rho = far * s * s;
		vec2 uv = uSunAt + spoke * rho;

		if(any(lessThan(uv, vec2(0.))) || any(greaterThan(uv, vec2(1.)))) continue;

		vec2 screen = uv * 2. - 1.;
		vec3 ray = normalize(uForward + uRight * screen.x * uScreen.x * uScreen.y + uUp * screen.y * uScreen.y);

		// Below the level lies land or water, which is left out: it neither passes the light on nor blocks it.
		if(ray.y < .002) continue;

		float weight = (exp(-rho * rho * 9.) + .12 * exp(-rho * rho * 1.2)) * s;
		lit += (1. - cover(ray)) * weight;
		full += weight;
	}

	// Red: the clear share, where known. Green: whether it is known.
	float known = step(1e-5, full);
	color = vec4(known * lit / max(full, 1e-5), known, 0., 1.);
}
