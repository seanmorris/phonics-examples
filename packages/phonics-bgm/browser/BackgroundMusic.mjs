const SONG_CROSSFADE = 4;

// A streaming response may have no browser duration yet. The catalog describes the served audio.
function mediaDuration(track, media)
{
	const duration = media?.duration;

	if(Number.isFinite(duration) && duration > 0) return duration;

	const catalog = track.duration;

	return Number.isFinite(catalog) && catalog > 0 ? catalog : Infinity;
}

function secondsLeft(entry)
{
	const media = entry.voice.media;

	return Math.max(0, mediaDuration(entry.track, media) - media.currentTime) / (media.playbackRate || 1);
}

// On a short song, leave room for both its entrance and its exit.
function songOverlap(track, media)
{
	return Math.min(SONG_CROSSFADE, mediaDuration(track, media)/(2*(media?.playbackRate || 1)));
}

/** A playlist at the bottom of a last-in, first-out stack. Media clocks retain the position of each paused cue. */
export class BackgroundMusic
{

	constructor({voice, storage, announce = () => {}, clock = globalThis, fade = .65, lookAhead = 20})
	{
		Object.assign(this, {voice,storage,announce,clock,fade,lookAhead});
		this.tracks = [];
		this.stack = [];
		this.live = new Set();
		this.failed = new Set();
		this.holds = new Set(['gesture']);
		this.revision = 0;
	}

	playlist(tracks, key)
	{
		const ids = new Set();

		for(const track of tracks)
		{
			if(!track.id || !track.src || ids.has(track.id))
			throw new TypeError('Music tracks need a unique id and a source');

			ids.add(track.id);
		}

		this.releaseQueued();
		this.tracks = [...tracks];
		this.key = key;
		const saved = this.storage?.get(key);
		this.index = Math.max(0, tracks.findIndex(track => track.id === saved));
		this.failed.clear();
		this.base = tracks.length ? this.song(this.index) : null;
		this.stack = this.base ? [this.base] : [];
		this.sync();
	}

	song(index, step = 1) { return {track: this.tracks[index], playlist: true, step, started: false}; }

	get current() { return this.stack.at(-1)?.track ?? null; }

	get depth() { return this.stack.length; }

	push(track, loop = false)
	{
		if(this.closed || !track?.src) return;

		this.releaseQueued(true);
		this.stack.push({track, loop, started: false});
		this.sync();
	}

	pop(seconds = this.fade)
	{
		if(!this.stack.length || this.stack.at(-1) === this.base) return;

		this.stack.pop();
		this.sync(seconds);
	}

	next() { return this.advance(1, true); }

	previous() { return this.advance(-1, true); }

	select(id)
	{
		const index = this.tracks.findIndex(track => track.id === id);

		if(index < 0) return null;

		if(this.base?.track === this.tracks[index]) return this.base.track;

		this.failed.clear();

		return this.setBase(index);
	}

	advance(step = 1, retry = false)
	{
		if(!this.tracks.length) return null;

		if(retry) this.failed.clear();

		if(this.failed.size === this.tracks.length) return this.setBase(-1);

		let index = this.index;

		do
		{
			index = (index+step+this.tracks.length)%this.tracks.length;
		}
		while(this.failed.has(this.tracks[index].id));

		return this.setBase(index, step);
	}

	setBase(index, step = 1)
	{
		if(this.base) this.stack.shift();

		this.base = null;

		if(index >= 0)
		{
			this.index = index;
			this.base = this.song(index, step);
			this.stack.unshift(this.base);
		}

		if(this.queued && this.queued.track !== this.base?.track) this.releaseQueued();
		this.sync();

		return this.base?.track ?? null;
	}

	hold(reason, held)
	{
		// An unchanged input can retry a play() that the browser previously denied.
		if(this.holds.has(reason) === held && (held || this.wanted || this.holds.size || !this.stack.length)) return;

		if(held) this.holds.add(reason);
		else this.holds.delete(reason);

		this.sync();
	}

	clearTimer(entry, name)
	{
		this.clock.clearTimeout(entry[name]);
		entry[name] = undefined;
	}

