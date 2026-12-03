// Haze layers are never even. They lie in banks that drift with the wind, so how far the eye can see through them
// comes and goes. A slow pattern over the ground says how much thicker or thinner than usual the layers are.
//
// How uneven the layers are, from 0 for even to 1, and how far the banks have drifted east and south, in meters.
uniform vec4 uFogBanks;

// A smooth pattern of soft patches one unit across, from 0 to 1.
float terrainBankPattern(vec2 p)
{
	vec2 cell = floor(p), f = fract(p);
	f = f * f * (3. - 2. * f);
	vec4 corners = fract(sin(vec4(
		dot(cell, vec2(127.1, 311.7))
		, dot(cell + vec2(1., 0.), vec2(127.1, 311.7))
		, dot(cell + vec2(0., 1.), vec2(127.1, 311.7))
		, dot(cell + vec2(1., 1.), vec2(127.1, 311.7))
	)) * 43758.5453);

	return mix(mix(corners.x, corners.y, f.x), mix(corners.z, corners.w, f.x), f.y);
}

// How many times thicker than usual the haze layers are along one sight line: above 1 in a bank, below 1 in a
// gap, and 1 when the layers are even. The pattern is read once, a little over halfway along the line and within
// the first 6 kilometers, where the layers still matter. Its banks are about 600 meters (2,000 feet) across.
float terrainFogBank(vec2 eye, vec3 relative)
{
	if(uFogBanks.x <= 0.) return 1.;

	float far = length(relative);

	// Too little air lies between the eye and anything this close for its unevenness to show.
	if(far < 25.) return 1.;

	vec2 middle = eye + relative.xz * (.55 * min(1., 6000. / far)) - uFogBanks.yz;

	return max(1. + 2. * uFogBanks.x * (terrainBankPattern(middle / 600.) - .5) * smoothstep(25., 80., far), .15);
}
