/** The far bank's share of the note. Each bank's six firings set the pitch; the near pipe carries most of it. */
const FAR_BANK = .15;

/**
 * Feed the collectors into a pipe whose open end reflects pressure back inverted. The round trip is fixed in time,
 * so its resonances stay put while the firing harmonics sweep through them with the revs.
 */
function pipe(context, nodes, input, output, roundTrip, reflection)
{
	const sum = context.createGain(), delay = context.createDelay(.02), damping = context.createBiquadFilter();
	const back = context.createGain();

	delay.delayTime.value = roundTrip;
	damping.frequency.value = 2600;
	damping.Q.value = -3;
	back.gain.value = reflection;

	input.connect(sum).connect(output);
	sum.connect(delay).connect(damping).connect(back).connect(sum);
	nodes.push(sum, delay, damping, back);
}

export function startEngine(context, recording, tone, output = context.destination)
{
	const crank = context.createBufferSource();
	const cycleRate = 64/recording.duration;
	const banks = context.createChannelSplitter(2), volume = context.createGain();
	const collector = context.createGain(), far = context.createGain();
	const tailpipes = context.createGain(), body = context.createBiquadFilter(), rumble = context.createBiquadFilter();
	const muffler = context.createBiquadFilter(), baffle = context.createBiquadFilter();
	const bark = context.createBiquadFilter(), bite = context.createGain();
	const nodes = [banks,volume,collector,far,tailpipes,body,rumble,muffler,baffle,bark,bite];

	crank.buffer = recording;
	crank.playbackRate.value = tone.cycle/cycleRate;
	crank.loop = true;
	crank.connect(banks);

	// The near bank's pipe carries the note: its six firings per cycle, rpm/20. The far bank's firings fall between
	// them and add the octave above.
	banks.connect(collector, 0);
	far.gain.value = FAR_BANK;
	banks.connect(far, 1).connect(collector);

	// Open throttle brings out upper harmonics of the same exhaust discharges.
	bark.type = 'bandpass';
	bark.frequency.value = 1400;
	bark.Q.value = .8;
	bite.gain.value = tone.bite;
	collector.connect(bark).connect(bite).connect(volume);

	// Left and right tailpipes of different lengths, heard together.
	pipe(context, nodes, collector, tailpipes, .0053, -.42);
	pipe(context, nodes, collector, tailpipes, .0069, -.34);
	// Sets the exhaust's loudness against the tire recordings.
	tailpipes.gain.value = 1.7;

	// The muffler's volume booms below the note, and subsonic pressure drift stays out of the speakers.
	body.type = 'lowshelf';
	body.frequency.value = 180;
	body.gain.value = 17;
	rumble.type = 'highpass';
	rumble.frequency.value = 30;
	rumble.Q.value = -3;

	// A longer metal exhaust passage gives repeated collector pulses a low, fixed resonance under the note.
	const throat = context.createBiquadFilter(), growl = context.createGain();
	throat.frequency.value = 170;
	throat.Q.value = -3;
	growl.gain.value = .85;
	collector.connect(throat);
	pipe(context, nodes, throat, growl, .0086, -.55);
	growl.connect(volume);
	nodes.push(throat, growl);

	// Two baffles round the note off steeply above its cutoff.
	for(const stage of [muffler, baffle])
	{
		stage.frequency.value = tone.cutoff;
		stage.Q.value = -3;
	}

	volume.gain.value = 0;
	tailpipes.connect(body).connect(rumble).connect(muffler);
	muffler.connect(baffle).connect(volume).connect(output);

	const now = context.currentTime;
	crank.start(now);
	volume.gain.setTargetAtTime(tone.level, now, .018);

	return {

		update(next) {
			const at = context.currentTime;

			if(next.cycle !== tone.cycle) crank.playbackRate.setTargetAtTime(next.cycle/cycleRate, at, .018);

			if(next.level !== tone.level) volume.gain.setTargetAtTime(next.level, at, .033);

			if(next.cutoff !== tone.cutoff)
			for(const stage of [muffler, baffle]) stage.frequency.setTargetAtTime(next.cutoff, at, .035);

			if(next.bite !== tone.bite) bite.gain.setTargetAtTime(next.bite, at, .035);

			tone = next;
		}


		, stop() {
			const at = context.currentTime;
			volume.gain.setTargetAtTime(0, at, .012);

			crank.onended = () => { for(const node of [crank,...nodes]) node.disconnect(); };

			crank.stop(at + .075);
		}
	};
}

