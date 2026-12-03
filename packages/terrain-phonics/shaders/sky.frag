#version 300 es
precision highp float;
precision highp int;
// ATMOSPHERE
// DITHER
in vec2 vScreen;
uniform vec3 uForward, uRight, uUp, uEye;
uniform vec2 uScreen;
uniform float uSkyDim; // the share of its light the open sky loses under a heavy cloud deck
// PHENOMENA
out vec4 color;

void main()
{
	vec3 ray = normalize(uForward + uRight * vScreen.x * uScreen.x * uScreen.y + uUp * vScreen.y * uScreen.y);
	vec3 sky = skyRadiance(ray, uEye.y, 0., false);

	// Thin ice cloud whitens the sky a little, evenly, and adds the ring and the sun dogs as a share of the sky's own
	// light. It adds no glow round the sun, and the sky inside the ring gains nothing.
	if(uIce.x > 0. && uSunDirection.y > -.03)
	{
		sky = mix(sky, vec3(dot(sky, vec3(.3, .5, .2))) * 1.05, .18 * uIce.x);
		sky *= 1. + terrainHalo(ray) * smoothstep(-.03, .08, uSunDirection.y);
	}

	float air = 1. - uSkyDim;
	vec3 display = terrainToneMap(sky * air);
	// The galaxy is laid over the finished night sky, as the stars are.
	vec3 galaxy = terrainGalaxy(ray);
	display += galaxy * (1. - display);

	// Approximate a pixel by a circle of equal angular area, including when the disk is smaller than a pixel.
	float pixelRadius = max(1e-7, sqrt(length(cross(dFdx(ray), dFdy(ray))) / TERRAIN_PI));
	float radius = 2. * sin(.5 * uAngularRadius);
	float distanceToSun = length(ray - uSunDirection);
	if(distanceToSun < radius + pixelRadius)
	{
		float coverage = 1. - smoothstep(abs(radius - pixelRadius), radius + pixelRadius, distanceToSun);
		coverage *= min(1., radius * radius / (pixelRadius * pixelRadius));
		vec3 sun = terrainSolarRadiance(terrainTransmittance(uEye.y, ray.y), radius);
		// Resolve coverage after exposure: even a sliver of the HDR sun would otherwise saturate the pixel.
		display = mix(display, terrainToneMap((sky + sun) * air), coverage);
	}
	color = vec4(terrainDither(display, terrainNightDither(uSunDirection.y)), 1.0);
}
