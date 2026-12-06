#version 300 es
precision highp float;
precision highp int;
uniform sampler2D artwork;
uniform vec3 eye, sun;
uniform float waterLevel, day;
#define TERRAIN_SIGN_FLASH
// RETROREFLECTION
uniform vec4 textSlots[8]; // Left edge, width and atlas U range of each printed token.
uniform vec4 textV;
in vec2 uv, lettering;
in vec3 relative;
in vec3 tint;
flat in vec3 sheetNormal;
in float elevation, brightness;
flat in float front;
flat in int part;
out vec4 color;
// Print on the front panel itself. Its numerals and artwork share one depth value at every distance.
vec4 mileageInk(vec4 panel) {
	float row=(lettering.y-7.94)/(.0238*64.)+.25;
	vec2 pixel=vec2(lettering.x,1.-row);
	vec2 dx=dFdx(pixel), dy=dFdy(pixel);
	if(row<0. || row>1.) return panel;
	for(int i=0;i<8;i++) {
		vec4 slot=textSlots[i];
		if(slot.y<=0.) break;
		if(lettering.x<slot.x || lettering.x>slot.x+slot.y) continue;
		vec2 scale=vec2(slot.w/slot.y,textV.y);
		vec2 coord=vec2(slot.z,textV.x)+(pixel-vec2(slot.x,0.))*scale;
		vec4 glyph=textureGrad(artwork,coord,dx*scale,dy*scale);
		return glyph+panel*(1.-glyph.a);
	}
	return panel;
}

void main() {
	if(elevation<waterLevel) discard;
	vec3 metal=vec3(.43,.47,.48)*brightness;
	if(part==9) {
		color=vec4(tint,1.);
		return;
	}
	if(part!=5 && part!=7 && part!=8 && part!=10) { color=vec4(metal,1.); return; }
	vec4 ink=texture(artwork,uv);
	if(ink.a<.45) discard;
	if(front<0.) { color=vec4(metal,1.); return; }
	if(part==10) ink=mileageInk(ink);
	vec3 paint=ink.rgb/max(.01,ink.a);
	float retro=retroreflection(eye+relative,eye,sheetNormal,sun,day);
	// Colored sheeting returns a bright tint. Black ink absorbs the beam and white lettering stays distinct.
	float peak=max(paint.r,max(paint.g,paint.b));
	vec3 sheeting=mix(paint,vec3(peak),.10)/(.22+.78*peak);
	color=vec4(mix(paint*brightness,sheeting,retro),1.);
}
