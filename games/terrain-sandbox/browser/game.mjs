// Internal terrain coordinates and saved files use SI. These conversions apply at the UI boundary.
const FOOT = .3048, YARD = 3 * FOOT, MILE = 5280 * FOOT, MPH = .44704, KNOT = 1852 / 3600;
const metricPerUnit = {
	ft: FOOT
	, mi: MILE
	, acres: 43560*FOOT*FOOT

	, gradeCostAt20: .25
	, mph: MPH
	, kts: KNOT
	, cyclesPerMile: 1/MILE
	, densityPerMile: 1000/MILE
};

const exactValues = new WeakMap();
const fieldBounds = new WeakMap();

function distanceLabel(meters, digits = 1)
{
	return Math.abs(meters) < MILE/4 ? Math.round(meters/FOOT) + ' ft' : (meters/MILE).toFixed(digits) + ' mi';
}

function rangeYards(meters)
{
	return Math.round(meters/YARD) + ' yd';
}

function displayNumber(value, unit)
{
	return Number((value / metricPerUnit[unit]).toPrecision(7));
}

function circuitDisplay(value, unit)
{
	return Number(displayNumber(value, unit).toFixed(2));
}

// Give native keyboard and spinner controls a useful increment while accepting finer authored numbers.

function updateIncrement(field)
{
	const increment = Number(field.dataset.increment);

	if(field.type !== 'number' || !increment) return;

	field.step = increment;

	for(let n = 1; field.validity.stepMismatch && n <= 7; n++)
		field.step = Number((increment / 10 ** n).toPrecision(10));

	if(field.validity.stepMismatch) field.step = 'any';
}

function setFieldValue(field, value, preset = false)
{
	const unit = field.dataset.unit;

	if(!unit || value == null || value === '')
	{
		field.value = value ?? '';
		updateIncrement(field);

		return;
	}

	const imperial = displayNumber(value, unit);
	field.value = field.hasAttribute('data-circuit-initial') && Number(field.dataset.circuitInitial) === value
		? circuitDisplay(value, unit)
		: imperial;

	field.removeAttribute('title');

	if(preset)
	{
		field.value = unit === 'ft' && Math.abs(imperial) >= 10
			? Math.round(imperial)
			: Number(imperial.toPrecision(3));

		if(field.validity.rangeUnderflow || field.validity.rangeOverflow) field.value = imperial;

		if(field.valueAsNumber !== imperial)
			field.title = `Preset value ≈ ${imperial} ${unit === 'cyclesPerMile' ? 'cycles/mi' : unit}`;
	}

	updateIncrement(field);
	// Reapplying a preset or editing a sibling field must preserve the exact authored value.
	exactValues.set(field, {display: field.value, metric: value});
}

function metricValue(field)
{
	const unit = field.dataset.unit;

	if(!unit) return Number(field.value);

	const original = exactValues.get(field);

	if(original?.display === field.value) return original.metric;

	const bounds = fieldBounds.get(field);

	if(bounds && field.value === field.min) return bounds.min;

	if(bounds && field.value === field.max) return bounds.max;

	return Number((field.valueAsNumber * metricPerUnit[unit]).toPrecision(14));
}

function configureUnits(container, preset = false)
{
	for(const field of container.querySelectorAll(
		'input[type=number][data-increment]:not([data-unit]), input[type=number][data-increment][data-unit=""]'
	))
		updateIncrement(field);

	for(const field of container.querySelectorAll('input[data-unit]:not([data-unit=""])'))
	{
		const unit = field.dataset.unit, value = field.getAttribute('value');
		fieldBounds.set(field, {min: Number(field.min), max: Number(field.max)});
		field.step = 'any';

		if(field.min !== '') field.min = displayNumber(field.min, unit);

		if(field.max !== '') field.max = displayNumber(field.max, unit);

		if(value !== null) setFieldValue(field, Number(value), preset);
	}
}

export const terrainUnits = {FOOT, MPH, KNOT, distanceLabel, rangeYards, configureUnits, setFieldValue, metricValue};

const eyeIcon = `<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8">
	<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>
	<path class="eye-slash" d="m3 3 18 18"/></svg>`;

/** The SDL menu selects by display title. The shared playlist identifies each recording by its ID. */
function musicMenu(music)
{
	const choices = new Map([['Off', null]]);

	function trackChoices()
	{
		if(choices.size === 1)
		{
			for(const track of music.tracks)
			{
				let title = track.title || track.id;

				while(choices.has(title)) title += ' (' + track.id + ')';

				choices.set(title, track.id);
			}
		}

		return choices;
	}

	return {

		get(name) {
			if(name === 'music') return Math.round(music.volume*100);

			if(name === 'tracks') return JSON.stringify([...trackChoices().keys()]);

			if(name === 'playing') return !music.playbackPaused;

			// The song the player plays or would resume, by the name the track list gives it.
			if(name === 'title')
			{
				const id = music.playlistTrack?.id;

				for(const [title, trackId] of trackChoices()) if(trackId !== null && trackId === id) return title;

				return '';
			}

			if(name === 'track' && !music.playbackPaused)
			{
				const id = music.playlistTrack?.id;

				for(const [title, trackId] of trackChoices()) if(trackId === id) return title;
			}

			return name === 'track' ? 'Off' : null;
		}

		, set(name, value) {
			if(name === 'playing')
			{
				music.setPlaybackPaused(!value);

				return true;
			}

			if(name === 'track')
			{
				if(value !== 'Off' && !music.select(trackChoices().get(value))) return false;

				music.setPlaybackPaused(value === 'Off');

				return true;
			}

			if(!Number.isFinite(value) || value < 0 || value > 100) return false;

			if(name === 'master') music.setMasterVolume((value/100)**2);
			else if(name === 'music') music.setVolume(value/100);
			else return false;

			return true;
		}
	};
}

