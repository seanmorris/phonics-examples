// Sand or snow driven low across the ground by the wind, as a thin layer with real height.
//
// It moves as soft streamers that drift along with the wind, in gusts that come and go. They come from two ragged
// patterns that slide at different speeds, so they form and break up. Each pattern gives a soft band where it is
// near its middle value and a soft patch where it is high, both read from a blurred copy and laid over the
// layer's even average, so the streamers are gentle drifts in a veil and never thin lines. The layer is thickest
// at the ground and gone at its top. A line of sight is followed through it in three steps, so the streamers
// shift against the ground as the eye moves and pile up into an even veil toward the distance, where the eye
// looks along the layer.
//
// Snow is drawn stronger than sand. Pale sand shows well on dark pavement. Snow blows over a road that is already
// pale with it, where a veil as faint as sand's cannot be seen at all.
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
// @param snowy How much of what blows there is snow: 0 for sand alone, 1 for snow alone.
float terrainBlowing(vec3 world, vec3 toEye, vec3 normal, float amount, float snowy)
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
	// Far off, one step along the sight line is longer than a streamer is wide. Reading the sharp pattern there
	// would catch a streamer in one frame and miss it in the next, which shows as shimmer. And from above, ground
	// seen at a shallow angle is so squeezed that a streamer meters wide lands a pixel or two thick, which shows
	// as thin lines lying across the view. So each pattern is read from a copy blurred to the size of the step or
	// of 8 pixels, whichever is larger, and as that blur grows the streamers give way to their average, an even
	// veil.
	const float STEPS = 3.;
	vec2 run = terrainWindPlace(toEye) * path / STEPS, span = max(abs(run), pixel * 8.);
	float blurSlow = log2(max(1., 256. * max(span.x / 420., span.y / 70.)));
	float blurQuick = log2(max(1., 256. * max(span.x / 160., span.y / 28.)));

	// What an even layer would come to along this sight line, which has an exact answer: the streamers' average
	// strength, thickest at the ground and gone at the top.
	float climb = facing * path / top;
	float even = (.33 * .75 + .28 * .55 * .7) * (1. - climb + climb * climb / 3.) * STEPS;

	if(blurSlow >= 4. && blurQuick >= 4.)
	{
		// Far off nothing of the patterns is left, so nothing is looked up and the even layer is the answer. This
		// covers the far road and the hills.
		thick = even;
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
		// Both patterns are read 2.25 steps of blur softer than their sharpest, which leaves broad, gentle shapes.
		const float SOFT = 2.25;
		// A blurred copy of the noise keeps closer to its middle value, where a band is strongest, so bands read
		// from it come out stronger on average: half as strong again by two steps of blur. Each kind of band is
		// scaled back to the even layer's strength for the blur it was read at. Without that the streamers end, as
		// they fade into the veil, in a stripe brighter than what lies on either side of it. The two lines were
		// fitted to the noise picture's own copies and hold while SOFT is 1.3 or more.
		float lessSlow = .33 / (.389 + .095 * (blurSlow + SOFT - 1.25));
		float lessQuick = .28 / (.322 + .1 * (blurQuick + SOFT - 1.3));

		for(float i = 0.; i < STEPS; i++)
		{
			// Near the eye the steps are short enough to need little scatter, which would only show as grain.
			float along = (i + mix(.5, scatter, clamp(max(evenSlow, evenQuick) * 2., .25, 1.))) / STEPS;
			vec2 at = terrainWindPlace(world + toEye * path * along) + push;
			float slow = terrainBlowingNoise(vec2((at.x - drift) / 420., at.y / 70.), blurSlow + SOFT);
			float quick = terrainBlowingNoise(vec2((at.x - 1.6 * drift) / 160., at.y / 28.) + .37, blurQuick + SOFT);
			// Long soft streamers, and finer ones that run ahead of them and are densest where the long ones
			// gather. Each is partly a band along its pattern's middle value and partly a patch where the pattern
			// is high: a little over half patch for sand, seven tenths for snow. Bands alone trace lines that close
			// into loops, like the grain of wood. The patches fill them out into drifts. Both average what the
			// even layer does.
			float bands = .78 * lessSlow * pow(1. - abs(2. * slow - 1.), 2.);
			float wisps = .73 * lessQuick * pow(1. - abs(2. * quick - 1.), 2.5);
			float filled = mix(.55, .7, snowy);
			bands = mix(bands, .66 * smoothstep(.3, .7, slow), filled);
			wisps = mix(wisps, .56 * smoothstep(.3, .7, quick), filled);
			float streamers = .75 * mix(bands, .33, evenSlow)
				+ .55 * mix(wisps, .28, evenQuick) * (.4 + .6 * mix(slow, .5, level));
			// The layer is thickest at the ground and gone at its top. Each step counts for the middle of its own
			// third of the way, whatever its offset, or the two offsets would weigh differently and show as a
			// hatch of pixels.
			float low = 1. - climb * (i + .5) / STEPS;
			thick += streamers * low * low;
		}

		// Sand's streamers count for two fifths of the layer and its even average for the rest, so they show as
		// lighter and heavier drifts in a veil, not as marks on bare ground. Snow's are drawn half again as strong
		// as they are, which leaves bare gaps between them, because white drifts on a pale road need that to show.
		thick = max(0., mix(even, thick, mix(.4, 1.5, snowy)));
	}

	// Gusts cross the land in patches a few kilometers long: full strength in one, a quarter between them.
	vec2 patches = vec2((place.x - .6 * drift) / 4200., place.y / 1800.) + .71;
	float gust = smoothstep(.34, .66, terrainBlowingNoise(patches, 0.));
	float blown = amount * (.25 + .75 * gust);

	// A thin layer seen at a shallow angle is looked through for a long way: from a driver's height the eye looks
	// through ten times the sand at 200 meters that it does at 20. Left to that, anything strong enough to show
	// near the eye hides the road ahead entirely. So the even layer's veil follows one smooth curve of how much
	// sand the eye looks through: it starts out exactly as the sand's own depth would have it, then rises ever
	// more slowly toward a share it never reaches, which is set by how much is blowing: a fifth of the light at
	// an eighth of full strength, a third at a quarter, under two thirds at full. Nothing in it depends on any
	// one distance, so no edge hangs on the road ahead. Snow may hide more, up to nine tenths at full strength:
	// it hides a road that is white already.
	float most = max(1. - exp(-pow(blown, .7) * mix(1., 2.5, snowy)), .001);
	float depth = even / STEPS * path * blown * 3.2;
	float veil = most * depth / (depth + most);

	// The streamers thicken and thin that veil in proportion to how they differ from the even layer. In
	// proportion, so that the veil averages the same with streamers as without. Were clumped sand to hide less
	// than the same sand spread evenly, as it truly does, the place where the streamers fade into the even veil
	// would show as a step in brightness hanging at one distance.
	return min(1., veil * thick / even);
}
