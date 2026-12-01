#version 300 es
precision highp float;
uniform sampler2D uSource, uNearest;
uniform float uSpacing[{{CURTAINS}}], uLength[{{CURTAINS}}], uDistance[{{CURTAINS}}],
	uPush[{{CURTAINS}}], uSeed[{{CURTAINS}}], uOffset[{{CURTAINS}}], uTurn[{{CURTAINS}}],
	uPhase[{{CURTAINS}}], uPeriod[{{CURTAINS}}], uMirror[{{CURTAINS}}];
out vec4 path;
void main() {
	ivec2 p = ivec2(gl_FragCoord.xy);
	int row = p.y;
	vec4 sum = texelFetch(uSource, p, 0);
	float side = uMirror[row] > .5 ? -1. : 1.;
	float x = -.45 * uLength[row] + uOffset[row] + sum.x;
	path = vec4(side * x, sum.y + uDistance[row] - texelFetch(uNearest, ivec2(0, row), 0).x, side * sum.z, sum.w);
}