/** Local audio preferences. The four levels are percentages. */
export const AUDIO_DEFAULTS = {master: 80, engine: 100, tires: 100, thunder: 100, burstDelay: false};

/** Settings the soundtrack owns. The pause menu reaches them through the same bridge. */
const MUSIC_SETTINGS = ['tracks', 'track', 'music', 'playing', 'title'];
/** What the pause menu reads for the music while the soundtrack is not loaded. */
const MUSIC_DEFAULTS = {tracks: '["Off"]', track: 'Off', music: 0, playing: false, title: ''};

const AUDIO_PREFERENCE = 'terrain-sandbox.audio';

/** A level's gain. Squaring gives the lower half of a slider the quiet end, where ears tell levels apart. */
const fader = percent => (percent/100)**2;

/**
 * Validate a saved or requested audio preference.
 * @param {string} name Audio preference key.
 * @param {*} value Level percentage or the direct burst delay switch.
 * @returns {boolean} Whether the value is valid for that level.
 */
export function audioSetting(name, value)
{
	if(name === 'burstDelay') return typeof value === 'boolean';

	return Object.hasOwn(AUDIO_DEFAULTS, name) && Number.isFinite(value) && value >= 0 && value <= 100;
}

// Seconds into each file, just before the first strong crack or roll. Keep the original overlap for the echo.
const THUNDER_CRACK_ONSET = .425, THUNDER_ROLL_ONSET = .495;
/** Start of the untrimmed echo track relative to the original strike track. */
const THUNDER_ROLL_AFTER = 2.95;

/**
 * Play one lightning strike's thunder: the strike itself when it is near enough to hear, and its rolling echoes.
 * Each cut passes through a low-pass, a bass shelf, a level and a pan.
 * @param {BaseAudioContext} context Audio context.
 * @param {{strike: AudioBuffer, roll: AudioBuffer}} cuts The strike and the echoes that follow it.
 * @param {AudioNode} output Where the thunder goes.
 * @param {{strike: number, roll: number, cutoff: number, bass: number, bearing: number, share: number}} shaped
 * Levels of the two cuts, the frequency above which the air has taken the sound, the bass lift in decibels, the
 * direction from -1 at the left ear to 1 at the right, and how much of the strike is left from 0 to 1.
 * @param {number} elapsed Seconds since the flash if the audio device or buffers were still waking.
 * @returns {AudioBufferSourceNode[]} The sources started.
 */
export function playThunder(context, cuts, output, {strike, roll, cutoff, bass, bearing, share}, elapsed = 0)
{
	// Low sound seems to come from everywhere, so a far strike is placed less sharply than a near one.
	const pan = .85*bearing*(.35 + .65*share), sources = [];

	const now = context.currentTime;

	const voice = (buffer, delay, cue, level, top) => {
		const start = now + Math.max(0, delay - elapsed);
		const offset = cue + Math.max(0, elapsed - delay);

		if(level <= .002 || offset >= buffer.duration) return;

		const source = context.createBufferSource(), lowpass = context.createBiquadFilter();
		const shelf = context.createBiquadFilter(), gain = context.createGain(), stereo = context.createStereoPanner();
		const nodes = [source, lowpass, shelf, gain, stereo];

		source.buffer = buffer;
		lowpass.type = 'lowpass';
		lowpass.frequency.value = Math.min(top, .45*context.sampleRate);
		lowpass.Q.value = .5;
		shelf.type = 'lowshelf';
		shelf.frequency.value = 120;
		shelf.gain.value = bass;
		gain.gain.value = level;

		if(offset > 0)
		{
			gain.gain.setValueAtTime(0, start);
			gain.gain.linearRampToValueAtTime(level, start + .002);
		}

		stereo.pan.value = pan;
		source.connect(lowpass).connect(shelf).connect(gain).connect(stereo).connect(output);

		source.onended = () => { for(const node of nodes) node.disconnect(); };

		source.start(start, offset);
		sources.push(source);
	};

	voice(cuts.strike, 0, THUNDER_CRACK_ONSET, strike, cutoff);
	const echo = strike > .002 ? roll*share : 0;
	const rollCutoff = Math.min(1.5*cutoff, 9000);
	// As the crack fades with distance, more of the rumble becomes the sound of the flash itself.
	voice(cuts.roll, 0, THUNDER_ROLL_ONSET, roll - echo, rollCutoff);
	voice(cuts.roll, THUNDER_ROLL_AFTER - THUNDER_CRACK_ONSET, 0, echo, rollCutoff);

	return sources;
}

