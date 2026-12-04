<?php
declare(strict_types=1);
require dirname(__DIR__).'/autoload.php';
require dirname(__DIR__,3).'/packages/terrain-phonics/autoload.php';
use TerrainPhonics\{Atmosphere,JoinedTerrain,Landscape,Starfield,Weather};
use TerrainSandbox\{JourneyClimate,JourneyNetwork,JourneyRoad,Session};

function checkClimate(bool $ok,string $why): void { if(!$ok) throw new RuntimeException($why); }
function closeClimate(float $a,float $b): bool { return abs($a-$b)<1e-8; }
$clear=['azimuth'=>350.,'elevation'=>25.,'exposure'=>1.,'skyLight'=>1.,'nightGlow'=>.4]
	+ Starfield::DEFAULTS + array_intersect_key(Weather::DEFAULTS,JourneyClimate::WEATHER+['kind'=>true]);
$rain=['azimuth'=>10.,'exposure'=>2.]+Weather::PRESETS['rain']+$clear;
$snow=Weather::PRESETS['snow']+$rain;
$row=static fn($at,$state)=>['at'=>$at,'state'=>$state];
$plan=['initial'=>$clear,'stages'=>['A'=>[$row(50,$rain)],'B'=>[$row(80,$snow)],'C'=>[$row(20,$clear)]]];
$net=new JourneyNetwork("A rolling-prairie -> B,C\nB canyon -> D\nC mountain -> D\nD coast");
$climate=new JourneyClimate($plan,$net->order);
$oldConditions = array_diff_key($clear, Weather::EFFECT_LIMITS);
$oldClimate = new JourneyClimate(['initial'=>$oldConditions,'stages'=>['A'=>[$row(100,$oldConditions)]]],
	['A'], ['milkyWay'=>187,'sandColor'=>'#BC782A']);
checkClimate($oldClimate->stages['A'][0]['state']['milkyWay']===187.
	&& $oldClimate->initial['sandColor']==='#bc782a','Older boundaries inherit the saved landscape effects.');
$darkSand = ['sandColor'=>'#000000','blowSand'=>0.]+$climate->initial;
$lightSand = ['sandColor'=>'#ffffff','blowSand'=>100.]+$darkSand;
$sand = JourneyClimate::transition($darkSand,$lightSand,.5);
checkClimate($sand['blowSand']===50. && $sand['sandColor']==='#bcbcbc','Windblown sand and its linear-light color fade together.');
try {
	JourneyClimate::conditions(['sandColor'=>'blue']+$oldConditions);
	throw new RuntimeException('Accepted an invalid sand color.');
} catch(InvalidArgumentException) {}
$span=16384;
$r=(new Landscape($net->recipe('A',$span)))->recipe();
$west=-$r['worldSize']/2;
$from=$climate->entrance('A',$net);
$sample=fn($x,$z=0.)=>$climate->at('A',['B','C'],$r,$from,$x,$z);
$mid=$sample($west+.25*$span);
checkClimate(closeClimate($mid['azimuth'],0.) && closeClimate($mid['exposure'],1.5) && closeClimate($mid['intensity'],50.),'Midpoint takes shortest sun arc and fades in rain.');
checkClimate($sample($west-50)===$from && $sample($west+.7*$span)===$sample($west+.5*$span),'Endpoint conditions hold.');
checkClimate($sample($west+.25*$span)===$mid,'Driving back reproduces the conditions for that location.');
[$origin,$left,$right]=JoinedTerrain::origins($span,2);
$x=$left[0]-.1*$span; // 40% along B, halfway through rain to snow.
$faded=$sample($x,$left[1]);
checkClimate(closeClimate($faded['intensity'],0.),'Particle type changes with precipitation faded out.');
checkClimate($sample($x,$right[1])['kind']==='none','Forks have independent weather.');
// A fork can sample an arm at exactly the point where its own precipitation changes type.
$steadyRain=['stages'=>['B'=>[$row(80,$snow)]],'initial'=>$rain];
$fork=new JourneyClimate($steadyRain,$net->order);
$forkAt=fn($x,$z)=>$fork->at('A',['B','C'],$r,$fork->initial,$x,$z);
$edge=JoinedTerrain::GAP/2;
$before=$forkAt($x-.1,0.);
$after=$forkAt($x+.1,0.);
checkClimate($before['kind']==='rain' && $after['kind']==='rain'
	&& abs($before['intensity']-50.)<.01 && abs($after['intensity']-50.)<.01,
	'Crossing a change on one fork arm preserves the rain contributed by the other arm.');