/** Authoring UI and lifecycle bridge; PHP owns terrain, camera, edits and simulation. */
export function activate({module, canvas, session, services})
{
	const shell = new services.GameShell({module, canvas, session, title: 'Landscape Sandbox'});
	const gl = shell.context({alpha: false, antialias: true, depth: true, stencil: false});
	const {signal} = shell;
	const frame = document.createElement('div');
	frame.className = 'terrain-sandbox';

	frame.innerHTML = markup(
		module.terrainJourneyEditor.markup
		, module.terrainGrassEditor.markup
		, module.terrainOffroadEditor.markup
	);

	configureUnits(frame);

	frame.addEventListener('input', ({target}) => {
		if(target.type !== 'number') return;

		exactValues.delete(target);
		target.removeAttribute('title');
		updateIncrement(target);
	}, {capture: true, signal});

	module.terrainUnits = terrainUnits;
	module.terrainEyeIcon = eyeIcon;

	const stage = frame.querySelector('.terrain-stage');
	module.terrainRaceHost = {frame,stage,canvas};
	shell.mount(frame, {screen: stage});
	canvas.style.cssText = 'display:block;width:100%;height:100%;max-width:none;max-height:none;border:0;outline:none';

	canvas.setAttribute(
		'aria-label'
		, 'Landscape Sandbox. Right-drag, or drag a finger, to look; WASD to fly; Q and E down and up. A gamepad also flies and drives.'
	);

	const view = shell.measure({observe: stage, dprCap: 1, skipEmpty: true, initial: '[1280,720,1]'});
	shell.suppressContextMenu();
	const fullscreenButton = frame.querySelector('[data-action="fullscreen"]');

	const fullscreen = shell.fullscreen({
		target: frame

		, onChange() {
			fullscreenButton.disabled = !document.fullscreenEnabled;
			fullscreenButton.setAttribute('aria-pressed', String(document.fullscreenElement === frame));
		}
	});

	let latest = null, keys = {}, taps = [], values = {}, actions = [], clicks = [], look = [0,0], dragging = null;
	let lastPointer = null, lastGeneration = -1, lastRoadProjection = '';
	const status = frame.querySelector('[data-status]');
	const detail = frame.querySelector('[data-diagnostics]');
	const pending = frame.querySelector('[data-pending]');
	const roadPreview = frame.querySelector('[data-road-preview]');
	const race = frame.querySelector('[data-race]');
	const announcement = frame.querySelector('[data-split-time]');
	let finishTimer = null;

	const credit = frame.querySelector('[data-music-credit]');
	const cover = credit.querySelector('img');
	let creditTimer;
	cover.addEventListener('error', () => { cover.hidden = true; }, {signal});

	function showCredit(track)
	{
		clearTimeout(creditTimer);
		credit.querySelector('strong').textContent = track.title || track.id;
		credit.querySelector('[data-artist]').textContent = track.artist || '';
		credit.querySelector('[data-album]').textContent = track.album || '';
		cover.hidden = !track.cover;

		if(track.cover) cover.src = track.cover;
		else cover.removeAttribute('src');

		credit.hidden = false;
		creditTimer = setTimeout(() => { credit.hidden = true; }, 6000);
	}

	canvas.addEventListener('phonics-music-track', ({detail}) => showCredit(detail), {signal});

	const music = session.backgroundMusic;
	module.terrainMusic = musicMenu(music);
	const musicPreferences = new services.SafeStorage();
	const musicOffKey = 'terrain-sandbox.music.off';
	let rememberedPause = musicPreferences.get(musicOffKey) === '1';

	if(rememberedPause) music.setPlaybackPaused(true);

	const musicLevel = frame.querySelector('[data-music-level]');

	musicLevel.addEventListener('input', () => music.setVolume(musicLevel.valueAsNumber/100), {signal});

	const playMusic = frame.querySelector('[data-music-play]');
	const pauseMusic = frame.querySelector('[data-music-pause]');

	const showMusicState = () => {
		musicLevel.value = String(Math.round(music.volume*100));
		playMusic.setAttribute('aria-pressed', String(!music.playbackPaused));
		pauseMusic.setAttribute('aria-pressed', String(music.playbackPaused));

		if(rememberedPause !== music.playbackPaused)
		{
			rememberedPause = music.playbackPaused;
			musicPreferences.set(musicOffKey, rememberedPause ? '1' : '0');
		}
	};

	canvas.addEventListener('phonics-music-controls', showMusicState, {signal});

	for(const [button, paused] of [[playMusic, false], [pauseMusic, true]])
	{
		button.addEventListener('click', () => music.setPlaybackPaused(paused), {signal});
	}

	showMusicState();

	const skipTrack = skip => {
		const track = skip();

		if(music.playbackPaused && track && track.credit !== false) showCredit(track);
	};

	for(const [selector, skip] of [['[data-music-prev]', music.previous], ['[data-music-next]', music.next]])
		frame.querySelector(selector).addEventListener('click', () => skipTrack(skip), {signal});

	const dismissFinish = () => {
		finishTimer = null;
		updateRace(race, latest);
	};

	const fields = [...frame.querySelectorAll('[data-value]')];
	const difficultyFields = fields.filter(field => field.dataset.value === 'cpuDifficulty');
	const lapFields = fields.filter(field => field.dataset.value === 'gateLaps');
	const controls = new Map(fields.map(field => [field.dataset.value, field]));

	// The controls shown are for the device used last: the keyboard and mouse, a touchscreen, or a pad by its maker.
	let inputTheme = globalThis.matchMedia?.('(pointer: coarse)').matches ? 'touch' : 'keyboard';
	values.inputTheme = inputTheme;

	const useTheme = theme => {
		if(theme === inputTheme) return;

		inputTheme = theme;
		values.inputTheme = theme;
	};

	// Fog density spans four orders of magnitude, so its slider is logarithmic: position 0 is clear water, 1 is one per
	// meter, and the usual 0.035 sits near the middle.
	const fog = frame.querySelector('[data-fog]');
	const fogOutput = frame.querySelector('[data-fog-output]');

	const fogDensity = position => (1000 ** position - 1) / 999;

	const fogPosition = density => Math.log1p(999 * density) / Math.log(1000);

	const showFog = density => {
		fogOutput.textContent = String(Number((density * FOOT).toPrecision(3)));
		fog.setAttribute('aria-valuetext', fogOutput.textContent + ' per foot');
	};

	fog.addEventListener('input', () => {
		values.waterFogDensity = Number(fogDensity(fog.valueAsNumber).toPrecision(3));
		showFog(values.waterFogDensity);
	}, {signal});

	const button = name => frame.querySelector(`[data-action="${name}"]`);

	const push = action => { actions.push(typeof action === 'string' ? {type: action} : action); };

	const offroad = module.terrainOffroadEditor.mount(frame, push, signal);
	const rally = module.terrainOffroadEditor.mount(frame, push, signal, 'rally', terrainUnits);

	shell.bridge('terrainOffroad', raw => {
		const doc = JSON.parse(raw);
		offroad.resolved(doc);
		rally.resolved(doc);
	});

	const weatherFields = [...frame.querySelectorAll('[data-weather]')];

	const weatherPanels = Object.fromEntries(['sky', 'weather'].map(tab => [
		tab
		, weatherFields.filter(field => field.closest('[data-tab-panel]').dataset.tabPanel === tab)
	]));

	for(const field of weatherFields)
	field.addEventListener('input', () => {
		const value = field.type === 'range' ? field.valueAsNumber : field.value;

		if(field.type === 'range') field.nextElementSibling.value = value;

		push({type: 'weather',controls: {[field.dataset.weather]: value}});
	}, {signal});

	for(const preset of frame.querySelectorAll('[data-weather-preset]'))
	preset.addEventListener('click', () => push({type: 'weather',preset: preset.dataset.weatherPreset}), {signal});

	frame.querySelector('[data-weather-strike]').addEventListener('click', () => {
		push({type: 'weather', strike: true});
	}, {signal});

	// Fireworks leave from a site on the ground: one button moves it in front of the camera, the other fires a shell.
	frame.querySelector('[data-weather-here]').addEventListener('click', () => {
		push({type: 'weather', here: true, launch: true});
	}, {signal});

	frame.querySelector('[data-weather-launch]').addEventListener('click', () => {
		push({type: 'weather', launch: true});
	}, {signal});

	const resetWeatherGround = frame.querySelector('[data-weather-reset]');
	resetWeatherGround.addEventListener('click', () => push({type: 'weather', resetGround: true}), {signal});

	const groundReadout = frame.querySelector('[data-weather-ground]');

	// Snow cover and wetness can be set outright, without waiting for the weather to bring them.
	const snowCover = frame.querySelector('[data-weather-cover]');

	snowCover.addEventListener('input', () => {
		snowCover.nextElementSibling.value = snowCover.valueAsNumber;
		push({type: 'weather', cover: snowCover.valueAsNumber});
	}, {signal});

	const groundWet = frame.querySelector('[data-weather-wet]');

	groundWet.addEventListener('input', () => {
		groundWet.nextElementSibling.value = groundWet.valueAsNumber;
		push({type: 'weather', wet: groundWet.valueAsNumber});
	}, {signal});

	// Holding the ground keeps its wetness and snow whatever the weather, so a cover set here stays.
	const holdGround = frame.querySelector('[data-weather-hold]');

	holdGround.addEventListener('change', () => {
		push({type: 'weather', controls: {hold: holdGround.checked ? 1 : 0}});
	}, {signal});

	const focus = () => canvas.focus({preventScroll: true});

	const focusedField = target => target instanceof HTMLElement && Boolean(target.closest('input,select,textarea'));

	// These fields send nothing while their text is out of range, and return to the last value sent when left so.
	const checked = new Set(['waterLevel'
		, 'gateAltitude'
		, 'gateWidth'
		, 'gateHeight'
		, 'balloonAltitude'

		, 'circuitRelief', 'circuitStartHeight', 'circuitMinLap', 'circuitMinArea'
		, 'circuitGradePreference'
		, 'circuitCausewayDepth'
		, 'circuitStartTolerance'
		, 'circuitTurnRadius'
	]);

	const gateTool = frame.querySelector('[data-gate-tool]');
	const circuitMap = frame.querySelector('[data-circuit-map]');
	const circuitSummary = frame.querySelector('[data-circuit-summary]');
	const circuitEdit = frame.querySelector('[data-circuit-edit]');
	let lastCircuit = '';

	const toolPicks = [...frame.querySelectorAll('[data-tool-pick]')];

	const showToolControls = () => {
		const tool = controls.get('tool').value;

		gateTool.hidden = tool !== 'gate';
		frame.querySelector('[data-balloon-tool]').hidden = tool !== 'balloon';
		frame.querySelector('[data-road-tool]').hidden = tool !== 'road';

		for(const pick of toolPicks) pick.setAttribute('aria-pressed', String(tool === pick.dataset.toolPick));
	};

	/**
	 * Choose the click tool a button stands for. The Sculpt page's row works like a set of radio buttons. Gates and
	 * balloons are placed from the pages that use them, and their buttons let go of the tool when pressed again,
	 * which returns the click to moving the view. One hidden list holds the tool for every button.
	 * @param {HTMLButtonElement} pick The button, which names its tool in data-tool-pick.
	 */
	const pickTool = pick => {
		const tool = controls.get('tool');
		const release = pick.hasAttribute('data-tool-toggle') && tool.value === pick.dataset.toolPick;

		tool.value = release ? 'navigate' : pick.dataset.toolPick;
		tool.dispatchEvent(new Event('input', {bubbles: true}));
	};

	for(const pick of toolPicks) pick.addEventListener('click', () => pickTool(pick), {signal});

	const updateCircuitFields = () => {
		controls.get('circuitCausewayDepth').disabled = !controls.get('circuitCauseways').checked;
		controls.get('circuitStartTolerance').disabled = controls.get('circuitStartHeight').value === '';
	};

	const showCircuitDefaults = windows => {
		for(const [control, key] of [['circuitMinLap','minLap'], ['circuitMinArea','minArea']])
		{
			const field = controls.get(control);

			const limits = Object.entries(windows).map(([kind, values]) => ({
				kind
				, value: circuitDisplay(values[key], field.dataset.unit)
			}));

			field.placeholder = String(limits[0].value);
			const note = frame.querySelector(`[data-circuit-default="${control}"]`);
			note.textContent = 'Default '
				+ limits.map(({kind, value}) => `${value} ${field.dataset.unit} (${kind})`).join(', then ');
		}
	};

	const listen = field => {

		const automatic = () => field.hasAttribute('data-automatic')
			&& field.value === '' && !field.validity.badInput;

		field.addEventListener('input', () => {
			if(checked.has(field.dataset.value))
			{
				if(!automatic() && (!Number.isFinite(field.valueAsNumber) || !field.validity.valid)) return;

				field.defaultValue = field.value;
			}

			values[field.dataset.value] = automatic()
				? null
				: field.type === 'checkbox'
					? field.checked
					: field.type === 'range' || field.type === 'number' ? metricValue(field) : field.value;

			const output = frame.querySelector(`[data-output="${field.dataset.value}"]`);

			if(output) output.textContent = readout(field.value, field.step);

			if(field.dataset.value === 'gateLaps') for(const other of lapFields) other.value = field.value;

			if(field.dataset.value === 'tool') showToolControls();

			if(field.dataset.value === 'circuitCauseways' || field.dataset.value === 'circuitStartHeight')
				updateCircuitFields();
		}, {signal});

		if(checked.has(field.dataset.value))
		field.addEventListener('blur', () => {
			if(!automatic() && (!Number.isFinite(field.valueAsNumber) || !field.validity.valid))
			field.value = field.defaultValue;
		}, {signal});
	};

	for(const field of fields) listen(field);

	const solarScrub = frame.querySelector('[data-solar-scrub]');
	const solarTime = frame.querySelector('[data-solar-time]');

	function displaySolarTime(minute)
	{
		const text = [Math.floor(minute / 60), minute % 60].map(n => String(n).padStart(2, '0')).join(':');
		solarScrub.value = String(minute);
		solarScrub.setAttribute('aria-valuetext', text);

		if(document.activeElement !== solarTime) solarTime.value = text;
	}

	solarScrub.addEventListener('input', () => {
		values.solarMinute = solarScrub.valueAsNumber;
		displaySolarTime(values.solarMinute);
	}, {signal});

	solarTime.addEventListener('change', () => {
		if(Number.isFinite(solarTime.valueAsNumber)) values.solarMinute = solarTime.valueAsNumber / 60000;
	}, {signal});


	// Tabs: a click or the arrow, Home and End keys select one, and the page remembers the last for next time.
	const tabs = [...frame.querySelectorAll('[role="tab"]')];
	const tablist = frame.querySelector('[role="tablist"]');

	// The strip chooses an area. The row of tabs under the head then lists that area's pages, and is put away when
	// the area has only one. An area returns to the page it last showed.
	const areaButtons = [...frame.querySelectorAll('[data-lab-area]')];
	const areaTitle = frame.querySelector('[data-lab-area-title]');
	const areaOf = new Map(LAB_AREAS.flatMap(row => row[4].map(page => [page, row[0]])));
	const linkedTab = tabs.find(tab => tab.dataset.tab === new URLSearchParams(location.search).get('lab'));
	const lastPage = new Map;
	let selectedArea = '';

	// Each tab names its area, so a script or a test can find the way to a page without knowing the grouping.
	for(const tab of tabs) tab.dataset.labIn = areaOf.get(tab.dataset.tab);

	const showArea = area => {
		if(area === selectedArea) return;

		selectedArea = area;

		for(const button of areaButtons) button.setAttribute('aria-pressed', String(button.dataset.labArea === area));

		for(const tab of tabs) tab.hidden = areaOf.get(tab.dataset.tab) !== area;

		tablist.hidden = tabs.filter(tab => !tab.hidden).length < 2;
		areaTitle.textContent = LAB_AREAS.find(row => row[0] === area)[2];
	};

	let selectedTab = 'landscape', refreshLab = () => {};

	const selectTab = (tab, moveFocus = false) => {
		showArea(areaOf.get(tab.dataset.tab));
		lastPage.set(selectedArea, tab);

		for(const other of tabs)
		{
			const selected = other === tab;

			other.setAttribute('aria-selected', String(selected));
			other.tabIndex = selected ? 0 : -1;
			frame.querySelector(`#${other.getAttribute('aria-controls')}`).hidden = !selected;
		}

		selectedTab = tab.dataset.tab;
		refreshLab();
		frame.querySelector('.lab-pages').scrollTop = 0;

		if(moveFocus) tab.focus();

		try
		{
			localStorage.setItem(TAB_PREFERENCE, tab.dataset.tab);
		}
		catch
		{
			/* Without storage the panel opens on its first tab next time. */
		}
	};

	const journeyTab = frame.querySelector('[data-tab=journey]');
	const openJourney = frame.querySelector('[data-open-journey]');
	openJourney.addEventListener('click', () => selectTab(journeyTab, true), {signal});

	// A link in a page's text that opens another page.
	for(const link of frame.querySelectorAll('[data-open-page]'))
	{
		const target = frame.querySelector(`[data-tab="${link.dataset.openPage}"]`);

		link.addEventListener('click', () => selectTab(target, true), {signal});
	}

	for(const tab of tabs) tab.addEventListener('click', () => selectTab(tab), {signal});

	const openArea = area => {
		const page = lastPage.get(area) ?? tabs.find(tab => areaOf.get(tab.dataset.tab) === area);

		if(page) selectTab(page);
	};

	for(const button of areaButtons) button.addEventListener('click', () => openArea(button.dataset.labArea), {signal});

	showArea(areaOf.get(selectedTab));

	tablist.addEventListener('keydown', event => {
		const shown = tabs.filter(tab => !tab.hidden);
		const index = shown.indexOf(event.target);

		if(index < 0) return;

		const next = {ArrowRight: index + 1, ArrowLeft: index - 1, Home: 0, End: shown.length - 1}[event.code];

		if(next === undefined) return;

		selectTab(shown[(next + shown.length) % shown.length], true);
		event.preventDefault();
		event.stopPropagation();
	}, {signal});

	try
	{
		const remembered = tabs.find(tab => tab.dataset.tab === localStorage.getItem(TAB_PREFERENCE));

		if(remembered) selectTab(remembered);
	}
	catch
	{
		/* An unreadable preference leaves the first tab open. */
	}

	// The Lab slides in from the right edge and out again. Its open attribute still says whether it is open, so the
	// rest of the page reads and sets that as before. A change made that way takes effect at once, without the slide.
	const lab = frame.querySelector('.terrain-panel');

	// SDL cancels mouseup on document. A native number spinner needs its default release
	// action to commit the edit and stop auto-repeat.
	lab.addEventListener('mouseup', event => {
		if(event.button === 0 && event.target instanceof HTMLInputElement && event.target.type === 'number')
			event.stopPropagation();
	}, {signal});

	let labLeaving = 0;

	const closeLab = () => {
		lab.classList.remove('lab-leaving');
		lab.open = false;
	};

	const slideLab = open => {
		clearTimeout(labLeaving);
		lab.classList.remove('lab-entering', 'lab-leaving');

		if(open && !lab.open)
		{
			lab.open = true;
			lab.classList.add('lab-entering');
		}
		else if(!open && lab.open)
		{
			const wait = matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 200;

			lab.classList.add('lab-leaving');
			labLeaving = setTimeout(closeLab, wait);
		}

		try
		{
			localStorage.setItem(LAB_OPEN_PREFERENCE, open ? '1' : '0');
		}
		catch
		{
			/* Without storage the Lab opens with the page next time. */
		}
	};

	/** Whether the Lab is open and staying open: false once it has begun to slide away. */
	const labShown = () => lab.open && !lab.classList.contains('lab-leaving');

	lab.addEventListener('animationend', () => lab.classList.remove('lab-entering'), {signal});
	signal.addEventListener('abort', () => clearTimeout(labLeaving), {once: true});

	lab.querySelector(':scope > summary').addEventListener('click', event => {
		event.preventDefault();
		slideLab(!labShown());
	}, {signal});

	// Dragging the bar's inner edge sets its width. The arrow keys do the same from the keyboard, and a double
	// click returns it to the width it came with.
	const labEdge = frame.querySelector('[data-lab-resize]');

	const setLabWidth = (width, keep) => {
		const most = Math.max(380, Math.min(900, frame.clientWidth - 120));
		const next = Math.round(Math.max(380, Math.min(most, width)));

		frame.style.setProperty('--lab-user-width', next + 'px');
		labEdge.setAttribute('aria-valuemax', String(most));
		labEdge.setAttribute('aria-valuenow', String(next));

		if(!keep) return;

		try
		{
			localStorage.setItem(LAB_WIDTH_PREFERENCE, String(next));
		}
		catch
		{
			/* Without storage the bar returns to its own width next time. */
		}
	};

	labEdge.addEventListener('pointerdown', event => {
		if(event.button) return;

		labEdge.setPointerCapture(event.pointerId);
		frame.classList.add('lab-resizing');
		event.preventDefault();
	}, {signal});

	labEdge.addEventListener('pointermove', event => {
		if(labEdge.hasPointerCapture(event.pointerId))
		setLabWidth(frame.getBoundingClientRect().right - event.clientX, false);
	}, {signal});

	const endLabResize = event => {
		if(!labEdge.hasPointerCapture(event.pointerId)) return;

		labEdge.releasePointerCapture(event.pointerId);
		frame.classList.remove('lab-resizing');
		setLabWidth(lab.getBoundingClientRect().width, true);
	};

	for(const type of ['pointerup', 'pointercancel']) labEdge.addEventListener(type, endLabResize, {signal});

	labEdge.addEventListener('keydown', event => {
		const step = {ArrowLeft: 24, ArrowRight: -24}[event.code];

		if(!step) return;

		setLabWidth(lab.getBoundingClientRect().width + step, true);
		event.preventDefault();
		event.stopPropagation();
	}, {signal});

	labEdge.addEventListener('dblclick', () => {
		frame.style.removeProperty('--lab-user-width');
		labEdge.removeAttribute('aria-valuenow');

		try
		{
			localStorage.removeItem(LAB_WIDTH_PREFERENCE);
		}
		catch
		{
			/* Nothing was kept, so there is nothing to forget. */
		}
	}, {signal});

	try
	{
		const width = Number(localStorage.getItem(LAB_WIDTH_PREFERENCE));

		if(width >= 380) setLabWidth(width, false);

		if(localStorage.getItem(LAB_OPEN_PREFERENCE) === '0') lab.open = false;
	}
	catch
	{
		/* An unreadable preference leaves the Lab open at its own width. */
	}

	if(linkedTab)
	{
		lab.open = true;
		selectTab(linkedTab);
	}

	// The foot of the bar lists the changes that wait to be applied, whichever page is on show, each with a button
	// that applies it. Landform settings wait for Generate, material layers for Apply layers and a road for Apply
	// road. The landform is compared with the settings the Landscape page last showed for the land in view.
	const waiting = frame.querySelector('[data-lab-waiting]');
	let landformBase = null;

	/** Show each waiting change's row in the foot of the bar, and the foot's list only when it has a row to show. */
	const showPending = () => {
		const layers = frame.querySelector('[data-layer-apply]'), road = frame.querySelector('[data-road-revert]');

		const row = name => waiting.querySelector(`[data-waiting="${name}"]`);

		// The road editor's Apply and Discard buttons are made switched on, before the editor has looked at any
		// road. They are switched off when first met here. The editor sets them itself each time it shows a road.
		if(road && !road.dataset.labMet)
		{
			road.dataset.labMet = '1';
			road.disabled = true;
			frame.querySelector('[data-road-apply]').disabled = true;
		}

		row('landform').hidden = landformBase === null || JSON.stringify(generationValues(frame)) === landformBase;
		row('layers').hidden = !layers || layers.disabled;
		row('road').hidden = !road || road.disabled;
		waiting.hidden = [...waiting.children].every(child => child.hidden);
	};

	/** Take the Landscape page's settings as the ones the land in view was made from, or forget them with null. */
	const keepLandform = kept => {
		landformBase = kept ? JSON.stringify(generationValues(frame)) : null;
		showPending();
	};

	const waitingTargets = {
		generate: '[data-action="generate"]'
		, layers: '[data-layer-apply]'
		, road: '[data-road-apply]'
		, 'road-revert': '[data-road-revert]'
	};

	// The code that owns an apply button switches it off only while its own page is on show. A change applied from
	// the foot, with that page put away, no longer waits, so its buttons are switched off here.
	const waitingDone = {
		layers: ['[data-layer-apply]']
		, road: ['[data-road-apply]', '[data-road-revert]']
		, 'road-revert': ['[data-road-apply]', '[data-road-revert]']
	};

	waiting.addEventListener('click', event => {
		const what = event.target.closest('[data-waiting-do]')?.dataset.waitingDo;

		if(!waitingTargets[what]) return;

		frame.querySelector(waitingTargets[what])?.click();

		for(const selector of waitingDone[what] ?? [])
		{
			const applied = frame.querySelector(selector);

			if(applied) applied.disabled = true;
		}
	}, {signal});

	const landformEdited = event => {
		if(event.target.closest?.('[data-tab-panel=landscape]')) showPending();
	};

	for(const type of ['input', 'change']) frame.addEventListener(type, landformEdited, {signal});

	// The apply buttons are switched on and off by the code that owns them, so their state is watched here.
	const waitingWatch = new MutationObserver(showPending);

	waitingWatch.observe(
		frame.querySelector('.lab-pages')
		, {subtree: true, attributes: true, attributeFilter: ['disabled'], childList: true}
	);

	signal.addEventListener('abort', () => waitingWatch.disconnect(), {once: true});

	const surveyBox = frame.querySelector('[data-survey]');
	const analyze = surveyBox.querySelector('[data-analyze]');
	const surveyNote = surveyBox.querySelector('[data-survey-note]');
	const surveyResult = surveyBox.querySelector('[data-survey-result]');
	const viewLink = surveyBox.querySelector('[data-view-link]');
	let surveyRequest = null, surveyId = 0, surveyDraft = null, quantiles = null;

	const invalidateSurvey = () => {
		if(analyze.disabled) surveyRequest = {id: ++surveyId};

		analyze.disabled = false;
		surveyNote.textContent = '';
		surveyResult.hidden = viewLink.hidden = true;
		quantiles = null;
	};

	frame.addEventListener('input', event => {
		if(event.target.matches('[name]') && surveyBox.closest('[role="tabpanel"]').contains(event.target))
		invalidateSurvey();
	}, {signal});

	const stopHiddenSurvey = () => {
		if(analyze.disabled && (!surveyBox.open || !frame.querySelector('.terrain-panel').open
			|| surveyBox.closest('[role="tabpanel"]').hidden
		)) invalidateSurvey();
	};

	frame.addEventListener('toggle', stopHiddenSurvey, {capture: true,signal});

	for(const event of ['click','keydown'])
		frame.querySelector('[role="tablist"]').addEventListener(event, stopHiddenSurvey, {signal});

	analyze.addEventListener('click', () => {
		const draft = generationValues(frame);

		if(quantiles && JSON.stringify(draft) === JSON.stringify(surveyDraft)) return;

		surveyDraft = draft;
		const {preset, ...options} = surveyDraft;
		surveyRequest = {id: ++surveyId, recipe: {...surface.presets[preset], ...options, preset}};
		analyze.disabled = true;
		surveyNote.textContent = 'Sampling the landform…';
	}, {signal});

	shell.bridge('terrainSurveyResult', json => {
		const result = JSON.parse(json);

		if(result.id < 0)
		{
			offroad.receive(result);
			rally.receive(result);

			return;
		}

		if(result.id !== surveyId) return;

		analyze.disabled = false;

		if(result.error)
		{
			surveyNote.textContent = result.error;

			return;
		}

		quantiles = result.percentiles;

		const percent = x => (100*x).toFixed(1) + '%';
		surveyNote.textContent = percent(result.land) + ' land · ' + percent(result.steep) + ' steeper than 30°'
			+ ' · middle 90% of heights ' + distanceLabel(quantiles[5]) + ' to ' + distanceLabel(quantiles[95])
			+ (result.crestSpacing ? ' · average crest spacing ' + distanceLabel(result.crestSpacing) : '')
			+ ' · ' + result.size + ' × ' + result.size + ' samples across ' + distanceLabel(result.span);

		const img = surveyBox.querySelector('[data-shade]').getContext('2d');
		const bitmap = img.createImageData(result.size, result.size), rgb = atob(result.rgb);

		for(let i = 0; i<result.size*result.size; i++)
		{
			for(let c = 0; c<3; c++) bitmap.data[4*i+c] = rgb.charCodeAt(3*i+c);
			bitmap.data[4*i+3] = 255;
		}

		img.putImageData(bitmap, 0, 0);
		const histogram = surveyBox.querySelector('[data-histogram]').getContext('2d');
		histogram.clearRect(0, 0, 192, 64);
		histogram.fillStyle = '#adc8ac';
		const peak = Math.max(...result.bins);
		result.bins.forEach((v, i) => histogram.fillRect(i*8, 64-64*v/peak, 7, 64*v/peak));
		const url = new URL(location.href);
		url.searchParams.set('preset', surveyDraft.preset);
		url.searchParams.set('seed', surveyDraft.seed);

		const defaults = surface.presets[surveyDraft.preset];

		const changed = ([key, value]) => key !== 'preset' && key !== 'seed' && value !== defaults[key];
		const overrides = Object.fromEntries(Object.entries(surveyDraft).filter(changed));

		url.searchParams.set('landform', JSON.stringify(overrides));
		url.searchParams.set('camera', result.view.join(','));
		viewLink.href = url.href;
		viewLink.hidden = surveyResult.hidden = false;
	});

	surveyBox.querySelector('[data-fit-water]').addEventListener('click', () => {
		const field = surveyBox.querySelector('[data-coverage]');

		if(!field.reportValidity() || !quantiles) return;

		setFieldValue(frame.querySelector('[name="waterLevel"]'), quantiles[100-Number(field.value)], false);
		invalidateSurvey();
		surveyNote.textContent = 'Starting water level updated. Generate to apply.';
	}, {signal});

	let surface = null;
	const materials = materialEditor(frame, push, status);
	const air = atmosphereEditor(frame, push);

	shell.bridge('terrainSurface', json => {
		surface = JSON.parse(json);
		rally.setPresets(surface.presets);
		materials.configure(surface);
		air.configure(surface.air);
		const query = new URL(location.href).searchParams;

		if(Object.hasOwn(surface.presets, query.get('preset')))
		{
			const preset = query.get('preset');

			try
			{
				const overrides = JSON.parse(query.get('landform') || '{}');

				const fields = Object.fromEntries(
					Object.entries(overrides).filter(
						([key]) => (key !== 'seed' && Object.hasOwn(surface.presets[preset], key))
							|| key === 'worldSize'
					)
				);

				push({type: 'generate',preset, ...fields, seed: query.get('seed') ?? surface.presets[preset].seed});
			}
			catch
			{
				status.textContent = 'Invalid landform in view link.';
			}
		}

		if(query.has('camera'))
		{
			const camera = query.get('camera').split(',').map(Number);

			if(camera.length === 5 && camera.every(Number.isFinite)) push({type: 'survey-view',camera});
		}
	});

	for(const field of frame.querySelectorAll('[data-action]'))
	{
		field.addEventListener('click', () => {
			const type = field.dataset.action;

			if(type === 'generate') push({type, ...generationValues(frame)});
			else if(type === 'journey-build')
			{

				if(!planner.seedsValid()) return;

				const value = key => journeyField(key).value;
				const destinations = [value('east')];

				if(value('fork') === 'divide') destinations.push(value('south'));

				const network = value('fork') === 'network'
					? {network: value('network')}
					: {seeds: planner.simpleSeeds(), flips: planner.simpleFlips()};

				journeyRequest = 'queued';
				journeyResult = '';

				field.disabled = true;
				field.textContent = 'Building journey…';
				journeyMeter.hidden = false;
				journeyMeter.removeAttribute('value');
				journeyProgress.textContent = 'Preparing the route before the drive…';

				push(
					{
						type
						, direction: value('direction')
						, west: value('west')
						, destinations
						, span: Number(value('span'))

						, climate: planner.climatePlan()
						, ...network
					}
				);
			}
			else if(type === 'journey-checkpoint')
			{
				const selection = planner.checkpointSelection();

				if(selection) push({type, ...selection});
			}
			else if(type === 'journey-cpu' && latest?.journeyDriver) push('journey-take-wheel');
			else if(type === 'journey-drive' || type === 'journey-fork' || type === 'journey-cpu')
			{
				const selection = planner.driveSelection(type === 'journey-fork');

				if(selection) push({type, ...selection});
			}
			else if(type === 'load') frame.querySelector('[data-file]').click();
			else if(type === 'demo-file') frame.querySelector('[data-demo-file]').click();
			else if(type === 'fullscreen') void toggleFullscreen();
			else push(type);

			if(type !== 'load' && type !== 'demo-file') focus();
		}, {signal});
	}

	const timeline = frame.querySelector('[data-demo-timeline]');
	const demoTime = frame.querySelector('[data-demo-time]');

	const seekDemo = seconds => {
		if(!Number.isFinite(seconds)) return;

		// Dragging can send several pointer events before the next engine tick.
		if(actions.at(-1)?.type === 'demo-seek') actions.pop();

		push({type: 'demo-seek',seconds});
	};

	timeline.addEventListener('input', () => seekDemo(timeline.valueAsNumber), {signal});
	demoTime.addEventListener('change', () => seekDemo(demoTime.valueAsNumber), {signal});

	const journeyField = key => frame.querySelector(`[data-journey="${key}"]`);
	const junction = journeyField('fork');
	const destinationNames = new Map([...journeyField('east').options].map(option => [option.value, option.text]));
	const networkField = journeyField('network');
	const journeyProgress = frame.querySelector('[data-journey-progress]');
	const journeyMeter = frame.querySelector('[data-journey-meter]');

	const journeyFiles = {
		download: downloadJSON

		, adopt(result){
			pendingDraft = null;
			showRoute(result);
			updateJunction();
		}
	};

	const showLapWeather = module.terrainCircuitClimate.mount(
		frame.querySelector('[data-lap-weather]')
		, signal
		, () => surface?.journeyClimate
		, push
	);

	const planner = module.terrainJourneyEditor.mount(
		frame
		, canvas
		, signal
		, () => module.journeyMap
		, module.terrainJourneyClimate
		, () => surface
		, push
		, journeyFiles
	);

	// The Grass page names its presets as the Landscape page names the landforms they come from.
	const presetNames = new Map(
		[...frame.querySelectorAll('[name="preset"] option')].map(o => [o.value, o.textContent])
	);

	const showGrass = module.terrainGrassEditor.mount(
		frame.querySelector('[data-tab-panel="grass"]')
		, push
		, id => presetNames.get(id) ?? presetNames.get(id.replace(/-v\d+$/, '')) ?? id
	);

	shell.bridge('terrainJourneyMap', planner.receive);
	shell.bridge('terrainJourneyFile', planner.receiveFile);
	const guideError = frame.querySelector('[data-journey-error]');
	let activeNetwork = null, preview = null, pendingDraft = null;
	let journeyRequest = null, journeyResult = '', loadingGeneration = null;

	const squareName = (id, nodes) => id + ' · ' + destinationNames.get(nodes[id].preset);

	function drivingStatus(state)
	{
		if(state.airPatrol?.seeker?.phase === 'return') return 'Seeker locked onto the F5!';

		if(state.airPatrol?.repelled && ['departure','glide'].includes(state.airPatrol.phase))
			return 'Patrol beaten!';

		if(state.car?.roadHold > 0)
		{
			const reason = state.car.floodedHold ? 'Engine flooded' : 'Back on the road';

			return `${reason} · controls in ${state.car.roadHold.toFixed(1)} s`;
		}

		if(state.car?.motion === 'overturned') return 'Car overturned. Recovering…';

		if(state.car?.motion === 'tumbling') return 'Car tumbling…';

		if(state.journeyDriver)
		{
			const id = state.journeyDriver.destination;
			const destination = activeNetwork?.nodes[id]
				? squareName(id, activeNetwork.nodes)
				: destinationNames.get(id) ?? id;

			return state.journeyDriver.arrived
				? 'Journey complete · ' + destination
				: 'CPU driving to ' + destination;
		}

		if(state.cpuDriver && state.race.state !== 'finished')
			return 'CPU racer · ' + state.cpuDriver;

		if(state.mode === 'car' && state.journeyForkAhead && !state.journeySquare && !state.delivery
			&& state.race.state === 'idle'
		){
			const [north, south] = state.recipe.join.destinations.map(
				(form, i) => [state.journeyExits?.[i]
					, destinationNames.get(form.preset)
				].filter(Boolean).join(' · ')
			);

			return south ? `Left · ${north}   /   Right · ${south}` : `Continue to ${north}.`;
		}

		return state.message;
	}

	const showRoute = result => {
		preview = result;
		guideError.textContent = result?.error ?? '';
		planner.validated(result);
	};

	const requestPreview = () => {
		if(junction.value !== 'network' || preview?.plan === networkField.value) return;

		if(activeNetwork?.plan === networkField.value) showRoute(activeNetwork);
		else
		{
			showRoute(null);
			button('journey-build').disabled = true;
			pendingDraft = networkField.value;
		}
	};

	shell.bridge('terrainJourneyPreview', json => {
		const result = JSON.parse(json);

		if(junction.value === 'network' && result.plan === networkField.value) showRoute(result);
	});

	networkField.addEventListener('input', requestPreview, {signal});

	const updateJunction = () => {
		guideError.hidden = junction.value !== 'network';

		if(guideError.hidden) pendingDraft = null;

		planner.layoutChanged();
		requestPreview();
	};

	junction.addEventListener('change', updateJunction, {signal});
	updateJunction();

	const presetField = frame.querySelector('[name="preset"]');
	const seedField = frame.querySelector('[name="seed"]');
	let presetSeed = seedField.defaultValue;

	presetField.addEventListener('change', () => {
		const {seed, ...parameters} = shorelineFields(surface.presets[presetField.value]);

		if(seedField.value === '' || seedField.value === presetSeed) seedField.value = seed;

		presetSeed = seed;

		for(const [name, value] of Object.entries(parameters))
		setFieldValue(frame.querySelector(`[name="${name}"]`), value, true);
	}, {signal});

	for(const [selector, type, limit] of [['[data-file]', 'load', 4], ['[data-demo-file]', 'demo-open', 24]])
	frame.querySelector(selector).addEventListener('change', async event => {
		const file = event.target.files?.[0];

		if(!file) return;

		try
		{
			if(file.size > limit * 1024 * 1024) throw Error(`File exceeds ${limit} MiB.`);

			const json = await file.text();

			if(!shell.closed)
			{
				if(type==='load') loadingGeneration = latest?.generation;

				push({type,json});
			}
		}
		catch(error)
		{
			status.textContent = error.message;
		}

		event.target.value = '';
	}, {signal});

	// The game's bindings decide what each key does, so the page sends every key held and every press. Escape always
	// opens the pause menu. Ctrl, Cmd and Alt combinations belong to the browser, except Ctrl+Z.
	const GAME_KEYS = /^(Key[A-Z]|Digit[0-9]|Space|Home|End|PageUp|PageDown|Numpad[0-9])$/;

	frame.addEventListener('keydown', event => {
		if(focusedField(event.target)) return;

		useTheme('keyboard');

		// Space still presses a focused button or link rather than the handbrake.
		const activates = event.code === 'Space' && event.target instanceof HTMLElement
			&& Boolean(event.target.closest('button,summary,a,label'));

		if((event.ctrlKey || event.metaKey) && event.code === 'KeyZ')
		{
			if(!event.repeat) push(event.shiftKey ? 'redo' : 'undo');

			event.preventDefault();
		}
		else if(!event.ctrlKey && !event.metaKey && !event.altKey && !activates)
		{
			// The arrows look around only while the game has the keyboard. In the Lab they move between its controls.
			const lab = event.code.startsWith('Arrow') && event.target !== canvas && event.target !== frame
				&& event.target !== document.body;

			// A key pressed and let go between two frames still reaches the game as a tap.
			if(!lab && !keys[event.code]) taps.push(event.code);

			if(!lab) keys[event.code] = true;

			if(event.code === 'Escape' && !event.repeat) push('menu');

			// Arrows only stop the page from scrolling while the game itself has the keyboard.
			if(GAME_KEYS.test(event.code) || (event.code.startsWith('Arrow') && event.target === canvas))
				event.preventDefault();
		}
	}, {signal});

	globalThis.addEventListener('keyup', event => { delete keys[event.code]; }, {signal});

	const clearInput = () => { keys = {}; taps = []; dragging = null; lastPointer = null; look = [0,0]; };

	globalThis.addEventListener('blur', clearInput, {signal});
	document.addEventListener('visibilitychange', () => { if(document.hidden) clearInput(); }, {signal});
	frame.addEventListener('focusin', event => { if(focusedField(event.target)) clearInput(); }, {signal});

	// A finger has no right button: a touch drag looks around, and a touch that ends without moving is a click.
	let tap = null;


	const click = (x, y) => {
		const box = canvas.getBoundingClientRect();
		clicks.push([(x - box.left) / box.width,(y - box.top) / box.height]);
	};

	canvas.addEventListener('pointerdown', event => {
		focus();
		const touch = event.pointerType === 'touch';
		useTheme(touch ? 'touch' : 'keyboard');

		// Both canvas menus need the native mouse events synthesized from this press for SDL.
		if(latest?.menu || frame.classList.contains('terrain-front-menu')) return;

		if(event.button === 2 || touch)
		{
			dragging = event.pointerId;
			lastPointer = [event.clientX,event.clientY];
			canvas.setPointerCapture(event.pointerId);
		}

		if(touch) tap = {id: event.pointerId, x: event.clientX, y: event.clientY};
		else if(event.button === 0) click(event.clientX, event.clientY);

		event.preventDefault();
	}, {signal});

	canvas.addEventListener('pointermove', event => {
		if(dragging !== event.pointerId || !lastPointer) return;

		look[0] += event.clientX - lastPointer[0];
		look[1] += event.clientY - lastPointer[1];
		lastPointer = [event.clientX,event.clientY];
	}, {signal});

	const release = event => {
		const still = tap?.id === event.pointerId && Math.hypot(event.clientX - tap.x, event.clientY - tap.y) < 10;

		if(event.type === 'pointerup' && still) click(tap.x, tap.y);

		if(tap?.id === event.pointerId) tap = null;

		if(dragging !== event.pointerId) return;

		dragging = null;
		lastPointer = null;

		if(canvas.hasPointerCapture(event.pointerId)) canvas.releasePointerCapture(event.pointerId);
	};

	canvas.addEventListener('pointerup', release, {signal});
	canvas.addEventListener('pointercancel', release, {signal});

	// The renderer's statistics under the HUD are for developers: off unless this browser asked for them.
	const diagnostics = frame.querySelector('[data-show-diagnostics]');
	const showStatus = frame.querySelector('[data-show-status]');
	const statusBox = frame.querySelector('.terrain-hud');
	let lastDetail = null;

	const showDetail = (...args) => {
		lastDetail = args;
		const [state, mode, x, y, z] = args;

		const statistics = `\n${state.renderer.visible} terrain levels · `
			+ `${(state.renderer.terrainTextureBytes / 1048576).toFixed(1)} MiB elevation textures · `
			+ `${state.renderer.generationMs.toFixed(1)} ms generation · revision ${state.revision}\n`
			+ `${state.renderMs.toFixed(1)} ms render submission · `
			+ `${state.drawIntervalMs?.toFixed(1) ?? '—'} ms between draws`;

		detail.textContent = `${mode} · ${Math.round(x/FOOT)}, ${Math.round(z/FOOT)} ft`
			+ ` · altitude ${Math.round((state.jet?.y ?? y)/FOOT)} ft`
			+ (state.jet ? ` · ${Math.round(state.jet.speed/KNOT)} kts` : '')
			+ (diagnostics.checked ? statistics : '');
	};

	try
	{
		showStatus.checked = localStorage.getItem(STATUS_BOX_PREFERENCE) !== '0';
		diagnostics.checked = localStorage.getItem(DIAGNOSTICS_PREFERENCE) === '1';
	}
	catch
	{
		/* Without storage the statistics stay hidden. */
	}

	statusBox.hidden = !showStatus.checked;

	showStatus.addEventListener('change', () => {
		statusBox.hidden = !showStatus.checked;

		try
		{
			localStorage.setItem(STATUS_BOX_PREFERENCE, showStatus.checked ? '1' : '0');
		}
		catch
		{
			/* The choice then lasts for this visit. */
		}
	}, {signal});

	diagnostics.addEventListener('change', () => {
		if(lastDetail) showDetail(...lastDetail);

		try
		{
			localStorage.setItem(DIAGNOSTICS_PREFERENCE, diagnostics.checked ? '1' : '0');
		}
		catch
		{
			/* The choice then lasts for this visit. */
		}
	}, {signal});

	// Jet handling is the player's preference, so it is remembered in this browser rather than in landscape files.
	const jetControls = controls.get('jetControls');
	const invertPitch = controls.get('invertPitch');

	let jetView = 'chase';
	const panel = frame.querySelector('.terrain-panel');
	let panelBeforeCockpit = true, editLab = false;
	const menuLive = frame.querySelector('[data-menu-live]');

	// Editing hands input back to the paused world. Browsing tabs and moving the dock leave the menu open.
	for(const type of ['click', 'input'])
	panel.addEventListener(type, ({target}) => {
		if(latest?.menu && !latest.screenshotView && target.closest('.terrain-section, .lab-foot')
			&& target.closest('button, input, select, textarea')
			&& !target.closest('[data-action="menu"], [data-action="fullscreen"]')
		) editLab = true;
	}, {capture: true, signal});

	const rememberJet = () => {
		try
		{
			localStorage.setItem(
				JET_PREFERENCE
				, JSON.stringify({jetControls: jetControls.value, invertPitch: invertPitch.checked, jetView})
			);
		}
		catch
		{
			/* Storage can be unavailable; the choice then lasts for this visit. */
		}
	};

	try
	{
		const saved = JSON.parse(localStorage.getItem(JET_PREFERENCE) ?? 'null');

		if(['novice','expert'].includes(saved?.jetControls)) values.jetControls = jetControls.value = saved.jetControls;

		if(['cockpit','chase'].includes(saved?.jetView)) values.jetView = jetView = saved.jetView;

		if(typeof saved?.invertPitch === 'boolean') values.invertPitch = invertPitch.checked = saved.invertPitch;
	}
	catch
	{
		/* A missing or unreadable preference leaves Novice with the stick unreversed. */
	}

	jetControls.addEventListener('change', rememberJet, {signal});
	invertPitch.addEventListener('change', rememberJet, {signal});

	// Grass detail is the player's as well. The pause menu changes it in the session, so the page saves the level
	// whenever the session reports a different one.
	let grassLevel = null;

	try
	{
		const saved = Number(localStorage.getItem(GRASS_PREFERENCE) ?? NaN);

		if([0, 1, 2].includes(saved)) values.grass = saved;
	}
	catch
	{
		/* A missing or unreadable preference leaves the default level. */
	}

	const rememberGrass = level => {
		if(level === grassLevel) return;

		const first = grassLevel === null;

		grassLevel = level;

		// The first report is the default or the saved level itself, so there is nothing new to save.
		if(first) return;

		try
		{
			localStorage.setItem(GRASS_PREFERENCE, String(level));
		}
		catch
		{
			/* Storage can be unavailable; the choice then lasts for this visit. */
		}
	};

	// Car appearance and headlights are local preferences.
	const headlights = controls.get('headlights');
	const carModel = frame.querySelector('[data-car-model]');
	const carPaint = frame.querySelector('[data-car-paint]');
	const ownPaint = frame.querySelector('[data-car-paint-own]');
	const carTint = frame.querySelector('[data-car-tint]');
	const ownTint = frame.querySelector('[data-car-tint-own]');
	const HEX_COLOR = /^#?([0-9a-f]{6})$/i;
	// Windows are opaque and close to black: the tint cars start with, and the brightest any channel may be.
	const USUAL_TINT = '#0b0d10', TINT_LIMIT = 64;
	// The player's paint for each repainted car, and each car's own, all as #rrggbb. Then their window tints.
	const paints = {}, stockPaints = {}, tints = {};
	let savedModel = 'testarossa';

	/** Show the chosen car's paint. A color input always holds a color, so an unpainted car shows its own. */
	const showPaint = () => {
		carPaint.value = paints[carModel.value] ?? stockPaints[carModel.value] ?? '#000000';
		carPaint.disabled = !stockPaints[carModel.value];
		ownPaint.disabled = !paints[carModel.value];
		carTint.value = tints[carModel.value] ?? USUAL_TINT;
		ownTint.disabled = !tints[carModel.value];
	};

	/** Darken a color until no channel passes the limit, keeping its hue, so glass stays close to black. */
	const darkTint = color => {
		const channels = [1, 3, 5].map(at => parseInt(color.slice(at, at + 2), 16));
		const scale = Math.min(1, TINT_LIMIT / Math.max(...channels, 1));

		return '#' + channels.map(channel => Math.round(channel * scale).toString(16).padStart(2, '0')).join('');
	};

	shell.bridge('terrainCarCatalog', json => {
		const cars = JSON.parse(json);
		const credits = frame.querySelector('[data-car-credits]');
		credits.replaceChildren();
		carModel.replaceChildren();

		for(const [id, car] of Object.entries(cars))
		{
			carModel.add(new Option(car.name, id));

			if(car.paint) stockPaints[id] = car.paint;

			if(!car.source) continue;

			const source = document.createElement('a');
			source.href = car.source;
			source.textContent = car.name + ' by ' + car.author;
			const license = document.createElement('a');
			license.href = car.licenseUrl;
			license.textContent = car.license;
			// A license that asks for changes to be noted has them listed after it.
			credits.append(source, ' (', license, car.changes ? '; ' + car.changes : '', '). ');
		}

		carModel.value = Object.hasOwn(cars, savedModel) ? savedModel : 'testarossa';
		values.carModel = carModel.value;
		values.carPaints = {...paints};
		values.carTints = {...tints};
		showPaint();
	});

	const rememberCar = () => {
		try
		{
			const choice = {headlights: headlights.value, model: carModel.value, paints, tints};

			localStorage.setItem(CAR_PREFERENCE, JSON.stringify(choice));
		}
		catch
		{
			/* Storage can be unavailable; the choice then lasts for this visit. */
		}
	};

	try
	{
		const saved = JSON.parse(localStorage.getItem(CAR_PREFERENCE) ?? 'null');

		if(HEADLIGHTS.includes(saved?.headlights)) values.headlights = headlights.value = saved.headlights;

		if(typeof saved?.model === 'string') savedModel = saved.model;

		for(const [id, color] of Object.entries(saved?.paints ?? {}))
		{
			const hex = HEX_COLOR.exec(String(color));

			if(hex) paints[id] = '#' + hex[1].toLowerCase();
		}

		for(const [id, color] of Object.entries(saved?.tints ?? {}))
		{
			const hex = HEX_COLOR.exec(String(color));

			if(hex) tints[id] = darkTint('#' + hex[1].toLowerCase());
		}
	}
	catch
	{
		/* Keep the default car and headlight setting if storage is unavailable. */
	}

	headlights.addEventListener('change', rememberCar, {signal});

	carModel.addEventListener('change', () => {
		values.carModel = carModel.value;
		showPaint();
		rememberCar();
	}, {signal});

	// The car is repainted as the picker moves. Its color is saved once the picker settles.
	carPaint.addEventListener('input', () => {
		const color = carPaint.value.toLowerCase();

		if(color === stockPaints[carModel.value]) delete paints[carModel.value];
		else paints[carModel.value] = color;

		ownPaint.disabled = !paints[carModel.value];
		values.carPaints = {...paints};
	}, {signal});

	carPaint.addEventListener('change', rememberCar, {signal});

	ownPaint.addEventListener('click', () => {
		delete paints[carModel.value];
		values.carPaints = {...paints};
		showPaint();
		rememberCar();
	}, {signal});

	// The windows take the picked color darkened to stay close to black. The picker shows that color once it settles.
	carTint.addEventListener('input', () => {
		const tint = darkTint(carTint.value.toLowerCase());

		if(tint === USUAL_TINT) delete tints[carModel.value];
		else tints[carModel.value] = tint;

		ownTint.disabled = !tints[carModel.value];
		values.carTints = {...tints};
	}, {signal});

	carTint.addEventListener('change', () => {
		showPaint();
		rememberCar();
	}, {signal});

	ownTint.addEventListener('click', () => {
		delete tints[carModel.value];
		values.carTints = {...tints};
		showPaint();
		rememberCar();
	}, {signal});

	// The dial and the native race timer share the moving right edge of this box.
	const instruments = frame.querySelector('.terrain-instrument-space');
	let hudInset = 0, previousHudInset = 0;

	const instrumentResize = new ResizeObserver(() => {
		if(frame.clientWidth) hudInset = 1 - instruments.clientWidth / frame.clientWidth;
	});

	instrumentResize.observe(instruments);
	instrumentResize.observe(frame);
	signal.addEventListener('abort', () => instrumentResize.disconnect(), {once: true});

	let previousViewport, previousRaw = '', previousMenuPad = '', startHeld = false;

	const motionPreference = matchMedia('(prefers-reduced-motion: reduce)');
	motionPreference.addEventListener('change', () => { previousViewport = undefined; }, {signal});

	shell.bridge('terrainInput', () => {
		const viewport = view.viewport();
		// Browsers stop updating gamepads in a background page, so a stick held at blur must not stay held.
		const gamepad = document.hidden || !document.hasFocus() ? null : readGamepads();

		if(gamepad?.active) useTheme(padTheme(gamepad.active));

		const buttons = gamepad?.buttons ?? new Set();

		// Start always opens the pause menu. Every other key and button reaches the game's bindings as it is.
		if(buttons.has(9) && !startHeld) push('menu');

		startHeld = buttons.has(9);

		const raw = {
			keys: Object.keys(keys).filter(key => keys[key])
			, taps
			, pad: {axes: (gamepad?.axes ?? []).map(value => Math.round(value * 1000) / 1000), buttons: [...buttons]}
		};

		const rawKey = JSON.stringify([raw.keys, raw.pad]);

		// The pause menu reads the pad from here too, by its physical buttons, as SDL does.
		// The D-pad or left stick moves, A chooses, B goes back and Start leaves.
		const [x, y] = gamepad?.axes ?? [0, 0];
		const up = buttons.has(12) || y < -.5, down = buttons.has(13) || y > .5;
		const left = buttons.has(14) || x < -.5, right = buttons.has(15) || x > .5;

		const menuPad = [up
			, down
			, left
			, right
			, buttons.has(0)
			, buttons.has(1)
			, buttons.has(9)
		].map(Number);

		const menuPadKey = menuPad.join(',');
		const padsSame = rawKey === previousRaw && !taps.length && menuPadKey === previousMenuPad;

		const racing = module.terrainRaceInput?.();

		if(surveyRequest)
		{
			offroad.interruptSurvey();
			rally.interruptSurvey();
		}
		else if(!analyze.disabled && !racing)
		{
			// PHP runs one survey at a time. The other tab can resume its thumbnails when reopened.
			surveyRequest = offroad.survey();
			if(surveyRequest) rally.interruptSurvey();
			else if((surveyRequest = rally.survey())) offroad.interruptSurvey();
		}

		if(!racing && viewport === previousViewport && hudInset === previousHudInset
			&& padsSame && !actions.length && !editLab
			&& !planner.hasRequest() && pendingDraft === null && surveyRequest === null && !clicks.length && !look[0]
				&& !look[1] && !Object.keys(values).length
		) return '';

		const packet = {values,actions,clicks,look,...racing};

		if(rawKey !== previousRaw || taps.length) packet.raw = raw;

		if(editLab)
		{
			packet.editLab = true;
			editLab = false;
		}

		const mapRequest = planner.takeRequest();

		if(mapRequest) packet.journeyMap = mapRequest;

		const journeyFile = planner.takeFile();

		if(journeyFile) packet.journeyFile = journeyFile;

		if(surveyRequest)
		{
			packet.landformSurvey = surveyRequest;
			surveyRequest = null;
		}

		if(pendingDraft !== null)
		{
			packet.journeyDraft = pendingDraft;
			pendingDraft = null;
		}

		if(journeyRequest === 'queued' && actions.some(action => action.type === 'journey-build'))
		journeyRequest = 'sent';

		if(hudInset !== previousHudInset) packet.hudInset = previousHudInset = hudInset;

		if(viewport !== previousViewport)
		{
			packet.viewport = JSON.parse(viewport);
			packet.reducedMotion = motionPreference.matches;
		}

		if(menuPadKey !== previousMenuPad) packet.menuPad = menuPad;

		previousRaw = rawKey;
		previousMenuPad = menuPadKey;
		taps = [];
		previousViewport = viewport;
		values = {};
		actions = [];
		clicks = [];
		look = [0,0];

		return JSON.stringify(packet);
	});

	async function toggleFullscreen()
	{
		await fullscreen.toggle();

		if(fullscreen.error) status.textContent = fullscreen.error;
	}

	// The Lab and the in-engine pause menu share the browser's fullscreen state.
	shell.bridge('terrainPage', command => {
		// The game keeps its key and button bindings here, and asks for the Lab and the music by their bound controls.
		if(command === 'bindings-load')
		{
			try
			{
				return localStorage.getItem(BINDINGS_PREFERENCE) ?? '';
			}
			catch
			{
				return '';
			}
		}

		// The player's best times on the front menu's levels.
		if(command === 'records-load') return readStored(RECORDS_PREFERENCE);

		if(command.startsWith('records-save:')) return void keepStored(RECORDS_PREFERENCE, command.slice(13));

		if(command.startsWith('bindings-save:'))
		{
			// A private window may refuse to store them; the bindings still hold for this visit.
			try
			{
				localStorage.setItem(BINDINGS_PREFERENCE, command.slice(14));
			}
			catch
			{
				return;
			}

			return;
		}

		if(command === 'lab-slide')
		{
			if(!latest?.screenshotView) slideLab(!labShown());

			return;
		}

		if(command === 'music-previous' || command === 'music-next')
		{
			skipTrack(command === 'music-next' ? music.next : music.previous);

			return;
		}

		if(command === 'fullscreen-state')
		{
			if(fullscreen.active) return 'On';

			if(!document.fullscreenEnabled) return 'Unavailable';

			return fullscreen.error ? 'Press Enter or tap' : 'Off';
		}

		// The front menu is drawn in the canvas. It shows when the address asks for it, hides the page's own panels
		// while it is up, and has its focused row read out from here. Its demo shows the driving instruments.
		if(command === 'front-menu') return !linkedTab && new URL(location.href).searchParams.has('menu');

		// A finished race fades to black before the menu comes back, and the page's instruments fade with it.
		if(command === 'front-menu:curtain')
		{
			frame.classList.add('terrain-front-curtain');

			return;
		}

		if(command === 'front-menu:on' || command === 'front-menu:off' || command === 'front-menu:demo')
		{
			frame.classList.remove('terrain-front-curtain');
			frame.classList.toggle('terrain-front-menu', command !== 'front-menu:off');
			frame.classList.toggle('terrain-front-demo', command === 'front-menu:demo');

			if(command === 'front-menu:off') menuLive.textContent = '';

			return;
		}

		if(command.startsWith('announce:'))
		{
			menuLive.textContent = command.slice(9);

			return;
		}

		if(command === 'fullscreen') void toggleFullscreen();
		else if(command === 'lab') panel.open = true;
		else if(command === 'online') void module.terrainRaceLobby?.();
		else if(command === 'quit') location.assign(new URL('../../', location.href));
	});

	function downloadJSON(json, filename)
	{
		const url = URL.createObjectURL(new Blob([json], {type: 'application/json'}));
		const link = document.createElement('a');
		link.href = url;
		link.download = filename;

		document.body.append(link);
		link.click();
		link.remove();
		setTimeout(() => URL.revokeObjectURL(url), 1000);
	}

	shell.bridge('terrainDownload', downloadJSON);

	let labFrame = 0, circuitDefaultsKey = '', journeySetupChanged = false;
	const labGenerations = new Map(), tabFields = new Map();

	for(const field of fields)
	{
		const tab = field.closest('[data-tab-panel]')?.dataset.tabPanel;

		if(!tabFields.has(tab)) tabFields.set(tab, []);

		tabFields.get(tab).push(field);
	}

	function queueLab()
	{
		if(!latest || !panel.open || labFrame) return;

		labFrame = requestAnimationFrame(() => {
			labFrame = 0;

			if(panel.open && !signal.aborted) updateLab(selectedTab, latest);
		});
	}

	refreshLab = queueLab;
	panel.addEventListener('toggle', queueLab, {signal});
	signal.addEventListener('abort', () => cancelAnimationFrame(labFrame), {once: true});

	function updateLab(tab, state)
	{
		const seen = labGenerations.has(tab);

		if(labGenerations.get(tab) !== state.generation)
		{
			const defaults = surface.presets[state.recipe.preset];

			if(tab === 'landscape')
			{
				invalidateSurvey();
				presetField.value = state.recipe.preset;
				presetSeed = surface.presets[state.recipe.preset].seed;
				const worldSize = frame.querySelector('[name="worldSize"]');
				const customSize = worldSize.querySelector('[data-loaded-size]');
				const size = String(state.recipe.join?.span ?? state.recipe.worldSize);

				customSize.hidden = [...worldSize.options].some(
					option => option !== customSize && option.value === size
				);

				if(!customSize.hidden)
				{
					customSize.value = size;
					customSize.textContent = distanceLabel(Number(size), 2) + ' per side';
				}

				worldSize.value = size;

				const fields = shorelineFields({...defaults, ...state.recipe});

				for(const key of Object.keys(defaults))
				setFieldValue(
					frame.querySelector(`[name="${key}"]`)
					, fields[key]
					, (state.recipe[key] ?? defaults[key]) === defaults[key]
				);

				keepLandform(true);
			}

			if(tab === 'journey')
			{
				if(state.recipe.join && (!state.journeySquare || !seen || journeySetupChanged))
				{
					planner.restoreJunction(state.recipe, Boolean(state.journeySquare));
					updateJunction();
				}

				journeySetupChanged = false;
			}

			for(const field of tabFields.get(tab) ?? [])
			{
				const name = field.dataset.value;

				if(!(name in state.settings)) continue;

				const value = state.settings[name];

				if(field.type === 'checkbox') field.checked = value;
				else setFieldValue(field, value, name === 'waterLevel' && value === defaults.waterLevel);

				if(checked.has(name)) field.defaultValue = field.value;

				const output = frame.querySelector(`[data-output="${name}"]`);

				if(output) output.textContent = readout(field.value, field.step);
			}

			if(tab === 'water')
			{
				fog.value = String(fogPosition(state.settings.waterFogDensity));
				showFog(state.settings.waterFogDensity);
			}

			if(['shape', 'race', 'explore'].includes(tab)) showToolControls();

			if(tab === 'circuit') updateCircuitFields();

			labGenerations.set(tab, state.generation);
		}

		const circuit = state.circuit;
		const editable = state.mode === 'fly' && !state.preparing && !state.picking && !circuit.searching;

		if(tab === 'demos')
		{
			const demo = state.demo, playing = demo.playhead !== null;
			button('demo-record').hidden = playing || demo.recording;
			button('demo-stop').hidden = !playing && !demo.recording;
			button('demo-stop').textContent = playing ? 'Stop playback' : 'Stop recording';
			button('demo-play').disabled = playing || demo.recording || !demo.available;
			button('demo-save').disabled = playing || demo.recording || !demo.available;
			button('demo-file').disabled = playing || demo.recording;

			const position = playing ? demo.playhead : 0;
			frame.querySelector('[data-demo-transport]').hidden = !demo.available || demo.recording;
			timeline.max = demoTime.max = demo.duration;

			if(!timeline.matches(':active')) timeline.value = position;

			if(document.activeElement !== demoTime) demoTime.value = position.toFixed(2);

			button('demo-hold').hidden = button('demo-take-control').hidden = !playing;
			button('demo-hold').textContent = demo.held ? 'Continue playback' : 'Hold frame';
			button('demo-swap').hidden = !demo.alternate || playing || demo.recording;
		}

		if(tab === 'explore')
		{
			const playing = state.demo.playhead !== null;
			button('beach-ball-spawn').disabled = playing;
			controls.get('airPatrolEnabled').disabled = playing;

			frame.querySelector('[data-jet-actions]').hidden = state.mode !== 'jet';
			button('jet-view').textContent = jetView === 'chase' ? 'Cockpit · V' : 'Chase view · V';
			button('pause').textContent = state.paused ? 'Resume · P' : 'Pause · P';
			button('craft').hidden = state.mode === 'craft';
			button('jet').hidden = state.mode === 'jet';
			button('car').hidden = state.mode === 'car';
			button('car').disabled = state.findingCarSite;
			const hasDriver = Boolean(state.cpuRace || state.cpuDriver || state.journeyDriver);

			const unavailable = playing || hasDriver || state.findingCarSite;
			button('delivery').disabled = unavailable || state.race.state === 'running';

			button('delivery-cpu').disabled = button('delivery').disabled
				|| !['fly', 'car'].includes(state.mode);

			button('delivery-match').disabled = button('delivery-cpu').disabled || Boolean(state.delivery);
			button('delivery-two-goals').disabled = button('delivery-match').disabled;
			button('delivery-cpu').disabled ||= Boolean(state.delivery?.match);
			button('delivery-cpu').textContent = state.delivery?.driver ? 'Take the wheel' : 'Watch delivery driver';
			button('delivery').textContent = state.delivery ? 'End package run' : 'Package run';

			if(state.delivery?.match) button('delivery').textContent = 'End delivery match';

			button('fly').hidden = state.mode === 'fly' && !state.findingCarSite;
		}

		if(tab === 'surface')
		{
			if(materials.show(state)) queueLab();
		}

		if(tab === 'sky')
		{
			if(!solarScrub.matches(':active')) displaySolarTime(values.solarMinute ?? state.settings.solarMinute);

			for(const name of ['azimuth', 'elevation'])
			{
				const field = controls.get(name);

				if(field.matches(':active') || name in values) continue;

				setFieldValue(field, state.settings[name]);
				frame.querySelector(`[data-output="${name}"]`).textContent = readout(field.value, field.step);
			}

			air.show(state);
		}

		if(state.weather && weatherPanels[tab])
		{
			for(const field of weatherPanels[tab])
			{
				if(field.matches(':active')) continue;

				const value = String(state.weather.controls[field.dataset.weather]);

				if(field.value !== value) field.value = value;

				if(field.type === 'range' && field.nextElementSibling.value !== value)
				field.nextElementSibling.value = value;
			}

			if(tab === 'weather')
			{
				const [wet,snow] = state.weather.ground.map(v => Math.round(v*100));
				groundReadout.value = `Wetness ${wet}% · Snow cover ${snow}%`;

				for(const [slider, percent] of [[snowCover, snow], [groundWet, wet]])
				{
					if(slider.matches(':active')) continue;

					if(slider.value !== String(percent)) slider.value = percent;

					slider.nextElementSibling.value = percent;
				}

				holdGround.checked = state.weather.controls.hold >= 1;
			}
		}

		if(tab === 'circuit')
		{
			button('circuit-cancel').hidden = !circuit.searching && !circuit.preview;
			button('circuit-cancel').disabled = state.preparing;
			button('circuit-dry').disabled = !editable || !circuit.points;
			button('circuit-flooded').disabled = !editable || circuit.floodedLevel === null;

			circuitSummary.textContent = describeCircuit(circuit);
			circuitEdit.hidden = !circuit.points;

			const circuitKey = JSON.stringify(circuit.points);

			if(circuitKey !== lastCircuit)
			{
				drawCircuit(circuitMap, circuit);
				lastCircuit = circuitKey;
			}

			button('circuit-find').disabled = !editable;

			const defaultsKey = [state.generation,state.settings.circuitRelief,state.settings.circuitCauseways].join(
				','
			);

			if(defaultsKey !== circuitDefaultsKey)
			{
				showCircuitDefaults(circuit.defaults);
				circuitDefaultsKey = defaultsKey;
			}
		}

		if(tab === 'grass') showGrass(state);

		if(tab === 'shape')
		{
			for(const name of ['undo', 'redo'])
			button(name).disabled = state.preparing || state.picking && ['undo','redo','save'].includes(name);
			frame.querySelector('[data-road-count]').textContent = `${state.roadPoints.length} control points`;
		}

		if(tab === 'circuit' || tab === 'race')
		{
			for(const field of difficultyFields)
			{
				field.disabled = Boolean(state.cpuRace);
				field.value = values.cpuDifficulty ?? state.cpuDifficulty;
			}

			for(const entry of frame.querySelectorAll('[data-action="cpu-race"]'))
			{
				entry.disabled = !state.canRaceCpu && !state.cpuRace;
				entry.textContent = state.cpuRace ? 'End CPU race' : 'Race CPU';
			}
		}

		if(tab === 'race')
		{
			button('cpu-demo').hidden = !state.canWatchDriver && !state.cpuDriver;
			button('cpu-demo').textContent = state.cpuDriver ? 'Stop CPU demo' : 'Watch CPU racer';
			updateGateTool(gateTool.closest('[role="tabpanel"]'), state);
		}

		if(tab === 'landscape')
		{
			for(const name of ['generate', 'load', 'save'])
			button(name).disabled = state.preparing || state.picking && ['undo','redo','save'].includes(name);
		}

		if(tab === 'journey')
		{
			const stage = state.journeyBuildProgress;
			journeyMeter.hidden = !journeyRequest;

			if(stage)
			{
				journeyMeter.max = stage.total;
				journeyMeter.value = stage.done + stage.fraction;
			}
			else journeyMeter.removeAttribute('value');

			const progress = stage?.stage
				? `Stage ${stage.stage} · ${stage.done} of ${stage.total} stages ready · ${state.journeyBuildPhase}`
				: state.journeyBuildPhase ?? (journeyRequest ? 'Surveying the highway…' : journeyResult);

			if(journeyProgress.textContent !== progress) journeyProgress.textContent = progress;

			button(
				'journey-build'
			).disabled = !editable || Boolean(journeyRequest) || (junction.value === 'network' && !preview?.nodes);
		}
	}

	shell.status('terrainStatus', {
		dataset: 'terrainSandbox'
		, handler: state => {

			offroad.status(state);
			rally.status(state);
			// A vehicle retains its result on reboarding. Celebrate the crossing once, on the ride that made it.
			const finished = state.demo.playhead === null && (latest?.demo.playhead ?? null) === null
				&& state.race.state === 'finished' && !state.delivery && state.mode === state.race.vehicle
				&& latest?.mode === state.mode && latest.generation === state.generation;

			if(finished && (latest.race.state !== 'finished' || latest.race.time !== state.race.time))
			{
				clearTimeout(finishTimer);
				finishTimer = setTimeout(dismissFinish, 4000);

				session.backgroundMusic.push({id: 'terrain-race-finish', src: 'music/race-finish.wav', credit: false});
			}
			else if(!finished && finishTimer !== null)
			{
				clearTimeout(finishTimer);
				finishTimer = null;
			}

			const quietPause = Boolean(state.paused && !state.menu);

			if(quietPause !== Boolean(latest?.paused && !latest.menu)) music.pause(quietPause);

			if(latest && state.demo.world !== latest.demo.world) labGenerations.clear();

			// New land does not come from settings typed for the old, so they no longer wait to be applied.
			if(latest && state.generation !== latest.generation) keepLandform(false);

			// The front menu can choose a car before the Lab opens its paint and tint pickers.
			if(
				latest && state.carModel && state.carModel !== latest.carModel
				&& state.carModel !== carModel.value && !values.carModel
			) {
				carModel.value = state.carModel;
				showPaint();
				rememberCar();
			}

			latest = state;

			if(typeof state.grass === 'number') rememberGrass(state.grass);

			const loaded = loadingGeneration != null && state.generation !== loadingGeneration;

			if(loaded) loadingGeneration = null;

			const networkChanged = 'journeyNetwork' in state && state.journeyNetwork?.plan !== activeNetwork?.plan;

			if('journeyNetwork' in state) activeNetwork = state.journeyNetwork;

			if(networkChanged || loaded) journeySetupChanged = true;

			const newJourney = lastGeneration !== state.generation && (state.recipe.join || state.journeySquare);

			if(newJourney && (loaded || networkChanged || !state.journeySquare || lastGeneration < 0))
				journeyField('direction').value = state.journeyDirection;

			if(activeNetwork && state.journeySquare && (networkChanged || loaded))
			{
				if(loaded || networkField.value!==activeNetwork.plan) planner.adopt(state.journeySquare, loaded);

				networkField.value = activeNetwork.plan;
				journeyField('span').value = String(state.recipe.join?.span ?? state.recipe.worldSize);
				junction.value = 'network';
				showRoute(activeNetwork);
				updateJunction();
			}

			if(loaded && !state.journeySquare && state.recipe.join)
			{
				planner.restoreJunction(state.recipe, false);
				updateJunction();
			}

			const demo = state.demo, playing = demo.playhead !== null;
			const demoStatus = frame.querySelector('[data-demo-status]');
			demoStatus.hidden = !demo.recording && !playing;
			const seconds = Math.floor(playing ? demo.playhead : demo.duration);
			demoStatus.textContent = (playing ? 'Replay' : 'Recording') + ' · ' + Math.floor(seconds/60)
				+ ':' + String(seconds%60).padStart(2, '0');

			module.updateTerrainHints(state);

			if(jetView !== state.jetView)
			{
				jetView = state.jetView;

				if(!playing) rememberJet();
			}

			const cockpit = state.mode === 'jet' && jetView === 'cockpit';

			if(frame.classList.contains('in-cockpit') !== cockpit)
			{
				if(cockpit)
				{
					panelBeforeCockpit = panel.open;
					panel.open = false;
				}
				else panel.open = panelBeforeCockpit;

				frame.classList.toggle('in-cockpit', cockpit);
			}

			// The pause menu draws in the canvas, so screen readers hear its selected row from here.
			const menuRow = state.screenshotView
				? 'Screenshot view. Escape, B or a tap returns to the pause menu.'
				: state.menuRow ? state.menuRow.page + ': ' + state.menuRow.label : '';

			// While the front menu is up it speaks for itself through the page bridge.
			if(!frame.classList.contains('terrain-front-menu') && menuLive.textContent !== menuRow)
			{
				menuLive.textContent = menuRow;
			}

			frame.classList.toggle('terrain-menu-open', Boolean(state.menu));
			frame.classList.toggle('terrain-screenshot-view', Boolean(state.screenshotView));

			if(typeof state.invertPitch === 'boolean' && invertPitch.checked !== state.invertPitch
				&& document.activeElement !== invertPitch
			){
				invertPitch.checked = state.invertPitch;

				if(!playing) rememberJet();
			}

			const speed = controls.get('speed');

			// The pause menu can set flight speed too. Within half a slider step the field already shows it.
			if(state.settings?.speed && document.activeElement !== speed
				&& Math.abs(metricValue(speed) - state.settings.speed) > 2.5 * KNOT
			){
				setFieldValue(speed, state.settings.speed);
			}

			// Back on a gamepad switches the handling in PHP. Show it here and remember it.
			if(state.jetControls && jetControls.value !== state.jetControls && document.activeElement !== jetControls)
			{
				jetControls.value = state.jetControls;

				if(!playing) rememberJet();
			}

			// L and X switch the headlights in PHP. Show and remember that too.
			if(state.headlights && headlights.value !== state.headlights && document.activeElement !== headlights)
			{
				headlights.value = state.headlights;

				if(!playing) rememberCar();
			}

			status.textContent = drivingStatus(state);

			const sign = frame.querySelector('[data-journey-sign]');
			const showSign = activeNetwork && state.journeySquare && state.mode === 'car' && !state.delivery
				&& !state.cpuDriver && state.race.state === 'idle';

			sign.hidden = !showSign;

			if(showSign)
			{

				const name = id => squareName(id, activeNetwork.nodes);
				const here = name(state.journeySquare);
				const [left, right] = [...new Set(state.journeyExits)];
				let text;

				if(state.journeyArrival) text = 'Arrived at ' + name(state.journeyArrival) + ' · End of route';
				else if(state.journeySurveying)
				{
					const next = name(state.journeySurveying);

					text = state.journeyWaiting
						? 'Loading the highway beyond ' + next + '…'
						: here + ' → ' + next + ' · Loading onward roads…';
				}
				else if(state.journeyBranch) text = here + ' → ' + name(state.journeyBranch);
				else if(right) text = here + ' — Left to ' + name(left) + ' / Right to ' + name(right);
				else text = left ? here + ' → ' + name(left) : here + ' · End of route';

				if(sign.textContent !== text) sign.textContent = text;
			}

			status.hidden = state.race.state === 'finished' && status.textContent === state.race.message;

			const levelsPending = state.renderer.pending;
			pending.hidden = !state.preparing && !state.picking && !state.findingCarSite && levelsPending === 0;

			if(state.preparing) pending.textContent = 'Preparing terrain edit…';
			else if(state.findingCarSite) pending.textContent = 'Looking for level ground…';
			else if(state.picking) pending.textContent = 'Finding the ground…';
			else if(state.renderer.visible)
			pending.textContent = `Refining terrain · ${levelsPending} ${levelsPending
				=== 1
				? 'level'
				: 'levels'} remaining`;
			else pending.textContent = 'Preparing terrain…';

			if(state.journeyBuildPhase) journeyRequest = 'building';
			else if(journeyRequest === 'sent' || journeyRequest === 'building')
			{
				const edge = state.journeyDirection === 'westbound' ? 'east' : 'west';
				const built = state.journeySquare && activeNetwork
					? `All ${Object.keys(activeNetwork.nodes).length} stages ready.`
					: 'Highway ready.';

				journeyResult = state.generation !== lastGeneration && state.recipe.join && state.mode === 'car'
					? `${built} Driving from the ${edge} edge.`
					: state.message;

				journeyRequest = null;
			}

			const projection = JSON.stringify([state.roadPoints, state.sketchVisible, state.camera, state.viewport]);

			if(projection !== lastRoadProjection)
			{
				updateRoadPreview(roadPreview, state);
				lastRoadProjection = projection;
			}

			canvas.style.cursor = state.mode === 'fly' && state.settings.tool !== 'navigate' ? 'crosshair' : 'grab';
			const [x,y,z] = state.camera.position;

			const mode = {fly: 'FLIGHT', craft: 'WATERCRAFT', car: 'CAR', jet: 'F5'}[state.mode];

			showDetail(state, mode, x, y, z);

			// Publish the newly loaded recipe to the open form before accepting the next edit.
			if(lastGeneration !== state.generation && panel.open && selectedTab === 'landscape')
				updateLab('landscape', state);

			lastGeneration = state.generation;
			queueLab();
			planner.sync(state, activeNetwork, journeyRequest);
			showLapWeather(state);

			if('journeyClimate' in state || loaded)
				planner.restoreClimate(
					state.journeyClimate
					, state.journeySquare ? 'network' : state.recipe.join?.destinations.length===2 ? 'divide' : 'direct'
				);

			frame.classList.toggle('has-race-clock', Boolean(state.showRaceClock));
			frame.classList.toggle('has-journey-prompt', Boolean(state.showJourneyPrompt));
			updateRace(race, state, finishTimer !== null);
			const label = state.checkpointAnnouncement ?? '';

			if(label !== announcement.textContent)
			{
				announcement.textContent = label;
				const deliveryWin = label === 'YOU WIN' && Boolean(state.delivery);
				frame.classList.toggle('has-package-notice', label.startsWith('PACKAGE ') || deliveryWin);
			}
		}
	});

	const api = {
		get state() { return latest; }
		, action: push
		, values: patch => { Object.assign(values, patch); }
		, click: (x, y) => { clicks.push([x,y]); }
		, keys: patch => { keys = {...patch}; }
		, graphics: () => {
			const extension = gl.getExtension('WEBGL_debug_renderer_info');

			return {
				vendor: gl.getParameter(extension?.UNMASKED_VENDOR_WEBGL ?? gl.VENDOR)
				, renderer: gl.getParameter(extension?.UNMASKED_RENDERER_WEBGL ?? gl.RENDERER)
			};
		}
	};

	session.terrainSandbox = api;
	Object.defineProperty(canvas, 'terrainSandboxDebug', {configurable: true, value: api});
	focus();

	return async () => {
		clearTimeout(finishTimer);
		clearTimeout(creditTimer);
		clearInput();

		if(session.terrainSandbox === api) delete session.terrainSandbox;

		delete module.terrainRaceHost;
		delete module.terrainUnits;
		delete module.terrainEyeIcon;
		delete module.terrainMusic;
		delete canvas.terrainSandboxDebug;
		await shell.close();
	};
}

