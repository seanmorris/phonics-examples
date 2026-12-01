#version 300 es
precision highp float;
precision highp int;
// ATMOSPHERE
// DITHER
in vec2 vScreen;
uniform vec3 uForward, uRight, uUp, uEye;
uniform vec2 uScreen;
uniform float uSkyDim; // the share of its light the open sky loses under a heavy cloud deck
out vec4 color;

void main()
{
	vec3 ray = normalize(uForward + uRight * vScreen.x * uScreen.x * uScreen.y + uUp * vScreen.y * uScreen.y);
	vec3 display = terrainToneMap(skyRadiance(ray, uEye.y) * (1.0 - uSkyDim));
	color = vec4(terrainDither(display, terrainNightDither(uSunDirection.y)), 1.0);
}
