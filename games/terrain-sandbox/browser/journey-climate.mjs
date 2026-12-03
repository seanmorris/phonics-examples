const labels = {
	exposure: 'Exposure'
	, skyLight: 'Sky light'
	, nightGlow: 'Night glow'
	, azimuth: 'Sun azimuth · °'
	, elevation: 'Sun elevation · °'
	, starBrightness: 'Star brightness · %'
	, starTwinkle: 'Star twinkle · %'
	, shootingStars: 'Shooting stars / min'

	, diskSize: 'Sun and moon size · %'
	, horizonMagnification: 'Extra size at horizon · %'
	, moonPhase: 'Moon phase · days since new moon'
	, moonGlow: 'Moon glow · %'
	, moonHalo: 'Moon halo · %'
	, aurora: 'Northern lights · %'
	, auroraSkyDim: 'Sky dim behind the lights · %'
	, auroraWarmth: 'Northern lights warmth · %'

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

function currentConditions({status, schema})
{
	const weather = status.weather.controls;
	const state = {kind: weather.kind};

	for(const key of Object.keys(schema.ranges)) state[key] = weather[key] ?? status.settings[key];

	return state;
}

function mount(root, map, signal, context)
{
	root.innerHTML = `<summary>Sky and weather boundaries</summary>
	<label class="terrain-check"><input type="checkbox" data-enable> Set journey conditions</label>
	<div data-controls hidden><p class="terrain-note">Set the departure conditions, then add boundaries. The sky and weather ease toward each boundary as you drive east. Drag a dashed line to move a boundary.</p>
	<label class="terrain-field">Landscape<select data-square></select></label>
	<label class="terrain-field">Edit conditions<select data-stop></select></label>
	<div class="journey-actions"><button type="button" data-add>Add boundary</button><button type="button" data-plot aria-pressed="false">Place on map</button><button type="button" data-remove>Remove boundary</button></div>
	<label class="terrain-field" data-position-row>Position from west edge · %<input type="number" min="0.01" max="100" step="any" data-position></label>
	<button type="button" data-copy-current>Copy current sky and weather</button>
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
	let selected = null, drag = null, plotting = false, last = '', built = false, layout;

	const draft = () => drafts.get(layout);

	const rows = () => draft()?.stages[square.value] ?? [];

	// Match the runtime's entrance rule, including the recorded incoming arm at a rejoin.

	function entrance(id, parent)
	{
		const seen = new Set([id]);

		for(let key = parent(id); key && !seen.has(key); key = parent(key))
		{
			const boundary = draft().stages[key]?.at(-1);

			if(boundary) return boundary.state;

			seen.add(key);
		}

		return draft().initial;
	}

	function edit(values)
	{
		if(selected) Object.assign(selected.state, values);
		else if(!context().parent(square.value)) Object.assign(draft().initial, values);

		render();
	}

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

				edit({[key]: input.valueAsNumber});
			});
		}
	}

	function render()
	{
		const ctx = context();
		makeFields(ctx.schema);
		const list = rows();
		enable.disabled = !ctx.schema || !ctx.status;
		enable.checked = Boolean(draft());
		el('controls').hidden = !enable.checked;
		el('apply').hidden = !ctx.matches;
		el('apply').disabled = !enable.checked && !ctx.active;

		if(!draft() || !ctx.schema)
		{
			plotting = false;

			return;
		}

		if(selected && !list.includes(selected)) selected = null;

		const parent = ctx.parent(square.value);
		const current = selected?.state ?? entrance(square.value, ctx.parent);
		const inherited = Boolean(parent && !selected);
		const parentLabel = ctx.squares.find(([id]) => id===parent)?.[1] ?? parent;
		const entryLabel = parent ? 'Entry conditions from ' + parentLabel : 'Initial journey conditions';
		stop.replaceChildren(new Option(entryLabel, ''));

		for(const [i,row] of list.entries()) stop.add(new Option('Boundary · ' + row.at + '%', String(i)));
		stop.value = selected ? String(list.indexOf(selected)) : '';
		el('remove').disabled = !selected;
		el('position-row').hidden = !selected;

		if(selected) position.value = selected.at;

		el('plot').setAttribute('aria-pressed', String(plotting));
		el('note').textContent = plotting ? 'Click inside a landscape on the map to place a boundary.' : '';

		for(const input of el('fields').querySelectorAll('input'))
		{
			input.value = current[input.dataset.field];
			input.disabled = inherited;
		}

		preset.disabled = el('kind').disabled = inherited;
		el('copy-current').disabled = inherited || !ctx.status;
		el('kind').value = current.kind;

		const matches = ([,values]) => Object.entries(values).every(([k,v]) => current[k]===v);
		preset.value = Object.entries(ctx.schema.presets).find(matches)?.[0] ?? '';
	}

	function sync()
	{
		const ctx = context();

		const parents = ctx.squares.map(([id]) => ctx.parent(id));

		const key = JSON.stringify(
			[ctx.layout,ctx.squares,ctx.matches,ctx.active,parents,Boolean(ctx.schema),Boolean(ctx.status)]
		);

		if(key===last) return;

		last = key;

		if(layout!==ctx.layout)
		{
			selected = null;
			plotting = false;
		}

		layout = ctx.layout;
		const previous = square.value, sameStage = square.options[0]?.value===ctx.squares[0]?.[0];
		square.replaceChildren(...ctx.squares.map(([id,title]) => new Option(title, id)));

		if(sameStage && ctx.squares.some(([id]) => id===previous)) square.value = previous;

		if(previous!==square.value || !sameStage) selected = null;

		if(drag && (!sameStage || !rows().includes(drag.row))) endDrag();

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
		const before = list.filter(row => row.at<at).at(-1)?.state ?? entrance(id, context().parent);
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
			drafts.set(layout, disabled.get(layout) ?? {initial: currentConditions(ctx), stages: {}});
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

	on(el('copy-current'), 'click', () => {
		edit(currentConditions(context()));

		if(!plotting) el('note').textContent = 'Current sky and weather copied.';
	});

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

	on(preset, 'change', () => edit(context().schema.presets[preset.value]));

	on(el('kind'), 'change', () => edit({kind: el('kind').value}));

	on(el('apply'), 'click', () => context().apply());

	// Hit-test the same landscape boxes and west-edge percentages used to draw the lines.

	function hit(event)
	{
		if(!draft() || plotting) return null;

		const ctx = context(), rect = map.getBoundingClientRect();
		const u = (event.clientX-rect.left)/rect.width, v = (event.clientY-rect.top)/rect.height;
		let nearest = null, distance = event.pointerType==='touch' ? 12 : 7;

		for(const box of ctx.layout==='network' ? ctx.boxes.slice(0, 1) : ctx.boxes)
		{
			if(Math.abs(v-box.y)>box.width/2 || Math.abs(u-box.x)>box.width/2) continue;

			for(const row of draft().stages[box.id] ?? [])
			{
				const dx = Math.abs(u-box.x-(row.at/100-.5)*box.width)*rect.width;

				if(dx>distance) continue;

				nearest = {id: box.id, row, width: rect.width*box.width};
				distance = dx;
			}
		}

		return nearest;
	}

	function moveDrag(event)
	{
		const shift = (event.clientX-drag.x)*100/drag.width;
		const at = shift===0 ? drag.row.at : Math.max(.01, Math.min(100, Math.round((drag.row.at+shift)*100)/100));

		if(at===drag.at || rows().some(row => row!==drag.row && row.at===at)) return;

		drag.at = at;
		position.value = at;
		context().drawMap();
	}

	function endDrag()
	{
		const {pointer} = drag;
		drag = null;

		if(map.hasPointerCapture(pointer)) map.releasePointerCapture(pointer);

		map.style.cursor = '';
		render();
		context().draw();
	}

	on(map, 'pointerdown', event => {
		if(drag || event.button!==0 || !event.isPrimary) return;

		const match = hit(event);

		if(!match) return;

		square.value = match.id;
		selected = match.row;
		drag = {...match, pointer: event.pointerId, x: event.clientX, at: selected.at};
		map.setPointerCapture(event.pointerId);
		map.style.cursor = 'ew-resize';
		render();
	});

	on(map, 'pointermove', event => {
		if(!drag) map.style.cursor = hit(event) ? 'ew-resize' : '';
		else if(event.pointerId===drag.pointer) moveDrag(event);
	});

	on(map, 'pointerleave', () => {if(!drag) map.style.cursor = '';});

	on(map, 'pointerup', event => {
		if(event.pointerId!==drag?.pointer) return;

		moveDrag(event);
		drag.row.at = drag.at;
		rows().sort((a, b) => a.at-b.at);
		endDrag();
	});

	on(map, 'lostpointercapture', event => {if(event.pointerId===drag?.pointer) endDrag();});

	on(map, 'pointercancel', event => {if(event.pointerId===drag?.pointer) endDrag();});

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


		, restore(plan, mode, fromFile = false){
			const at = !fromFile && mode===layout ? selected?.at : null;

			if(fromFile)
			{
				disabled.delete(mode);

				if(drag) endDrag();

				plotting = false;
			}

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


		, markers(id){
			const list = draft()?.stages[id] ?? [];

			return drag?.id===id ? list.map(row => row===drag.row ? {...row,at: drag.at} : row) : list;
		}
	};
}

export function activate({module})
{
	module.terrainJourneyClimate = {mount};

	return () => {delete module.terrainJourneyClimate;};
}
