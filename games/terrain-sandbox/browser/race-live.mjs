const encoder = new TextEncoder(), decoder = new TextDecoder();

const now = () => performance.now();

export function interpolate(a, b, t)
{
	// The optional seventh value is the remaining restart hold. Snap to the road on placement.
	const fromHold = a[6] ?? 0, toHold = b[6] ?? 0;

	if(toHold > fromHold) return t < 1 ? a : b;

	const pose = a.slice(0, 6).map((v, i) => {
		let d = b[i]-v;

		if(i >= 3) d = Math.atan2(Math.sin(d), Math.cos(d));

		return v + d*t;
	});

	if(fromHold > 0) pose.push(fromHold+(toHold-fromHold)*t);

	return pose;
}

export function ghostAt(poses, tick)
{
	if(!poses.length) return null;

	let lo = 0, hi = poses.length-1;

	while(lo+1 < hi)
	{
		const mid = (lo+hi)>>>1;

		if(poses[mid][0] <= tick) lo = mid; else hi = mid;
	}

	const a = poses[lo], b = poses[hi];

	return interpolate(a.slice(1), b.slice(1), Math.max(0, Math.min(1, (tick-a[0])/(b[0]-a[0] || 1))));
}

// A verified ghost's gate crossings and finish use the original simulation clock (60 ticks per second).

export function ghostMapLeg({splits, ticks}, tick)
{
	if(tick >= ticks) return [2,-ticks];

	if(!splits.length || tick < (splits[0].at-splits[0].time)*60) return [0,0];

	let lo = 0, hi = splits.length;

	while(lo < hi)
	{
		const mid = (lo+hi)>>>1;

		if(splits[mid].at*60 <= tick) lo = mid+1; else hi = mid;
	}

	return [1,lo];
}

/**
 * A look as another game sent it, with only what this game can use, or null.
 * @param {*} look The message's look.
 * @returns {{car: string, paint: ?string, tint: ?string, ready: boolean}|null}
 */
export function validLook(look)
{
	if(!look || typeof look !== 'object' || typeof look.car !== 'string' || !/^[a-z0-9][a-z0-9-]{0,63}$/.test(look.car))
		return null;

	const paint = typeof look.paint === 'string' && /^#[0-9a-f]{6}$/i.test(look.paint) ? look.paint : null;
	const tint = typeof look.tint === 'string' && look.tint.length <= 32 ? look.tint : null;

	return {car: look.car, paint, tint, ready: look.ready === true};
}

export class LiveCircuit
{

	constructor(lobby, table, callbacks)
	{
		this.lobby = lobby;
		this.provider = lobby.protocol.provider;
		this.table = table;
		this.callbacks = callbacks;

		this.me = this.provider.profile().id;
		this.driver = table.role === 'player';
		this.host = table.players[0];
		this.peer = table.players.find(id => id !== this.me);

		this.links = new Map();
		this.pending = new Map();
		this.inputs = new Map();
		this.poses = new Map();
		this.pings = new Map();
		this.clockSamples = [];
		// A table runs one race or several. Each has its own start, inputs and poses.
		this.round = 0;
		this.armed = null;
		this.peerReady = null;
		this.launch = null;
		this.controller = new AbortController();

		this.onSignal = event => { void this.signal(event.detail).catch(e => this.fail(e)); };

		this.provider.addEventListener('signal', this.onSignal, {signal: this.controller.signal});
	}

	fail(e) { if(!this.closed) this.callbacks.error(e.message); }

	async start()
	{
		this.peers = this.driver ? [this.peer] : this.table.players.filter(id => id !== this.me);
		// The receiving tab may still be preparing the terrain when the first announcement arrives.

		const hello = () => {
			const message = {race: this.table.root,hello: true,watch: !this.driver};

			for(const id of this.peers)
			if(!this.links.get(id)?.open) void this.provider.signalPeer(id, message).catch(e => this.fail(e));
		};

		hello();
		this.helloTimer = setInterval(hello, 5000);

		this.setupTimer = setTimeout(() => {
			if(this.driver && !this.links.get(this.peer)?.open)
			this.fail(new Error('Could not connect both drivers. Leave the table to retry.'));
		}, 120000
		);
	}

	/**
	 * Take up one race of the table. A driver calls this with the race's course loaded and the car on the grid, and
	 * the two drivers then agree a start. Inputs and poses from an earlier race are dropped from here on.
	 * @param {number} round The race's index in the table, from zero.
	 * @param {boolean} drive False to follow the race without starting in it: a spectator, or a driver whose
	 *     result for this race is already known.
	 */
	arm(round, drive = true)
	{
		clearTimeout(this.timer);

		this.round = round;
		this.armed = drive && this.driver ? round : null;
		this.launch = null;

		this.inputs = new Map();
		this.poses = new Map();
		this.localInputs = '';
		this.last = null;
		this.negotiate();
	}

	/** Move the start along as far as this side can: the guest measures the host's clock, then says it is ready. */
	negotiate()
	{
		if(!this.driver || this.armed === null || this.launch || !this.links.get(this.peer)?.open) return;

		if(this.me === this.host) this.offerStart();
		else if(Number.isFinite(this.offset)) this.send(this.peer, 'control', {type: 'ready',round: this.armed});
		else if(!this.pings.size) this.ping(this.peer);
	}

