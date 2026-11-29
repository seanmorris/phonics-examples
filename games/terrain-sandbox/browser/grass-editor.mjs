// The Grass page of the Landscape Lab. Grass is a set of settings, and each preset is one choice of them. A landscape
// grows the preset of its surface until a preset is loaded here or a setting is changed. The session checks every
// change against the ranges it sends, so this page only shows the settings and sends what the player changes.

const INCH = .0254, FOOT = .3048, DEGREE = Math.PI / 180;

// Each control shows one setting, or one end of a pair, in the units a player reads. `to` turns meters, shares and
// cells per meter into what the control shows, and `from` turns it back. Blade spacing shows the density as the
// distance between blades, so it runs the other way.
const CONTROLS = [
	{key: 'height', label: 'Height · in', kind: 'range', step: .1, to: m => m/INCH, from: v => v*INCH}
	, {key: 'density', label: 'Blade spacing · in', kind: 'range', step: .1, to: d => 1/d/INCH, from: v => 1/(v*INCH)}
	, {key: 'width', label: 'Blade width · in', kind: 'range', step: .01, to: m => m/INCH, from: v => v*INCH}
	, {key: 'lean', label: 'Lean · %', kind: 'range', step: 1, to: s => 100*s, from: v => v/100}
	, {key: 'wind', label: 'Sway in the wind · in', kind: 'range', step: .1, to: m => m/INCH, from: v => v*INCH}
	, {key: 'tip', end: 0, label: 'Tip red · %', kind: 'range', step: 1, to: s => 100*s, from: v => v/100}
	, {key: 'tip', end: 1, label: 'Tip green · %', kind: 'range', step: 1, to: s => 100*s, from: v => v/100}
	, {key: 'tip', end: 2, label: 'Tip blue · %', kind: 'range', step: 1, to: s => 100*s, from: v => v/100}
	, {key: 'root', label: 'Light at the roots · %', kind: 'range', step: 1, to: s => 100*s, from: v => v/100}
	, {
		key: 'slope'
		, end: 0
		, label: 'Thins on slopes from · °'
		, kind: 'range'
		, step: 1
		, to: s => Math.acos(1-s)/DEGREE
		, from: v => 1-Math.cos(v*DEGREE)
	}
	, {
		key: 'slope'
		, end: 1
		, label: 'Gone on slopes from · °'
		, kind: 'range'
		, step: 1
		, to: s => Math.acos(1-s)/DEGREE
		, from: v => 1-Math.cos(v*DEGREE)
	}
	, {
		key: 'above'
		, end: 0
		, label: 'Starts above the water · ft'
		, kind: 'number'
		, step: .1
		, to: m => m /FOOT
		, from: v => v*FOOT
	}
	, {
		key: 'above'
		, end: 1
		, label: 'Full above the water · ft'
		, kind: 'number'
		, step: .1
		, to: m => m /FOOT
		, from: v => v*FOOT
	}
	, {
		key: 'top'
		, end: 0
		, label: 'Thins above elevation · ft'
		, kind: 'number'
		, step: 1
		, to: m => m /FOOT
		, from: v => v*FOOT
	}
	, {
		key: 'top'
		, end: 1
		, label: 'Gone above elevation · ft'
		, kind: 'number'
		, step: 1
		, to: m => m /FOOT
		, from: v => v*FOOT
	}
];

// The least room left between the start and the end of a pair, in the setting's own units.
const GAPS = {slope: .01, above: .1, top: 1};

// Where an elevation limit starts when it is turned on, in meters.
const FIRST_TOP = [600, 700];

/**
 * Markup of one control.
 * @param {object} control A row of CONTROLS.
 * @param {number} index Its place in CONTROLS.
 * @returns {string} The control's label and input.
 */
function controlMarkup(control, index)
{
	const hooks = `data-grass="${control.key}" data-grass-control="${index}" step="${control.step}"`;

	if(control.kind === 'range')
		return `<label class="terrain-control"><span>${control.label}</span><input type="range" ${hooks}>`
			+ '<output aria-hidden="true"></output></label>';

	return `<label class="terrain-field">${control.label}<input type="number" ${hooks}></label>`;
}

/**
 * Markup of the Grass page's contents.
 * @returns {string} The page's controls.
 */
