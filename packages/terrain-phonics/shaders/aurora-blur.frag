#version 300 es
precision highp float;
out vec4 color;
uniform sampler2D uSource; uniform vec2 uStep, uTarget; uniform float uSigma; uniform int uRadius;
void main() {
	vec2 size = vec2(textureSize(uSource, 0)), uv = gl_FragCoord.xy / uTarget;
	// Gaussian weights, read two texels at a time: one bilinear sample placed between a pair of neighbours blends them
	// in the right proportion, so the blur needs about half the reads.
	vec3 sum = texture(uSource, uv).rgb; float total = 1.;
	for(int k = 1; k <= 16; k += 2) {
		if(k > uRadius) break;
		float w1 = exp(-float(k * k) / (2. * uSigma * uSigma)), w2 = exp(-float((k + 1) * (k + 1)) / (2. * uSigma * uSigma));
		float w = w1 + w2, offset = (float(k) * w1 + float(k + 1) * w2) / w;
		sum += w * (texture(uSource, uv + offset * uStep / size).rgb + texture(uSource, uv - offset * uStep / size).rgb);
		total += 2. * w;
	}
	color = vec4(sum / total, 0.);
}
