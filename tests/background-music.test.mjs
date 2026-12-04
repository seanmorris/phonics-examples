import assert from 'node:assert/strict';
import test from 'node:test';
import {BackgroundMusic} from '../packages/phonics-bgm/browser/BackgroundMusic.mjs';

const tracks = ['a','b','c'].map(id => ({id,src: id + '.mp3'}));

const tick = () => new Promise(resolve => setImmediate(resolve));

test('a broken playlist stops requesting songs and can still play a standalone cue', async() => {
	const errors = new Map(tracks.map(track => [track.id, Error('unavailable')]));
	const {music,voices,storage} = player(new Map(), errors);
	music.hold('gesture', false);
	await tick();
	assert.equal(voices.length, tracks.length);
	assert.equal(music.depth, 0);
	music.push({src: 'finish.wav', credit: false});
	await tick();
	assert.equal(music.depth, 1);
	voices.at(-1).media.onended();
	assert.equal(music.depth, 0);
	assert.equal(storage.size, 0);
	music.close();
});

function player(storage = new Map(), errors = new Map())
{
	let now = 0, sequence = 0;
	const timers = new Map(), voices = [], credits = [];
	const clock = {
		performance: {now: () => now}
		, setTimeout(fn, ms) { const id = ++sequence; timers.set(id, {fn,at: now+ms}); return id; }
		, clearTimeout(id) { timers.delete(id); }
	};

	async function advance(ms)
	{
		const end = now+ms;

		for(; ;)
		{
			const first = [...timers].sort((a, b) => a[1].at-b[1].at)[0];

			if(!first || first[1].at > end) break;

			now = first[1].at;
			timers.delete(first[0]);
			first[1].fn();
			await tick();
		}

		now = end;
		await tick();
	}

	const music = new BackgroundMusic({
		storage
		, clock
		, announce: t => credits.push(t.id)

		, voice(track) {
			let elapsed = 0, playingSince = null;
			const media = {
				duration: track.duration ?? 180
				, load() { this.loads = (this.loads ?? 0)+1; }
				, get paused() { return playingSince === null; }
				, get currentTime() { return elapsed + (this.paused ? 0 : (now-playingSince)/1000); }

				, play() {
					if(errors.has(track.id)) return Promise.reject(errors.get(track.id));

					if(this.paused) playingSince = now;

					return Promise.resolve();
				}

				, pause() { elapsed = this.currentTime; playingSince = null; }
			};

			const voice = {
				media
				, id: track.id
				, ramps: []

				, gain(to, sec) { this.ramps.push([to,sec]); }

				, close() { this.closed = true; }
			};

			voices.push(voice);

			return voice;
		}
	});

	music.playlist(tracks, 'rotation');

	return {music,advance,voices,credits,storage,timers};
}

test('rotation remembers the next song only once playback succeeds and wraps at the end', async() => {
	const storage = new Map(), errors = new Map([['a',{name: 'NotAllowedError'}]]);
	const {music,voices,credits} = player(storage, errors);
	assert.equal(voices.length, 0);
	music.hold('gesture', false);
	await tick();
	assert.equal(storage.has('rotation'), false);
	errors.clear();
	music.hold('gesture', false);
	await tick();
	assert.equal(storage.get('rotation'), 'b');
	voices[0].media.onended();
	await tick();
	assert.deepEqual(credits, ['a','b']);
	music.close();
	const second = player(storage);
	second.music.hold('gesture', false);
	await tick();
	assert.deepEqual(second.credits, ['c']);
	assert.equal(storage.get('rotation'), 'a');
});

test('the buffered successor overlaps the last four seconds and advances the rotation once', async() => {
	const {music,advance,voices,credits,storage,timers} = player();
	music.hold('gesture', false);
	await tick();
	await advance(159_000);
	assert.deepEqual(voices.map(v => v.id), ['a']);
	await advance(1000);
	assert.deepEqual(voices.map(v => v.id), ['a','b']);
	assert.equal(voices[1].media.loads, 1);
	assert.ok(voices[1].media.paused);
	assert.deepEqual(credits, ['a']);
	assert.equal(storage.get('rotation'), 'b');
	await advance(15_999);
	assert.ok(voices[1].media.paused);
	await advance(1);
	assert.deepEqual(credits, ['a','b']);
	assert.equal(voices.length, 2);
	const [outgoing,incoming] = voices;
	assert.ok(!outgoing.media.paused && !incoming.media.paused);
	assert.deepEqual(outgoing.ramps.at(-1), [0,4]);
	assert.deepEqual(incoming.ramps.at(-1), [1,4]);
	assert.equal(storage.get('rotation'), 'c');
	await advance(3999);
	assert.equal(incoming.media.currentTime, 3.999);
	assert.ok(!outgoing.media.paused);
	outgoing.media.onended();
	await advance(1);
	assert.ok(outgoing.closed && outgoing.media.paused);
	assert.equal(incoming.media.currentTime, 4);
	assert.equal(music.current.id, 'b');
	music.close();
	assert.equal(timers.size, 0);
});

