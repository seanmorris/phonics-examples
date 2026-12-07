const format = ticks => {
	const cs = Math.round(ticks * 100 / 60);

	return Math.floor(cs/6000) + ':' + String(Math.floor(cs/100)%60).padStart(2, '0') + '.'
		+ String(cs%100).padStart(2, '0');
};

const el = (tag, text = '') => Object.assign(document.createElement(tag), {textContent: text});

const safeTitle = s => String(s).replaceAll('-', ' ').slice(0, 70);

/** A landscape's name as a title: "canyon" reads "Canyon". */
const titled = s => String(s).replace(/\b\w/g, letter => letter.toUpperCase());

const descriptor = spec => {
	const world = spec.world, gates = world.course.gates;
	const points = world.circuit?.route?.points ?? gates.map(g => [g.x,g.z]);
	let meters = 0;

	for(let i = 1; i<points.length; i++) meters += Math.hypot(points[i][0]-points[i-1][0], points[i][1]-points[i-1][1]);

	if(!gates.some(g => g.role === 'finish'))
	meters += Math.hypot(points[0][0]-points.at(-1)[0], points[0][1]-points.at(-1)[1]);

	const settings = world.settings;

	return [safeTitle(world.landscape.recipe.preset)
		, spec.laps + ' lap' + (spec.laps === 1 ? '' : 's')
		, (meters/1609.344).toFixed(1) + ' mi per lap'
		, Math.round(settings.elevation ?? 0) + '° sun'
		, safeTitle(world.weather?.controls?.kind === 'none' ? 'clear' : world.weather?.controls?.kind ?? 'clear')
	].join(' · ');
};

/** A circuit's route: its road's points, or for a course of placed gates, the gates in order. */
const routeOf = spec => spec.world.circuit?.route?.points ?? spec.world.course.gates.map(g => [g.x,g.z]);

/**
 * The window a preview shows: the circuit and some ground around it, twice as wide as it is tall, as the in-game
 * map draws the world, with z growing down the picture.
 * @param {object} spec The race.
 * @returns {{x: number, z: number, width: number, height: number}} Its corner with the smallest coordinates and its
 *     size, in meters.
 */
function framing(spec)
{
	let xmin = Infinity, xmax = -Infinity, zmin = Infinity, zmax = -Infinity;

	for(const [x,z] of routeOf(spec))
	{
		xmin = Math.min(xmin, x);
		xmax = Math.max(xmax, x);
		zmin = Math.min(zmin, z);
		zmax = Math.max(zmax, z);
	}

	const pad = Math.max(60, .12 * Math.max(xmax - xmin, zmax - zmin));
	const width = Math.max(xmax - xmin + 2 * pad, 2 * (zmax - zmin + 2 * pad));

	return {x: (xmin + xmax - width) / 2, z: (zmin + zmax - width / 2) / 2, width, height: width / 2};
}

/** Size a canvas's pixels to the space it is shown in, so a map is drawn sharp. */
function fit(canvas)
{
	const scale = Math.min(2, globalThis.devicePixelRatio || 1);

	canvas.width = Math.round((canvas.clientWidth || 420) * scale);
	canvas.height = Math.round((canvas.clientHeight || 210) * scale);
}

/**
 * Draw a circuit over the land under it: the relief when it has come, then the route, dark-edged so it reads on
 * any ground, and an orange square at the start.
 * @param {HTMLCanvasElement} canvas Where to draw it.
 * @param {object} spec The race.
 * @param {HTMLCanvasElement|null} land The relief, covering the window framing() gives, or null while it comes.
 */
function chart(canvas, spec, land = null)
{
	const c = canvas.getContext('2d'), w = canvas.width, h = canvas.height;
	// Canvas pixels to a CSS pixel, so lines keep their width on a sharp canvas.
	const k = canvas.clientWidth ? w / canvas.clientWidth : 1;

	const view = framing(spec), scale = w / view.width;

	const xy = ([x,z]) => [(x - view.x) * scale, (z - view.z) * scale];

	c.fillStyle = '#192a2e';
	c.fillRect(0, 0, w, h);

	if(land)
	{
		c.imageSmoothingEnabled = true;
		c.imageSmoothingQuality = 'high';
		c.drawImage(land, 0, 0, w, h);
	}

	c.beginPath();
	routeOf(spec).forEach((p, i) => c[i ? 'lineTo' : 'moveTo'](...xy(p)));

	if(!spec.world.course.gates.some(g => g.role==='finish')) c.closePath();

	c.lineJoin = c.lineCap = 'round';
	c.lineWidth = 6.5*k;
	c.strokeStyle = 'rgba(14,22,20,.8)';
	c.stroke();
	c.lineWidth = 3*k;
	c.strokeStyle = '#ffe9a8';
	c.stroke();

	const start = spec.world.course.gates[0], [x,y] = xy([start.x,start.z]);
	c.fillStyle = '#14221f';
	c.fillRect(x-6*k, y-6*k, 12*k, 12*k);
	c.fillStyle = '#ffad44';
	c.fillRect(x-4.5*k, y-4.5*k, 9*k, 9*k);
	canvas.setAttribute('aria-label', 'Map of the circuit over its landscape. The orange square marks the start.');
}