function checkParticleFade(callable $sample,string $outgoing,string $incoming,float $start,float $end): void
{
	checkClimate(closeClimate($sample(0.)['intensity'],$start),'Start at the authored strength.');
	$last=$start;
	$dry=0;
	$arriving=false;
	for($i=0;$i<=200;$i++) {
		$state=$sample($i/200.);
		$amount=$state['intensity'];
		if($amount==0.) {
			checkClimate(!$arriving,'The dry interval precedes incoming precipitation.');
			$dry++;
		} elseif($state['kind']===$outgoing) {
			checkClimate(!$dry && $amount<=$last,'Outgoing precipitation fades monotonically.');
		} else {
			checkClimate($state['kind']===$incoming && $dry>1 && $amount>=$last,'Incoming precipitation builds after a dry interval.');
			$arriving=true;
		}
		$last=$amount;
	}
	checkClimate($arriving && closeClimate($last,$end),'The new precipitation reaches its authored strength.');
}
$lightSnow=['intensity'=>40.]+$snow;
$uneven=new JourneyClimate(['initial'=>$rain,'stages'=>['A'=>[$row(100,$lightSnow)]]],['A']);
$along=fn($t)=>$uneven->at('A',[],$r,$uneven->initial,$west+$span*$t,0.);
checkParticleFade($along,'rain','snow',100.,40.);
checkParticleFade(fn($t)=>$along(1.-$t),'snow','rain',40.,100.);
checkParticleFade(fn($t)=>$forkAt($left[0]+.4*$span,(2.*$t-1.)*$edge),'snow','rain',100.,100.);
// Dry weather may retain an intensity in an authored plan, but contributes no particles.
$dry=['intensity'=>75.]+$clear;
foreach([[$dry,$lightSnow,20.],[$lightSnow,$dry,20.],[$lightSnow,$snow,70.]] as [$a,$b,$halfway]) {
	$leg=new JourneyClimate(['initial'=>$a,'stages'=>['A'=>[$row(100,$b)]]],['A']);
	$middle=$leg->at('A',[],$r,$leg->initial,$west+$span/2,0.);
	checkClimate($middle['kind']==='snow' && closeClimate($middle['intensity'],$halfway),
		'A dry endpoint or matching type uses the full interval.');
}
$arrivals=['B'=>'A'];
$shift=$net->translation('A','B',$r);
$br=(new Landscape($net->recipe('B',$span)))->recipe();
checkClimate($climate->at('B',['D'],$br,$climate->entrance('B',$net,$arrivals),$x+$shift[0],$left[1]+$shift[2])===$faded,'Rebasing the same physical point leaves the sky and weather unchanged.');
$arrivals['D']='B';
checkClimate($climate->entrance('D',$net,$arrivals)['kind']==='snow','Rejoin inherits the traveled arm.');
$arrivals['C']='A';
$arrivals['D']='C';
$copy=new JourneyClimate($climate->plan(),$net->order);
$arrivals=JourneyClimate::checkedArrivals($arrivals,$net);
checkClimate($copy->entrance('D',$net,$arrivals)['kind']==='none','Saved rejoin remembers the other arm.');
$session=new Session(JourneyRoad::recipe('coast',['canyon'],$span));
$month=Atmosphere::SYNODIC_MONTH;
$waning=['diskSize'=>50.,'horizonMagnification'=>20.,'moonPhase'=>$month-1.,'moonGlow'=>40.,'moonHalo'=>0.,'aurora'=>0.,'auroraSkyDim'=>20.,'auroraWarmth'=>10.,'elevation'=>-47.]+$clear;
$waxing=['diskSize'=>150.,'horizonMagnification'=>100.,'moonPhase'=>1.,'moonGlow'=>160.,'moonHalo'=>80.,'aurora'=>150.,'auroraSkyDim'=>80.,'auroraWarmth'=>70.,'elevation'=>-25.]+$rain;
$direct=['initial'=>$waning,'stages'=>['W'=>[$row(50,$waxing)]]];
$action=['type'=>'journey-climate','generation'=>$session->generation,'climate'=>$direct];
$session->camera->position=[$west+.25*$span,40.,0.];
$session->input(['actions'=>[$action]],0.,1.);
checkClimate($session->settings['diskSize']===100. && $session->settings['horizonMagnification']===60.,
	'Both disk settings interpolate along the road.');
checkClimate(closeClimate($session->atmosphere->moonPhase(),0.) && $session->atmosphere->moonLook()===[100.,40.]
	&& $session->atmosphere->aurora()===75. && $session->atmosphere->auroraLook()===[50.,40.]
	&& $session->settings['elevation']===-36.,'All six night controls reach the renderer, crossing new moon at midnight settings.');
$opposites=['initial'=>['moonPhase'=>0.,'azimuth'=>0.,'heading'=>0.]+$clear,'stages'=>[]];
foreach(['B'=>1/3,'C'=>2/3] as $id=>$turn)
	$opposites['stages'][$id]=[$row(100,['moonPhase'=>$turn*$month,'azimuth'=>$turn*360.,'heading'=>$turn*360.]+$clear)];
