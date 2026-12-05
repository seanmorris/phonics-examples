import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import {activate, joinSkid, playBurstTap, playThunder} from '../games/terrain-sandbox/browser/car-audio.mjs';

function buffer(channels, length, sampleRate)
{
	const data = Array.from({length: channels}, () => new Float32Array(length));

	return {numberOfChannels: channels, length, sampleRate, getChannelData: channel => data[channel]};
}

test('each collector receives its own six firings per cycle and the loop wraps continuously', () => {
	const file = readFileSync(new URL('../games/terrain-sandbox/assets/car-audio/flat-twelve.wav', import.meta.url));
	const start = file.indexOf('data') + 8;
	const frames = file.readUInt32LE(start-4)/4;
	assert.equal(file.readUInt16LE(22), 2);
	assert.equal(frames, 64*512);

	const pressure = (frame, channel) => file.readInt16LE(start + ((frame+frames)%frames)*4 + 2*channel)/32768;

	const strengths = Array.from({length: 12}, () => []);

	for(let cylinder = 0; cylinder < 12; cylinder++)
	for(let cycle = 0; cycle < 64; cycle++)
	{
		// Firings sit mid-slot. Unequal primaries move each by up to two samples either side.
		const at = Math.round((cycle + (cylinder+.5)/12)*512) - 3;
		const bank = cylinder%2;

		const surge = channel => Math.max(...Array.from({length: 12}, (_, i) => pressure(at+i, channel)));
		const peak = surge(bank);
		assert.ok(peak > 4*surge(1-bank), `cylinder ${cylinder}, cycle ${cycle}`);
		strengths[cylinder].push(peak);
	}

	const mean = values => values.reduce((sum, value) => sum+value, 0)/values.length;

	for(const cylinder of strengths)
	{
		// Combustion varies a few percent from cycle to cycle.
		const spread = (Math.max(...cylinder)-Math.min(...cylinder))/mean(cylinder);
		assert.ok(spread > .04 && spread < .25, String(spread));
	}

	/** Mean firing strength on one bank. */
	const bank = side => mean(strengths.filter((_, cylinder) => cylinder%2 === side).flat());

	// The banks balance, so their interleaved firings sum to the twelve-cylinder note, not one bank's.
	assert.ok(Math.abs(bank(0)/bank(1)-1) < .03);

	for(let channel = 0; channel < 2; channel++) assert.ok(Math.abs(pressure(0, channel)-pressure(-1, channel)) < .05);
});

test('the real skid recording wraps across adjacent samples and retains its level through the overlap', () => {
	const wav = readFileSync(
		new URL('../games/terrain-sandbox/assets/car-audio/tires_squal_loop.wav', import.meta.url)
	);

	const rate = wav.readUInt32LE(24), data = wav.indexOf('data') + 8;
	assert.equal(wav.readUInt16LE(34), 24);
	const original = buffer(1, wav.readUInt32LE(data-4)/3, rate);
	const samples = original.getChannelData(0);

	for(let i = 0; i < samples.length; i++) samples[i] = wav.readIntLE(data+i*3, 3)/8388608;

	const joined = joinSkid({createBuffer: buffer}, original).getChannelData(0);
	const overlap = Math.round(.08*rate);
	assert.equal(joined.length, samples.length-overlap);
	assert.equal(joined.at(-1), samples[joined.length-1]);
	assert.equal(joined[0], samples[joined.length]);
	assert.equal(joined[overlap-1], samples[overlap-1]);
	assert.deepEqual(joined.subarray(overlap), samples.subarray(overlap, joined.length));

	const rms = values => Math.sqrt(values.reduce((sum, value) => sum+value*value, 0)/values.length);
	const neighboringLevel = Math.hypot(rms(joined.subarray(overlap, 2*overlap)), rms(joined.subarray(-overlap)))
		/Math.SQRT2;

	const relativeLevel = rms(joined.subarray(0, overlap))/neighboringLevel;
	assert.ok(relativeLevel > .85 && relativeLevel < 1.15, String(relativeLevel));
});

