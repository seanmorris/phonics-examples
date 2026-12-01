// The moon's light along a ray, in the scene's light units, for the moon's own glow pass, the water reflecting it
// and the clouds it lights.
uniform vec3 uMoon; // unit direction from the eye
// The lit share of the disc, its brightness gain (zero with no moon), the disc's radius as a chord, and the glow:
// 1 is the default glow in the default haze, and it grows with the haze.
uniform vec4 uMoonLight;
uniform float uMoonHalo; // the halo's thin icy cloud, 1 for a clear halo
uniform vec3 uMoonAir; // how much of the moon's light the air passes on the way from the moon to the eye

// Haze scattering moonlight a little off its path, and the thin cloud of a halo: a milky veil that fades slowly
// away from the moon, with the 22° ring on it about an eighth brighter than the veil just inside. Measured in
// photographs, the ring rises over two degrees to 22°, fades over about two more, and is close to white, a little
// warmer on its inner edge. Both fade to nothing well before 54°.
vec3 terrainMoonScatter(vec3 ray)
{
	float facing = dot(ray, uMoon);
	if(uMoonLight.y <= 0. || facing < .58778525) return vec3(0.); // more than 54° from the moon
	float angle = degrees(acos(min(facing, 1.)));
	vec3 glow = vec3(1., .97, .92) * uMoonLight.w * (.05 * exp(-angle / 1.5) + .012 * exp(-angle / 6.));
	float veil = .02 * exp(-angle / 3.) + .012 * exp(-angle / 15.);
	float ring = smoothstep(19.5, 21.8, angle) * exp(-max(angle - 21.8, 0.) / 2.);
	vec3 halo = uMoonHalo * (vec3(.97, .98, 1.) * veil
		+ .0032 * ring * mix(vec3(1., .9, .82), vec3(1.), smoothstep(21.8, 23.5, angle)));
	return (glow * (1. - smoothstep(26., 34., angle)) + halo * (1. - smoothstep(38., 52., angle)))
		* uMoonLight.x * uMoonLight.y * uMoonAir;
}

// The disc at its mean brightness, its edge spread over the ray's angular footprint as the sun's is, so a reflected
// moon glitters on ripples without flickering.
vec3 terrainMoonDisc(vec3 ray, float footprint)
{
	if(uMoonLight.y <= 0.) return vec3(0.);
	float radius = uMoonLight.z, inner = max(0., radius - .5 * footprint), outer = radius + .5 * footprint;
	float width = outer - inner, area = inner * inner + inner * width + .3 * width * width;
	float coverage = (1. - smoothstep(inner, outer, length(ray - uMoon))) * radius * radius / max(area, 1e-12);
	return vec3(.11) * coverage * uMoonLight.x * uMoonLight.y * uMoonAir;
}
