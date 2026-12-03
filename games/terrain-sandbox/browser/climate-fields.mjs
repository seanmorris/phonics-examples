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

const markup = grid => `<label class="terrain-field">Weather preset<select data-preset><option value="">Custom</option></select></label>
	<label class="terrain-field">Precipitation type<select data-kind><option value="none">None</option><option value="rain">Rain</option><option value="snow">Snow</option></select></label>
	<div class="${grid}" data-fields></div>`;

function mount(root, signal, edit)
{

	const el = name => root.querySelector('[data-' + name + ']');
	const preset = el('preset'), kind = el('kind');

	const on = (element, type, listener) => element.addEventListener(type, listener, {signal});
	let built = false, schema, shown;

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
				if(!input.reportValidity() || !Number.isFinite(input.valueAsNumber))
				{
					input.value = shown[input.dataset.field];

					return;
				}

				edit({[key]: input.valueAsNumber});
			});
		}
	}

	on(preset, 'change', () => { if(schema.presets[preset.value]) edit(schema.presets[preset.value]); });

	on(kind, 'change', () => edit({kind: kind.value}));

	return (definition, state, disabled = false) => {
		schema = definition;
		makeFields(schema);
		shown = state;

		for(const input of el('fields').querySelectorAll('input'))
		{
			input.value = state[input.dataset.field];
			input.disabled = disabled;
		}

		kind.value = state.kind;
		preset.disabled = kind.disabled = disabled;

		const matches = ([,values]) => Object.entries(values).every(([key,value]) => state[key] === value);
		preset.value = Object.entries(schema.presets).find(matches)?.[0] ?? '';
	};
}

export function activate({module})
{
	module.terrainClimateFields = {markup, mount, currentConditions};

	return () => {delete module.terrainClimateFields;};
}
