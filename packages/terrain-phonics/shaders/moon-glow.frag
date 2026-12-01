#version 300 es
precision highp float;
precision highp int;
// ATMOSPHERE
// DITHER
// Light the air scatters around the moon. The glow is haze scattering moonlight a little off its path: a tight core
// about a degree wide and a faint skirt several degrees wide, stronger in hazier air. The halo is thin, icy high
// cloud: a milky veil of scattered moonlight that fades slowly away from the moon, and on it the 22° ring the
// crystals bend light into, about an eighth brighter than the veil just inside it. Measured in photographs, the ring rises
// over two degrees to 22°, fades over about two more, and is close to white, only a little warmer on its inner edge;
// the veil inside it is what reads as a darker disc. Both are added over the sky and dim with the moon near the
// horizon.
in vec3 vRay;
uniform vec3 uEye;
uniform vec3 uMoon;
uniform float uMoonLit, uMoonGain;
uniform float uGlow, uHalo; // each from 0 to 2, where 1 is the default glow and a clear halo
out vec4 color;
void main()
{
	vec3 ray = normalize(vRay);
	float angle = degrees(acos(clamp(dot(ray, uMoon), -1., 1.)));
	bool ground;
	terrainAtmosphereBoundary(terrainSamplingAltitude(uEye.y), ray.y, ground);
	if(ground || angle > 54.) discard;
	float haze = .5 + .5 * uHaze;
	vec3 glow = vec3(1., .97, .92) * uGlow * haze * (.05 * exp(-angle / 1.5) + .012 * exp(-angle / 6.));
	float veil = .02 * exp(-angle / 3.) + .012 * exp(-angle / 15.);
	float ring = smoothstep(19.5, 21.8, angle) * exp(-max(angle - 21.8, 0.) / 2.);
	vec3 halo = uHalo * (vec3(.97, .98, 1.) * veil
		+ .0032 * ring * mix(vec3(1., .9, .82), vec3(1.), smoothstep(21.8, 23.5, angle)));
	// Faded to nothing well inside the square it is drawn on: the screen's encoding brightens the faintest light
	// enough that any remainder at the square's edge would show.
	vec3 light = (glow * (1. - smoothstep(26., 34., angle)) + halo * (1. - smoothstep(38., 52., angle))) * uMoonLit * uMoonGain
		* terrainTransmittance(uEye.y, uMoon.y);
	color = vec4(terrainDither(terrainToneMap(light), terrainNightDither(uSunDirection.y)), 0.);
}
