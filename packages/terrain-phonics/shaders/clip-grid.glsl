uniform ivec4 uDrawCell; // origin, independent-quad row width (zero for strips), tile shift
uniform ivec2 uRingMin, uRingMax, uDiagonalOrigin;
uniform highp sampler2D uRoadDiagonals;
uniform float uRoadsidePad;
uniform vec3 uRoadsideUV, uParentSafe;
uniform highp sampler2D uRoadsideMask;
uniform int uSpan, uTextureMask;
uniform float uGridStep, uMorphWidth;
uniform vec2 uEyeCell;
uniform bool uPacked, uHasParent;
uniform highp sampler2D uElevations, uInk;
ivec2 texelAt(ivec2 cell) { return cell & ivec2(uTextureMask); }
float heightAt(ivec2 cell) {
	vec4 t=texelFetch(uElevations,texelAt(cell),0);
	if(!uPacked) return t.r;
	uvec4 b=uvec4(t*255.+.5);
	return uintBitsToFloat(b.x|(b.y<<8)|(b.z<<16)|(b.w<<24));
}
bool roadAscending(ivec2 cell, int shift) {
	if(shift < -3) return false;
	ivec2 tile = (shift > 0 ? cell >> shift : cell << (-shift)) - uDiagonalOrigin;
	if(any(lessThan(tile,ivec2(0))) || any(greaterThanEqual(tile,textureSize(uRoadDiagonals,0)))) return false;
	int bits = int(texelFetch(uRoadDiagonals,tile,0).r*255.+.5);
	if(shift <= 0) return (bits & (1 << (1-shift))) != 0;
	bool preferred = (bits & 1) != 0, ancestor = (bits & 2) != 0;
	if(preferred == ancestor) return preferred;
	int mask = (1 << shift)-1;
	ivec2 local = cell & mask;
	bool onDiagonal = ancestor ? local.x == local.y : local.x+local.y == mask;
	return onDiagonal ? ancestor : preferred;
}
ivec2 parentOffset(ivec2 cell) {
	ivec2 odd=cell & 1;
	if(odd.x*odd.y != 0 && uDrawCell.z > 0 && roadAscending(cell >> 1,uDrawCell.w-1)) return odd;
	return ivec2(odd.x,-odd.y);
}
ivec2 clipCell() {
	if(uDrawCell.z == 0) return uDrawCell.xy+ivec2(gl_VertexID/2,gl_InstanceID+(gl_VertexID&1));
	ivec2 cell = uDrawCell.xy+ivec2(gl_InstanceID % uDrawCell.z, gl_InstanceID / uDrawCell.z);
	ivec2 corner=ivec2(gl_VertexID/2,gl_VertexID&1);
	return cell+(roadAscending(cell,uDrawCell.w) ? ivec2(1-corner.y,corner.x) : corner);
}
// Collapse unmatched edge midpoints to the exact same integer coordinates as the parent.
ivec2 clipStitchedCell(ivec2 c) {
	if(!uHasParent) return c;
	ivec2 hi = uRoadsidePad>0. ? uRingMax : uRingMin+ivec2(uSpan);
	ivec2 d = min(c-uRingMin, hi-c);
	if(d.x == 0) c.y -= c.y & 1;
	if(d.y == 0) c.x -= c.x & 1;
	return c;
}
vec3 clipNormalAt(ivec2 c, int stride) {
	return normalize(vec3(heightAt(c-ivec2(stride,0))-heightAt(c+ivec2(stride,0)),
		2.*uGridStep*float(stride), heightAt(c-ivec2(0,stride))-heightAt(c+ivec2(0,stride))));
}
vec3 clipNormal(ivec2 c, float morph) {
	if(morph<=0.) return clipNormalAt(c,1);
	ivec2 odd=c&ivec2(1), edge=parentOffset(c);
	// Interpolate the parent's vertex normals before normalizing in the fragment shader.
	// Fine and coarse triangles then shade the same while their coverage is exchanged.
	vec3 parent=clipNormalAt(c-edge,2);
	if(any(notEqual(odd,ivec2(0)))) parent=.5*(parent+clipNormalAt(c+edge,2));
	return morph>=1. ? parent : mix(clipNormalAt(c,1),parent,morph);
}
// Linear through the middle of the approach, with a quadratic ease over each end eighth.
float roadsideFade(float start,float end,float distanceToEye) {
	float t=clamp((distanceToEye-start)/(end-start),0.,1.);
	float q=min(t,1.-t);
	float halfRamp=(q<.125 ? 4.*q*q : q-.0625)/.875;
	return t<.5 ? halfRamp : 1.-halfRamp;
}
float clipMorph(ivec2 c) {
	if(!uHasParent) return 0.;
	vec2 distanceToEye=abs(vec2(c)-uEyeCell);
	float edge=float(uSpan)/2.-3.;
	// The integer grid moves in pairs. Its joining strip is already fully on the
	// parent surface when the ring advances. Include the interior vertices of triangles
	// that change when odd edge vertices are collapsed.
	float radius=max(distanceToEye.x,distanceToEye.y);
	float base=smoothstep(edge-uMorphWidth,edge,radius);
	if(uRoadsidePad<=0. || base<=0.) return base;
	// The mask stays fixed to the spline as the window scrolls. Its outermost triangles
	// are already on the parent plane before either grid moves to its next pair of cells.
	float outer=edge+uRoadsidePad;
	// Spread the height change across the approach, including the 2, 4 and 8 m rings.
	// Each ramp still finishes before the draw boundary exchanges any triangles.
	float start=edge;
	vec2 parentDistance=abs(vec2(c)-uParentSafe.xy);
	float safe=uParentSafe.z-5.;
	float extended=max(roadsideFade(start,outer,radius),
		roadsideFade(min(start,safe-uMorphWidth),safe,max(parentDistance.x,parentDistance.y)));
	if(extended>=base) return base;
	float roadside=textureLod(uRoadsideMask,vec2(c)*uGridStep*uRoadsideUV.z+uRoadsideUV.xy,0.).r;
	if(roadside<=0.) return base;
	// Roughly 14% to 55% grade. The level pavement and open valley use their ordinary morph.
	float bank=smoothstep(.01,.125,1.-clipNormalAt(c,1).y);
	// A cut lip can have a level tangent while lying far from its coarse triangle.
	ivec2 edgeOffset=parentOffset(c);
	if(bank<1. && any(notEqual(edgeOffset,ivec2(0)))) {
		float residual=abs(heightAt(c)-.5*(heightAt(c-edgeOffset)+heightAt(c+edgeOffset)));
		bank=max(bank,smoothstep(.03,.25,residual/uGridStep));
	}
	return mix(base,extended,roadside*bank);
}
float clipHeight(ivec2 c,float morph) {
	ivec2 odd=c&ivec2(1), edge=parentOffset(c);
	float h=heightAt(c);
	if(morph>0. && any(notEqual(odd,ivec2(0)))) h=mix(h,.5*(heightAt(c-edge)+heightAt(c+edge)),morph);
	return h;
}