function markup()
{

	const control = key => CONTROLS.map(controlMarkup).filter((html, index) => CONTROLS[index].key === key).join('');

	return `<style>
	.grass-tips{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:0 16px}
	.grass-tips>.terrain-control{margin-top:0}
	.grass-layers{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 16px}
	.grass-layers>.terrain-field{margin-top:0}
	@container terrain-lab (max-width:399px){.grass-layers{grid-template-columns:minmax(0,1fr)}}
	</style>
	<label class="terrain-field terrain-wide">Grass preset<select data-grass-preset></select></label>
	<p class="terrain-note" data-grass-note></p>
	<h2>Blades</h2>
	${control('height')}${control('density')}${control('width')}${control('lean')}
	<div class="terrain-wide">${control('wind')}</div>
	<h2>Color</h2>
	<div class="grass-tips">${control('tip')}</div>
	${control('root')}
	<p class="terrain-note">Each blade's tip is the ground's color brightened by these amounts of red, green and blue:
	100% leaves it the ground's color. Light at the roots is the share of the ground's light left between the blades and
	at their feet. The ground's grass color is under Surface, in Paint inks.</p>
	<h2>Where it grows</h2>
	${control('slope')}
	${control('above')}
	<label class="terrain-check terrain-wide"><input type="checkbox" data-grass-top>Thins out high up</label>
	${control('top')}
	<h2>Surface layers</h2>
	<p class="terrain-note" data-grass-layers-note></p>
	<div class="grass-layers" data-grass-layers></div>`;
}

/**
 * Connect the Grass page to the game.
 * @param {HTMLElement} page The Grass page.
 * @param {(action: object) => void} push Sends an action to the session.
 * @param {(id: string) => string} labelOf Names a preset or surface style.
 * @returns {(state: object) => void} Shows the session's grass on the page.
 */
