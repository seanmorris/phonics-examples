#version 300 es
precision highp float;
precision highp int;
// One firework shell: a comet that climbs from the ground, a flash as it opens, then a burst of stars. Each instance
// is one star, the flash, or one piece of the comet's tail, drawn as a short streak along its path. Nothing is
// simulated: where a star is follows from the shell's seed and its age alone, so no star is ever uploaded.
uniform mat4 uViewProjection;
uniform vec3 uGround,uBurst; // where the shell leaves the ground and where it bursts, from the eye, in meters
uniform vec4 uShell; // seed, seconds since launch, seconds it climbs, seconds its stars burn
uniform vec3 uKind; // kind of burst, its size as a share of the designed size, and how much shows through cloud
uniform vec3 uColors[2];
uniform vec3 uView; // angle one pixel spans, then the viewport's width and height in pixels
flat out vec4 vSpan; // the streak's two ends in pixels
flat out vec4 vWide; // the core's radius at each end, then the glow's radius at each end, in pixels
flat out vec3 vColor; // the star's color times its brightness
flat out vec3 vFade; // brightness at the streak's head and at its far end, then how strong its glow is
const int COMET=8;
const int PEONY=0,CHRYSANTHEMUM=1,WILLOW=2,RING=3,PALM=4,CRACKLE=5;
uint mixBits(uint x) { x=(x^(x>>16u))*2246822519u; x=(x^(x>>13u))*3266489917u; return x^(x>>16u); }
float unit(uint n) { return float(mixBits(n)>>8u)/16777216.; }
vec3 sphere(float a, float b)
{
	float y=2.*a-1.,r=sqrt(max(0.,1.-y*y)),turn=6.2832*b;
	return vec3(r*cos(turn),y,r*sin(turn));
}
// Where a star is, a time after the burst. It leaves at `speed` along `way`, the air slows it by `drag` each second,
// and it falls at `fall` meters per second squared, slowed the same way.
vec3 starAt(vec3 way, float speed, float drag, float fall, float since)
{
	float slowed=(1.-exp(-drag*since))/drag;
	return uBurst+way*(speed*slowed)-vec3(0.,fall/drag*(since-slowed),0.);
}
void main()
{
	int id=gl_InstanceID,kind=int(uKind.x+.5);
	float since=uShell.y-uShell.z; // seconds since the burst; negative while the shell climbs
	vec3 p0,p1,color,fade=vec3(1.,0.,.2);
	// A piece's quad reaches `edge` glow radii from its streak, and its glow is never wider than `widest` pixels.
	// A star's faint glow is cut short, so a burst close to the eye does not fill the screen many times over.
	float core,glow,light,narrow=.35,edge=1.15,widest=24.;
	if(id<COMET) {
		// The comet: eight pieces of tail behind the shell as it climbs, slowing toward the top, each fainter than
		// the one ahead of it.
		float piece=float(id);
		vec2 at=clamp((uShell.y-vec2(piece,piece+1.)*.035)/uShell.z,0.,1.);
		at=1.-(1.-at)*(1.-at);
		p0=mix(uGround,uBurst,at.x);
		p1=mix(uGround,uBurst,at.y);
		color=vec3(1.,.74,.42);
		core=.3;
		glow=1.4;
		light=since<0. && uShell.y>0. ? .75 : 0.;
		fade.xy=1.-vec2(piece,piece+1.)/float(COMET);
		narrow=1.;
	} else if(id==COMET) {
		// The flash as the shell opens: one soft glow at the burst point, gone within a quarter of a second.
		p0=p1=uBurst;
		color=mix(uColors[0],vec3(1.),.6);
		core=.4*uKind.y;
		glow=20.*uKind.y;
		light=since>0. && since<.4 ? 1.5*exp(-since/.08) : 0.;
		fade=vec3(1.);
		edge=1.7;
		widest=160.;
	} else {
		uint star=mixBits(uint(uShell.x)*131u+uint(id));
		float a=unit(star),b=unit(star+1u),c=unit(star+2u),d=unit(star+3u);
		vec3 way=sphere(a,b);
		float speed=85.*mix(.86,1.,c),drag=1.55,fall=5.5,tail=.09,lag=0.;
		color=uColors[0];
		if(kind==PEONY && c<.22) {
			// A round shell has a smaller ball of a second color at its heart.
			speed*=.45;
			color=uColors[1];
		} else if(kind==CHRYSANTHEMUM) {
			tail=.3;
			color=since<.45*uShell.w ? uColors[0] : uColors[1];
		} else if(kind==WILLOW) {
			speed*=.72;
			drag=1.1;
			fall=8.5;
			tail=1.2;
		} else if(kind==RING) {
			// A ring lies in one tilted plane, with every star leaving at the same speed.
			vec3 axis=sphere(unit(uint(uShell.x)+7u)*.4+.55,unit(uint(uShell.x)+8u));
			vec3 across=normalize(cross(axis,vec3(.3,.1,.9)));
			way=across*cos(6.2832*a)+cross(axis,across)*sin(6.2832*a);
			speed=85.;
			color=b<.5 ? uColors[0] : uColors[1];
		} else if(kind==PALM) {
			// A palm has eight arms spread around the shell that rise, arch over and droop. The stars of one arm
			// leave on one heading at one speed, and each lights a short piece of the arm's path, the pieces
			// farther back fainter. Together they draw one comet with a long tail that bends as it falls.
			float spoke=floor(a*8.);
			uint arm=mixBits(uint(uShell.x)+uint(spoke)*17u);
			way=normalize(sphere(.45+.5*unit(arm),(spoke+.2+.6*unit(arm+1u))/8.)+vec3(0.,.15,0.));
			speed=85.;
			drag=1.2;
			fall=13.;
			lag=1.3*c*c;
			tail=.1;
			narrow=1.;
			fade.xy=vec2(1.,.6);
		} else if(kind==CRACKLE) {
			speed*=mix(.45,1.,d);
			tail=.05;
		}
		speed*=uKind.y;
		float life=uShell.w*mix(.75,1.,d);
		p0=starAt(way,speed,drag,fall,max(0.,since-lag));
		p1=starAt(way,speed,drag,fall,max(0.,since-lag-tail));
		core=.4*sqrt(uKind.y);
		glow=2.4*sqrt(uKind.y);
		// A star takes an eighth of a second to light, so a shell opens as the flash's soft glow and not as a hard
		// ball of stars drawn on top of one another. It dies away over the last part of its burn.
		light=since>0. && since<life
			? smoothstep(0.,.12,since)*(1.-smoothstep(.55*life,life,since))*(1.+.5*exp(-since/.15))
			: 0.;
		// A crackling star flickers on and off once it has flown out.
		if(kind==CRACKLE && since>.35*life) light*=1.7*step(.55,unit(star+uint(since*24.)+11u));
		if(kind==WILLOW) light*=.8;
		if(kind==PALM) light*=since>lag ? mix(1.,.15,c) : 0.;
		// A ring lights one star in three. With every star lit they would run together into a white line.
		if(kind==RING && id%3!=0) light=0.;
	}
	light*=uKind.z;
	vec4 c0=uViewProjection*vec4(p0,1.),c1=uViewProjection*vec4(p1,1.);
	vSpan=vWide=vec4(0.);
	vColor=vFade=vec3(0.);
	if(light<=.004 || min(c0.w,c1.w)<.3) {
		gl_Position=vec4(2.,2.,2.,1.);
		return;
	}
	vec2 s0=(c0.xy/c0.w*.5+.5)*uView.yz,s1=(c1.xy/c1.w*.5+.5)*uView.yz;
	vec2 pixel=vec2(c0.w,c1.w)*uView.x; // meters one pixel spans at each end
	// A star is never drawn narrower than most of a pixel. One too far off to fill that width is fainter instead,
	// down to three tenths, so a distant show still reads. Nor is its core ever wider than a few pixels: a star is
	// a small burning pellet, and one passing close to the eye should stay a bright line and not become a bar.
	float least=max(.7,.0007*uView.z);
	vec2 radius=clamp(vec2(core)/pixel,vec2(least),vec2(max(3.,.003*uView.z)));
	light*=clamp(core/(pixel.x*least),.3,1.);
	vec2 halo=max(radius*3.,min(vec2(glow)/pixel,vec2(widest)));
	vec2 axis=s1-s0;
	float span=length(axis);
	axis=span>.001 ? axis/span : vec2(1.,0.);
	vec2 corner=vec2(float(gl_VertexID&1),float(gl_VertexID>>1))*2.-1.;
	float pad=max(halo.x,halo.y)*edge+1.5;
	vec2 at=mix(s0,s1,corner.y*.5+.5)+(axis*corner.y+vec2(-axis.y,axis.x)*corner.x)*pad;
	gl_Position=vec4(at/uView.yz*2.-1.,mix(c0.z/c0.w,c1.z/c1.w,corner.y*.5+.5),1.);
	vSpan=vec4(s0,s1);
	// A star's tail narrows behind it.
	vWide=vec4(radius.x,radius.y*narrow,halo.x,halo.y*mix(.5,1.,narrow));
	vColor=color*light;
	vFade=fade;
}