export function activate({module,session,canvas,signal})
{
	const lobby = session.lobby, overlay = lobby.overlay, provider = lobby.protocol.provider;
	const {RaceMedia,specId,event: ghostEvent} = session.terrainRaceMedia;
	const {LiveCircuit,ghostAt,ghostMapLeg} = session.terrainRaceNet;
	const media = new RaceMedia(provider);
	const {frame} = module.terrainRaceHost;
	overlay.setGameSurface(frame);

	// Each part of the dialogs below has its own line for what happens: the drive just finished, the circuit to
	// record a challenge on, and the ghosts other drivers have posted.

	/**
	 * Recording a challenge and racing a ghost each open in a dialog of their own from the lobby, so the lobby keeps
	 * its room for live races and the chat. The dialogs are styled as the lobby's other dialogs are.
	 * @param {string} id Names the dialog.
	 * @param {string} title Its heading, which its button in the lobby also reads.
	 * @param {string} about A line under the heading on what it is for.
	 */
	const makeDialog = (id, title, about) => {
		const dialog = el('dialog'), head = el('header'), heading = el('h2', title), close = el('button', '×');
		const body = el('div');

		dialog.className = 'phonics-modal phonics-ui terrain-race-dialog';
		dialog.setAttribute('aria-labelledby', 'terrain-race-' + id + '-title');
		heading.id = 'terrain-race-' + id + '-title';

		close.type = 'button';
		close.className = 'is-quiet is-icon';
		close.setAttribute('aria-label', 'Close ' + title);
		close.addEventListener('click', () => dialog.close(), {signal});
		head.append(heading, close);
		body.className = 'terrain-race-card';
		body.append(el('p', about));
		dialog.append(head, body);

		return {dialog, body};
	};

	const recordAbout
		= 'Drive a circuit against the clock, then post your drive as a ghost for other drivers to chase.';

	const ghostAbout
		= 'Race a drive another driver posted. Beat it and your drive takes its place as the one to chase.';

	const recording = makeDialog('record', 'Record a challenge', recordAbout);
	const racing = makeDialog('ghost', 'Race a ghost', ghostAbout);

	const zone = (name, heading) => {
		const part = el('div'), status = el('p');
		part.dataset.zone = name;
		status.setAttribute('role', 'status');
		status.className = 'terrain-race-status';

		if(heading) part.append(el('h3', heading));

		part.append(status);

		return [part, status];
	};

	// The solo or ghost drive just finished.
	const [resultsZone, driveStatus] = zone('results', 'Your drive');
	const driveResults = el('div');
	driveResults.className = 'terrain-race-results';
	driveStatus.dataset.driveStatus = '';
	resultsZone.insertBefore(driveResults, driveStatus.nextSibling);

	// A live race's progress and result, in a small card of the lobby's own that shows only when it has news.
	const [liveCard, notice] = zone('live', '');
	const results = el('div');
	liveCard.className = 'phonics-ui-card terrain-race-live';
	results.className = 'terrain-race-results';
	notice.dataset.raceStatus = '';
	liveCard.insertBefore(results, notice.nextSibling);

	// The circuit a challenge is recorded on: its relief and route, what it is, and the choices.
	const [circuitZone, circuitStatus] = zone('circuit', '');
	const course = el('div'), preview = el('canvas'), facts = el('div');
	const courseName = el('strong'), chips = el('div');

	course.className = 'terrain-race-course';
	facts.className = 'terrain-race-facts';
	chips.className = 'phonics-ui-chips';
	facts.append(courseName, chips);

	const thumbnails = el('div');
	thumbnails.className = 'terrain-race-preview';
	thumbnails.append(preview);
	course.append(thumbnails, facts);

	const picks = el('div'), source = el('select'), lapsPick = el('select');
	picks.className = 'terrain-race-picks';

	const pickLabel = (text, control) => {
		const label = el('label');
		label.append(el('span', text), control);

		return label;
	};

	picks.append(pickLabel('Circuit', source), pickLabel('Laps', lapsPick));
	const actions = el('div');
	actions.className = 'phonics-ui-row';
	circuitZone.insertBefore(course, circuitStatus);
	circuitZone.insertBefore(picks, circuitStatus);
	circuitZone.insertBefore(actions, circuitStatus);

	// The ghosts in the room: the list, the chosen ghost's route and who drove it, and what can be done with it.
	const [ghostZone, ghostStatus] = zone('ghosts', '');

	const ghostPart = el('div'), list = el('select'), ghostCourse = el('div');
	const ghostChart = el('canvas'), ghostFacts = el('p');

	ghostPart.className = 'terrain-race-ghost';
	ghostCourse.className = 'terrain-race-preview';
	ghostCourse.append(ghostChart);
	ghostCourse.hidden = true;
	ghostFacts.className = 'terrain-race-facts';

	const ghostActions = el('div');
	ghostActions.className = 'phonics-ui-row';
	ghostPart.append(list, ghostCourse, ghostFacts, ghostActions);
	ghostZone.insertBefore(ghostPart, ghostStatus);
	list.setAttribute('aria-label', 'Ghosts in the room');

	const style = el('style', `
	.terrain-race-dialog{width:min(40rem,calc(100% - 2rem))}
	.terrain-race-card{display:flex;flex-direction:column;gap:1rem;padding:1rem 1.1rem;overflow:auto;min-height:0}
	.terrain-race-card>p{color:var(--ui-muted,#a9b5ad)}
	.terrain-race-live{margin:.5rem 0}.terrain-race-live[hidden]{display:none!important}
	.terrain-race-live .terrain-race-status{color:var(--ui-text,#f2efe6);font-size:1rem}
	.terrain-race-card>[data-zone]{display:flex;flex-direction:column;gap:.6rem}
	.terrain-race-card>[data-zone]:not([hidden])~[data-zone]{border-top:1px solid var(--ui-line,#3a4a44);padding-top:1rem}
	.terrain-race-card>[data-zone][hidden]{display:none!important}
	.terrain-race-status{color:var(--ui-muted,#a9b5ad);font-size:.9rem}.terrain-race-status:empty{display:none}
	.terrain-race-course{display:flex;flex-direction:column;gap:.55rem}
	.terrain-race-preview canvas{display:block;width:100%;height:auto;aspect-ratio:2;border-radius:8px;background:#192a2e}
	.terrain-race-preview canvas.is-loading{background:linear-gradient(110deg,#192a2e 30%,#22383d 50%,#192a2e 70%) 0 0/200% 100%;
	animation:terrain-race-shimmer 1.4s linear infinite}
	@keyframes terrain-race-shimmer{to{background-position:-200% 0}}
	@media(prefers-reduced-motion:reduce){.terrain-race-preview canvas.is-loading{animation:none}}
	.terrain-race-facts strong{display:block;margin-bottom:.3rem}
	p.terrain-race-facts{color:var(--ui-muted,#a9b5ad);font-size:.9rem}p.terrain-race-facts:empty{display:none}
	.terrain-race-picks{display:grid;grid-template-columns:minmax(0,1fr) 7.5rem;gap:.5rem}
	.terrain-race-picks label{display:flex;flex-direction:column;gap:.25rem;min-width:0;font-size:.8rem;color:var(--ui-muted,#a9b5ad)}
	.terrain-race-picks select,.terrain-race-ghost select{width:100%;max-width:100%}
	.terrain-race-ghost{display:flex;flex-direction:column;gap:.55rem}
	.terrain-race-results{display:flex;flex-direction:column;gap:.5rem}.terrain-race-results:empty{display:none}
	.terrain-race-results details p{margin:.2rem 0;color:var(--ui-muted,#a9b5ad);font-size:.9rem}
	.terrain-race-bar{position:absolute;z-index:12;left:50%;top:1rem;transform:translateX(-50%);display:flex;align-items:center;
	gap:.6rem;padding:.35rem .65rem;border-radius:5px;color:white;background:#17292df2;font:600 15px system-ui}
	.terrain-race-bar[hidden]{display:none}.phonics-room-stage>.terrain-sandbox{width:100%;height:100%}
	`
	);

	recording.body.append(resultsZone, circuitZone);
	racing.body.append(ghostZone);
	resultsZone.hidden = true;
	liveCard.hidden = true;
	overlay.root.append(style, recording.dialog, racing.dialog);
	(overlay.tableList?.closest('section') ?? overlay.waitingCard).after(liveCard);

	// The lobby's races section gains a button for each dialog, beside Start a race.
	const recordButton = el('button', 'Record a challenge'), ghostButton = el('button', 'Race a ghost');
	const raceButtons = el('div');

	recordButton.type = ghostButton.type = 'button';
	raceButtons.className = 'phonics-ui-row';
	overlay.openButton?.replaceWith(raceButtons);
	raceButtons.append(recordButton, ghostButton);

	if(overlay.openButton) raceButtons.append(overlay.openButton);

	/** Which dialog a drive came from, which shows how it went: 'record' or 'ghost'. */
	let driveHome = 'record';

	/**
	 * Open one of the dialogs over the lobby. The drive's part goes to the dialog that a drive came from.
	 * @param {string} which 'record' or 'ghost'.
	 */
	function openSolo(which = driveHome)
	{
		const {dialog, body} = which === 'ghost' ? racing : recording;

		if(which === driveHome) body.firstChild.after(resultsZone);

		for(const other of [recording, racing]) if(other.dialog !== dialog && other.dialog.open) other.dialog.close();

		if(!dialog.open) dialog.showModal();
	}

	const closeSolo = () => { for(const {dialog} of [recording, racing]) if(dialog.open) dialog.close(); };

	recordButton.addEventListener('click', () => { openSolo('record'); void freshChallenge(); }, {signal});
	ghostButton.addEventListener('click', () => openSolo('ghost'), {signal});

	const bar = el('div'), clock = el('span');
	bar.className = 'terrain-race-bar';
	bar.hidden = true;
	frame.append(bar);
	bar.append(clock);

	// The part of the card that a button is working in. Its messages show beside it; others show with the drive.
	let zoneStatus = null;

	/** Show the drive's part of the dialog, and the lobby's live race card, whenever they have something to say. */
	const syncResults = () => {
		resultsZone.hidden = !driveStatus.textContent && !driveResults.childElementCount;
		liveCard.hidden = !notice.textContent && !results.childElementCount;
	};

	const announce = text => {
		(zoneStatus ?? notice).textContent = text;
		clock.textContent = text;
		syncResults();
	};

	/** A message for one part of the card, whatever else is going on. */
	const say = (status, text) => {
		status.textContent = text;
		syncResults();
	};

	/**
	 * A button that disables itself while its task runs. What the task says, and any failure, shows in the part
	 * of the card the button is in.
	 * @param {HTMLElement} parent Where it goes.
	 * @param {string} label Its words.
	 * @param {Function} task What it does.
	 * @param {string} [kind] 'primary' for the one action that matters, 'small' or 'quiet' for the rest.
	 */
	const button = (parent, label, task, kind = '') => {
		const b = el('button', label);
		b.type = 'button';
		b.className = kind.split(' ').filter(Boolean).map(name => 'is-' + name).join(' ');
		parent.append(b);

		const status = () => parent.closest('[data-zone]')?.querySelector('.terrain-race-status') ?? null;

		b.addEventListener('click', async () => {
			b.disabled = true;
			zoneStatus = status();

			try
			{
				await task();
			}
			catch(e)
			{
				// Room actions may have closed the lobby. Failures show in the race HUD as well.
				zoneStatus = status();
				announce(e.message);
			}
			finally
			{
				zoneStatus = null;
				b.disabled = false;
			}
		}, {signal});

		return b;
	};

	const pending = new Map(), commands = [];
	let rpcId = 0, disposed = false;

	const rpc = (type, data = {}) => new Promise((resolve, reject) => {
		if(disposed)
		{
			reject(new Error('Race lobby closed.'));

			return;
		}

		const id = ++rpcId;
		pending.set(id, {resolve,reject});
		commands.push({id,type,...data});
	});

	module.terrainRaceReply = (id, json) => {
		id = Number(id);
		const req = pending.get(id);

		if(!req) return;

		const response = JSON.parse(json);

		if(Number.isInteger(response.progress))
		{
			announce('Verifying recorded inputs · ' + response.progress + '%');

			return;
		}

		pending.delete(id);

		// A circuit map was drawn into the canvas's lower left corner a moment ago. Copy the middle half of its
		// rows, the window twice as wide as tall, before the game draws its next frame over it.
		if(response.chart)
		{
			const {size, inset} = response.chart, land = document.createElement('canvas');

			const top = canvas.height - inset - size + size / 4;

			land.width = size;
			land.height = Math.round(size / 2);
			land.getContext('2d').drawImage(canvas, inset, top, size, size / 2, 0, 0, land.width, land.height);

			req.resolve(land);

			return;
		}

		if(response.error) req.reject(new Error(response.error)); else req.resolve(response.value);
	};

	let spec = null, parent = null, verified = null, run = null, attempt = null, live = null, localTick = 0, lastAt = 0;
	let ghostLane = null, myLook = null, closingGarage = false;
	let startTimer, countdownAt = null, lastBeat = null, nextPage = null, parentLoaded = false, lastPoseKey = ''
		, selectedKey = ''
		, open = false;

	const entries = new Map();
	let liveState = null, port, work = Promise.resolve(), publishRef = null;

	const enqueue = fn => {
		const next = work.then(fn);
		work = next.catch(e => { announce(e.message); if(liveState) port.dispute(e.message); });

		return work;
	};

	const series = session.terrainRaceSeries, encoder = new TextEncoder();

	const hashOf = value => session.terrainRaceHash(encoder.encode(JSON.stringify(value)));

	// What this build can race: its own physics, the builds whose races it accepts, and the packaged circuits.
	let catalog = null, remembered = null, lobbyOpened = false, lastDeath = null;

	const known = rpc('catalog').then(value => { catalog = value; }).catch(() => null);

	/**
	 * What a driver's browser keeps of a live race, so that a reload neither loses a finished drive nor lets the
	 * driver start it again. One entry for each race of a table, dropped when the table ends.
	 */
	const STORE = 'terrain.live.v2/', STORE_DAYS = 7;

	const storedKey = (state, index) => STORE + state.detail.root + '/' + state.detail.localPlayer + '/' + index;

	function storedRead(state, index)
	{
		const key = storedKey(state, index);

		try
		{
			return JSON.parse(localStorage.getItem(key) ?? 'null');
		}
		catch
		{
			return null;
		}
	}

	function storedWrite(state, value)
	{
		const entry = JSON.stringify({at: Date.now(),...value});

		try
		{
			localStorage.setItem(storedKey(state, state.round), entry);
		}
		catch
		{
			/* The live peer still has the transcript, and the upload can go ahead without a local copy. */
		}
	}

	function storedDrop(keep)
	{
		try
		{
			for(const key of Object.keys(localStorage)) if(!keep(key)) localStorage.removeItem(key);
		}
		catch
		{
			/* Storage may be unavailable. */
		}
	}

	const storedClear = state => storedDrop(key => !key.startsWith(STORE + state.detail.root + '/'));

	/** Whether a kept entry is recent enough to belong to a table that may still be open. */
	function storedFresh(key)
	{
		const limit = STORE_DAYS * 86400000;

		try
		{
			return Date.now() - JSON.parse(localStorage.getItem(key)).at < limit;
		}
		catch
		{
			return false;
		}
	}

	// Drop entries from tables that never ended here, and every entry an earlier version left behind.
	storedDrop(key => !key.startsWith('terrain.live.v1/') && (!key.startsWith(STORE) || storedFresh(key)));


	const landByCircuit = new Map();

	/**
	 * Show a course in the card: its relief, its route, its name and what kind of race it is.
	 * @param {object} s The race.
	 * @param {string|null} name What to call it; null for the landscape's own name.
	 */
	function showCourse(s, name = null)
	{
		mapCourse(preview, s);

		const [land, ...parts] = descriptor(s).split(' · ');

		const chip = part => Object.assign(el('span', part), {className: 'phonics-ui-chip'});

		courseName.textContent = name ?? titled(land);
		chips.replaceChildren(...parts.map(chip));

	}

	/**
	 * Show a circuit on its map at once, then again over the land under it once the game has drawn that, colored as
	 * the minimap colors it. Each circuit's land is drawn once; later previews of it show at once.
	 * @param {HTMLCanvasElement} canvas Where to draw it.
	 * @param {object} s The race.
	 */
	function mapCourse(canvas, s)
	{
		const view = framing(s);
		const key = JSON.stringify([s.world.landscape.recipe,s.world.settings.waterLevel,view]);

		fit(canvas);
		chart(canvas, s);
		canvas.dataset.shows = key;
		canvas.classList.add('is-loading');

		let pending = landByCircuit.get(key);

		if(!pending)
		{
			if(landByCircuit.size >= 16) landByCircuit.delete(landByCircuit.keys().next().value);

			// The game draws it with the minimap's colors and hands it over as a picture.
			pending = rpc('preview', {spec: s,window: view});

			landByCircuit.set(key, pending);
		}

		void pending.then(land => {
			if(canvas.dataset.shows !== key || disposed) return;

			chart(canvas, s, land);
			canvas.classList.remove('is-loading');
		}).catch(() => landByCircuit.delete(key));
	}

	function stopClocks() { clearTimeout(startTimer); countdownAt = lastBeat = null; }

	function countdown(at)
	{
		stopClocks();
		bar.hidden = false;

		countdownAt = at;
		clock.textContent = '';
	}

	async function go()
	{
		stopClocks();

		// From here a reload cannot take the drive up again, nor start it over.
		if(liveState?.driving) storedWrite(liveState, {started: true});

		await rpc('start');
		announce('Go!');
		canvas.focus();
	}

	async function dismissAttempt()
	{
		stopClocks();

		// Leaving takes the car selection screen down with the rest.
		if(garage && !garage.done)
		{
			garage.done = true;
			closingGarage = true;
		}

		clearTimeout(liveState?.disconnectTimer);
		clearTimeout(liveState?.longStop);

		if(liveState) endSuddenDeath(liveState);

		retryFinish.hidden = true;
		live?.close();

		live = null;
		attempt = null;
		liveState = null;
		lastPoseKey = '';
		bar.hidden = true;
		// The next drive's bar starts empty, not on the last one's time.
		clock.textContent = '';
		await rpc('leave');
		frame.classList.remove('terrain-online-driving');
	}

	function showResult()
	{
		driveResults.replaceChildren();

		if(!run || !spec) return;

		const verdict = parent && verified
			? run.ticks<verified.ticks ? 'Faster' : run.ticks===verified.ticks ? 'Tie' : 'Behind'
			: 'Finished';

		const where = titled(descriptor(spec).split(' · ')[0]);

		const target = parent && verified ? ' · target ' + format(verified.ticks) : '';

		say(driveStatus, verdict + ' · ' + format(run.ticks) + target + ' · ' + where);

		const splits = el('details');
		splits.append(el('summary', 'Checkpoint splits'));
		const after = el('div');
		after.className = 'phonics-ui-row';

		for(const [i,s] of (run.splits??[]).entries())
		{
			const other = verified?.splits?.[i];

			splits.append(
				el(
					'p'
					, 'Lap ' + s.lap + ' · ' + format(s.time*60) + (other
						? ' · ' + ((s.time-other.time)>=0 ? '+' : '')
						+ (s.time-other.time).toFixed(2) + ' s'
						: ''
					)
				)
			);
		}

		driveResults.append(splits, after);

		if(!parent || (parentLoaded && run.ticks<verified.ticks))
		{
			const post = button(after, 'Post my ghost', async() => {
				if(!lobby.protocol.snapshot().connected) throw new Error('Sign in to the race room to post this run.');

				const record = await media.publish(spec, run, parent, descriptor(spec));

				post.remove();
				announce('Your ghost is posted. Anyone in the room can race it now.');
				list.value = record.event_id;
				await refresh();
				list.value = record.event_id;
			}, 'primary'
			);
		}

		button(after, 'Save recorded run', () => {
			const a = el('a');

			const url = URL.createObjectURL(new Blob([JSON.stringify({spec,run})], {type: 'application/json'}));
			a.href = url;
			a.download = 'terrain-circuit-race.json';
			a.click();

			setTimeout(() => URL.revokeObjectURL(url), 1000);
		}, 'small'
		);

		button(after, 'Race again', () => beginGhost(spec, parent, verified, ghostLane), 'small');
		syncResults();
	}

	async function exitDrive(withResult = false)
	{
		await dismissAttempt();
		await lobby.open();
		open = true;
		// The drive's countdown also went to the live race card, which has no race to tell of now.
		say(notice, '');

		// A solo or ghost drive came from the dialog, which comes back with how it went.
		openSolo();

		if(withResult) showResult(); else say(driveStatus, 'Returned from the drive.');
	}

	button(bar, 'Return to lobby', async() => {
		if(liveState)
		{
			await overlay.requestLeave();

			return;
		}

		await exitDrive(Boolean(run));
	});

	/**
	 * Race a recorded drive, or record one. A challenger starts in the lane beside the ghost's, so the two cars
	 * do not stand in one another; a new recording starts where a lone driver does.
	 * @param {string|null} lane The ghost's grid lane, or null for one that started in the middle.
	 */
	async function beginGhost(s, source, reference, lane = null)
	{
		driveResults.replaceChildren();
		say(driveStatus, '');
		driveHome = source ? 'ghost' : 'record';
		announce('Preparing starting grid…');

		spec = s;
		parent = source;
		verified = reference;
		ghostLane = lane;
		run = null;
		parentLoaded = Boolean(source&&reference);

		await rpc('prepare', {spec,lane: reference ? (lane === 'right' ? 'left' : 'right') : null});
		closeSolo();
		await lobby.close();
		attempt = 'ghost';
		localTick = 0;
		lastAt = 0;

		bar.hidden = false;
		frame.classList.add('terrain-online-driving');
		frame.querySelector('.terrain-panel').open = false;
		countdown(performance.now()+3000);
		startTimer = setTimeout(() => go().catch(e => announce(e.message)), 3000);
	}

	/**
	 * The circuit a challenge is recorded on: the one the player has open, or one the game comes with. Its race is
	 * built when the choice changes, so the card shows what will be raced before anything is pressed.
	 */
	const OPEN = 'open';
	let challenge = null, openCourse = 'unknown', circuitLoad = 0;

	/** The open circuit's race over the chosen laps, or over its own when 'As set' is chosen. */
	async function capture(laps = Number(lapsPick.value) || undefined)
	{
		return rpc('spec', laps === undefined ? {} : {laps});
	}

	function fillSources()
	{
		const keep = source.value;
		source.replaceChildren();

		const own = el(
			'option'
			, openCourse === 'none' ? 'The circuit I have open (none open)' : 'The circuit I have open'
		);

		own.value = OPEN;
		own.disabled = openCourse === 'none';
		source.append(own);

		for(const circuit of catalog?.circuits ?? [])
		{
			const option = el('option', circuit.name);
			option.value = circuit.id;
			source.append(option);
		}

		const usable = [...source.options].filter(option => !option.disabled);
		source.value = usable.some(option => option.value === keep) ? keep : usable[0]?.value ?? '';
	}

	/** Laps: 'As set' keeps a circuit's own, and an endless circuit, which has none, starts at three. */
	function fillLaps()
	{
		const keep = lapsPick.value;
		lapsPick.replaceChildren();
		const endless = source.value === OPEN && openCourse === 'endless';

		if(!endless)
		{
			const own = el('option', 'As set');
			own.value = '';
			lapsPick.append(own);
		}

		for(const laps of [1, 2, 3, 5, 10])
		{
			const option = el('option', laps + (laps === 1 ? ' lap' : ' laps'));
			option.value = String(laps);
			lapsPick.append(option);
		}

		lapsPick.value = [...lapsPick.options].some(option => option.value === keep) ? keep : endless ? '3' : '';
	}

	/**
	 * The open circuit's race, or null when nothing open can be raced. A circuit without a finish runs until the
	 * player stops, so its race takes the chosen laps instead of its own.
	 */
	async function openRace()
	{
		try
		{
			const s = await capture();

			if(openCourse === 'unknown') openCourse = 'finite';

			return s;
		}
		catch(error)
		{
			if(/finite race/.test(error.message) && openCourse !== 'endless')
			{
				openCourse = 'endless';
				fillLaps();

				return openRace();
			}

			if(!/road course|gate/.test(error.message)) throw error;

			openCourse = 'none';

			return null;
		}
	}

	/** Build the chosen circuit's race and show it. */
	async function loadChallenge()
	{
		const load = ++circuitLoad;
		challenge = null;
		record.disabled = true;
		say(circuitStatus, 'Loading the circuit…');

		try
		{
			let s;

			if(source.value === OPEN)
			{
				s = await openRace();

				// With no circuit open the game's own are offered, and the first of them shown.
				if(s === null)
				{
					fillSources();
					fillLaps();
					lapsPick.value = '';

					if(source.value === OPEN)
						throw new Error('There is no circuit to race. Build one in the Landscape Lab.');

					s = (await rpc('packaged', {circuit: source.value,laps: Number(lapsPick.value) || 0})).spec;
				}
			}
			else s = (await rpc('packaged', {circuit: source.value,laps: Number(lapsPick.value) || 0})).spec;

			if(load !== circuitLoad) return;

			challenge = s;

			const name = source.value === OPEN
				? null
				: catalog?.circuits.find(circuit => circuit.id === source.value)?.name;

			showCourse(s, name ?? 'Your circuit');

			const none = 'You have no circuit open, so here are the game\'s own. Build your own in the Landscape Lab.';

			say(circuitStatus, openCourse === 'none' ? none : '');
		}
		catch(error)
		{
			if(load === circuitLoad) say(circuitStatus, error.message);
		}

		// A newer choice that took over sets the button itself.
		if(load === circuitLoad) record.disabled = challenge === null;
	}

	/** Look again at the open circuit, which the player may have changed since the lobby last showed. */
	async function freshChallenge()
	{
		await known;

		if(openCourse !== 'none') openCourse = 'unknown';

		fillSources();
		fillLaps();
		await loadChallenge();
	}

	source.addEventListener('change', () => { fillLaps(); void loadChallenge(); }, {signal});
	lapsPick.addEventListener('change', () => void loadChallenge(), {signal});

	const record = button(actions, 'Start recording', async() => {
		if(source.value === OPEN) await loadChallenge();

		if(!challenge) throw new Error(circuitStatus.textContent || 'Choose a circuit first.');

		await beginGhost(challenge, null, null);
	}, 'primary'
	);

	record.disabled = true;

	async function refresh(more = false)
	{
		if(!lobby.protocol.snapshot().connected) return;

		say(ghostStatus, more ? 'Loading earlier ghosts…' : 'Loading the room\'s ghosts…');
		const page = await media.page(more ? nextPage : null), old = list.value;

		if(!more) entries.clear();

		for(const event of page.items) entries.set(event.event_id, event);
		nextPage = page.next;
		list.replaceChildren();

		for(const e of entries.values())
		{
			const where = titled(safeTitle(e.content.summary).split(' · ')[0]);
			const option = el('option', where + ' · ' + format(e.content.ticks) + ' · ' + who(e.sender));

			option.value = e.event_id;
			list.append(option);
		}

		if(!entries.size)
		{
			const none = el('option', 'No ghosts in this room yet');
			none.value = '';
			none.disabled = true;
			list.append(none);
		}

		moreButton.hidden = !nextPage;
		say(ghostStatus, entries.size ? '' : 'Record a challenge above and post it to be the first.');
		list.value = entries.has(old) ? old : entries.keys().next().value ?? '';
		syncGhost();

		if(list.value && selection?.item.event_id !== list.value) await previewGhost(list.value);
	}

	/** A driver's name as the lobby shows it. */
	const who = id => overlay.displayName?.(id) ?? id;

	let selection = null;
	const checkedParents = new Map();

	async function checkParent(item, id, ticks, seen = new Set())
	{
		const parentId = item.content.parent;

		if(!parentId) return item.event_id;

		if(seen.has(parentId) || seen.size >= 512) throw new Error('Invalid ghost ancestry.');

		seen.add(parentId);
		let record = checkedParents.get(parentId);

		if(!record)
		{
			const previous = await provider.roomEvent(parentId);

			if(previous.type !== ghostEvent || previous.content?.course !== id)
			throw new Error('Ghosts use different circuits.');

			const value = await media.ghost(previous);

			if(await specId(value.spec) !== id) throw new Error('The parent circuit differs.');

			const result = await rpc('verify', {spec: value.spec,run: value.run});

			if(result.ticks !== previous.content.ticks) throw new Error('Invalid parent time.');

			const root = await checkParent(previous, id, result.ticks, seen);
			record = {id,ticks: result.ticks,root};
			checkedParents.set(parentId, record);
		}

		if(record.id !== id || item.content.root !== record.root || ticks >= record.ticks)
			throw new Error('The recorded run did not beat its parent on the same circuit.');

		return record.root;
	}

	/** Fetch a ghost and show its route and who drove it. Its drive is checked when it is raced. */
	async function previewGhost(key)
	{
		selection = null;
		syncGhost();
		const item = entries.get(key)??await provider.roomEvent(key);

		if(item.type!==ghostEvent || !item.content?.media) throw new Error('This ghost was removed or is unavailable.');

		say(ghostStatus, 'Downloading the ghost…');
		restoreButton.hidden = true;
		let bundle;

		try
		{
			bundle = await media.ghost(item);
		}
		catch(error)
		{
			if(error.status===404 && list.value===key) restoreButton.hidden = false;

			throw error;
		}

		const id = await specId(bundle.spec);

		if(id!==item.content.course || bundle.run?.ticks!==item.content.ticks)
		throw new Error('The ghost and its room record disagree.');

		if(list.value !== key) return;

		selection = {item,spec: bundle.spec,run: bundle.run,verified: null,lane: bundle.run?.lane ?? null};
		ghostCourse.hidden = false;
		mapCourse(ghostChart, bundle.spec);
		const [land, ...about] = descriptor(bundle.spec).split(' · ');

		ghostFacts.textContent = 'Driven by ' + who(item.sender) + ' in ' + format(item.content.ticks) + ' · '
			+ [titled(land), ...about].join(' · ');

		say(ghostStatus, '');
		syncGhost();
	}

	/** Replay the chosen ghost's drive here, and the drives it beat, before racing it. */
	async function verifyGhost()
	{
		const {item,spec: s,run: drive} = selection;
		say(ghostStatus, 'Checking the recorded drive…');
		cancelCheck.hidden = Boolean(liveState);

		try
		{
			const derived = await rpc('verify', {spec: s,run: drive});

			await checkParent(item, item.content.course, derived.ticks);

			if(selection?.item === item) selection.verified = derived;
		}
		finally
		{
			cancelCheck.hidden = true;
		}
	}

	/**
	 * Race and Copy link need a ghost. The dialog's button waits for sign-in: before it, the lobby's one action is
	 * signing in, and solo races are on the front menu.
	 */
	function syncGhost()
	{
		const connected = lobby.protocol.snapshot().connected;
		recordButton.hidden = ghostButton.hidden = !connected;
		raceGhost.disabled = copyLink.disabled = !list.value;

		if(!selection)
		{
			ghostCourse.hidden = true;
			ghostFacts.textContent = '';
		}
	}

	list.addEventListener('change', () => {
		zoneStatus = ghostStatus;

		void previewGhost(list.value).catch(error => say(ghostStatus, error.message)).finally(
			() => { zoneStatus = null; }
		);
	}, {signal});

	const raceGhost = button(ghostActions, 'Race ghost', async() => {
		if(!list.value) throw new Error('Choose a ghost first.');

		if(selection?.item.event_id !== list.value) await previewGhost(list.value);

		if(!selection) return;

		if(!selection.verified) await verifyGhost();

		if(selection.verified) await beginGhost(selection.spec, selection.item, selection.verified, selection.lane);
	}, 'primary'
	);

	const copyLink = button(ghostActions, 'Copy link', async() => {
		if(!list.value) throw new Error('Choose a ghost first.');

		const url = new URL(location.href);
		url.hash = new URLSearchParams({'terrain-ghost': list.value}).toString();
		await navigator.clipboard.writeText(url.href);
		say(ghostStatus, 'Link copied. Anyone who opens it can race this ghost.');
	}, 'small'
	);

	button(ghostActions, 'Refresh', () => refresh(), 'small quiet');
	const moreButton = button(ghostActions, 'Earlier ghosts', () => refresh(true), 'small quiet');
	moreButton.hidden = true;
	let repairing = null;

	const restoreButton = button(ghostActions, 'Restore missing media', () => {
		repairing = list.value;
		file.click();
	}, 'small'
	);

	restoreButton.hidden = true;
	const cancelCheck = button(ghostActions, 'Stop checking', () => rpc('cancel'), 'small');
	cancelCheck.hidden = true;
	syncGhost();

	const file = el('input');
	file.type = 'file';
	file.accept = 'application/json,.json';
	file.hidden = true;
	recording.body.append(file);
	button(actions, 'Open saved run', () => {repairing = null;file.click();}, 'quiet');

	file.addEventListener('change', async() => {
		// A saved run is checked and shown as a drive. Restoring a ghost's media belongs with the ghosts.
		zoneStatus = repairing ? ghostStatus : driveStatus;

		if(!repairing)
		{
			driveHome = 'record';
			openSolo('record');
		}

		try
		{
			const f = file.files[0];

			if(!f || f.size>12*1024*1024) throw new Error('Choose a race file under 12 MiB.');

			const data = JSON.parse(await f.text());
			await specId(data.spec);

			if(repairing)
			{
				const target = entries.get(repairing)??await provider.roomEvent(repairing);
				await media.restore(target, data.spec, data.run);
				await previewGhost(repairing);

				return;
			}

			announce('Checking the saved run…');

			const result = await rpc('verify', data);

			spec = data.spec;
			run = {...data.run,splits: result.splits};

			parent = null;
			verified = null;
			parentLoaded = false;

			zoneStatus = null;
			showResult();
		}
		catch(e)
		{
			announce(e.message);
		}
		finally
		{
			zoneStatus = null;
			// Clearing the picker lets the player retry the same file after a failed verification.
			file.value = '';
			repairing = null;
		}
	}, {signal});

	const has = (state, player, index = state.round) => state.entries.some(
		entry => entry.round === index && entry.actor === player
	);

	const opponent = state => state.detail.players.find(id => id !== state.detail.localPlayer);

	/** The host starts in the left lane and the guest in the right. A spectator does not drive. */
	const laneOf = detail => {
		if(detail.role !== 'player') return null;

		return detail.localPlayer === detail.players[0] ? 'left' : 'right';
	};

	/** How each driver's car looks, by Matrix ID, as their games last said. */
	const looks = new Map;

	/**
	 * The car selection screen before a match, while the course loads and the drivers connect behind it: each
	 * driver's side, their names, when it closes, and whether it has.
	 */
	let garage = null, garageKey = '', lookKey = '';

	function openGarage(detail)
	{
		looks.clear();

		garage = {
			root: detail.root
			, players: detail.players
			, side: laneOf(detail)
			, names: detail.players.map(id => overlay.displayName?.(id) ?? id)
			, closes: performance.now() + series.GARAGE
			, done: false
		};
	}

	/** Take the screen down and, once the grid is set, let the start be agreed. */
	function closeGarage()
	{
		if(!garage || garage.done) return;

		garage.done = true;
		const state = liveState;

		if(state?.detail.root !== garage.root) return;

		state.picked = true;

		if(state.gridReady) live?.arm(state.round, state.driving);
	}

	/** Whether every driver has chosen, which ends the screen before its time. */
	const bothChosen = () => garage.players.every(id => looks.get(id)?.ready);


	/** Where a table stands, as the bar shows it: "Race 2 of 3 · 1–0" with the local driver's wins first. */
	function heading(state)
	{
		if(state.length === 1) return 'Race';

		const wins = series.standing(state.detail.players, state.entries, state.length).wins;

		if(state.detail.localPlayer === state.detail.players[1]) wins.reverse();

		return 'Race ' + (state.round+1) + ' of ' + state.length + ' · ' + wins.join('–');
	}

	/** Identify each race of a table without building it. Both drivers must reach the same identities. */
	async function tableRaces(settings)
	{
		const races = [];

		for(const circuit of series.circuits(settings))
		{
			if(circuit === series.CURRENT)
			{
				const {course,laps} = settings.current;

				races.push({circuit,id: course,laps,title: 'the host\'s circuit'});

				continue;
			}

			// A packaged circuit is the same file in both builds, so its digest and the laps identify the race.
			const {source,laps} = await rpc('packaged-id', {circuit,laps: settings.laps});

			races.push({
				circuit
				, laps
				, id: await hashOf(['packaged',circuit,source,laps])
				, title: catalog?.circuits.find(entry => entry.id === circuit)?.name ?? circuit
			});
		}

		return races;
	}

	/** Build one race of a table: the host's own circuit from the room's media, a packaged one from this build. */
	async function raceSpec(state, index)
	{
		const race = state.races[index];

		if(!race.spec)
		{
			if(race.circuit === series.CURRENT)
			{
				const shared = await media.get(state.detail.settings.current.ref);

				if(await specId(shared) !== race.id || shared.laps !== race.laps)
					throw new Error('The shared course digest differs.');

				race.spec = shared;
			}
			else race.spec = (await rpc('packaged', {circuit: race.circuit,laps: race.laps})).spec;
		}

		return race.spec;
	}

	/** Take the countdown down. The wait for the other driver's result, if one is running, goes on. */
	function endSuddenDeath(state)
	{
		clearTimeout(state.countdown?.timer);
		state.countdown = null;
	}

	/**
	 * Once one driver has finished, the other has a fixed time to finish too. Both see the countdown.
	 * @param {object} state The live table.
	 * @param {boolean} mine Whether the countdown is against the local driver.
	 */
	function suddenDeath(state, mine)
	{
		if(state.countdown || state.detail.role !== 'player') return;

		const expire = () => {
			if(liveState !== state || !state.countdown) return;

			state.countdown = null;

			// The drive ends here without a finish. PHP reports that, and the result goes out as any other.
			if(mine && !run && !state.pending)
				void rpc('retire', {reason: 'Out of time.'}).catch(error => announce(error.message));
		};

		const at = performance.now() + series.SUDDEN_DEATH;

		state.countdown = {at,mine,timer: setTimeout(expire, series.SUDDEN_DEATH)};
	}

	/**
	 * A driver who has finished waits for the other's result: a finish, or word that they did not. The wait ends
	 * after the countdown, a margin, and as long again as this driver's race took, which covers the replay the
	 * other driver's game must make of it before it may send its own result.
	 */
	function awaitResult(state)
	{
		const index = state.round, peer = opponent(state);
		const wait = series.SUDDEN_DEATH + series.RESULT_GRACE + (run?.ticks ?? 0) / 60 * 1000;

		const expired = () => {
			if(liveState !== state || state.round !== index || has(state, peer)) return;

			// This driver's own result is still on its way, or the other's has arrived and is being checked.
			if(state.turn !== peer || state.receiving)
			{
				state.longStop = setTimeout(expired, series.RESULT_GRACE);

				return;
			}

			port.dispute('The other driver sent no result in time.');
		};

		clearTimeout(state.longStop);
		state.longStop = setTimeout(expired, wait);
	}

	/**
	 * The other driver has finished this race, by their car's own report or by their verified result.
	 * @param {object} state The live table.
	 * @param {number|null} claimed The finish time their car reported, which their result must then match.
	 */
	function peerFinished(state, claimed = null)
	{
		if(!state || state.detail.role !== 'player' || state.peerDone) return;

		state.peerDone = true;
		state.claim = claimed;

		if(state.driving && !run && !state.pending) suddenDeath(state, true);
		else endSuddenDeath(state);
	}

	async function tryFinish()
	{
		const state = liveState, entry = state?.pending;

		// The room takes a result only once the one before it is settled, which the confirmation reports.
		if(!state || !entry || state.submitted || entry.round !== series.round(state.entries)
			|| state.turn !== state.detail.localPlayer || state.confirmed !== state.entries.length
		) return;

		// A result is a finish to replay, or word that the driver did not finish.
		const result = entry.dnf === undefined ? {media: entry.media} : {dnf: entry.dnf};

		state.submitted = true;

		try
		{
			await port.submitAction({type: 'race-finish',round: entry.round,...result}, state.hash);
		}
		catch(e)
		{
			state.submitted = false;
			throw e;
		}
	}

	/** Take one driver's result for the race the table is on: a finish to replay, or word that they did not. */
	async function applyFinish(action, report)
	{
		const state = liveState, entry = action.action;
		const index = state ? series.round(state.entries) : 0;

		if(!state || !state.detail.players.includes(action.actor) || action.actor !== state.turn
			|| index >= state.length || has(state, action.actor, index) || entry?.round !== index
			|| action.sequence !== state.entries.length+1 || action.pre_hash !== state.hash
		)
		throw new Error('Unexpected race finish.');

		const local = action.actor === state.detail.localPlayer;
		let ticks = null, splits = [];

		state.receiving = !local;

		try
		{
			if(entry.dnf !== undefined)
			{
				if(typeof entry.dnf !== 'string' || entry.media !== undefined) throw new Error('Invalid race result.');
			}
			else
			{
				const result = await media.get(entry.media);

				if((result.run?.lane ?? null) !== (action.actor === state.detail.players[0] ? 'left' : 'right'))
					throw new Error('The finish started from the other driver\'s place on the grid.');

				if(result.course !== state.races[index].id || result.race !== state.detail.root
					|| (result.round ?? 0) !== index
				)
				throw new Error('Finish belongs to another race.');

				announce('Verifying finish from ' + action.actor + '…');

				const observed = live?.round === index ? live.inputs.get(action.actor) : null;

				if(observed && !result.run?.inputs?.startsWith(observed))
					throw new Error('The finish differs from the inputs received during this race.');

				const checked = await rpc('verify', {spec: await raceSpec(state, index),run: result.run});

				// A finish the car announced started this driver's countdown, so the result must be that finish.
				if(!local && state.round === index && state.claim !== null && checked.ticks !== state.claim)
					throw new Error('The finish differs from the time shown during the race.');

				ticks = checked.ticks;
				splits = checked.splits;
			}
		}
		finally
		{
			state.receiving = false;
		}

		state.entries.push({actor: action.actor,round: index,ticks});
		state.results.push({actor: action.actor,round: index,ticks,splits,dnf: entry.dnf ?? null});
		const [a,b] = state.detail.players;
		state.turn = action.actor === a ? b : a;
		state.hash = await hashOf([state.id,...state.entries.map(known => [known.actor,known.round,known.ticks])]);

		if(local)
		{
			state.pending = null;
			state.submitted = false;
		}
		else
		{
			clearTimeout(state.disconnectTimer);

			if(report && ticks !== null && state.round === index) peerFinished(state, state.claim);
		}

		const table = series.standing(state.detail.players, state.entries, state.length);

		// A decided table keeps nothing in the driver's browser, from the moment the result is known.
		if(table.over) storedClear(state);

		if(series.round(state.entries) !== index)
		{
			// Both results are in. The countdown and the wait for a result end with the race.
			endSuddenDeath(state);
			clearTimeout(state.longStop);

			const row = table.rounds[index];
			const verdict = row.winner ? row.winner + ' wins' : row.times.includes(null) ? 'No finisher' : 'Tie';
			const times = row.times.map(time => time === null ? 'DNF' : format(time)).join(' / ');

			// In a match the result stays up while the next race loads.
			state.lastResult = (state.length > 1 ? 'Race ' + (index+1) + ' · ' : '') + verdict + ' · ' + times;
			announce(state.lastResult);
		}

		if(report && state.detail.role === 'player')
		{
			await port.reportSettled({
				sequence: action.sequence
				, hash: state.hash
				, nextActor: state.turn
				, outcome: table.outcome
			});
		}
	}

	function launchLinks(state)
	{
		const over = series.standing(state.detail.players, state.entries, state.length).over;

		if(live || liveState !== state || over) return;

		live = new LiveCircuit(
			lobby
			, state.detail
			, {
				notice: announce

				// Once both results are in the drivers' games close their links, and the closing is no news.
				, error: message => {
					if(!series.standing(state.detail.players, state.entries, state.length).over) announce(message);
				}

				, countdown
				, go: () => go().catch(e => announce(e.message))

				// Each driver's car as they chose it, for the selection screen and the race.
				, look: (id, look) => looks.set(id, look)

				, disconnect: () => {
					const peer = opponent(state);

					if(state.detail.role !== 'player' || has(state, peer)) return;

					announce('Peer disconnected. Waiting for a finish or reconnection…');
					clearTimeout(state.disconnectTimer);

					state.disconnectTimer = setTimeout(() => {
						// A driver who came back is racing again, however long the rest of their lap takes.
						if(liveState === state && !has(state, peer) && !state.receiving && !live?.links.get(peer)?.open)
						port.dispute('Peer disconnected before a verifiable finish arrived.');
					}, 30000
					);
				}
			}
		);

		if(myLook) live.setLook(myLook);

		if(state.picked && state.gridReady) live.arm(state.round, state.driving);

		void live.start().catch(e => announce(e.message));
	}

	/** Load one race of the table and put the local driver on its grid, or pick up what a reload left of it. */
	async function beginRound(state, index)
	{
		stopClocks();
		endSuddenDeath(state);
		clearTimeout(state.longStop);
		clearTimeout(state.disconnectTimer);
		Object.assign(state, {round: index,pending: null,submitted: false,claim: null,peerDone: false,driving: false});
		state.gridReady = false;

		run = null;
		publishRef = null;
		parent = null;
		verified = null;
		lastPoseKey = '';
		localTick = 0;
		lastAt = 0;
		retryFinish.hidden = true;

		const race = state.races[index];
		const before = state.lastResult ? state.lastResult + ' · ' : '';

		announce(before + heading(state) + ' · loading ' + race.title + '…');
		spec = await raceSpec(state, index);
		showCourse(spec);
		frame.querySelector('.terrain-panel').open = false;
		await rpc('prepare', {spec,lane: laneOf(state.detail)});

		if(liveState !== state) return;

		let waiting = 'Waiting for the start…';

		if(state.detail.role === 'player')
		{
			const saved = has(state, state.detail.localPlayer) ? null : storedRead(state, index);

			if(has(state, state.detail.localPlayer))
				waiting = 'Your result is on the table. Waiting for the other driver…';
			else if(saved?.run)
			{
				// The page closed after the finish. The drive is checked again and sent.
				run = saved.run;
				await rpc('verify', {spec,run});
				waiting = 'Sending the drive you finished…';
				void submitDrive(state);
			}
			else if(saved)
			{
				// The page closed during the drive, which cannot be taken up again or started over.
				state.pending = {round: index,dnf: saved.dnf ?? 'The page closed during the drive.'};
				waiting = 'This race counts as not finished. Waiting for the other driver…';
				void enqueue(tryFinish);
			}
			else state.driving = true;
		}
		else waiting = 'Watching.';

		announce(before + heading(state) + ' · ' + race.title + ' · ' + waiting);

		state.gridReady = true;

		if(!live) launchLinks(state);
		else if(state.picked) live.arm(index, state.driving);
	}

	async function openTable(detail)
	{
		// Cars are chosen once a match, as it starts. A table already under way goes straight to its grid.
		if(!detail.sequence) openGarage(detail);

		await known;
		announce('Preparing the race…');

		const issue = series.problem(detail.settings, catalog);

		if(issue) throw new Error(issue);

		const races = await tableRaces(detail.settings);

		const id = await hashOf([series.VERSION,...races.map(race => race.id)]);

		// What the table has agreed so far, then where this driver stands in the race it is on.
		const state = liveState = {
			detail
			, races
			, length: races.length
			, id
			, hash: id
			, entries: []
			, results: []
			, turn: detail.breaker
			, confirmed: detail.sequence

			, round: 0
			, submitted: false
			, pending: null
			, claim: null
			, peerDone: false
			, driving: false
			, receiving: false
			, countdown: null
		};

		// Whether the drivers have chosen their cars, and whether this driver's car stands on the grid.
		state.picked = !garage || garage.root !== detail.root || garage.done;
		state.gridReady = false;

		for(const event of detail.history??[]) await applyFinish(event, false);

		if(detail.sequence!==state.entries.length || (detail.sequence && detail.hash!==state.hash))
		throw new Error('The race history differs.');

		attempt = detail.role==='player' ? 'live' : 'spectator';
		bar.hidden = false;

		if(series.standing(detail.players, state.entries, state.length).over)
		{
			announce('This race has finished.');

			return;
		}

		// The drivers connect while they choose their cars. The start is agreed once both have chosen.
		launchLinks(state);
		await beginRound(state, series.round(state.entries));

		if(detail.role==='player') await port.reportReady(state.id);
	}

	port = lobby.attachGame({
		settingsForm: async() => {
			await known;

			if(!catalog) throw new Error('The game is still loading. Try again in a moment.');

			let current = null;

			try
			{
				const s = await rpc('spec'), id = await specId(s);
				showCourse(s, 'Your circuit');
				announce('Uploading your circuit for the other driver…');
				current = {course: id,ref: await media.put(s),summary: descriptor(s),laps: s.laps};
				announce('Choose the match and its circuits.');
			}
			catch(error)
			{
				// Without a circuit of the host's own the table can still race the packaged ones.
				announce('The landscape you have open cannot be raced online: ' + error.message);
			}

			return series.form({catalog,current,remembered});
		}

		, settingsChosen: settings => { remembered = settings; }
		, describeSettings: v => series.describe(v, catalog)
		, validSettings: v => series.problem(v, catalog) ?? true

		, start: detail => enqueue(async() => {
			await dismissAttempt();

			try
			{
				await openTable(detail);
			}
			catch(error)
			{
				// A table this build cannot set up must not keep the other driver waiting at it. One with results
				// already agreed is disputed instead, below, as any broken transcript is.
				if(detail.role==='player' && !detail.sequence)
				{
					liveState = null;
					await port.resign('Could not start the race: ' + error.message).catch(() => {});
				}

				throw error;
			}
		})
		, action: action => enqueue(() => applyFinish(action, true))
		, confirmed: confirmation => enqueue(async() => {
			const state = liveState;

			if(!state) return;

			if(confirmation.hash!==state.hash) throw new Error('The verified finish hashes differ.');

			state.confirmed = confirmation.sequence;

			if(confirmation.outcome) return;

			const index = series.round(state.entries);

			if(index !== state.round) await beginRound(state, index);
			else
			{
				launchLinks(state);
				await tryFinish();
			}
		})
		, stop: outcome => enqueue(async() => {
			const state = liveState;

			if(!state) return;

			await dismissAttempt();
			storedClear(state);

			if(outcome.rounds)
			{
				// The room retains the completed seat until the client explicitly returns to the lobby.
				if(lobby.protocol.selected === state.detail.root) await port.leave();

				const time = ticks => ticks === null ? 'DNF' : format(ticks);

				const match = state.length > 1;
				const won = outcome.winner ? outcome.winner + (match ? ' wins the match' : ' wins') : null;
				const score = match ? outcome.wins.join('–') : outcome.rounds[0].map(time).join(' / ');

				announce((won ?? (match ? 'Match tied' : outcome.reason)) + ' · ' + score);

				results.replaceChildren();

				for(const result of state.results)
				{
					const panel = el('details');

					const race = 'Race ' + (result.round+1) + ' · ' + state.races[result.round].title + ' · ';

					panel.append(el('summary', (match ? race : '') + result.actor + ' · ' + time(result.ticks)));

					if(result.dnf !== null) panel.append(el('p', result.dnf));

					for(const split of result.splits)
					panel.append(el('p', 'Lap ' + split.lap + ' · ' + format(split.time*60)));
					results.append(panel);
				}

				if(state.detail.role==='player')
				{
					button(results, 'Rematch', () => lobby.protocol.create({
						target: opponent(state)
						, settings: state.detail.settings
					}));
				}
			}
			else
			{
				// Nothing to tell a driver who left. The others hear who left, and who wins by it.
				const me = state.detail.localPlayer;
				const gone = outcome.loser ?? state.detail.players.find(player => player !== outcome.winner);

				results.replaceChildren();

				const wins = outcome.winner === me ? 'you win' : outcome.winner + ' wins';
				const winner = outcome.winner ? ' · ' + wins : '';
				const reason = String(outcome.reason ?? '');

				if(reason === 'left' && gone === me) say(notice, '');
				else if(reason === 'left') announce(gone + ' left the race' + winner);
				else if(reason === 'timeout') announce(gone + ' ran out of time' + winner);
				else announce(reason ? reason[0].toUpperCase() + reason.slice(1) : 'Race ended.');
			}
		})
	});

	async function submitDrive(state)
	{
		retryFinish.hidden = true;
		const index = state.round;

		try
		{
			const ref = publishRef
				?? await media.put({race: state.detail.root,course: state.races[index].id,round: index,run});

			if(state !== liveState || state.round !== index) return;

			publishRef = ref;
			state.pending = {round: index,media: ref};
			await enqueue(tryFinish);
		}
		catch(error)
		{
			if(state!==liveState) return;

			retryFinish.hidden = false;
			announce(error.message);
		}
	}

	const retryFinish = button(bar, 'Retry finish', () => submitDrive(liveState));
	retryFinish.hidden = true;

	module.terrainRaceFrame = json => {
		const frame = JSON.parse(json);

		// How the local driver's car looks, for the other driver and spectators to draw, with whether it is chosen.
		if(frame.look)
		{
			myLook = frame.look;

			if(liveState?.detail.role === 'player') looks.set(liveState.detail.localPlayer, myLook);
			else if(garage?.side) looks.set(garage.players[garage.side === 'left' ? 0 : 1], myLook);

			live?.setLook(myLook);

			return;
		}

		if(!attempt) return;

		localTick = frame.tick;
		lastAt = performance.now();

		try { live?.frame(frame); } catch(error) { announce(error.message); }

		const comparison = verified?.splits?.[frame.split?.index];
		const delta = comparison ? frame.split.at-comparison.at : null;

		clock.textContent = (delta === null
			? ''
			: (delta >= 0
				? '+'
				: ''
			) + delta.toFixed(2) + ' s · '
		) + format(frame.tick)+(parent && verified
			? ' / ' + format(verified.ticks)
			: ''
		);

		// A match shows which race this is and the score, ahead of the clock.
		if(liveState?.length > 1) clock.textContent = heading(liveState) + ' · ' + clock.textContent;

		if(frame.dnf)
		{
			announce(frame.dnf);

			if(liveState)
			{
				// In a live race a drive that does not finish is a result like any other, and loses that race.
				const state = liveState;

				endSuddenDeath(state);
				storedWrite(state, {dnf: frame.dnf});
				state.pending = {round: state.round,dnf: frame.dnf};
				void enqueue(tryFinish);
			}

			return;
		}

		if(!frame.run) return;

		run = frame.run;

		if(liveState)
		{
			const state = liveState;

			storedWrite(state, {run});

			announce('Finished · ' + format(run.ticks) + ' · submitting drive…');

			// The first driver home starts the other's countdown. The second ends it.
			if(state.peerDone || has(state, opponent(state))) endSuddenDeath(state);
			else suddenDeath(state, false);

			awaitResult(state);
			void submitDrive(state);
		}
		else void exitDrive(true).catch(e => announce(e.message));
	};

	module.terrainRaceInput = () => {
		const command = commands.shift();
		let packet = command ? {onlineCommand: command} : null;

		if(countdownAt !== null)
		{
			const beat = Math.min(3, Math.max(1, Math.ceil((countdownAt-performance.now())/1000)));

			if(beat !== lastBeat)
			{
				packet ??= {};
				packet.onlineCountdown = lastBeat = beat;
				// In a match the race before's result stays up through the next countdown.
				const before = liveState?.length > 1 && liveState.lastResult ? liveState.lastResult + ' · ' : '';
				notice.textContent = before + 'Ready ' + beat;
				syncResults();
			}
		}

		if(lobbyOpened)
		{
			// The front menu, if it is up, steps aside for a lobby it did not open itself.
			packet ??= {};
			packet.onlineOpen = true;
			lobbyOpened = false;
		}

		// The countdown that follows the first finish is drawn by the game, a whole second at a time.
		const left = liveState?.countdown
			? Math.max(1, Math.ceil((liveState.countdown.at-performance.now())/1000))
			: lastDeath === null ? null : 0;

		if(left !== null && left !== lastDeath)
		{
			packet ??= {};
			packet.onlineSuddenDeath = left;
			lastDeath = left || null;
		}

		if(garage && !garage.done && (bothChosen() || performance.now() >= garage.closes)) closeGarage();

		if(closingGarage || (garage?.done && garageKey))
		{
			packet ??= {};
			packet.onlineGarage = null;
			garageKey = '';
			closingGarage = false;
		}
		else if(garage && !garage.done)
		{
			// The other side's choices. The local driver's own is the game's to show.
			const picks = {};

			for(const [index, side] of ['left', 'right'].entries())
				if(side !== garage.side) picks[side] = looks.get(garage.players[index]) ?? null;

			const shown = {
				side: garage.side
				, names: garage.names
				, seconds: Math.max(0, Math.ceil((garage.closes - performance.now())/1000))
				, picks
			};

			const key = JSON.stringify(shown);

			if(key !== garageKey)
			{
				packet ??= {};
				packet.onlineGarage = shown;
				garageKey = key;
			}
		}

		// Each driver is drawn in the car they chose. A spectator follows the host and sees the guest as the rival.
		if(liveState)
		{
			const [host, guest] = liveState.detail.players;
			const spectating = liveState.detail.role !== 'player';
			const rivalLook = looks.get(spectating ? guest : opponent(liveState)) ?? null;
			const followLook = spectating ? looks.get(host) ?? null : undefined;
			const key = JSON.stringify([rivalLook, followLook]);

			if(key !== lookKey)
			{
				packet ??= {};
				packet.onlineRivalLook = rivalLook;

				if(spectating) packet.onlineFollowLook = followLook;

				lookKey = key;
			}
		}

		if(attempt)
		{
			const local = localTick+(lastAt ? Math.min(6, (performance.now()-lastAt)*.06) : 0);
			const follow = attempt === 'spectator' ? live?.view(live.table.players[0]) : null;
			const rival = attempt === 'spectator' ? live?.table.players[1] : live?.peer;
			const pose = live
				? live.view(rival)
				: verified ? ghostAt(verified.poses, local) : null;

			const rivalLeg = live ? live.mapLeg(rival) : verified ? ghostMapLeg(verified, local) : null;
			const followLeg = follow ? live.mapLeg(live.table.players[0]) : null;
			const key = JSON.stringify([pose,follow,rivalLeg,followLeg]);

			// The other driver's car says when it has finished, ahead of the result that proves it. Between the races
			// of a match the link still holds the race before's poses until it is armed for the next.
			if(attempt === 'live' && live?.round === liveState?.round && rivalLeg?.[0] === 2)
				peerFinished(liveState, -rivalLeg[1]);

			if(key!==lastPoseKey)
			{
				packet ??= {};
				packet.onlineRival = pose;
				packet.onlineRivalLeg = rivalLeg;

				if(follow) Object.assign(packet, {onlineFollow: follow, onlineFollowLeg: followLeg});

				lastPoseKey = key;
			}
		}

		return packet;
	};

	let loaded = false;

	const entered = () => {
		if(open && !loaded && lobby.protocol.snapshot().connected)
		{
			loaded = true;

			void refresh().then(async() => {
				const key = new URLSearchParams(location.hash.slice(1)).get('terrain-ghost');

				if(!key) return;

				if(!entries.has(key))
				{
					const item = await provider.roomEvent(key);

					if(item.type!==ghostEvent) throw new Error('The linked ghost is unavailable.');

					entries.set(key, item);
					const opt = el('option', 'Linked ghost · ' + item.sender);
					opt.value = key;
					list.append(opt);
				}

				list.value = key;
				await previewGhost(key);
			}).catch(e => announce(e.message));
		} };

	function offerPreviews()
	{
		const snapshot = lobby.protocol.snapshot();
		const tables = snapshot.tables.filter(t => t.root!==snapshot.selected);

		for(const [index,row] of Array.from(overlay.tableList.children).entries())
		{
			const table = tables[index];

			if(!table || series.problem(table.settings, catalog) !== null || row.querySelector('[data-course-preview]'))
				continue;

			const previewButton = button(row, 'Preview course', async() => {
				const first = series.circuits(table.settings)[0];
				let s;

				announce('Loading course from ' + table.host + '…');

				if(first === series.CURRENT)
				{
					s = await media.get(table.settings.current.ref);

					if(await specId(s)!==table.settings.current.course)
						throw new Error('The advertised circuit differs.');
				}
				else s = (await rpc('packaged', {circuit: first,laps: table.settings.laps})).spec;

				showCourse(s);
				const offer = series.describe(table.settings, catalog);

				announce('Hosted by ' + table.host + ' · ' + offer + ' · select Join when ready.');
			});

			previewButton.dataset.coursePreview = '';
		}
	}

	lobby.protocol.addEventListener('change', () => {syncGhost();entered();queueMicrotask(offerPreviews);}, {signal});

	lobby.protocol.addEventListener(
		'closed'
		, () => {
			open = false;
			closeSolo();
			clearInterval(padTimer);
			padTimer = null;

			if(!attempt) frame.querySelector('[data-online-race]')?.focus();
		}
		, {signal}
	);

	const openRoom = async() => {
		open = true;
		lobbyOpened = true;
		padTimer ??= setInterval(padFocus, 100);

		// The record dialog's circuit loads either way, ready for when the player signs in.
		void freshChallenge();

		try
		{
			await lobby.open();
			syncGhost();
			entered();
		}
		catch(error)
		{
			// Signed out, the lobby's own card asks the player to sign in.
			if(lobby.protocol.snapshot().connected) announce(error.message);
		}
	};

	const padFocus = () => {
		if(!open || !overlay.root.classList.contains('is-open') || overlay.root.classList.contains('has-game'))
			return;

		const pad = [...(navigator.getGamepads?.() ?? [])].find(Boolean);

		if(!pad) return;

		const code = [12,13,14,15,0,1].find(i => pad.buttons[i]?.pressed);

		if(code === heldButton) return;

		heldButton = code;

		if(code === undefined) return;

		const scope = overlay.root.querySelector('dialog[open], [role="dialog"]') ?? overlay.root;

		const items = [...scope.querySelectorAll(
			'button:not(:disabled),input:not(:disabled),select:not(:disabled),a[href]'
		)]
			.filter(e => e.getClientRects().length && e.type !== 'file');

		const active = document.activeElement;

		if(code === 0)
		{
			if(items.includes(active)) active.click();

			return;
		}

		if(code === 1)
		{
			void overlay.requestLeave({close: true});

			return;
		}

		if(active instanceof HTMLSelectElement && [14,15].includes(code))
		{
			active.selectedIndex = Math.max(
				0
				, Math.min(active.options.length-1, active.selectedIndex+(code===15 ? 1 : -1))
			);

			active.dispatchEvent(new Event('change', {bubbles: true}));

			return;
		}

		if(items.length)
		items[(items.indexOf(active) + ([12,14].includes(code) ? -1 : 1) + items.length)%items.length].focus();
	};

	let heldButton, padTimer;

	module.terrainRaceLobby = openRoom;
	frame.querySelector('[data-online-race]').addEventListener('click', openRoom, {signal});

	if(new URLSearchParams(location.hash.slice(1)).has('terrain-ghost')
		|| new URLSearchParams(location.hash.slice(1)).has('phonics-game')
	)
		void openRoom();

	return () => {
		disposed = true;
		clearInterval(padTimer);
		stopClocks();
		clearTimeout(liveState?.disconnectTimer);
		retryFinish.hidden = true;
		live?.close();

		recording.dialog.remove();
		racing.dialog.remove();
		liveCard.remove();
		style.remove();
		raceButtons.replaceWith(...[overlay.openButton].filter(Boolean));
		bar.remove();

		for(const req of pending.values()) req.reject(new Error('The game closed.'));
		pending.clear();

		for(const key of ['terrainRaceInput','terrainRaceReply','terrainRaceFrame','terrainRaceLobby'])
		delete module[key];
	};
}
