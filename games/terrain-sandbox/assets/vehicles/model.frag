#version 300 es
precision highp float;
// OPTICS
// NIGHT LIGHT
// RETROREFLECTION
uniform vec2 uEyeAndWaterHeight;
uniform vec3 uEyeWorld;

in vec3 vRelative, vNormal;
in vec2 vUv;
flat in vec4 vPaint;
flat in vec2 vSurface;
// Light a lamp gives off, zero on every other surface.
flat in vec3 vGlow;
uniform vec3 uLampGlow[5];
uniform vec4 uLensApertures[4], uReverseHousing, uBrakeHousing;
// Where each bulb sits behind a separate headlamp lens, as |x|, height and how far its glow reaches across and up,
// for up to two bulbs a side, and a separate tail lamp lens as |x|, height and half sizes, in model meters. Zero
// where a car has none.
uniform vec4 uHeadLens[2], uTailLens;
flat in float vLabelFit;
in float vBanner;
uniform vec2 uUvOffset;
uniform sampler2D uDashboard;
uniform vec4 uPaintFrom;
uniform vec3 uPaintTo;
// How this car's cabin glass is found, and the tint it is drawn in, in sRGB. The tint's fourth number is 0 for a model
// with no such glass, 1 for its window parts alone, 2 for those and the vertex color in uGlassFrom, and 3 for those
// and gray printed in the body texture. uGlassFrom then holds the gray's darkest and lightest value, the height in
// meters the windows start at and how far back they reach.
uniform vec4 uGlassTint, uGlassFrom;
// A car's glass is drawn in turns: 0 draws everything, 1 only the cabin glass and 2 only what is not.
uniform float uGlassPass;
flat in float vGlass;
uniform vec3 uSunDirection, uSunlight, uNightAmbient;
uniform float uDaylight, uExposure, uEngineThrust;
uniform mat3 uRotation;
uniform vec3 uOrigin;
uniform float uGlassTransparency;
out vec4 color;

vec3 linearColor(vec3 rgb)
{
	return mix(rgb / 12.92, pow((rgb + .055) / 1.055, vec3(2.4)), step(vec3(.04045), rgb));
}

// A soft halo on the grille and surround, measured from a strip lens in model meters.
float stripHalo(vec3 offset, float halfLength, vec3 spread)
{
	offset.x = max(abs(offset.x)-halfLength,0.0);
	vec3 d = offset / spread;
	return exp2(-dot(d,d));
}

// Local spill on the cover and bezel of a recessed bulb. The left housing mirrors the right.
float housingSpill(vec3 local, vec4 housing)
{
	vec3 offset = vec3(abs(local.x),local.yz) - housing.xyz;
	vec3 d = offset / (vec3(1., .66, .85) * housing.w);
	return .30 * exp2(-2.0 * dot(d,d));
}

// An aperture in a printed body texture, specified in meters from the axle midpoint.
float lensMask(vec2 pos, vec4 aperture)
{
	if(aperture.z <= 0.) return 0.;
	vec2 d = abs((pos - aperture.xy) / aperture.zw);
	vec2 squared = d*d;
	return 1. - smoothstep(.75, 1., dot(squared, squared));
}

// Swap a car's own paint for a chosen color in one texel of its printed texture. A texel is paint when it has the
// paint's hue and is not gray. Its brightness carries over, so printed shading stays, and a texel where the paint
// blends into a white stripe or a dark edge keeps the same share of white or dark.
vec3 repaint(vec3 print, vec3 from, vec3 to)
{
	float high = max(print.r, max(print.g, print.b)), low = min(print.r, min(print.g, print.b)), chroma = high - low;
	float fromHigh = max(from.r, max(from.g, from.b)), fromLow = min(from.r, min(from.g, from.b)), fromChroma = fromHigh - fromLow;
	float sameHue = smoothstep(.80, .95, dot(normalize((print - low) / max(chroma, 1e-4) + 1e-4), normalize((from - fromLow) / max(fromChroma, 1e-4) + 1e-4)));
	float share = clamp(chroma / max(high, 1e-4) * fromHigh / max(fromChroma, 1e-4), 0., 1.);
	vec3 painted = mix(vec3(high), to * high / max(fromHigh, 1e-4), share);
	return mix(print, min(painted, vec3(1.)), sameHue * smoothstep(.08, .16, chroma));
}