function mount(page, push, labelOf)
{
	const picker = page.querySelector('[data-grass-preset]');
	const note = page.querySelector('[data-grass-note]');
	const inputs = [...page.querySelectorAll('[data-grass-control]')];
	const topCheck = page.querySelector('[data-grass-top]');
	const layerBox = page.querySelector('[data-grass-layers]');
	const layerNote = page.querySelector('[data-grass-layers-note]');
	let most = 6;
	let style = null, ranges = null, fill = .75, shown = '', presetsShown = '';

	const send = values => push({type: 'grass', values});

	const round = (value, step) => Number((Math.round(value/step)*step).toFixed(4));

	// A pair of settings read from its two controls, kept in order: the end that moved stays, the other gives way.

	const pair = (key, moved) => {
		const [start, end] = inputs.filter(input => input.dataset.grass === key)
			.map(input => CONTROLS[input.dataset.grassControl].from(Number(input.value)));

		const [low, high] = ranges[key], gap = GAPS[key];
		const values = [Math.min(high, Math.max(low, start)), Math.min(high, Math.max(low, end))];

		if(values[0] + gap > values[1])
		{
			if(moved === 0) values[1] = Math.min(high, values[0] + gap);

			values[0] = Math.min(values[0], values[1] - gap);
		}

		return values;
	};

	const changed = input => {
		const control = CONTROLS[input.dataset.grassControl];

		if(input.value === '' || !style) return;

		if(control.key === 'tip')
			return send({
				tip: inputs.filter(item => item.dataset.grass === 'tip')
				.map(item => CONTROLS[item.dataset.grassControl].from(Number(item.value)))
			});

		if(control.end !== undefined) return send({[control.key]: pair(control.key, control.end)});

		const value = control.from(Number(input.value));

		// Blades may not be wider than most of their cell. Whichever of the two moved, the other gives way.
		if(control.key === 'density' && style.width*value > fill) return send({density: value, width: .99*fill/value});

		if(control.key === 'width' && value*style.density > fill) return send({width: value, density: .99*fill/value});

		return send({[control.key]: value});
	};

	for(const input of inputs)
	{
		const control = CONTROLS[input.dataset.grassControl];

		if(control.kind === 'range')
		input.addEventListener('input', () => {
			input.nextElementSibling.textContent = String(round(Number(input.value), control.step));
			changed(input);
		});
		else input.addEventListener('change', () => changed(input));
	}

	topCheck.addEventListener('change', () => {
		if(!style) return;

		send({top: topCheck.checked ? FIRST_TOP : null});
	});

	// Each layer's list says whether the grass grows only on it, keeps off it, or pays it no attention. Layers named
	// by the settings but missing from this surface stay named, so loading another surface does not forget them.
	layerBox.addEventListener('change', event => {
		if(!event.target.matches('[data-grass-layer]') || !style) return;

		const listed = [...layerBox.querySelectorAll('[data-grass-layer]')];

		const kept = key => style[key].filter(id => !listed.some(item => item.dataset.grassLayer === id));

		const chosen = key => listed.filter(item => item.value === key).map(item => item.dataset.grassLayer);

		send({bare: [...kept('bare'), ...chosen('bare')], grow: [...kept('grow'), ...chosen('grow')]});
	});

	picker.addEventListener('change', () => {
		const value = picker.value;

		push(value === '' ? {type: 'grass', follow: true} : {type: 'grass', preset: value});
	});

	return state => {
		const setting = state.grassSetting;

		if(!setting) return;

		const layers = state.surfaceLayers ?? [];

		const key = JSON.stringify([setting.origin
			, setting.preset
			, setting.surface
			, setting.style
			, setting.journey
			, layers.map(row => [row.id, row.name, row.period > 0])
		]);

		if(key === shown) return;

		shown = key;
		({ranges, fill} = setting);
		most = setting.mostLayers ?? most;
		style = setting.journey ? null : setting.style;

		const presetsKey = JSON.stringify([setting.presets, setting.surface]);

		if(presetsKey !== presetsShown)
		{
			presetsShown = presetsKey;

			picker.replaceChildren(
				new Option(`Follows the surface · ${labelOf(setting.surface)}`, '')
				, ...setting.presets.map(id => new Option(labelOf(id), id))
				, new Option('None', 'none')
				, Object.assign(new Option('Own settings', 'custom'), {hidden: true, disabled: true})
			);
		}

		picker.value = setting.origin === 'surface' ? '' : setting.preset ?? 'custom';
		picker.disabled = setting.journey;

		const surface = labelOf(setting.surface);

		note.textContent = setting.journey
			? 'On a journey each landscape grows its own grass.'
			: setting.origin === 'surface'
				? setting.style
					? `This landscape grows the grass of the ${surface} surface. Change a setting to give it its own.`
					: `The ${surface} surface grows no grass. Choose a preset to grow some here.`
				: setting.preset === 'none'
					? 'This landscape grows no grass.'
					: setting.preset
						? `The ${labelOf(setting.preset)} grass. Change a setting to give this landscape its own.`
						: 'This landscape\'s own grass.';

		for(const input of [...inputs, topCheck]) input.disabled = !style;

		for(const input of inputs)
		{
			const control = CONTROLS[input.dataset.grassControl];
			const [low, high] = ranges[control.key].map(control.to);

			// A slider steps from its lowest end, so both ends sit on whole steps, inside the setting's range.
			input.min = String(round(Math.ceil(Math.min(low, high)/control.step - 1e-9)*control.step, control.step));
			input.max = String(round(Math.floor(Math.max(low, high)/control.step + 1e-9)*control.step, control.step));

			if(!style) continue;

			const value = control.end === undefined ? style[control.key] : style[control.key]?.[control.end];
			const shownValue = value === undefined || value === null
				? ''
				: String(round(control.to(value), control.step));

			// The elevation limit shows only while it is on.
			if(control.key === 'top') input.closest('label').hidden = style.top === null;

			// The control being dragged or typed in keeps what the player is doing.
			if(document.activeElement === input) continue;

			input.value = shownValue;

			if(control.kind === 'range') input.nextElementSibling.textContent = shownValue;
		}

		if(style) topCheck.checked = style.top !== null;

		layerNote.textContent
			= `Grass can grow only on some layers or keep off others, up to ${most} in all. It follows`
			+ ' each layer by the heights and slopes it covers, not by its patches, so a patchy layer such as scrub'
			+ ' counts everywhere it is allowed to appear. A layer that repeats in bands is not followed.';

		const followed = style ? style.bare.length + style.grow.length : 0;

		layerBox.replaceChildren(...layers.map(row => {
			const label = document.createElement('label');
			const list = document.createElement('select');
			const value = style?.grow.includes(row.id) ? 'grow' : style?.bare.includes(row.id) ? 'bare' : '';

			label.className = 'terrain-field';
			list.dataset.grassLayer = row.id;

			list.append(
				new Option(row.period > 0 ? 'Not followed' : 'No effect', '')
				, new Option('Grows only here', 'grow')
				, new Option('Keeps off', 'bare')
			);

			list.value = value;
			list.disabled = !style || row.period > 0;

			// Once the most layers are followed, the others can only be left alone.
			if(followed >= most && value === '')
			for(const option of list.options)
			option.disabled = option.value !== '';

			label.append(row.name, list);

			return label;
		}));
	};
}

export function activate({module})
{
	module.terrainGrassEditor = {markup, mount};
}
