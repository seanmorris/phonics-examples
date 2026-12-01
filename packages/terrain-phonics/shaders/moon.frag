#version 300 es
precision highp float;
precision highp int;
// ATMOSPHERE
// DITHER
// The moon's disc, lit by the sun. The image is the full moon's albedo; each point of the visible hemisphere is
// shaded by the sun's angle to it with the Lommel-Seeliger law, which keeps a full moon evenly bright to its edge, as
// it looks, and gives the terminator its soft fall. Earthlight fills the dark side faintly, most when the moon is a
// thin crescent. The light is added over the sky, so by day the moon is a pale disc and its dark side is sky.
in vec3 vRay;
uniform vec3 uEye;
uniform vec3 uMoon, uMoonRight, uMoonUp;
uniform float uMoonRadius, uMoonLit, uMoonGain;
uniform sampler2D uMoonImage;
out vec4 color;
void main()
{
	vec3 ray = normalize(vRay);
	vec2 disc = vec2(dot(ray, uMoonRight), dot(ray, uMoonUp)) / uMoonRadius;
	float r2 = dot(disc, disc);
	if(r2 > 1.1) discard;
	bool ground;
	terrainAtmosphereBoundary(terrainSamplingAltitude(uEye.y), ray.y, ground);
	if(ground) discard;
	vec2 image = texture(uMoonImage, disc * .5 + .5).rg;
	float albedo = pow(image.r, 2.2);
	float z = sqrt(max(0., 1. - r2));
	vec3 normal = disc.x * uMoonRight + disc.y * uMoonUp - z * uMoon;
	float sun = max(dot(normal, uSunDirection), 0.);
	float lit = 2. * sun / (sun + max(z, 1e-3));
	float earthlight = .015 * (1. - uMoonLit) * (1. - uMoonLit);
	vec3 light = albedo * (lit * vec3(1.) + earthlight * vec3(.75, .85, 1.)) * uMoonGain
		* terrainTransmittance(uEye.y, ray.y);
	vec3 display = terrainToneMap(light);
	// The image's own soft edge gives the disc's outline, widened to a pixel so it does not crawl.
	float edge = image.g * (1. - smoothstep(1. - fwidth(sqrt(r2)), 1., sqrt(r2)));
	color = vec4(terrainDither(display, terrainNightDither(uSunDirection.y)) * edge, 0.);
}
