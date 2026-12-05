#version 300 es
precision highp float;
precision highp int;
// ATMOSPHERE
// OPTICS
// WATER
// SPOT LIGHTS
in vec3 vRelative, vWorld;
in float vGround;
uniform vec3 uEye;
uniform vec3 uChop; // direction the wind drives the waves, and the strength of the short chop drawn for shading
uniform vec4 uChopWaves[16]; // each chop wave's wavenumber vector, its phase now, and one over its wavenumber
out vec4 color;

float waterPhaseFilter(float phaseX, float phaseY)
{
	// Preserve resolved waves, then remove frequencies before they cross the pixel Nyquist limit.
	return 1.0 - smoothstep(1.57079632679,3.14159265359,max(abs(phaseX),abs(phaseY)));
}

vec4 waterVisualSample(vec2 position, float time, vec2 pixelX, vec2 pixelY)
{
	// Shading only: the shared CPU/GPU water field and displaced vertices retain every physical wave.
	vec4 result = vec4(uWaterLevel,0.0,0.0,0.0);
	for(int i = 0; i < TERRAIN_MAX_WAVES; ++i)
	{
		if(i >= uWaveCount) break;
		vec4 wave = uWaveVectors[i];
		vec2 dynamics = uWaveDynamics[i];
		vec2 gradient = wave.z * wave.xy;
		float weight = waterPhaseFilter(dot(gradient,pixelX),dot(gradient,pixelY));
		if(weight == 0.0) continue;
		float phase = dot(gradient,position) - dynamics.x * time + dynamics.y;
		float slope = wave.w * cos(phase);
		result.xyz += weight * vec3(wave.w * sin(phase),slope * gradient);
	}
	// Short chop for shading alone, worked out once a frame on the CPU: each wave tilts the surface by its steepness
	// along its own direction. Gusts drift across the water as broad rougher and calmer patches, so no stretch
	// repeats another.
	if(uChop.z > 0.0)
	{
		vec2 drift = position - time * 1.5 * uChop.xy;
		float gust = 0.55 + 0.45 * sin(dot(drift,vec2(0.021,0.013)) + 1.9 * sin(dot(drift,vec2(-0.017,0.029)) + 0.07 * time));
		gust *= 0.7 + 0.3 * sin(dot(drift,vec2(0.061,-0.043)) + 1.3 * sin(dot(drift,vec2(0.037,0.052))));
		float steepness = 0.07 * uChop.z * gust;
		// The waves run from long to short, so once one is too fine for the pixel, so are the rest.
		float footprint = max(length(pixelX),length(pixelY));
		for(int i = 0; i < 16; ++i)
		{
			vec4 chop = uChopWaves[i];
			float weight = 1.0 - smoothstep(1.57079632679,3.14159265359,footprint / chop.w);
			if(weight <= 0.0) break;
			result.yz += weight * steepness * cos(dot(chop.xy,position) + chop.z) * chop.w * chop.xy;
		}
	}
	vec4 wake = terrainFrameWakes(position,pixelX,pixelY,true);
	// The visual sample uses its fourth channel for aerated water coverage.
	return vec4(result.xyz + wake.xyz,wake.w);
}

float waterFoamIntegral(float depth, float width)
{
	// Antiderivative of the shoreline's 1-smoothstep(0,width,depth) coverage.
	float x = clamp(depth / width,0.0,1.0);
	return min(depth,0.0) + width * (x - x*x*x + 0.5*x*x*x*x);
}

float waterShoreCoverage(float depth, float footprint, float width)
{
	// Box-filter the coverage over the pixel's depth range.
	return (waterFoamIntegral(depth + 0.5 * footprint,width) - waterFoamIntegral(depth - 0.5 * footprint,width)) / footprint;
}

vec3 waterFacingNormal(vec3 normal, vec3 view)
{
	// Small-wave shading normals must remain visible from the coarse displaced surface. Project an
	// away-facing normal toward the view hemisphere rather than flipping it or producing negative Fresnel angles.
	return normalize(normal + view * max(0.0,0.001 - dot(normal,view)));
}

// The northern lights' panorama (azimuth across with north in the middle, elevation up from the horizon), how
// bright its light is in this scene's units (zero without an aurora), and how warm its green is.
uniform sampler2D uAuroraMap;
uniform float uAuroraGain, uAuroraWarmth, uGeographicSign;

vec3 waterAurora(vec3 ray)
{
	if(uAuroraGain <= 0. || ray.y <= 0.) return vec3(0.);
	ray.xz *= uGeographicSign;
	vec2 at = vec2(atan(ray.x, -ray.z) / 6.28318531 + .5, asin(min(ray.y, 1.)) / 1.57079633);
	vec3 light = texture(uAuroraMap, at).rgb;
	float g = light.g;
	light.r += .22 * uAuroraWarmth * g;
	light.b = max(light.b - .18 * uAuroraWarmth * g, 0.);
	return light * uAuroraGain;
}