/** Project exact pending road points; clipping never changes the captured authoring coordinates. */
function roadProjection(point, camera, width, height)
{
	const delta = point.map((value, axis) => value - camera.position[axis]);
	const s = Math.sin(camera.yaw), c = Math.cos(camera.yaw);
	const p = Math.sin(camera.pitch), q = Math.cos(camera.pitch);
	const depth = delta[0] * s * q + delta[1] * p - delta[2] * c * q;

	if(depth <= .25) return null;

	const scale = height / (2 * Math.tan((camera.fov ?? Math.PI / 3) / 2) * depth);
	const x = width / 2 + (delta[0] * c + delta[2] * s) * scale;
	const y = height / 2 - (-delta[0] * s * p + delta[1] * q + delta[2] * c * p) * scale;

	return Number.isFinite(x) && Number.isFinite(y) ? [x, y] : null;
}

/** Keep the preview transparent to pointer input; only the canvas handles editing gestures. */
function updateRoadPreview(svg, state)
{
	const [width,height] = state.viewport;
	svg.setAttribute('viewBox', `0 0 ${width} ${height}`);
	svg.setAttribute('aria-hidden', state.roadPoints.length && state.sketchVisible ? 'false' : 'true');
	svg.replaceChildren();

	if(!state.sketchVisible) return;

	let path = '', connected = false;
	const points = state.roadPoints.map(point => roadProjection(point, state.camera, width, height));

	for(const point of points)
	{
		if(!point)
		{
			connected = false;
			continue;
		}

		path += `${connected ? 'L' : 'M'}${point[0]},${point[1]} `;
		connected = true;
	}

	if(path)
	{
		const line = document.createElementNS('http://www.w3.org/2000/svg', 'path');
		line.setAttribute('d', path.trim());
		line.setAttribute('data-road-path', '');
		svg.append(line);
	}

	points.forEach((point, index) => {
		if(!point) return;

		const marker = document.createElementNS('http://www.w3.org/2000/svg', 'g');
		marker.setAttribute('transform', `translate(${point[0]},${point[1]})`);
		marker.setAttribute('data-road-marker', index);
		const circle = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
		circle.setAttribute('r', '10');

		const label = document.createElementNS('http://www.w3.org/2000/svg', 'text');
		label.textContent = String(index + 1);
		marker.append(circle, label);
		svg.append(marker);
	});
}

