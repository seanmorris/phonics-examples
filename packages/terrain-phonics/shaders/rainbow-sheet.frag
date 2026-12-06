#version 300 es
precision highp float;
// One sheet of a rainbow's rain, added over whatever lies beyond it. This is the way a bow is drawn where the
// picture's depth cannot be copied for rainbow-depth.frag to read.
//
// A bow's light comes from all the rain along a line of sight, so it shows in full against the sky and far land, and
// fainter the nearer the land behind it is. It is laid down as a few sheets at growing distances, each adding an
// equal share of the bow's picture.
in vec2 vScreen;
uniform sampler2D uBowPicture; // the whole bow as it shows against the sky, from rainbow.frag
uniform vec4 uSheet; // which sheet this is, counting from 0, how many there are, and the projection's two depth numbers
uniform vec2 uBowDepth; // where the nearest sheet starts, and the depth of rain that shows two thirds of a bow, in meters
out vec4 color;

void main()
{
	vec3 whole = textureLod(uBowPicture, vScreen * .5 + .5, 0.).rgb;

	if(whole.r + whole.g + whole.b < .004) discard;

	// Each sheet's distance is spread from pixel to pixel across the gap to the next sheet, so where land rises
	// through the sheets the bow thins out evenly and no line shows on the ground. The spread is the same for every
	// sheet, so neighboring pixels never differ by more than one sheet's share.
	float spread = fract(52.9829189 * fract(dot(gl_FragCoord.xy, vec2(.06711056, .00583715))));
	float meters = uBowDepth.x - uBowDepth.y * log(1. - .95 * (uSheet.x + spread) / uSheet.y);
	gl_FragDepth = clamp(.5 + .5 * (uSheet.z + uSheet.w / meters), 0., 1.);

	// The pass adds to what is already drawn, less the brighter that is, so a bow never burns out to white. Each sheet
	// adds the share that makes all of them together come to the whole bow.
	color = vec4(1. - pow(1. - whole, vec3(1. / uSheet.y)), 1.);
}