	// Only the successor of the audible song can occupy this slot. Playback takes over the same element.
	prepareNext(owner)
	{
		owner.triedPreload = true;
		const track = this.tracks[(this.index+1)%this.tracks.length];
		try
		{
			const voice = this.voice(track, false);
			this.queued = {track, owner, voice};
			voice.media.onerror = () => {
				if(this.queued?.voice === voice) this.releaseQueued();
			};
			voice.media.preload = 'auto';
			voice.media.load();
		}
		catch { this.releaseQueued(); } // Playback can retry this song on demand.
	}

	releaseQueued(keepComplete = false)
	{
		if(!this.queued) return;
		const {voice, owner} = this.queued;
		const {buffered, duration} = voice.media;
		if(keepComplete && buffered?.length === 1 && buffered.start(0) <= .05 && buffered.end(0) >= duration-.05) return;
		this.queued = null;
		voice.close();
		// Interruptions free the connection for the jingle. Reconsider the successor when its song resumes.
		if(keepComplete) owner.triedPreload = false;
	}

	park(entry)
	{
		this.clearTimer(entry, 'retire');
		this.clearTimer(entry, 'tail');
		entry.voice.gain(0, 0);
		entry.voice.media.pause();

		if(!this.stack.includes(entry))
		{
			entry.voice.close();
			this.live.delete(entry);
			entry.voice = null;
		}
	}

	open(entry)
	{
		if(entry.voice) return;

		if(entry === this.base && this.queued?.track === entry.track)
		{
			entry.voice = this.queued.voice;
			this.queued = null;
		}
		else entry.voice = this.voice(entry.track, entry.loop);
		this.live.add(entry);
		const audio = entry.voice.media;

		audio.onended = () => {
			const position = this.stack.indexOf(entry);

			if(position === -1) return;

			if(entry === this.base) this.advance();
			else
			{
				this.stack.splice(position, 1);
				this.sync();
			}
		};

		audio.onerror = () => this.failure(entry);
		audio.onplaying = audio.onseeked = audio.onratechange = audio.ondurationchange = () => this.tail(entry);

		audio.onseeking = () => this.clearTimer(entry, 'tail');
		audio.onwaiting = () => {
			this.clearTimer(entry, 'tail');
			if(this.focus === entry && entry === this.base) this.releaseQueued(true);
		};
	}

	failure(entry)
	{
		if(this.stack.at(-1) !== entry || this.closed) return;

		if(entry === this.base)
		{
			this.failed.add(entry.track.id);
			this.advance(entry.step);
		}
		else this.pop();
	}

	// Wake at the preload point, then again at the start of the overlap. Seeks and stalls rearm this timer.
	tail(entry)
	{
		this.clearTimer(entry, 'tail');

		if(this.focus !== entry || this.wanted !== entry || entry.loop) return;

		const media = entry.voice.media;
		const duration = mediaDuration(entry.track, media);
		if(media.paused || media.seeking || !Number.isFinite(duration)) return;

		const rate = media.playbackRate ?? 1;
		if(rate <= 0) return;
		const left = secondsLeft(entry);
		const song = entry === this.base;
		if(song && this.tracks.length < 2) return;
		if(!song && this.stack.length < 2) return;
		let overlap = Math.min(this.fade, duration/(3*rate));
		if(song)
		{
			const successor = this.tracks[(this.index+1)%this.tracks.length];
			overlap = Math.min(duration/(2*rate), songOverlap(successor, this.queued?.voice.media));
		}
		if(left <= overlap+.012)
		{
			if(song) this.advance();
			else this.pop(Math.min(left, overlap));

			return;
		}

		let lead = overlap;
		if(song && this.lookAhead > 0 && !this.queued && !entry.triedPreload)
		{
			const preload = Math.min(this.lookAhead, duration/(3*rate));
			if(left <= preload+.012) this.prepareNext(entry);
			else lead = Math.max(lead, preload);
		}

		entry.tail = this.clock.setTimeout(() => this.tail(entry), 1000*(left-lead));
	}

