#version 300 es
precision highp float;
// The galaxy as seen from inside it, drawn once into a picture laid out by longitude and latitude.
//
// For every direction, a line of sight is followed out through a simple model of a galaxy like ours, adding up the
// starlight along it and dimming it by the dust it has passed. The model is a flat disc of stars that brightens
// toward a central bulge, with a much thinner layer of clumpy dust in its middle. The dark lane along the band and
// its brown edges come out of that. Distances are in kiloparsecs (3,260 light-years): the eye is 8 from the center.
in vec2 vScreen;
out vec4 color;

float hash(vec2 p)
{
	p = fract(p * vec2(123.34, 456.21));
	p += dot(p, p + 45.32);

	return fract(p.x * p.y);
}

float smoothNoise(vec2 p)
{
	vec2 i = floor(p), f = fract(p);
	f = f * f * (3. - 2. * f);

	return mix(
		mix(hash(i), hash(i + vec2(1., 0.)), f.x)
		, mix(hash(i + vec2(0., 1.)), hash(i + vec2(1., 1.)), f.x)
		, f.y
	);
}

// Dust is gathered into dense clouds with clear gaps between them, where the starlight behind breaks through.
float clouds(vec3 p)
{
	vec2 q = p.xy * 1.5 + p.z * 4.;
	float n = smoothNoise(q) * .5 + smoothNoise(q * 2.3 + 7.1) * .3 + smoothNoise(q * 5.3 + 3.3) * .2;

	return pow(smoothstep(.34, .66, n), 1.6) * 4.4;
}

void main()
{
	float longitude = vScreen.x * 3.14159265, latitude = vScreen.y * 1.2;
	vec3 ray = vec3(-cos(latitude) * cos(longitude), -cos(latitude) * sin(longitude), sin(latitude));
	vec3 eye = vec3(8., 0., .004), light = vec3(0.), stopped = vec3(0.);
	const float STEPS = 64., REACH = 24.;

	for(float i = 0.; i < STEPS; i++)
	{
		// Steps are short near the eye, where a cloud covers a wide piece of sky, and long far away.
		float u = (i + .5) / STEPS, along = REACH * u * u, pace = REACH * 2. * u / STEPS;
		vec3 p = eye + ray * along;
		float outward = length(p.xy), up = cosh(min(abs(p.z) / .3, 20.));
		// Stars: a disc that brightens toward the center and thins quickly above and below, bunched a little into
		// clouds of its own, and the bulge.
		float disc = exp(-(outward - 8.) / 2.6) / (up * up) * (.82 + .36 * smoothNoise(p.xy * 2.2 + p.z * 6. + 11.));
		float bulge = 9. * exp(-length(vec3(p.xy, p.z / .6)) / .5);
		// Dust: a thin layer that waves gently up and down across the disc, so the dark lane wanders. It stops
		// blue light more than red.
		float wave = (smoothNoise(p.xy * .55 + 3.7) - .5) * .14;
		vec3 dust = vec3(.75, 1., 1.35) * .9 * exp(-(outward - 8.) / 4.) * exp(-abs(p.z - wave) / .1) * clouds(p);
		light += (vec3(.85, .93, 1.1) * disc + vec3(1.12, .92, .68) * bulge) * exp(-stopped - dust * pace * .5) * pace;
		stopped += dust * pace;
	}

	// Square roots, so the dim parts keep their detail in eight bits.
	color = vec4(sqrt(min(light / 6., 1.)), 1.);
}