	/** The host names the start once both drivers are on the same race's grid. */
	offerStart()
	{
		if(this.me !== this.host || this.armed === null || this.peerReady !== this.armed) return;

		if(!this.launch)
		{
			this.launch = now()+3500;
			this.schedule(this.launch);
		}

		// A guest that asks again, as after a reconnection, gets the same start.
		this.send(this.peer, 'control', {type: 'start',round: this.armed,at: this.launch});
	}

	async signal({from,payload})
	{
		if(this.closed || payload?.race !== this.table.root || from === this.me) return;

		const seated = this.table.players.includes(from);

		if(!seated && (!this.driver || (!this.links.has(from) && (payload.hello !== true || payload.watch !== true))))
		return;

		if(!this.driver && !seated) return;

		if(!this.links.has(from) && this.links.size >= 10) return;

		let promise = this.pending.get(from);

		if(!promise)
		{
			promise = this.connect(from, seated);
			this.pending.set(from, promise);
		}

		const link = await promise;

		if(this.closed) return;

		if(payload.signal) await link.transport.receiveSignal(payload.signal);
	}

	async connect(id, seated)
	{
		const initiator = this.driver && (!seated || this.me === this.host);

		const transport = await this.lobby.createTransport({
			polite: !initiator
			, sendSignal: signal => this.provider.signalPeer(id, {race: this.table.root,signal})
		});

		if(this.closed)
		{
			transport.close();

			return {};
		}

		const link = {transport,open: false};
		this.links.set(id, link);

		const on = (name, callback) => transport.addEventListener(name, callback, {signal: this.controller.signal});

		on('open', () => {
			link.open = true;

			if(this.last) this.send(id, 'realtime', {type: 'pose',...this.last});

			if(this.look) this.send(id, 'control', {type: 'look',look: this.look});

			if(this.driver && seated)
			{
				if(this.me === this.host) this.callbacks.notice('Both drivers connected. Synchronizing the start…');

				this.negotiate();
			}
		});

		on('recovery', e => {
			if(!seated || !this.driver) return;

			this.callbacks.notice(
				e.detail.state === 'reconnecting' ? 'Reconnecting to the other driver…' : 'Restoring race data…'
			);

			if(e.detail.state === 'resynchronizing')
			{
				link.repair = crypto.randomUUID();

				this.send(
					id
					, 'control'
					, {type: 'resync',round: this.round,token: link.repair,from: (this.inputs.get(id) ?? '').length/4}
				);
			}
		});

		on('message', e => {
			try
			{
				this.message(id, e.detail.channel, JSON.parse(decoder.decode(e.detail.data)));
			}
			catch(error)
			{
				this.fail(error);
			}
		});

		on('error', e => this.fail(e.detail));

		on('close', () => {
			link.open = false;

			if(!this.closed && this.driver && seated) this.callbacks.disconnect();
		});

		// Signaling must remain available while start() waits for the data channels to open.
		void transport.start({initiator}).catch(error => this.fail(error));

		return link;
	}

	send(id, channel, message)
	{
		const link = this.links.get(id);

		if(!link?.open) return;

		link.transport.send(channel, encoder.encode(JSON.stringify(message)));
	}

	ping(id)
	{
		const seq = this.clockSamples.length;
		this.pings.set(seq, now());
		this.send(id, 'control', {type: 'ping',seq});
	}

