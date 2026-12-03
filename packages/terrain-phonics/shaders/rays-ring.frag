#version 300 es
precision highp float;
// Rays of sunlight through broken cloud, second pass: the average of each ring of the spoke picture, which is the
// clear share all the way round the sun at one distance from it.
in vec2 vScreen;
uniform sampler2D uRays;
out vec4 color;

void main()
{
	float row = vScreen.y * .5 + .5;
	vec2 sum = vec2(0.);

	for(float i = 0.; i < 64.; i++) sum += textureLod(uRays, vec2((i + .5) / 64., row), 3.).rg;

	// Red: the clear share summed over the known part of the ring. Green: how much of the ring is known.
	color = vec4(sum / 64., 0., 1.);
}
