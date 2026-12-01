// The screen shows 256 levels of each color, and a dark night scene spans only a few of them, so its smooth gradients
// break into visible steps. An 8 by 8 ordered (Bayer) offset of up to half a level either way hides the steps without
// visible grain. The pattern is fixed to the pixel and averages to nothing, so it survives pause and replay.
int terrainBayerDigit(ivec2 p)
{
	return 2 * ((p.x ^ p.y) & 1) + (p.y & 1);
}

// Offset a display color by this pixel's dither; amount from 0 (none) to 1 (half a level either way).
vec3 terrainDither(vec3 display, float amount)
{
	ivec2 p = ivec2(gl_FragCoord.xy);
	int rank = 16 * terrainBayerDigit(p) + 4 * terrainBayerDigit(p >> 1) + terrainBayerDigit(p >> 2);
	return display + ((float(rank) + 0.5) / 64.0 - 0.5) * amount / 255.0;
}

// How much night scenes dither: none by day, all of it once the sun is a degree below the horizon.
float terrainNightDither(float sunY)
{
	return smoothstep(0.0, 0.01745, -sunY);
}
