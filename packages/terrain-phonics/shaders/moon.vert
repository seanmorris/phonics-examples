#version 300 es
precision highp float;
// The moon: a square on the far plane around its direction, a little wider than its disc so the edge can soften,
// or much wider for the glow and halo around it.
uniform mat4 uViewProjection;
uniform vec3 uMoon, uMoonRight, uMoonUp;
uniform float uMoonRadius; // the disc's radius as a chord of the unit sphere of directions
uniform float uExtent; // the square's half width in disc radii
out vec3 vRay;
void main()
{
	vec2 corner = vec2(float(gl_VertexID & 1), float(gl_VertexID >> 1)) * 2. - 1.;
	vRay = uMoon + (corner.x * uMoonRight + corner.y * uMoonUp) * uMoonRadius * uExtent;
	vec4 clip = uViewProjection * vec4(vRay, 0.);
	gl_Position = vec4(clip.xy, clip.w, clip.w);
}
