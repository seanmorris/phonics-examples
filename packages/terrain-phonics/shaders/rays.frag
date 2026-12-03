#version 300 es
precision highp float;
// Rays of sunlight through broken cloud, laid over the finished picture.
//
// A ray is a spoke that lets more of the sun through than the average over all the spokes, and a shadow is one
// that lets less. The bright ones and the dark ones cancel, so the sun gains no glow, and a clear sky or a closed
// deck shows nothing. Close to the sun the average is taken round the ring at that distance, which is exact there.
// Farther out a ring runs off the screen and its average would shift from ring to ring and print arcs across the
// rays, so one average for the whole picture is used.
in vec2 vScreen;
uniform sampler2D uRays, uRayRing;
uniform vec2 uSunAt; // the sun's place on the screen, from 0 to 1 each way
uniform vec3 uRayLook; // the picture's width over its height, the outermost ring's distance, how far the rays run
uniform vec4 uRayLight; // the rays' color as shown, times their strength, and how hard the shadows dim
out vec4 color;

void main()
{
	vec2 from = (vScreen * .5 + .5 - uSunAt) * vec2(uRayLook.x, 1.);
	float far = length(from);
	// Rays thin out with distance from the sun.
	float reach = exp(-far * far / (uRayLook.z * uRayLook.z));

	if(reach < .02) discard;

	float row = min(far / uRayLook.y, 1.);
	vec2 spoke = textureLod(uRays, vec2(atan(from.y, from.x + 1e-7) / 6.2831853 + .5, row), 1.).rg;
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
