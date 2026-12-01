#version 300 es
precision highp float;
uniform float uTime, uActivity, uRecovery, uRayTime, uSeeds[{{CURTAINS}}], uLengths[{{CURTAINS}}];
uniform sampler2D uNoise;
layout(location = 0) out vec4 c0;
layout(location = 1) out vec4 c1;
layout(location = 2) out vec4 c2;
float uSeed;
float hash(float n) {
	return texelFetch(uNoise, ivec2(int(mod(n + uSeed * 977., 4096.)), 0), 0).r;
}
// Smooth noise whose contrast is the same everywhere. A plain blend of the two neighboring random values loses
// contrast halfway between them, so every pattern pulses at the spacing of its random values; across an edge-on fold
// that pulse shows as beads. Cosine and sine weights keep the sum of their squares at one, so the spread stays even.
float noise(float x) {
	float i = floor(x), f = fract(x), a = 1.5707963 * f * f * (3. - 2. * f);
	return clamp(.5 + (hash(i) - .5) * cos(a) + (hash(i + 1.) - .5) * sin(a), 0., 1.);
}
void main() {
	int row = int(gl_FragCoord.y);
	uSeed = uSeeds[row];
	float along = (gl_FragCoord.x - .5) / {{COLUMNS_MINUS_1}}., u = along * uLengths[row];
	// Brightness along the curtain: broad bright knots and faint stretches, tapering to nothing at both ends.
	float ends = smoothstep(0., .14, along) * smoothstep(1., .86, along);
	float knots = noise(u / 140. + uTime * .006 + 3.);
	float strength = ends * (.08 + 2.2 * pow(knots, 3.) + .3 * pow(noise(u / 35. - uTime * .02), 2.));
	// The display's activity sets its overall brightness. While it recovers, it breaks into patches that pulse on and
	// off every 5 to 20 seconds.
	float cluster = smoothstep(.35, .7, noise(u / 70. + 3. + uSeed));
	float beat = .5 + .5 * sin(uTime * (.3 + .9 * noise(u / 50. + 11.)) + 6.283 * noise(u / 90. + 23.));
	strength *= (.06 + .94 * uActivity * uActivity) * mix(1., .25 + 1.3 * cluster * beat, uRecovery);
	// A smooth lower edge, slightly higher where the curtain is weak.
	float hem = 100. + 7. * noise(u / 60. + uTime * .01) + 2. * noise(u / 14. - uTime * .03) + 8. * (1. - ends);
	// The two coarse ray layers; the finest is added per pixel.
	float a = noise(u * .09 + uRayTime * .05), b = noise(u * .31 - uRayTime * .17);
	float coarse = .15 + .65 * a * a + .45 * b * b;
	// Ray length varies from ray to ray, and rays reach higher when the display is active.
	float reach = (45. + 110. * noise(u * .31 - uRayTime * .17 + 9.) * noise(u * .09 + 4.)) * mix(.8, 1.35, clamp(uActivity - .3, 0., 1.));
	float tall = smoothstep(.8, .95, noise(u * .12 + uRayTime * .05 + 40.));
	// Pink is rare when quiet and spreads along the lower edges in a surge, about a fifth of the curtain at most.
	float activity = noise(u / 150. + uTime * .012 + 5.);
	float surge = smoothstep(.8, 1.4, uActivity);
	float pinkOn = smoothstep(.62 - .4 * surge, .85 - .4 * surge, activity) * smoothstep(.45, .9, uActivity);
	// Ripples race along the lower edge at about 30 km/s in both directions; on average they add nothing.
	float ripple = .4 + 1.2 * noise(u / 25. - uTime * 1.2) * (.5 + noise(u / 60. + uTime * .5 + 17.));
	// Blue tints the high tops in rare stretches, like sunlit aurora.
	float blue = smoothstep(.8, .97, noise(u / 230. - uTime * .006 + 31.));
	c0 = vec4(strength, hem, coarse, reach);
	c1 = vec4(tall, pinkOn, ripple, blue);
	// The coarse rays with their finer layer averaged out, for pixels that cover many strip points.
	float smoothRays = .15 + .65 * a * a + .45 / 3.;
	c2 = vec4(smoothstep(.35, .8, knots), smoothRays, 0., 0.);
}
