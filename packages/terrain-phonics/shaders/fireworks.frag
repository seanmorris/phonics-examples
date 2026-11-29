#version 300 es
precision highp float;
flat in vec4 vSpan,vWide;
flat in vec3 vColor,vFade;
out vec4 color;
void main()
{
	// Each pixel finds its distance to the star's streak: brightest at the core, the star's color in the glow, and
	// fading along the tail. The pass adds what it draws to the picture, so stars that overlap grow brighter.
	vec2 p=gl_FragCoord.xy-vSpan.xy,ab=vSpan.zw-vSpan.xy;
	float h=clamp(dot(p,ab)/max(dot(ab,ab),.000001),0.,1.);
	float d=length(p-ab*h);
	float core=1.-smoothstep(-.6,.6,d-mix(vWide.x,vWide.y,h));
	float reach=mix(vWide.z,vWide.w,h);
	float glow=exp(-2.5*d*d/(reach*reach));
	float along=mix(vFade.x,vFade.y,h);
	along*=along;
	vec3 hot=mix(vColor,vec3(max(vColor.r,max(vColor.g,vColor.b))),.3);
	color=vec4(min(vec3(1.),along*(hot*core+vColor*glow*vFade.z)),1.);
}
