#version 300 es
precision highp float;
precision highp int;
// ATMOSPHERE
// DITHER
// MOON
// The glow and halo around the moon, added over the sky.
in vec3 vRay;
uniform vec3 uEye;
out vec4 color;
void main()
{
	vec3 ray = normalize(vRay);
	bool ground;
	terrainAtmosphereBoundary(terrainSamplingAltitude(uEye.y), ray.y, ground);
	if(ground || dot(ray, uMoon) < cos(radians(54.))) discard;
	vec3 light = terrainMoonScatter(ray) * terrainTransmittance(uEye.y, uMoon.y);
	color = vec4(terrainDither(terrainToneMap(light), terrainNightDither(uSunDirection.y)), 0.);
}
