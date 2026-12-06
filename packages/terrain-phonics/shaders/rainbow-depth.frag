#version 300 es
precision highp float;
// A rainbow, added over the scene in one pass. rainbow-ring.vert draws it, as the bands of the view its light falls in.
//
// A bow's light comes from all the rain along a line of sight, so it shows in full against the sky and far land, and
// fainter the nearer the land behind it is. This reads how far off the scene is at each pixel from a copy of the
// picture's own depth, and adds that share of the bow's picture. Where the depth cannot be copied,
// rainbow-sheet.frag does the same in a few sheets.
uniform sampler2D uBowPicture; // the whole bow as it shows against the sky, from rainbow.frag
uniform vec2 uPixel; // one over the picture's width and height in pixels
uniform highp sampler2D uSceneDepth; // the depth of everything drawn so far, pixel for pixel
uniform vec2 uDepthMap; // the projection's two depth numbers
uniform vec2 uBowDepth; // where the bow begins, and the depth of rain that shows two thirds of it, in meters
out vec4 color;

void main()
{
	vec3 whole = textureLod(uBowPicture, gl_FragCoord.xy * uPixel, 0.).rgb;

	if(whole.r + whole.g + whole.b < .004) discard;

	// The stored depth runs from 0 at the near plane to 1 at the far plane, where the sky is.
	float depth = texelFetch(uSceneDepth, ivec2(gl_FragCoord.xy), 0).r;
	float meters = uDepthMap.y / (2. * depth - 1. - uDepthMap.x);
	float share = depth >= 1. ? 1. : clamp((1. - exp(-(meters - uBowDepth.x) / uBowDepth.y)) / .95, 0., 1.);

	// The pass adds to what is already drawn, less the brighter that is, so a bow never burns out to white.
	color = vec4(1. - pow(1. - whole, vec3(share)), 1.);
}