test('a browser awaiting an audio gesture receives one resume request across driving frames', () => {
	let attempts = 0;

	/** A gain node that accepts levels and connections without producing sound. */
	const silentGain = () => ({gain: {value: 1, setTargetAtTime: () => {}}, connect: () => {}});

	class LockedContext extends EventTarget
	{
		state = 'suspended';

		destination = {};

		createGain() { return silentGain(); }

		async resume() { attempts++; }

		async close() {}
	}

	const page = Object.assign(new EventTarget(), {AudioContext: LockedContext, clearTimeout});
	const doc = Object.assign(new EventTarget(), {defaultView: page});
	const canvas = Object.assign(new EventTarget(), {ownerDocument: doc});
	const controller = new AbortController(), module = {};
	const archive = {
		store: {
			scope: () => ({

				close() {}
			})
		}
	};

	const stop = activate({module, canvas, archive, signal: controller.signal});

	for(let i = 0; i<90; i++) module.terrainCarSound(8+i, .1, 700, .01, 0, 1);
	assert.equal(attempts, 1);
	doc.dispatchEvent(new Event('keydown'));
	assert.equal(attempts, 2);
	stop();
	controller.abort();
});

test('the saved master reaches the soundtrack at startup and when the listener adjusts it', () => {
	const saved = new Map([['terrain-sandbox.audio', '{"master":65,"engine":75}']]);

	const page = Object.assign(new EventTarget(), {
		clearTimeout
		, localStorage: {
			getItem: key => saved.get(key)
			, setItem: (key, value) => saved.set(key, value)
		}
	});

	const canvas = Object.assign(
		new EventTarget()
		, {ownerDocument: Object.assign(new EventTarget(), {defaultView: page})}
	);

	const writes = [];
	const module = {terrainMusic: {set: (name, value) => { writes.push([name, value]); return true; }}};
	const controller = new AbortController();
	const archive = {
		store: {
			scope: () => ({

				close() {}
			})
		}
	};

	const stop = activate({module, canvas, archive, signal: controller.signal});
	assert.deepEqual(writes, [['master', 65]]);
	assert.equal(module.terrainAudioGet('engine'), 75);
	assert.equal(module.terrainAudioGet('burstDelay'), false);
	assert.equal(module.terrainAudioSet('burstDelay', 1), false);
	assert.equal(module.terrainAudioSet('burstDelay', true), true);

	assert.equal(module.terrainAudioSet('master', 40), true);
	assert.equal(module.terrainAudioSet('master', -1), false);
	assert.equal(module.terrainAudioSet('engine', 55), true);
	assert.deepEqual(writes, [['master', 65], ['master', 40]]);
	const settings = JSON.parse(saved.get('terrain-sandbox.audio'));
	assert.deepEqual(settings, {master: 40, engine: 55, tires: 100, thunder: 100, burstDelay: true});

	stop();
	controller.abort();
});

test('a moving burst updates the same source and delays the ear opposite its bearing', () => {
	const nodes = [];

	const param = () => ({

		setTargetAtTime(value) { this.value = value; }
	});

	const node = fields => {
		const result = {
			...fields
			, links: []

			, connect(next, from = 0, to = 0) {
				this.links.push([next, from, to]);

				return next;
			}

			, disconnect() { this.links.length = 0; }
		};

		nodes.push(result);

		return result;
	};

	const context = {
		currentTime: 1
		, sampleRate: 48000
		, createBufferSource: () => node({
			playbackRate: param()

			, start(at) { this.at = at; }
		})
		, createGain: () => node({gain: param()})
		, createBiquadFilter: () => node({frequency: param(), Q: param()})
		, createStereoPanner: () => node({pan: param()})
		, createChannelSplitter: () => node({})
		, createChannelMerger: () => node({})
		, createDelay: () => node({delayTime: param()})
	};

	const master = {}, buffer = {};
	const voice = playBurstTap(context, buffer, master, 2.4, .98, .16, 920, 1);
	const [source,filter,level,pan,split,merge,left,right] = nodes;
	assert.equal(source, voice.source);
	assert.equal(source.buffer, buffer);
	assert.equal(source.at, 2.4);
	assert.equal(left.delayTime.value, .0024);
	assert.equal(right.delayTime.value, 0);
	assert.deepEqual(split.links, [[left,0,0],[right,1,0]]);
	assert.deepEqual([left.links[0],right.links[0],merge.links[0]], [[merge,0,0],[merge,0,1],[master,0,0]]);

	voice.update(.08, 600, -1, .85);
	assert.equal(source.playbackRate.value, .98*.85);
	assert.equal(filter.frequency.value, 600);
	assert.equal(level.gain.value, .08);
	assert.equal(pan.pan.value, -.86);
	assert.equal(left.delayTime.value, 0);
	assert.equal(right.delayTime.value, .0024);

	voice.update(.90, 10000, -1, 1.2);
	assert.equal(right.delayTime.value, .0024);
	voice.update(.90, 10000, 0, 1);
	assert.equal(left.delayTime.value, 0);
	assert.equal(right.delayTime.value, 0);

	source.onended();
	assert.ok(nodes.every(node => node.links.length === 0));
});

