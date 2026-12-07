const roadFields = [
	{key: 'width', label: 'Pavement width', unit: 'ft', initial: 18, min: .5, max: 1024}
	, {key: 'shoulder', label: 'Shoulder width', unit: 'ft', initial: 8, min: .01, max: 1024}
	, {key: 'crown', label: 'Crown height', unit: 'ft', initial: 0, min: -1024, max: 1024}
	, {key: 'gradePreference', label: 'Grade preference', unit: 'gradeCostAt20', initial: 8, min: 0, max: 100}
	, {key: 'turnRadius', label: 'Minimum turn radius', unit: 'ft', initial: 6, min: 1}
];

const roadDefaults = Object.fromEntries(roadFields.map(f => [f.key, f.initial]));

function roadGeometry()
{
	const fields = roadFields.map(({key, label, unit, initial, min, max}) =>
		`<label>${label} · ${unit === 'ft' ? 'ft' : '%'}<input data-or="${key}" type="number" required
			data-unit="${unit}" data-circuit-initial="${initial}" value="${initial}" min="${min}" ${max === undefined ? '' : `max="${max}"`} step="any"></label>`
	).join('');

	return `<h3>Road geometry</h3><div class="offroad-fields">${fields}</div>
	<p class="terrain-note">Shoulder width applies on each side. Crown height raises or lowers the center of the pavement.
	Grade preference sets the extra travel cost on a 20% slope. Increase the minimum turn radius for wider bends.</p>`;
}

/** The Lab edits tiles and checkpoint positions. PHP surveys the terrain and resolves the course. */
function markup(options, mode = 'offroad')
{
	const rally = mode === 'rally';

	const html = `<section class="terrain-section" role="tabpanel" id="terrain-section-${mode}" aria-labelledby="terrain-tab-${mode}" data-tab-panel="${mode}" hidden>
	<style>
	.offroad-map{display:block;width:100%;height:auto;touch-action:none;background:#152821;border:1px solid #657e6c;border-radius:5px}
	.offroad-tools{display:flex;gap:.4rem;flex-wrap:wrap;margin:.45rem 0}.offroad-tools button{flex:1 1 auto}
	.offroad-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.45rem .75rem}
	.offroad-fields label{display:grid;gap:3px}.offroad-fields :is(select,input){min-width:0;width:100%;box-sizing:border-box}
	</style><h3>${rally ? 'Rally stage' : 'Off-road race'}</h3>
	<canvas class="offroad-map" width="640" height="360" aria-label="${rally ? 'Rally tiles, road and route points' : 'Landscape grid and ordered checkpoints'}" tabindex="0"></canvas>
	<p class="terrain-note">Click an empty square to add a landscape. ${rally
		? 'Drag S and F to place the start and finish. Add via points to steer the road through a pass. The yellow marks show the timed splits.'
		: 'Drag a tile to move it, or drag a numbered gate to reroute.'}</p>
	<div class="offroad-tools"><button type="button" data-or="out" aria-label="Zoom out">−</button><button type="button" data-or="in" aria-label="Zoom in">+</button>
	<button type="button" data-or="remove">Remove tile</button></div>
	${rally
		? `<div class="offroad-tools"><label>Map tool <select data-or="tool">
	<option value="tiles">Move tiles or points</option><option value="start">Place start</option>
	<option value="via">Add via point</option><option value="finish">Place finish</option></select></label>
	<button type="button" data-or="unpin">Remove selected via</button></div>
	<button type="button" data-or="example">Try Prairie → Canyon → Mountain Ridges</button>`
		: ''}
	<div class="offroad-fields"><label>Landscape<select data-or="preset">${options('rolling-prairie')}</select></label>
	<label>Seed<input data-or="seed" maxlength="128" value="first-light"></label>
	<label>Orientation<select data-or="flip"><option value="false">North up</option><option value="true">Flip north/south</option></select></label>
	<label>Tile width<select data-or="span">${[1024,2048,4096,8192,16384].map(
		n => `<option value="${n}">${(n/1609.344).toFixed(2)} mi</option>`
	).join(
		''
	)}</select></label>
	${rally
		? ''
		: `<label>Course<select data-or="loop"><option value="true">Loop</option><option value="false">Point to point</option></select></label>
	<label>Target distance (mi)<input data-or="miles" type="number" min=".25" max="60" step=".25"></label>`}
	<label>${rally
		? 'Split spacing'
		: 'Gate spacing'} (mi)<input data-or="spacing" type="number" min=".1" max="10" step=".1"></label></div>
	${rally ? `<h3>Tile elevation</h3><div class="offroad-fields"><label>Tile sea level · ft
	<input data-or="waterLevel" data-unit="ft" type="number" step="any" min="-10000" max="10000" required></label>
	<button type="button" data-or="presetSea">Use preset sea level</button></div>
	<p class="terrain-note">All tiles share one water surface. Lower this value to raise the selected land relative to the water.</p>
	<div data-or="seams" aria-live="polite"></div>` + roadGeometry() : ''}
	<div class="offroad-tools"><button type="button" data-or="build">${rally ? 'Generate road' : 'Generate race'}</button><button type="button" data-or="cancel" hidden>Cancel</button>
	<button type="button" data-or="drive">Drive from start</button><button type="button" data-or="watch">Watch CPU</button></div>
	<div class="offroad-tools"><button type="button" data-or="open">Load ${rally
		? 'stage'
		: 'race'}…</button><button type="button" data-or="save">Save ${rally ? 'stage' : 'race'}…</button></div>
	<input type="file" data-or="file" accept=".json,application/json" hidden><output aria-live="polite" data-or="note"></output></section>`;

	return rally ? html.replaceAll('data-or=', 'data-rally=') : html;
}