void main()
{
	vec3 normal = normalize(gl_FrontFacing ? vNormal : -vNormal);
	vec3 view = normalize(-vRelative);
	vec3 base = linearColor(vPaint.rgb);
	// What the texture prints at this point, before any repainting. A lit lamp shows it.
	vec3 lensPrint = vec3(1.);
	if(vSurface.y > .5)
	{
		vec2 uv = vUv;
		if(vLabelFit > 1.0)
		{
			// Sample solid label background above and below smaller type, within this role's atlas band.
			float middle = uUvOffset.y + .125;
			uv.y = middle + clamp((uv.y - middle) * vLabelFit, -.109375, .109375);
		}
		vec3 print = texture(uDashboard, uv).rgb;
		lensPrint = print;
		// The body and the panels around printed lamps carry the car's paint. Lamps and wheels have tags of their own.
		int printed = int(vSurface.y * 255.0 + .5);
		if(uPaintFrom.w == 2.0 && (printed == 224 || printed == 229))
		{
			// A printed lamp is not paint, even where its lens is the paint's own red. The openings are taken a
			// little larger here, to cover the lens out to its dark rim and no body beyond it.
			float lens = 0.;
			if(printed == 229)
			{
				vec3 local = (vRelative-uOrigin)*uRotation;
				vec2 pos = vec2(abs(local.x),local.y);
				vec4 wider = vec4(1., 1., 1.06, 1.06);
				lens = local.z < 0. ? max(lensMask(pos,uLensApertures[0]*wider),lensMask(pos,uLensApertures[1]*wider))
					: max(lensMask(pos,uLensApertures[2]*wider),lensMask(pos,uLensApertures[3]*wider));
			}
			print = mix(repaint(print, uPaintFrom.rgb, uPaintTo), print, lens);
		}
		base *= linearColor(print);
	}

	// Cabin glass is opaque and takes the car's tint. A car whose windows are printed gray in its body texture has
	// them found by that gray, above its beltline and ahead of its tail panel.
	bool cabinGlass = uGlassTint.w > 0.0 && vGlass > .5;
	if(uGlassTint.w == 3.0 && !cabinGlass && int(vSurface.y * 255.0 + .5) == 224)
	{
		vec3 local = (vRelative-uOrigin)*uRotation;
		float high = max(lensPrint.r, max(lensPrint.g, lensPrint.b)), low = min(lensPrint.r, min(lensPrint.g, lensPrint.b));
		cabinGlass = high - low < .07 && high > uGlassFrom.x && high < uGlassFrom.y && local.y > uGlassFrom.z && local.z > uGlassFrom.w;
	}
	// Glass scatters little light of its own, so the tint is taken well down. What shows is mostly what it reflects.
	if(cabinGlass) base = linearColor(uGlassTint.rgb) * .3;
	float roughness = cabinGlass ? .08 : max(vPaint.a, .08);
	float metallic = cabinGlass ? 0.0 : vSurface.x;
	float gloss = mix(96.0, 3.0, roughness);
	float facingSun = max(0.0, dot(normal, uSunDirection));
	vec3 halfway = normalize(view + uSunDirection);
	vec3 reflectance = mix(vec3(.04), base, metallic);
	vec3 diffuse = base * (1.0 - metallic);
	float highlight = pow(max(0.0, dot(normal, halfway)), gloss) * (gloss + 2.0) / 8.0;

	vec3 sky = mix(vec3(.07,.09,.11), vec3(.24,.32,.40), normal.y * .5 + .5) * uDaylight;
	vec3 light = sky * (diffuse + metallic * reflectance)
		+ uSunlight * facingSun * (diffuse + reflectance * highlight);
	// At grazing angles the blue sky also catches the edges of the dark fittings.
	float rim = pow(1.0 - clamp(dot(normal,view),0.0,1.0), 3.0);
	light += terrainNightMaterial(diffuse + metallic * reflectance, normal, uNightAmbient) + 0.10 * rim * uNightAmbient;
	int tag = int(vSurface.y * 255.0 + .5);
	float rearLens = (tag >= 2 && tag <= 4) || tag == 226 || tag == 227 ? 1. : 0.;
	float lensFacing = .6 + .4 * max(0.0, dot(normal, view));
	vec3 emission = vGlow * lensFacing;
	if(tag == 229)
	{
		vec3 local = (vRelative-uOrigin)*uRotation;
		vec2 pos = vec2(abs(local.x),local.y);
		if(local.z < 0.)
		{
			float reverse = lensMask(pos,uLensApertures[1]);
			float tail = lensMask(pos,uLensApertures[0])*(1.-reverse);
			rearLens = tail + reverse;
			// A lit tail lamp shows what is printed on its lens: bright over the reflectors, dim along the ribs
			// between them and toward the rim. One even glow across the opening reads as a flat sticker.
			float relief = mix(.28, 1.55, smoothstep(.18, .80, dot(lensPrint, vec3(.60, .25, .15))));
			// The bulbs sit behind the middle of the lens, so the glow is strongest there and falls off to the rim.
			vec2 fromMiddle = (pos - uLensApertures[0].xy) / max(uLensApertures[0].zw, vec2(1e-4));
			relief *= clamp(1.25 - .60 * dot(fromMiddle, fromMiddle), .5, 1.25);
			emission = (uLampGlow[0]*tail*relief + uLampGlow[2]*reverse) * lensFacing;
		}
		else
		{
			// Each printed headlamp glows brightest at its middle and dims toward its rim.
			float glow = 0.;
			for(int i = 2; i < 4; i++)
			{
				vec2 off = (pos - uLensApertures[i].xy) / max(uLensApertures[i].zw, vec2(1e-4));
				glow = max(glow, lensMask(pos,uLensApertures[i]) * clamp(1.5 - 1.1 * dot(off, off), .35, 1.5));
			}
			emission = uLampGlow[4] * glow;
		}
	}
	// A lamp behind a separate lens is brightest at its bulb and falls off across the lens. One even glow over the
	// whole lens reads as a flat patch and hides the lamp behind it.
	if(tag == 228 && uHeadLens[0].z > 0.)
	{
		vec3 local = (vRelative-uOrigin)*uRotation;
		float spot = 0.;
		for(int i = 0; i < 2; i++)
		{
			if(uHeadLens[i].z <= 0.) continue;
			vec2 off = (vec2(abs(local.x),local.y) - uHeadLens[i].xy) / uHeadLens[i].zw;
			spot = max(spot, exp(-dot(off, off)));
		}
		emission *= mix(.12, 2.4, spot);
	}
	if(tag == 226 && uTailLens.z > 0.)
	{
		vec3 local = (vRelative-uOrigin)*uRotation;
		vec2 off = (vec2(abs(local.x),local.y) - uTailLens.xy) / uTailLens.zw;
		emission *= clamp(1.4 - .9 * dot(off, off), .28, 1.4);
	}
	// Smoked lenses reflect a fraction of direct daylight. The bulbs emit through the lens independently.
	float day = clamp(uDaylight, 0., 1.);
	light *= 1. - .92 * rearLens * day;
	light += emission;
	if(uLampGlow[2].r > 0. && uReverseHousing.w > 0.)
		light += uLampGlow[2] * housingSpill((vRelative-uOrigin)*uRotation, uReverseHousing);
	if(uLampGlow[0].r > 0. && uBrakeHousing.w > 0.)
		light += uLampGlow[0] * housingSpill((vRelative-uOrigin)*uRotation, uBrakeHousing);
	if(uLampGlow[0].r > 0.0 && vSurface.y < .5)
	{
		vec3 local = (vRelative-uOrigin)*uRotation;
		float rearView = smoothstep(.05,.65,-dot(view,uRotation[2]));
		if(local.z < -1.35 && rearView > 0.0)
		{
			// Tag 2 is a pair of strips behind the slats. Tag 3 is the high center brake light.
			vec3 side = vec3(abs(local.x-.008)-.70,local.y-.591,local.z+1.987);
			float tail = stripHalo(side,.175,vec3(.050,.053,.065));
			float high = stripHalo(local-vec3(.008,.856,-1.50),.090,vec3(.035,.030,.044));
			float strength = mix(.066,.041,clamp(uDaylight,0.0,1.0));
			light += (uLampGlow[0]*tail + uLampGlow[1]*high)*rearView*strength;
		}
	}
	// Tag 249 is the twin exhaust material. Shade the recessed throats in model space so
	// the nozzle walls occlude the hot cores as the aircraft turns or banks.
	if(int(vSurface.y * 255.0 + .5) == 249)
	{
		vec3 local = (vRelative - uOrigin) * uRotation;
		vec2 fromAxis = vec2(abs(local.x + .0034) - .293, local.y + .233);
		float r = length(fromAxis) / .235;
		float throat = 1.0 - smoothstep(.90, 1.02, r);
		float core = 1.0 - smoothstep(.20, .96, r);
		float power = clamp((uEngineThrust - .30) / 1.10, 0.0, 1.0);
		float boost = smoothstep(1.0, 1.4, uEngineThrust);
		light += throat * (vec3(1.5,.25,.035) * power*power +
			vec3(4.8,1.8,.58) * boost * (.32 + .68*core));
	}
	if(vBanner >= 0. && vBanner <= 1. && abs(dot(normal,uRotation[2])) > .5)
	{
		float returned = retroreflection(vRelative+uEyeWorld,uEyeWorld,normal,uSunDirection,uDaylight);
		light += 4.*returned*base;
	}
	float opacity = 1.0 - uGlassTransparency;
	if(cabinGlass)
	{
		// Dark glass shows little of its own color. The sky catches it, most of all at grazing angles.
		light += mix(vec3(.24,.32,.40), vec3(.55,.62,.70), rim) * uDaylight * (.012 + .22 * rim);
		opacity = 1.0;
	}
	else if(tag == 231)
	{
		// Tinted cabin glass transmits less of the interior at grazing angles and catches a faint sky reflection.
		light *= mix(vec3(.07,.085,.10), vec3(.18,.22,.25), rim);
		opacity = 1.0 - uGlassTransparency * (.60 - .24 * rim);
	}
	if((uGlassPass == 1.0 && !cabinGlass) || (uGlassPass == 2.0 && cabinGlass)) discard;
	light = waterColumnLight(light, vRelative, uEyeAndWaterHeight.x, uEyeAndWaterHeight.y, vec3(uDaylight) + uNightAmbient);
	vec3 exposed = 1.0 - exp(-light * uExposure);
	vec3 displayColor = mix(12.92 * exposed, 1.055 * pow(exposed, vec3(1.0/2.4)) - .055,
		step(vec3(.0031308), exposed));
	color = vec4(displayColor, opacity);
}
