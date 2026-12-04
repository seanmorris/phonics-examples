<?php
use TerrainPhonics\Camera;
use TerrainPhonics\Weather;
use TerrainSandbox\ThunderAcoustics;

(function() {
	$controls=Weather::DEFAULTS;
	[$strike,$roll,$cutoff,$share]=ThunderAcoustics::shape(300.,$controls);
	expect($share===1. && abs($strike-.8)<1.e-9 && abs($roll-.8)<1.e-9 && $cutoff>13000.,
		'A strike 300 meters off is heard whole, with nearly all of its top end.');
	[$strike,$roll,$cutoff,$share]=ThunderAcoustics::shape(4000.,$controls);
	expect($strike===0. && $share===0. && $roll>.3 && $cutoff<1500.,
		'At 4 kilometers the strike itself is gone and only the echoes carry, muffled.');
	[,$far,$low]=ThunderAcoustics::shape(12000.,$controls);
	expect($far<$roll && $far>.1 && $low<300. && $low>=160.,'At 12 kilometers the thunder is a quiet low rumble.');
	expect(ThunderAcoustics::shape(300.,['thunder'=>0]+$controls)[0]===0.,'Thunder turned off is silent.');

	$ear=new Camera;
	$ear->position=[0,2,0];
	$thunder=new ThunderAcoustics;
	$heard=[];
	$play=static function(...$sound) use (&$heard) { $heard[]=$sound; return true; };
	// Check the first lit frame separately from subsequent frames of the same bolt.
	$right=$ear->basis()[1];
	$at=static fn(float $meters): array => [$right[0]*$meters,2.,$right[2]*$meters];
	$strikes=[['3430:0:5',$at(3430.),$at(3430.)]];
	$thunder->frame($strikes,$ear,$controls,$play,5.);
	expect(count($heard)===1 && $heard[0][4]>.999,'A distant bolt sounds on its first frame, from the right.');
	for($i=1;$i<30;$i++) $thunder->frame($strikes,$ear,$controls,$play,5.+$i/60);
	expect(count($heard)===1,'A strike lit for many frames sounds once.');
	expect($heard[0][0]===0. && $heard[0][1]>0. && $heard[0][3]===4.,'It is past the strike\'s reach, so only the echoes play.');
	$thunder->frame([['-200:0:6',$at(-200.),$at(-200.)]],$ear,$controls,$play,6.);
	expect(count($heard)===2 && $heard[1][0]>.5 && $heard[1][4]<-.999 && $heard[1][5]===1.,
		'A close bolt sounds on its first frame with the full crack on the left.');
	// The nearest part of this tall bolt is level with the ear, 686 meters off.
	$thunder->frame([['686:0:6',[686.*$right[0],-500.,686.*$right[2]],[686.*$right[0],2500.,686.*$right[2]]]],$ear,$controls,$play,6.5);
	expect(count($heard)===3 && abs($heard[2][0]-ThunderAcoustics::shape(686.,$controls)[0])<1.e-9,'A tall bolt is heard at the level of its nearest part.');
	array_pop($heard);
	$thunder->frame($strikes,$ear,['thunder'=>0]+$controls,$play,7.);
	$thunder->frame([['9:9:7',$at(500.),$at(500.)]],$ear,['thunder'=>0]+$controls,$play,7.);
	expect(count($heard)===2,'No thunder is sent while it is turned off.');
})();
