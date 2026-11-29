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
flat in float vLabelFit;
in float vBanner;
uniform vec2 uUvOffset;
uniform sampler2D uDashboard;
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

void main()
{
	vec3 normal = normalize(gl_FrontFacing ? vNormal : -vNormal);
	vec3 view = normalize(-vRelative);
	vec3 base = linearColor(vPaint.rgb);
	if(vSurface.y > .5)
	{
		vec2 uv = vUv;
		if(vLabelFit > 1.0)
		{
			// Sample solid label background above and below smaller type, within this role's atlas band.
			float middle = uUvOffset.y + .125;
			uv.y = middle + clamp((uv.y - middle) * vLabelFit, -.109375, .109375);
		}
		base *= linearColor(texture(uDashboard, uv).rgb);
	}

	float roughness = max(vPaint.a, .08);
	float metallic = vSurface.x;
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
			emission = (uLampGlow[0]*tail + uLampGlow[2]*reverse) * lensFacing;
		}
		else emission = uLampGlow[4]*max(lensMask(pos,uLensApertures[2]),lensMask(pos,uLensApertures[3]));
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
	if(tag == 231)
	{
		// Tinted cabin glass transmits less of the interior at grazing angles and catches a faint sky reflection.
		light *= mix(vec3(.07,.085,.10), vec3(.18,.22,.25), rim);
		opacity = 1.0 - uGlassTransparency * (.60 - .24 * rim);
	}
	light = waterColumnLight(light, vRelative, uEyeAndWaterHeight.x, uEyeAndWaterHeight.y, vec3(uDaylight) + uNightAmbient);
	vec3 exposed = 1.0 - exp(-light * uExposure);
	vec3 displayColor = mix(12.92 * exposed, 1.055 * pow(exposed, vec3(1.0/2.4)) - .055,
		step(vec3(.0031308), exposed));
	color = vec4(displayColor, opacity);
}
