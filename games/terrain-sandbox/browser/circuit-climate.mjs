function mount(root, signal, schema, send, fields)
{
	root.innerHTML = `<summary>Lap sky and weather</summary>
	<fieldset class="terrain-grid" aria-label="Lap conditions"><label class="terrain-field">Lap number<input type="number" min="1" step="1" required value="1" data-lap></label>
	<p class="terrain-note" data-summary></p>
	<label class="terrain-check"><input type="checkbox" data-spread> Spread these laps over the race</label>
	<p class="terrain-note" data-spread-note hidden>The first lap set here opens the race and the last closes it, whatever the race's length. Laps between take the conditions in between.</p>
	<label class="terrain-check"><input type="checkbox" data-enable> Set weather for this lap</label>
	<div class="terrain-grid" data-conditions hidden>
	<label class="terrain-check"><input type="checkbox" data-first> Use different weather while in first place</label>
	<p class="terrain-note">First-place weather applies in solo runs and to a lap begun ahead of the CPU racers, for the whole lap. Live and ghost races use regular weather.</p>
	<label class="terrain-field" data-which-row>Edit conditions<select data-which><option value="regular">Regular weather</option><option value="first">First-place weather</option></select></label>
	<button type="button" data-copy-current>Copy current sky and weather</button>
	${fields.markup('terrain-grid')}</div></fieldset>`;

	const el = key => root.querySelector('[data-' + key + ']');
	const number = el('lap'), which = el('which');

	const on = (element, type, listener) => element.addEventListener(type, listener, {signal});
	let status, generation, limit, locked, ready, laps = {}, spread = false, pending;

	const row = () => laps[number.valueAsNumber];

	const current = () => fields.currentConditions({status, schema: schema()});

	function publish()
	{
		pending = JSON.stringify([laps, spread]);
		send({type: 'circuit-weather', generation, laps: structuredClone(laps), spread});
		render();
	}

	const showFields = fields.mount(root, signal, values => {
		Object.assign(row()[which.value], values);
		publish();
	});

	function render()
	{
		root.querySelector('fieldset').disabled = !ready || locked;
		const valid = number.validity.valid && Number.isSafeInteger(number.valueAsNumber);
		const entry = valid && row();
		el('enable').disabled = !valid;
		el('enable').checked = Boolean(entry);
		el('conditions').hidden = !entry;

		el('spread').checked = spread;
		el('spread').disabled = !Object.keys(laps).length;
		el('spread-note').hidden = !spread;

		const configured = Object.keys(laps).filter(lap => !limit || Number(lap) <= limit);
		el('summary').textContent = configured.length
			? `Weather set for ${configured.length === 1 ? 'lap' : 'laps'} ${configured.join(', ')}.`
			: 'Laps without a weather setting use the landscape conditions.';

		if(!entry || !ready) return;

		el('first').checked = Boolean(entry.first);
		el('which-row').hidden = !entry.first;

		if(!entry.first) which.value = 'regular';

		showFields(schema(), entry[which.value]);
	}

	on(number, 'input', () => { which.value = 'regular'; render(); });

	on(which, 'change', render);

	on(el('enable'), 'change', () => {
		if(el('enable').checked) laps[number.valueAsNumber] = {regular: current()};
		else delete laps[number.valueAsNumber];

		which.value = 'regular';
		publish();
	});

	on(el('spread'), 'change', () => {
		spread = el('spread').checked;
		publish();
	});

	on(el('first'), 'change', () => {
		if(el('first').checked) row().first = {...row().regular};
		else delete row().first;

		which.value = row().first ? 'first' : 'regular';

		publish();
	});

	on(el('copy-current'), 'click', () => {
		row()[which.value] = current();
		publish();
	});

	return state => {
		status = state;
		const changed = generation !== state.generation;
		const max = state.course.laps ?? state.settings.gateLaps;
		const readOnly = Boolean(state.circuitWeatherLocked || state.demo.playhead !== null);

		if(changed)
		{
			laps = {};
			spread = false;
			pending = null;
			number.value = '1';
			which.value = 'regular';
		}

		if('circuitWeather' in state)
		{
			const incoming = state.circuitWeather ?? {};
			const incomingSpread = Boolean(state.circuitWeatherSpread);

			if(!pending || JSON.stringify([incoming, incomingSpread]) === pending)
			{
				laps = structuredClone(incoming);
				spread = incomingSpread;
				pending = null;
			}
		}
		else if(!changed && limit === max && locked === readOnly && ready === Boolean(schema())) return;

		generation = state.generation;
		limit = max;
		locked = readOnly;
		ready = Boolean(schema());
		number.max = limit ? String(limit) : '';

		if(limit && number.valueAsNumber > limit) number.value = String(limit);

		render();
	};
}

export function activate({module})
{
	module.terrainCircuitClimate = {mount: (...args) => mount(...args, module.terrainClimateFields)};

	return () => {delete module.terrainCircuitClimate;};
}