	sync(seconds = this.fade)
	{
		if(this.closed) return;

		const next = this.holds.size ? null : this.stack.at(-1);

		if(!next)
		{
			this.releaseQueued(true);
			this.revision++;
			this.wanted = this.focus = null;

			for(const entry of this.live) this.park(entry);

			return;
		}

		// A removed, paused cue can be freed even when the same interlude is still on top.
		for(const entry of this.live)
			if(entry !== this.focus && entry !== next && entry.retire === undefined && !this.stack.includes(entry))
			this.park(entry);

		if(this.wanted === next) return;

		this.wanted = next;
		const revision = ++this.revision;
		let playing;

		try
		{
			this.open(next);
			this.clearTimer(next, 'retire');
			playing = next.voice.media.play();
		}
		catch(error)
		{
			this.rejected(next, revision, error);

			return;
		}

		Promise.resolve(playing).then(() => {
			if(revision !== this.revision || this.closed)
			{
				if(next.voice && next !== this.wanted && next !== this.focus && next.retire === undefined)
				this.park(next);

				return;
			}

			const duration = mediaDuration(next.track, next.voice.media);
			let fade = Math.min(seconds, duration/3);
			if(next.playlist && this.focus?.playlist && this.focus !== next)
			{
				const previous = this.focus.voice.media;
				// A late stream can only overlap the audio that is still playing when play() succeeds.
				fade = previous.ended || previous.paused ? 0 : Math.min(secondsLeft(this.focus), songOverlap(next.track, next.voice.media));
			}

			this.focus = next;
			const retireAt = (this.clock.performance ?? globalThis.performance).now() + fade*1000;

			for(const entry of this.live)
			{
				if(entry === next) continue;

				this.clearTimer(entry, 'tail');

				// A jingle also ducks the outgoing side of an in-progress song crossfade.
				if(entry.retire !== undefined && entry.retireAt <= retireAt) continue;
				this.clearTimer(entry, 'retire');

				if(entry.voice.media.paused || !fade) this.park(entry);
				else
				{
					entry.voice.gain(0, fade);
					entry.retireAt = retireAt;
					entry.retire = this.clock.setTimeout(() => this.park(entry), fade*1000);
				}
			}

			next.voice.gain(1, fade);

			if(!next.started)
			{
				next.started = true;

				if(next === this.base)
				{
					this.failed.clear();
					this.storage?.set(this.key, this.tracks[(this.index+1)%this.tracks.length].id);
				}

				if(next.track.credit !== false) this.announce(next.track);
			}

			this.tail(next);
		}, error => this.rejected(next, revision, error));
	}

	rejected(entry, revision, error)
	{
		if(revision !== this.revision || this.closed) return;

		if(error?.name === 'NotAllowedError')
		{
			this.wanted = null; // Retry inside the next trusted input.

			return;
		}

		this.failure(entry);
	}

	close()
	{
		this.closed = true;
		this.releaseQueued();
		this.revision++;
		this.stack = [];
		this.base = null;
		this.wanted = this.focus = null;

		for(const entry of this.live) this.park(entry);
	}
}

/** One streaming element per cue and a hardware-timed gain ramp. Interrupting a ramp starts at its audible level. */
function streamingVoice(context, destination, page, url, loop)
{
	const media = new page.Audio();
	const gain = context.createGain(), source = context.createMediaElementSource(media);
	gain.gain.value = 0;
	source.connect(gain).connect(destination);
	media.crossOrigin = 'anonymous';
	media.preload = 'none';
	media.loop = loop;
	media.src = url;
	let from = 0, to = 0, start = 0, end = 0;

	return {
		media


		, gain(value, seconds) {
			const now = context.currentTime;
			from = now >= end ? to : from+(to-from)*(now-start)/(end-start);
			start = now;
			end = now+seconds;
			to = value;
			gain.gain.cancelScheduledValues(now);
			gain.gain.setValueAtTime(seconds ? from : value, now);

			if(seconds) gain.gain.linearRampToValueAtTime(value, end);
		}


		, close() {
			media.onended = media.onerror = media.onplaying = media.onwaiting = null;
			media.onseeking = media.onseeked = media.onratechange = media.ondurationchange = null;

			media.removeAttribute('src');
			media.load();
			source.disconnect();
			gain.disconnect();
		}
	};
}

