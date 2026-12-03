<?php
use TerrainSandbox\LampHalos;

(function() {
	$fog=[['bottom'=>-50.,'top'=>200.,'density'=>20.,'enabled'=>true]];
	$car=static fn(float $z,array $lamps): array => ['x'=>0.,'y'=>.5,'z'=>$z,'yaw'=>0.,'lamps'=>$lamps];
	$braking=['brake'=>1.,'headlamps'=>0.];
	$eye=[0.,2.,-40.];
	expect(abs(LampHalos::fog($fog,10.)-.02)<1.e-12 && LampHalos::fog($fog,300.)===0.
		&& LampHalos::fog([['enabled'=>false]+$fog[0]],10.)===0.,'A layer stops light only between its base and top, and only while it is on.');

	$halos=LampHalos::lamps([$car(0.,$braking)],$eye,$fog,1.,1.);
	expect(strlen($halos)===40,'A braking car seen from behind in fog wears a halo on each tail lamp.');
	[$x,,$z,$radius,$glow]=array_values(unpack('g5',$halos));
	expect(abs($x+.62)<1.e-5 && abs($z-37.9)<1.e-4 && $radius>.35 && $radius<2.75 && $glow>0.,'Each halo sits at its lamp and is wider than the lamp.');

	expect(LampHalos::lamps([$car(0.,$braking)],$eye,[],1.,1.)==='','Clear air gives no halo.');
	expect(LampHalos::lamps([$car(0.,['brake'=>0.,'headlamps'=>0.])],$eye,$fog,1.,1.)==='','An unlit lamp has none.');
	expect(LampHalos::lamps([$car(0.,$braking)],$eye,$fog,1.,0.)==='','Halos turned off draw nothing.');
	expect(LampHalos::lamps([$car(-80.,$braking)],$eye,$fog,1.,1.)==='','A car seen from ahead shows no tail lamp halo.');

	$near=array_values(unpack('g5',LampHalos::lamps([$car(-30.,$braking)],$eye,$fog,1.,1.)));
	$far=array_values(unpack('g5',LampHalos::lamps([$car(20.,$braking)],$eye,$fog,1.,1.)));
	expect($far[3]>$near[3],'More fog between spreads the halo wider.');
	expect(LampHalos::lamps([$car(600.,$braking)],$eye,$fog,1.,1.)==='','Enough fog hides the lamp altogether.');

	$day=array_values(unpack('g5',LampHalos::lamps([$car(0.,$braking)],$eye,$fog,0.,1.)));
	expect($day[4]<$glow && $day[4]>0.,'By day the halo is fainter.');
	$tail=array_values(unpack('g5',LampHalos::lamps([$car(0.,['brake'=>0.,'headlamps'=>1.])],$eye,$fog,1.,1.)));
	expect(abs($tail[4]-.5*$glow)<1.e-6,'Tail lamps on with the headlights glow half as bright as under braking.');
})();
