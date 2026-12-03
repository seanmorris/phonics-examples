// Sand or snow driven low across the ground by the wind, painted onto the ground as it is shaded.
//
// It moves as streamers that snake along with the wind. A streamer lies where a smooth pattern passes through its
// middle value, which traces a thin wandering line, and two such patterns slide at different speeds so the lines
// form and break up. Two larger, slower patterns push them along and sideways, so a streamer bends, bunches up
// and whips across. Toward the distance, where the eye looks along the ground through more of the layer, the
// streamers pile up into an even veil.
//
// How much snow blows and how much sand, each from 0 to 1 with the wind's strength and its gusts already counted;
// how far the wind has carried the streamers, in meters; and the height they reach, in meters.
uniform vec4 uBlowing;
// The direction the wind blows toward, east and south; how turbulent it is, 1 being usual; and the width of its
// eddies as a multiple of 8 meters (26 feet).
uniform vec4 uBlowingWind;
// The sand's own color, and a clock in seconds that starts over every 10.
uniform vec4 uBlowingColor;

// A thin line that wanders where the noise picture passes through its middle value: 1 on the line, falling to 0
// by `width` either side of it, measured in the picture's own values.
float terrainStreamer(float value, float width)
{
	float near = max(0., 1. - abs(value - .5) / width);

	return near * near;
}

// How much of the ground's own color the blown grains hide at one point.
// @param world The point on the ground. @param toEye The unit direction from it back to the eye.
// @param normal The ground's upward direction there. @param footprint How much ground one pixel covers, in meters.
// @param amount How much is blowing there, from 0 to 1. @param paved How much of the point is pavement, from 0 to
// 1. The grains are drawn only there: off the road they are much the color of the ground they came from, and a
// caller should not ask at all for a point that has no pavement.
float terrainBlowing(vec3 world, vec3 toEye, vec3 normal, float footprint, float amount, float paved)
{
	// What the two kinds of line come to when averaged over the ground.
	const float SLOW = .024, QUICK = .032;
	vec2 wind = uBlowingWind.xy;
	float a = dot(world.xz, wind), b = dot(world.xz, vec2(-wind.y, wind.x)), drift = uBlowing.z;
	// The sight line leaves the layer where it has climbed to the top, or after 40 meters if it runs nearly level.
	float facing = max(dot(toEye, normal), .012), path = min(uBlowing.w / facing, 40.);
	// A streamer is about half a meter wide. Far off one pixel is wider than that, and reading the sharp lines
	// there would catch one in one frame and miss it in the next. So the lines give way to their average as the
	// pixel outgrows them, and past that nothing is looked up at all.
	float evenSlow = smoothstep(.3, 1., footprint / .55), evenQuick = smoothstep(.3, 1., footprint / .3);
	float streamers = SLOW + .6 * QUICK * .7;

	if(evenSlow < 1.)
	{
		// The wind is never even. Two larger patterns, which travel at their own speeds and change as time
		// passes, push the lines along and sideways, so a streamer bends, bunches up and whips across.
		float wide = uBlowingWind.w, clock = uBlowingColor.a;
		vec2 swirl = vec2(
			textureLod(uCloudNoise, vec2((a - .45 * drift) / (150. * wide), b / (100. * wide) + .1 * clock), 0.).r
			, textureLod(uCloudNoise, vec2((a - .7 * drift) / (90. * wide) + .53, b / (60. * wide) - .2 * clock), 0.).r
		) - .5;
		a += (60. * swirl.x + 20. * swirl.y) * uBlowingWind.z;
		b += (11. * swirl.y + 4. * swirl.x) * uBlowingWind.z;
		// Long lines a few meters apart that slide with the wind, and finer ones that run ahead of them and are
		// densest where the long ones gather.
		float slow = textureLod(uCloudNoise, vec2((a - drift) / 150., b / 24.), log2(max(1., 128. * footprint / 24.))).r;
		float fine = QUICK;

		if(evenQuick < 1.)
		fine = mix(terrainStreamer(textureLod(
			uCloudNoise
			, vec2((a - 1.6 * drift) / 55., (b + .21 * a) / 9.) + .37
			, log2(max(1., 128. * footprint / 9.))
		).r, .016), QUICK, evenQuick);

		streamers = mix(terrainStreamer(slow, .012), SLOW, evenSlow)
			+ .6 * fine * (.4 + .6 * clamp(.5 + 2.5 * (slow - .5), 0., 1.));
	}

	// The layer is thickest at the ground and gone at its top.
	float climbed = min(1., facing * path / uBlowing.w);

	// They thin out across the pavement's edge.
	return (1. - exp(-streamers * (1. - climbed + climbed * climbed / 3.) * path * amount * 3.2)) * min(1., 4. * paved);
}
