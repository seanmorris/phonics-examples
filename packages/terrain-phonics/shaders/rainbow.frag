#version 300 es
precision highp float;
// WEATHER
// A rainbow's own picture: the whole bow as it shows against the sky, for rainbow-sheet.frag to lay over the scene.
// It is drawn once a frame at a third of the canvas's size, because a bow is soft and working it out is the costly
// part.
//
// The table holds what sunlight does in a raindrop, worked out from the bending of each color in water: the main
// bow about 42 degrees from the point opposite the sun, red outermost, with its light spilling inward; the second
// bow near 51 degrees with its colors the other way round; and between them a band that gets none.
in vec2 vScreen;
uniform vec3 uForward, uRight, uUp, uEye, uSun;
uniform vec2 uScreen; // the picture's width over its height, and the tangent of half the view angle
uniform sampler2D uSkyTable;
uniform vec3 uBow; // the bow's strength as shown, the second bow's share, and how far off its rain is lit, in meters
uniform vec3 uBowTint; // the sunlight's color as it shows
out vec4 color;

void main()
{
	vec3 ray = normalize(uForward + uRight * vScreen.x * uScreen.x * uScreen.y + uUp * vScreen.y * uScreen.y);
	float opposite = dot(ray, -uSun);

	// Only rays 20 to 62 degrees from the point opposite the sun can carry any of it.
	color = vec4(0.);

	if(opposite < .46947 || opposite > .93969) return;

	float at = (degrees(acos(opposite)) - 20.) / 42.;
	vec3 first = textureLod(uSkyTable, vec2(at, 1. / 6.), 0.).rgb, second = textureLod(uSkyTable, vec2(at, .5), 0.).rgb;
	vec3 bow = first * first + second * second * uBow.y;

	if(bow.r + bow.g + bow.b < .006) return;

	// A bow needs sunlight on the rain. Where the cloud deck stands between the sun and the rain along this line of
	// sight, that part of the bow is missing, and under a closed deck there is no bow at all. Two places in the
	// rain are tried, so the edges of a missing part are soft.
	float sunlit = 1.;

	if(uDeck.x > 0.)
	{
		vec2 lean = uSun.xz / max(uSun.y, .05);
		vec3 a = uEye + ray * (uBow.z + 500.), b = uEye + ray * (uBow.z + 1900.);
		float hidden = .5 * (cloudSample(a.xz + lean * max(uDeck.y - a.y, 0.)).x
			+ cloudSample(b.xz + lean * max(uDeck.y - b.y, 0.)).x);
		sunlit = 1. - hidden;
	}

	color = vec4(min(bow * uBowTint * uBow.x * sunlit, vec3(.999)), 1.);
}