vec3 waterEnvironmentReflection(vec3 ray, float altitude, float angularFootprint, vec3 body, float illumination)
{
	// Below-horizon water sees an approximate lit water/environment field, not an unlit planet silhouette.
	// This is a smooth shading fallback; it does not claim terrain reflections or multiple scattering.
	vec3 upperRay = normalize(vec3(ray.x,max(0.002,ray.y),ray.z));
	vec3 upper = skyRadiance(upperRay,altitude,angularFootprint,false);
	vec3 lower = mix(body,vec3(0.035,0.075,0.11),0.45) * (vec3(illumination) + uNightAmbient);
	vec3 reflected = mix(lower,upper,smoothstep(-0.12,0.04,ray.y));
	// Keep the solar disk on the true reflection direction, with its existing pixel-footprint filter.
	vec3 result = reflected + terrainSolarDisk(ray,altitude,terrainTransmittance(altitude,ray.y),angularFootprint)
		+ waterAurora(ray);
	// The moon and the light around it; ripples break the disc into a glitter path. On screen the disc is close to
	// white already, but a real moon is far brighter than the night around it, and each glint in the path is a tiny
	// image of it, so the reflected disc carries six times its displayed brightness.
	if(ray.y > 0.)
	result += 6. * terrainMoonDisc(ray, angularFootprint) + terrainMoonScatter(ray);
	#ifdef TERRAIN_WEATHER
	if(uDeck.x>0. && ray.y>0.) {
		vec2 cloud=cloudsOnRay(vWorld,ray);
		result=mix(result,cloudRadiance(cloud.y,0.),cloud.x);
	}
	#endif
	return result;
}

uniform float uPlayHalf;
void main()
{
	if(uPlayHalf>0. && max(abs(vWorld.x),abs(vWorld.z))>uPlayHalf) discard;
	vec2 pixelX = dFdx(vWorld.xz);
	vec2 pixelY = dFdy(vWorld.xz);
	vec4 wave = waterVisualSample(vWorld.xz,uWaterTime,pixelX,pixelY);
	vec3 view = normalize(-vRelative);
	vec3 n = waterFacingNormal(terrainWaterNormal(wave),view);
	vec3 reflected = reflect(-view,n);
	float fresnel = uWaterOptics.y * (0.02 + 0.98 * pow(1.0 - clamp(dot(view,n),0.0,1.0),5.0));
	vec3 body = uWaterTint;
	float reflectionFootprint = max(length(dFdx(reflected)),length(dFdy(reflected)));
	float illumination = uSunIntensity / 20.0 * smoothstep(-0.1,0.05,uSunDirection.y);
	vec3 reflection = waterEnvironmentReflection(reflected,wave.x,reflectionFootprint,body,illumination);
	// Use the displaced triangle that participates in the depth test for shoreline coverage.
	float shoreDepth = vWorld.y - vGround;
	float shoreFootprint = max(0.001,fwidth(shoreDepth));
	// Swash along the waterline, then thin surf lines that follow the depth contours over the shallows and run
	// ashore. A slow ripple in their phase breaks them along the beach. Lines too fine for the pixel become their mean.
	float swash = waterShoreCoverage(shoreDepth,shoreFootprint,0.3);
	float shallows = waterShoreCoverage(shoreDepth,shoreFootprint,1.2);
	float surfWeight = waterPhaseFilter(7.0 * dFdx(shoreDepth),7.0 * dFdy(shoreDepth));
	float crest = 0.5 + 0.5 * sin(7.0 * shoreDepth + uWaterTime * 1.6 + 1.7 * sin(0.045 * vWorld.x + 0.6 * sin(0.031 * vWorld.z)));
	crest *= crest;
	crest *= crest;
	float foam = max(0.9 * swash,0.8 * shallows * mix(0.273,crest,surfWeight));
	float wash = wave.w;
	if(wash > 0.0)
	{
		float footprint = max(length(pixelX),length(pixelY));
		float detail = (1.0-smoothstep(0.06,0.3,footprint)) * sin(vWorld.x*11.0 + sin(vWorld.z*7.0)) * sin(vWorld.z*13.0 - uWaterTime*3.0);
		wash *= (0.82+0.18*detail) * (1.0-smoothstep(0.5,2.0,footprint));
	}
	foam = clamp(max(foam,wash) * uWaterOptics.w,0.0,1.0);
	float reflectionWeight = (1.0 - foam) * fresnel;
	float tintWeight = (1.0 - foam) * (1.0 - fresnel) * (1.0 - uWaterOptics.x);
	float alpha = foam + reflectionWeight + tintWeight;
	float sunlit=illumination;
	#ifdef TERRAIN_WEATHER
	// Cloud between the water and the sun stops the beam, and a share of what the deck stops comes back as even light.
	if(uDeck.x>0. && uSunDirection.y>.015)
		sunlit*=1.-deckBlock()*cloudsOnRay(vWorld,uSunDirection).x+deckGlow();
	#endif
	vec3 surfaceLight = vec3(sunlit) + uNightAmbient;
	// Lamps, in the units of illumination, where 20 is full sunlight.
	surfaceLight += terrainSpotLight(vWorld, n, uWaterLevel, 0.0) / 20.0;
	vec3 lit = (foam * mix(vec3(0.65),vec3(1.6,1.85,1.95),wash) * surfaceLight + reflectionWeight * reflection
		+ tintWeight * body * surfaceLight) / max(alpha, 0.00001);
	// A thin film gives way to the bed before the two surfaces intersect. Widen that
	// transition when a pixel spans more depth than the near-field film.
	float wet = smoothstep(0.0,max(0.18,2.0 * shoreFootprint),shoreDepth);
	float air=1.;
	#ifdef TERRAIN_WEATHER
	// The haze over distant water dims under a heavy deck, as it does over the land.
	if(uDeck.x>0. && uSunDirection.y>.015) air=deckAir();
	#endif
	terrainLayerUnevenness = terrainFogBank(uEye.xz, vRelative);
	vec3 display = terrainToneMap(air*terrainAtmosphere(normalize(vRelative),uEye.y,length(vRelative),lit/air));
	color = vec4(terrainDither(display, terrainNightDither(uSunDirection.y)),alpha * wet);
}
