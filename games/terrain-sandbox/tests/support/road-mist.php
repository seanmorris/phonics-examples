<?php
use TerrainPhonics\Landscape;
use TerrainPhonics\Weather;
use TerrainSandbox\RoadMist;

(function() {
	$controls=Weather::DEFAULTS;
	expect(RoadMist::strength(.1,$controls)===0. && RoadMist::strength(1.,$controls)===1.
		&& RoadMist::strength(1.,['mist'=>0]+$controls)===0.,'A road gives spray once it is properly wet, and none with the mist off.');

	$land=new Landscape(['worldSize'=>8192,'heightScale'=>0,'detailAmplitude'=>0]);
	$land->queue(['type'=>'road','points'=>[[0,0,-400],[0,0,400]],'width'=>12.,'shoulder'=>4.]);
	$land->commit();
	// A car heading south down the road, and one beside it on the grass.
	$car=static fn(float $x,float $z,float $speed): array => ['x'=>$x,'y'=>.5,'z'=>$z,'yaw'=>0.,'pitch'=>0.,'speed'=>$speed,'motion'=>'driving'];
	$drive=static function(RoadMist $mist,float $x,float $speed,float $wet,float $seconds=.5,array $eye=[0.,2.,0.]) use ($land,$controls,$car): void {
		for($t=0.;$t<$seconds;$t+=1/60) $mist->step(1/60,['a'=>$car($x,-200.+$speed*$t,$speed)],$land,$wet,$controls,$eye,false);
	};

	$mist=new RoadMist;
	$drive($mist,0.,30.,1.);
	expect($mist->active(),'A car at speed on wet pavement trails mist.');
	for($i=0;$i<240;$i++) $mist->step(1/60,[],$land,1.,$controls,[0.,2.,0.],false);
	expect(!$mist->active(),'The mist thins away once no car is raising it.');

	foreach([[0.,5.,1.,'A car at walking pace lifts none.'],[0.,30.,.1,'A nearly dry road gives none.'],[60.,30.,1.,'A car on the grass lifts none.']] as [$x,$speed,$wet,$message])
	{
		$mist=new RoadMist;
		$drive($mist,$x,$speed,$wet);
		expect(!$mist->active(),$message);
	}

	$mist=new RoadMist;
	$drive($mist,0.,30.,1.,.5,[0.,2.,-2000.]);
	expect(!$mist->active(),'A car too far away to see is left out.');

	$mist=new RoadMist;
	$mist->step(1/60,['a'=>$car(0.,-200.,30.)],$land,0.,$controls,[0.,2.,0.],false);
	$mist->step(1/60,['a'=>$car(0.,100.,30.)],$land,1.,$controls,[0.,2.,0.],false);
	expect(!$mist->active(),'A car moved somewhere else between frames leaves nothing on the way.');
	$mist->step(1/60,['a'=>$car(0.,100.5,30.)],$land,1.,$controls,[0.,2.,0.],false);
	expect($mist->active(),'It trails mist again from where it now is.');
})();
