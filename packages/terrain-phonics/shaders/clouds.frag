#version 300 es
precision highp float;
// WEATHER
uniform vec3 uEye;
uniform float uExposure;
uniform float uDither; // how much the night dither applies, from 0 by day to 1 at night
uniform vec3 uFlash[4]; // where each lit strike leaves the cloud, as X and Z in meters, and how brightly it shines
uniform int uFlashes;
uniform vec3 uDim; // the share of its own light the cloud loses while lightning is lit
uniform vec3 uFlashColor; // the color a strike lights the cloud with
in vec2 vDelta;
out vec4 color;
void main()
{
	vec2 world=uEye.xz+vDelta;
	vec2 cloud=cloudSample(world);
	float dy=uEye.y-uDeck.y;
	float fade=1.-smoothstep(35000.,60000.,length(vec3(vDelta,dy)));
	float alpha=cloud.x*fade*smoothstep(0.,22.,abs(dy));
	vec3 light=cloudRadiance(cloud.y,smoothstep(-20.,20.,dy));
	// At night a moon above the horizon lights the underside a silvery gray, and thin cloud near the moon glows with
	// the light it lets through.
	if(uMoonLight.y > 0. && uDeck.w < 1.) {
		vec3 toward=normalize(vec3(vDelta.x,uDeck.y-uEye.y,vDelta.y));
		float angle=degrees(acos(clamp(dot(toward,uMoon),-1.,1.)));
		float shine=uMoonLight.x*uMoonLight.y*(1.-uDeck.w)*smoothstep(-.03,.15,uMoon.y);
		light+=shine*(vec3(.019,.02,.023)*(1.-.4*cloud.y)
			+vec3(1.,.98,.95)*(.12*exp(-angle/2.)+.025*exp(-angle/10.))*(1.-.75*cloud.y));
	}
	vec3 shown=pow(1.-exp(-light*uExposure),vec3(1./2.2));
	// While lightning is lit the cloud darkens as the land does, and each strike lights it again around its top:
	// fully at the bolt, a quarter as much 1,400 meters away and almost nothing past three kilometers. Thin cloud
	// passes more of that light than thick cloud, so the flash shows the deck's structure.
	if(uFlashes>0) {
		float lit=0.;
		for(int i=0;i<uFlashes;i++) {
			vec2 d=(world-uFlash[i].xy)/1400.;
			float near=1./(1.+dot(d,d));
			lit+=uFlash[i].z*near*near;
		}
		vec3 glow=uFlashColor*min(lit,1.)*mix(1.,.6,cloud.y);
		shown*=1.-uDim;
		shown+=glow*(1.-shown);
	}
	color=vec4(terrainDither(shown,uDither),alpha);
}