test('a slow successor keeps the outgoing song at full gain until playback starts', async() => {
	const {music,advance,voices,credits} = player();
	music.hold('gesture', false);
	await tick();
	await advance(160_000);
	const [outgoing,incoming] = voices;
	let ready;
	const play = incoming.media.play.bind(incoming.media);
	incoming.media.play = () => new Promise(resolve => { ready = () => resolve(play()); });
	await advance(18_000);
	assert.equal(typeof ready, 'function');
	assert.deepEqual(credits, ['a']);
	assert.deepEqual(outgoing.ramps.at(-1), [1,.65]);
	ready();
	await tick();
	assert.deepEqual(outgoing.ramps.at(-1), [0,2]);
	assert.deepEqual(incoming.ramps.at(-1), [1,2]);
	await advance(2000);
	assert.ok(outgoing.closed);
	assert.deepEqual(credits, ['a','b']);
	music.close();
});

test('a short playlist song fits between two overlaps while the previous song plays to its end', async() => {
	const {music,advance,voices} = player();
	music.playlist([tracks[0], {...tracks[1], duration: 2}, tracks[2]], 'rotation');
	music.hold('gesture', false);
	await tick();
	await advance(178_999);
	assert.ok(voices[1].media.paused);
	await advance(1);
	assert.deepEqual(voices[0].ramps.at(-1), [0,1]);
	assert.deepEqual(voices[1].ramps.at(-1), [1,1]);
	await advance(1000);
	assert.ok(voices[0].closed);
	assert.deepEqual(voices[1].ramps.at(-1), [0,1]);
	assert.deepEqual(voices[2].ramps.at(-1), [1,1]);
	await advance(1000);
	assert.equal(voices[1].media.currentTime, 2);
	assert.ok(voices[1].closed);
	music.close();
});

test('next, previous and direct selection each crossfade for four seconds', async() => {
	const {music,advance,voices,credits} = player();
	music.hold('gesture', false);
	await tick();
	for(const change of [() => music.next(), () => music.previous(), () => music.select('c'), () => music.next()])
	{
		const outgoing = voices.at(-1);
		change();
		await tick();
		assert.deepEqual(outgoing.ramps.at(-1), [0,4]);
		assert.deepEqual(voices.at(-1).ramps.at(-1), [1,4]);
		await advance(4000);
		assert.ok(outgoing.closed);
	}
	assert.deepEqual(credits, ['a','b','a','c','a']);
	music.close();
});

test('a finish jingle ducks both overlapping songs, then resumes the incoming song at its playhead', async() => {
	const {music,advance,voices,credits,storage} = player();
	music.hold('gesture', false);
	await tick();
	await advance(177_000);
	music.push({id: 'finish', src: 'finish.wav', duration: 3, credit: false});
	await tick();
	const [outgoing,incoming,jingle] = voices;
	assert.deepEqual(outgoing.ramps.at(-1), [0,.65]);
	assert.deepEqual(incoming.ramps.at(-1), [0,.65]);
	assert.deepEqual(jingle.ramps.at(-1), [1,.65]);
	await advance(650);
	assert.ok(outgoing.closed && incoming.media.paused);
	const parked = incoming.media.currentTime;
	assert.equal(parked, 1.65);
	await advance(1700);
	assert.equal(incoming.media.currentTime, parked);
	assert.ok(!incoming.media.paused && !jingle.media.paused);
	const returnFade = jingle.ramps.at(-1)[1];
	assert.ok(Math.abs(returnFade - .65) < 1e-9);
	assert.deepEqual(incoming.ramps.at(-1), [1,returnFade]);
	assert.deepEqual(jingle.ramps.at(-1), [0,returnFade]);
	await advance(650);
	assert.ok(jingle.closed);
	assert.equal(music.current.id, 'b');
	assert.deepEqual(credits, ['a','b']);
	assert.equal(storage.get('rotation'), 'c');
	music.close();
});

test('previous wraps, discards the wrong preload and keeps the saved rotation moving forward', async() => {
	const {music, advance, voices, credits, storage} = player();
	music.hold('gesture', false);
	await tick();
	await advance(160_000);
	const queued = voices[1];

	music.previous();
	await tick();
	assert.ok(queued.closed);
	assert.deepEqual(credits, ['a','c']);
	assert.equal(storage.get('rotation'), 'a');
	music.previous();
	await tick();
	assert.equal(music.current.id, 'b');

	voices.at(-1).media.onended();
	await tick();
	assert.equal(music.current.id, 'c');
	music.close();
});

test('selecting a song by ID preserves the jingle and opens only the selected stream', async() => {
	const {music, voices, storage} = player();
	music.hold('gesture', false);
	await tick();
	music.push({id: 'finish', src: 'finish.wav'});
	await tick();

	assert.equal(music.select('c'), tracks[2]);
	assert.equal(music.select('missing'), null);
	assert.equal(music.current.id, 'finish');
	assert.deepEqual(voices.map(v => v.id), ['a', 'finish']);
	assert.equal(storage.get('rotation'), 'b');

	music.pop();
	await tick();
	assert.equal(music.select('c'), tracks[2]);
	assert.deepEqual(voices.map(v => v.id), ['a', 'finish', 'c']);
	assert.equal(storage.get('rotation'), 'a');
	music.close();
});