/** Join the end of the skid to its beginning over 80 ms. The loop wraps between consecutive original samples. */
export function joinSkid(context, buffer)
{
	const overlap = Math.min(Math.round(.08*buffer.sampleRate), Math.floor(buffer.length/2));
	const length = buffer.length - overlap;
	const loop = context.createBuffer(buffer.numberOfChannels, length, buffer.sampleRate);

	for(let c = 0; c < loop.numberOfChannels; c++)
	{
		const original = buffer.getChannelData(c), joined = loop.getChannelData(c);
		joined.set(original.subarray(0, length));

		for(let i = 0; i < overlap; i++)
		{
			const t = i/Math.max(1, overlap-1);
			const angle = t*t*(3-2*t)*Math.PI/2;
			joined[i] = original[length+i]*Math.cos(angle) + original[i]*Math.sin(angle);
		}
	}

	return loop;
}

/** One world-space arrival. Keep the near ear immediate and leave some signal in the delayed far ear. */
export function playBurstTap(context, buffer, output, at, rate, gain, cutoff, bearing, doppler = 1)
{
	const source = context.createBufferSource(), filter = context.createBiquadFilter();
	const level = context.createGain(), stereo = context.createStereoPanner();
	const ears = context.createChannelSplitter(2), pair = context.createChannelMerger(2);
	const left = context.createDelay(.003), right = context.createDelay(.003);
	const nodes = [source,filter,level,stereo,ears,left,right,pair];

	source.buffer = buffer;
	filter.Q.value = -3;

	source.connect(filter).connect(level).connect(stereo).connect(ears);
	ears.connect(left, 0).connect(pair, 0, 0);
	ears.connect(right, 1).connect(pair, 0, 1);
	pair.connect(output);

	let lastGain, lastCutoff, lastBearing, lastDoppler;

	function update(gain, cutoff, bearing, doppler)
	{
		const initial = lastGain === undefined, now = context.currentTime;

		const set = (param, value, smoothing) => {
			if(initial) param.value = value;
			else param.setTargetAtTime(value, now, smoothing);
		};

		if(gain !== lastGain) set(level.gain, gain, .018);

		if(cutoff !== lastCutoff) set(filter.frequency, Math.min(.45*context.sampleRate, cutoff), .018);

		if(doppler !== lastDoppler) set(source.playbackRate, rate*doppler, .045);

		if(bearing !== lastBearing)
		{
			const side = Math.max(-1, Math.min(1, bearing));
			set(stereo.pan, .86*side, .018);
			set(left.delayTime, .0024*Math.max(0, side), .018);
			set(right.delayTime, .0024*Math.max(0, -side), .018);
		}

		lastGain = gain;
		lastCutoff = cutoff;
		lastBearing = bearing;
		lastDoppler = doppler;
	}

	update(gain, cutoff, bearing, doppler);

	source.onended = () => { for(const node of nodes) node.disconnect(); };

	source.start(Math.max(at, context.currentTime));

	return {source, update};
}

