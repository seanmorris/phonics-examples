#version 300 es
precision highp float;
// WEATHER
// Rays of sunlight through broken cloud, first pass.
//
// This picture is laid out around the sun as it stands in the sky: across it, the way round the sun; up it, the
// distance from the sun, measured as screen heights of a 60 degree view that has the sun at its middle. Each point looks back along its own spoke to the sun and asks how much of the sky on the way
// is clear of cloud, counting most what lies close to the sun. A cloud edge near the sun therefore marks the whole
// spoke beyond it, which is what makes a ray.
//
// Nothing here knows where the camera points. A ray belongs to the sky, so turning the view must not move it, and
// the cloud that makes it counts whether or not it is on screen.
in vec2 vScreen;
uniform vec3 uEye;
uniform vec3 uSun, uSunAcross, uSunOver; // the direction to the sun, and two more square to it and to each other
uniform vec3 uSpokes; // the outermost ring's distance from the sun, the samples along a spoke, and one distance as a tangent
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
	// The way this spoke leaves the sun.
	vec3 side = uSunAcross * cos(turn) + uSunOver * sin(turn);
	float lit = 0., full = 0.;
	// Each point starts its samples at a slightly different place, so their steps do not line up into ripples.
	float jitter = fract(52.9829189 * fract(dot(gl_FragCoord.xy, vec2(.06711056, .00583715))));

	for(float i = 0.; i < 32.; i++)
	{
		if(i >= uSpokes.y) break;

		// Samples crowd toward the sun, where the cloud edges that make the rays are.
		float s = (i + jitter) / uSpokes.y, rho = far * s * s;
		// That distance as a direction: so far to the side for each unit toward the sun.
		vec3 ray = normalize(uSun + side * rho * uSpokes.z);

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
