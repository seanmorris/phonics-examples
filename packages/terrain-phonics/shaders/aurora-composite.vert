#version 300 es
// A full-screen triangle on the far plane, so with a less-or-equal depth test it lands only where the sky shows.
out vec2 vScreen;
void main() {
	vec2 p = vec2((gl_VertexID << 1) & 2, gl_VertexID & 2) * 2. - 1.;
	vScreen = p * .5 + .5;
	gl_Position = vec4(p, 1., 1.);
}
