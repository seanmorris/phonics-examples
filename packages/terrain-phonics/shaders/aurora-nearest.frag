#version 300 es
precision highp float;
uniform sampler2D uSource;
out vec4 nearest;
void main() {
	int row = int(gl_FragCoord.y), count = textureSize(uSource, 0).x;
	float z = 1e9;
	for(int j = 0; j < count; j++) z = min(z, texelFetch(uSource, ivec2(j, row), 0).y);
	nearest = vec4(z);
}
