#version 300 es
precision highp float;
// Rays of sunlight through broken cloud, laid over the finished picture.
//
// A ray is a spoke that lets more of the sun through than the average over all the spokes, and a shadow is one
// that lets less. The bright ones and the dark ones cancel, so the sun gains no glow, and a clear sky or a closed
// deck shows nothing. Close to the sun the average is taken round the ring at that distance from it. Farther out a
// ring dips below the horizon and its average would shift from ring to ring and print arcs across the rays, so one
// average for the whole picture is used.
//
// Each pixel finds its place in the picture from the direction it looks in, measured from the sun. The picture and
// both averages belong to the sky, so nothing changes when the view turns.
in vec2 vScreen;
uniform sampler2D uRays, uRayRing;
uniform vec3 uForward, uRight, uUp; // the camera's axes
uniform vec2 uScreen; // the picture's width over its height, and the tangent of half the view angle
uniform vec3 uSun, uSunAcross, uSunOver; // the direction to the sun, and two more square to it and to each other
uniform vec3 uRayLook; // one distance from the sun as a tangent, the outermost ring's distance, and how far the rays run
uniform vec4 uRayLight; // the rays' color as shown, times their strength, and how hard the shadows dim
out vec4 color;

void main()
{
	vec3 ray = normalize(uForward + uRight * vScreen.x * uScreen.x * uScreen.y + uUp * vScreen.y * uScreen.y);
	float toward = dot(ray, uSun);

	// No ray reaches the half of the sky that faces away from the sun.
	if(toward <= 0.) discard;

	// How far from the sun this pixel looks, in screen heights of a 60 degree view with the sun at its middle. That
	// is the measure the rays have always been spread and thinned in.
	float far = sqrt(max(0., 1. - toward * toward)) / toward / uRayLook.x;
	// Rays thin out with distance from the sun.
	float reach = exp(-far * far / (uRayLook.z * uRayLook.z));

	if(reach < .02) discard;

	float row = min(far / uRayLook.y, 1.);
	float turn = atan(dot(ray, uSunOver), dot(ray, uSunAcross) + 1e-7);
	vec2 spoke = textureLod(uRays, vec2(turn / 6.2831853 + .5, row), 1.).rg;
	vec2 ring = textureLod(uRayRing, vec2(.5, row), 2.).rg, whole = textureLod(uRays, vec2(.5), 10.).rg;
	float usual = mix(
		ring.x / max(ring.y, 1e-3)
		, whole.x / max(whole.y, 1e-3)
		, smoothstep(.12, .5, far) * smoothstep(0., .05, whole.y)
	);
	float streak = (spoke.x / max(spoke.y, 1e-3) - usual) * smoothstep(0., .5, spoke.y) * reach;

	// A ray adds light, less the brighter the picture already is. A shadow dims what is there by up to about half.
	color = streak > 0. ? vec4(uRayLight.rgb * streak, 1.) : vec4(vec3(0.), 1. + max(streak * uRayLight.a, -.55));
}