function describeCircuit(circuit)
{
	if(circuit.searching) return 'Searching the surrounding terrain…';

	if(!circuit.points) return '';

	let summary = `${(circuit.length/MILE).toFixed(2)} mi · ${circuit.gates.length} gates`;
	const lower = circuit.heightDifference < 0;

	if(circuit.featureArea !== null)
	{
		const area = (circuit.featureArea/(MILE*MILE)).toFixed(1);
		summary += ` · ${area} mi² ${lower ? 'lake' : 'high ground'}`;
	}

	if(circuit.heightDifference !== null)
	{
		const feet = Math.abs(Math.round(circuit.heightDifference/FOOT));
		summary += ` · ${feet} ft ${lower ? 'below' : 'above'} the route`;
	}

	if(circuit.startHeight !== null) summary += ` · road starts at ${(circuit.startHeight/FOOT).toFixed(1)} ft`;

	if(circuit.gradeWidth !== null) summary += ` · apply to grade a ${Math.round(circuit.gradeWidth/FOOT)} ft road`;

	if(circuit.floodedLevel !== null) summary += ` · flood level ${Math.round(circuit.floodedLevel/FOOT)} ft`;

	return summary;
}

/** Draw a plan view of the circuit with a larger mark at the start/finish. */
function drawCircuit(canvas, circuit)
{
	canvas.hidden = !circuit.points;

	if(canvas.hidden) return;

	const xs = circuit.points.map(point => point[0]), zs = circuit.points.map(point => point[1]);
	const minX = Math.min(...xs), maxX = Math.max(...xs), minZ = Math.min(...zs), maxZ = Math.max(...zs);
	const w = canvas.width, h = canvas.height;
	const scale = Math.min((w-24)/Math.max(1, maxX-minX), (h-24)/Math.max(1, maxZ-minZ));

	const point = (x, z) => [w/2+(x-(minX+maxX)/2)*scale,h/2+(z-(minZ+maxZ)/2)*scale];
	const ctx = canvas.getContext('2d');
	ctx.clearRect(0, 0, w, h);
	ctx.beginPath();
	circuit.points.forEach(([x,z], i) => i ? ctx.lineTo(...point(x, z)) : ctx.moveTo(...point(x, z)));
	ctx.closePath();
	ctx.lineWidth = 3;
	ctx.lineJoin = 'round';
	ctx.strokeStyle = '#efc275';
	ctx.stroke();

	circuit.gates.forEach(([x,z], i) => {
		ctx.beginPath();
		ctx.arc(...point(x, z), i ? 2 : 4, 0, 2*Math.PI);
		ctx.fillStyle = i ? '#eadbb8' : '#fff';
		ctx.fill();
	});
}

/**
 * Show the race clock, lap, next gate, last split and best time while the landscape has gates, and say when the
 * vehicle cannot reach the next gate's opening.
 * @param {HTMLElement} line The HUD line under the status message.
 * @param {object} state Latest status from PHP.
 * @param {boolean} showFinish Show the recorded crossing time during the post-race display.
 */
function updateRace(line, state, showFinish = false)
{
	const {course, race, delivery} = state;
	line.classList.toggle('terrain-finish', showFinish);

	if(showFinish)
	{
		line.hidden = false;

		if(line.textContent !== race.message) line.textContent = race.message;

		return;
	}

	if(delivery)
	{
		line.hidden = false;
		const leg = delivery.carrying ? 'Drop-off' : 'Pickup';
		const distance = delivery.target && state.car
			? ' · ' + rangeYards(Math.hypot(delivery.target.x-state.car.x, delivery.target.z-state.car.z))
			: '';

		if(delivery.match)
		{
			const {cpuCarrying, cpuScore, goal, winner} = delivery.match;
			let instruction = 'Finding a package site…';

			if(winner) instruction = winner === 'player' ? 'Final score' : 'CPU wins!';
			else if(cpuCarrying) instruction = 'Hit the CPU to steal the box';
			else if(delivery.carrying)
			instruction = delivery.twoGoals ? 'Return to your red goal' : 'Return to the depot';
			else if(delivery.target) instruction = 'Race to the box';

			const score = `You ${delivery.delivered} · CPU ${cpuScore} · First to ${goal}`;
			line.textContent = score + ' · ' + instruction + distance;

			return;
		}

		line.textContent = (delivery.driver ? delivery.driver + ' · ' : '') + leg + distance + ' · Delivered '
			+ delivery.delivered;

		return;
	}

	line.hidden = !course?.gates.length || !race.guidance;

	if(line.hidden) return;

	const parts = [];

	if(race.state === 'running') parts.push(raceClock(race.time, 1), `Lap ${race.lap} of ${race.laps || '∞'}`);
	else if(race.laps === null) parts.push('Place a start gate to race');
	else if(race.laps === 0) parts.push('Endless laps');
	else parts.push(race.laps === 1 ? '1 lap' : `${race.laps} laps`);

	const next = race.next && course.gates.find(gate => gate.id === race.next.id);

	if(next)
	{
		const from = state.car ?? state.craft ?? state.jet;
		const [x, y, z] = from ? [from.x, from.y, from.z] : state.camera.position;
		const meters = Math.hypot(next.x - x, next.y - y, next.z - z);
		const away = rangeYards(meters);
		parts.push(`Next: ${gateName(race.next, race)}, ${away}`);
	}

	if(race.state === 'running' && race.lastSplit !== null) parts.push(`Split ${raceClock(race.lastSplit)}`);

	if(race.best !== null) parts.push(`Best ${raceClock(race.best)}`);

	// Why the vehicle cannot pass the next gate follows the race figures.
	line.textContent = parts.join(' · ') + (race.reach ? ` · ${race.reach.message}` : '');
}

/**
 * Show the opening sizes each kind of gate takes, and whether the course runs laps.
 * @param {HTMLElement} tool The page that holds the gate tool's controls and the note about laps.
 * @param {object} state Latest status from PHP.
 */
function updateGateTool(tool, state)
{
	const sizes = tool.querySelector('[data-gate-sizes]');

	if(state.gateSizes && !sizes.textContent)
	{
		const lines = Object.entries(state.gateSizes).map(([kind, size]) => gateSizeLine(kind, size));

		sizes.textContent = lines.join('\n');
	}

	tool.querySelector('[data-gate-laps]').textContent = lapNote(state.course);
}

/**
 * Describe the opening sizes of one kind of gate.
 * @param {string} kind road, water or air.
 * @param {{width: number, height: number, widths: number[], heights: number[], stretch: ?number}} size Its own size
 * and ranges in meters, from the status's gateSizes.
 * @returns {string} For example The dimensions in feet and the maximum stretch ratio, if applicable.
 */
function gateSizeLine(kind, size)
{
	const name = kind[0].toUpperCase() + kind.slice(1);
	const wide = `${roundFeet(size.widths[0])} to ${roundFeet(size.widths[1])} ft wide`;
	const tall = `${roundFeet(size.heights[0])} to ${roundFeet(size.heights[1])} ft tall`;
	const own = `its own ${roundFeet(size.width)} by ${roundFeet(size.height)} ft`;

	if(!size.stretch) return `${name}: ${wide}, ${tall}, ${own}.`;

	return `${name}: ${wide}, ${tall}, ${own}, stretching at most ${readout(size.stretch)} times more one way.`;
}

/**
 * Round a length for the gate tool's notes.
 * @param {number} value Meters.
 * @returns {string} The length to a tenth of a foot, without a trailing zero.
 */
function roundFeet(value)
{
	return String(Number((value/FOOT).toFixed(1)));
}

/**
 * Say whether a course runs the laps its start gate carries.
 * @param {?{laps: ?number, gates: object[]}} course The status's course.
 * @returns {string} The note under the Laps field.
 */
function lapNote(course)
{
	const gates = course?.gates ?? [];
	const start = gates.find(gate => gate.role === 'start');

	if(!start) return 'Laps count when the start gate is also the finish.';

	const finish = gates.some(gate => gate.role === 'finish');

	if(finish) return 'This course runs once, from its start gate to its finish gate.';

	if(course.laps === 0) return 'This circuit repeats until you stop driving.';

	return `This course runs ${course.laps} ${course.laps === 1 ? 'lap' : 'laps'} through its start / finish gate.`;
}

/**
 * Name the gate a race needs next.
 * @param {{role: string, number: ?number}} gate The race status's next gate.
 * @param {{state: string, remaining: ?number}} race The race status.
 * @returns {string} For example checkpoint 2, finish gate or start gate to finish.
 */
function gateName(gate, race)
{
	if(gate.role === 'checkpoint') return `checkpoint ${gate.number}`;

	if(gate.role === 'finish') return 'finish gate';

	return race.state === 'running' && race.remaining === 1 ? 'start gate to finish' : 'start gate';
}

/**
 * Format a race time as Race::clock() does in PHP.
 * @param {number} seconds Time in seconds.
 * @param {number} digits Decimal places of a second.
 * @returns {string} For example 12.34 s, or 1:02.35 from one minute up.
 */
function raceClock(seconds, digits = 2)
{
	const scale = 10 ** digits;
	const units = Math.round(seconds * scale);
	const minutes = Math.floor(units / (60 * scale));
	const rest = ((units - minutes * 60 * scale) / scale).toFixed(digits);

	return minutes ? `${minutes}:${rest.padStart(digits + 3, '0')}` : `${rest} s`;
}

/** Present the inland bearing as a shoreline angle on the map. */
function shorelineFields(recipe)
{
	// The recipe stores an inland bearing in seed space. The Lab shows the shoreline in world space.
	const angle = recipe.coastBearing + recipe.domainRotation - 90;

	return {...recipe, coastBearing: angle % 360};
}

/** Read the recipe controls in the units used by the engine. */
function generationValues(frame)
{
	const result = {
		preset: frame.querySelector('[name="preset"]').value
		, seed: frame.querySelector('[name="seed"]').value
		, worldSize: Number(frame.querySelector('[name="worldSize"]').value)
	};

	for(const field of frame.querySelectorAll('[data-landform] [name]'))
		result[field.name] = field.tagName==='SELECT' ? field.value : metricValue(field);

	const bearing = result.coastBearing - result.domainRotation + 90;
	result.coastBearing = Math.abs(bearing) <= 360 ? bearing : bearing % 360;

	return result;
}

/** Local storage key for the jet handling preference. */
const JET_PREFERENCE = 'terrain-sandbox.jet';
/** Local storage key for the grass detail level: 0 off, 1 low, 2 high. */
const GRASS_PREFERENCE = 'terrain-sandbox.grass';
/** localStorage key for whether this browser shows the renderer's statistics under the HUD. */
const DIAGNOSTICS_PREFERENCE = 'terrain-sandbox.diagnostics';
const STATUS_BOX_PREFERENCE = 'terrain-sandbox.status-box';

/** Local storage key for the car's headlight switch, and the positions PHP accepts. */
const CAR_PREFERENCE = 'terrain-sandbox.car';
const HEADLIGHTS = ['auto', 'on', 'off'];

/**
 * Remove a radial dead zone from a stick and rescale the rest to reach full travel.
 * @param {number} x Raw horizontal value, -1 to 1.
 * @param {number} y Raw vertical value, -1 to 1, positive toward the player.
 * @returns {number[]} The filtered stick.
 */
function stick(x, y)
{
	const length = Math.hypot(x, y);

	if(!(length > .15)) return [0,0];

	const scale = (Math.min(1, length) - .15) / (.85 * length);

	return [x * scale, y * scale];
}

/**
 * Read every connected gamepad in the standard layout as one: the stick or trigger pushed furthest wins, and a
 * button counts while any pad holds it.
 * @returns {{axes: number[], buttons: Set<number>, active: ?string}|null} Left X and Y, right X and Y, left and right
 * trigger, the held button indices, and the id of a pad being used this poll; null when no such pad is connected.
 */
function readGamepads()
{
	let found = false, active = null;
	const axes = [0,0,0,0,0,0];
	const buttons = new Set();

	for(const pad of navigator.getGamepads?.() ?? [])
	{
		if(!pad?.connected || pad.mapping !== 'standard') continue;

		found = true;

		const trigger = index => {
			const value = pad.buttons[index]?.value ?? 0;

			return value > .04 ? Math.min(1, (value - .04) / .96) : 0;
		};

		const values = [...stick(pad.axes[0] ?? 0, pad.axes[1] ?? 0)
			, ...stick(pad.axes[2] ?? 0, pad.axes[3] ?? 0)
			, trigger(6), trigger(7)
		];

		values.forEach((value, index) => { if(Math.abs(value) > Math.abs(axes[index])) axes[index] = value; });

		pad.buttons.forEach((button, index) => { if(button.pressed) buttons.add(index); });

		if(values.some(value => Math.abs(value) > .3) || pad.buttons.some(button => button.pressed)) active = pad.id;
	}

	return found ? {axes, buttons, active} : null;
}

/**
 * Pick a pad's button art from its name, as SdlInput::padTheme() does.
 * @param {string} id The pad's id from the Gamepad API.
 * @returns {string} playstation, xbox or generic.
 */
function padTheme(id)
{
	if(/playstation|dualshock|dualsense|sony|054c/i.test(id)) return 'playstation';

	if(/xbox|xinput|microsoft|045e/i.test(id)) return 'xbox';

	return 'generic';
}

/**
 * Show a control's number short enough for its readout: whole numbers from 100, one decimal from 10, and below that
 * at most four decimals with trailing zeros dropped.
 * @param {string|number} value The field's value or a setting.
 * @returns {string} The readout, or the value unchanged when it is not a number.
 */
function readout(value, step)
{
	const number = Number(value);

	if(value === '' || !Number.isFinite(number)) return String(value);

	if(Number(step) === .1) return number.toFixed(1);

	const decimals = Math.abs(number) >= 100 ? 0 : Math.abs(number) >= 10 ? 1 : 4;

	return String(Number(number.toFixed(decimals)));
}

/** Local storage key for the panel tab shown last. */
const TAB_PREFERENCE = 'terrain-sandbox.tab';
/** The player's key and button bindings, as the game's SandboxBindings saves them. */
const BINDINGS_PREFERENCE = 'terrain-sandbox.bindings';
/** The player's best times on the front menu's levels, as the game's BestTimes saves them. */
const RECORDS_PREFERENCE = 'terrain-sandbox.records';
const LAB_OPEN_PREFERENCE = 'terrain-sandbox.lab-open';
const LAB_WIDTH_PREFERENCE = 'terrain-sandbox.lab-width';

/**
 * The Lab's areas in the order of its strip. Each row is the area's name, its label in the strip, its title in the
 * head, its icon as the inside of a 24 by 24 SVG, and the pages it holds, named by their tabs.
 */
const LAB_AREAS = [
	[
		'terrain', 'Terrain', 'Terrain'
		, '<path d="M2.5 19 9 7.5l3.6 6.2 2.6-4L21.5 19Z"/><path d="m7.2 10.7 1.8 1.5 1.8-1.4"/>'
		, ['landscape', 'shape']
	]

	, [
		'roads', 'Roads', 'Roads'
		, '<path d="M8 21 10.4 3M16 21 13.6 3M12 5.5v2M12 10.5v2.5M12 16v3"/>'
		, ['roads', 'circuit', 'journey']
	]

	, [
		'surface', 'Surface', 'Surface'
		, '<path d="m12 3 9 4.5-9 4.5-9-4.5ZM3 12l9 4.5 9-4.5M3 16.5 12 21l9-4.5"/>'
		, ['surface', 'grass', 'water']
	]

	, [
		'sky', 'Sky', 'Sky and weather'
		, '<circle cx="8" cy="8" r="2.8"/><path d="M8 2.2v1.3M2.2 8h1.3M3.9 3.9l.9.9M12.1 3.9l-.9.9'
			+ 'M8.5 20h8.3a3.4 3.4 0 0 0 .6-6.75A4.9 4.9 0 0 0 8.2 14.6 2.75 2.75 0 0 0 8.5 20Z"/>'
		, ['sky', 'weather']
	]

	, [
		'play', 'Play', 'Play'
		, '<circle cx="12" cy="12" r="8.5"/><circle cx="12" cy="12" r="2"/>'
			+ '<path d="M3.8 10.6h6.3M13.9 10.6h6.3M12 14v6.4"/>'
		, ['explore', 'race', 'rally', 'offroad', 'demos']
	]

	, [
		'settings', 'Settings', 'Settings'
		, '<circle cx="12" cy="12" r="7" stroke-width="3.4" stroke-dasharray="3.1 2.4"/>'
			+ '<circle cx="12" cy="12" r="2.6"/>'
		, ['settings']
	]
];

const LAYER_FIELDS = {
	name: ['Layer name', 'Use a name you can recognize when choosing this layer as a mask.']
	, channel: ['Affects', 'Color tints the surface. Relief shades bumps. Both combines the two.']
	, mask: ['Coverage field', 'Choose a feature to cover, such as scree. All uses the whole area within your limits.']
	, parent: ['Within layer mask', 'Use an earlier layer’s coverage, for example to put ripples only on sand.']
	, datum: ['Heights relative to', 'Measure from world zero, the water level, or the tilted rock beds.']

	, color: ['Color', 'The base tint of this layer before its surface detail and pattern are applied.']
	, field: ['Surface detail', 'Varies the tint. Try Joints for fractured rock or Crowns for a leafy canopy.']
	, pattern: ['Pattern']
	, patternColor: ['Pattern color', 'Second tint mixed in by the pattern. Shrubs also uses it for foliage.']

	, reflectivity: ['Reflection strength · 0–1'
		, 'Adds a clear reflective coating. At 1, polished ice catches the sky most strongly at a grazing angle.'
	]
	, roughness: ['Reflection roughness · 0–1'
		, 'Lower values sharpen the reflected sun. Higher values spread the highlight across a frosted surface.'
	]
	, relief: ['Relief source']

	, opacity: ['Coverage · 0–1', 'At 0 the layer disappears. At 1 it has full effect wherever its masks allow.']
	, low: ['Minimum elevation · ft', 'Lower edge of the height band. Raise it to leave lower ground exposed.', 'ft']
	, high: ['Maximum elevation · ft', 'Upper edge of the height band. Lower it to leave higher ground exposed.', 'ft']
	, fade: ['Elevation fade · ft', 'Distance over which the layer blends out at its height limits.', 'ft']

	, slopeLow: ['Minimum slope', 'Raise to keep the layer on steeper ground. Level ground is 0. A 60° slope is 0.5.']
	, slopeHigh: ['Maximum slope', 'Lower this to keep the layer off cliffs. A vertical face is 1.']
	, slopeFade: ['Slope fade', 'Width of the blend at each slope limit. Small values give sharper edges.']

	, noise: ['Boundary noise · ft', 'Shifts an elevation edge up and down where that edge crosses the terrain.', 'ft']
	, scale: ['Boundary noise scale · ft'
		, 'Widens bends along elevation edges when Boundary noise is above zero.'
		, 'ft'
	]
	, period: ['Repeat interval · ft', 'Repeats the height band at this spacing. Use 0 for a single band.', 'ft']

	, patternAmount: ['Pattern amount', 'Increase for a stronger tint or bump pattern. Zero removes the pattern.']
	, patternScale: ['Pattern scale · ft', 'Increase for wider texture features, such as patches or ripples.', 'ft']
	, patternStretch: ['Vertical stretch', 'Values above 1 stretch the texture upward on cliff faces.']
	, strength: ['Relief strength', 'Sets bump intensity. Zero removes these bumps. Negative values invert them.']
	, flatten: ['Flatten underlying relief · 0–1', 'At 1, full coverage smooths away all bumps from earlier layers.']

	, grass: ['Grass grows here'
		, 'Untick to keep standing grass off this layer. Near the car the grass follows the ground the layer shows.'
	]
	, patternGrass: ['Grass on the pattern color'
		, 'Untick to keep grass off the pattern color, such as bare earth between bushes. The base color has a box too.'
	]
};

const RELIEF_HELP = {
	none: 'Keeps the lighting from earlier layers, subject to Flatten underlying relief.'
	, pattern: 'Uses the selected texture for bumps. Pattern scale sets their size and Relief strength their intensity.'
	, ribs: 'Lights the shoulders of winding gullies. Set their width with Gully spacing under Shared field settings.'
	, 'rib-tilt':
		'Relief strength is the maximum tilt in degrees (−32 to 32). Gully spacing changes the size of the grooves.'
	, facets: 'Lights rock slabs and cracks. Set Slab width and Slab height under Shared field settings.'
	, crowns: 'Gives tree crowns rounded highlights. Block and crown spacing in Shared field settings sets their size.'
	, blocks: 'Lights loose stones and boulders. Block and crown spacing in Shared field settings sets their size.'
};

/** Keep unapplied structural edits in the panel while the renderer uses the committed stack. */
// Changes are committed on blur or selection. Keep unfinished number edits across ordinary status updates.

