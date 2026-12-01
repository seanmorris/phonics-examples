#version 300 es
// No vertex buffers: each vertex finds its place on a smooth curve through the simulated points. Every point is
// its resting path, blended between two of the three path layers, plus the string's swing; both live in float
// textures, one row per curtain. One instance per curtain; vertex 2n is the bottom and 2n+1 the top of drawn point n.
uniform highp sampler2DArray uPaths;
uniform highp sampler2D uState;
uniform float uBlend;
uniform int uPathA, uPathB, uCount, uSmooth;
uniform float uSpacing[{{CURTAINS}}], uLength[{{CURTAINS}}], uSeed[{{CURTAINS}}], uGain[{{CURTAINS}}];
uniform mat4 uViewProjection;
out vec3 vRelative; out vec3 vCoord; out vec2 vNormal; out float vColumnDistance;
flat out int vRow; flat out float vSeed, vGain;
int row;
const float BOTTOM = 70., TOP = 330., EARTH = 6371.;
vec2 point(int i) {
	ivec2 q = ivec2(clamp(i, 0, uCount - 1), row);
	vec4 rest = mix(texelFetch(uPaths, ivec3(q, uPathA), 0), texelFetch(uPaths, ivec3(q, uPathB), 0), uBlend);
	return rest.xy + rest.zw * texelFetch(uState, q, 0).x;
}
void main() {
	row = gl_InstanceID;
	vRow = row; vSeed = uSeed[row]; vGain = uGain[row];
	int n = gl_VertexID / 2;
	int i = min(n / uSmooth, uCount - 2);
	float t = float(n - i * uSmooth) / float(uSmooth);
	vec2 p0 = point(i - 1), p1 = point(i), p2 = point(i + 1), p3 = point(i + 2);
	// A uniform cubic B-spline: it passes near the points rather than through them, and its direction turns smoothly
	// as well as changing smoothly. A curve whose turning jumped at each point would show where a curtain folds
	// edge-on: the light gathered along the fold would bead at every point it crosses.
	float s = 1. - t, t2 = t * t, t3 = t2 * t;
	vec2 base = (s * s * s * p0 + (3. * t3 - 6. * t2 + 4.) * p1 + (-3. * t3 + 3. * t2 + 3. * t + 1.) * p2 + t3 * p3) / 6.;
	vec2 tangent = normalize(-s * s * p0 + (3. * t2 - 4. * t) * p1 + (-3. * t2 + 2. * t + 1.) * p2 + t2 * p3 + vec2(1e-6, 0.));
	float along = (float(i) + t) * uSpacing[row];
	float altitude = mix(BOTTOM, TOP, float(gl_VertexID - 2 * n));
	// Rays follow the magnetic field, which climbs toward the equator: the tops lean about 11 degrees toward the eye.
	vec2 ground = base - vec2(0., (altitude - BOTTOM) * .2);
	// The simulation's plane has west along +x and north along +y, in kilometers; the world has east along +x and
	// north along -z, so the plane turns half a circle onto it.
	vec3 p = vec3(-ground.x, altitude - dot(ground, ground) / (2. * EARTH), -ground.y);
	vRelative = p; vCoord = vec3(along, altitude, along / uLength[row]); vNormal = vec2(tangent.y, -tangent.x);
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