export function activate({module, canvas, archive, signal})
{
	const doc = canvas.ownerDocument, page = doc.defaultView;
	const Context = page.AudioContext ?? page.webkitAudioContext;
	const resources = archive.store.scope(signal);

	let context, engineBuffer, engine, tireBuffer, tire, parkTimer, loading, buses;
	let closed = false, contextLost = false, pageHidden = false, parked = false;
	let tone = {cycle: 0}, tireLevel = 0, tireRate = 1;
	const mix = {...AUDIO_DEFAULTS};
	let effectsActive = false, burstBuffer, burstLoading;
	const bursts = new Map();
	// Queue flashes while the samples load. Keep the context awake through the last rolling echo.
	let thunderBuffers, thunderLoading, thunderUntil = 0, thunderTimer;
	const thunders = [];

	// No clock is read until the first thunder has been asked for.

	const thunderDue = () => thunderUntil > 0 && page.performance.now() < thunderUntil;

	/** Start every waiting thunder whose cuts are loaded. One that is more than two seconds late is dropped. */
	function flushThunder()
	{
		if(!thunderBuffers?.strike || !thunderBuffers.roll || context?.state !== 'running') return;

		const now = page.performance.now();

		for(const {flash, ...shaped} of thunders.splice(0))
		{
			const elapsed = (now - flash)/1000;

			if(elapsed <= 2) playThunder(context, thunderBuffers, buses.thunder, shaped, elapsed);
		}
	}

	function stopBurst(event)
	{
		for(const arrival of event.arrivals.values()) arrival.voice?.source.stop();
		event.arrivals.clear();
	}

	function clearBursts()
	{
		for(const event of bursts.values()) stopBurst(event);
		bursts.clear();
	}

	function flushBursts()
	{
		if(!burstBuffer || context?.state !== 'running') return;

		for(const event of bursts.values())
		{
			event.origin ??= context.currentTime;

			for(const [slot, arrival] of event.arrivals)
			{
				if(arrival.voice) continue;

				const at = event.origin + arrival.delay;

				if(at < context.currentTime - .35)
				{
					event.arrivals.delete(slot);
					continue;
				}

				const {gain, cutoff, bearing, doppler} = arrival;
				const {master} = buses;

				const tap = playBurstTap(context, burstBuffer, master, at, event.rate, gain, cutoff, bearing, doppler);

				arrival.voice = tap;
				tap.source.addEventListener('ended', () => event.arrivals.delete(slot), {once: true});
			}
		}
	}

	try
	{
		const saved = JSON.parse(page.localStorage?.getItem(AUDIO_PREFERENCE) ?? 'null') ?? {};

		for(const [name, value] of Object.entries(saved)) if(audioSetting(name, value)) mix[name] = value;
	}
	catch
	{
		/* Without storage the defaults play for this visit. */
	}

	const burstDelay = canvas.closest?.('.terrain-sandbox')?.querySelector('[data-burst-delay]');

	if(burstDelay)
	{
		burstDelay.checked = mix.burstDelay;
		burstDelay.addEventListener('change', () => module.terrainAudioSet('burstDelay', burstDelay.checked), {signal});
	}

	module.terrainMusic?.set('master', mix.master);

	/** Set each bus to its level. The engine and tires pass through the master. */
	function level()
	{
		if(!buses) return;

		const at = context.currentTime;

		for(const name of ['master', 'engine', 'tires', 'thunder'])
		buses[name].gain.setTargetAtTime(fader(mix[name]), at, .03);
	}

	async function loadSound(file, ready)
	{
		if(closed) return;

		const url = new URL('assets/car-audio/' + file, archive.applicationUrl).href;
		let bytes;

		try
		{
			bytes = await resources.read(url);
		}
		finally
		{
			resources.release(url);
		}

		if(closed) return;

		const buffer = await context.decodeAudioData(
			bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset+bytes.byteLength)
		);

		if(closed) return;

		ready(buffer);
		update();
	}

	/** Decode once when clouds arrive so the first flash can use the same audio path as later flashes. */
	function prepareThunder()
	{
		if(thunderLoading) return true;

		if(!Context || closed || pageHidden || doc.hidden || contextLost) return false;

		if(!context) unlock();

		thunderBuffers = {};

		// The archive belongs to PHP. Start both reads after the current render callback has returned.
		thunderLoading = Promise.resolve().then(() => Promise.all(
			[['strike', 'thunder-strike.wav'], ['roll', 'thunder-roll.wav']].map(
				([cut, file]) => loadSound(file, buffer => { thunderBuffers[cut] = buffer; })
			)
		)).catch(error => { if(!closed) console.error('Thunder could not load', error); });

		return true;
	}

	function stopTire()
	{
		if(!tire) return;

		const at = context.currentTime;
		tire.gain.gain.setTargetAtTime(0, at, .018);
		tire.source.stop(at + .09);
		tire = undefined;
	}

	function update()
	{
		if(closed || !Context) return;

		if((!tone.cycle && !effectsActive && !thunderDue()) || pageHidden || doc.hidden || contextLost)
		{
			clearBursts();
			engine?.stop();
			engine = undefined;
			stopTire();

			if(context?.state === 'running' && parkTimer === undefined)
			{
				parkTimer = page.setTimeout(() => {
					parkTimer = undefined;
					parked = true;
					void context.suspend().catch(() => {});
				}, 125
				);
			}

			return;
		}

		page.clearTimeout(parkTimer);
		parkTimer = undefined;

		if(!context || parked && context.state === 'suspended') unlock();

		if(context?.state !== 'running') return;

		if(thunderDue()) prepareThunder();

		flushThunder();

		if(effectsActive && !burstBuffer && !burstLoading)
		{
			burstLoading = Promise.resolve().then(
				() => loadSound('burst.wav', buffer => { burstBuffer = buffer; flushBursts(); })
			)
				.catch(error => { if(!closed) console.error('Burst audio could not load', error); });
		}

		if(!tone.cycle)
		{
			engine?.stop();
			engine = undefined;
			stopTire();

			return;
		}

		// Start archive reads after the PHP frame returns. Either sound can start as soon as it is ready.
		if(!loading)
		{
			loading = true;

			const sounds = [
				['flat-twelve.wav', buffer => { engineBuffer = buffer; }]
				, ['tires_squal_loop.wav', buffer => { tireBuffer = joinSkid(context, buffer); }]
			];

			for(const [file, ready] of sounds)
			Promise.resolve().then(() => loadSound(file, ready)).catch(error => {
				if(!closed) console.error('Car audio could not load ' + file, error);
			});
		}

		if(engine) engine.update(tone);
		else if(engineBuffer) engine = startEngine(context, engineBuffer, tone, buses.engine);

		if(!tireBuffer || tireLevel < .00025)
		{
			stopTire();

			return;
		}

		if(!tire)
		{
			const source = context.createBufferSource(), gain = context.createGain();
			source.buffer = tireBuffer;
			source.loop = true;
			source.playbackRate.value = tireRate;
			gain.gain.value = 0;
			source.connect(gain).connect(buses.tires);

			source.onended = () => { source.disconnect(); gain.disconnect(); };

			source.start();
			tire = {source, gain};
		}

		if(tire.level !== tireLevel)
		{
			tire.gain.gain.setTargetAtTime(tireLevel, context.currentTime, .045);
			tire.source.playbackRate.setTargetAtTime(tireRate, context.currentTime, .045);
			tire.level = tireLevel;
		}
	}

	function unlock()
	{
		if(!Context || closed || doc.hidden) return;

		if(!context)
		{
			context = new Context();
			context.addEventListener('statechange', update, {signal});
			// The engine, the tires and the thunder each have a level, and all pass through the master.
			buses = {};

			for(const name of ['master', 'engine', 'tires', 'thunder'])
			{
				buses[name] = context.createGain();
				buses[name].gain.value = fader(mix[name]);
				buses[name].connect(name === 'master' ? context.destination : buses.master);
			}
		}

		parked = false;

		if(context.state === 'suspended') void context.resume().catch(() => {});
	}

	function gesture(event)
	{
		if(tone.cycle || effectsActive || thunderDue() || event.code === 'KeyC' || event.code === 'KeyJ'
			|| thunderLoading && !parked && context?.state === 'suspended'
			|| event.target?.closest?.(
				'[data-action="car"],[data-action="jet"],[data-action="delivery"],[data-weather-strike]'
			)
		)
		unlock();
	}

	for(const type of ['keydown','pointerdown','touchend']) doc.addEventListener(type, gesture, {capture: true,signal});
	doc.addEventListener('visibilitychange', update, {signal});
	page.addEventListener('pagehide', () => { pageHidden = true; update(); }, {signal});
	page.addEventListener('pageshow', () => { pageHidden = false; update(); }, {signal});
	canvas.addEventListener('webglcontextlost', () => { contextLost = true; update(); }, {signal});
	canvas.addEventListener('webglcontextrestored', () => { contextLost = false; update(); }, {signal});

	module.terrainBurstMode = enabled => {
		clearBursts();
		effectsActive = enabled;
		update();
	};

	module.terrainBurstSound = (id, slot, fresh, delay, gain, cutoff, bearing, direct, doppler) => {
		if(!effectsActive || context?.state !== 'running' || closed || pageHidden || doc.hidden || contextLost)
		return false;

		let event = bursts.get(id);

		if(!fresh)
		{
			const arrival = event?.arrivals.get(slot);

			if(!arrival) return false;

			if(arrival.voice) arrival.voice.update(gain, cutoff, bearing, doppler);
			else Object.assign(arrival, {gain, cutoff, bearing, doppler});

			return true;
		}

		if(!mix.master) return false;

		if(!event)
		{
			if(bursts.size >= 8)
			{
				const oldest = bursts.keys().next().value;
				stopBurst(bursts.get(oldest));
				bursts.delete(oldest);
			}

			event = {origin: burstBuffer ? context.currentTime : null, rate: .94 + (id*17%13)*.01, arrivals: new Map()};
			bursts.set(id, event);
		}

		event.arrivals.set(slot, {delay: direct && !mix.burstDelay ? 0 : delay, gain, cutoff, bearing, doppler});
		flushBursts();

		return true;
	};

	module.terrainThunderPrepare = prepareThunder;

	/**
	 * The game calls this on the first lit frame of each bolt with distance-shaped levels, filtering and panning.
	 * It plays through its own level and the master, in any mode, once the visitor has touched the page.
	 */
	module.terrainThunderSound = (strike, roll, cutoff, bass, bearing, share) => {
		if(closed || pageHidden || doc.hidden || contextLost || !mix.master || !mix.thunder) return false;

		const flash = page.performance.now();

		if(thunders.length >= 12) thunders.shift();

		thunders.push({flash, strike, roll, cutoff, bass, bearing, share});
		// The echoes roll on for about fifteen seconds after they arrive.
		thunderUntil = flash + 16000;
		page.clearTimeout(thunderTimer);
		thunderTimer = page.setTimeout(update, thunderUntil - page.performance.now() + 60);
		update();

		return true;
	};

	module.terrainCarSound = (cycle, level, cutoff, bite, skid, rate) => {
		tone = {cycle, level, cutoff, bite};
		tireLevel = skid;
		tireRate = rate;
		update();
	};

	/**
	 * The pause menu reads levels through this. The soundtrack answers for the track list, the track and the music
	 * level through module.terrainMusic, {get(name), set(name, value)}.
	 */
	module.terrainAudioGet = name => {
		if(MUSIC_SETTINGS.includes(name))
		return module.terrainMusic?.get(name) ?? MUSIC_DEFAULTS[name];

		return mix[name];
	};

	/** The pause menu sets levels through this. The soundtrack also hears the master level. */
	module.terrainAudioSet = (name, value) => {
		if(MUSIC_SETTINGS.includes(name)) return Boolean(module.terrainMusic?.set(name, value));

		if(!audioSetting(name, value)) return false;

		mix[name] = value;

		if(name === 'burstDelay' && burstDelay) burstDelay.checked = value;

		try
		{
			page.localStorage?.setItem(AUDIO_PREFERENCE, JSON.stringify(mix));
		}
		catch
		{
			/* Storage can be unavailable; the levels then last for this visit. */
		}

		if(name === 'master') module.terrainMusic?.set('master', value);

		level();

		return true;
	};

	return () => {
		closed = true;
		page.clearTimeout(parkTimer);
		page.clearTimeout(thunderTimer);
		thunders.length = 0;

		delete module.terrainThunderPrepare;
		delete module.terrainThunderSound;
		delete module.terrainBurstMode;
		delete module.terrainBurstSound;
		clearBursts();
		delete module.terrainCarSound;
		delete module.terrainAudioGet;
		delete module.terrainAudioSet;

		engine?.stop();
		stopTire();
		resources.close();

		if(context) void context.close().catch(() => {});
	};
}