test('thunder starts at the current audio time for near cracks and distant rumbles', () => {
	const nodes = [];

	const param = () => ({
		value: 0

		, setValueAtTime(value) { this.value = value; }

		, linearRampToValueAtTime(value) { this.value = value; }
	});

	const node = fields => {
		const result = {
			...fields
			, links: []

			, connect(next) {
				this.links.push(next);

				return next;
			}

			, disconnect() { this.links.length = 0; }
		};

		nodes.push(result);

		return result;
	};

	const context = {
		currentTime: 10
		, sampleRate: 48000
		, createBufferSource: () => node({

			start(at, offset) { this.at = at; this.offset = offset; }
		})
		, createGain: () => node({gain: param()})
		, createBiquadFilter: () => node({frequency: param(), Q: param(), gain: param()})
		, createStereoPanner: () => node({pan: param()})
	};

	const output = {}, cuts = {strike: {duration: 3.45}, roll: {duration: 11.9}};

	const near = playThunder(
		context
		, cuts
		, output
		, {strike: .8, roll: .8, cutoff: 13000, bass: 4, bearing: 1, share: 1}
	);

	assert.deepEqual(near.map(source => source.buffer), [cuts.strike, cuts.roll]);
	assert.equal(near[0].at, context.currentTime);
	assert.ok(Math.abs(near[1].at - near[0].at - (2.95 - near[0].offset)) < 1/context.sampleRate);

	const [, lowpass, shelf, level, pan, , rollLowpass] = nodes;
	assert.deepEqual([lowpass.type, lowpass.frequency.value], ['lowpass', 13000]);
	assert.deepEqual([shelf.type, shelf.frequency.value, shelf.gain.value], ['lowshelf', 120, 4]);
	assert.equal(level.gain.value, .8);
	assert.equal(pan.pan.value, .85);
	assert.equal(pan.links[0], output);
	// The echoes keep a little more of their top end than the strike, up to 9 kHz.
	assert.equal(rollLowpass.frequency.value, 9000);

	nodes.length = 0;

	context.currentTime = 30;

	const far = playThunder(context, cuts, output, {strike: 0, roll: .11, cutoff: 250, bass: 4, bearing: -1, share: 0});

	assert.deepEqual(far.map(source => [source.buffer, source.at]), [[cuts.roll, 30]]);
	assert.equal(nodes[1].frequency.value, 375);
	// A distant rumble is placed only loosely.
	assert.ok(Math.abs(nodes[4].pan.value + .2975) < 1e-9);

	// Check audible samples, not only Web Audio start times. Both recordings have quiet lead-ins.
	for(const [source, name] of [[near[0], 'strike'], [far[0], 'roll']])
	{
		const wav = readFileSync(
			new URL('../games/terrain-sandbox/assets/car-audio/thunder-' + name + '.wav', import.meta.url)
		);

		const rate = wav.readUInt32LE(24), samples = Math.round(.025*rate);
		const start = wav.indexOf('data') + 8 + 2*Math.round(source.offset*rate);
		let energy = 0;

		for(let i = 0; i < samples; i++) energy += (wav.readInt16LE(start+2*i)/32768)**2;
		assert.ok(energy/samples > .01, name + ' has a clear attack in its first 25 ms');
	}

	assert.equal(near[1].offset, 0);

	far[0].onended();
	assert.ok(nodes.every(each => each.links.length === 0));

	const mixed = playThunder(
		context
		, cuts
		, output
		, {strike: .02, roll: .42, cutoff: 1300, bass: 4, bearing: 0, share: .1}
	);

	assert.equal(mixed[1].buffer, cuts.roll);
	assert.equal(mixed[1].at, context.currentTime);
	assert.equal(mixed[1].offset, far[0].offset);

	const delayed = playThunder(
		context
		, cuts
		, output
		, {strike: .8, roll: .8, cutoff: 13000, bass: 4, bearing: 0, share: 1}
		, .35
	);

	assert.equal(delayed[0].at, context.currentTime);
	assert.equal(delayed[0].offset, near[0].offset + .35);
	assert.ok(Math.abs((delayed[1].at-context.currentTime) - (near[1].at-near[0].at-.35)) < 1e-9);
});
