// Cell centers are in world X/Z. Match the separable terrain weights at seams and corners.
uniform vec2 uCellOrigin[JOURNEY_REGIONS];
vec3 journeySurface(vec3 world, vec3 normal, vec3 relative, float footprint, bool pavement,
	out vec3 litNormal, out vec2 finish, out vec3 bounce)
{
	float weights[JOURNEY_REGIONS], detail[JOURNEY_REGIONS], total=0., lead=0.;
	for(int i=0;i<JOURNEY_REGIONS;i++) {
		vec2 w=1.-smoothstep(vec2(.44*uJoinWidth),vec2(.56*uJoinWidth),abs(world.xz-uCellOrigin[i]));
		weights[i]=w.x*w.y; total+=weights[i]; lead=max(lead,weights[i]);
	}
	if(total<.00001) { litNormal=normal; finish=vec2(0.); bounce=vec3(0.); return palettes[0].colors[0]; }
	for(int i=0;i<JOURNEY_REGIONS;i++) {
		detail[i]=smoothstep(.85*lead,lead,weights[i]); weights[i]/=total;
	}
	vec3 albedo=vec3(0.); litNormal=vec3(0.); bounce=vec3(0.); finish=vec2(0.);
	// SAMPLE REGIONS
	litNormal=pavement?normal:normalize(litNormal);
	return albedo;
}
