// Sand or snow driven low across the ground by the wind, as a thin layer with real height.
//
// It moves as streamers that snake along with the wind, in gusts that come and go. A streamer lies where a ragged
// pattern is near its middle value, which traces a soft wandering band, and two such patterns slide at different
// speeds so the bands form and break up. The layer is thickest at the ground and gone at its top. A line of sight
// is followed through it in three steps, so the streamers shift against the ground as the eye moves and pile up
// into an even veil toward the distance, where the eye looks along the layer.
//
// How much snow blows and how much sand, each from 0 to 1 with the wind's strength already counted; how far the
// wind has carried the streamers, in meters; and the height they reach, in meters.
uniform vec4 uBlowing;
// The direction the wind blows toward, east and south; how turbulent it is, 1 being usual; and the width of its
// eddies as a multiple of 8 meters (26 feet).
uniform vec4 uBlowingWind;
// The sand's own color. The fourth number is spare.
uniform vec4 uBlowingColor;
// How far two slow changes in the wind's eddies have run, each from 0 to 1 and then over again.
uniform vec2 uBlowingClock;

// A place on the ground as the wind sees it: meters along the wind, and meters across it.
vec2 terrainWindPlace(vec3 p)
{
	return vec2(dot(p.xz, uBlowingWind.xy), dot(p.xz, vec2(-uBlowingWind.y, uBlowingWind.x)));
}

// The streamers' own noise picture, which shares a texture with the cloud's: green, where the cloud's is red. It is
// read from a copy blurred to `blur` steps, counted as for a picture 256 across. This one is 128 across, and it is
// always read half a step softer than asked, which rounds off its finest grain.
float terrainBlowingNoise(vec2 at, float blur)
{
	return textureLod(uCloudNoise, at, max(.5, blur - .5)).g;
}

// How much of the light from a point on the ground the layer stops on its way to the eye.
// @param world The point on the ground. @param toEye The unit direction from it back to the eye.
// @param normal The ground's upward direction there. @param amount How much is blowing there, from 0 to 1.
float terrainBlowing(vec3 world, vec3 toEye, vec3 normal, float amount)
{
	// How squarely the sight line meets the ground: 1 straight down onto it, near 0 skimming along it. The layer
	// lies along the ground, so a slope that faces the eye is seen through less of it than level ground seen at
	// the same angle. Level ground is taken as exactly level, so small errors in the normal cannot make the layer
	// on a road flicker.
	float facing = mix(toEye.y, max(dot(toEye, normal), toEye.y), smoothstep(.02, .12, 1. - normal.y));
	// The sight line leaves the layer where it has climbed to the top, or after 40 meters if it runs nearly level.
	float top = uBlowing.w, path = min(top / max(facing, .012), 40.);
	float drift = uBlowing.z, thick = 0.;
	vec2 place = terrainWindPlace(world), pixel = fwidth(place);
	// Far off, one step along the sight line is longer than a streamer is wide, and so is one pixel. Reading the
	// sharp pattern there would catch a streamer in one frame and miss it in the next, which shows as shimmer. So
	// each pattern is read from a copy blurred to the size of the step, and as that blur grows the streamers give
	// way to their average, an even veil.
	const float STEPS = 3.;
	vec2 run = terrainWindPlace(toEye) * path / STEPS, span = max(abs(run), pixel);
	float blurSlow = log2(max(1., 256. * max(span.x / 420., span.y / 70.)));
	float blurQuick = log2(max(1., 256. * max(span.x / 160., span.y / 28.)));

	if(blurSlow >= 4. && blurQuick >= 4.)
	{
		// Farther still nothing of the patterns is left, so nothing is looked up: the veil's thickness along the
		// sight line has an exact answer. This covers the far road and the hills.
		float k = facing * path / top;
		thick = (.33 * .75 + .28 * .55 * .7) * (1. - k + k * k / 3.) * STEPS;
	}
	else
	{
		// The wind is never even. Two larger, slower patterns, which travel at their own speeds and also change
		// as time passes, push the streamers along and sideways. So a streamer bends, bunches up, thins out and
		// whips across, and no stretch of it looks the same a second later.
		float wide = max(uBlowingWind.w, .0625);
		vec2 broad = vec2((place.x - .45 * drift) / 260., place.y / 190.) / wide + vec2(0., uBlowingClock.x);
		vec2 narrow = vec2((place.x - .7 * drift) / 150., place.y / 110.) / wide + vec2(.53, -uBlowingClock.y);
		vec2 swirl = vec2(terrainBlowingNoise(broad, 0.), terrainBlowingNoise(narrow, 0.)) - .5;
		vec2 push = vec2(26. * swirl.x + 9. * swirl.y, 5.5 * swirl.y + 2. * swirl.x) * uBlowingWind.z;
		float evenSlow = clamp(blurSlow / 2.5, 0., 1.), evenQuick = clamp(blurQuick / 2.5, 0., 1.);
		// Past the point where the streamers have become a veil, what is left of the slow pattern fades out too,
		// so the far answer above joins on without a step.
		float level = clamp((blurSlow - 2.5) / 1.5, 0., 1.);
		// Two offsets on a checkerboard of pixels hide the steps. They blend to an even tone, where a different
		// offset at every pixel shows as grain.
		float scatter = ((int(gl_FragCoord.x) + int(gl_FragCoord.y)) & 1) == 0 ? .35 : .65;

		for(float i = 0.; i < STEPS; i++)
		{
			// Near the eye the steps are short enough to need little scatter, which would only show as grain.
			float along = (i + mix(.5, scatter, clamp(max(evenSlow, evenQuick) * 2., .25, 1.))) / STEPS;
			vec2 at = terrainWindPlace(world + toEye * path * along) + push;
			float slow = terrainBlowingNoise(vec2((at.x - drift) / 420., at.y / 70.), blurSlow);
			float quick = terrainBlowingNoise(vec2((at.x - 1.6 * drift) / 160., at.y / 28.) + .37, blurQuick);
			// Long soft bands a few meters apart, and finer ones that run ahead of them and are densest where the
			// long ones gather. Each band swells and fades gently across its width. The numbers in front keep as
			// much sand in the air as narrower, harder-edged bands would carry.
			float streamers = .75 * mix(.78 * pow(1. - abs(2. * slow - 1.), 2.), .33, evenSlow)
				+ .55 * mix(.73 * pow(1. - abs(2. * quick - 1.), 2.5), .28, evenQuick) * (.4 + .6 * mix(slow, .5, level));
			// The layer is thickest at the ground and gone at its top.
			float low = 1. - facing * path * along / top;
			thick += streamers * low * low;
		}
	}

	// Gusts cross the land in patches a few kilometers long: full strength in one, a quarter between them.
	vec2 patches = vec2((place.x - .6 * drift) / 4200., place.y / 1800.) + .71;
	float gust = smoothstep(.34, .66, terrainBlowingNoise(patches, 0.));

	return 1. - exp(-thick / STEPS * path * amount * (.25 + .75 * gust) * 3.2);
}