function atmosphereEditor(frame, push)
{
	const list = frame.querySelector('[data-air-list]');
	const template = frame.querySelector('[data-air-template]');
	const add = frame.querySelector('[data-air-add]');
	const preset = frame.querySelector('[data-air-preset]');
	let schema, generation = -1, serial = 0, pending = 0, accepted = '';

	function row(values)
	{
		const el = template.content.firstElementChild.cloneNode(true);

		for(const input of el.querySelectorAll('[data-air-key]'))
		{
			const key = input.dataset.airKey;

			if(key==='top' || key==='bottom')
			{
				input.min = -schema.ceiling;
				input.max = schema.ceiling;
			}

			if(key==='density') input.max = schema.maxDensity;
		}

		configureUnits(el);

		for(const input of el.querySelectorAll('[data-air-key]'))
		{
			const key = input.dataset.airKey;

			if(key==='enabled') input.checked = values[key];
			else setFieldValue(input, values[key]);
		}

		el.querySelector('legend').textContent = values.name;

		return el;
	}

	function submit()
	{
		const rows = [];

		for(const el of list.children)
		{
			const record = {};
			const top = el.querySelector('[data-air-key=top]');
			const base = el.querySelector('[data-air-key=bottom]');
			top.setCustomValidity(top.valueAsNumber <= base.valueAsNumber ? 'Top must be above the base.' : '');

			for(const input of el.querySelectorAll('[data-air-key]'))
			{
				if(!input.reportValidity()) return;

				record[input.dataset.airKey] = input.type==='checkbox'
					? input.checked
					: input.type==='number' ? metricValue(input) : input.value.trim();
			}

			el.querySelector('legend').textContent = record.name;
			rows.push(record);
		}

		pending = ++serial;
		push({type: 'atmosphere-layers', layers: rows, request: pending});
		add.disabled = rows.length >= schema.limit;
	}

	add.onclick = () => {
		if(!schema || list.children.length >= schema.limit) return;

		const names = new Set(Array.from(list.querySelectorAll('[data-air-key=name]'), el => el.value));
		const first = schema.defaults.name;
		let name = first;

		for(let i = 2; names.has(name); ++i) name = first + ' ' + i;
		const el = row({...schema.defaults,name});
		list.append(el);
		submit();
		el.querySelector('[data-air-key=name]').focus();
	};

	preset.onclick = () => {
		pending = ++serial;
		push({type: 'atmosphere-preset', request: pending});
	};

	list.onchange = submit;

	list.onclick = ({target}) => {
		const remove = target.closest('[data-air-remove]');

		if(remove)
		{
			remove.closest('fieldset').remove();
			submit();
			add.focus();
		}
	};

	return {

		configure(value) { schema = value; add.disabled = false; }


		, show(state) {
			if(!schema || !state.atmosphereLayers) return;

			const replaced = generation !== state.generation;

			if(!replaced && pending > state.atmosphereReply) return;

			preset.disabled = state.atmosphereOrigin === 'preset';
			const key = JSON.stringify(state.atmosphereLayers);

			if(!replaced && !pending && key===accepted) return;

			generation = state.generation;
			pending = 0;
			accepted = key;
			const rows = state.atmosphereLayers;

			if(replaced || rows.length !== list.children.length) list.replaceChildren(...rows.map(row));
			else
			for(const [i,el] of Array.from(list.children).entries())
			{
				el.querySelector('legend').textContent = rows[i].name;

				for(const input of el.querySelectorAll('[data-air-key]'))
				{
					const value = rows[i][input.dataset.airKey];

					if(input.type==='checkbox') input.checked = value;
					else if(input!==document.activeElement) setFieldValue(input, value);
				}
			}

			add.disabled = rows.length >= schema.limit;
		}
	};
}

