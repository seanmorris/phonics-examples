/** The Lab edits tiles and checkpoint positions. PHP surveys the terrain and resolves the course. */
function markup(options)
{
	return `<section class="terrain-section" role="tabpanel" id="terrain-section-offroad" aria-labelledby="terrain-tab-offroad" data-tab-panel="offroad" hidden>
	<style>
	.offroad-map{display:block;width:100%;height:auto;touch-action:none;background:#152821;border:1px solid #657e6c;border-radius:5px}
	.offroad-tools{display:flex;gap:.4rem;flex-wrap:wrap;margin:.45rem 0}.offroad-tools button{flex:1 1 auto}
	.offroad-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.45rem .75rem}
	.offroad-fields label{display:grid;gap:3px}.offroad-fields :is(select,input){min-width:0;width:100%;box-sizing:border-box}
	</style><h3>Off-road race</h3>
	<canvas class="offroad-map" width="640" height="360" aria-label="Landscape grid and ordered checkpoints" tabindex="0"></canvas>
	<p class="terrain-note">Click an empty square to add a landscape. Drag a tile to move it, or drag a numbered gate to reroute.</p>
	<div class="offroad-tools"><button type="button" data-or="out" aria-label="Zoom out">−</button><button type="button" data-or="in" aria-label="Zoom in">+</button>
	<button type="button" data-or="remove">Remove tile</button></div>
	<div class="offroad-fields"><label>Landscape<select data-or="preset">${options('rolling-prairie')}</select></label>
	<label>Seed<input data-or="seed" maxlength="128" value="first-light"></label>
	<label>Orientation<select data-or="flip"><option value="false">North up</option><option value="true">Flip north/south</option></select></label>
	<label>Tile width<select data-or="span">${[1024,2048,4096,8192,16384].map(
		n => `<option value="${n}">${(n/1609.344).toFixed(2)} mi</option>`
	).join(
		''
	)}</select></label>
	<label>Course<select data-or="loop"><option value="true">Loop</option><option value="false">Point to point</option></select></label>
	<label>Target distance (mi)<input data-or="miles" type="number" min=".25" max="60" step=".25"></label>
	<label>Gate spacing (mi)<input data-or="spacing" type="number" min=".1" max="10" step=".1"></label></div>
	<div class="offroad-tools"><button type="button" data-or="build">Generate race</button><button type="button" data-or="cancel" hidden>Cancel</button>
	<button type="button" data-or="drive">Drive from start</button><button type="button" data-or="watch">Watch CPU</button></div>
	<div class="offroad-tools"><button type="button" data-or="open">Load race…</button><button type="button" data-or="save">Save race…</button></div>
	<input type="file" data-or="file" accept=".json,application/json" hidden><output aria-live="polite" data-or="note"></output></section>`;
}

