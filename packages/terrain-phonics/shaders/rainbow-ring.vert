#version 300 es
precision highp float;
precision highp int;
// A band of the view around the point opposite the sun, between two angles from it: where a rainbow's light can
// fall. Drawing the band instead of the whole screen leaves every pixel outside it untouched. Like overlay.vert's
// triangle it stands at a chosen depth, so the depth test still leaves everything nearer alone.
uniform vec3 uForward, uRight, uUp; // the camera's axes
uniform vec2 uScreen; // the picture's width over its height, and the tangent of half the view angle
uniform vec3 uAxis, uAcross, uOver; // the direction opposite the sun, and two more square to it and to each other
uniform vec2 uBand; // the band's inner and outer edge, in radians from that direction
uniform float uDepth; // the band's depth between the near plane at -1 and the far plane at 1

// A strip of this many pieces goes once round. SkyOptics draws two corners for each piece and two more to close it.
const float PIECES = 64.;

void main()
{
	float turn = 6.28318530718 * float(gl_VertexID >> 1) / PIECES;
	float edge = (gl_VertexID & 1) == 0 ? uBand.x : uBand.y;
	vec3 ray = uAxis * cos(edge) + (uAcross * cos(turn) + uOver * sin(turn)) * sin(edge);
	float ahead = dot(ray, uForward);

	// Rays behind the eye have nothing ahead of it, and the card clips the strip where it passes beside the eye.
	gl_Position = vec4(dot(ray, uRight) / (uScreen.x * uScreen.y), dot(ray, uUp) / uScreen.y, uDepth * ahead, ahead);
}
