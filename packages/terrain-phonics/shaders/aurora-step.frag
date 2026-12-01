#version 300 es
precision highp float;
uniform sampler2D uState;
uniform float uTime, uDt, uFold, uWallAt[{{CURTAINS}}];
uniform float uSpacing[{{CURTAINS}}], uLength[{{CURTAINS}}], uDistance[{{CURTAINS}}],
	uPush[{{CURTAINS}}], uSeed[{{CURTAINS}}], uOffset[{{CURTAINS}}], uTurn[{{CURTAINS}}],
	uPhase[{{CURTAINS}}], uPeriod[{{CURTAINS}}], uMirror[{{CURTAINS}}];
out vec4 state;
const float WAVE = 1.4, SPRING = {{SPRING}}, DAMPING = {{DAMPING}};
void main() {
	ivec2 p = ivec2(gl_FragCoord.xy);
	int row = p.y, last = textureSize(uState, 0).x - 1;
	vec2 here = texelFetch(uState, p, 0).xy;
	float left = texelFetch(uState, ivec2(max(p.x - 1, 0), row), 0).x;
	float right = texelFetch(uState, ivec2(min(p.x + 1, last), row), 0).x;
	float spacing = uSpacing[row], seed = uSeed[row], s = float(p.x) * spacing, t = uTime;
	// Six travelling waves push the string.
	float force = .5 * sin(s / 210. - .019 * t + seed) + .4 * sin(s / 83. + .031 * t + 2. * seed)
		+ .55 * sin(s / 37. - .047 * t + 3.1 * seed) + .3 * sin(s / 17. + .07 * t + 4.7 * seed)
		+ uFold * (sin(s / 9.1 - .09 * t + 5.3 * seed) + .75 * sin(s / 5.3 + .13 * t + 6.1 * seed));
	// A firm wall keeps the curtain from swinging closer than 70% of its resting distance toward the eye.
	float wall = min(0., here.x - uWallAt[row]) * .3;
	float c2 = WAVE * WAVE / (spacing * spacing);
	float v = here.y + uDt * (c2 * (left - 2. * here.x + right) - SPRING * here.x - wall - DAMPING * here.y
		+ force * uPush[row] * .02);
	state = vec4(here.x + uDt * v, v, 0., 0.);
}