function mount(frame, push, signal, mode = 'offroad', units)
{
	const rally = mode === 'rally';
	const attr = rally ? 'data-rally' : 'data-or';
	const panel = frame.querySelector(`[data-tab-panel=${mode}]`);
	const canvas = panel.querySelector('canvas');
	const ctx = canvas.getContext('2d');

	const field = name => panel.querySelector(`[${attr}="${name}"]`);

	const tile = (col, row) => ({col,row,preset: 'rolling-prairie',seed: 'first-light',flip: false});
	let layout = {tiles: [tile(0, 0)],span: 2048,miles: 3,spacing: .5,loop: !rally}, selected = 0, zoom = 1;
	let road = {...roadDefaults};
	let pins = null, selectedPin = -1;
	let plan = null, working = false, note = '', drag = null, active = false, pending = null, serial = rally ? -1 : 0;
	const images = new Map();
	let presets = {}, edges = null, seamError = '';

	const key = t => JSON.stringify([layout.span,t.preset,t.seed,t.flip,t.waterLevel]);

	const at = (col, row) => layout.tiles.findIndex(t => t.col===col && t.row===row);

	function geometry()
	{
		const xs = layout.tiles.map(t => t.col), zs = layout.tiles.map(t => t.row);
		const xmin = Math.min(...xs), xmax = Math.max(...xs), zmin = Math.min(...zs), zmax = Math.max(...zs);
		const scale = Math.min(canvas.width/(xmax-xmin+3), canvas.height/(zmax-zmin+3))*zoom;
		const cx = (xmin+xmax)/2, cz = (zmin+zmax)/2;

		return {
			cx
			, cz
			, scale
			, screen: (x, z) => [canvas.width/2+(x-cx)*scale,canvas.height/2+(z-cz)*scale]
			, cell: (x, y) => [cx+(x-canvas.width/2)/scale,cz+(y-canvas.height/2)/scale]
		};
	}

	function connected()
	{
		const found = new Set([0]), queue = [0];

		for(const i of queue)
		{
			const {col,row} = layout.tiles[i];

			for(const [dx,dz] of [[1,0],[-1,0],[0,1],[0,-1]])
			{
				const j = at(col+dx, row+dz);

				if(j>=0 && !found.has(j))
				{
					found.add(j);
					queue.push(j);
				}
			}
		}

		return found;
	}

	function routePoints()
	{
		if(pins) return pins;

		const cells = layout.tiles;

		return [[cells[0].col - .32, cells[0].row]
			, ...cells.slice(1, -1).map(t => [t.col,t.row])
			, [cells.at(-1).col + .32, cells.at(-1).row]
		];
	}

	function markers(g, project)
	{
		const points = routePoints();

		if(!plan)
		{
			ctx.beginPath();
			points.forEach((p, i) => ctx[i ? 'lineTo' : 'moveTo'](...g.screen(...p)));
			ctx.setLineDash([5,5]);
			ctx.strokeStyle = '#e9deac';
			ctx.stroke();
			ctx.setLineDash([]);
		}
		else
		for(const idx of plan.gates.slice(1, -1))
		{
			const [x,y] = project(plan.line[idx]);
			ctx.fillStyle = '#ffdd79';
			ctx.fillRect(x-2, y-2, 4, 4);
		}

		points.forEach((p, i) => {
			const [x,y] = drag?.pin===i ? drag.pos : g.screen(...p);
			ctx.beginPath();
			ctx.arc(x, y, i===selectedPin ? 10 : 8, 0, 2*Math.PI);
			ctx.fillStyle = i===0 ? '#385e25' : i===points.length-1 ? '#862f21' : '#204d67';
			ctx.fill();
			ctx.strokeStyle = 'white';
			ctx.stroke();
			ctx.fillStyle = 'white';
			ctx.textAlign = 'center';
			ctx.fillText(i===0 ? 'S' : i===points.length-1 ? 'F' : String(i), x, y+4);
		});
	}

	function setPin(point, index)
	{
		pins = routePoints().map(p => [...p]);

		if(index===null)
		{
			// Insert into the nearest leg, so adding a pass near the start keeps the finish in place.
			let best = Infinity;

			for(let i = 1; i<pins.length; i++)
			{
				const [a,b] = pins[i-1], dx = pins[i][0]-a, dz = pins[i][1]-b;
				const f = Math.min(1, Math.max(0, ((point[0]-a)*dx+(point[1]-b)*dz)/(dx*dx+dz*dz || 1)));
				const d = Math.hypot(point[0]-a-f*dx, point[1]-b-f*dz);

				if(d<best)
				{
					best = d;
					index = i;
				}
			}

			pins.splice(index, 0, point);
		}
		else pins[index] = point;

		selectedPin = index;
		field('tool').value = 'tiles';
		change();
	}

	function paint()
	{
		const g = geometry(), s = g.scale, half = s/2, group = connected();
		ctx.clearRect(0, 0, canvas.width, canvas.height);
		const [west,north] = g.cell(0, 0), [east,south] = g.cell(canvas.width, canvas.height);
		ctx.strokeStyle = '#3a5144';
		ctx.lineWidth = 1;

		for(let x = Math.round(west); x<=Math.ceil(east); x++)
		for(let z = Math.round(north); z<=Math.ceil(south); z++)
		{
			const [px,py] = g.screen(x, z);
			ctx.strokeRect(px-half, py-half, s, s);
		}

		for(const [i,t] of layout.tiles.entries())
		{
			const [x,y] = g.screen(t.col, t.row), image = images.get(key(t));
			ctx.fillStyle = '#344d40';
			ctx.fillRect(x-half, y-half, s, s);

			if(image) ctx.drawImage(image, x-half, y-half, s, s);

			ctx.strokeStyle = group.has(i) ? (i===selected ? '#eff58f' : '#90b9a2') : '#ff927f';
			ctx.lineWidth = i===selected ? 3 : 2;
			ctx.strokeRect(x-half+2, y-half+2, s-4, s-4);
			ctx.fillStyle = '#10231be0';
			ctx.fillRect(x-half+2, y+half-19, s-4, 17);
			ctx.fillStyle = 'white';
			ctx.font = '13px sans-serif';
			ctx.textAlign = 'center';

			ctx.fillText(t.preset, x, y+half-6, s-8);
		}

		const project = ([x,z]) => g.screen(g.cx+x/layout.span, g.cz+z/layout.span);

		if(!plan)
		{
			if(rally) markers(g, project);

			return;
		}

		ctx.beginPath();
		plan.line.forEach((p, i) => ctx[i ? 'lineTo' : 'moveTo'](...project(p)));
		ctx.strokeStyle = '#fbeba4';
		ctx.lineWidth = 2;
		ctx.stroke();

		if(rally)
		{
			markers(g, project);

			return;
		}

		plan.gates.forEach((idx, i) => {
			const [x,y] = drag?.gate===i ? drag.pos : project(plan.line[idx]);
			ctx.beginPath();
			ctx.arc(x, y, 9, 0, 2*Math.PI);
			ctx.fillStyle = i===0 ? '#536f20' : '#172e27';
			ctx.fill();
			ctx.strokeStyle = 'white';
			ctx.lineWidth = 1.4;
			ctx.stroke();
			ctx.fillStyle = 'white';

			ctx.fillText(String(i+1), x, y+4);
		});
	}

	function courseSummary()
	{
		const miles = plan.length / 1609.344;
		const legs = plan.gates.length - 1;
		const summary = miles.toFixed(2) + ' mi · ' + plan.gates.length + ' gates';

		if(rally && Math.round(miles / plan.layout.spacing) > legs)
			return summary + ' · Split spacing widened to ' + (miles / legs).toFixed(2) + ' mi on average';

		return summary;
	}

	function tileSea(i)
	{
		const t = layout.tiles[i];
		return t.waterLevel ?? presets[t.preset]?.waterLevel;
	}

	function showSeams()
	{
		const box = field('seams');
		box.replaceChildren();
		if(seamError) box.textContent = seamError;
		for(const edge of edges ?? [])
		{
			if(!edge.warning && (Math.abs(edge.gap)<.3 || ![edge.a,edge.b].includes(selected))) continue;
			const target = selected===edge.b ? edge.b : selected===edge.a && selected!==0 ? edge.a : edge.b;
			const neighbor = target===edge.b ? edge.a : edge.b;
			const gap = target===edge.b ? edge.gap : -edge.gap;
			const suggested = tileSea(target) + gap;
			const targetTile = layout.tiles[target], other = layout.tiles[neighbor];
			const name = t => t.preset + ' (' + t.col + ', ' + t.row + ')';
			const row = document.createElement('p');
			row.className = 'terrain-note';
			row.textContent = (edge.warning ? 'Steep join. ' : '') + name(targetTile) + ' sits '
				+ Math.round(Math.abs(gap)/units.FOOT) + ' ft ' + (gap>0 ? 'above ' : 'below ') + name(other)
				+ (edge.crossed ? ' at the planned crossing.' : ' at the middle of their shared edge.');
			box.append(row);
			const button = document.createElement('button');
			button.type = 'button';
			button.setAttribute(attr, 'matchSea');
			button.dataset.tile = target;
			button.dataset.level = String(suggested);
			button.disabled = working || !Number.isFinite(suggested) || Math.abs(suggested)>10000;
			button.textContent = 'Set ' + targetTile.preset + ' sea level to ' + Math.round(suggested/units.FOOT) + ' ft';
			box.append(button);
		}
	}

	// Only spans crossing tile boundaries are needed by the PHP edge survey.
	function crossingSegments()
	{
		const g = geometry();
		const line = plan ? plan.line.map(([x,z]) => [g.cx+x/layout.span,g.cz+z/layout.span]) : routePoints();
		const segments = [];
		for(let i=1;i<line.length;i++)
			if(Math.round(line[i][0])!==Math.round(line[i-1][0]) || Math.round(line[i][1])!==Math.round(line[i-1][1]))
				segments.push([line[i-1],line[i]]);
		return segments;
	}

	function update()
	{
		const t = layout.tiles[selected];

		for(const k of ['preset','seed','flip']) field(k).value = String(t[k]);

		for(const k of (rally ? ['span','spacing'] : ['span','loop','spacing','miles']))
		field(k).value = String(layout[k]);
		const joined = connected().size===layout.tiles.length;

		for(const k of ['drive','watch']) field(k).disabled = working || !plan || !active;
		field('save').disabled = working || (rally ? !joined : !plan || !active);

		if(rally)
		{
			field('example').disabled = working;
			units.setFieldValue(field('waterLevel'),tileSea(selected));
			field('presetSea').disabled = working || t.waterLevel===undefined;
			showSeams();

			for(const {key} of roadFields) units.setFieldValue(field(key), road[key]);
		}

		if(rally) field('unpin').disabled = working || selectedPin<=0 || selectedPin>=routePoints().length-1;

		field('remove').disabled = working || layout.tiles.length===1;
		field('build').disabled = working || !joined;
		field('cancel').hidden = !working;

		for(const el of panel.querySelectorAll('select,input:not([type=file])')) el.disabled = working;
		field('note').textContent = note || (!joined
			? 'Connect the outlined groups along a shared edge.'
			: plan ? courseSummary() : ''
		);

		paint();
	}

	function invalidateSeams()
	{
		edges = null;
		seamError = '';
		if(pending?.seams) pending = null;
	}
	function change() {plan = null;note = '';invalidateSeams();update();}

	function build(pins)
	{
		working = true;
		note = 'Surveying terrain…';
		update();

		push(
			{
				type: mode + '-build'
				, layout: structuredClone(layout)
				, ...(rally ? {pins: routePoints(), road: {...road}} : pins ? {pins} : {})
			}
		);
	}

	if(rally) field('waterLevel').addEventListener('change', () => {
		const input = field('waterLevel');
		if(input.reportValidity()) layout.tiles[selected].waterLevel = units.metricValue(input);
		change();
	}, {signal});

	if(rally)
	for(const {key} of roadFields)
	field(key).addEventListener('change', () => {
		const el = field(key);

		if(el.reportValidity())
		{
			road[key] = units.metricValue(el);
			change();
		}
		else update();
	}, {signal});

	for(const k of ['preset','seed','flip','span','loop','spacing','miles'])
	field(k)?.addEventListener('change', () => {
		const el = field(k);

		if(!el.checkValidity())
		{
			el.reportValidity();
			update();

			return;
		}

		if(['preset','seed','flip'].includes(k)) layout.tiles[selected][k] = k==='flip' ? el.value==='true' : el.value;
		else layout[k] = k==='loop' ? el.value==='true' : Number(el.value);

		change();
	}, {signal});

	panel.addEventListener('click', e => {
		const action = e.target.closest('button')?.getAttribute(attr);

		if(action==='build') build();
		if(action==='presetSea') {
			delete layout.tiles[selected].waterLevel;
			change();
		}
		if(action==='matchSea') {
			const button = e.target.closest('button');
			selected = Number(button.dataset.tile);
			layout.tiles[selected].waterLevel = Number(button.dataset.level);
			change();
		}

		if(action==='example')
		{
			layout = {
				tiles: [tile(0, 0), {...tile(1, 0), preset: 'canyon'}, {...tile(1, -1), preset: 'mountain'}]
				, span: 2048
				, miles: 3
				, spacing: .5
				, loop: false
			};

			road = {...roadDefaults};
			pins = [[-.32, 0], [.85, .05], [1, -1.25]];
			selected = 0;
			selectedPin = -1;
			zoom = 1;
			change();
		}

		if(action==='cancel')
		{
			push('offroad-cancel');
			working = false;
			note = '';
			update();
		}

		if(action==='drive' || action==='watch') push(mode + '-' + action);

		if(action==='out' || action==='in')
		{
			zoom = Math.max(.45, Math.min(1.9, zoom*(action==='in' ? 1.24 : 1/1.24)));
			paint();
		}

		if(action==='unpin' && selectedPin>0 && selectedPin<routePoints().length-1)
		{
			pins = routePoints().filter((p, i) => i!==selectedPin);
			selectedPin = -1;
			change();
		}

		if(action==='remove')
		{
			if(rally && pins)
			{
				const kept = pins.filter(([x,z]) => at(Math.round(x), Math.round(z))!==selected);
				pins = kept.length>=2 && kept[0]===pins[0] && kept.at(-1)===pins.at(-1) ? kept : null;
				selectedPin = -1;
			}

			layout.tiles.splice(selected, 1);
			selected = 0;
			change();
		}

		if(action==='open') field('file').click();

		if(action==='save' && (plan || rally))
		{
			const url = URL.createObjectURL(new Blob([JSON.stringify(
				rally ? {format: 'phonics-rally',version: 1,layout,pins: routePoints(),road} : plan
			)], {type: 'application/json'}
			));

			const link = document.createElement('a');
			link.href = url;
			link.download = rally ? 'rally-stage.json' : 'off-road-race.json';
			link.click();
			setTimeout(() => URL.revokeObjectURL(url), 1000);
		}
	}, {signal});

	field('file').addEventListener('change', async e => {
		try
		{
			const f = e.target.files[0];

			if(!f) return;

			if(f.size>4*1024*1024) throw Error('Race file exceeds 4 MiB.');

			const doc = JSON.parse(await f.text());

			if(doc?.format!==(rally ? 'phonics-rally' : 'phonics-offroad') || doc.version!==1)
				throw Error(rally ? 'Choose a saved rally stage.' : 'Choose a saved off-road race.');

			push(
				rally
					? {type: 'rally-build',layout: doc.layout,pins: doc.pins,road: doc.road}
					: {type: 'offroad-open',plan: doc}
			);

			working = true;
			note = 'Loading race…';
		}
		catch(error)
		{
			note = error.message;
		}

		e.target.value = '';
		update();
	}, {signal});

	function pointer(e)
	{
		const rect = canvas.getBoundingClientRect();

		return [(e.clientX-rect.left)*canvas.width/rect.width,(e.clientY-rect.top)*canvas.height/rect.height];
	}

	canvas.addEventListener('pointerdown', e => {
		if(working || e.button!==0) return;

		const pos = pointer(e), g = geometry();
		const [x,z] = g.cell(...pos), col = Math.round(x),row = Math.round(z);

		const pin = rally && field('tool').value==='tiles'
			? routePoints().findIndex(p => Math.hypot(p[0]-x, p[1]-z)*g.scale<11)
			: -1;

		const gate = !rally && plan
			? plan.gates.findIndex(idx => {
				const [px,pz] = plan.line[idx];

				return Math.hypot(g.cx+px/layout.span-x, g.cz+pz/layout.span-z)*g.scale<11;
			})
			: -1;

		drag = {from: pos,pos,gate,pin,tile: at(col, row),col,row};
		canvas.setPointerCapture(e.pointerId);
	}, {signal});

	canvas.addEventListener('pointermove', e => {
		if(drag)
		{
			drag.pos = pointer(e);

			if(drag.gate>=0 || drag.pin>=0)paint();
		}}, {signal}
	);

	canvas.addEventListener('pointercancel', () => {drag = null;paint();}, {signal});

	canvas.addEventListener('pointerup', e => {
		if(!drag)return;

		const d = drag;
		drag = null;
		const g = geometry(), pos = pointer(e), [x,z] = g.cell(...pos);
		const col = Math.round(x),row = Math.round(z), moved = Math.hypot(pos[0]-d.from[0], pos[1]-d.from[1])>4;

		const tool = rally ? field('tool').value : 'tiles';

		if(rally && (d.pin>=0 || tool!=='tiles'))
		{
			if(at(col, row)<0)
			{
				note = 'Choose a point on a landscape tile.';
				update();

				return;
			}

			if(d.pin>=0 && !moved)
			{
				selectedPin = d.pin;
				update();

				return;
			}

			if(tool==='via' && routePoints().length>=34)
			{
				note = 'The stage already has 32 via points.';
				update();

				return;
			}

			const idx = d.pin>=0 ? d.pin : tool==='start' ? 0 : tool==='finish' ? routePoints().length-1 : null;
			setPin([x,z], idx);
		}
		else if(d.gate>=0 && moved)
		{
			const pins = plan.gates.map(i => plan.line[i]);

			pins[d.gate] = [(x-g.cx)*layout.span,(z-g.cz)*layout.span];

			build(pins);
		}
		else if(d.tile>=0)
		{
			selected = d.tile;

			if(moved && at(col, row)<0)
			{
				if(rally && pins)
				pins = pins.map(
					([x,z]) => at(Math.round(x), Math.round(z))===selected ? [x+col-d.col,z+row-d.row] : [x,z]
				);

				Object.assign(layout.tiles[selected], {col,row});

				change();
			}
			else update();
		}
		else if(!moved && layout.tiles.length<7)
		{
			selected = layout.tiles.push(tile(col, row))-1;

			change();
		}
		else
		{
			note = layout.tiles.length===7 ? 'Seven landscapes per race.' : '';
			update();
		}
	}, {signal});

	update();

	return {

		setPresets(values) { presets = values; update(); },

		resolved(doc) {
			if(doc && (doc.format==='phonics-rally')!==rally)
			{
				active = false;
				update();

				return;
			}

			invalidateSeams();
			plan = doc;
			working = false;
			active = !!doc;
			note = '';

			if(doc)
			{
				layout = structuredClone(doc.layout);

				if(rally)
				{
					pins = structuredClone(doc.pins);
					road = {...roadDefaults, ...doc.road};
					selectedPin = -1;
				}

				selected = 0;
			}

			update();
		}


		, status(s) {
			active = rally ? !!s.rallyActive : !!s.offroadActive;
			const ours = s.tileBuildKind===mode;

			if(ours && s.offroadBuilding)
			{
				working = true;
				note = s.offroadBuilding;
			}
			else if(working || note==='Loading race…')
			{
				working = false;

				note = (ours && s.offroadError) || s.message || '';
			}


			if(!panel.hidden)
			{
				field('note').textContent = note || (plan
					? courseSummary()
					: field('note').textContent
				);

				if(field('cancel').hidden===working)update();
			}
		}


		, survey(){
			if(panel.hidden || !panel.closest('details')?.open || working) return null;

			// An actionable join warning takes priority over an unfinished map thumbnail.
			if(rally && layout.tiles.length>1 && edges===null && !pending?.seams) {
				pending = {id: serial -= 2,seams: true};
				return {id: pending.id,rallySeams: {tiles: layout.tiles,span: layout.span,segments: crossingSegments()}};
			}

			if(pending) return null;
			const t = layout.tiles.find(t => !images.has(key(t)));

			if(!t)return null;

			pending = {id: serial -= 2,key: key(t)};

			return {id: serial,thumbnail: {...t,span: layout.span}};
		}


		, interruptSurvey(){pending = null;}


		, receive(result){
			if(pending?.id!==result.id)return;

			if(pending.seams) {
				edges = result.edges ?? [];
				seamError = result.error ?? '';
				pending = null;
				showSeams();
				return;
			}

			const k = pending.key;
			pending = null;

			if(!result.rgb)
			{
				images.set(k, null);

				return;
			}

			const image = document.createElement('canvas');
			image.width = image.height = result.size;

			const c = image.getContext('2d');
			const pixels = c.createImageData(result.size, result.size);
			const rgb = atob(result.rgb);

			for(let i = 0; i<result.size**2; i++)
			{
				for(let j = 0; j<3; j++)pixels.data[4*i+j] = rgb.charCodeAt(3*i+j);
				pixels.data[4*i+3] = 255;
			}

			c.putImageData(pixels, 0, 0);

			if(images.size>=32)images.delete(images.keys().next().value);

			images.set(k, image);
			paint();
		}
	};
}

export function activate({module})
{
	module.terrainOffroadEditor = {markup,mount};

	return () => {delete module.terrainOffroadEditor;};
}
