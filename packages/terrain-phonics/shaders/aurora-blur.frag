#version 300 es
precision highp float;
// Each pass is its own program, with its blur fixed when it is compiled: SIGMA and RADIUS in source texels, STEP
// the direction, and SHRINK for a pass that halves the size as it reads, so a pass sets no uniforms.
// BLUR
out vec4 color;
uniform sampler2D uSource;
void main() {
	vec2 size = vec2(textureSize(uSource, 0));
	#ifdef SHRINK
	vec2 target = ceil(size / 2.);
	#else
	vec2 target = size;
	#endif
	vec2 uv = gl_FragCoord.xy / target;
	// Gaussian weights, read two texels at a time: one bilinear sample placed between a pair of neighbours blends them
	// in the right proportion, so the blur needs about half the reads.
	vec3 sum = texture(uSource, uv).rgb; float total = 1.;
	for(int k = 1; k <= RADIUS; k += 2) {
		float w1 = exp(-float(k * k) / (2. * SIGMA * SIGMA)), w2 = exp(-float((k + 1) * (k + 1)) / (2. * SIGMA * SIGMA));
		float w = w1 + w2, offset = (float(k) * w1 + float(k + 1) * w2) / w;
		sum += w * (texture(uSource, uv + offset * STEP / size).rgb + texture(uSource, uv - offset * STEP / size).rgb);
		total += 2. * w;
	}
	color = vec4(sum / total, 0.);
}
