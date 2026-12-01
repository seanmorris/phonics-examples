#version 300 es
precision highp float;
uniform float uTime, uForm;
uniform float uSpacing[{{CURTAINS}}], uLength[{{CURTAINS}}], uDistance[{{CURTAINS}}],
	uPush[{{CURTAINS}}], uSeed[{{CURTAINS}}], uOffset[{{CURTAINS}}], uTurn[{{CURTAINS}}],
	uPhase[{{CURTAINS}}], uPeriod[{{CURTAINS}}], uMirror[{{CURTAINS}}];
out vec4 step;
// S-curls: compact bends that turn one way and then back by the same angle, so the ribbon beyond each keeps its
// direction. Six per curtain travel slowly along it, entering past one end and leaving past the other.
float curls(float s, float total, float phase) {
	float sum = 0.;
	for(int k = 0; k < 6; k++) {
		float center = mod({{CURL_SPEED}} * uTime + total * (.233 * float(k) + .13 * phase), total * 1.4) - .2 * total;
		float x = (s - center) / {{CURL_WIDTH}};
		sum += 2.33 * x * exp(-x * x);
	}
	return {{CURL_TURN}} * sum;
}
float heading(int row, int j, float m) {
	float spacing = uSpacing[row], total = uLength[row], phase = uPhase[row];
	float s = float(j) * spacing, along = s / total;
	return .25 * (along - .45) + m * uTurn[row] * smoothstep(.3, .55, along)
		+ (.06 + .45 * m * smoothstep(.4, .7, along)) * sin(s / 240. - uTime * .01 + phase) + curls(s, total, phase);
}
void main() {
	ivec2 p = ivec2(gl_FragCoord.xy);
	int row = p.y;
	float m = uForm >= 0. ? uForm : .5 + .5 * sin(6.28318531 * uTime / uPeriod[row] + uPhase[row]);
	float before = heading(row, p.x - 1, m), here = heading(row, p.x, m);
	// x, z: the step from the previous point (none for the first); z, w: this point's normal.
	vec2 reach = p.x > 0 ? vec2(cos(before), sin(before)) * uSpacing[row] : vec2(0.);
	step = vec4(reach, -sin(here), cos(here));
}