$forkSky=new JourneyClimate($opposites,$net->order);
foreach([.2,.67,.68,.75,.95,1.] as $fraction) {
	$middle=$forkSky->at('A',['B','C'],$r,$forkSky->initial,$edge+$span*$fraction,0.);
	foreach(['moonPhase'=>$month,'azimuth'=>360.,'heading'=>360.] as $key=>$period)
		checkClimate(min(abs($middle[$key]),abs($middle[$key]-$period))<1e-8,'Opposing fork arms keep a continuous '.$key.' at the seam.');
}
checkClimate(closeClimate($session->settings['exposure'],1.5) && closeClimate($session->weather->controls()['coverage'],44.),'Applying a plan updates the running renderer and weather.');
$invalid=$action; $invalid['climate']['stages']['W'][]=$row(50,$snow);
$session->input(['actions'=>[$invalid]],0.,1.);
checkClimate(count($session->journeyClimate()->stages['W'])===1,'Invalid edit leaves the active journey intact.');
$doc=$session->save();
$loaded=new Session;
$loaded->load($doc);
checkClimate($loaded->journeyClimate()->plan()===$session->journeyClimate()->plan(),'Save and load round trip.');
$legacy=json_decode($doc,true,flags:JSON_THROW_ON_ERROR);
$legacy['journeyClimate']=['initial'=>$clear,'stages'=>['W'=>[$row(50,$rain)]]];
$legacy['settings']['aurora']=87.;
$legacy['settings']['moonPhase']=4.5;
$old=new Session;
$old->load(json_encode($legacy,JSON_THROW_ON_ERROR));
checkClimate($old->journeyClimate()->initial['aurora']===87. && $old->journeyClimate()->stages['W'][0]['state']['moonPhase']===4.5,
	'Older boundaries inherit the saved landscape sky.');
$tape=$session->demo;
$tape->start($session);
$session->camera->position[0]+=100.;
$session->step(.04);
$tape->capture($session,true);
$tape->finish();
$recorded=json_decode($tape->export(),true,flags:JSON_THROW_ON_ERROR);
checkClimate(count($recorded['worlds'])===1,'Continuous lighting must not serialize a new world per frame.');
$loaded->replayJourneyLight($tape->frame($tape->duration()));
checkClimate(abs($loaded->settings['exposure']-$session->settings['exposure'])<1e-6
	&& $loaded->settings['exposure']>1.5,'Seeking a demo restores the light for the recorded position.');
$fraction=$tape->frame($tape->duration()/2.);
$loaded->replayJourneyLight($fraction);
checkClimate($loaded->atmosphere->aurora()>75. && $loaded->atmosphere->aurora()<$session->atmosphere->aurora()
	&& $loaded->atmosphere->moonPhase()>0. && $loaded->atmosphere->moonPhase()<$session->atmosphere->moonPhase(),
	'Between recorded samples the moon and aurora follow the interpolated position.');
$session->input(['actions'=>[['climate'=>null]+$action]],0.,1.);
checkClimate(!isset(json_decode($session->save(),true)['journeyClimate']),'Disabling restores the ordinary save format.');
// Cross an authored boundary 1% into the arriving landscape, on either side of a network handoff.
$night=['elevation'=>-35.,'aurora'=>0.]+$clear;
$seam=new JourneyClimate(['initial'=>$night,'stages'=>['B'=>[$row(1.,['aurora'=>100.]+$night)]]],$net->order);
$oldEntry=$seam->entrance('A',$net);
$newEntry=$seam->entrance('B',$net,['B'=>'A']);
$last=0.;
for($i=-1;$i<=101;$i++) {
	$x=$edge+$span*.0001*$i;
	$a=$seam->at('A',['B','C'],$r,$oldEntry,$x,$left[1])['aurora'];
	$b=$seam->at('B',['D'],$br,$newEntry,$x+$shift[0],$left[1]+$shift[2])['aurora'];
	checkClimate(closeClimate($a,$b) && $a>=$last && $a-$last<1.51,'The entrance ramp stays continuous in either coordinate system.');
	$last=$a;
}
checkClimate($last===100.,'The northern lights reach the authored strength at the boundary.');
// Preset skies also have a transition when the author has not supplied weather boundaries.
$polar = new Session(JourneyRoad::recipe('coast',['alaska-range','canyon'],$span));
foreach([[-$edge,-$edge,0.], [0.,-$edge,50.], [$edge,-$edge,100.], [$edge,0.,50.],
	[$edge,$edge,0.], [0.,-$edge,50.], [-$edge,-$edge,0.]] as [$x,$z,$expected]) {
	$polar->camera->position=[$x,5000.,$z];
	$polar->step(1/60);
	checkClimate(closeClimate($polar->atmosphere->aurora(),$expected),'Preset aurora fades on either fork and when driving back.');
	checkClimate(closeClimate($polar->status()['settings']['aurora'],$expected) && $polar->settings['aurora']==0.,
		'The Lab reports the visible aurora and preserves the departure setting.');
}
$polar->replayJourneyLight(['mode'=>'car','camera'=>$polar->camera,'vehicle'=>['x'=>0.,'z'=>-$edge]]);
checkClimate(closeClimate($polar->atmosphere->aurora(),50.),'A seek samples the same connector at the recorded car position.');
$polar->input(['values'=>['aurora'=>37.]],0.,1.);
$polar->step(1/60);
checkClimate($polar->atmosphere->aurora()===37.,'A manual sky strength survives the crossing.');
$polar->close();
echo "Journey climate passed.\n";