	message(id, channel, m)
	{
		const driver = this.table.players.includes(id);

		if(!driver || !m || typeof m !== 'object') return;

		// Poses and inputs belong to one race of the table. Late ones from the race before are dropped.
		const current = (m.round ?? 0) === this.round;

		if(channel === 'realtime')
		{
			if(!current || m.type !== 'pose' || !Number.isSafeInteger(m.tick) || m.tick < 0 || !Array.isArray(m.pose)
				|| !(m.pose.length === 6 || (m.pose.length === 7 && m.pose[6] >= 0 && m.pose[6] <= 1.5))
					|| !m.pose.every(v => Number.isFinite(v) && Math.abs(v)<1000000)
			) return;

			const previous = this.poses.get(id);

			if(previous && m.tick <= previous.b.tick) return;

			this.poses.set(id, {a: previous?.b ?? m,b: m,at: now()});

			return;
		}

		if(m.type === 'inputs')
		{
			if(!current) return;

			if(!Number.isSafeInteger(m.from) || m.from < 0 || typeof m.data !== 'string' || m.data.length>65536
				|| m.data.length%4 || !/^[A-Za-z0-9+/]*$/.test(m.data)
			) return;

			const have = this.inputs.get(id) ?? '';

			const overlap = Math.min(have.length-m.from*4, m.data.length);

			if(overlap > 0 && have.slice(m.from*4, m.from*4+overlap) !== m.data.slice(0, overlap))
				throw new Error('The peer changed previously received inputs.');

			if(m.from*4 <= have.length && m.from*4+m.data.length <= 864000*4)
				this.inputs.set(id, have+m.data.slice(Math.max(0, overlap)));
			else if(have.length/4 < m.from)
				this.send(id, 'control', {type: 'resync',round: this.round,from: have.length/4});

			return;
		}

		// A driver's car, paint and tint, and on the selection screen whether they have chosen. Spectators hear it too.
		if(m.type === 'look')
		{
			const look = validLook(m.look);

			if(look) this.callbacks.look?.(id, look);

			return;
		}

		if(!this.driver || id !== this.peer) return;

		if(m.type === 'resync' && current && Number.isSafeInteger(m.from) && m.from >= 0)
		{
			const data = this.localInputs ?? '';

			for(let pos = m.from*4; pos<data.length; pos += 16384)
			{
				const part = data.slice(pos, pos+16384);

				this.send(id, 'control', {type: 'inputs',round: this.round,from: pos/4,data: part});
			}

			if(typeof m.token === 'string' && m.token.length <= 64)
				this.send(id, 'control', {type: 'repaired',token: m.token,ticks: data.length/4});
		}

		const link = this.links.get(id);

		if(m.type === 'repaired' && link?.repair && m.token === link.repair && Number.isSafeInteger(m.ticks)
			&& m.ticks <= (this.inputs.get(id) ?? '').length/4
		) {
			link.repair = null;
			link.transport.finishRecovery();
			this.callbacks.notice('Both drivers reconnected.');
		}

		if(this.me === this.host && m.type === 'ping') this.send(id, 'control', {type: 'pong',seq: m.seq,host: now()});

		if(this.me !== this.host && m.type === 'pong' && this.pings.has(m.seq) && Number.isFinite(m.host))
		{
			const sent = this.pings.get(m.seq), end = now();
			this.pings.delete(m.seq);
			this.clockSamples.push({rtt: end-sent,offset: m.host-(sent+end)/2});

			if(this.clockSamples.length < 5) this.ping(id);
			else
			{
				this.offset = this.clockSamples.sort((a, b) => a.rtt-b.rtt)[0].offset;
				this.negotiate();
			}
		}

		if(this.me === this.host && m.type === 'ready' && Number.isSafeInteger(m.round ?? 0))
		{
			this.peerReady = m.round ?? 0;
			this.offerStart();
		}

		if(this.me !== this.host && m.type === 'start' && (m.round ?? 0) === this.armed && !this.launch)
		{
			let at = m.at-this.offset;

			// Each driver's time is counted from their own start, so a start signal that arrives late, or a
			// clock reading that cannot be right, still starts this driver. Refusing it left them on the grid.
			if(!Number.isFinite(at) || at-now() < -50 || at-now() > 10000)
			{
				at = now()+3000;
				this.callbacks.notice('The start signal arrived late. Starting now.');
			}

			this.launch = at;
			this.schedule(at);
		}
	}

	schedule(at)
	{
		this.callbacks.countdown(at);
		this.timer = setTimeout(() => { if(!this.closed) this.callbacks.go(); }, Math.max(0, at-now()));
	}

	/**
	 * Tell everyone linked how this driver's car looks, and again whenever a link opens.
	 * @param {{car: string, paint: ?string, tint: ?string, ready?: boolean}} look As the game reports it.
	 */
	setLook(look)
	{
		if(!this.driver) return;

		this.look = look;

		for(const [id, link] of this.links) if(link.open) this.send(id, 'control', {type: 'look',look});
	}

	frame(frame)
	{
		if(!this.driver) return;

		this.last = {round: this.round,tick: frame.tick,pose: frame.pose,mapLeg: frame.mapLeg};

		if(frame.data) this.localInputs = (this.localInputs ?? '') + frame.data;

		for(const [id, link] of this.links)
		if(link.open)
		{
			this.send(id, 'realtime', {type: 'pose',...this.last});

			if(frame.data && id === this.peer)
			this.send(id, 'control', {type: 'inputs',round: this.round,from: frame.from,data: frame.data});
		}
	}

	view(id = this.peer)
	{
		const sample = this.poses.get(id);

		if(!sample) return null;

		return interpolate(sample.a.pose, sample.b.pose, Math.min(1, (now()-sample.at)/100));
	}

	mapLeg(id)
	{
		const sample = this.poses.get(id);

		if(!sample) return null;

		// Use the same delayed sample as view(), including when a gate changes during interpolation.
		const leg = (now()-sample.at < 100 ? sample.a : sample.b).mapLeg;

		return Array.isArray(leg) && leg.length === 2 && [-1,0,1,2].includes(leg[0])
			&& Number.isSafeInteger(leg[1]) && Math.abs(leg[1]) <= 864000
			? leg
			: null;
	}

	close()
	{
		this.closed = true;
		clearInterval(this.helloTimer);
		clearTimeout(this.timer);
		clearTimeout(this.setupTimer);
		this.controller.abort();

		for(const link of this.links.values()) link.transport.close();
		this.links.clear();
	}
}

export function activate({session})
{
	session.terrainRaceNet = {LiveCircuit,ghostAt,ghostMapLeg};

	return () => { delete session.terrainRaceNet; };
}
