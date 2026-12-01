#version 300 es
precision highp float;
uniform sampler2D uSource;
uniform int uReach;
out vec4 sum;
void main() {
	ivec2 p = ivec2(gl_FragCoord.xy);
	vec4 here = texelFetch(uSource, p, 0);
	vec2 earlier = p.x >= uReach ? texelFetch(uSource, ivec2(p.x - uReach, p.y), 0).xy : vec2(0.);
	sum = vec4(here.xy + earlier, here.zw);
}
