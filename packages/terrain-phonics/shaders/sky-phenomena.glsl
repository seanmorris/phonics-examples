// Light the open sky gains from ice crystals round the sun, and from the galaxy at night.
//
// The table holds what sunlight does in a raindrop and in a six-sided ice crystal, worked out once from the bending
// of each color (scripts/terrain-sky-tables.mjs). Its rows are the main rainbow, the second rainbow and the halo,
// each by angle and stored as square roots.
uniform sampler2D uSkyTable;
// The thin ice cloud from 0 to 1, the ring's strength and the sun dogs' strength, both 1 for a typical display.
uniform vec3 uIce;
// The galaxy's light by longitude and latitude, drawn once (galaxy.frag) and stored as square roots.
uniform sampler2D uGalaxyMap;
uniform vec3 uCelestialBisector;
uniform float uGeographicSign;
uniform float uGalaxy; // its brightness: zero by day, 1 for a typical dark night

// The halo's light by angle from the sun, from 0 to 50 degrees: none inside about 22 degrees, most at just that
// angle with red innermost because ice bends red least, and less and less farther out.
vec3 terrainHaloTable(float angle)
{
	vec3 root = textureLod(uSkyTable, vec2(angle / 50., 5. / 6.), 0.).rgb;

	return root * root;
}

// The ring and the sun dogs along a ray, as a share of the sky's own light there.
vec3 terrainHalo(vec3 ray)
{
	float toSun = dot(ray, uSunDirection);

	// Ice turns no light by more than 50 degrees.
	if(toSun < .64) return vec3(0.);

	// The ring: crystals tumbling every way round.
	vec3 light = terrainHaloTable(degrees(acos(min(toSun, 1.)))) * uIce.y * .5;
	float sunHeight = asin(clamp(uSunDirection.y, -1., 1.));

	if(uIce.z > 0. && sunHeight < 1.03)
	{
		// Sun dogs: flat crystals falling level, which turn light sideways only, so each dog stands at the sun's
		// own height. The higher the sun, the more steeply its light crosses the crystal and the more it is
		// turned: the dogs stand 22 degrees to the side with the sun on the horizon, 32 with it 35 degrees up,
		// and are gone once it is 61 degrees up.
		float bend = sqrt(1.31 * 1.31 - uSunDirection.y * uSunDirection.y) / cos(sunHeight);
		float inner = degrees(2. * asin(min(bend * .5, 1.))) - 60.;
		float beside = degrees(abs(atan(
			ray.x * uSunDirection.z - ray.z * uSunDirection.x
			, ray.x * uSunDirection.x + ray.z * uSunDirection.z
		)));
		float lift = degrees(asin(clamp(ray.y, -1., 1.)) - sunHeight);

		// A dog's red edge faces the sun and its pale tail points away, as the ring's does.
		light += terrainHaloTable(21.95 + beside - inner) * exp(-lift * lift / 1.4) * uIce.z * 1.4
			* (1. - smoothstep(.75, 1.03, sunHeight));
	}

	return light * uIce.x;
}

// The galaxy along a ray, as it shows on the screen: from 0 to 1 in each channel, to be laid over the finished sky.
vec3 terrainGalaxy(vec3 ray)
{
	if(uGalaxy <= 0. || ray.y < .012) return vec3(0.);

	// The galaxy's pole, the direction of its core, and the third axis square to both.
	const vec3 pole = vec3(.42057, .55074, -.72097), core = vec3(.72110, .27934, .63402);
	const vec3 side = vec3(.55058, -.78654, -.27966);
	// Undo the stars' rotation to look up this world ray in the same celestial frame.
	ray.xz *= uGeographicSign;
	vec3 catalog = reflect(ray, uCelestialBisector);
	catalog.x = -catalog.x;
	float latitude = asin(clamp(dot(catalog, pole), -1., 1.));

	// The picture ends 69 degrees either side of the band, where nothing is left of it.
	if(abs(latitude) > 1.2) return vec3(0.);

	float longitude = atan(dot(catalog, side), dot(catalog, core));
	vec3 root = textureLod(uGalaxyMap, vec2(longitude / 6.2831853 + .5, latitude / 2.4 + .5), 0.).rgb;
	// Far from the band the galaxy's light is only the ordinary starry sky, so just what exceeds that counts, and
	// it thins to nothing well before the picture's edge, which would otherwise show as a line across the sky.
	vec3 light = pow(max(root * root * 6. - .45, 0.), vec3(.8)) * (1. - smoothstep(.35, 1.15, abs(latitude)));
	// Like the stars, it sinks into the thick air near the horizon and into any haze layers.
	float fade = smoothstep(.012, .19, ray.y);

	if(uAirLayerCount > 0.) fade *= exp(-terrainAirDepth(terrainSamplingAltitude(uEye.y), max(.001, ray.y), 1e20));

	return sqrt(1. - exp(-uExposure * uGalaxy * .02 * light)) * fade;
}
