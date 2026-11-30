const labels = {
	exposure: 'Exposure'
	, skyLight: 'Sky light'
	, nightGlow: 'Night glow'
	, azimuth: 'Sun azimuth · °'
	, elevation: 'Sun elevation · °'
	, starBrightness: 'Star brightness · %'
	, starTwinkle: 'Star twinkle · %'
	, shootingStars: 'Shooting stars / min'

	, coverage: 'Cloud cover · %'
	, altitude: 'Cloud altitude · ft'
	, shadow: 'Cloud shadow · %'
	, cloudLight: 'Cloud light · %'
	, stormDark: 'Storm darkness · %'
	, wind: 'Wind · mph'
	, heading: 'Wind heading · °'
	, intensity: 'Precipitation · %'
	, lightning: 'Lightning · %'
};

function mount(root, map, signal, context)
{
	root.innerHTML = `<summary>Sky and weather boundaries</summary>
	<label class="terrain-check"><input type="checkbox" data-enable> Set journey conditions</label>
	<div data-controls hidden><p class="terrain-note">Set the departure conditions, then add boundaries. The sky and weather ease toward each boundary as you drive east. After the last one, conditions hold.</p>
	<label class="terrain-field">Landscape<select data-square></select></label>
	<label class="terrain-field">Edit conditions<select data-stop></select></label>
	<div class="journey-actions"><button type="button" data-add>Add boundary</button><button type="button" data-plot aria-pressed="false">Place on map</button><button type="button" data-remove>Remove boundary</button></div>
	<label class="terrain-field" data-position-row>Position from west edge · %<input type="number" min="0.01" max="100" step="any" data-position></label>
	<p role="status" class="terrain-note" data-note></p>
	<label class="terrain-field">Weather preset<select data-preset><option value="">Custom</option></select></label>
	<label class="terrain-field">Precipitation type<select data-kind><option value="none">None</option><option value="rain">Rain</option><option value="snow">Snow</option></select></label>
	<div class="journey-fields" data-fields></div></div>
	<button type="button" data-apply>Apply to current journey</button>`;

	const el = s => root.querySelector('[data-' + s + ']');

	const on = (e, type, fn) => e.addEventListener(type, fn, {signal});

	const enable = el('enable'), square = el('square'), stop = el('stop');
	const position = el('position'), preset = el('preset');

	const drafts = new Map(), disabled = new Map();
	let selected = null, plotting = false, last = '', built = false, layout;

	const draft = () => drafts.get(layout);

	const rows = () => draft()?.stages[square.value] ?? [];

	const state = () => selected?.state ?? draft()?.initial;

	function makeFields(schema)
	{
		if(built || !schema) return;

		built = true;

		for(const key of Object.keys(schema.presets)) preset.add(new Option(key[0].toUpperCase()+key.slice(1), key));

		for(const [key,[min,max]] of Object.entries(schema.ranges))
		{
			const label = document.createElement('label'), input = document.createElement('input');
			label.className = 'terrain-field';
			label.textContent = labels[key];

			input.type = 'number';
			input.min = min;
			input.max = max;
			input.step = 'any';
			input.dataset.field = key;
			label.append(input);
			el('fields').append(label);

			on(input, 'change', () => {
				if(!input.reportValidity() || !Number.isFinite(input.valueAsNumber)) return render();

				state()[key] = input.valueAsNumber;
				render();
			});
		}
	}

	function render()
	{
		const ctx = context();
		makeFields(ctx.schema);
		const list = rows(), current = state();
		enable.disabled = !ctx.schema || !ctx.status;
		enable.checked = Boolean(draft());
		el('controls').hidden = !enable.checked;
		el('apply').hidden = !ctx.matches;
		el('apply').disabled = !enable.checked && !ctx.active;

		if(!current || !ctx.schema)
		{
			plotting = false;

			return;
		}

		if(selected && !list.includes(selected)) selected = null;

		stop.replaceChildren(new Option('Initial journey conditions', ''));

		for(const [i,row] of list.entries()) stop.add(new Option('Boundary · ' + row.at + '%', String(i)));
		stop.value = selected ? String(list.indexOf(selected)) : '';
		el('remove').disabled = !selected;
		el('position-row').hidden = !selected;

		if(selected) position.value = selected.at;

		el('plot').setAttribute('aria-pressed', String(plotting));
		el('note').textContent = plotting ? 'Click inside a landscape on the map to place a boundary.' : '';

		for(const input of el('fields').querySelectorAll('input')) input.value = state()[input.dataset.field];
		el('kind').value = state().kind;

		const matches = ([,values]) => Object.entries(values).every(([k,v]) => state()[k]===v);
		preset.value = Object.entries(ctx.schema.presets).find(matches)?.[0] ?? '';
	}

	function sync()
	{
		const ctx = context();

		const key = JSON.stringify(
			[ctx.layout,ctx.squares,ctx.matches,ctx.active,Boolean(ctx.schema),Boolean(ctx.status)]
		);

		if(key===last) return;

		last = key;

		if(layout!==ctx.layout)
		{
			selected = null;
			plotting = false;
		}

		layout = ctx.layout;
		const previous = square.value;
		square.replaceChildren(...ctx.squares.map(([id,title]) => new Option(title, id)));

		if(ctx.squares.some(([id]) => id===previous)) square.value = previous;

		if(previous!==square.value) selected = null;

		render();
	}

	function add(id, at)
	{
		const list = draft().stages[id] ??= [];

		if(list.some(row => row.at===at))
		{
			el('note').textContent = 'There is already a boundary at that position.';

			return;
		}

		square.value = id;
		let before = list.filter(row => row.at<at).at(-1)?.state;
		const {parent} = context(), seen = new Set([id]);

		for(let key = parent(id); !before && key && !seen.has(key); key = parent(key))
		{
			seen.add(key);
			before = draft().stages[key]?.at(-1)?.state;
		}

		before ??= draft().initial;
		selected = {at,state: {...before}};
		list.push(selected);
		list.sort((a, b) => a.at-b.at);
		plotting = false;
		render();
		context().draw();
	}

	on(enable, 'change', () => {
		const ctx = context();

		if(enable.checked && ctx.schema && ctx.status)
		{
			const values = {...ctx.status.settings,...ctx.status.weather.controls};
			const keys = ['kind',...Object.keys(ctx.schema.ranges)];

			drafts.set(
				layout
				, disabled.get(layout) ?? {initial: Object.fromEntries(keys.map(k => [k,values[k]])),stages: {}}
			);
		}
		else if(draft())
		{
			disabled.set(layout, draft());
			drafts.delete(layout);
		}

		selected = null;
		plotting = false;
		render();
		ctx.draw();
	});

	on(square, 'change', () => {selected = null; render();});

	on(stop, 'change', () => {selected = stop.value==='' ? null : rows()[Number(stop.value)]; render();});

	on(el('plot'), 'click', () => {plotting = !plotting; render();});

	on(el('add'), 'click', () => {
		const points = [0,...rows().map(r => r.at),100];
		let widest = 0, at = 50;

		for(let i = 1; i<points.length; i++)
		if(points[i]-points[i-1]>widest)
		{
			widest = points[i]-points[i-1];
			at = (points[i]+points[i-1])/2;
		}

		if(square.value) add(square.value, Number(at.toFixed(2)));
	});

	on(el('remove'), 'click', () => {
		rows().splice(rows().indexOf(selected), 1);
		selected = null;
		render();
		context().draw();
	});

	on(position, 'change', () => {
		const at = position.valueAsNumber;

		if(!position.reportValidity() || !Number.isFinite(at) || rows().some(r => r!==selected && r.at===at))
		{
			render();
			el('note').textContent = 'Choose a distinct position above 0% and up to 100%.';

			return;
		}

		selected.at = at;
		rows().sort((a, b) => a.at-b.at);
		render();
		context().draw();
	});

	on(preset, 'change', () => {Object.assign(state(), context().schema.presets[preset.value]); render();});

	on(el('kind'), 'change', () => {state().kind = el('kind').value; render();});

	on(el('apply'), 'click', () => context().apply());

	on(map, 'click', event => {
		if(!plotting || !draft()) return;

		const ctx = context(), rect = map.getBoundingClientRect();
		const u = (event.clientX-rect.left)/rect.width, v = (event.clientY-rect.top)/rect.height;

		for(const box of ctx.boxes)
		{
			const t = (u-box.x)/box.width+.5;

			if(t<0 || t>1 || Math.abs(v-box.y)>box.width/2) continue;

			add(box.id, Math.max(.01, Math.round(t*10000)/100));

			return;
		}

		el('note').textContent = 'Place the boundary inside a landscape square.';
	});

	return {
		sync


		, plan(ids){
			if(!draft()) return null;

			const stages = Object.fromEntries(
				Object.entries(draft().stages).filter(([id,v]) => ids.includes(id)&&v.length)
			);

			return structuredClone({initial: draft().initial,stages});
		}


		, restore(plan, mode){
			const at = mode===layout ? selected?.at : null;

			if(plan)
			drafts.set(mode, {initial: structuredClone(plan.initial),stages: {...structuredClone(plan.stages)}});
			else drafts.delete(mode);

			last = '';
			selected = rows().find(row => row.at===at) ?? null;
			sync();
		}


		, rename(from, to){
			if(draft()?.stages[from])
			{
				draft().stages[to] = draft().stages[from];
				delete draft().stages[from];
			}}


		, remove(id){if(draft()) delete draft().stages[id];}


		, markers(id){return draft()?.stages[id] ?? [];}
	};
}

export function activate({module})
{
	module.terrainJourneyClimate = {mount};

	return () => {delete module.terrainJourneyClimate;};
}
