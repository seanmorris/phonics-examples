#version 300 es
// No vertex buffers: each vertex finds its place on a Catmull-Rom curve through the simulated points. Every point is
// its resting path, blended between the two latest paths, plus the string's swing; all three live in float textures,
// one row per curtain. Vertex 2n is the bottom and 2n+1 the top of drawn point n.
uniform sampler2D uPathA, uPathB, uState;
uniform float uBlend;
uniform int uRow, uCount, uSmooth;
uniform float uSpacing, uLength;
uniform mat4 uViewProjection;
out vec3 vRelative; out vec3 vCoord; out vec2 vNormal; out float vColumnDistance;
const float BOTTOM = 70., TOP = 330., EARTH = 6371.;
vec2 point(int i) {
	ivec2 q = ivec2(clamp(i, 0, uCount - 1), uRow);
	vec4 rest = mix(texelFetch(uPathA, q, 0), texelFetch(uPathB, q, 0), uBlend);
	return rest.xy + rest.zw * texelFetch(uState, q, 0).x;
}
void main() {
	int n = gl_VertexID / 2;
	int i = min(n / uSmooth, uCount - 2);
	float t = float(n - i * uSmooth) / float(uSmooth);
	vec2 p0 = point(i - 1), p1 = point(i), p2 = point(i + 1), p3 = point(i + 2);
	vec2 b = p2 - p0, c = 2. * p0 - 5. * p1 + 4. * p2 - p3, d = -p0 + 3. * p1 - 3. * p2 + p3;
	vec2 base = p1 + .5 * (b * t + c * t * t + d * t * t * t);
	vec2 tangent = normalize(b + 2. * c * t + 3. * d * t * t + vec2(1e-6, 0.));
	float along = (float(i) + t) * uSpacing;
	float altitude = mix(BOTTOM, TOP, float(gl_VertexID - 2 * n));
	// Rays follow the magnetic field, which climbs toward the equator: the tops lean about 11 degrees toward the eye.
	vec2 ground = base - vec2(0., (altitude - BOTTOM) * .2);
	// The simulation's plane has west along +x and north along +y, in kilometers; the world has east along +x and
	// north along -z, so the plane turns half a circle onto it.
	vec3 p = vec3(-ground.x, altitude - dot(ground, ground) / (2. * EARTH), -ground.y);
	vRelative = p; vCoord = vec3(along, altitude, along / uLength); vNormal = vec2(tangent.y, -tangent.x);
	// The distance to this column's lower edge, about 100 km up: the same at its bottom and top vertex.
	vColumnDistance = sqrt(dot(base, base) + 1e4);
	// The eye-relative view and projection works in any unit for direction; the curtain sits on the far plane.
	#ifdef SKY_MAP
	// The panorama the water reflects: azimuth across, with north in the middle and the seam due south, and
	// elevation from the horizon at the bottom to the zenith at the top.
	gl_Position = vec4(atan(p.x, -p.z) / 3.14159265, asin(clamp(p.y / length(p), -1., 1.)) / 1.57079633 * 2. - 1., 0., 1.);
	#else
	gl_Position = (uViewProjection * vec4(p, 1.)).xyww;
	#endif
}