function materialEditor(frame, push, status)
{
	let surface = null;
	const layerBox = frame.querySelector('[data-layer-fields]');
	const fieldBox = frame.querySelector('[data-shared-fields]');
	const inkBox = frame.querySelector('[data-paint-inks]');
	const applyLayers = frame.querySelector('[data-layer-apply]');

	const rowElements = () => [...layerBox.querySelectorAll('details[data-layer]')];
	let appliedIds = [], hiddenIds = [], eyeKey = '';
	let draft = false, materialKey = '', lastValues = '', editorGeneration = -1, serial = 0, submitted = 0;

	const entities = {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'};

	const escaped = value => String(value).replace(/[&<>"']/g, char => entities[char]);

	const title = value => value.replace(/-/g, ' ').replace(/^./, letter => letter.toUpperCase());

	const list = keys => keys.map(key => [key,title(key)]);

	const rowsFrom = records => records.map(row => ({
		...row
		, parent: typeof row.parent==='number' ? records[row.parent]?.id ?? '' : row.parent
	}));

	const structural = new Set(['channel','mask','field','pattern','relief','parent','datum']);
	const fraction = 'type="number" min="0" max="1" step="any" required';
	const inputTypes = {
		name: 'type="text" maxlength="64" required'
		, color: 'type="color"'
		, patternColor: 'type="color"'
		, reflectivity: fraction
		, roughness: fraction
	};

	function layerRow(row, index, rows)
	{
		const menus = {
			channel: list(surface.channels)
			, mask: list(surface.masks)
			, parent: [['', 'Anywhere'], ...rows.slice(0, index).map(r => [r.id, r.name])]

			, datum: list(['absolute','water','beds'])
			, field: list(surface.fields)
			, pattern: list(surface.patterns)
			, relief: list(surface.relief)
		};

		const fields = Object.entries(LAYER_FIELDS).map(([key, [label, help = '', unit = '']]) => {
			const id = `${layerBox.id}-row-${index}-${key}`;
			const increment = unit === 'ft' || key === 'patternStretch' ? .01 : .001;
			const attrs
				= `data-increment="${increment}" data-layer-key="${key}" data-unit="${unit}" aria-describedby="${id}"`;

			let widget;

			if(menus[key])
			{
				const options = menus[key].map(([value, name]) => {
					const selected = value===row[key] ? ' selected' : '';

					return `<option value="${escaped(value)}"${selected}>${escaped(name)}</option>`;
				});

				widget = `<select ${attrs}>${options.join('')}</select>`;
			}
			else if(key === 'grass' || key === 'patternGrass')
				return `<div class="surface-field"><label class="terrain-check"><input ${attrs} type="checkbox"`
					+ `${row[key] ? ' checked' : ''}>${label}</label><small id="${id}">${help}</small></div>`;
			else
			{
				const type = inputTypes[key] ?? 'type="number" step="any" required';
				widget = `<input ${attrs} ${type} value="${escaped(row[key])}">`;
			}

			return `<div class="surface-field"><label class="terrain-field">${label}${widget}</label>
				<small id="${id}">${help}</small></div>`;
		});

		return `<div class="terrain-grid">${fields.join('')}</div><div class="terrain-row">
			<button data-move="-1" ${index ? '' : 'disabled'}>Move up</button>
			<button data-move="1" ${index + 1 < rows.length ? '' : 'disabled'}>Move down</button>
			<button data-remove ${rows.length === 1 ? 'disabled' : ''}>Remove layer</button></div>`;
	}

	function layerControls(el, index)
	{

		const field = key => el.querySelector(`[data-layer-key="${key}"]`);

		const group = key => field(key).closest('.surface-field');

		const show = (keys, visible) => keys.forEach(key => { group(key).hidden = !visible; });

		const color = field('channel').value!=='relief', relief = field('channel').value!=='color';
		const pattern = field('pattern').value!=='none';
		const source = field('relief').value;
		group('relief').querySelector('small').textContent = RELIEF_HELP[source];
		const patternHelp = group('pattern').querySelector('small');

		if(!color && source!=='pattern')
			patternHelp.textContent = 'Choose Pattern as the relief source to use this texture on a relief-only layer.';
		else if(relief && source==='pattern')
			patternHelp.textContent = color
				? 'The same texture tints this layer and shapes its lighting bumps.'
				: 'The texture shapes the bumps that catch the light. Try Ripples on sand.';
		else patternHelp.textContent = 'Blends the pattern color into the base tint. Try Gravel for scattered flecks.';

		show(['field','color','reflectivity','roughness'], color);
		show(['relief','strength'], relief);
		group('strength').querySelector('small').textContent = source==='rib-tilt'
			? 'Maximum tilt in degrees. Negative angles invert the lighting.'
			: LAYER_FIELDS.strength[1];

		group('patternStretch').querySelector('small').textContent = field('pattern').value==='fall-line'
			? 'Length of downhill streaks relative to their spacing.'
			: LAYER_FIELDS.patternStretch[1];

		const spotted = color && (pattern || field('field').value==='shrubs');
		show(['patternColor', 'patternGrass'], spotted);

		// A layer of two colors has a grass box for each, so the first names its color.
		const grassLabel = [...group('grass').querySelector('label').childNodes].find(node => node.nodeType === 3);

		if(grassLabel) grassLabel.textContent = spotted ? 'Grass on the base color' : LAYER_FIELDS.grass[0];

		show(['patternAmount','patternScale','patternStretch'], pattern);

		show(['mask', 'parent', 'datum', 'opacity'], index>0);
		show(['low', 'high', 'fade', 'slopeLow', 'slopeHigh', 'slopeFade'], index>0);
		show(['noise', 'scale', 'period', 'flatten'], index>0);
	}

	function showEye(row, visible)
	{
		const button = row.nextElementSibling;
		const name = row.querySelector('summary').textContent;
		button.disabled = !appliedIds.includes(row.dataset.layer);
		button.setAttribute('aria-pressed', String(visible));
		button.title = button.disabled
			? 'Apply this layer to preview its visibility'
			: `${visible ? 'Hide' : 'Show'} ${name}`;
	}

	// Collapsed layers need only their label and eye. Keep their authored values in
	// the model so applying, reordering and removing layers also works with closed rows.
	let formRows = [], presetValues = false;
	const bindings = new WeakMap();

	function fillLayer(el)
	{
		const binding = bindings.get(el);

		if(!el.open || !binding || binding.filled) return;

		const {index} = binding;
		el.insertAdjacentHTML('beforeend', layerRow(formRows[index], index, formRows));
		configureUnits(el, presetValues);
		layerControls(el, index);
		binding.filled = true;
	}

	layerBox.addEventListener('toggle', event => {
		if(event.target.matches('details[data-layer]')) fillLayer(event.target);
	}, true
	);

	function drawRows(rows, preset = false, incremental = false)
	{
		formRows = rows;
		presetValues = preset;
		const old = new Map(rowElements().map(el => [el.dataset.layer, el]));

		rows.forEach((row, index) => {
			let el = old.get(row.id);

			if(!el)
			{
				const wrap = document.createElement('div');
				wrap.className = 'terrain-layer-row';
				wrap.innerHTML
					= '<details><summary></summary></details><button type="button" class="layer-eye" data-layer-eye>'
						+ eyeIcon + '</button>';

				el = wrap.firstElementChild;
				el.dataset.layer = row.id;
			}

			old.delete(row.id);
			const wrap = el.parentElement;

			if(layerBox.children[index] !== wrap) layerBox.insertBefore(wrap, layerBox.children[index] ?? null);

			el.firstElementChild.textContent = row.name;
			el.nextElementSibling.setAttribute('aria-label', row.name + ' visibility');
			showEye(el, !hiddenIds.includes(row.id));

			const signature = JSON.stringify(
				[row,index,rows.length,rows.slice(0, index).map(r => [r.id,r.name]),preset]
			);

			if(bindings.get(el)?.signature === signature) return;

			const focusKey = el.contains(document.activeElement) ? document.activeElement.dataset.layerKey : null;
			bindings.set(el, {index, signature, filled: false});

			while(el.childElementCount > 1) el.lastElementChild.remove();

			if(el.open && (!incremental || focusKey)) fillLayer(el);

			if(focusKey) el.querySelector('[data-layer-key="' + focusKey + '"]')?.focus({preventScroll: true});
		});

		for(const el of old.values()) el.parentElement.remove();
		frame.querySelector('[data-layer-add]').disabled = rows.length >= surface.limit;
	}

	function editorRows()
	{
		return rowElements().map((el, index) => ({
			...formRows[index]
			, ...Object.fromEntries([...el.querySelectorAll('[data-layer-key]')].map(field => [
				field.dataset.layerKey
				, field.type === 'checkbox' ? field.checked : field.type === 'number' ? metricValue(field) : field.value
			]))
		}));
	}

	function stageLayers()
	{
		draft = true;
		submitted = 0;
		applyLayers.disabled = false;
	}

	function sendRows()
	{
		const rows = editorRows();
		const invalid = layerBox.querySelector('input:invalid');

		if(invalid)
		{
			invalid.closest('details').open = true;
			invalid.reportValidity();

			return;
		}

		submitted = ++serial;
		push({type: 'surface-layers',request: submitted,layers: rows.map(row => ({...row,parent: row.parent || -1}))});
	}

	layerBox.addEventListener('input', event => {
		const field = event.target, key = field.dataset.layerKey;

		if(!key) return;

		if(draft || structural.has(key) || key==='name')
		{
			stageLayers();
			const el = field.closest('[data-layer]');
			layerControls(el, rowElements().indexOf(el));

			return;
		}

		if(field.checkValidity())
			push({
				type: 'surface-edit'
				, id: field.closest('[data-layer]').dataset.layer
				, key
				, value: field.type==='checkbox'
					? field.checked
					: field.type==='number'
						? metricValue(field)
						: field.value
			});
	});

	layerBox.addEventListener('click', event => {
		const button = event.target.closest('button');

		if(!button) return;

		if(button.hasAttribute('data-layer-eye'))
		{
			const row = button.previousElementSibling;
			const visible = button.getAttribute('aria-pressed') !== 'true';
			showEye(row, visible);
			push({type: 'surface-visibility', id: row.dataset.layer, visible});

			return;
		}

		const rows = editorRows(), i = rows.findIndex(row => row.id===button.closest('[data-layer]').dataset.layer);

		if(button.hasAttribute('data-remove'))
		{
			if(rows.some(row => row.parent===rows[i].id))
			{
				status.textContent = 'Choose another parent for the child layers before removing this mask.';

				return;
			}

			rows.splice(i, 1);
		}
		else
		{
			const j = i+Number(button.dataset.move);
			[rows[i],rows[j]] = [rows[j],rows[i]];

			if(rows.some((row, k) => row.parent && !rows.slice(0, k).some(before => before.id===row.parent)))
			{
				status.textContent = 'A parent mask must precede its children.';

				return;
			}
		}

		stageLayers();
		drawRows(rows);
	});

	frame.querySelector('[data-layer-add]').onclick = () => {
		const rows = editorRows();

		if(rows.length>=surface.limit) return;

		let n = rows.length+1;

		while(rows.some(row => row.id==='layer-' + n)) n++;
		rows.push({...surface.layerDefaults,id: 'layer-' + n,name: 'Layer ' + n,parent: ''});
		stageLayers();
		drawRows(rows);
		rowElements().at(-1).open = true;
	};

	applyLayers.onclick = sendRows;

	function replaceStack(preset)
	{
		submitted = ++serial;
		push({type: 'surface-layers',request: submitted,...(preset ? {preset} : {})});
	}

	frame.querySelector('[data-layer-reset]').onclick = () => replaceStack(null);

	const preset = frame.querySelector('[data-layer-preset]');

	frame.querySelector('[data-layer-load]').onclick = () => replaceStack(preset.value);

	function configure(schema)
	{
		surface = schema;

		inkBox.innerHTML = surface.inkKeys.map(
			key => `<label class="terrain-control"><span>${INK_LABELS[key]}</span>
			<input data-ink="${key}" type="color" aria-describedby="${layerBox.id}-paint"></label>`
		).join('');

		fieldBox.innerHTML = surface.fieldKeys.map(key => {
			const [min,max] = surface.ranges[key], [label,step,help,unit = ''] = SHARED_FIELDS[key];
			const id = `${layerBox.id}-shared-${key}`;

			return `<div class="surface-field"><label class="terrain-control"><span>${label}</span>
				<input data-shared="${key}" data-unit="${unit}" aria-describedby="${id}" type="range" min="${min}" max="${max}" step="${step}">
				<output aria-hidden="true"></output></label><small id="${id}">${help}</small></div>`;
		}).join('');

		configureUnits(fieldBox);
	}

	inkBox.oninput = ({target}) => push({type: 'surface-ink',ink: target.dataset.ink,color: target.value});

	fieldBox.oninput = ({target}) => {
		target.nextElementSibling.textContent = readout(target.value);
		push({type: 'surface-field',key: target.dataset.shared,value: metricValue(target)});
	};

	let lastSurface = '';
	const surfaceTab = layerBox.closest('[data-tab-panel]');

	// Reconcile a field on blur even if PHP accepted the same value it had before.
	for(const event of ['input','focusout']) surfaceTab.addEventListener(event, () => { lastSurface = ''; });

	const showSurface = state => {
		if(!surface || !state.surfaceLayers) return;

		const valuesKey = JSON.stringify(state.surfaceLayers);

		const surfaceKey = JSON.stringify([state.generation
			, state.materialReply
			, state.surfaceOrigin
			, state.surfacePreset
			, state.hiddenSurfaceLayers,state.paintInks,state.surfaceFields
		]);

		if(surfaceKey === lastSurface && valuesKey === lastValues && !draft && !submitted) return;

		lastSurface = surfaceKey;


		if(editorGeneration!==state.generation || (submitted && submitted===state.materialReply))
		{
			draft = false;
			submitted = 0;
			materialKey = '';
			lastValues = '';
			editorGeneration = state.generation;
		}

		appliedIds = state.surfaceLayers.map(row => row.id);
		hiddenIds = state.hiddenSurfaceLayers;
		const nextEyeKey = JSON.stringify([appliedIds, hiddenIds]);

		if(eyeKey !== nextEyeKey)
		{
			for(const row of rowElements()) showEye(row, !hiddenIds.includes(row.dataset.layer));
			eyeKey = nextEyeKey;
		}



		if(!draft && valuesKey!==lastValues)
		{
			lastValues = valuesKey;
			const rows = rowsFrom(state.surfaceLayers);

			const key = JSON.stringify(
				rows.map(
					row => [row.id,row.name,row.parent,row.channel,row.field,row.mask,row.pattern,row.relief,row.datum]
				)
			);

			if(key!==materialKey)
			{
				drawRows(rows, state.surfaceOrigin === 'preset', true);
				materialKey = key;
			}
			else
			{
				formRows = rows;

				for(const [i,el] of rowElements().entries())
				{
					for(const field of el.querySelectorAll('[data-layer-key]'))
					{
						if(field.type === 'checkbox') field.checked = rows[i][field.dataset.layerKey];
						else if(field!==document.activeElement)
						setFieldValue(field, rows[i][field.dataset.layerKey], state.surfaceOrigin === 'preset');
					}
				}
			}
		}

		applyLayers.disabled = !draft;

		frame.querySelector(
			'[data-surface-note]'
		).textContent = (state.surfaceOrigin==='authored' ? 'Edited surface · ' : 'Landform preset · ')+title(
			state.surfacePreset
		);

		for(const field of inkBox.querySelectorAll('input'))
		if(field!==document.activeElement)
		field.value = state.paintInks[field.dataset.ink];

		const usesReliefFields = state.surfaceLayers.some(
			row => row.mask!=='all' || row.field!=='plain' || (row.channel!=='color'
				&& !['none','pattern'].includes(row.relief)
			)
		);

		for(const field of fieldBox.querySelectorAll('input'))
		{
			const key = field.dataset.shared;
			field.closest('.surface-field').hidden = !usesReliefFields && key!=='macroVariation';

			if(field!==document.activeElement)
			{
				setFieldValue(field, state.surfaceFields[key]);
				field.nextElementSibling.textContent = readout(field.value);
			}
		}
	};

	return {
		configure

		, show(state) {
			showSurface(state);
			const open = rowElements().filter(el => el.open && !bindings.get(el)?.filled);

			if(open.length) fillLayer(open[0]);

			return open.length > 1;
		}
	};
}

const INK_LABELS = {grassColor: 'Grass', rockColor: 'Rock', sandColor: 'Sand', snowColor: 'Snow', roadColor: 'Road'};

/** Labels, slider steps and inline help for fields sampled by multiple layers. */
const SHARED_FIELDS = {
	gullySize: ['Gully spacing · ft'
		, .5
		, 'Wider spacing spreads out the ribs and the color bands that follow them.'
		, 'ft'
	]

	, blockSize: ['Block and crown spacing · ft'
		, .25
		, 'Increase for larger, more widely spaced rocks and tree crowns.'
		, 'ft'
	]
	, jointWidth: ['Slab width · ft', .5, 'Horizontal spacing between fractures. Increase for wider rock slabs.', 'ft']
	, jointHeight: ['Slab height · ft', .5, 'Vertical spacing between fractures. Increase for taller rock faces.', 'ft']

	, talusAmount: ['Talus', .01, 'Sets the share of moderately steep ground covered by fans of loose rock.']
	, stainAmount: ['Iron stain', .01, 'Increase to cover more of the exposed rock with iron stains.']
	, lichenAmount: ['Lichen', .01, 'Strengthens the gray-green patches on weathered rock.']

	, rockSlopeStart: ['Rock starts · slope', .01, 'Lower this threshold to expose rock on gentler slopes.']
	, rockSlopeEnd: ['Rock covers · slope', .01, 'Slope where the transition from soil to exposed rock finishes.']
	, beachHeight: ['Beach top · ft', 1, 'Height above the water where shore sand begins to thin.', 'ft']
	, beachWidth: ['Beach fade · ft', .5, 'Vertical distance over which sand blends out above the beach top.', 'ft']

	, snowline: ['Snowline · ft', 1, 'World elevation where snow starts. Alpine and vegetation zones follow it.', 'ft']
	, snowTransition: ['Snow fade · ft'
		, 1
		, 'Climb above the snowline needed for full snow cover on gentle ground.'
		, 'ft'
	]

	, alpineStart: ['Alpine rock from · ft', 1, 'Bare rock starts at this height relative to the snowline.', 'ft']
	, alpineEnd: ['Alpine rock to · ft'
		, 1
		, 'Height from the snowline where bare rock replaces the last alpine meadow.'
		, 'ft'
	]
	, snowSlopeStart: ['Snow thins · slope', .01, 'Slope where snow begins to give way to the material underneath.']
	, snowSlopeEnd: ['Snow gone · slope', .01, 'Raise this threshold to keep snow on steeper faces.']

	, macroVariation: ['Variation', .05, 'Varies tint across broad areas and makes snow and vegetation edges wander.']
	, treeline: ['Treeline · ft'
		, 1
		, 'Height of the forest edge relative to the snowline. Negative values lie below it.'
		, 'ft'
	]

	, tundraStart: ['Tundra from · ft'
		, 1
		, 'Height relative to the snowline where tundra begins to replace meadow.'
		, 'ft'
	]
};

function range(label, key, min, max, step, value, unit = '')
{
	return `<label class="terrain-control"><span>${label}</span><input data-value="${key}"`
		+ ` data-unit="${unit}" type="range" min="${min}" max="${max}" step="${step}" value="${value}">`
			+ `<output data-output="${key}">${value}</output></label>`;
}

/**
 * Make a field take the whole row of its page.
 * @param {string} field Markup of one field.
 * @returns {string} The same field, marked wide.
 */
function wide(field)
{
	return field.replace('class="terrain-', 'class="terrain-wide terrain-');
}

function weatherRange(label, key, min, max, step, value)
{
	return `<label class="terrain-control"><span>${label}</span><input type="range" data-weather="${key}"`
		+ ` min="${min}" max="${max}" step="${step}" value="${value}"><output>${value}</output></label>`;
}

function weatherButton(name)
{
	return `<button type="button" data-weather-preset="${name.toLowerCase()}">${name}</button>`;
}

let labCount = 0;

function markup(journeyMarkup, grassMarkup, offroadMarkup)
{
	const weatherPresets = ['Clear', 'Cloudy', 'Rain', 'Snow', 'Storm'].map(weatherButton).join('');

	// Each group of weather controls shows the few most people touch. The rest fold away under More.
	const cloudControls = [
		weatherRange('Cloud cover · %', 'coverage', 0, 100, 1, 0)
		, weatherRange('Altitude above sea level · ft', 'altitude', 100, 30000, 100, 3500)
		, weatherRange('Wind speed · mph', 'wind', 0, 150, 1, 12)
		, weatherRange('Wind heading · °', 'heading', 0, 360, 1, 90)
	].join('');

	const cloudMore = [
		weatherRange('Cloud shadow · %', 'shadow', 0, 100, 1, 45)
		, weatherRange('Light through the cloud · %', 'cloudLight', 0, 100, 1, 50)
		, weatherRange('Storm darkness · %', 'stormDark', 0, 100, 1, 0)
		, weatherRange('Sun rays through gaps · %', 'sunRays', 0, 300, 5, 100)
		, weatherRange('Shadows between the rays · %', 'rayShadow', 0, 100, 1, 50)
		, weatherRange('How far the rays run · % of the view height', 'raySpread', 20, 250, 5, 100)
	].join('');

	const precipitationControl = weatherRange('Intensity · %', 'intensity', 0, 100, 1, 0)
		+ weatherRange('Rainbow · %', 'rainbow', 0, 300, 5, 100)
		+ weatherRange('Second rainbow · %', 'rainbowSecond', 0, 200, 5, 100)
		+ weatherRange('Tire mist on a wet road · %', 'mist', 0, 250, 5, 100)
		+ weatherRange('Mist rises · m', 'mistRise', .3, 3, .05, 1.2)
		+ weatherRange('Mist hangs · s', 'mistSeconds', .3, 3, .05, 1.4)
		+ weatherRange('No mist this near the camera · m', 'mistNear', 0, 20, .5, 6);

	const lightningControls = weatherRange('How often it strikes · %', 'lightning', 0, 100, 1, 0);

	const lightningMore = [
		weatherRange('Strike lasts · s', 'boltSeconds', .3, 2, .05, .8)
		, weatherRange('Land and cloud darken · %', 'flashDark', 0, 100, 1, 70)
		, weatherRange('Glow in the cloud · %', 'flashGlow', 0, 200, 5, 100)
		, weatherRange('Flash lights the land · %', 'flashLight', 0, 100, 5, 0)

		, weatherRange('Bolt thickness · %', 'boltWidth', 25, 400, 5, 100)
		, weatherRange('Zigzag · %', 'boltZigzag', 0, 200, 5, 100)
		, weatherRange('Forks · %', 'boltForks', 0, 100, 10, 100)
		, weatherRange('Reach for high ground · m', 'boltReach', 0, 1500, 50, 800)

		, weatherRange('Thunder · %', 'thunder', 0, 200, 5, 100)
		, weatherRange('The strike itself is heard within · m', 'thunderStrike', 500, 8000, 100, 2500)
		, weatherRange('Half as loud at · m', 'thunderCarry', 300, 5000, 100, 1200)
		, weatherRange('Air takes the top end over · m', 'thunderMuffle', 300, 3000, 50, 900)
		, weatherRange('Bass lift · dB', 'thunderBass', -6, 14, .5, 4)
		, weatherRange('Rolling echoes · %', 'thunderRoll', 0, 200, 5, 100)
	].join('');

	const roadSnowControl = weatherRange('Most snow on roads · %', 'roadSnow', 0, 100, 1, 100);

	const fogControls = weatherRange('Fog banks: uneven layers · %', 'fogBanks', 0, 100, 5, 50)
		+ weatherRange('Halo round tail lamps in fog · %', 'lampHalos', 0, 200, 5, 100);

	const fireworkControls = [
		weatherRange('Shells per minute', 'fireworks', 0, 120, 1, 0)
		, weatherRange('Burst size · %', 'fireworkSize', 50, 300, 5, 100)
		, weatherRange('Burst height · m', 'fireworkHeight', 80, 500, 10, 200)
	].join('');

	const cpuDifficulty = '<label class="terrain-field">CPU difficulty<select data-value="cpuDifficulty">'
		+ '<option value="easy">Easy</option><option value="normal">Normal</option>'
		+ '<option value="hard" selected>Hard</option></select></label>';

	const lapSelector = '<select data-value="gateLaps">' + Array.from({length: 20}, (_, i) =>
		`<option value="${i+1}">${i+1}</option>`
	).join('') + '<option value="0">∞ · Endless</option></select>';

	const hintPrefix = `landform-${++labCount}`;

	const circuitNumber = (key, label, unit, initial, bounds, automatic = '') => {
		const hint = `${hintPrefix}-${key}`;
		const suffix = unit === 'gradeCostAt20' ? '%' : unit;
		const attrs = initial === null
			? `data-automatic placeholder="${automatic}"`
			: `data-circuit-initial="${initial}" value="${initial}"`;

		const caption = initial === null
			? (automatic ? `Default ${automatic.toLowerCase()}` : '')
			: `Default ${circuitDisplay(initial, unit)}${suffix === '%' ? '' : ' '}${suffix}`;

		return `<div class="landform-field"><label class="terrain-field">${label} · ${suffix}
			<input data-value="${key}" data-unit="${unit}" aria-describedby="${hint}" type="number" ${bounds} ${attrs}></label>
			<small id="${hint}" data-circuit-default="${key}">${caption}</small></div>`;
	};

	const landscapeOptions = [
		['coast', 'Coast']
		, ['mountain', 'Mountain Ridges']
		, ['canyon', 'Canyon']
		, ['limestone', 'Limestone Plain']
		, ['basalt-fjords', 'Basalt Fjords']

		, ['amber-dunes', 'Amber Dunes']
		, ['arctic-meltwater', 'Arctic Meltwater']
		, ['tidal-lagoon', 'Tidal Lagoon']
		, ['red-mesas', 'Red Mesas']
		, ['heather-moor', 'Heather Moor']
		, ['salt-pans', 'Salt Pans']
		, ['cinder-highlands', 'Cinder Highlands']

		, ['rolling-prairie', 'Rolling Prairie']
		, ['river-valley', 'River Valley &amp; Floodplain']
		, ['wooded-foothills', 'Wooded Foothills']
		, ['high-desert-steppe', 'High Desert Steppe']
		, ['alaska-range', 'Alaska Range']
		, ['chalk-headlands', 'Chalk Headlands']
		, ['karst-bay', 'Karst Bay']

		, ['tepui-highlands', 'Tepui Highlands']
		, ['painted-badlands', 'Painted Badlands']
		, ['emerald-ridges', 'Emerald Ridges']
		, ['autumn-folds', 'Autumn Folds']
		, ['namib-coast', 'Namib Coast']
		, ['black-sand-coast', 'Black Sand Coast']

		, ['yardang-desert', 'Yardang Desert']
		, ['rice-terraces', 'Terrace Farms']
		, ['boreal-lakes', 'Boreal Lakes']
		, ['paamayim-nekudotayim', 'Paamayim Nekudotayim']
	];

	const option = ([value, label]) => `<option value="${value}">${label}</option>`;

	const journeyOptions = selected => landscapeOptions.map(
		([value, label]) => `<option value="${value}"${value === selected ? ' selected' : ''}>${label}</option>`
	).join('');

	const surfaceOptions = landscapeOptions.flatMap(
		row => row[0] === 'canyon' ? [row, ['canyon-v1', 'Early Canyon']] : [row]
	);

	const surfaceId = `surface-${labCount}`;

	// The Sculpt page's tools. Gates and balloons have their own buttons on the pages that use them.
	const toolButtons = [
		['navigate', 'Move view']
		, ['raise', 'Raise']
		, ['lower', 'Lower']
		, ['flatten', 'Flatten']
		, ['smooth', 'Smooth']
		, ['crater', 'Crater']

		, ['material', 'Paint']
		, ['road', 'Road points']
	].map(
		([tool, label]) => `<button type="button" data-tool-pick="${tool}" aria-pressed="${tool === 'navigate'}">`
			+ `${label}</button>`
	).join('');

	// An area with no page yet stays in the strip, switched off, so the strip keeps its final order.
	const areaStrip = LAB_AREAS.map(
		([area, label, , icon, pages]) => `<button type="button" data-lab-area="${area}"`
			+ ` aria-pressed="${area === LAB_AREAS[0][0]}"`
			+ `${pages.length ? '' : ' disabled title="Arrives with the next step"'}>`
			+ `<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">${icon}</svg>`
			+ `<span>${label}</span></button>`
	).join('');

	const presetOptions = landscapeOptions.map(option).join('');

	return `<style>
	.terrain-sandbox{container:terrain-view / size;--lab-inset:12px;--lab-width:clamp(380px,var(--lab-user-width,600px),calc(100cqw - 76px));--lab-slide:translateX(100%);position:relative;width:100%;height:100%;min-height:320px;overflow:hidden;background:#101f28;color:#edf4ee;font:14px/1.4 system-ui,sans-serif}
	.terrain-sandbox:has(.terrain-instruments:not([hidden])){--radar-room:min(20cqh,18cqw)}.terrain-sandbox{--instrument-inset:32px}.terrain-flight-map{position:absolute;left:calc(var(--instrument-inset) - var(--chart-padding));bottom:calc(var(--instrument-inset) - var(--chart-padding));pointer-events:none}.terrain-sandbox.has-flight-map .terrain-hud{bottom:calc(var(--flight-map-size) + var(--instrument-inset) + var(--chart-padding) + 8px)}.terrain-road-preview{position:absolute;inset:0;width:100%;height:100%;pointer-events:none;overflow:hidden}.terrain-road-preview path{stroke:#efc275;stroke-width:3;fill:none;filter:drop-shadow(0 1px 2px #000);vector-effect:non-scaling-stroke}.terrain-road-preview circle{fill:#102822;stroke:#efc275;stroke-width:2}.terrain-road-preview text{fill:#fff;font:700 12px system-ui,sans-serif;text-anchor:middle;dominant-baseline:central}
	.terrain-sandbox:has(.terrain-speedometer:not([hidden])){--radar-room:var(--speedometer-size)}.terrain-instrument-space{position:absolute;inset:0 var(--lab-room,0px) 0 0;pointer-events:none;transition:right .22s cubic-bezier(.2,.7,.2,1)}
	.terrain-speedometer{position:absolute;right:var(--instrument-inset);bottom:var(--instrument-inset);pointer-events:none}
	.in-cockpit:not(:has(.terrain-panel[open])) .terrain-hud{display:none}.in-cockpit:not(:has(.terrain-panel[open])) .terrain-hud:has([data-race]:not([hidden])){display:block;bottom:52px}.in-cockpit:not(:has(.terrain-panel[open])) .terrain-hud>:not([data-race]){display:none}.terrain-note a{color:inherit}/* The online lobby gives the element that holds the canvas an inline position. The stage must go on filling the frame, or the picture keeps the shape it started with and its lower edge leaves the view. */.terrain-stage{position:absolute!important;inset:0}
	.terrain-sandbox button,.terrain-sandbox select,.terrain-sandbox input[type=number],.terrain-sandbox input[type=text]{box-sizing:border-box;background:#244437;color:#fff;border:1px solid #658271;border-radius:6px;min-height:34px;padding:5px 9px;font:inherit}
	.terrain-sandbox button{cursor:pointer}.terrain-sandbox button:hover{background:#355e4b}.terrain-sandbox button:disabled{opacity:.45;cursor:default}.terrain-sandbox :focus-visible{outline:2px solid #efc275;outline-offset:2px}.terrain-sandbox input{accent-color:#e5bc75}.terrain-sandbox input[type=range]{min-width:0;width:100%}@media(pointer:coarse){.terrain-sandbox input[type=range]{min-height:32px}}
	.terrain-note{color:#bdd2c7}.terrain-check{display:flex;align-items:center;gap:8px}.terrain-hud{position:absolute;left:16px;bottom:16px;box-sizing:border-box;max-width:calc(100% - 32px);pointer-events:none;text-shadow:0 1px 4px #000;background:#102822ac;border-radius:8px;padding:10px 12px}.terrain-hud p{margin:2px 0}.terrain-hud pre{font:11px/1.5 ui-monospace,monospace;color:#c1d4c6;margin:8px 0 0;white-space:pre-wrap}.terrain-pending{color:#efc275}.terrain-race{font-variant-numeric:tabular-nums;font-weight:600;color:#fff}.terrain-sizes{white-space:pre-line}.terrain-sandbox [hidden]{display:none!important}
	.terrain-split-time{position:absolute;width:1px;height:1px;padding:0;overflow:hidden;clip-path:inset(50%);white-space:nowrap}
	[data-journey-sign]{color:#ffe1a2;font-weight:600}
	[data-journey-progress]:empty,[data-journey-error]:empty{display:none}
	.terrain-sandbox.has-race-clock{--clock-room:clamp(46px,9.5cqh,82px)}
	.has-race-clock .terrain-control-hints{max-width:min(max(235px,36%),calc(64% - 16px))}
	/* The Lab is a bar docked to the right edge, as tall as the view. It covers the view instead of squeezing it, and the
	   things it would cover move left by --lab-room. Closed, its box is the round button in the top corner. */
	.terrain-sandbox:where(:not(.terrain-screenshot-view)):has(.terrain-panel[open]:not(.lab-leaving))>*{--lab-room:var(--lab-width)}
	/* The front menu hides the Lab, so nothing makes room for it, as when the menu's demo shows the speedometer. */
	.terrain-sandbox.terrain-front-menu:has(.terrain-panel[open]:not(.lab-leaving))>*{--lab-room:0px}
	.terrain-panel{
		--header-height:48px;--rail-width:64px;
		position:absolute;z-index:1;top:0;right:0;bottom:0;width:var(--lab-width);box-sizing:border-box;
		color:#edf4ee;background:#112a24;border-left:1px solid #668477;box-shadow:-8px 0 28px #0717134d
	}
	.terrain-sandbox:has(.terrain-instruments:not([hidden])) .terrain-panel[open]{bottom:var(--radar-room)}
	.terrain-panel:not([open]){top:calc(var(--lab-inset) + var(--clock-room,0px));right:var(--lab-inset);bottom:auto;width:44px;height:44px;background:none;border:0;border-radius:50%;box-shadow:none}
	.terrain-panel.lab-entering{animation:lab-slide .22s cubic-bezier(.2,.7,.2,1)}
	.terrain-panel.lab-leaving{animation:lab-slide .2s cubic-bezier(.6,0,.9,.4) reverse forwards}
	@keyframes lab-slide{from{transform:var(--lab-slide)}}
	/* The handle is the same round button open or closed. Open, it rides just outside the bar's edge, so when the bar
	   has slid away it is exactly where the closed button sits. */
	.terrain-panel>summary{
		position:absolute;top:calc(var(--lab-inset) + var(--clock-room,0px));right:calc(100% + var(--lab-inset) + 1px);box-sizing:border-box;width:44px;height:44px;
		display:flex;align-items:center;justify-content:center;list-style:none;cursor:pointer;
		background:#19382f;color:#fff7de;border:1px solid #668477;border-radius:50%;box-shadow:0 6px 24px #07171366
	}
	.terrain-panel:not([open])>summary{position:static}
	.terrain-panel>summary::-webkit-details-marker{display:none}
	.terrain-panel>summary:hover{background:#254737}
	.terrain-panel[open]>summary .lab-sliders{display:none}
	.terrain-panel[open]>summary::after{content:"";width:9px;height:9px;margin-left:-4px;border:solid currentColor;border-width:2px 2px 0 0;transform:rotate(45deg)}
	.lab-title{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}
	.terrain-demo-status{position:absolute;top:10px;left:calc(50% - var(--lab-room,0px)/2);transform:translateX(-50%);padding:4px 9px;border-radius:5px;background:#102822d9;color:#fff7de;font-variant-numeric:tabular-nums;pointer-events:none}

	.terrain-menu-live{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}

	.terrain-menu-open:not(.terrain-screenshot-view) .terrain-stage{right:var(--lab-room,0px);top:var(--menu-top,0px)}
	.terrain-front-menu :is(.terrain-panel,.terrain-split-time,.terrain-demo-status,.terrain-road-preview,.terrain-hud,.terrain-control-hints,.terrain-speedometer,.terrain-flight-map,.terrain-instruments,.terrain-race,.terrain-credit-space),
	.terrain-screenshot-view .terrain-panel,
	.terrain-menu-open:not(.terrain-screenshot-view) :is(.terrain-split-time,.terrain-demo-status,.terrain-road-preview,.terrain-hud,.terrain-control-hints,.terrain-speedometer,.terrain-flight-map,.terrain-instruments,.terrain-race,.terrain-credit-space){visibility:hidden}
	.terrain-front-demo :is(.terrain-speedometer,.terrain-flight-map,.terrain-instruments,.terrain-race,.terrain-split-time){visibility:visible}
	/* The finish prompt occupies the bottom 42 pixels of the fitted 1280 by 720 menu page. */
	.has-journey-prompt :is(.terrain-hud,.terrain-credit-space){translate:0 max(-5.84cqh,-3.29cqw)}
	.terrain-front-curtain :is(.terrain-split-time,.terrain-demo-status,.terrain-road-preview,.terrain-hud,.terrain-control-hints,.terrain-speedometer,.terrain-flight-map,.terrain-instruments,.terrain-race,.terrain-credit-space){opacity:0;transition:opacity 1s linear}
	.lab-music{flex:none;display:flex;align-items:center;gap:3px}
	.terrain-sandbox [data-tool-pick][aria-pressed=true]{background:#5a4a25;border-color:#e5bc75;color:#fff4d3;box-shadow:inset 0 0 0 1px #e5bc75}
	.lab-music button{display:grid;place-items:center;width:32px;min-height:32px;padding:0;border-color:transparent;background:transparent;color:#e2ebe1}
	.lab-music button:hover{background:#355747}
	.lab-music button[aria-pressed=true]{color:#f2cc82;background:#304c3e}
	.lab-music i{display:block;width:15px;height:14px;background:currentColor}
	[data-music-play] i{clip-path:polygon(15% 0,95% 50%,15% 100%)}
	[data-music-pause] i{background:linear-gradient(to right,transparent 6%,currentColor 6% 38%,transparent 38% 62%,currentColor 62% 94%,transparent 94%)}
	[data-music-prev] i,[data-music-next] i{clip-path:polygon(0 0,20% 0,20% 47%,100% 0,100% 100%,20% 53%,20% 100%,0 100%)}
	[data-music-next] i{transform:scaleX(-1)}
	.lab-sliders{display:grid;gap:4px;width:19px;color:#edcb82}
	.lab-sliders i{position:relative;height:2px;background:currentColor;border-radius:2px}
	.lab-sliders i::after{content:"";position:absolute;left:3px;top:-2px;width:4px;height:6px;border-radius:2px;background:currentColor;box-shadow:0 0 0 1px #19382f}
	.lab-sliders i:nth-child(2)::after{left:12px}
	.lab-bar{position:absolute;inset:0;display:grid;grid-template-columns:var(--rail-width) minmax(0,1fr);overflow:hidden}
	.lab-resize{position:absolute;z-index:2;top:0;bottom:0;left:-5px;width:9px;cursor:ew-resize;touch-action:none}
	.lab-resize:is(:hover,:focus-visible),.lab-resizing .lab-resize{background:linear-gradient(#e5bc75,#e5bc75) 4px 0/2px 100% no-repeat}
	.lab-resizing{cursor:ew-resize;user-select:none}
	/* The strip of areas down the bar's inner edge. An area holds one page or a few, which the row of tabs switches. */
	.lab-areas{display:flex;flex-direction:column;justify-content:flex-start;align-items:stretch;gap:2px;padding:8px 0;background:#0e231d;border-right:1px solid #2f4a3d;overflow:auto;scrollbar-width:none}
	.lab-areas button{display:grid;justify-items:center;gap:3px;min-height:58px;padding:8px 2px 6px;border:0;border-left:3px solid transparent;border-radius:0;background:transparent;color:#a9bfb1;font-size:11px;line-height:1.1}
	.lab-areas button:hover{background:#1b3a2f;color:#e8f0e7}
	.lab-areas button[aria-pressed=true]{background:#19382f;color:#fff4d3;border-left-color:#e5bc75}
	.lab-areas svg{width:22px;height:22px;fill:none;stroke:currentColor;stroke-width:1.7;stroke-linecap:round;stroke-linejoin:round}
	.lab-workspace{display:flex;flex-direction:column;min-width:0;min-height:0;container:terrain-lab / inline-size}
	.lab-head{flex:none;display:flex;align-items:center;gap:8px;height:var(--header-height);padding:0 6px 0 16px;background:#19382f;border-bottom:1px solid #2f4a3d}
	.lab-head p{display:grid;flex:1;min-width:0;margin:0}
	.lab-eyebrow{font-size:10.5px;letter-spacing:.09em;text-transform:uppercase;color:#a9bfb1}
	.lab-area-title{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:16px;font-weight:650;color:#fff7de}
	.lab-pages{flex:1;overflow:auto;overscroll-behavior:contain;min-height:0;padding:16px;scrollbar-gutter:stable;scrollbar-width:thin;scrollbar-color:#819a8b transparent}
	.terrain-tabs{display:flex;flex:none;gap:3px;padding:4px 8px;background:#0e231d;border-bottom:1px solid #446050}
	.terrain-tabs[hidden]{display:none}
	.terrain-tabs [role=tab]{flex:1 1 0;min-width:0;min-height:32px;padding:4px 0;font-size:13px;border-color:transparent;background:transparent;color:#c9d6cb}
	.terrain-tabs [role=tab][aria-selected=true]{background:#304c3e;color:#fff4d3;box-shadow:inset 0 -2px #e5bc75}
	@media(prefers-reduced-motion:reduce){.terrain-panel:is(.lab-entering,.lab-leaving){animation-duration:.01s}.terrain-instrument-space{transition:none}}
	.terrain-section .terrain-layer-row>details>summary{padding-right:48px;overflow-wrap:anywhere}
	.terrain-panel .layer-eye{position:absolute;right:5px;top:4px;display:grid;place-items:center;width:32px;height:32px;min-height:32px;padding:5px;background:transparent;border-color:transparent;color:#e2ebe1}
	.terrain-panel .layer-eye:hover{background:#355747}.layer-eye svg{width:20px;height:20px}
	.layer-eye .eye-slash{display:none}.layer-eye[aria-pressed=false] .eye-slash{display:block;stroke-width:2.4}
	/* The foot of the bar is on every page: what waits to be applied, then the file and the view. */
	.lab-foot{flex:none;display:grid;gap:8px;padding:8px 12px;background:#0e231d;border-top:1px solid #446050}
	.lab-pending{display:grid;gap:6px}
	.lab-pending[hidden],.lab-pending p[hidden]{display:none}
	.lab-pending p{display:flex;align-items:center;gap:8px;margin:0;padding:4px 4px 4px 10px;border-left:3px solid #e5bc75;background:#2b2a17;border-radius:0 6px 6px 0;font-size:13px;color:#fff4d3}
	.lab-pending span{flex:1;min-width:0}
	.terrain-sandbox .lab-pending button{min-height:30px;padding:3px 10px}
	.terrain-sandbox .lab-pending button:first-of-type{background:#dfbd79;color:#18271e;border-color:#e9cd94;font-weight:700}
	.terrain-sandbox .lab-pending button:first-of-type:hover{background:#edd095}
	.lab-file>*{flex:1 1 0}
	@container terrain-view (max-width:560px){
		/* On a narrow view the bar becomes a sheet across the top that slides up, with the areas in a row. */
		.terrain-sandbox>*{--sheet-height:min(66cqh,calc(100cqh - 16px - var(--radar-room,0px) - var(--clock-room,0px)))}
		.terrain-panel{--lab-inset:8px;--header-height:38px;--lab-slide:translateY(-100%);top:var(--clock-room,0px);left:0;bottom:auto;width:auto;height:var(--sheet-height);border-left:0;border-bottom:1px solid #668477;box-shadow:0 8px 28px #0717134d}
		.terrain-sandbox:has(.terrain-instruments:not([hidden])) .terrain-panel[open]{bottom:auto}
		.terrain-panel:not([open]){left:auto;height:44px}
		.terrain-panel>summary{top:calc(100% + var(--lab-inset));right:var(--lab-inset)}
		.terrain-panel[open]>summary::after{margin:4px 0 0;transform:rotate(-45deg)}

		.terrain-sandbox:has(.terrain-panel[open]:not(.lab-leaving))>*{--lab-room:0px;--menu-top:calc(var(--sheet-height) + var(--clock-room,0px))}
		.lab-bar{grid-template-columns:minmax(0,1fr);grid-template-rows:auto minmax(0,1fr)}
		.lab-resize{display:none}
		.lab-areas{flex-direction:row;padding:0 4px;border-right:0;border-bottom:1px solid #2f4a3d}
		.lab-areas button{flex:1 1 0;min-height:46px;padding:5px 2px 4px;border-left:0;border-bottom:3px solid transparent}
		.lab-areas button[aria-pressed=true]{border-bottom-color:#e5bc75}
		.terrain-tabs [role=tab]{min-height:30px}
	}
	.terrain-sandbox:has(.terrain-speedometer:not([hidden])){--map-room:0px}
	.terrain-sandbox.has-flight-map:has(.terrain-speedometer:not([hidden])){--map-room:calc(var(--flight-map-size) + var(--instrument-inset) + var(--chart-padding))}
	.terrain-sandbox{--credit-left:12px}
	.terrain-sandbox.has-flight-map{--credit-left:calc(var(--instrument-inset) + var(--flight-map-size) + var(--chart-padding) + 8px)}
	.terrain-sandbox:has(.terrain-speedometer:not([hidden])){--credit-right:calc(var(--speedometer-size) + var(--instrument-inset) + 8px)}
	.terrain-credit-space{position:absolute;z-index:2;left:var(--credit-left);bottom:10px;width:min(580px,calc(100% - var(--credit-left) - var(--credit-right,12px) - var(--lab-room,0px)));container:music-credit / inline-size;pointer-events:none}
	.terrain-music-credit{box-sizing:border-box;display:flex;align-items:center;width:max-content;max-width:100%;height:128px;gap:18px;padding:12px 20px 12px 14px;border-radius:14px;background:#102822ed;color:#edf4ee}
	.terrain-music-credit img{width:96px;height:96px;object-fit:contain;flex:none}
	.terrain-music-credit div{min-width:0}.terrain-music-credit strong,.terrain-music-credit span,.terrain-music-credit small{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;line-height:1.25}
	.terrain-music-credit strong{font-size:28px}.terrain-music-credit span{font-size:26px}.terrain-music-credit small{font-size:22px;color:#c2d2c8}
	@container music-credit (min-width:256px) and (max-width:330px){
		.terrain-music-credit{gap:8px;padding-inline:10px}
		.terrain-music-credit img{width:80px;height:80px}
		.terrain-music-credit strong{font-size:22px;white-space:normal;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical}
		.terrain-music-credit span{font-size:20px}.terrain-music-credit small{font-size:16px}
	}
	@container music-credit (max-width:255px){
		.terrain-music-credit{flex-direction:column;justify-content:center;gap:4px;padding:6px 8px}
		.terrain-music-credit img{width:56px;height:56px}.terrain-music-credit div{max-width:100%;text-align:center}
		.terrain-music-credit strong{font-size:18px}.terrain-music-credit span{font-size:16px}.terrain-music-credit small{font-size:14px}
	}
	@container music-credit (max-width:108px){
		.terrain-music-credit{position:absolute;bottom:calc(var(--speedometer-size,0px) + var(--instrument-inset) + 8px);flex-direction:row;height:96px;gap:8px;max-width:calc(100cqw + var(--credit-right,12px) - 12px)}
		.terrain-music-credit div{text-align:left}
	}
	.terrain-sandbox:has(.terrain-music-credit:not([hidden])) .terrain-hud{margin-bottom:134px}
	.terrain-sandbox:has(.terrain-speedometer:not([hidden])) .terrain-hud{left:calc(16px + var(--map-room));bottom:16px;max-width:calc(100% - var(--map-room) - var(--speedometer-size) - var(--instrument-inset) - 48px - var(--lab-room,0px))}
	.terrain-sandbox.stack-map-hud:has(.terrain-speedometer:not([hidden])) .terrain-hud{
		left:16px;right:auto;max-width:calc(100% - var(--lab-room,0px) - 32px);
		bottom:calc(var(--instrument-inset) + max(var(--speedometer-size),var(--flight-map-size) + var(--chart-padding)) + 8px)
	}
	@container terrain-view (max-width:560px){
		.terrain-sandbox.has-race-clock:has(.terrain-speedometer:not([hidden])) .terrain-hud{
			left:10px;right:10px;bottom:calc(var(--speedometer-size) + var(--instrument-inset) + 8px);max-width:none
		}
	}
	@container terrain-view (min-width:960px){
		.terrain-panel[open]~.terrain-hud{max-width:calc(100% - var(--lab-width) - 48px)}
	}
	.terrain-control-hints{position:absolute;top:12px;left:12px;display:flex;flex-wrap:wrap;align-items:center;gap:3px 12px;box-sizing:border-box;max-width:min(max(235px,36%),calc(100% - 24px));padding:6px 9px;font-size:15px;background:#102822d9;border-radius:6px;color:#edf4ee;pointer-events:none}
	.has-package-notice .terrain-control-hints{max-width:min(max(235px,36%),calc(50% - clamp(124px,27cqh,250px) - 18px))}
	@container terrain-view (max-width:560px){.has-package-notice .terrain-control-hints{visibility:hidden}}
	.terrain-control-hints>span{max-width:100%}
	.terrain-hint-button{display:inline-block;vertical-align:middle;background-image:var(--hint-buttons);background-repeat:no-repeat}
	@keyframes terrain-finish-pulse{50%{opacity:.4}}
	@media(prefers-reduced-motion:no-preference){.terrain-finish{animation:terrain-finish-pulse .8s ease-in-out 3}}
	@media(max-width:640px){.terrain-sandbox:has(.terrain-panel:not([open])) .terrain-hud:has([data-race]:not([hidden])) [data-diagnostics]{display:none}}
	/* ---- The Lab's layout kit. Every page is laid out with these few parts, so things line up from page to page. ---- */
	.terrain-panel{--rule:#2c483b;--quiet:#a9bfb1;--gold:#e5bc75;--page:20px;--gap:14px}
	.lab-pages{padding:var(--page)}
	/* A page is a grid of two equal columns. Everything on it spans both, except a field, which takes one. The space
	   between things is a margin above each, and the grid starts that much higher, so its first row sits at the top. */
	.terrain-section,.terrain-grid,.terrain-surface-group{display:grid;grid-template-columns:minmax(0,1fr);gap:0 16px;margin-top:calc(-1*var(--gap))}
	/* Headings divide a page. Each has a rule above it, and the first on a page needs none. */
	.terrain-panel h2{margin:0;padding:16px 0 0;border-top:1px solid var(--rule);font-size:11.5px;font-weight:700;letter-spacing:.09em;text-transform:uppercase;color:#d9c48f}
	.terrain-panel :is(h2:first-child,details+h2,style+h2){padding-top:0;border-top:0}
	.terrain-panel .terrain-note{margin:0;font-size:12.5px;line-height:1.5;color:var(--quiet)}
	.terrain-panel :is(.terrain-section,.terrain-grid,.terrain-surface-group)>*{min-width:0;grid-column:1/-1;margin-top:var(--gap)}
	.terrain-panel :is(.terrain-section,.terrain-grid,.terrain-surface-group)>:is(.terrain-section,.terrain-grid){margin-top:0}
	/* A field is three rows of the grid: its label, its control and its hint. The fields of one row share those rows, so
	   their labels end on one line, their controls sit on one line and their hints start on one line, however long a
	   label or a hint runs. */
	.terrain-panel .terrain-field{display:grid;align-items:end;gap:0;color:#e8f0e7;font-size:13px;font-weight:550;line-height:1.3}
	.terrain-panel .terrain-field>*{margin-top:6px}
	.terrain-control{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:0 8px;font-size:13px;line-height:1.3}
	.terrain-control>:is(span,label[for]){grid-row:1;grid-column:1;font-weight:550;color:#e8f0e7}
	.terrain-control>[data-solar-time]{grid-row:1;grid-column:2;max-width:9em}
	.terrain-control>output{grid-row:1;grid-column:2;font-variant-numeric:tabular-nums;color:#eed194}
	.terrain-control>input[type=range]{grid-row:2;grid-column:1/-1;align-self:center;margin:6px 0 2px}
	.terrain-control>:is(select,input[type=color]){grid-row:2;grid-column:1/-1;margin-top:6px}
	.terrain-control:has(>:is(select,input[type=color]))>span{grid-column:1/-1}
	.terrain-panel :is(.terrain-section,.terrain-grid,.terrain-surface-group)>:is(.terrain-field,.terrain-control,.landform-field,.surface-field){grid-column:auto;grid-row:span 3;display:grid;grid-template-rows:subgrid;row-gap:0}
	.terrain-panel :is(.terrain-section,.terrain-grid,.terrain-surface-group)>:is(.landform-field,.surface-field)>:is(.terrain-field,.terrain-control){grid-row:1/span 2;display:grid;grid-template-rows:subgrid;row-gap:0}
	.terrain-panel :is(.landform-field,.surface-field)>.terrain-check{grid-row:2;min-height:34px;margin-top:6px}
	.terrain-panel :is(.landform-field,.surface-field):has(>.terrain-check)::before{content:"";grid-row:1}
	.landform-field small,.surface-field small{display:block;grid-row:3;align-self:start;margin-top:4px;color:#b3c7b9;font-size:12px;line-height:1.4}
	/* A field alone between other things takes the whole row, and so does one marked wide. */
	.terrain-panel :is(.terrain-section,.terrain-grid,.terrain-surface-group)>:is(.terrain-field,.terrain-control,.landform-field,.surface-field):not(:is(.terrain-field,.terrain-control,.landform-field,.surface-field)+*):not(:has(+:is(.terrain-field,.terrain-control,.landform-field,.surface-field))){grid-column:1/-1}
	.terrain-panel :is(.terrain-section,.terrain-grid,.terrain-surface-group)>.terrain-wide{grid-column:1/-1}
	/* Controls are one height. */
	.terrain-panel :is(input[type=number],input[type=text],select,textarea){width:100%;min-width:0;min-height:34px;font-weight:400;font-variant-numeric:tabular-nums}
	.terrain-panel input[type=color]{width:100%;min-height:34px;padding:2px;box-sizing:border-box;background:#244437;border:1px solid #658271;border-radius:6px}
	.terrain-check{min-height:24px;font-size:13px;line-height:1.3}
	/* Rows of buttons share the row in equal parts and wrap onto whole rows. */
	.terrain-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(118px,1fr));gap:8px;align-items:stretch}
	.terrain-row>*{min-width:0}
	.terrain-row>output{align-self:center;font-size:13px;color:#eed194}
	.terrain-sandbox .terrain-panel button{line-height:1.25}
	/* What a button does shows in its color: gold applies or starts, red removes, the rest are plain. */
	.terrain-sandbox :is([data-action=generate],[data-road-apply],[data-layer-apply],[data-action=journey-build],[data-action=circuit-find]){background:#dfbd79;color:#18271e;border-color:#e9cd94;font-weight:700}
	.terrain-sandbox :is([data-action=generate],[data-road-apply],[data-layer-apply],[data-action=journey-build],[data-action=circuit-find]):hover{background:#edd095}
	.terrain-sandbox :is([data-road-delete],[data-action=gates-clear],[data-air-remove],[data-layer-remove],[data-delete-stage],[data-weather-reset]){border-color:#9c6a5f;color:#ffd9d0}
	.terrain-sandbox :is([data-road-delete],[data-action=gates-clear],[data-air-remove],[data-layer-remove],[data-delete-stage],[data-weather-reset]):hover{background:#57302a}
	.terrain-sandbox .lab-link{display:inline;min-height:0;padding:0;border:0;background:none;color:var(--gold);font:inherit;text-decoration:underline;cursor:pointer}
	.terrain-sandbox .lab-link:hover{background:none;color:#f4d9a3}
	/* A fold-out is a line across the page that opens, with no box and no margin of its own. Fold-outs that follow one
	   another share their rules, as one list. */
	.terrain-section details{min-width:0;border:0;border-block:1px solid var(--rule);border-radius:0;background:none}
	.terrain-panel .terrain-section details+details{margin-top:0;border-top:0}
	.terrain-section details>summary{display:flex;align-items:center;gap:10px;min-height:40px;padding:0;list-style:none;cursor:pointer;color:#f1e9d4;font-size:13.5px;font-weight:650}
	.terrain-section details>summary::-webkit-details-marker{display:none}
	.terrain-section details>summary::before{content:"";flex:none;width:7px;height:7px;margin:0 2px 0 3px;border:solid var(--gold);border-width:0 2px 2px 0;transform:rotate(-45deg);transition:transform .12s}
	.terrain-section details[open]>summary::before{transform:rotate(45deg)}
	.terrain-section details>summary:hover{color:#fff7de}
	.terrain-section details>:not(summary){margin:var(--gap) 0 0}
	.terrain-section details>summary+*{margin-top:4px}
	.terrain-section details>.terrain-grid{margin-top:0}
	[data-lap-weather]>fieldset{border:0;padding:0;margin-inline:0}
	.terrain-section details>summary+.terrain-grid{margin-top:-10px}
	.terrain-section details>:not(summary):last-child{margin-bottom:var(--gap)}
	/* A fold-out inside another is a quieter line of the same kind. */
	.terrain-section details details{border-bottom:0}
	.terrain-section details details>summary{min-height:36px;font-size:13px;color:#dfe7da}
	.terrain-layer-row{position:relative}
	.terrain-layer-row+.terrain-layer-row>details{border-top:0}
	/* Groups inside a fold-out or a list: a legend on a rule, then the group's fields. */
	.terrain-landform-group{min-width:0;margin:var(--gap) 0 0;padding:10px 0 0;border:0;border-top:1px solid var(--rule)}
	.terrain-landform-group legend{padding:0 10px 0 0;font-size:11.5px;font-weight:700;letter-spacing:.09em;text-transform:uppercase;color:#d9c48f}
	.terrain-landform-group>.terrain-grid{margin-top:-10px}
	.terrain-surface-group{padding-bottom:var(--gap);border-bottom:1px solid var(--rule)}
	/* The Landscape page's Generate bar stays in reach at the foot of the page. */
	.terrain-file-actions{position:sticky;bottom:calc(-1*var(--page));z-index:1;margin:var(--gap) calc(-1*var(--page)) calc(-1*var(--page));padding:10px var(--page);background:#19362b;border-top:1px solid #496352}
	.lab-pages:has([data-tab-panel=landscape]:not([hidden])){scroll-padding-bottom:70px}
	.lab-tools{grid-template-columns:repeat(4,minmax(0,1fr))}
	.lab-presets{grid-template-columns:repeat(5,minmax(0,1fr))}
	.terrain-sandbox .lab-presets button{padding-inline:4px}
	/* A slider that stands alone above a row of buttons takes the whole row. */
	.terrain-panel .terrain-control:has(:is([data-weather=lightning],[data-weather=roadSnow],[data-value=speed],[data-fog])){grid-column:1/-1}
	@container terrain-lab (min-width:400px){
		.terrain-section,.terrain-grid,.terrain-surface-group{grid-template-columns:repeat(2,minmax(0,1fr))}
		.terrain-section[data-tab-panel=settings]{grid-template-columns:minmax(0,1fr)}
	}
	@container terrain-lab (max-width:399px){
		.lab-tools{grid-template-columns:repeat(2,minmax(0,1fr))}
		.lab-presets{grid-template-columns:repeat(3,minmax(0,1fr))}
	}
	@container terrain-view (max-width:560px){
		.terrain-panel{--page:12px}
	}
	</style><div class="terrain-stage"></div><div class="terrain-instrument-space"></div><div class="terrain-control-hints" hidden></div><svg class="terrain-road-preview" data-road-preview aria-label="Pending road route" aria-hidden="true" focusable="false"></svg>
	<div class="terrain-credit-space"><aside class="terrain-music-credit" data-music-credit role="status" aria-live="polite" aria-atomic="true" hidden><img alt="" hidden><div><strong></strong><span data-artist></span><small data-album></small></div></aside></div>

	<details class="terrain-panel" open>
	<summary title="Landscape Lab (H)"><span class="lab-sliders" aria-hidden="true"><i></i><i></i><i></i></span><span class="lab-title">Landscape Lab</span></summary>
	<div class="lab-resize" data-lab-resize role="separator" aria-orientation="vertical" aria-label="Lab width" aria-valuemin="380" tabindex="0" title="Drag to resize. Double-click to reset."></div>
	<div class="lab-bar">
	<div class="lab-areas" role="navigation" aria-label="Lab areas">${areaStrip}</div>
	<div class="lab-workspace">
	<div class="lab-head"><p><span class="lab-eyebrow">Landscape Lab</span><strong class="lab-area-title" data-lab-area-title>${LAB_AREAS[0][2]}</strong></p>
	<div class="lab-music" role="group" aria-label="Soundtrack controls">
	<button type="button" data-music-prev aria-label="Previous track" title="Previous track"><i aria-hidden="true"></i></button>
	<button type="button" data-music-play aria-label="Play music" title="Play music"><i aria-hidden="true"></i></button>
	<button type="button" data-music-pause aria-label="Pause music" title="Pause music"><i aria-hidden="true"></i></button>
	<button type="button" data-music-next aria-label="Next track" title="Next track"><i aria-hidden="true"></i></button></div></div>
	<div class="terrain-tabs" role="tablist" aria-label="Landscape Lab sections"><button type="button" role="tab" id="terrain-tab-landscape" aria-controls="terrain-section-landscape" data-tab="landscape" aria-selected="true" tabindex="0">Landscape</button><button type="button" role="tab" id="terrain-tab-shape" aria-controls="terrain-section-shape" data-tab="shape" aria-selected="false" tabindex="-1">Sculpt</button><button type="button" role="tab" id="terrain-tab-roads" aria-controls="terrain-section-roads" data-tab="roads" aria-selected="false" tabindex="-1">Roads</button><button type="button" role="tab" id="terrain-tab-circuit" aria-controls="terrain-section-circuit" data-tab="circuit" aria-selected="false" tabindex="-1">Circuit</button><button type="button" role="tab" id="terrain-tab-journey" aria-controls="terrain-section-journey" data-tab="journey" aria-selected="false" tabindex="-1">Journey</button><button type="button" role="tab" id="terrain-tab-surface" aria-controls="terrain-section-surface" data-tab="surface" aria-selected="false" tabindex="-1">Surface</button><button type="button" role="tab" id="terrain-tab-grass" aria-controls="terrain-section-grass" data-tab="grass" aria-selected="false" tabindex="-1">Grass</button><button type="button" role="tab" id="terrain-tab-water" aria-controls="terrain-section-water" data-tab="water" aria-selected="false" tabindex="-1">Water</button><button type="button" role="tab" id="terrain-tab-sky" aria-controls="terrain-section-sky" data-tab="sky" aria-selected="false" tabindex="-1">Sky</button><button type="button" role="tab" id="terrain-tab-weather" aria-controls="terrain-section-weather" data-tab="weather" aria-selected="false" tabindex="-1">Weather</button><button type="button" role="tab" id="terrain-tab-explore" aria-controls="terrain-section-explore" data-tab="explore" aria-selected="false" tabindex="-1">Drive</button><button type="button" role="tab" id="terrain-tab-race" aria-controls="terrain-section-race" data-tab="race" aria-selected="false" tabindex="-1">Race</button><button type="button" role="tab" id="terrain-tab-rally" aria-controls="terrain-section-rally" data-tab="rally" aria-selected="false" tabindex="-1">Rally</button><button type="button" role="tab" id="terrain-tab-offroad" aria-controls="terrain-section-offroad" data-tab="offroad" aria-selected="false" tabindex="-1">Off-road</button><button type="button" role="tab" id="terrain-tab-demos" aria-controls="terrain-section-demos" data-tab="demos" aria-selected="false" tabindex="-1">Demos</button><button type="button" role="tab" id="terrain-tab-settings" aria-controls="terrain-section-settings" data-tab="settings" aria-selected="false" tabindex="-1">Settings</button></div>
	<div class="lab-pages"><section class="terrain-section" role="tabpanel" id="terrain-section-landscape" aria-labelledby="terrain-tab-landscape" data-tab-panel="landscape">
	<label class="terrain-field terrain-wide">Preset<select name="preset">${presetOptions}</select></label>
	<label class="terrain-field">Seed<input name="seed" type="text" maxlength="256" value="first-light"></label>
	<label class="terrain-field">World size<select name="worldSize">
		<option value="16384">10.2 mi per side</option>
		<option value="32768" selected>20.4 mi per side</option>
		<option value="65536">40.7 mi per side</option>
		<option data-loaded-size hidden></option>
	</select></label>
	<details data-landform><summary>Landform parameters</summary>
	<p class="terrain-note">Preset measurements are rounded for display. Generate keeps their original precision until you edit them.</p>
	<fieldset class="terrain-landform-group"><legend>Elevation and hills</legend><div class="terrain-grid">
	<div class="landform-field"><label class="terrain-field">Height scale · ft<input data-unit="ft" aria-describedby="${hintPrefix}-heightScale" name="heightScale" data-increment="1" type="number" min="0" max="10000" value="420"></label>
		<small id="${hintPrefix}-heightScale">Scales the broad terrain vertically. Increase it for more relief between lowlands and peaks.</small></div>
	<div class="landform-field"><label class="terrain-field">Base bias<input aria-describedby="${hintPrefix}-baseBias" name="baseBias" data-increment="0.001" type="number" step="any"></label>
		<small id="${hintPrefix}-baseBias">Raises or lowers the whole landform before fine detail is added.</small></div>
	<div class="landform-field"><label class="terrain-field">Base frequency · cycles/mi<input data-unit="cyclesPerMile" aria-describedby="${hintPrefix}-baseFrequency" name="baseFrequency" data-increment="0.0001" type="number" step="any"></label>
		<small id="${hintPrefix}-baseFrequency">Sets the horizontal scale of the terrain. Lower values make broader hills and valleys.</small></div>

	<div class="landform-field"><label class="terrain-field">Rolling<input aria-describedby="${hintPrefix}-rolling" name="rolling" data-increment="0.001" type="number" step="any"></label>
		<small id="${hintPrefix}-rolling">Adds broad, rolling hills to the base terrain. Zero removes this contribution.</small></div>
	<div class="landform-field"><label class="terrain-field">Secondary<input aria-describedby="${hintPrefix}-secondary" name="secondary" data-increment="0.001" type="number" step="any"></label>
		<small id="${hintPrefix}-secondary">Adds a second set of hills at half the width of the main hills.</small></div>
	<div class="landform-field"><label class="terrain-field">Directional rise<input aria-describedby="${hintPrefix}-directionalRise" name="directionalRise" data-increment="0.001" type="number" step="any"></label>
		<small id="${hintPrefix}-directionalRise">Tilts the land from west to east. Positive values raise the eastern side.</small></div>
	</div></fieldset>
	<fieldset class="terrain-landform-group"><legend>Ridges and canyon walls</legend><div class="terrain-grid">
	<div class="landform-field"><label class="terrain-field">Ridge height<input aria-describedby="${hintPrefix}-ridgeHeight" name="ridgeHeight" data-increment="0.001" type="number" step="any"></label>
		<small id="${hintPrefix}-ridgeHeight">Deepens the valleys between ridge crests. Increase it for more pronounced ridgelines.</small></div>
	<div class="landform-field"><label class="terrain-field">Ridge roundness<input aria-describedby="${hintPrefix}-ridgeRoundness" name="ridgeRoundness" data-increment="0.001" type="number" step="any"></label>
		<small id="${hintPrefix}-ridgeRoundness">Rounds off ridge crests. Smaller values leave a sharper spine.</small></div>
	<div class="landform-field"><label class="terrain-field">Floor width<input aria-describedby="${hintPrefix}-floorWidth" name="floorWidth" data-increment="0.001" type="number" step="any"></label>
		<small id="${hintPrefix}-floorWidth">Widens the valley floor before the canyon walls start to rise.</small></div>
	<div class="landform-field"><label class="terrain-field">Wall width<input aria-describedby="${hintPrefix}-wallWidth" name="wallWidth" data-increment="0.0001" type="number" step="any"></label>
		<small id="${hintPrefix}-wallWidth">Spreads the climb from floor to rim. Smaller values make steeper walls.</small></div>
	<div class="landform-field"><label class="terrain-field">Wall height<input aria-describedby="${hintPrefix}-wallHeight" name="wallHeight" data-increment="0.001" type="number" step="any"></label>
		<small id="${hintPrefix}-wallHeight">Sets how far the plateau rises above the canyon floor, relative to the height scale.</small></div>
	</div></fieldset>
	<fieldset class="terrain-landform-group"><legend>Terraces and rock beds</legend><div class="terrain-grid">
	<div class="landform-field"><label class="terrain-field">Terrace spacing · ft<input data-unit="ft" aria-describedby="${hintPrefix}-terraceSpacing" name="terraceSpacing" data-increment="0.1" type="number" min="0" max="1000" value="0"></label>
		<small id="${hintPrefix}-terraceSpacing">Sets the vertical interval between ledges. Zero disables terracing.</small></div>
	<div class="landform-field"><label class="terrain-field">Terrace strength<input aria-describedby="${hintPrefix}-terraceStrength" name="terraceStrength" data-increment="0.001" type="number" step="any"></label>
		<small id="${hintPrefix}-terraceStrength">Sets how strongly the slope breaks into benches and risers.</small></div>
	<div class="landform-field"><label class="terrain-field">Bedding<input aria-describedby="${hintPrefix}-bedding" name="bedding" data-increment="0.001" type="number" step="any"></label>
		<small id="${hintPrefix}-bedding">Shapes terraces into irregular rock beds with eroded channels. Requires terrace spacing and strength above zero.</small></div>
	</div></fieldset>
	<fieldset class="terrain-landform-group"><legend>Fine detail</legend><div class="terrain-grid">
	<div class="landform-field"><label class="terrain-field">Fine detail · ft<input data-unit="ft" aria-describedby="${hintPrefix}-detailAmplitude" name="detailAmplitude" data-increment="0.1" type="number" min="0" max="1000" step="any" value="28"></label>
		<small id="${hintPrefix}-detailAmplitude">Sets the height of the first layer of small bumps on the terrain.</small></div>
	<div class="landform-field"><label class="terrain-field">Detail octaves<input aria-describedby="${hintPrefix}-detailOctaves" name="detailOctaves" type="number" step="1"></label>
		<small id="${hintPrefix}-detailOctaves">Sets how many progressively finer layers of bumps are added.</small></div>
	<div class="landform-field"><label class="terrain-field">Lacunarity<input aria-describedby="${hintPrefix}-lacunarity" name="lacunarity" data-increment="0.01" type="number" step="any"></label>
		<small id="${hintPrefix}-lacunarity">Sets the frequency multiplier per layer. At 2, each new layer has features half as wide.</small></div>
	<div class="landform-field"><label class="terrain-field">Persistence<input aria-describedby="${hintPrefix}-persistence" name="persistence" data-increment="0.001" type="number" step="any"></label>
		<small id="${hintPrefix}-persistence">Sets how much height each finer layer retains. At 0.5, each layer is half as tall.</small></div>

	<div class="landform-field"><label class="terrain-field">Slope scale<input aria-describedby="${hintPrefix}-slopeScale" name="slopeScale" data-increment="0.001" type="number" min="0.001" max="100" step="0.001" value="0.45"></label>
		<small id="${hintPrefix}-slopeScale">Sets how steep the ground can get before fine detail fades. Increase it to keep roughness on steeper slopes.</small></div>
	<div class="landform-field"><label class="terrain-field">Steep-face detail damping<input aria-describedby="${hintPrefix}-damping" name="damping" data-increment="0.01" type="number" min="0" max="100" step="0.1" value="2"></label>
		<small id="${hintPrefix}-damping">Smooths small bumps on steep ground. Higher values suppress the finest layers most.</small></div>
	</div></fieldset>
	<fieldset class="terrain-landform-group"><legend>Direction and erosion</legend><div class="terrain-grid">
	<div class="landform-field"><label class="terrain-field">Ridge stretch<input aria-describedby="${hintPrefix}-ridgeStretch" name="ridgeStretch" type="number" min="1" max="12" step="any" data-increment=".1"></label>
		<small id="${hintPrefix}-ridgeStretch">Lengthens broad features along the ridge bearing. A ratio of 1 has equal scales in both directions.</small></div>
	<div class="landform-field"><label class="terrain-field">Ridge bearing · °<input aria-describedby="${hintPrefix}-ridgeBearing" name="ridgeBearing" type="number" min="-360" max="360" step="any" data-increment="1"></label>
		<small id="${hintPrefix}-ridgeBearing">Axis of the stretch, clockwise from east before domain rotation.</small></div>
	<div class="landform-field"><label class="terrain-field">Domain rotation · °<input aria-describedby="${hintPrefix}-domainRotation" name="domainRotation" type="number" min="-360" max="360" step="any" data-increment="1"></label>
		<small id="${hintPrefix}-domainRotation">Rotates the whole seeded landscape about the noise origin.</small></div>

	<div class="landform-field"><label class="terrain-field">Shoreline angle · °<input aria-describedby="${hintPrefix}-coastBearing" name="coastBearing" type="number" min="-360" max="360" step="any" data-increment="1"></label>
		<small id="${hintPrefix}-coastBearing">0° runs east–west with land to the south. Positive angles rotate clockwise on the map.</small></div>
	<div class="landform-field"><label class="terrain-field">Shoreline offset · mi<input data-unit="mi" aria-describedby="${hintPrefix}-coastOffset" name="coastOffset" type="number" min="-65536" max="65536" step="any" data-increment="0.05"></label>
		<small id="${hintPrefix}-coastOffset">Move the coastal rise inland with positive values or out to sea with negative values. The hills keep their seed coordinates.</small></div>
	<div class="landform-field"><label class="terrain-field">Coast transition · ft<input data-unit="ft" aria-describedby="${hintPrefix}-coastWidth" name="coastWidth" type="number" min="10" max="65536" step="any" data-increment="1"></label>
		<small id="${hintPrefix}-coastWidth">Distance along the coast bearing at which directional rise reaches 76% of its maximum.</small></div>

	<div class="landform-field"><label class="terrain-field">Detail shape<input aria-describedby="${hintPrefix}-detailShape" name="detailShape" type="number" min="-1" max="1" step="any" data-increment=".01"></label>
		<small id="${hintPrefix}-detailShape">Negative values round fine hills. Zero retains fractal noise. Positive values sharpen ridges.</small></div>
	<div class="landform-field"><label class="terrain-field">Gully depth · ft<input data-unit="ft" aria-describedby="${hintPrefix}-gullyDepth" name="gullyDepth" type="number" min="0" max="64" step="any" data-increment=".1"></label>
		<small id="${hintPrefix}-gullyDepth">Cuts channels down slopes. Zero disables geometric erosion.</small></div>
	<div class="landform-field"><label class="terrain-field">Gully spacing · ft<input data-unit="ft" aria-describedby="${hintPrefix}-gullySpacing" name="gullySpacing" type="number" min="8" max="1024" step="any" data-increment="1"></label>
		<small id="${hintPrefix}-gullySpacing">Typical distance between neighboring channels.</small></div>
	</div></fieldset>
	<fieldset class="terrain-landform-group"><legend>Noise position and bends</legend><div class="terrain-grid">
	<div class="landform-field"><label class="terrain-field">X noise offset · mi<input data-unit="mi" aria-describedby="${hintPrefix}-noiseOffsetX" name="noiseOffsetX" data-increment="0.01" type="number" min="-64373.76" max="64373.76" value="0"></label>
		<small id="${hintPrefix}-noiseOffsetX">Choose which part of the seed falls inside the map. Positive values bring terrain from the east toward home.</small></div>
	<div class="landform-field"><label class="terrain-field">Z noise offset · mi<input data-unit="mi" aria-describedby="${hintPrefix}-noiseOffsetZ" name="noiseOffsetZ" data-increment="0.01" type="number" min="-64373.76" max="64373.76" value="0"></label>
		<small id="${hintPrefix}-noiseOffsetZ">Positive values bring terrain from the south toward home. Use a negative value to bring in terrain from the north.</small></div>
	<div class="landform-field"><label class="terrain-field">Domain warp · ft<input data-unit="ft" aria-describedby="${hintPrefix}-warpAmplitude" name="warpAmplitude" data-increment="0.1" type="number" min="0" max="5000" value="200"></label>
		<small id="${hintPrefix}-warpAmplitude">Shifts the terrain pattern sideways. Larger shifts make valleys and ridges meander more.</small></div>
	<div class="landform-field"><label class="terrain-field">Warp frequency · cycles/mi<input data-unit="cyclesPerMile" aria-describedby="${hintPrefix}-warpFrequency" name="warpFrequency" data-increment="0.0001" type="number" step="any"></label>
		<small id="${hintPrefix}-warpFrequency">Sets how frequently the bends change direction. Lower values produce longer, gentler bends.</small></div>
	</div></fieldset>
	<fieldset class="terrain-landform-group"><legend>Water and world edge</legend><div class="terrain-grid">
	<div class="landform-field"><label class="terrain-field">Starting water level · ft<input data-unit="ft" aria-describedby="${hintPrefix}-waterLevel" name="waterLevel" data-increment=".1" type="number" min="-10000" max="10000" step="any" value="0"></label>
		<small id="${hintPrefix}-waterLevel">Sets the water elevation on generation. Ground below this level is flooded.</small></div>
	<div class="landform-field"><label class="terrain-field">Surround<select aria-describedby="${hintPrefix}-surround" name="surround"><option value="sea">Open sea</option><option value="coastline">Continuing coastline</option><option value="plateau">Desert plateau</option><option value="mountains">Continuing terrain</option><option value="natural">Natural continuation</option><option value="none">None</option></select></label>
		<small id="${hintPrefix}-surround">Chooses the scenery beyond the playable area.</small></div>
	<div class="landform-field"><label class="terrain-field">Transition width · ft<input data-unit="ft" aria-describedby="${hintPrefix}-transitionWidth" name="transitionWidth" data-increment="1" type="number" step="any"></label>
		<small id="${hintPrefix}-transitionWidth">Sets how far beyond the boundary the terrain takes to blend into the surrounding scenery.</small></div>
	</div></fieldset>
	</details>
	<details data-survey><summary>Landform survey</summary>
	<p class="terrain-note">Sample the current landform settings before generating. Coverage and grades are estimates for the unedited square.</p>
	<div class="terrain-row"><button type="button" data-analyze>Analyze landform</button><a data-view-link target="_blank" rel="noopener" hidden>Open suggested view</a></div>
	<output data-survey-note aria-live="polite"></output>
	<div data-survey-result hidden><canvas data-shade width="64" height="64" aria-label="Hillshade with water in blue"></canvas>
	<canvas data-histogram width="192" height="64" aria-label="Elevation histogram from low to high"></canvas>
	<label class="terrain-field">Target exposed land · %<input type="number" value="50" required step="1" min="1" max="99" data-coverage></label>
	<button type="button" data-fit-water>Set starting water level</button></div></details>
	<div class="terrain-row terrain-file-actions"><button data-action="generate">Generate</button></div>
	</section>
	<section class="terrain-section" role="tabpanel" id="terrain-section-shape" aria-labelledby="terrain-tab-shape" data-tab-panel="shape" hidden>
	<h2 id="terrain-tool-title">Click tool</h2>
	<div class="terrain-row lab-tools" role="group" aria-labelledby="terrain-tool-title">${toolButtons}</div>
	<select data-value="tool" aria-label="Click tool" hidden><option value="navigate">Navigate</option><option value="raise">Raise</option><option value="lower">Lower</option><option value="flatten">Flatten</option><option value="smooth">Smooth</option><option value="crater">Crater</option><option value="material">Paint material</option><option value="road">Road control points</option><option value="gate">Race gate</option><option value="balloon">Balloon</option></select>

	<h2>Brush</h2>
	${range(
		'Radius · ft'
		, 'radius'
		, 2
		, 300
		, 1
		, 130 * FOOT
		, 'ft'
	)}${range(
		'Strength · ft'
		, 'amount'
		, .1
		, 200
		, .1
		, 40 * FOOT
		, 'ft'
	)}
	<label class="terrain-field">Flatten elevation · ft<input data-unit="ft" data-value="flattenHeight" data-increment=".1" type="number" min="-1000" max="3000" value="0"></label>
	<label class="terrain-field">Paint<select data-value="material"><option value="grass">Grass</option><option value="rock">Rock</option><option value="sand">Sand</option><option value="snow">Snow</option><option value="road">Road</option></select></label>
	<p class="terrain-note">Click the ground to apply one brush stroke. Ctrl+Z undoes; Ctrl+Shift+Z redoes.</p>
	<div class="terrain-row"><button data-action="undo">Undo</button><button data-action="redo">Redo</button></div>
	<div class="terrain-row" data-road-tool hidden><p class="terrain-note" data-road-count>0 control points</p>
	<button type="button" data-open-roads>Shape and apply in Roads</button></div>
	</section>
	<section class="terrain-section" role="tabpanel" id="terrain-section-roads" aria-labelledby="terrain-tab-roads" data-tab-panel="roads" hidden>
	<div class="terrain-section" data-road-workspace></div></section>
	<section class="terrain-section" role="tabpanel" id="terrain-section-circuit" aria-labelledby="terrain-tab-circuit" data-tab-panel="circuit" hidden>
	<p class="terrain-note">Finds a loop of road around a hill, a plateau or a lake near the camera, and lays it with start and finish gates. For a drive across several landscapes, <button type="button" class="lab-link" data-open-journey>Open journey planner</button>.</p>
	<label class="terrain-field terrain-wide">Race laps${lapSelector}</label>
	<details data-lap-weather></details>
	<h2>Feature to circle</h2>
	${circuitNumber(
		'circuitRelief'
		, 'Minimum feature height difference'
		, 'ft'
		, 400*FOOT
		, 'min="-2000" max="2000" step="1"'
	)}
	<p class="terrain-note">Use a positive height for a mountain or plateau, or a negative height to circle water below the road.</p>
	${circuitNumber('circuitMinLap', 'Minimum lap length', 'mi', null, 'min="120" step="any"')}
	${circuitNumber('circuitMinArea', 'Minimum feature area', 'acres', null, 'min="0" step="any"')}
	<p class="terrain-note">Clear either minimum to use the defaults for each search.</p>
	<h2>Route</h2>
	${circuitNumber('circuitGradePreference', 'Grade preference', 'gradeCostAt20', 8, 'min="0" max="100"')}
	${circuitNumber('circuitTurnRadius', 'Minimum turn radius', 'ft', 6, 'min="1"')}
	<p class="terrain-note">Grade preference adds this much travel cost on a 20% slope. Increase it to favor gentler routes. Larger turn radii round bends more broadly.</p>
	<h2>Start line</h2>
	${circuitNumber(
		'circuitStartHeight'
		, 'Start elevation'
		, 'ft'
		, null
		, 'min="-10000" max="10000" step="any"'
		, 'Near the camera'
	)}
	${circuitNumber('circuitStartTolerance', 'Elevation tolerance', 'ft', .5, 'min="0" max="20000" disabled')}
	<h2>Water crossings</h2>
	<div class="landform-field"><label class="terrain-check"><input data-value="circuitCauseways" aria-describedby="${hintPrefix}-causeways" type="checkbox">Allow causeways</label>
	<small id="${hintPrefix}-causeways">Default off</small></div>
	${circuitNumber('circuitCausewayDepth', 'Maximum causeway depth', 'ft', 30, 'min="0" max="20000" disabled')}
	<p class="terrain-note">A causeway raises the road across shallow water while preserving the water level.</p>
	<h2>Search</h2>
	<div class="terrain-row"><button data-action="circuit-find">Find circuit near camera</button><button data-action="circuit-cancel" hidden>Cancel</button></div>
	<p class="terrain-note" data-circuit-summary aria-live="polite"></p>
	<canvas data-circuit-map width="272" height="154" role="img" aria-label="Circuit route and gates" style="width:100%;height:auto;background:#0c221c;border-radius:5px" hidden></canvas>
	<p class="terrain-note" data-circuit-edit hidden>The route is listed as road sections. To reshape one before applying it, <button type="button" class="lab-link" data-open-page="roads">open the road editor</button>.</p>
	<div class="terrain-row"><button data-action="circuit-dry" disabled>Apply dry course</button><button data-action="circuit-flooded" disabled>Apply flooded course</button></div>
	${cpuDifficulty}
	<div class="terrain-row"><button data-action="cpu-race" disabled>Race CPU</button></div>
	</section>
	<section class="terrain-section" role="tabpanel" id="terrain-section-journey" aria-labelledby="terrain-tab-journey" data-tab-panel="journey" hidden>${journeyMarkup(
		journeyOptions
	)}</section>
	<section class="terrain-section" role="tabpanel" id="terrain-section-surface" aria-labelledby="terrain-tab-surface" data-tab-panel="surface" hidden>
	<p class="terrain-note" data-surface-note></p>
	<div class="terrain-row"><select data-layer-preset aria-label="Material preset" aria-describedby="${surfaceId}-preset">${surfaceOptions.map(
		option
	).join(
		''
	)}</select>
	<button data-layer-load>Load preset surface</button><button data-layer-reset>Follow landform preset</button></div>
	<p class="terrain-note" id="${surfaceId}-preset">Load preset surface replaces the stack. Follow landform preset restores the materials for the current landform.</p>
	<h2>Material layers</h2><p class="terrain-note">The base layer covers the terrain. Colors and numbers preview as you edit an applied stack. After changing the layer order, a source, or a mask, choose Apply layers to preview the draft.</p>
	<div id="${surfaceId}" data-layer-fields></div><div class="terrain-row"><button data-layer-add>Add layer</button><button data-layer-apply disabled>Apply layers</button></div>
	<details><summary>Shared field settings</summary><p class="terrain-note">Each setting changes every layer that uses that feature.</p><div class="terrain-grid" data-shared-fields></div></details>
	<details><summary>Paint inks</summary><p class="terrain-note" id="${surfaceId}-paint">These colors apply to existing and new paint strokes and roads. At full coverage, paint covers the natural color and relief.</p><div class="terrain-grid" data-paint-inks></div></details>
	</section>
	<section class="terrain-section" role="tabpanel" id="terrain-section-grass" aria-labelledby="terrain-tab-grass" data-tab-panel="grass" hidden>
	${grassMarkup()}
	</section>
	<section class="terrain-section" role="tabpanel" id="terrain-section-water" aria-labelledby="terrain-tab-water" data-tab-panel="water" hidden>
	<label class="terrain-field">Water level · ft<input data-unit="ft" data-value="waterLevel" data-increment=".1" type="number" min="-10000" max="10000" step="any" value="0"></label>
	${range('Choppiness · %', 'waterChoppiness', 0, 300, 1, 100)}
	<label class="terrain-control"><span>Water color</span><input data-value="waterColor" type="color" value="#287276"></label>
	${range('Transparency', 'waterTransparency', 0, 1, .01, .85)}
	${range('Reflectivity', 'waterReflectivity', 0, 1, .01, .85)}
	<label class="terrain-control"><span>Fog density · per foot</span><input data-fog type="range" min="0" max="1" step=".005" value=".52" aria-label="Fog density per foot"><output data-fog-output>0.0107</output></label>
	${range('Shore and wake foam', 'waterFoam', 0, 1, .01, .65)}
	<p class="terrain-note">Lower fog density to see the bottom in deeper water.</p>
	</section>
	<section class="terrain-section" role="tabpanel" id="terrain-section-sky" aria-labelledby="terrain-tab-sky" data-tab-panel="sky" hidden>
	<h2>Sun &amp; Moon</h2>
	<div class="terrain-control terrain-wide"><label for="${hintPrefix}-solar-time">Time of day</label>
	<input id="${hintPrefix}-solar-time" data-solar-scrub type="range" min="0" max="1439" step="1">
	<input data-solar-time type="time" step="60" aria-label="Set exact solar time"></div>
	<p class="terrain-note">Local solar time. Sunrise is 06:00 in the east and sunset is 18:00 in the west. Animate the sun follows this path. Use the angles below for a custom sky.</p>
	${range('Sun azimuth', 'azimuth', 0, 360, .1, 125)}
	${range('Sun elevation', 'elevation', -90, 88, .1, 35)}
	<label class="terrain-check"><input data-value="clock" type="checkbox">Animate the sun</label>
	${range('Sun and moon size · %', 'diskSize', 25, 300, 1, 100)}
	${range('Extra size at horizon · %', 'horizonMagnification', 0, 200, 1, 0)}
	<p class="terrain-note">The horizon boost applies to each disk separately and fades out by 15° elevation. At 100% extra, a rising or setting disk looks twice as wide.</p>
	${range('Moon phase · days', 'moonPhase', 0, 29.5, .1, 14.8)}
	${range('Moon glow · %', 'moonGlow', 0, 200, 1, 100)}
	${range('Moon halo · %', 'moonHalo', 0, 200, 1, 0)}
	<p class="terrain-note">Days since new moon: 7.4 is first quarter, 14.8 full and 22.1 last quarter. The moon follows the sun: a full moon rises opposite it, and a crescent stays close to it, with its lit side toward the sun. Glow is the haze lit around the moon, stronger in hazier air. Halo is the 22° ring that thin, icy high cloud makes.</p>
	<h2>Sun halo</h2>
	${weatherRange('Thin ice cloud · %', 'iceCloud', 0, 100, 1, 0)}
	${weatherRange('Ring · %', 'sunHalo', 0, 300, 5, 100)}
	${weatherRange('Sun dogs · %', 'sunDogs', 0, 300, 5, 100)}
	<p class="terrain-note">Thin ice cloud high in the sky puts a ring 22° round the sun, red on its inner edge, and a bright sun dog either side of the sun at the sun's own height. The dogs stand farther out as the sun climbs and are gone once it is 61° up.</p>
	<h2>Stars</h2>
	${range('Star brightness · %', 'starBrightness', 0, 200, 1, 100)}
	${range('Twinkle · %', 'starTwinkle', 0, 300, 1, 0)}
	${wide(range('Shooting stars · per min', 'shootingStars', 0, 300, 1, 0))}
	${wide(weatherRange('Milky Way · %', 'milkyWay', 0, 300, 5, 100))}
	<p class="terrain-note">Brighter stars appear earlier at dusk. Shooting stars are counted across the whole sky.</p>
	<h2>Light &amp; Haze</h2>
	${range('Exposure', 'exposure', .1, 4, .1, 1)}
	${range('Sky light', 'skyLight', 0, 3, .01, 1)}
	${range('Haze', 'haze', 0, 5, .01, 1)}
	${range('Night glow', 'nightGlow', 0, 1, .01, .5)}
	<label class="terrain-control"><span>Sky color</span><input data-value="skyColor" type="color" value="#4b698a"></label>
	<label class="terrain-control"><span>Haze color</span><input data-value="hazeColor" type="color" value="#ffffff"></label>
	<p class="terrain-note">Sky color sets the blue overhead and how clear the distance looks. Haze color tints the haze; Haze sets how much. Sky light brightens shaded ground.</p>
	<h2>Northern Lights</h2>
	${range('Northern lights · %', 'aurora', 0, 200, 1, 0)}
	${range('Sky dim behind the light · %', 'auroraSkyDim', 0, 100, 1, 0)}
	${range('Warmth · %', 'auroraWarmth', 0, 100, 1, 0)}
	<p class="terrain-note">Curtains of light hang to the north after dusk. A display builds, surges and fades over about 12 minutes, and now and then an arc drifts overhead. Sky dim darkens the sky behind the brightest light so the green reads cleaner; Warmth leans the green toward yellow.</p>
	<h2>Layers</h2>
	<p class="terrain-note">Layers follow the landform preset until you edit them. Use negative heights below sea level. Haze thins at both boundaries and builds with distance through the layer.</p>
	<div data-air-list></div><div class="terrain-row"><button type="button" data-air-add disabled>Add atmosphere layer</button>
	<button type="button" data-air-preset disabled>Use preset layers</button></div>
	<div class="terrain-grid">${fogControls}</div>
	<p class="terrain-note">Banks make every layer thicker in some places and thinner in others, about 300 meters (1,000 feet) to a kilometer across. They drift with the wind set under Weather. At 0 the layers are even.</p>
	<template data-air-template><fieldset class="terrain-landform-group"><legend></legend>
	<div class="terrain-grid">
	<label class="terrain-field">Layer name<input type="text" maxlength="40" required data-air-key="name"></label>
	<label class="terrain-field">Scattered light<input type="color" data-air-key="color"></label>
	<label class="terrain-field">Base (ft above sea level)<input data-unit="ft" type="number" data-increment=".1" step="any" required data-air-key="bottom"></label>
	<label class="terrain-field">Top (ft above sea level)<input data-unit="ft" type="number" data-increment=".1" step="any" required data-air-key="top"></label>
	<div class="surface-field terrain-wide"><label class="terrain-field">Density per mile<input data-unit="densityPerMile" type="number" min="0" data-increment=".001" step=".001" required data-air-key="density"></label>
	<small>Mean density through the layer. Across a one-mile-thick layer at 0.1, about 90% of direct light gets through.</small></div>
	<div class="terrain-row"><label class="terrain-check"><input type="checkbox" data-air-key="enabled">Visible</label>
	<button type="button" data-air-remove>Remove atmosphere layer</button></div>
	</div></fieldset></template>
	</section>
	<section class="terrain-section" role="tabpanel" id="terrain-section-weather" aria-labelledby="terrain-tab-weather" data-tab-panel="weather" hidden>
	<h2>Weather presets</h2>
	<div class="terrain-row lab-presets">
	${weatherPresets}
	</div>
	<h2>Cloud</h2>
	${cloudControls}
	<details data-more="cloud"><summary>More cloud settings</summary><div class="terrain-grid">
	${cloudMore}
	</div></details>
	<h2>Rain and snow</h2>
	<label class="terrain-control"><span>Type</span><select data-weather="kind"><option value="none">None</option><option value="rain">Rain</option><option value="snow">Snow</option></select></label>
	${precipitationControl}
	<h2>Ground</h2>
	<div class="terrain-row"><output data-weather-ground>Wetness 0% · Snow cover 0%</output>
	<button type="button" data-weather-reset>Reset ground</button></div>
	<label class="terrain-control"><span>Snow on the ground · %</span><input type="range" data-weather-cover min="0" max="100" step="1" value="0"><output>0</output></label>
	<label class="terrain-control"><span>Wetness of the ground · %</span><input type="range" data-weather-wet min="0" max="100" step="1" value="0"><output>0</output></label>
	${roadSnowControl}
	<label class="terrain-check"><input type="checkbox" data-weather-hold>Hold the ground as it is</label>
	<h2>Blowing snow and sand</h2>
	${weatherRange('Blowing snow · %', 'blowSnow', 0, 100, 5, 60)}
	${weatherRange('Blowing sand · %', 'blowSand', 0, 100, 5, 0)}
	<p class="terrain-note">Wind carries snow across snowy pavement and sand across dry pavement. The effect starts above 8 mph and reaches full strength at 25 mph. Set wind speed and heading under Cloud.</p>
	<details data-more="blowing"><summary>More blowing settings</summary><div class="terrain-grid">
	${weatherRange('Turbulence · %', 'blowTurbulence', 0, 250, 5, 100)}
	${weatherRange('Width of the wind\'s eddies · m', 'blowEddy', 4, 64, 1, 8)}
	${weatherRange('Height the streamers reach · m', 'blowHeight', .05, 1.5, .05, .4)}
	<label class="terrain-control"><span>Sand color</span><input data-weather="sandColor" type="color" value="#c9a876"></label>
	</div></details>
	<h2>Lightning</h2>
	${lightningControls}
	<div class="terrain-row"><button type="button" data-weather-strike>Strike ahead</button></div>
	<details data-more="lightning"><summary>More lightning settings</summary><div class="terrain-grid">
	${lightningMore}
	<label class="terrain-control"><span>Color</span><input data-weather="boltColor" type="color" value="#80a3ff"></label>
	</div></details>
	<h2>Fireworks</h2>
	${fireworkControls}
	<div class="terrain-row"><button type="button" data-weather-here>Launch from here</button><button type="button" data-weather-launch>Fire one</button></div>
	</section>
	<section class="terrain-section" role="tabpanel" id="terrain-section-explore" aria-labelledby="terrain-tab-explore" data-tab-panel="explore" hidden>
	<h2>Vehicles</h2>
	<label class="terrain-field">Car model<select data-car-model></select></label>
	<label class="terrain-field">Car paint<input data-car-paint type="color"></label>
	<button type="button" data-car-paint-own>Use the car's own paint</button>
	<label class="terrain-field">Window tint<input data-car-tint type="color"></label>
	<button type="button" data-car-tint-own>Use the usual tint</button>
	<div class="terrain-row"><button data-action="car">Drive car · C</button><button data-action="craft">Watercraft · B</button><button data-action="jet">Fly F5 · J</button><button data-action="fly" hidden>Return to flight · F</button></div>
	<div data-jet-actions hidden><div class="terrain-row"><button data-action="jet-view">Cockpit · V</button><button data-action="balloon-practice">Balloon practice</button><button data-action="balloons-reset">Reset balloons</button></div>
	<p class="terrain-note">The F5's launch, Vulcan, balloon and view buttons show at the top left of the view for the controller or keyboard you are using.</p></div>
	<div class="terrain-row"><button data-action="pause">Pause · P</button></div>
	<h2>Activities</h2>
	<div class="terrain-row"><button data-action="delivery">Package run</button><button data-action="delivery-cpu">Watch delivery driver</button><button data-action="delivery-match">Delivery vs CPU</button><button data-action="delivery-two-goals">Two-goal delivery</button></div>
	<div class="terrain-row"><button data-action="beach-ball-spawn">Spawn beach ball</button></div>
	<label class="terrain-check"><input data-value="airPatrolEnabled" type="checkbox" aria-describedby="terrain-patrol-hint">F5 air patrol above 60 mph</label>
	<p id="terrain-patrol-hint" class="terrain-note">Once the seeker is behind your rear bumper, drift to shake it. Time your drift as the F5 crosses back in front of you to turn the seeker on the plane. Stay below 55 mph for 45 seconds to lose the patrol.</p>
	<h2>Balloons</h2>
	<div class="terrain-row"><button type="button" data-tool-pick="balloon" data-tool-toggle aria-pressed="false">Place balloons</button></div>
	<div class="terrain-grid" data-balloon-tool hidden><label class="terrain-field">Balloon tool<select data-value="balloonTool"><option value="place">Place</option><option value="remove">Remove</option></select></label>
	<label class="terrain-field">Height above surface · ft<input data-unit="ft" data-value="balloonAltitude" type="number" min="12" max="1200" value="${325 * FOOT}"></label></div>
	</section>
	${offroadMarkup(journeyOptions)}
	${offroadMarkup(journeyOptions, 'rally')}
	<section class="terrain-section" role="tabpanel" id="terrain-section-race" aria-labelledby="terrain-tab-race" data-tab-panel="race" hidden>
	<h2>Race</h2>
	<label class="terrain-field terrain-wide">Laps · start / finish courses only${lapSelector}</label>
	<p class="terrain-note" data-gate-laps>Laps count when the start gate is also the finish.</p>
	${cpuDifficulty}
	<div class="terrain-row"><button data-action="race-reset">Restart race · R</button><button data-action="cpu-race" disabled>Race CPU</button><button data-action="cpu-demo" hidden>Watch CPU racer</button><button type="button" data-online-race>Online racing</button></div>
	<h2>Gates</h2>
	<div class="terrain-row"><button type="button" data-tool-pick="gate" data-tool-toggle aria-pressed="false">Place gates</button><button data-action="gates-clear">Clear gates</button></div>
	<div class="terrain-grid" data-gate-tool hidden><label class="terrain-field">Gate role<select data-value="gateRole"><option value="start" selected>Start</option><option value="checkpoint">Checkpoint</option><option value="finish">Finish</option><option value="remove">Remove</option></select></label>
	<label class="terrain-field">Height above ground · ft<input data-unit="ft" data-value="gateAltitude" data-increment=".1" type="number" min="0" max="400" step="any" value="0"></label>
	<label class="terrain-field">Opening width · ft<input data-unit="ft" data-value="gateWidth" data-increment=".1" type="number" min="0" max="300" step="any" value="0"></label>
	<label class="terrain-field">Opening height · ft<input data-unit="ft" data-value="gateHeight" data-increment=".1" type="number" min="0" max="150" step="any" value="0"></label>
	<p class="terrain-note terrain-sizes" data-gate-sizes></p>
	<p class="terrain-note">Click the ground to place a gate facing the way you look. A gate on water floats. On land a gate stands on the ground at height 0, or hangs that high for the F5. An opening width or height of 0 takes the gate's own. Placing a second start or finish gate moves it, and a finish within one gate width of the start makes the start gate a start / finish gate. A gate that would overlap another is refused. Checkpoints count in the order you place them, and Remove takes away the gate you click.</p></div>
	</section>
	<section class="terrain-section" role="tabpanel" id="terrain-section-demos" aria-labelledby="terrain-tab-demos" data-tab-panel="demos" hidden>
	<div class="terrain-row"><button data-action="demo-record">Record run</button><button data-action="demo-stop" hidden>Stop recording</button><button data-action="demo-play" disabled>Play last demo</button><button data-action="demo-save" disabled>Save demo</button><button data-action="demo-file">Open demo</button><button data-action="demo-swap" hidden>Switch takes</button><input type="file" data-demo-file accept=".json,application/json" hidden></div>
	<div data-demo-transport hidden><label class="terrain-field">Timeline<input data-demo-timeline type="range" min="0" max="0" step="any"></label>
	<label class="terrain-field">Time in seconds<input data-demo-time type="number" min="0" max="0" step="0.01" value="0"></label>
	<div class="terrain-row"><button data-action="demo-back">−5 seconds</button><button data-action="demo-step-back">Previous frame</button><button data-action="demo-step-forward">Next frame</button><button data-action="demo-forward">+5 seconds</button>
	<button data-action="demo-hold" hidden>Hold frame</button><button data-action="demo-take-control" hidden>Take control &amp; record</button></div></div>
	</section>
	<section class="terrain-section" role="tabpanel" id="terrain-section-settings" aria-labelledby="terrain-tab-settings" data-tab-panel="settings" hidden>
	<h2>Controls</h2>
	<label class="terrain-field terrain-wide">Jet controls<select data-value="jetControls"><option value="novice" selected>Novice · bank to turn, levels itself</option><option value="expert">Expert · roll, pitch and rudder</option></select></label>
	<label class="terrain-check"><input data-value="invertPitch" type="checkbox">Push the stick forward to climb</label>
	<label class="terrain-field">Car headlights · L<select data-value="headlights"><option value="auto" selected>Auto · on in low light</option><option value="on">On</option><option value="off">Off</option></select></label>
	${range('Flight speed · kts', 'speed', 10, 300, 5, 200 * KNOT, 'kts')}
	<h2>Display</h2>
	<label class="terrain-field">Rendering detail<select data-value="quality"><option value="0.5">Economical</option><option value="1" selected>Balanced</option><option value="2">Detailed</option></select></label>
	<label class="terrain-check"><input data-show-status type="checkbox" checked>Show status box</label>
	<label class="terrain-check"><input data-show-diagnostics type="checkbox">Show diagnostics</label>
	<div class="terrain-row"><button data-action="fullscreen">Fullscreen</button><button data-action="menu">Pause menu</button></div>
	<h2>Sound</h2>
	<label class="terrain-field terrain-wide">Music volume<input type="range" min="0" max="100" step="1" data-music-level></label>
	<label class="terrain-check"><input type="checkbox" data-burst-delay>Delay direct burst sound by distance</label>
	<details><summary>Driving and flight controls</summary><p class="terrain-note">Click the left stick, tap D-pad ↓ or press N to change minimap zoom. During a race, switch between the area around your vehicle and the whole course. M shows or hides the car or F5 minimap.</p>
	<p class="terrain-note">Right-drag: look · WASD: fly or drive · Q/E: down/up · Shift: fast flight · Shift / LB: car nitrous · Space: handbrake · L: headlights · R: reset the race · H: hide controls · Esc: pause menu. P freezes waves and physics and leaves editing available.</p>
	<p class="terrain-note">D-pad ↑ boards the F5, ← boards the car and → boards the watercraft. In the F5, ↑ cycles targets. On the watercraft, ↓ changes zoom during a race and returns to free flight otherwise. Novice uses RT/LT for speed. Expert uses LT/RT for rudder and Y/B for speed. Tap Back for handling, Back + ↓ for free flight, or Back + Y to reset the race. Hold Back and tap L1/LB for the previous track or R1/RB for the next. Click the right stick to return to the road during a race or landscape journey. Start opens the pause menu.</p>
	</details><details><summary>Credits</summary><p class="terrain-note">Watercraft adapted from <a href="https://sketchfab.com/3d-models/jetski-15e79c65f67a468592cdc2ac1f5b389b" target="_blank" rel="noopener">Jetski by Futurealiti</a>  · Car adapted from <a href="https://sketchfab.com/3d-models/ferrari-testarossa-84-low-poly-2eb128eab34a4c25bfcdb2d75152d31a" target="_blank" rel="noopener">Ferrari-Testarossa-84-low-poly by XGLOL235</a> · Aircraft adapted from <a href="https://sketchfab.com/3d-models/f5-8089d66a8a8748b2a4b049b3c06f6a02" target="_blank" rel="noopener">F5 by manilov.ap</a> · <a href="https://sketchfab.com/3d-models/cc0-balloon-6068c15b20bc4d9689c72b9e15a78891" target="_blank" rel="noopener">Balloon by plaggy</a> · Adapted from <a href="https://sketchfab.com/3d-models/beach-ball-low-poly-609035202d29492bba35e1103ba27580" target="_blank" rel="noopener">Beach Ball Low-poly by MaX3Dd</a> · Race gates adapted from <a href="https://sketchfab.com/3d-models/finish-line-70aecb6bac234266bdebd22322396caa" target="_blank" rel="noopener">Finish Line by Kemal Çolak</a> and <a href="https://sketchfab.com/3d-models/davita-finish-line-2020-003d816301084f719897503bdb4ffbc3" target="_blank" rel="noopener">Davita Finish-Line 2020 by BrandXR</a> · <a href="https://creativecommons.org/licenses/by/4.0/" target="_blank" rel="noopener">CC BY 4.0</a>. <a href="https://sketchfab.com/3d-models/heatseeker-air-air-missile-e9c5bba6f3b34f73b22961a726667856" target="_blank" rel="noopener">Projectile by Martini-SF</a> · <a href="https://creativecommons.org/licenses/by-nc/4.0/" target="_blank" rel="noopener">CC BY-NC 4.0</a>. HUD reference: Airforce Delta, Konami.</p><p class="terrain-note">Additional car models adapted for the sandbox. <span data-car-credits></span></p></details>
	</section>
	</div>
	<div class="lab-foot"><div class="lab-pending" data-lab-waiting role="status" hidden>
	<p data-waiting="landform" hidden><span>Landform settings changed</span><button type="button" data-waiting-do="generate">Generate now</button></p>
	<p data-waiting="layers" hidden><span>Material layers changed</span><button type="button" data-waiting-do="layers">Apply</button></p>
	<p data-waiting="road" hidden><span>Road edited</span><button type="button" data-waiting-do="road">Apply</button><button type="button" data-waiting-do="road-revert">Discard</button></p>
	</div><div class="terrain-row lab-file"><button data-action="save">Save file</button><button data-action="load">Load file</button><button data-action="reset-camera">Home view</button></div><input data-file type="file" accept=".json,application/json" hidden></div>
	</div></div></details><p class="terrain-menu-live" data-menu-live aria-live="polite"></p><output class="terrain-demo-status" data-demo-status aria-live="off" hidden></output><output class="terrain-split-time" data-split-time aria-live="polite" aria-atomic="true"></output><div class="terrain-hud"><p data-journey-sign hidden></p><p data-status role="status">Preparing the landscape…</p><p class="terrain-race" data-race hidden></p><p class="terrain-pending" data-pending>Preparing terrain…</p><pre data-diagnostics></pre></div>`;
}

/** Read text the page kept, or an empty string when there is none or storage is refused. */
function readStored(key)
{
	try
	{
		return localStorage.getItem(key) ?? '';
	}
	catch
	{
		// Storage can be refused, as in a private window.
	}

	return '';
}

/** Keep text in the page. A private window may refuse; what it holds then lasts for this visit. */
function keepStored(key, text)
{
	try
	{
		localStorage.setItem(key, text);
	}
	catch
	{
		// Storage can be refused, as in a private window.
	}
}
