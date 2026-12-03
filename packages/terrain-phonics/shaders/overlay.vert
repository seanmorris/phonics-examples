#version 300 es
precision highp float;
precision highp int;
// One triangle over the whole screen, standing at a chosen distance from the eye. With the depth test on, it
// covers only what lies farther away than that, so a pass can leave everything near the camera alone.
uniform float uDepth; // the sheet's depth between the near plane at -1 and the far plane at 1
out vec2 vScreen;
void main()
{
	vec2 p = vec2(float((gl_VertexID << 1) & 2), float(gl_VertexID & 2));
	vScreen = p * 2.0 - 1.0;
	gl_Position = vec4(vScreen, uDepth, 1.0);
}