function mount(frame, push, signal)
{
	const panel = frame.querySelector('[data-tab-panel=offroad]');
	const canvas = panel.querySelector('canvas');
	const ctx = canvas.getContext('2d');

	const field = name => panel.querySelector('[data-or="' + name + '"]');

	const tile = (col, row) => ({col,row,preset: 'rolling-prairie',seed: 'first-light',flip: false});
	let layout = {tiles: [tile(0, 0)],span: 2048,miles: 3,spacing: .5,loop: true}, selected = 0, zoom = 1;
	let plan = null, working = false, note = '', drag = null, active = false, pending = null, serial = 0;
	const images = new Map();

	const key = t => JSON.stringify([layout.span,t.preset,t.seed,t.flip]);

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

		if(!plan) return;

		const project = ([x,z]) => g.screen(g.cx+x/layout.span, g.cz+z/layout.span);
		ctx.beginPath();
		plan.line.forEach((p, i) => ctx[i ? 'lineTo' : 'moveTo'](...project(p)));
		ctx.strokeStyle = '#fbeba4';
		ctx.lineWidth = 2;
		ctx.stroke();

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

	function update()
	{
		const t = layout.tiles[selected];

		for(const k of ['preset','seed','flip']) field(k).value = String(t[k]);

		for(const k of ['span','loop','spacing','miles']) field(k).value = String(layout[k]);
		const joined = connected().size===layout.tiles.length;

		for(const k of ['drive','watch','save']) field(k).disabled = working || !plan || !active;
		field('remove').disabled = working || layout.tiles.length===1;
		field('build').disabled = working || !joined;
		field('cancel').hidden = !working;

		for(const el of panel.querySelectorAll('select,input:not([type=file])')) el.disabled = working;
		field('note').textContent = note || (!joined
			? 'Connect the outlined groups along a shared edge.'
			: plan ? (plan.length/1609.344).toFixed(2) + ' mi · ' + plan.gates.length + ' gates' : ''
		);

		paint();
	}

	function change() {plan = null;note = '';update();}

	function build(pins)
	{
		working = true;
		note = 'Surveying terrain…';
		update();
		push({type: 'offroad-build',layout: structuredClone(layout),...(pins ? {pins} : {})});
	}

	for(const k of ['preset','seed','flip','span','loop','spacing','miles'])
	field(k).addEventListener('change', () => {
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
		const action = e.target.closest('button')?.dataset.or;

		if(action==='build') build();

		if(action==='cancel')
		{
			push('offroad-cancel');
			working = false;
			note = '';
			update();
		}

		if(action==='drive' || action==='watch') push('offroad-' + action);

		if(action==='out' || action==='in')
		{
			zoom = Math.max(.45, Math.min(1.9, zoom*(action==='in' ? 1.24 : 1/1.24)));
			paint();
		}

		if(action==='remove')
		{
			layout.tiles.splice(selected, 1);
			selected = 0;
			change();
		}

		if(action==='open') field('file').click();

		if(action==='save' && plan)
		{
			const url = URL.createObjectURL(new Blob([JSON.stringify(plan)], {type: 'application/json'}));
			const link = document.createElement('a');
			link.href = url;
			link.download = 'off-road-race.json';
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

			if(doc?.format!=='phonics-offroad' || doc.version!==1) throw Error('Choose a saved off-road race.');

			push({type: 'offroad-open',plan: doc});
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

		const gate = plan?.gates.findIndex(idx => {
			const [px,pz] = plan.line[idx];

			return Math.hypot(g.cx+px/layout.span-x, g.cz+pz/layout.span-z)*g.scale<11;
		}) ?? -1;

		drag = {from: pos,pos,gate,tile: at(col, row),col,row};
		canvas.setPointerCapture(e.pointerId);
	}, {signal});

	canvas.addEventListener('pointermove', e => {
		if(drag)
		{
			drag.pos = pointer(e);

			if(drag.gate>=0)paint();
		}}, {signal}
	);

	canvas.addEventListener('pointercancel', () => {drag = null;paint();}, {signal});

	canvas.addEventListener('pointerup', e => {
		if(!drag)return;

		const d = drag;
		drag = null;
		const g = geometry(), pos = pointer(e), [x,z] = g.cell(...pos);
		const col = Math.round(x),row = Math.round(z), moved = Math.hypot(pos[0]-d.from[0], pos[1]-d.from[1])>4;

		if(d.gate>=0 && moved)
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

		resolved(doc) {
			plan = doc;
			working = false;
			active = !!doc;
			note = '';

			if(doc)
			{
				layout = structuredClone(doc.layout);
				selected = 0;
			}

			update();
		}


		, status(s) {
			active = !!s.offroadActive;

			if(s.offroadBuilding)
			{
				working = true;
				note = s.offroadBuilding;
			}
			else if(working || note==='Loading race…')
			{
				working = false;

				note = s.offroadError || s.message || '';
			}
			else if(s.offroadError)note = s.offroadError;

			if(!panel.hidden)
			{
				field('note').textContent = note || (plan
					? (plan.length/1609.344).toFixed(2) + ' mi · ' + plan.gates.length + ' gates'
					: field('note').textContent
				);

				if(field('cancel').hidden===working)update();
			}
		}


		, survey(){
			if(panel.hidden || !panel.closest('details')?.open || working || pending) return null;

			const t = layout.tiles.find(t => !images.has(key(t)));

			if(!t)return null;

			pending = {id: --serial,key: key(t)};

			return {id: serial,thumbnail: {...t,span: layout.span}};
		}


		, interruptSurvey(){pending = null;}


		, receive(result){
			if(pending?.id!==result.id)return;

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