test('a previous selection stays parked during a manual pause or jingle, and skips broken tracks backward', async() => {
	const {music, voices, credits} = player(new Map(), new Map([['c', Error('unavailable')]]));
	music.hold('gesture', false);
	await tick();
	music.hold('listener', true);
	music.previous();
	music.hold('game', true);
	music.hold('game', false);
	assert.equal(voices.length, 1);
	assert.ok(voices[0].media.paused);
	music.hold('listener', false);
	await tick();
	assert.deepEqual(credits, ['a','b']);

	music.push({id: 'finish', src: 'finish.wav', credit: false});
	await tick();
	music.previous();
	assert.equal(music.current.id, 'finish');
	assert.deepEqual(credits, ['a','b']);
	music.pop();
	await tick();
	assert.deepEqual(credits, ['a','b','a']);
	music.close();
});

test('interruption and pause cancel incomplete speculative downloads and retry only when needed', async() => {
	const {music,advance,voices} = player();
	music.hold('gesture', false);
	await tick();
	await advance(160_000);
	const first = voices[1];
	music.push({id: 'cue',src:'cue.wav',credit:false});
	assert.ok(first.closed);
	await tick();
	await advance(4000);
	assert.deepEqual(voices.map(v => v.id), ['a','b','cue']);
	music.pop();
	await tick();
	const second = voices.at(-1);
	assert.equal(second.id, 'b');
	assert.ok(second.media.paused);
	music.hold('hidden', true);
	assert.ok(second.closed);
	await advance(60_000);
	assert.equal(voices.length, 4);
	music.hold('hidden', false);
	await tick();
	const third = voices.at(-1);
	third.media.buffered = {length:1,start:() => 0,end:() => third.media.duration};
	music.hold('game', true);
	assert.ok(!third.closed);
	music.hold('game', false);
	music.next();
	await tick();
	assert.equal(voices.length, 5);
	assert.ok(!third.media.paused);
	music.close();
});

test('a sequential stream with unknown browser duration schedules from the catalog and yields to buffering', async() => {
	const {music,advance,voices} = player();
	music.playlist(tracks.map(track => ({...track,duration:120})), 'rotation');
	music.hold('gesture', false);
	await tick();
	const media = voices[0].media;
	media.duration = Infinity;
	media.ondurationchange();
	await advance(100_000);
	assert.equal(voices.length, 2);
	media.onwaiting();
	assert.ok(voices[1].closed);
	await advance(1000);
	assert.equal(voices.length, 2);
	media.onplaying();
	assert.equal(voices.length, 3);
	voices[2].media.onerror();
	media.onplaying();
	assert.equal(voices.length, 3);
	media.onended();
	await tick();
	assert.equal(music.current.id, 'b');
	assert.ok(!voices.at(-1).media.paused);
	music.close();
});

test('nested jingles crossfade, freeze covered playheads and start the return before their last sample', async() => {
	const {music,advance,voices,credits,storage,timers} = player();
	music.hold('gesture', false);
	await tick();
	await advance(1500);
	music.push({id: 'middle',src: 'middle.wav',duration: 10,credit: false});
	await tick();
	const [base,middle] = voices;
	assert.deepEqual(base.ramps.at(-1), [0,.65]);
	assert.deepEqual(middle.ramps.at(-1), [1,.65]);
	await advance(700);
	const position = base.media.currentTime;
	assert.ok(base.media.paused);
	music.push({id: 'top',src: 'top.wav',duration: 3,credit: false});
	await tick();
	await advance(2200);
	assert.ok(middle.media.paused);
	assert.equal(base.media.currentTime, position);
	await advance(180);
	assert.equal(music.current.id, 'middle');
	assert.ok(!middle.media.paused && !voices[2].media.paused);
	await advance(650);
	assert.ok(voices[2].closed);
	music.pop();
	await tick();
	assert.equal(base.media.currentTime, position);
	assert.ok(!base.media.paused && !middle.media.paused);
	await advance(700);
	assert.ok(middle.closed);
	assert.deepEqual(credits, ['a']);
	assert.equal(storage.get('rotation'), 'b');
	music.close();
	assert.equal(timers.size, 0);
	assert.ok(voices.every(v => v.closed));
});

test('visibility and game pause are independent, failed songs are skipped, and a covered song can end', async() => {
	const {music,advance,voices,credits,storage} = player(new Map(), new Map([['a',Error('decode')]]));
	music.hold('gesture', false);
	await tick();
	assert.equal(music.current.id, 'b');
	music.push({id: 'cue',src: 'cue.wav',credit: false});
	await tick();
	voices.find(v => v.id === 'b').media.onended();
	music.hold('hidden', true);
	music.hold('game', true);
	music.hold('hidden', false);
	await advance(1500);
	assert.ok(voices.every(v => v.media.paused));
	music.hold('game', false);
	await tick();
	music.pop();
	await tick();
	assert.deepEqual(credits, ['b','c']);
	assert.equal(storage.get('rotation'), 'a');
	music.close();
});
