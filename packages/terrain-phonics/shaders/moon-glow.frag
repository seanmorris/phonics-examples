#version 300 es
precision highp float;
precision highp int;
// ATMOSPHERE
// DITHER
// MOON
// The glow and halo around the moon, added over the sky.
in vec3 vRay;
uniform float uMoonHorizon; // the height of the horizon's direction, below zero for an eye above the ground
out vec4 color;
void main()
{
	vec3 ray = normalize(vRay);
	if(ray.y < uMoonHorizon || dot(ray, uMoon) < .58778525) discard;
	vec3 light = terrainMoonScatter(ray);
	color = vec4(terrainDither(terrainToneMap(light), terrainNightDither(uSunDirection.y)), 0.);
}