export function activate({module,session,canvas,archive,services,signal,options})
{
	const doc = canvas.ownerDocument, page = doc.defaultView;
	const Context = page.AudioContext ?? page.webkitAudioContext;
	const storage = new services.SafeStorage();
	const volumeKey = archive.id + '.bgm.volume';
	const stored = storage.get(volumeKey);
	let volume = stored !== null && Number.isFinite(Number(stored)) ? Math.max(0, Math.min(1, Number(stored))) : .38;
	let masterVolume = 1;
	let context, master, closed = false;

	const resolve = url => new URL(url, archive.url).href;
	const credits = track => track && {...track, cover: track.cover ? resolve(track.cover) : null};

	const music = new BackgroundMusic({
		storage
		, clock: page
		, voice: (track, loop) => streamingVoice(context, master, page, resolve(track.src), loop)

		, announce(track) {
			canvas.dispatchEvent(new page.CustomEvent('phonics-music-track', {detail: credits(track)}));
		}
	});

	function unlock()
	{
		if(closed || !Context || doc.hidden) return;

		if(!context)
		{
			context = new Context();
			master = context.createGain();
			master.gain.value = volume*masterVolume;
			master.connect(context.destination);
		}

		if(context.state !== 'running') void context.resume().catch(() => {});

		music.hold('gesture', false);
	}

	function visibility(hidden)
	{
		music.hold('hidden', hidden);

		if(hidden && context?.state === 'running') void context.suspend().catch(() => {});
		else if(!hidden && context) unlock();
	}

	function applyVolume()
	{
		const gain = volume*masterVolume;

		if(master) master.gain.setTargetAtTime(gain, context.currentTime, .025);

		music.hold('muted', Boolean(options?.muted) || !gain);
	}

	music.hold('hidden', doc.hidden);
	applyVolume();

	for(const type of ['pointerdown','keydown','touchend'])
		doc.addEventListener(type, unlock, {capture: true,signal});
	doc.addEventListener('visibilitychange', () => visibility(doc.hidden), {signal});
	page.addEventListener('pagehide', () => visibility(true), {signal});
	page.addEventListener('pageshow', () => visibility(doc.hidden), {signal});
	canvas.addEventListener('webglcontextlost', () => music.hold('context', true), {signal});
	canvas.addEventListener('webglcontextrestored', () => music.hold('context', false), {signal});
	session.backgroundMusic = {
		get track() { return music.current; }
		, get tracks() { return music.tracks.map(credits); }
		, get playlistTrack() { return music.base?.track ?? null; }
		, get depth() { return music.depth; }
		, get volume() { return volume; }
		, get playbackPaused() { return music.holds.has('listener'); }

		, setVolume(value) {
			if(!Number.isFinite(value)) return;

			volume = Math.max(0, Math.min(1, value));
			storage.set(volumeKey, String(volume));
			applyVolume();
			canvas.dispatchEvent(new page.Event('phonics-music-controls'));
		}

		, setMasterVolume(value) {
			if(!Number.isFinite(value)) return;

			masterVolume = Math.max(0, Math.min(1, value));
			applyVolume();
		}
		, select: id => credits(music.select(id))
		, next: () => credits(music.next())
		, previous: () => credits(music.previous())

		, setPlaybackPaused(paused) {
			const changed = music.holds.has('listener') !== paused;
			music.hold('listener', paused);

			if(!paused) unlock();

			if(changed) canvas.dispatchEvent(new page.Event('phonics-music-controls'));
		}
		, push: (track, loop) => music.push(track, loop)
		, pop: () => music.pop()
		, pause: paused => music.hold('game', paused)
	};

	module.phonicsBgmPlaylist = (json, key) => {
		music.playlist(JSON.parse(json), key);

		if(page.navigator.userActivation?.hasBeenActive) unlock();
	};

	module.phonicsBgmPush = (json, loop) => music.push(JSON.parse(json), Boolean(loop));

	module.phonicsBgmPop = () => music.pop();

	return () => {
		closed = true;
		music.close();
		delete session.backgroundMusic;
		delete module.phonicsBgmPlaylist;
		delete module.phonicsBgmPush;
		delete module.phonicsBgmPop;
		master?.disconnect();

		if(context && context.state !== 'closed') return context.close().catch(() => {});
	};
}
