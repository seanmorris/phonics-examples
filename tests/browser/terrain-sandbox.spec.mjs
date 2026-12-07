import {test, expect} from '@playwright/test';
import {PNG} from 'pngjs';
import fs from 'node:fs/promises';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import {gunzipSync} from 'node:zlib';
import {slow} from './slow.mjs';
import {labPage, labTab} from './lab.mjs';

const canvas = page => page.locator('canvas[data-terrain-sandbox]');

const status = page => canvas(page).evaluate(element => JSON.parse(element.dataset.terrainSandbox));

const control = (page, action) => page.locator(`.terrain-sandbox [data-action="${action}"]`);

/**
 * Open the panel tab that holds an element, as a player would before using it.
 * @param {import('@playwright/test').Page} page Sandbox page.
 * @param {string} selector CSS selector of a panel control.
 * @returns {Promise<import('@playwright/test').Locator>} The control.
 */
const field = async (page, selector) => {
	const control = page.locator(selector).first();

	const [section, inLab] = await control.evaluate(
		element => [element.closest('[role="tabpanel"]')?.id ?? '', Boolean(element.closest('.terrain-panel'))]
	);

	// The foot of the bar holds controls that belong to no page. They only need the bar open.
	if(inLab)
	{
		const collapsed = page.locator('.terrain-panel:not([open]) > summary');

		if(await collapsed.count()) await collapsed.click();
	}

	if(section) await labTab(page, page.locator(`.terrain-sandbox [aria-controls="${section}"]`));

	return page.locator(selector);
};

/** Open the tab holding a panel button, then press it. */
const press = async (page, action) => (await field(page, `.terrain-sandbox [data-action="${action}"]`)).click();

/** A small, flat landscape keeps authoring regressions independent of the streaming benchmark. */
function fixture({history = [], revision = 0} = {})
{
	const recipe = {
		preset: 'coast'
		, seed: 'browser-authoring'
		, worldSize: 128
		, spacing: 4
		, surround: 'none'
	};

	Object.assign(recipe, {heightScale: 0, detailAmplitude: 0, detailOctaves: 1});

	const landscape = {format: 'terrain-phonics', version: 1, recipe, history, cursor: history.length, revision};

	return {
		schema: 'phonics-landscape-sandbox'
		, version: 1
		, landscape
		, settings: {quality: .5, tool: 'navigate', radius: 20, amount: 12}
		, camera: {position: [0,40,0], yaw: 0, pitch: -1.5}
	};
}

async function load(page, document)
{
	const generation = (await status(page)).generation;

	await page.locator('.terrain-sandbox [data-file]').setInputFiles({
		name: 'landscape.json'
		, mimeType: 'application/json'
		, buffer: Buffer.from(JSON.stringify(document))
	});

	await expect.poll(async() => (await status(page)).generation).toBe(generation + 1);
}

async function restoreContext(page)
{
	const events = await canvas(page).evaluate(element => new Promise((resolve, reject) => {
		const extension = element.getContext('webgl2').getExtension('WEBGL_lose_context');

		if(!extension)
		{
			reject(Error('WebGL context-loss testing is unavailable'));

			return;
		}

		const observed = [];

		element.addEventListener('webglcontextlost', () => {
			observed.push('lost');
			setTimeout(() => extension.restoreContext(), 100);
		}, {once: true});

		element.addEventListener('webglcontextrestored', () => resolve([...observed, 'restored']), {once: true});
		extension.loseContext();
	}));

	expect(events).toEqual(['lost', 'restored']);
}

async function boot(page)
{
	const started = Date.now();
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	const initial = await status(page);

	console.log(
		'Terrain startup'
		, JSON.stringify({milliseconds: Date.now() - started, renderer: initial.renderer, renderMs: initial.renderMs})
	);

	if(initial.renderer.visible === 0)
	{
		await page.waitForTimeout(300);
		const next = await status(page);

		console.log(
			'Terrain preparation'
			, JSON.stringify({milliseconds: Date.now() - started, renderer: next.renderer, renderMs: next.renderMs})
		);

		if(next.renderer.visible === 0) expect(next.renderer.frames).toBe(initial.renderer.frames);
	}

	await press(page, 'pause');
	await expect.poll(async() => (await status(page)).paused).toBe(true);
	await load(page, fixture());
}

/** Wait for both generation and its final presentation frame, without assuming a GPU speed. */
async function settled(page)
{
	let previous = -1;

	await expect.poll(async() => {
		const now = await status(page);
		const unchanged = previous === now.renderer.frames;
		previous = now.renderer.frames;

		return !now.preparing && !now.picking && !now.renderer.pending && !now.renderer.pendingEdits
			&& !now.renderer.selectionPending && !now.renderer.transitions && unchanged;
	}, {timeout: slow(90_000), intervals: [400,800,1200]}).toBe(true);

	return status(page);
}

async function save(page)
{
	const downloading = page.waitForEvent('download');
	await press(page, 'save');
	const download = await downloading;
	expect(download.suggestedFilename()).toBe('landscape.json');

	return JSON.parse(await fs.readFile(await download.path(), 'utf8'));
}

async function stroke(page, tool, x = .5, y = .5)
{
	await (await field(page, `[data-tool-pick="${tool}"]`)).click();
	await expect.poll(async() => (await status(page)).settings.tool).toBe(tool);

	const before = (await status(page)).revision;
	await page.locator('.terrain-panel > summary').click();
	const box = await canvas(page).boundingBox();
	await page.mouse.click(box.x + box.width * x, box.y + box.height * y);
	await expect.poll(async() => (await status(page)).revision, {timeout: slow(90_000)}).toBeGreaterThan(before);
	await settled(page);
}

// Standing grass changes the color of the ground near the eye. Tests start with it off unless a test has chosen
// a level, so measurements of the ground keep their meaning.
test.beforeEach(async({page}) => {
	await page.addInitScript(() => {
		if(localStorage.getItem('terrain-sandbox.grass') === null) localStorage.setItem('terrain-sandbox.grass', '0');
	});
});

test('race a separate CPU car on a dry circuit, restart both cars and return to solo driving', async({page}) => {
	await page.emulateMedia({reducedMotion: 'no-preference'});
	await observeCheckpointDraws(page);
	await page.setViewportSize({width: 960, height: 540});
	await page.goto('/games/terrain-sandbox/');
	const view = canvas(page);
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});

	const doc = fixture();
	doc.landscape.recipe.worldSize = 512;
	doc.settings.waterLevel = -5;

	doc.circuit = {
		variant: 'dry'
		, route: {
			points: [[-60, 0], [-60, 55], [-45, 70], [45, 70], [60, 55], [60, -55], [45, -70], [-45, -70], [-60, -55]]
			, dryLevel: -5
			, floodedLevel: 10
		}
	};

	const gantry = {kind: 'road', y: 0, width: 13.324, height: 6.146};

	doc.course = {
		gates: [
			{...gantry, role: 'start', x: -60, z: 0, yaw: 0, laps: 2}
			, {...gantry, role: 'checkpoint', x: 60, z: 28.606601717798213, yaw: Math.PI, number: 1}
			, {...gantry, role: 'checkpoint', x: 60, z: -28.606601717798185, yaw: Math.PI, number: 2}
		]
	};

	await load(page, doc);
	const button = await field(page, '#terrain-section-circuit [data-action="cpu-race"]');
	await expect(button).toBeEnabled();
	const difficulty = page.locator('#terrain-section-circuit [data-value="cpuDifficulty"]');
	await expect(difficulty).toHaveValue('hard');
	await difficulty.selectOption('normal');
	await expect.poll(async() => (await status(page)).cpuDifficulty).toBe('normal');
	await button.click();
	await expect(button).toHaveText('End CPU race');
	await expect(difficulty).toBeDisabled();

	const grid = await status(page);
	expect(grid.mode).toBe('car');
	expect(grid.cpuDriver).toBeNull();
	expect(grid.cpuRace.difficulty).toBe('normal');
	expect(grid.cpuRace.countdown).toBeGreaterThan(0);
	expect(grid.checkpointAnnouncement).toMatch(/^READY [123]$/);
	expect(grid.car.z).toBeLessThan(-25);
	// Five small letters and one large digit in a single in-engine checkpoint draw.
	await expect.poll(() => page.evaluate(() => window.checkpointDraws.some(draw => draw[4] === 6))).toBe(true);

	const map = page.locator('.terrain-flight-map');

	const [mapBox, dialBox] = await Promise.all(
		[map.boundingBox(), page.locator('.terrain-speedometer').boundingBox()]
	);

	expect(mapBox.x + mapBox.width + 6).toBeLessThanOrEqual(dialBox.x);

	await map.evaluate(el => {
		const ctx = el.getContext('2d'), rect = ctx.rect.bind(ctx);

		ctx.rect = (x, y, w, h) => {
			if(w === h && (w === 7 || w === 10)) el.topDriver = w === 10 ? 'player' : 'rival';

			// The local car draws its square around the translated origin in its own paint color.
			if(w === h && x === -w/2 && y === -h/2)
			{
				const {e, f} = ctx.getTransform();
				const diameter = parseFloat(getComputedStyle(el).getPropertyValue('--flight-map-size'));
				el.carMarkerOffset = Math.hypot(e - el.width/2, f - el.height/2) / diameter;
			}

			return rect(x, y, w, h);
		};
	});

	const carOffset = () => map.evaluate(el => el.carMarkerOffset ?? Infinity);
	await expect.poll(carOffset).toBeLessThan(.02);
	await view.evaluate(el => el.terrainSandboxDebug.action('vehicle-wide-map'));
	await expect.poll(carOffset).toBeGreaterThan(.18);
	await view.evaluate(el => el.terrainSandboxDebug.action('vehicle-wide-map'));
	await expect.poll(carOffset).toBeLessThan(.02);

	// The three glyphs of GO! light up three times at release. Capture the actual draw opacity.
	await expect.poll(() => page.evaluate(() => {
		const levels = window.checkpointDraws.filter(draw => draw[4] === 3).map(draw => draw[2]);

		return levels.filter((value, i) => value === 1 && levels[i-1] !== 1).length;
	})).toBe(3);

	const startDraws = await page.evaluate(() => window.checkpointDraws);

	for(const glyphs of [6,3])
	{
		expect(startDraws.some(([,reveal,,,count]) => count === glyphs && reveal > 0 && reveal < 1)).toBe(true);
	}

	await expect.poll(async() => (await status(page)).cpuRace?.place).toBe(2);
	await expect.poll(() => map.evaluate(el => el.topDriver)).toBe('rival');
	expect((await status(page)).car.speed).toBe(0);

	await view.focus();
	await page.keyboard.down('w');

	try
	{
		await expect.poll(async() => (await status(page)).car.speed).toBeGreaterThan(2);
	}
	finally
	{
		await page.keyboard.up('w');
	}

	await page.emulateMedia({reducedMotion: 'reduce'});
	await page.evaluate(() => { window.checkpointDraws = []; });

	await page.keyboard.press('r');
	await expect.poll(async() => (await status(page)).cpuRace?.countdown ?? 0).toBeGreaterThan(0);
	expect((await status(page)).car.speed).toBe(0);

	await expect.poll(
		() => page.evaluate(() => window.checkpointDraws.filter(draw => draw[4] === 3).length)
	).toBeGreaterThan(0);

	await expect.poll(async() => (await status(page)).checkpointAnnouncement ?? '').not.toBe('GO!');

	expect(
		await page.evaluate(() => window.checkpointDraws.filter(draw => draw[4] === 3).every(draw => draw[2] === 1))
	).toBe(true);

	const end = await field(page, '#terrain-section-race [data-action="cpu-race"]');
	const otherDifficulty = page.locator('#terrain-section-race [data-value="cpuDifficulty"]');
	await expect(otherDifficulty).toHaveValue('normal');
	await expect(otherDifficulty).toBeDisabled();
	expect((await status(page)).cpuRace.difficulty).toBe('normal');
	await expect(end).toHaveText('End CPU race');

	await end.click();
	await expect(otherDifficulty).toBeEnabled();
	await expect.poll(async() => (await status(page)).cpuRace).toBeNull();
	expect((await status(page)).mode).toBe('car');
});

test('all six car models swap on the same parked car and the selection survives reload', async({page}) => {
	await page.setViewportSize({width: 960, height: 540});
	await boot(page);
	const doc = fixture();
	doc.settings.waterLevel = -5;
	await load(page, doc);
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');

	if(!(await status(page)).paused) await press(page, 'pause');

	await expect.poll(async() => (await status(page)).paused).toBe(true);
	const parked = (await status(page)).car;
	const selector = await field(page, '[data-car-model]');
	const choices = await selector.locator('option').evaluateAll(options => options.map(option => option.value));
	expect(choices).toEqual(['testarossa','jaguar-xj220','mclaren-f1','srt-viper','mustang-gt','supra-a80']);

	await canvas(page).evaluate(element => {
		const gl = element.getContext('webgl2');
		const draw = gl.drawElements.bind(gl);
		element.carDrawCounts = new Set();

		gl.drawElements = (...args) => {
			element.carDrawCounts.add(args[1]);

			return draw(...args);
		};
	});

	for(const model of [...choices.slice(1), choices[0], choices[1]])
	{
		const base = 'games/terrain-sandbox/assets/' + model + '/';
		const mesh = gunzipSync(await fs.readFile(base + 'mesh.bin.gz'));
		const lamps = JSON.parse(await fs.readFile(base + 'lamps.json', 'utf8'));
		const opaqueIndices = mesh.readUInt32LE(4) - (lamps.glassIndices ?? 0);
		await canvas(page).evaluate(element => element.carDrawCounts.clear());
		await selector.selectOption(model);
		await expect.poll(async() => (await status(page)).carModel).toBe(model);

		const drewBody = (el, count) => el.carDrawCounts.has(count);
		await expect.poll(() => canvas(page).evaluate(drewBody, opaqueIndices)).toBe(true);

		expect((await status(page)).car).toEqual(parked);
	}

	await page.reload();
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"carModel":"jaguar-xj220"/);
	expect(await (await field(page, '[data-car-model]')).inputValue()).toBe('jaguar-xj220');
});

test('standing grass textures the ground near the car, follows its setting and is remembered', async({page}) => {
	test.setTimeout(slow(360_000));
	// Wide enough that the HUD leaves open ground beside the car.
	await page.setViewportSize({width: 960, height: 540});
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	await page.locator('[name="preset"]').selectOption({label: 'Rolling Prairie'});
	await press(page, 'generate');
	await expect.poll(async() => (await status(page)).surfacePreset, {timeout: slow(90_000)}).toBe('rolling-prairie');

	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');
	// Compare the same patch of ground at the same instant while the car and atmosphere are paused.
	await press(page, 'pause');
	await expect.poll(async() => (await status(page)).paused).toBe(true);
	await page.locator('.terrain-panel > summary').click();
	await settled(page);
	expect((await status(page)).grass).toBe(0);

	/**
	 * Brightness of the open ground between the chart and the car, clear of the car's shadow and the status line: its
	 * mean, and its texture as the average step in brightness between neighboring pixels. Smooth ground has almost
	 * none, whatever its slow change from near to far.
	 */
	const ground = async() => {
		const image = PNG.sync.read(await canvas(page).screenshot());
		const left = Math.round(.25 * image.width), right = Math.round(.39 * image.width);
		const top = Math.round(.50 * image.height), bottom = Math.round(.72 * image.height);

		const light = (x, y) => {
			const i = 4 * (y * image.width + x);

			return .2126 * image.data[i] + .7152 * image.data[i + 1] + .0722 * image.data[i + 2];
		};

		let sum = 0, steps = 0, count = 0;

		for(let y = top; y < bottom; y++)
		for(let x = left; x < right; x++)
		{
			sum += light(x, y);
			steps += Math.abs(light(x + 1, y) - light(x, y));
			count++;
		}

		return {mean: sum / count, texture: steps / count};
	};

	const level = async grass => {
		await canvas(page).evaluate((element, value) => element.terrainSandboxDebug.values({grass: value}), grass);
		await expect.poll(async() => (await status(page)).grass).toBe(grass);
		await settled(page);

		return ground();
	};

	const bare = await ground();
	const grassy = await level(2);
	expect((await status(page)).renderer.grassMaskDraws).toBeGreaterThan(0);
	expect(await canvas(page).evaluate(element => element.getContext('webgl2').getError())).toBe(0);

	// Strands and the shade between them texture the ground, while the grass keeps the ground's overall light.
	expect(grassy.texture).toBeGreaterThan(Math.max(3, 3 * bare.texture));
	expect(grassy.mean).toBeGreaterThan(.7 * bare.mean);
	expect(grassy.mean).toBeLessThan(1.3 * bare.mean);
	await expect.poll(() => page.evaluate(() => localStorage.getItem('terrain-sandbox.grass'))).toBe('2');

	const cleared = await level(0);

	expect(cleared.texture).toBeLessThan(.5 * grassy.texture);
	await expect.poll(() => page.evaluate(() => localStorage.getItem('terrain-sandbox.grass'))).toBe('0');

	// The level is the player's: it survives a reload.
	await level(1);
	await expect.poll(() => page.evaluate(() => localStorage.getItem('terrain-sandbox.grass'))).toBe('1');
	await page.reload();
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	await expect.poll(async() => (await status(page)).grass, {timeout: slow(60_000)}).toBe(1);
});

test('the default landscape produces visible terrain while input remains responsive', async({page}, testInfo) => {
	test.setTimeout(slow(90_000));
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	const started = Date.now();
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});

	await canvas(page).focus();
	await page.keyboard.press('p');
	await expect.poll(async() => (await status(page)).paused).toBe(true);
	await expect.poll(async() => (await status(page)).generationBudgetMs).toBe(8);
	const altitude = (await status(page)).camera.position[1];
	await page.keyboard.down('e');
	await expect.poll(async() => (await status(page)).generationBudgetMs).toBe(2);
	expect((await status(page)).camera.position[1]).toBeGreaterThan(altitude);
	await page.keyboard.up('e');
	await expect.poll(async() => (await status(page)).generationBudgetMs).toBe(8);

	await expect.poll(async() => (await status(page)).renderer.visible, {timeout: slow(30_000)}).toBeGreaterThan(0);
	const now = await status(page);

	console.log(
		'Default terrain coverage'
		, JSON.stringify({milliseconds: Date.now() - started, renderer: now.renderer, renderMs: now.renderMs})
	);

	expect(now.recipe.worldSize).toBe(32768);
	expect(now.renderer.frames).toBeGreaterThan(1);
	expect(errors).toEqual([]);

	const screenshot = testInfo.outputPath('default-landscape.png');
	await page.screenshot({path: screenshot});
	await testInfo.attach('default-landscape', {path: screenshot, contentType: 'image/png'});
});

test('local terrain shadows follow the sun and reuse stationary probes', async({page}) => {
	test.setTimeout(slow(120000));
	await page.goto('/games/terrain-sandbox/');
	const view = canvas(page);
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60000)});
	await view.evaluate(el => el.terrainSandboxDebug.action('pause'));
	await expect.poll(async() => (await status(page)).paused).toBe(true);

	const generation = async() => (await status(page)).renderer.triangleShadowGeneration;
	await expect.poll(generation, {timeout: slow(60000)}).toBeGreaterThan(0);
	const first = await generation();

	const values = patch => view.evaluate((el, v) => el.terrainSandboxDebug.values(v), patch);
	await values({exposure: 1.25});
	await expect.poll(async() => (await status(page)).settings.exposure).toBe(1.25);
	expect(await generation()).toBe(first);

	await values({azimuth: 45,elevation: 18});
	await expect.poll(generation).toBeGreaterThan(first);
	const day = await generation();
	await values({elevation: -6});
	await expect.poll(async() => (await status(page)).settings.elevation).toBe(-6);
	expect(await generation()).toBe(day);

	await values({elevation: 18});
	await expect.poll(generation).toBeGreaterThan(day);
	expect(await view.evaluate(el => el.getContext('webgl2').getError())).toBe(0);
});

test('boarding the craft refines the ground near the camera during cold startup', async({page}) => {
	await page.setViewportSize({width: 672, height: 420});
	await page.goto('/games/terrain-sandbox/');
	await canvas(page).focus();
	await page.keyboard.press('b');
	await expect.poll(async() => (await status(page)).mode).toBe('craft');

	await expect.poll(
		async() => (await status(page)).renderer.cameraSpacing ?? Infinity
		, {timeout: slow(30_000)}
	).toBeLessThanOrEqual(32);
});

test('the jet ski speedometer passes 90 mph on open water', async({page}) => {
	await page.setViewportSize({width: 672,height: 420});
	await boot(page);
	const lake = fixture();
	lake.landscape.recipe.worldSize = 1024;
	lake.settings.waterLevel = 12;
	lake.camera = {position: [0,30,-300],yaw: Math.PI,pitch: -.3};
	await load(page, lake);

	await press(page, 'craft');
	const dial = page.locator('.terrain-speedometer');
	await expect(dial).toBeVisible();
	await expect(dial).toHaveAttribute('aria-label', 'Speedometer, 0 miles per hour');
	await canvas(page).focus();
	await page.keyboard.down('w');

	try
	{
		await expect.poll(
			async() => (await status(page)).craft.speed / .44704
			, {timeout: slow(90_000)}
		).toBeGreaterThanOrEqual(90);

		await page.keyboard.press('p');
		await expect.poll(async() => (await status(page)).paused).toBe(true);
		const mph = Math.round((await status(page)).craft.speed / .44704);
		await expect(dial).toHaveAttribute('aria-label', `Speedometer, ${mph} miles per hour`);
	}
	finally
	{
		await page.keyboard.up('w');
	}

	await press(page, 'fly');
	await expect(dial).toBeHidden();
});

test('fly the F5, pause in a bank, and return to free flight', async({page}) => {
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await boot(page);
	const airspace = fixture();
	airspace.landscape.recipe.worldSize = 8192;
	airspace.camera = {position: [0,150,0], yaw: 0, pitch: 0};
	await load(page, airspace);
	const view = canvas(page);
	const mesh = await fs.readFile(new URL('../../games/terrain-sandbox/assets/f5/mesh.bin.gz', import.meta.url));

	await view.evaluate((element, count) => {
		const gl = element.getContext('webgl2'), draw = gl.drawElements.bind(gl);
		element.jetDraws = 0;

		gl.drawElements = (...args) => {
			if(args[1] === count) element.jetDraws++;

			return draw(...args);
		};
	}, gunzipSync(mesh).readUInt32LE(4));

	await press(page, 'jet');
	await expect.poll(async() => (await status(page)).mode).toBe('jet');
	await expect.poll(() => view.evaluate(el => el.jetDraws)).toBeGreaterThan(0);
	await expect(control(page, 'jet')).toBeHidden();

	await view.focus();
	await page.keyboard.down('d');
	await page.keyboard.down('e');
	await page.keyboard.down('w');
	await expect.poll(async() => (await status(page)).jet.roll).toBeLessThan(-.4);

	await page.keyboard.press('p');
	await expect.poll(async() => (await status(page)).paused).toBe(true);
	const frozen = (await status(page)).jet;
	expect(frozen.x).toBeGreaterThan(0);
	expect(frozen.y).toBeGreaterThan(150);
	expect(frozen.speed).toBeGreaterThan(110);

	for(const key of ['w','e','d']) await page.keyboard.up(key);
	const before = await view.evaluate(el => el.jetDraws);
	await restoreContext(page);
	await expect.poll(() => view.evaluate(el => el.jetDraws)).toBeGreaterThan(before);
	expect((await status(page)).jet).toEqual(frozen);
	expect(await view.evaluate(el => el.getContext('webgl2').getError())).toBe(0);

	await view.focus();
	await page.keyboard.press('f');
	await expect.poll(async() => (await status(page)).mode).toBe('fly');
	await page.keyboard.press('j');
	await expect.poll(async() => (await status(page)).mode).toBe('jet');
	expect(errors).toEqual([]);
});

test('minimap centers contacts on its rim, turns north and keeps gates at their stations', async({page}) => {
	const path = new URL('../../games/terrain-sandbox/browser/flight-map.mjs', import.meta.url);
	const source = 'data:text/javascript;base64,' + (await fs.readFile(path)).toString('base64');
	await page.setContent('<div class="terrain-sandbox"><canvas></canvas></div>');

	const samples = await page.evaluate(async url => {
		const {activate} = await import(url);
		const module = {terrainUnits: {FOOT: .3048}};
		const gates = [
			{role: 'checkpoint', x: 32, z: -24, width: 18, yaw: Math.PI/2}
			, {role: 'start', x: -32, z: -24, width: 24, yaw: 0}
			, {role: 'checkpoint', x: 0, z: 800, width: 20, yaw: 0}
		];

		const state = {course: {gates}, journeySquare: 'A'};
		const close = activate({module, canvas: document.querySelector('canvas'), session: {terrainSandbox: {state}}});
		const ctx = document.querySelector('.terrain-flight-map').getContext('2d');
		const result = [];

		// Locate the white ink itself. Its baseline and the arrow's rotation are independent.

		function northCentered(x, y)
		{
			const left = Math.round(x) - 8, top = Math.round(y) - 8;
			const rgba = ctx.getImageData(left, top, 17, 17).data;
			let minX = 17, minY = 17, maxX = -1, maxY = -1;

			for(let i = 0; i < rgba.length; i += 4)
			{
				if(Math.min(rgba[i], rgba[i+1], rgba[i+2], rgba[i+3]) < 235) continue;

				const col = i/4 % 17, row = Math.floor(i/68);
				minX = Math.min(minX, col);
				maxX = Math.max(maxX, col);
				minY = Math.min(minY, row);
				maxY = Math.max(maxY, row);
			}

			return maxY-minY >= 8 && maxX-minX >= 5
				&& Math.abs(left+(minX+maxX+1)/2-x) <= 1 && Math.abs(top+(minY+maxY+1)/2-y) <= 1;
		}

		for(const circular of [true, false])
		{
			const map = {
				size: 200
				, span: 200
				, position: [0,0]
				, bearing: 0
				, circular
				, markers: []
				, nextCheckpoint: [32,-24]
			};

			map.markers = [{kind: 'drop', x: -32, z: 24, color: '#cc2020'}];
			const frame = {
				vehicle: 'car'
				, paint: '#101010'
				, map
				, range: {selected: 1}
				, targets: {1: [32,0,24]}
				, traffic: [['car',400,0,'#181818'],['car',-400,400,'#f01818']]
			};

			module.drawTerrainMap({...frame, map: {...map, size: 1}});
			module.drawTerrainMap(frame);
			const pad = (ctx.canvas.width-map.size)/2;
			const south = ctx.getImageData(pad+84, pad+180, 32, 24).data;

			// A clamped checkpoint would leave its ivory rectangle inside the bottom rim.
			const anchored = !south.some(
				(red, i) => i%4 === 0 && red === 245 && south[i+1] === 241 && south[i+2] === 223
			);

			const pixel = (x, y) => Array.from(ctx.getImageData(pad+x, pad+y, 1, 1).data).join(',');

			const rim = (x, y) => {
				const area = ctx.getImageData(pad+x-9, pad+y-9, 19, 19).data;
				let white = 0;

				for(let i = 0; i<area.length; i += 4)
					if(Math.min(area[i], area[i+1], area[i+2], area[i+3]) >= 235) white++;

				return white >= 4;
			};

			const outlines = [[100,100],[200,100],[132,124],[68,124]].map(([x,y]) => rim(x, y));
			const dropCenter = pixel(68, 124);
			const corner = circular ? 71 : 100;
			const local = [
				pixel(100, 100)
				, pixel(202, 100)
				, pixel(204, 100)
				, pixel(100-corner, 100+corner)
				, pixel(132, 82)
				, pixel(136, 76)
				, pixel(58, 74)
				, pixel(58, 77)
				, pixel(68, 81)
				, pixel(100, 202)
			];

			// A sector marker stays at its surveyed position with guidance off and on a full-course chart.
			Object.assign(map, {nextCheckpoint: [-32,-24], overview: true, span: 400, showRoute: false});
			module.drawTerrainMap(frame);
			const overview = [pixel(78, 87), pixel(78, 90), pixel(84, 92), pixel(116, 90)];
			delete map.nextCheckpoint;
			map.span = 200;
			map.journeyGates = [
				{role: 'mile', square: 0, station: .25, x: -60,z: 0,width: 16,yaw: 0}
				, {role: 'finish', square: 0,station: 'finish', x: -30,z: 0,width: 16,yaw: 0}
			];

			module.drawTerrainMap(frame);
			const before = pixel(40, 100);
			map.journeyPassed = {'A/0.25': true};
			module.drawTerrainMap(frame);
			const after = [pixel(40, 100),pixel(70, 104)];
			const headings = [];

			for(let i = 0; i < 8; i++)
			{
				map.bearing = i*Math.PI/4;
				const dx = -Math.sin(map.bearing), dy = -Math.cos(map.bearing);
				const radius = circular ? 100 : 100/Math.max(Math.abs(dx), Math.abs(dy));

				for(const westbound of [false,true])
				{
					module.drawTerrainMap({...frame, westbound});
					const reach = (radius+8)*(westbound ? -1 : 1);
					headings.push(northCentered(pad+100+dx*reach, pad+100+dy*reach));
				}
			}

			result.push({local, overview, before, after, anchored, outlines, dropCenter, headings});
		}

		close();

		return result;
	}, source
	);

	const yellow = '255,220,53,255', ivory = '245,241,223,255', black = '24,34,31,255', clear = '0,0,0,0';

	for(const {local,overview,before,after,anchored,outlines,dropCenter,headings} of samples)
	{
		expect(local).toEqual(['16,16,16,255'
			, '24,24,24,255'
			, '255,255,255,255'
			, '240,24,24,255'
			, yellow,clear,black,ivory,clear,clear
		]);

		expect(overview).toEqual([black,ivory,yellow,ivory]);
		expect([before,...after]).toEqual([yellow,ivory,yellow]);
		expect(anchored).toBe(true);
		expect(outlines).toEqual([true,true,true,true]);
		expect(dropCenter).toBe(clear);
		expect(headings).toEqual(Array(16).fill(true));
	}
});

test('overlapping minimap drivers show the leader on the road and at the rim', async({page}) => {
	const path = new URL('../../games/terrain-sandbox/browser/flight-map.mjs', import.meta.url);
	const source = 'data:text/javascript;base64,' + (await fs.readFile(path)).toString('base64');
	await page.setContent('<div class="terrain-sandbox"><canvas></canvas></div>');

	const colors = await page.evaluate(async url => {
		const module = {terrainUnits: {FOOT: .3048}};
		const close = (await import(url)).activate({module,canvas: document.querySelector('canvas'),session: {}});
		const ctx = document.querySelector('.terrain-flight-map').getContext('2d');
		const result = [];

		for(const x of [0,400])
		{
			const map = {
				size: 200
				, span: 200
				, position: [0,0]
				, bearing: 0
				, circular: true
				, vehiclePosition: [x,0]
				, markers: []
			};

			const traffic = [['car',x,0,'#00bb00'],['car',x,0,'#0000cc']];
			const frame = {vehicle: 'car',paint: '#aa0000',map,traffic};

			for(const order of [[2,1,0],[0,2,1],[0,1,2]])
			{
				map.driverOrder = order;
				module.drawTerrainMap(frame);
				const mid = ctx.canvas.width/2;
				result.push([...ctx.getImageData(mid+Math.min(x, 100), mid, 1, 1).data]);
			}
		}

		close();

		return result;
	}, source
	);

	expect(colors).toEqual(Array(2).fill([[170,0,0,255],[0,187,0,255],[0,0,204,255]]).flat());
});

test('the heading-up map and altitude radar agree in chase and cockpit views', async({page}) => {
	await page.setViewportSize({width: 960, height: 760});

	await page.addInitScript(() => {
		const proto = CanvasRenderingContext2D.prototype;
		const fillText = proto.fillText;
		const gl = WebGL2RenderingContext.prototype;
		const headings = new WeakSet(), charts = new WeakSet();
		const getUniformLocation = gl.getUniformLocation, uniform2f = gl.uniform2f, uniform4f = gl.uniform4f;

		gl.getUniformLocation = function(program, name) {
			const location = getUniformLocation.call(this, program, name);

			if(location && name === 'uHeading') headings.add(location);

			if(location && name === 'uChart') charts.add(location);

			return location;
		};

		gl.uniform2f = function(location, cosine, sine) {
			if(headings.has(location)) window.terrainChartHeading = [cosine, sine];

			return uniform2f.call(this, location, cosine, sine);
		};

		gl.uniform4f = function(location, x, z, span, side) {
			if(charts.has(location)) window.terrainChart = [x,z,span,side];

			return uniform4f.call(this, location, x, z, span, side);
		};

		proto.fillText = function(label, x, y, ...rest) {
			if(this.canvas.matches('.terrain-instruments') && ['SPD','ALT'].includes(label))
			{
				const position = this.getTransform().transformPoint({x,y});
				(window.tapeLabels ??= {})[label] = [position.x/this.canvas.width, this.fillStyle];
			}

			return fillText.call(this, label, x, y, ...rest);
		};
	});

	await boot(page);
	const airspace = fixture();
	airspace.landscape.recipe.worldSize = 8192;
	airspace.settings.waterLevel = -1;
	airspace.camera = {position: [0,200,0], yaw: Math.PI/2, pitch: 0};
	// Facing east, the level northern balloon is left, the high eastern one ahead, and the low southern one right.
	airspace.balloons = [[0,-650,200],[800,0,400],[0,650,80]];
	await load(page, airspace);
	await canvas(page).focus();
	await page.keyboard.press('j');
	await expect.poll(async() => (await status(page)).mode).toBe('jet');
	await page.keyboard.press('p');
	await expect.poll(async() => (await status(page)).paused).toBe(true);

	const map = page.locator('.terrain-flight-map'), radar = page.locator('.terrain-instruments');

	// Group the actual blip pixels from left to right and compare the top and bottom rows of each glyph.

	const blips = el => {
		const isMap = el.matches('.terrain-flight-map'), w = el.width, h = el.height;
		const pixels = el.getContext('2d').getImageData(0, 0, w, h).data;
		const groups = [];
		let last = -2;

		for(let x = isMap ? 0 : Math.floor(.82*w); x<w; x++)
		for(let y = isMap ? 0 : Math.floor(.77*h); y<h; y++)
		{
			const i = (w*y+x)*4;
			const amber = pixels[i+1] === (isMap ? 220 : 202) && pixels[i+2] === (isMap ? 105 : 81);
			const red = pixels[i+1] === (isMap ? 99 : 81) && pixels[i+2] === (isMap ? 87 : 72);

			if(pixels[i] !== 255 || pixels[i+3] < 250 || !(amber || red)) continue;

			if(x > last+1) groups.push(new Map());

			const rows = groups.at(-1);
			rows.set(y, (rows.get(y) ?? 0)+1);
			last = x;
		}

		return groups.map(rows => {
			const top = Math.min(...rows.keys()), bottom = Math.max(...rows.keys());

			return {y: (top+bottom)/2, tip: Math.sign(rows.get(bottom)-rows.get(top))};
		});
	};

	for(const view of ['chase','cockpit'])
	{
		if(view === 'cockpit') await page.keyboard.press('v');

		await expect.poll(async() => (await status(page)).jetView).toBe(view);
		await expect(radar).toBeVisible();
		await expect(map).toBeVisible();
		await expect.poll(() => page.evaluate(() => window.terrainChartHeading?.[1])).toBeCloseTo(1);
		const chart = await map.evaluate(blips);
		expect(chart).toHaveLength(3);
		expect(chart[1].y).toBeLessThan(Math.min(chart[0].y, chart[2].y)-10);

		const contacts = await radar.evaluate(blips);
		expect(contacts.map(b => b.tip)).toEqual([0,1,-1]);
		expect(contacts[1].y).toBeLessThan(Math.min(contacts[0].y, contacts[2].y)-10);
	}

	const {SPD,ALT} = await page.evaluate(() => window.tapeLabels);
	const before = await radar.evaluate(el => el.width);
	expect(ALT[0]-.5).toBeCloseTo(.5-SPD[0], 3);
	await page.setViewportSize({width: 1440, height: 760});
	await expect.poll(() => radar.evaluate(el => el.width)).toBeGreaterThan(before+300);
	const after = await radar.evaluate(el => el.width);
	const wider = await page.evaluate(() => window.tapeLabels);
	expect((.5-wider.SPD[0])*after).toBeCloseTo((.5-SPD[0])*before, 1);
	expect((wider.ALT[0]-.5)*after).toBeCloseTo((ALT[0]-.5)*before, 1);
	expect([SPD[1],ALT[1]]).toEqual(['#59ff86','#59ff86']);

	const chart = () => page.evaluate(() => window.terrainChart);
	const local = await chart();
	await page.keyboard.press('n');
	await expect.poll(async() => (await chart())[2]).toBeGreaterThan(local[2]);
	const wide = await chart();
	expect(wide.slice(0, 2)).toEqual(local.slice(0, 2));
	expect(wide[2]).toBeLessThanOrEqual(8192/Math.SQRT2 + .001);
	await page.keyboard.press('n');
	await expect.poll(chart).toEqual(local);
});

test('cockpit cues show the nearest balloon and the diamond meets the selected balloon at lock', async({page}) => {
	const sources = await Promise.all(['game','cockpit'].map(async name => {
		const path = new URL(`../../games/terrain-sandbox/browser/${name}.mjs`, import.meta.url);

		return 'data:text/javascript;base64,' + (await fs.readFile(path)).toString('base64');
	}));

	await page.setContent('<div><canvas></canvas></div>');

	const states = await page.evaluate(async ([game, cockpit]) => {
		const {terrainUnits} = await import(game);
		const {activate} = await import(cockpit);
		const module = {
			terrainUnits

			, drawTerrainMap() {}

			, drawTerrainSpeedometer() {}
		};

		activate({module, canvas: document.querySelector('canvas')});
		const ctx = document.querySelector('.terrain-instruments').getContext('2d');
		let rangeText;
		const fillText = ctx.fillText.bind(ctx);

		ctx.fillText = (text, ...args) => {
			if(String(text).endsWith(' yd')) rangeText = text;

			fillText(text, ...args);
		};

		const frame = {
			width: 800
			, height: 720
			, cockpit: true

			, ring: .285
			, contactRange: 4000
			, fov: Math.PI/2
			, eye: [0,0,0]
			, basis: [[0,0,-1],[1,0,0],[0,1,0]]

			, jet: {x: 0, y: 0, z: 0, yaw: Math.PI, pitch: 0, vx: -20, vy: 15, vz: -120, speed: 120}
			, thrust: 75
			, targets: {1: [250,125,-1000], 2: [400,400,-400]}
			, range: {selected: 1, visible: true, locked: false, elapsed: 5, ground: 0, ready: 2}
		};

		// The winged marker is at (-60,-45). Check ink at diamond tips, clear of the target box and pitch ladder.

		function ink(x, y, red = false)
		{
			const pixels = ctx.getImageData(399+x, 359+y, 3, 3).data;

			for(let i = 0; i<pixels.length; i += 4)
				if(pixels[i+3] > 120 && (red
					? pixels[i] > 200 && pixels[i+1] < 100
					: pixels[i+1] > 200
					&& pixels[i] < 140
				))
					return true;

			return false;
		}

		function sample(elapsed, progress)
		{
			frame.range.elapsed = elapsed;
			frame.range.lockProgress = progress;
			frame.range.locked = progress === 1;
			module.terrainVehicleFrame(JSON.stringify(frame));

			return [ink(-60, -50), ink(15, -52), ink(6, -52), ink(72, -54, true), ink(72, -58, true)];
		}

		sample(5, 0);
		const farRange = rangeText;
		const waiting = sample(9, 0), nearestRight = ink(150, -150), underRim = ink(142, -142);
		// Move the nearest balloon across the rim with a farther contact still outside on the opposite side.
		frame.targets[3] = [-700,-700,-600];
		frame.targets[2] = [161,161,-400];
		sample(9.04, 0);
		const inside = ink(150, -150) || ink(-150, 150);
		frame.targets[2] = [162,162,-400];
		sample(9.08, 0);
		const outsideAgain = ink(150, -150);

		frame.targets[2] = [-10,-10,400];
		const moving = sample(9.15, .5), nearestBehind = ink(-150, 150);
		const paused = sample(9.15, .5);
		frame.targets[1][0] = 200;
		const follows = sample(9.16, .5);
		const contact = sample(9.3, 1), pausedContact = sample(9.3, 1), locked = sample(9.33, 1);
		const interrupted = sample(10, 0);

		frame.range.visible = false;
		const hidden = sample(10.2, 0);
		frame.targets = {2: [5000,5000,0]};
		sample(10.3, 0);
		const distant = ink(150, -150) || ink(-150, 150);

		frame.range.visible = true;
		frame.range.selected = 2;
		const cycle = sample(10.4, 0);
		frame.targets[2] = [0,0,-91.44];
		sample(10.45, 0);
		const nearRange = rangeText;

		frame.cockpit = false;
		const chase = sample(10.5, .5);

		return {
			farRange
			, nearRange

			, waiting
			, moving
			, paused
			, follows
			, contact
			, pausedContact
			, locked

			, interrupted
			, hidden
			, cycle
			, chase

			, nearestRight
			, underRim
			, inside
			, outsideAgain
			, nearestBehind
			, distant
		};
	}, sources
	);

	expect(states.farRange).toBe(Math.round(Math.hypot(250, 125, 1000)/.9144) + ' yd');
	expect(states.nearRange).toBe('100 yd');
	const origin = [true,false,false,false,false];

	for(const state of ['waiting','interrupted','hidden','cycle']) expect(states[state]).toEqual(origin);
	expect(states.moving).toEqual([true,true,false,false,false]);
	expect(states.paused).toEqual(states.moving);
	expect(states.follows).toEqual([true,false,true,false,false]);
	expect(states.contact).toEqual([true,false,false,true,true]);
	expect(states.pausedContact).toEqual(states.contact);
	expect(states.locked).toEqual([true,false,false,false,true]);
	expect(states.chase).toEqual([false,false,false,false,false]);

	expect(states.nearestRight).toBe(true);
	expect(states.underRim).toBe(false);
	expect(states.inside).toBe(false);
	expect(states.outsideAgain).toBe(true);
	expect(states.nearestBehind).toBe(true);
	expect(states.distant).toBe(false);
});

test('the cockpit flight-path diamond projects ground track through the banked pilot view', async({page}) => {
	await page.addInitScript(() => {
		const axes = [0,0,0,0];
		const buttons = Array.from({length: 17}, () => ({value: 0, pressed: false, touched: false}));

		const pad = {
			id: 'Flight-path test'
			, index: 0
			, mapping: 'standard'
			, timestamp: 1
			, connected: true
			, axes
			, buttons
		};

		Object.defineProperty(navigator, 'getGamepads', {value: () => [pad]});

		window.flightStick = (x, y) => {
			axes[0] = x;
			axes[1] = y;
			pad.timestamp++;
		};

		const lineTo = CanvasRenderingContext2D.prototype.lineTo;

		CanvasRenderingContext2D.prototype.lineTo = function(x, y) {
			if(this.canvas.className === 'terrain-instruments' && x === 0 && y === -5)
			{
				const t = this.getTransform();
				window.pathOffset = [t.e-this.canvas.width/2, t.f-this.canvas.height/2];
			}

			return lineTo.call(this, x, y);
		};
	});

	await boot(page);
	const airspace = fixture();
	airspace.landscape.recipe.worldSize = 8192;
	airspace.camera = {position: [0,1500,0], yaw: 0, pitch: 0};
	await load(page, airspace);

	await press(page, 'jet');
	await expect.poll(async() => (await status(page)).mode).toBe('jet');
	await canvas(page).focus();
	await page.keyboard.press('v');
	await expect.poll(async() => (await status(page)).jetView).toBe('cockpit');
	await expect.poll(() => page.evaluate(() => Math.hypot(...(window.pathOffset ?? [Infinity])))).toBeLessThan(.01);

	await page.evaluate(() => window.flightStick(.5, .35));
	await expect.poll(async() => (await status(page)).jet.pitch).toBeGreaterThan(.14);
	await page.keyboard.press('p');
	await expect.poll(async() => (await status(page)).paused).toBe(true);
	const {jet,viewport,camera} = await status(page);
	expect(jet.vy).toBeGreaterThan(0);

	const focal = viewport[1]/(2*Math.tan(camera.fov/2));
	const along = jet.vx*Math.sin(jet.yaw) + jet.vz*Math.cos(jet.yaw);
	const left = jet.vx*Math.cos(jet.yaw) - jet.vz*Math.sin(jet.yaw);
	const up = jet.vy*Math.cos(jet.pitch) - along*Math.sin(jet.pitch);
	const depth = along*Math.cos(jet.pitch) + jet.vy*Math.sin(jet.pitch);
	const [x,y] = await page.evaluate(() => window.pathOffset);
	expect(Math.hypot(x, y)).toBeGreaterThan(12);
	expect(x).toBeCloseTo(focal*(-left*Math.cos(jet.roll) + up*Math.sin(jet.roll))/depth, 3);
	expect(y).toBeCloseTo(-focal*(left*Math.sin(jet.roll) + up*Math.cos(jet.roll))/depth, 3);

	await page.evaluate(() => window.flightStick(0, 0));
	await page.keyboard.press('p');
	await expect.poll(() => page.evaluate(() => Math.hypot(...window.pathOffset))).toBeLessThan(1);
});

test('both F5 exhausts brighten as the engine spools through cruise and afterburner', async({page}) => {
	await boot(page);
	const airspace = fixture();
	airspace.landscape.recipe.worldSize = 8192;
	airspace.camera = {position: [0,500,0], yaw: 0, pitch: 0};
	await load(page, airspace);

	const indexCount = gunzipSync(
		await fs.readFile(new URL('../../games/terrain-sandbox/assets/f5/mesh.bin.gz', import.meta.url))
	).readUInt32LE(4);

	const view = canvas(page);

	await view.evaluate((el, count) => {
		const gl = el.getContext('webgl2'), draw = gl.drawElements.bind(gl);
		el.exhausts = {};

		gl.drawElements = (...args) => {
			draw(...args);

			if(args[1] !== count) return;

			const pg = gl.getParameter(gl.CURRENT_PROGRAM);

			const uniform = key => gl.getUniform(pg, gl.getUniformLocation(pg, key));
			const level = uniform('uEngineThrust');
			const state = level < .32 ? 'idle' : Math.abs(level-.75) < .005 ? 'cruise' : level > 1.38 ? 'full' : '';

			if(!state || el.exhausts[state]) return;

			const origin = uniform('uOrigin'), basis = uniform('uRotation'), projection = uniform('uViewProjection');

			el.exhausts[state] = [-.296,.290].map(x => {
				const local = [x,-.233,-6.13];
				const point = [0,1,2].map(i => origin[i]+local.reduce((v, n, j) => v+n*basis[3*j+i], 0));
				point.push(1);
				const clip = [0,1,2,3].map(i => point.reduce((v, n, j) => v+n*projection[4*j+i], 0));
				const px = Math.floor((1+clip[0]/clip[3])*gl.drawingBufferWidth/2);
				const py = Math.floor((1+clip[1]/clip[3])*gl.drawingBufferHeight/2);
				const pixels = new Uint8Array(36);
				gl.readPixels(px-1, py-1, 3, 3, gl.RGBA, gl.UNSIGNED_BYTE, pixels);

				return pixels.reduce((sum, v, i) => sum+(i%4 < 2 ? v : 0), 0)/9;
			});
		};
	}, indexCount
	);

	await view.focus();
	await page.keyboard.press('j');

	const light = state => view.evaluate((el, name) => el.exhausts[name], state);
	await expect.poll(() => light('cruise')).toBeTruthy();
	await page.keyboard.down('w');
	await expect.poll(() => light('full')).toBeTruthy();
	await page.keyboard.up('w');
	await page.keyboard.down('s');
	await expect.poll(() => light('idle')).toBeTruthy();
	await page.keyboard.up('s');
	const [idle,cruise,full] = await Promise.all(['idle','cruise','full'].map(light));

	for(let nozzle = 0; nozzle<2; nozzle++)
	{
		expect(cruise[nozzle]).toBeGreaterThan(idle[nozzle]+10);
		expect(full[nozzle]).toBeGreaterThan(cruise[nozzle]+25);
	}
});

test('F5 underwing models leave and refill on their own wings', async({page}) => {
	await boot(page);
	const airspace = fixture();
	airspace.landscape.recipe.worldSize = 8192;
	airspace.camera = {position: [0,1500,0], yaw: 0, pitch: 0};
	await load(page, airspace);

	const counts = await Promise.all(
		['f5','projectile'].map(
			async name => gunzipSync(
				await fs.readFile(new URL(`../../games/terrain-sandbox/assets/${name}/mesh.bin.gz`, import.meta.url))
			).readUInt32LE(4)
		)
	);

	const view = canvas(page);

	await view.evaluate((el, [jetCount,projectileCount]) => {
		const gl = el.getContext('webgl2'), draw = gl.drawElements.bind(gl);
		let body;
		el.mounted = [];

		gl.drawElements = (...args) => {
			if(args[1] === jetCount || args[1] === projectileCount)
			{
				const p = gl.getParameter(gl.CURRENT_PROGRAM);
				const origin = gl.getUniform(p, gl.getUniformLocation(p, 'uOrigin'));

				if(args[1] === jetCount)
				{
					body = origin;
					el.mounted = [];
				}
				else if(body && Math.abs(origin[2]-body[2]) < 1 && origin[1] < body[1])
					el.mounted.push(origin[0] < body[0] ? 'left' : 'right');
			}

			return draw(...args);
		};
	}, counts
	);

	const wings = () => view.evaluate(el => el.mounted);
	await press(page, 'jet');
	await expect.poll(wings).toEqual(['left','right']);

	await view.focus();
	await page.keyboard.press('Space');
	await expect.poll(wings).toEqual(['right']);
	const firstLaunch = (await status(page)).balloons.elapsed;
	await expect.poll(async() => (await status(page)).balloons.elapsed-firstLaunch).toBeGreaterThan(.8);

	await page.keyboard.press('Space');
	await expect.poll(wings).toEqual([]);
	await expect.poll(wings, {intervals: [75]}).toEqual(['left']);
	await expect.poll(wings).toEqual(['left','right']);
});

test('F5 cockpit, charge and Vulcan controls work in balloon practice', async({page}) => {
	test.setTimeout(slow(180_000));
	await page.setViewportSize({width: 720, height: 480});
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));

	await page.addInitScript(() => {
		const buttons = Array.from({length: 17}, () => ({value: 0, pressed: false}));

		const pad = {
			id: 'F5 test controller'
			, index: 0
			, timestamp: 1
			, mapping: 'standard'
			, connected: true
			, axes: [0,0,0,0]
			, buttons
		};

		Object.defineProperty(navigator, 'getGamepads', {value: () => [pad]});

		window.testF5Button = (n, on) => {
			pad.timestamp++;
			buttons[n] = {value: Number(on), pressed: on, touched: on};
		};
	});

	await boot(page);
	const airspace = fixture();
	airspace.landscape.recipe.worldSize = 8192;
	airspace.camera = {position: [0,150,0], yaw: 0, pitch: 0};
	airspace.balloons = [[0,-1350,150],[0,-1750,150]];
	await load(page, airspace);
	await press(page, 'jet');
	await press(page, 'balloon-practice');

	const setButton = (n, on) => page.evaluate(([n,on]) => window.testF5Button(n, on), [n,on]);
	await setButton(11, true);
	await expect.poll(async() => (await status(page)).jetView).toBe('cockpit');
	await setButton(11, false);
	await expect(page.locator('.terrain-instruments')).toBeVisible();
	await expect(page.locator('.terrain-panel')).not.toHaveAttribute('open', '');
	const map = page.locator('.terrain-flight-map');

	await expect.poll(() => map.evaluate(el => {
		const pixels = el.getContext('2d').getImageData(0, 0, el.width, el.height).data;

		for(let i = 0; i < pixels.length; i += 4)
		{
			const x = (i/4)%el.width;

			if(Math.abs(x-el.width/2) > .12*el.width
				&& pixels[i] === 255 && pixels[i+1] === 99 && pixels[i+2] === 87
			) return true;
		}

		return false;
	})).toBe(true);

	expect((await status(page)).balloons.locked).toBe(false);
	// Cycle from the distant practice blip to the first of two authored balloons on this flight path.
	await canvas(page).focus();
	await page.keyboard.press('t');
	await expect.poll(async() => (await status(page)).balloons.locked).toBe(true);

	// The authored balloon is straight ahead. Read the rendered impact at the center of the 3D canvas,
	// before the cockpit overlay, and compare the same pixels immediately before the effect draw.
	await canvas(page).evaluate(el => {
		const gl = el.getContext('webgl2'), draw = gl.drawArraysInstanced.bind(gl);
		const before = new Uint8Array(48*48*4), after = new Uint8Array(before.length);

		const read = pixels => gl.readPixels(
			Math.floor(gl.drawingBufferWidth/2)-24
			, Math.floor(gl.drawingBufferHeight/2)-24
			, 48
			, 48
			, gl.RGBA
			, gl.UNSIGNED_BYTE
			, pixels
		);

		gl.drawArraysInstanced = (...args) => {
			if(el.sawBurst || args[0] !== gl.TRIANGLE_STRIP || args[2] !== 4
				|| !gl.getUniformLocation(gl.getParameter(gl.CURRENT_PROGRAM), 'uStreaks')
			)
				return draw(...args);

			read(before);
			draw(...args);
			read(after);

			for(let i = 0; i < after.length; i += 4)
			{
				// The flash also lights the scene before the fireball draws. Red can already be near saturation.
				const warmth = after[i] - after[i+2], previous = before[i] - before[i+2];

				if(after[i] > 190 && warmth > 70 && warmth > previous + 35)
				{
					el.sawBurst = true;
					break;
				}
			}
		};
	});

	await setButton(0, true);
	await expect.poll(async() => (await status(page)).balloons.hits, {timeout: slow(60_000)}).toBe(1);
	await setButton(0, false);
	await expect.poll(() => canvas(page).evaluate(el => el.sawBurst)).toBe(true);
	await expect.poll(async() => (await status(page)).balloons.locked).toBe(true);

	await setButton(2, true);
	await expect.poll(async() => (await status(page)).balloons.hits, {timeout: slow(60_000)}).toBe(2);
	await setButton(2, false);
	expect((await status(page)).headlights).toBe('auto');

	await canvas(page).focus();
	await page.keyboard.press('p');
	await expect.poll(async() => (await status(page)).paused).toBe(true);
	const before = (await status(page)).balloons;
	await restoreContext(page);
	expect((await status(page)).balloons).toEqual(before);
	expect(await canvas(page).evaluate(el => el.getContext('webgl2').getError())).toBe(0);
	await expect(map).toBeVisible();

	await setButton(10, true);
	await expect.poll(async() => (await status(page)).jetWideMap).toBe(true);
	await expect(map).toBeVisible();
	await setButton(10, false);
	await page.keyboard.press('m');
	await expect(map).toBeHidden();
	await page.keyboard.press('m');
	await expect(map).toBeVisible();

	await setButton(13, true);
	await expect.poll(async() => (await status(page)).jetWideMap).toBe(true);
	await setButton(13, false);

	const color = async() => {
		const image = PNG.sync.read(await map.screenshot());
		const offset = 4 * (24 * image.width + 23);

		return Array.from(image.data.subarray(offset, offset + 4));
	};

	await canvas(page).evaluate(el => el.terrainSandboxDebug.values({waterColor: '#247dd1', waterLevel: 25}));
	await expect.poll(async() => { const [r,g,b] = await color(); return b > g && g > r+40; }).toBe(true);
	await canvas(page).evaluate(el => el.terrainSandboxDebug.values({waterLevel: -1, sandColor: '#d38129'}));
	await expect.poll(async() => { const [r,g,b] = await color(); return r > g+40 && g > b+40; }).toBe(true);

	await setButton(3, true);
	await setButton(1, true);
	await expect.poll(async() => (await status(page)).jetView).toBe('chase');
	await setButton(1, false);
	await setButton(3, false);
	await expect(page.locator('.terrain-panel')).toHaveAttribute('open', '');

	await setButton(8, true);
	await setButton(13, true);
	await expect.poll(async() => (await status(page)).mode).toBe('fly');
	await setButton(13, false);
	await setButton(8, false);
	await expect(page.locator('.terrain-instruments')).toBeHidden();
	await expect(map).toBeHidden();
	expect((await status(page)).jetControls).toBe('novice');
	expect(errors).toEqual([]);
});

async function installCarPad(page)
{
	await page.addInitScript(() => {
		const buttons = Array.from({length: 17}, () => ({value: 0, pressed: false}));

		const pad = {
			id: 'Car test controller'
			, index: 0
			, timestamp: 1
			, mapping: 'standard'
			, connected: true
			, axes: [0,0,0,0]
			, buttons
		};

		Object.defineProperty(navigator, 'getGamepads', {value: () => [pad]});

		window.testCarButton = (n, pressed) => {
			buttons[n] = {value: Number(pressed), pressed};
			pad.timestamp++;
		};
	});
}

test('controller Start opens the title prompt once and A selects the first menu item', async({page}) => {
	await installCarPad(page);
	await page.goto('/games/terrain-sandbox/?menu');
	const row = page.locator('[data-menu-live]');
	await expect(row).toContainText('Press any key', {timeout: slow(60_000)});
	await page.evaluate(() => window.testCarButton(9, true));
	await expect(row).toHaveText('Main Menu: Single Player');

	await page.evaluate(async() => {
		for(let frame = 0; frame < 30; frame++) await new Promise(requestAnimationFrame);
		window.testCarButton(9, false);
	});

	await expect(row).toHaveText('Main Menu: Single Player');
	await page.evaluate(() => window.testCarButton(0, true));
	await expect(row).toHaveText('Single Player: Circuit');
	await page.evaluate(() => window.testCarButton(0, false));
});

test('B backs up one setup row and exits Circuit or Journey only from Car', async({page}) => {
	await page.setViewportSize({width: 640, height: 480});
	await installCarPad(page);
	await page.goto('/games/terrain-sandbox/?menu');
	const row = page.locator('[data-menu-live]');
	await expect(row).toContainText('Press any key', {timeout: slow(60_000)});

	const pressPad = async(button, expected) => {
		await page.evaluate(i => window.testCarButton(i, true), button);
		await expect(row).toHaveText(expected);

		await page.evaluate(async i => {
			window.testCarButton(i, false);
			await new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done)));
		}, button
		);
	};

	await pressPad(9, 'Main Menu: Single Player');
	await pressPad(0, 'Single Player: Circuit');

	for(const event of ['Circuit', 'Journey'])
	{
		if(event === 'Journey') await pressPad(13, 'Single Player: Journey');

		await pressPad(0, /^Car:/);
		const car = await row.textContent();
		await pressPad(0, event === 'Circuit' ? /^Track:/ : /^Route:/);
		const previous = await row.textContent();
		await page.evaluate(() => window.testCarButton(15, true));
		await expect(row).not.toHaveText(previous);
		await page.evaluate(() => window.testCarButton(15, false));
		const choices = [car, await row.textContent()];

		if(event === 'Circuit')
		{
			await pressPad(0, /^Laps:/);
			choices.push(await row.textContent());
			await pressPad(0, /rival/i);
			choices.push(await row.textContent());
		}

		await pressPad(0, event === 'Circuit' ? 'Start race' : 'Start journey');

		for(const choice of choices.reverse()) await pressPad(1, choice);
		await pressPad(1, 'Single Player: ' + event);
	}
});

test('Back and the shoulders step the soundtrack without using nitrous or changing handling', async({page}) => {
	await page.setViewportSize({width: 600,height: 400});
	await page.addInitScript(() => localStorage.setItem('terrain-sandbox.music.off', '1'));
	await installCarPad(page);
	await boot(page);

	const doc = fixture();
	doc.settings.waterLevel = -5;
	await load(page, doc);
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');
	await canvas(page).focus();
	const title = page.locator('[data-music-credit] strong');

	const buttons = (...changes) => page.evaluate(changes => {
		for(const [index, pressed] of changes) window.testCarButton(index, pressed);
	}, changes
	);

	// Wait for multiple input polls even on a slow renderer.

	const drive = async() => {
		const {time} = await status(page);
		await expect.poll(async() => (await status(page)).time).toBeGreaterThan(time + .25);
	};

	await buttons([8,true], [5,true]);
	await expect(title).toHaveText('Slaughterhouse');
	await drive();
	await expect(title).toHaveText('Slaughterhouse');
	await buttons([5,false]);
	await drive();

	await buttons([5,true]);
	await expect(title).toHaveText('Shiawase VIP (Vorlex Remix)');
	await buttons([5,false], [4,true]);
	await expect(title).toHaveText('Slaughterhouse');

	await buttons([8,false]);
	await drive();
	expect((await status(page)).jetControls).toBe('novice');
	expect((await status(page)).car.nitrous).toBe(1);
	await expect(page.locator('[data-music-pause]')).toHaveAttribute('aria-pressed', 'true');

	await buttons([4,false]);
	await drive();
	await buttons([4,true]);
	await expect.poll(async() => (await status(page)).car.nitrous).toBeLessThan(1);
	await buttons([4,false], [8,true]);
	await drive();
	await buttons([8,false]);
	await expect.poll(async() => (await status(page)).jetControls).toBe('expert');
});

test('right-stick recovery on a landscape journey returns the car to the highway', async({page}) => {
	await page.setViewportSize({width: 600,height: 400});
	await installCarPad(page);
	await boot(page);

	const road = {type: 'road',points: [[0,0,-120],[0,0,120]],width: 10,shoulder: 2,material: 'road'};
	const doc = fixture({history: [[road]],revision: 1});
	const recipe = doc.landscape.recipe;
	recipe.waterLevel = doc.settings.waterLevel = -5;
	recipe.join = {version: 2,span: 32768,destinations: [{...recipe}]};
	doc.camera = {position: [24,15,0],yaw: Math.PI,pitch: -.35};

	await load(page, doc);
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');
	const before = await status(page);
	expect(before.race.state).toBe('idle');
	expect(Math.abs(before.car.x)).toBeGreaterThan(5);

	await canvas(page).focus();
	await page.evaluate(() => window.testCarButton(11, true));
	await expect.poll(async() => (await status(page)).car.recoveries).toBe(1);
	await page.evaluate(() => window.testCarButton(11, false));

	const after = await status(page);
	expect(after.car.x).toBeCloseTo(0, 3);
	expect(after.car.yaw).toBeCloseTo(0, 3);
	expect(after.race.state).toBe('idle');
	expect(after.hint).toContain('⓫ Return to road');
});

test('right-stick recovery keeps rendering with the chase camera beyond the journey edge', async({page}) => {
	await page.setViewportSize({width: 480,height: 300});
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await installCarPad(page);
	await boot(page);

	const doc = fixture();
	const recipe = doc.landscape.recipe;
	recipe.waterLevel = doc.settings.waterLevel = -30;
	doc.settings.grass = 1;
	recipe.join = {version: 2,span: 16384,destinations: [{...recipe}]};
	await load(page, doc);
	const edge = (await status(page)).recipe.worldSize / 2;

	doc.landscape.history = [[{
		type: 'road'
		, points: [[edge,0,0],[edge
		-110
		, 0,0
		]]
		, width: 12
		, shoulder: 2
		, material: 'road'
	}]];

	doc.landscape.cursor = doc.landscape.revision = 1;
	doc.camera = {position: [edge-4,12,24],yaw: Math.PI,pitch: -.35};
	await load(page, doc);
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');

	await canvas(page).focus();
	await page.evaluate(() => window.testCarButton(11, true));
	await expect.poll(async() => (await status(page)).car.recoveries).toBe(1);
	await page.evaluate(() => window.testCarButton(11, false));

	const recovered = await status(page);
	expect(recovered.camera.position[0]).toBeGreaterThan(edge);
	expect(recovered.car.x).toBeLessThan(edge);
	await expect.poll(async() => (await status(page)).renderer.frames).toBeGreaterThan(recovered.renderer.frames);
	await expect.poll(async() => (await status(page)).car.roadHold).toBe(0);
	expect(errors).toEqual([]);
});

test('tight road bends and checkpoint banners return the headlight beam at night', async({page}, testInfo) => {
	test.setTimeout(slow(180_000));
	await page.setViewportSize({width: 720,height: 420});
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await boot(page);

	const arc = Array.from({length: 7}, (_, i) => {
		const angle = i*Math.PI/12;

		return [60*(Math.cos(angle)-1),0,60*Math.sin(angle)];
	});

	const road = {
		type: 'road'
		, points: [[0,0,-110],[0,0,-52],...arc,[-115,0,60]]
		, width: 12
		, shoulder: 5
		, material: 'road'
	};

	const doc = fixture({history: [[road]],revision: 1});
	doc.landscape.recipe.worldSize = 512;
	doc.settings.waterLevel = -5;
	doc.camera = {position: [0,5,-55],yaw: Math.PI,pitch: -.035};
	doc.course = {gates: [{role: 'checkpoint',kind: 'road',x: 0,y: 0,z: 15,yaw: 0,width: 20,height: 4,number: 1}]};

	await load(page, doc);
	const view = canvas(page);
	await expect.poll(async() => (await status(page)).renderer.curveSignsDrawn).toBeGreaterThan(12);
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');
	await view.focus();
	await page.keyboard.press('p');
	await expect.poll(async() => (await status(page)).paused).toBe(true);
	const panel = page.locator('.terrain-panel');

	if(await panel.evaluate(el => el.open)) await panel.locator('summary').first().click();

	async function frame(name)
	{
		const bytes = await view.screenshot();
		await testInfo.attach(name, {body: bytes,contentType: 'image/png'});

		return PNG.sync.read(bytes);
	}

	const day = await frame('day');
	await view.evaluate(el => el.terrainSandboxDebug.values({elevation: -12,headlights: 'off'}));

	await expect.poll(async() => {
		const s = await status(page);

		return [s.settings.elevation,s.headlights,s.renderer.spotLights];
	}).toEqual([-12,'off',0]);

	const dark = await frame('night-off');
	await view.evaluate(el => el.terrainSandboxDebug.values({headlights: 'on'}));
	await expect.poll(async() => (await status(page)).renderer.spotLights).toBe(2);
	const lit = await frame('night-on');
	// The printed center of the checkpoint crosses the straight approach, inside the two rows of signs.
	let banner = 0;

	for(let y = Math.floor(day.height*.25); y < day.height*.58; y++)
	for(let x = Math.floor(day.width*.46); x < day.width*.54; x++)
	{
		const i = (y*day.width+x)*4;

		if(lit.data[i]>dark.data[i]+55 && lit.data[i+1]>dark.data[i+1]+55 && lit.data[i+2]>dark.data[i+2]+45) banner++;
	}

	expect(banner).toBeGreaterThan(22);
	// Count the face pixels that are yellow by day, dark without the beam, and bright yellow under headlamps.
	let yellow = 0, returned = 0;

	for(let y = Math.floor(day.height*.25); y < day.height*.65; y++)
	for(let x = Math.floor(day.width*.18); x < day.width*.82; x++)
	{
		const i = (y*day.width+x)*4;

		if(day.data[i]<140 || day.data[i+1]<115 || day.data[i+2]>.55*day.data[i+1]) continue;

		yellow++;

		if(lit.data[i] > dark.data[i]+75 && lit.data[i+1] > dark.data[i+1]+60 && lit.data[i+2] < lit.data[i+1])
		returned++;
	}

	expect(yellow).toBeGreaterThan(40);
	expect(returned).toBeGreaterThan(25);
	await load(page, fixture());
	await expect.poll(async() => (await status(page)).renderer.curveSigns).toBe(0);
	expect(errors).toEqual([]);
});

async function journeySignCanvas(page, width, height)
{
	const roads = new URL('../../games/terrain-sandbox/assets/roads/', import.meta.url);

	const [vertex, fragment, reflection] = await Promise.all(
		['journey-sign.vert','journey-sign.frag','retroreflection.glsl'].map(
			name => fs.readFile(new URL(name, roads), 'utf8')
		)
	);

	return page.evaluateHandle(({vertex, fragment, width, height}) => {
		const gl = new OffscreenCanvas(width, height).getContext('webgl2', {antialias: false});
		const program = gl.createProgram();

		for(const [type, source] of [[gl.VERTEX_SHADER, vertex], [gl.FRAGMENT_SHADER, fragment]])
		{
			const shader = gl.createShader(type);
			gl.shaderSource(shader, source);
			gl.compileShader(shader);

			if(!gl.getShaderParameter(shader, gl.COMPILE_STATUS)) throw Error(gl.getShaderInfoLog(shader));

			gl.attachShader(program, shader);
		}

		gl.linkProgram(program);

		if(!gl.getProgramParameter(program, gl.LINK_STATUS)) throw Error(gl.getProgramInfoLog(program));

		gl.useProgram(program);

		return {gl, loc: name => gl.getUniformLocation(program, name)};
	}, {vertex, fragment: fragment.replace('// RETROREFLECTION', reflection), width, height});
}

test('a narrow headlight beam crosses the interior and diagonal of a journey sign', async({page}) => {
	const surface = await journeySignCanvas(page, 64, 64);

	const samples = await surface.evaluate(({gl, loc}) => {
		// A ten-meter printed face fills the viewport. Both triangles have all three vertices outside the beam.
		gl.bindBuffer(gl.ARRAY_BUFFER, gl.createBuffer());
		gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-5,-5,0, 5,-5,0, -5,5,0, 5,5,0]), gl.STATIC_DRAW);
		gl.enableVertexAttribArray(0);
		gl.vertexAttribPointer(0, 3, gl.FLOAT, false, 0, 0);
		gl.vertexAttrib3f(1, 0, 0, -1);
		gl.vertexAttrib2f(4, 0, 5/255);

		gl.uniformMatrix4fv(loc('vp'), false, [.2,0,0,0, 0,.2,0,0, 0,0,0,0, 0,0,0,1]);
		gl.uniform3f(loc('eye'), 0, 0, -10);
		gl.uniform2f(loc('tangent'), 0, 1);
		gl.uniform2f(loc('panelFit'), 1, 0);
		gl.uniform1f(loc('waterLevel'), -100);

		gl.bindTexture(gl.TEXTURE_2D, gl.createTexture());
		gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.NEAREST);
		const cone = 1/(Math.cos(.06)-Math.cos(.20));

		function aim(offset)
		{
			const length = Math.hypot(offset, 10);

			gl.uniform4fv(
				loc('uSpotLights[0]')
				, [0,0,-10,.0001, offset/length,0,10/length,cone, 20,20,20,-Math.cos(.20)*cone]
			);
		}

		function draw(ink, lamps)
		{
			gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, 1, 1, 0, gl.RGBA, gl.UNSIGNED_BYTE, new Uint8Array([...ink,255]));
			gl.uniform1i(loc('uSpotLightCount'), lamps);
			gl.drawArrays(gl.TRIANGLE_STRIP, 0, 4);
			const row = new Uint8Array(64*4);
			gl.readPixels(0, 32, 64, 1, gl.RGBA, gl.UNSIGNED_BYTE, row);

			return [12,23,31,32,44,54].map(x => Array.from(row.subarray(4*x, 4*x+3)));
		}

		const green = [0,111,81];
		aim(0);
		const dark = draw(green, 0), lit = draw(green, 1);
		const colors = [[239,20,40],[252,209,22],[249,249,249],[0,0,0]].map(ink => draw(ink, 1)[2]);
		aim(2);
		const steered = draw(green, 1);

		const struck = (z, strength) => {
			gl.uniform4f(loc('uBoltFlash'), 0, 100, z, strength);

			return draw(green, 0);
		};

		return {dark, lit, colors, steered, flashed: struck(-600, 1), behind: struck(600, 1), spent: struck(-600, 0)};
	});

	const green = samples.lit.map(rgb => rgb[1]);
	expect(green[0]).toBe(samples.dark[0][1]);
	expect(green[2]).toBeGreaterThan(170);
	expect(green[1]).toBeGreaterThan(green[0]+10);
	expect(green[1]).toBeLessThan(green[2]-10);
	expect(Math.abs(green[2]-green[3])).toBeLessThan(3);
	expect(samples.steered[4][1]).toBeGreaterThan(green[4]+100);
	expect(samples.steered[2][1]).toBeLessThan(green[2]-100);

	const [red,yellow,white,black] = samples.colors;
	expect(red[0]).toBeGreaterThan(red[1]+120);
	expect(yellow[1]).toBeGreaterThan(yellow[2]+120);
	expect(Math.min(...white)).toBeGreaterThan(240);
	expect(black).toEqual([0,0,0]);

	// A lightning strike 600 meters off on the viewer's side flashes the unlit sheeting. One behind the sign, or
	// one that has spent its light, leaves it as dark as before.
	for(const [n, rgb] of samples.flashed.entries()) expect(rgb[1]).toBeGreaterThan(samples.dark[n][1]+60);

	expect(samples.behind).toEqual(samples.dark);
	expect(samples.spent).toEqual(samples.dark);
});

test('printing mileage preserves the tops of the journey sign captions', async({page}) => {
	const roads = new URL('../../games/terrain-sandbox/assets/roads/', import.meta.url);
	const meta = JSON.parse(await fs.readFile(new URL('journey-signs.json', roads), 'utf8'));
	const packed = await fs.readFile(new URL('journey-signs.mesh.bin.gz', roads));
	const mesh = gunzipSync(packed);
	const indexStart = 16 + 28 * mesh.readUInt32LE(0);
	const atlasStart = indexStart + 2 * mesh.readUInt32LE(4);
	const atlasSize = [mesh.readUInt32LE(8), mesh.readUInt32LE(12)];
	const surface = await journeySignCanvas(page, 500, 226);

	await surface.evaluate(async ({gl, loc}, {packed, atlasStart, atlasSize, meta}) => {
		const bytes = Uint8Array.from(atob(packed), c => c.charCodeAt(0));

		const data = await new Response(
			new Blob([bytes]).stream().pipeThrough(new DecompressionStream('gzip'))
		).arrayBuffer();

		gl.bindTexture(gl.TEXTURE_2D, gl.createTexture());

		gl.texImage2D(
			gl.TEXTURE_2D
			, 0
			, gl.RGBA8
			, ...atlasSize
			, 0
			, gl.RGBA
			, gl.UNSIGNED_BYTE
			, new Uint8Array(data, atlasStart)
		);

		gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR_MIPMAP_LINEAR);
		gl.generateMipmap(gl.TEXTURE_2D);
		gl.uniform2f(loc('tangent'), 0, 1);
		gl.uniform2f(loc('panelFit'), 1, 0);
		gl.uniform3f(loc('eye'), 0, 0, -15);
		gl.uniform3f(loc('sun'), 0, 0, -1);
		gl.uniform1f(loc('day'), 1);
		gl.uniform4f(loc('textV'), meta.glyphV, meta.glyphHeight, meta.greenScale, meta.panelBottom);
		const {span, top} = meta.mounts.mile, height = top-meta.panelBottom;

		gl.uniformMatrix4fv(
			loc('vp')
			, false
			, [-2/span,0,0,0, 0,2/height,0,0, 0,0,0,0, 0,-(top+meta.panelBottom)/height,0,1]
		);

		gl.vertexAttrib3f(1, 0, 0, -1);
		gl.vertexAttrib2f(4, 0, 10/255);
		gl.bindBuffer(gl.ARRAY_BUFFER, gl.createBuffer());
		gl.enableVertexAttribArray(0);
		gl.enableVertexAttribArray(2);
		gl.vertexAttribPointer(0, 3, gl.FLOAT, false, 20, 0);
		gl.vertexAttribPointer(2, 2, gl.FLOAT, false, 20, 12);
	}, {packed: packed.toString('base64'), atlasStart, atlasSize, meta});

	for(const caption of ['finishLine', 'junction', 'stage'])
	{
		const [start, count] = meta.ranges[caption], face = [];

		for(let i = start; i < start+count; i++)
		{
			const v = 16 + 28*mesh.readUInt16LE(indexStart+2*i);

			if(mesh[v+27] === 10)
			face.push(
				mesh.readFloatLE(v)
				, mesh.readFloatLE(v+4)
				, mesh.readFloatLE(v+8)
				, mesh.readUInt16LE(v+18)/65535
				, mesh.readUInt16LE(v+20)/65535
			);
		}

		expect(face.length).toBe(6*5);

		const counts = await surface.evaluate(({gl, loc}, {face, meta}) => {
			gl.bufferData(gl.ARRAY_BUFFER, new Float32Array(face), gl.STATIC_DRAW);

			const draw = slot => {
				gl.uniform4fv(loc('textSlots[0]'), slot);
				gl.drawArrays(gl.TRIANGLES, 0, 6);
				const pixels = new Uint8Array(gl.drawingBufferWidth*gl.drawingBufferHeight*4);
				gl.readPixels(0, 0, gl.drawingBufferWidth, gl.drawingBufferHeight, gl.RGBA, gl.UNSIGNED_BYTE, pixels);

				return pixels;
			};

			const plain = draw([0,0,0,0]);
			const [u, w] = meta.glyphs.MILES;
			const printed = draw([1, w*.0238, (u+.5)/meta.atlasWidth, (w-1)/meta.atlasWidth]);
			let erased = 0, added = 0;

			for(let i = 0; i < plain.length; i += 4)
			{
				if(printed[i]+2 < plain[i]) erased++;

				if(printed[i] > plain[i]+100) added++;
			}

			return {erased, added};
		}, {face, meta});

		expect(counts.added, caption).toBeGreaterThan(500);
		expect(counts.erased, caption).toBe(0);
	}
});

async function observeCheckpointDraws(page, watchClock = false)
{
	// Observe the actual uniform and instanced draw issued to the terrain canvas.
	await page.addInitScript(watchClock => {
		const gl = WebGL2RenderingContext.prototype;
		const location = gl.getUniformLocation, uniform = gl.uniform4f, draw = gl.drawArraysInstanced;
		const phases = new WeakSet();
		let frame = null;
		window.checkpointDraws = [];
		window.splitRows = {};

		gl.getUniformLocation = function(program, name) {
			const loc = location.call(this, program, name);

			if(loc && name === 'checkpointPhase') phases.add(loc);

			return loc;
		};

		gl.uniform4f = function(loc, title, time, alpha, finalLap) {
			if(phases.has(loc)) frame = [title, time, alpha, finalLap];

			return uniform.call(this, loc, title, time, alpha, finalLap);
		};

		gl.drawArraysInstanced = function(mode, first, count, instances) {
			if(frame) window.checkpointDraws.push([...frame, instances]);

			// The corner clock in the lap fixture ends at glyph 14. Sample the center row once per notice.
			const clock = watchClock && instances === 14 && performance.now() > (window.clockSampleAt ?? 0);
			const split = watchClock && [6, 8, 12, 16].includes(instances) && !window.splitRows[instances];

			if(frame && (clock || split))
			{
				const previous = this.getParameter(this.COPY_READ_BUFFER_BINDING);
				const buffer = this.getVertexAttrib(0, this.VERTEX_ATTRIB_ARRAY_BUFFER_BINDING);
				this.bindBuffer(this.COPY_READ_BUFFER, buffer);

				if(clock)
				{
					window.clockSampleAt = performance.now() + 100;
					const glyph = new Float32Array(4);
					this.getBufferSubData(this.COPY_READ_BUFFER, 13 * 44, glyph);
					const box = this.canvas.getBoundingClientRect();
					window.clockRight = box.left + (1 + glyph[0] + glyph[2]) * box.width / 2;
				}
				else
				{
					const glyphs = new Float32Array(11 * instances);
					this.getBufferSubData(this.COPY_READ_BUFFER, 0, glyphs);
					let top = -Infinity, bottom = Infinity;

					for(let i = 0; i<glyphs.length; i += 11)
					{
						if(glyphs[i+10] !== 1) continue;

						top = Math.max(top, glyphs[i+1]);
						bottom = Math.min(bottom, glyphs[i+1] + glyphs[i+3]);
					}

					window.splitRows[instances] = [top, bottom];
				}

				this.bindBuffer(this.COPY_READ_BUFFER, previous);
			}

			frame = null;

			return draw.call(this, mode, first, count, instances);
		};
	}, watchClock
	);
}

test('the checkpoint readout wipes in, flashes the time, and clears after the finish', async({page}) => {
	await page.emulateMedia({reducedMotion: 'no-preference'});
	await page.setViewportSize({width: 960, height: 600});

	await observeCheckpointDraws(page);

	await boot(page);
	const world = fixture();
	world.settings.waterLevel = -5;
	world.landscape.recipe.worldSize = 512;
	world.camera = {position: [0,15,0], yaw: Math.PI, pitch: -.35};

	world.course = {
		gates: [
			{role: 'start', kind: 'road', x: 0, y: 0, z: 8, yaw: 0, width: 32, height: 4, laps: 1}
			, {role: 'checkpoint', kind: 'road', x: 0, y: 0, z: 27, yaw: 0, number: 1}
			, {role: 'finish', kind: 'road', x: 0, y: 0, z: 120, yaw: 0}
		]
	};

	await load(page, world);
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');
	const view = canvas(page);
	await view.evaluate(el => el.terrainSandboxDebug.action({type: 'race-reset'}));

	// Start on the grid facing the gates, regardless of the free camera's boarding direction.
	await expect.poll(async() => {
		const {car} = await status(page);

		return car.z < 0 && Math.cos(car.yaw) > .99 && Math.abs(car.x) < 1;
	}).toBe(true);

	const panel = page.locator('.terrain-panel[open] > summary');

	if(await panel.count()) await panel.click();

	const banner = page.locator('[data-split-time]');
	await expect(banner).toHaveText('');
	await expect(banner.locator('canvas')).toHaveCount(0);
	await view.evaluate(el => el.terrainSandboxDebug.keys({KeyW: true}));

	try
	{
		await expect(page.locator('.terrain-sandbox')).toHaveClass(/has-race-clock/);
		await expect(banner).toHaveText(/^CHECKPOINT \d+:\d{2}\.\d{2}$/);
		await expect(banner).toHaveText(/^FINISH \d+:\d{2}\.\d{2}$/);
		await expect(page.locator('.terrain-sandbox')).not.toHaveClass(/has-race-clock/);

		await view.evaluate(el => el.terrainSandboxDebug.keys({}));
		await expect(banner).toHaveText('', {timeout: slow(20_000)});
	}
	finally
	{
		await view.evaluate(el => el.terrainSandboxDebug.keys({}));
	}

	const draws = await page.evaluate(() => window.checkpointDraws);

	// 7 clock glyphs at these times, plus the letters in CHECKPOINT or FINISH.
	for(const label of ['CHECKPOINT', 'FINISH'])
	{
		const frames = draws.filter(([, , , , instances]) => instances === label.length + '0:00.00'.length);
		expect(frames.some(([title, time]) => title > 0 && title < 1 && time < title)).toBe(true);
		expect(frames.some(([title, time]) => title === 1 && time > 0 && time < 1)).toBe(true);
		const flash = frames.findIndex(([, , alpha]) => alpha === .25);
		expect(flash).toBeGreaterThan(-1);

		const afterFlash = frames.slice(flash + 1);
		expect(afterFlash.some(([title, time, alpha]) => title === 1 && time === 1 && alpha === 1)).toBe(true);
	}

	const count = draws.length;
	await page.waitForTimeout(250);
	expect(await page.evaluate(() => window.checkpointDraws.length)).toBe(count);
});

async function seekReadout(page, seconds)
{
	await canvas(page).evaluate((el, time) => {
		window.checkpointDraws.length = 0;
		el.terrainSandboxDebug.action({type: 'demo-seek',seconds: time});
	}, seconds
	);

	await expect.poll(async() => (await status(page)).demo.playhead).toBeCloseTo(seconds, 5);
}

// Read the actual draw uniforms and glyph bounds for the two successive messages.

async function checkCircuitNotice(page, start, text, timedGlyphs, wordGlyphs)
{
	const banner = page.locator('[data-split-time]');

	for(const [age, reveal, opacity] of [
		[.16,.5,1]
		, [.40,1,0]
		, [.56,1,1]
		, [.72,1,0]
		, [.88,1,1]
		, [1.04,1,0]
		, [1.20,1,1]
		, [3.9,1,1]
	]) {
		await seekReadout(page, start+age);
		await expect(banner).toHaveText(text);

		await expect.poll(
			() => page.evaluate(
				({reveal,opacity,wordGlyphs}) => window.checkpointDraws.some(
					([,wipe,alpha,,count]) => count === wordGlyphs && alpha === opacity && Math.abs(wipe-reveal)<.025
				)
				, {reveal,opacity,wordGlyphs}
			)
		).toBe(true);
	}

	const rows = await page.evaluate(() => window.splitRows);

	for(const edge of [0,1]) expect(rows[wordGlyphs][edge]).toBeCloseTo(rows[timedGlyphs][edge], 5);

	await page.emulateMedia({reducedMotion: 'reduce'});
	await seekReadout(page, start+.4);

	await expect.poll(
		() => page.evaluate(
			count => window.checkpointDraws.some(([,wipe,alpha,,n]) => n === count && wipe === 1 && alpha === 1)
			, wordGlyphs
		)
	).toBe(true);

	await page.emulateMedia({reducedMotion: 'no-preference'});
	await seekReadout(page, start+4.05);
	await expect(banner).toHaveText('');
}

test('FINAL LAP replaces the completed lap time on its row and flashes three times', async({page}) => {
	await page.emulateMedia({reducedMotion: 'no-preference'});
	await page.setViewportSize({width: 960, height: 600});
	await observeCheckpointDraws(page, true);
	await boot(page);

	const fixture = fileURLToPath(new URL('./fixtures/lap-readout.php', import.meta.url));
	const buffer = execFileSync('php', [fixture]);
	const banner = page.locator('[data-split-time]');
	await page.locator('[data-demo-file]').setInputFiles({name: 'laps.json', mimeType: 'application/json', buffer});
	await expect(page.locator('.terrain-sandbox')).toHaveClass(/has-race-clock/);

	const dialRight = () => page.locator('.terrain-speedometer').evaluate(el => el.getBoundingClientRect().right);
	const dialInset = await page.locator('.terrain-speedometer').evaluate(el => parseFloat(getComputedStyle(el).right));
	const clockInset = 10;
	const openRight = await dialRight();
	expect(openRight).toBeLessThan(600);
	await expect.poll(() => page.evaluate(() => window.clockRight)).toBeCloseTo(openRight + dialInset - clockInset, 0);

	await expect(banner).toHaveText('LAP #2 0:04.00', {timeout: slow(20_000)});
	await seekReadout(page, 3);
	await page.locator('.terrain-panel > summary').click();
	await expect.poll(dialRight).toBeCloseTo(960 - dialInset, 0);
	await expect.poll(() => page.evaluate(() => window.clockRight)).toBeCloseTo(950, 0);
	const timer = await page.evaluate(() => window.checkpointDraws.filter(frame => frame[4] === 14));
	expect(timer.length).toBeGreaterThan(0);
	expect(timer.every(([title, time, alpha]) => title === 1 && time === 1 && alpha === 1)).toBe(true);
	await checkCircuitNotice(page, 6, 'FINAL LAP', 12, 8);
});

test('a duel finish wipes the ordinal below the clock and reveals YOU WIN only for first', async({page}) => {
	await page.emulateMedia({reducedMotion: 'no-preference'});
	await page.setViewportSize({width: 960, height: 600});
	await observeCheckpointDraws(page, true);
	await boot(page);

	const fixture = fileURLToPath(new URL('./fixtures/duel-finish.php', import.meta.url));
	const view = canvas(page);

	for(const place of ['first', 'second'])
	{
		const buffer = execFileSync('php', [fixture, place]);
		const file = {name: place + '.json', mimeType: 'application/json', buffer};
		await page.locator('[data-demo-file]').setInputFiles(file);

		const banner = page.locator('[data-split-time]');
		await expect(banner).toHaveText(place === 'first' ? / 1st$/ : / 2nd$/);
		await seekReadout(page, .54);

		await expect.poll(
			() => page.evaluate(
				() => window.checkpointDraws.some(
					([,clock,,place,count]) => count === 16 && clock === 1 && Math.abs(place-.42)<.025
				)
			)
		).toBe(true);

		await seekReadout(page, 4.20);
		await expect(banner).toHaveText(place === 'first' ? / 1st$/ : / 2nd$/);

		if(place === 'first')
		{
			await checkCircuitNotice(page, 4.24, 'YOU WIN', 16, 6);
		}
		else
		{
			await seekReadout(page, 4.40);
			await expect(banner).toHaveText('');
		}

		await seekReadout(page, 8.4);
		await expect(banner).toHaveText('');

		await view.evaluate(el => el.terrainSandboxDebug.action('demo-stop'));
		await expect.poll(async() => (await status(page)).demo.playhead).toBeNull();
	}
});

test('the local racer records checkpoint and finish splits in the packaged sandbox', async({page}) => {
	await page.setViewportSize({width: 480, height: 300});

	await page.addInitScript(() => {
		const tracks = [], createSource = AudioContext.prototype.createMediaElementSource;
		window.finishMusic = [];

		AudioContext.prototype.createMediaElementSource = function(media) {
			tracks.push(media);

			const snapshot = type => window.finishMusic.push({
				type
				, source: media.currentSrc || media.src
				, at: media.currentTime
				, others: tracks.filter(other => other !== media && !other.paused).map(other => other.currentSrc)
			});

			const play = media.play.bind(media);

			media.play = () => {
				snapshot('request');

				return play();
			};

			media.addEventListener('playing', () => snapshot('play'));
			media.addEventListener('pause', () => snapshot('pause'));

			return createSource.call(this, media);
		};
	});

	await installCarPad(page);
	await boot(page);

	const road = {type: 'road',points: [[0,0,-48],[0,0,48]],width: 6,shoulder: 2,material: 'road'};
	const doc = fixture({history: [[road]], revision: 1});
	doc.settings.waterLevel = -5;
	doc.camera = {position: [10, 15, 0], yaw: Math.PI, pitch: -.35};

	doc.course = {
		gates: [
			{role: 'start', kind: 'road', x: 0, y: 0, z: 8, yaw: 0, width: 32, height: 4, laps: 1}
			, {role: 'checkpoint', kind: 'road', x: 0, y: 0, z: 32, yaw: 0, number: 1}
			, {role: 'finish', kind: 'road', x: 0, y: 0, z: 46, yaw: 0}
		]
	};

	await load(page, doc);
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');
	await canvas(page).focus();
	await page.keyboard.down('w');

	const readout = page.locator('[data-race]');

	try
	{
		await expect.poll(async() => (await status(page)).race.state).toBe('running');
		await page.evaluate(() => window.testCarButton(3, true));
		await expect(readout).toContainText('Lap 1');
		await expect(readout).toHaveText(/Next: .*?, \d+ yd/);

		await page.evaluate(() => window.testCarButton(3, false));
		await page.evaluate(() => window.testCarButton(11, true));
		await expect.poll(async() => (await status(page)).car.recoveries).toBe(1);
		await page.evaluate(() => window.testCarButton(11, false));
		await page.keyboard.down('Shift');
		await expect(readout).toHaveText(/^Finished in /, {timeout: slow(90_000)});
		const {race} = await status(page);

		expect(race.state).toBe('finished');
		expect(race.guidance).toBe(false);
		await expect(readout).toBeVisible();
		await expect(readout).toHaveText(race.message);
		await expect(readout).toHaveCSS('animation-name', 'terrain-finish-pulse');

		await page.emulateMedia({reducedMotion: 'reduce'});
		await expect(readout).toHaveCSS('animation-name', 'none');
	}
	finally
	{
		await page.keyboard.up('Shift');
		await page.keyboard.up('w');
	}

	const {race} = await status(page);
	expect(race.vehicle).toBe('car');
	await expect(readout).toBeHidden({timeout: slow(10_000)});
	await expect(page.locator('[data-status]')).toBeHidden();
	expect(race.splits.map(split => split.role)).toEqual(['checkpoint', 'finish']);
	expect(race.time).toBeGreaterThan(race.splits[0].time);

	const events = await page.evaluate(() => window.finishMusic);
	const cue = events.findIndex(e => e.type === 'play' && e.source.endsWith('/race-finish.wav'));
	expect(cue).toBeGreaterThan(-1);
	expect(events[cue].others.some(src => src.endsWith('.mp3'))).toBe(true);

	const parked = events.slice(cue+1).find(e => e.type === 'pause' && e.source.endsWith('.mp3'));
	const resumed = events.slice(cue+1).find(e => e.type === 'play' && e.source === parked?.source);
	expect(parked).toBeDefined();
	expect(resumed?.at).toBeCloseTo(parked.at, 0);
	// A queued 'playing' event can be delivered after the cue has ended under software WebGL.
	const returning = events.slice(cue+1).find(e => e.type === 'request' && e.source === parked.source);
	expect(returning.others.some(src => src.endsWith('/race-finish.wav'))).toBe(true);

	await canvas(page).focus();
	await page.keyboard.press('r');
	await expect.poll(async() => (await status(page)).race.state).toBe('idle');
	const restarted = await status(page);
	expect(restarted.car.z).toBeLessThan(doc.course.gates[0].z);
	expect(restarted.car.speed).toBe(0);
	expect(restarted.race.splits).toEqual([]);
	expect(restarted.race.best).toBe(race.best);
});

test('the rendered arrow keeps an outside lane straight past an invisible waypoint', async({page}) => {
	await page.setViewportSize({width: 480, height: 300});

	await page.addInitScript(() => {
		const gl = WebGL2RenderingContext.prototype, bearings = new WeakSet();
		const getLocation = gl.getUniformLocation, uniform = gl.uniform2f;
		window.waypointPass = [];

		gl.getUniformLocation = function(program, name) {
			const location = getLocation.call(this, program, name);

			if(location && name === 'bearing') bearings.add(location);

			return location;
		};

		gl.uniform2f = function(location, sine, cosine) {
			if(bearings.has(location))
			{
				const state = this.canvas.terrainSandboxDebug?.state;

				if(state?.race?.state === 'running' && state.car.z >= 70 && state.car.z <= 145)
					window.waypointPass.push([state.car.x,state.car.z,Math.atan2(sine, cosine)]);
			}

			return uniform.call(this, location, sine, cosine);
		};
	});

	await boot(page);
	const road = {type: 'road',points: [[4,0,-40],[4,0,280]],width: 36,shoulder: 12};
	const doc = fixture({history: [[road]],revision: 1});
	doc.landscape.recipe.worldSize = 1024;
	doc.settings.waterLevel = -5;
	doc.camera = {position: [18,5,-20],yaw: Math.PI,pitch: 0};
	doc.circuit = {variant: 'dry',route: {points: [[0,0],[0,240],[240,240],[240,0]],dryLevel: -5,floodedLevel: null}};

	const gate = {kind: 'road',y: 0,width: 13.324,height: 6.146};
	doc.course = {
		gates: [
			{...gate,role: 'start',x: 4,z: 0,yaw: 0,laps: 1,width: 37.5}
			, {...gate,role: 'checkpoint',x: 120,z: 240,yaw: Math.PI/2,number: 1}
			, {...gate,role: 'checkpoint',x: 240,z: 120,yaw: Math.PI,number: 2}
		]
	};

	await load(page, doc);
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');
	await canvas(page).focus();
	await page.keyboard.down('w');

	try
	{
		await expect.poll(async() => (await status(page)).car.z, {timeout: slow(90_000)}).toBeGreaterThan(145);
	}
	finally
	{
		await page.keyboard.up('w');
	}

	const pass = await page.evaluate(() => window.waypointPass);
	expect(pass.some(([,z]) => z<108)).toBe(true);
	expect(pass.some(([,z]) => z>120)).toBe(true);
	expect(pass.every(([x,,angle]) => Math.abs(x-18)<.1 && Math.abs(angle)<.02)).toBe(true);
	expect((await status(page)).race.splits).toEqual([]);
});

test('the overhead checkpoint arrow points down for forward and enlarges its near end', async({page}) => {
	await page.setViewportSize({width: 760,height: 460});
	await boot(page);
	const doc = fixture();
	doc.settings.waterLevel = -5;
	doc.camera = {position: [0,15,0],yaw: 0,pitch: -.35};
	doc.landscape.recipe.worldSize = 512;
	await canvas(page).focus();
	await page.keyboard.press('h');

	const faceWidths = async z => {
		doc.course = {gates: [{role: 'start',kind: 'road',x: 0,y: 0,z,yaw: Math.PI,laps: 1}]};
		await load(page, doc);
		await canvas(page).focus();
		await page.keyboard.press('c');
		await expect.poll(async() => (await status(page)).mode).toBe('car');
		const {width,height,data} = PNG.sync.read(await canvas(page).screenshot());
		const rows = [];

		for(let y = 0; y<height*.22; y++)
		{
			let count = 0;

			for(let x = Math.floor(width*.4); x<width*.6; x++)
			{
				const i = 4*(y*width+x), r = data[i], g = data[i+1], b = data[i+2];

				if(r>205 && Math.abs(g-.8*r)<2 && Math.abs(b-84*r/255)<2) count++;
			}

			if(count) rows.push(count);
		}

		expect(rows.length).toBeGreaterThan(20);

		return {top: rows[0],bottom: rows.at(-1)};
	};

	const ahead = await faceWidths(-100), behind = await faceWidths(100);
	expect(ahead.bottom).toBeLessThan(ahead.top/2);
	expect(behind.top).toBeLessThan(behind.bottom/2);
	expect(ahead.top).toBeGreaterThan(1.8*behind.bottom);
});

test('a package run marks its terrain-hidden pickup and reveals smoke above the ridge', async({page}) => {
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await page.setViewportSize({width: 760,height: 460});

	await page.addInitScript(() => {
		const pad = {
			id: 'Delivery test controller'
			, index: 0
			, timestamp: 1
			, mapping: 'standard'
			, connected: true
			, axes: [0,0,0,0]
			, buttons: Array.from({length: 17}, () => ({pressed: false,value: 0}))
		};

		Object.defineProperty(navigator, 'getGamepads', {value: () => [pad]});

		window.lookAtPackage = () => {
			const {delivery,car} = document.querySelector('canvas[data-terrain-sandbox]').terrainSandboxDebug.state;
			const angle = Math.atan2(delivery.target.x-car.x, car.z-delivery.target.z)-(Math.PI-car.yaw);
			pad.axes[2] = Math.sin(angle);
			pad.axes[3] = -Math.cos(angle);
			pad.timestamp++;
		};
	});

	await boot(page);
	// A mile of dry causeway on either side puts both possible pickup plumes clear of the red depot smoke.
	// Water surrounds the causeway, so each qualifying box must lie on the same narrow road.
	const road = {
		type: 'road'
		, points: [[-1920,5,0],[0,5,0],[1920,5,0]]
		, width: 22
		, shoulder: 2
		, crown: 0
	};

	// At 192 m each crest hides the crate but leaves the dense part of its mile-distant plume above the skyline.
	const crests = [-192, 192].map(x => ({type: 'raise', x, z: 0, radius: 44, amount: 6}));
	const dry = fixture({history: [[road, ...crests]], revision: 1});

	dry.landscape.recipe.worldSize = 8192;
	dry.settings.waterLevel = 1;
	await load(page, dry);
	await press(page, 'delivery');
	await expect.poll(async() => (await status(page)).delivery?.target?.kind).toBe('pickup');

	const {delivery,car} = await status(page);
	const {target,depot} = delivery;
	const yards = Math.round(Math.hypot(target.x-car.x, target.z-car.z)/.9144);
	await expect(page.locator('[data-race]')).toContainText(`Pickup · ${yards} yd`);
	expect(Math.abs(target.x-depot.x)).toBeGreaterThanOrEqual(1609.344);
	expect(target.z).toBe(depot.z);

	await canvas(page).focus();
	await page.keyboard.press('h');

	const lime = (r, g, b) => g>120 && g>r*1.15 && r>80 && b<g*.35;

	const count = async(arrow) => {
		const {width,height,data} = PNG.sync.read(await canvas(page).screenshot());
		let match = 0;

		for(let y = 0; y<height*.48; y++)
		for(let x = width>>2; x<width*.75; x++)
		{
			if((y < height*.21 && Math.abs(x-width/2)<width*.14) !== arrow) continue;

			const i = 4*(y*width+x);

			if(lime(data[i], data[i+1], data[i+2])) match++;
		}

		return match;
	};

	expect(await count(true)).toBeGreaterThan(40);
	expect(await count(false)).toBe(0);
	const map = page.locator('.terrain-flight-map');

	const markers = await map.evaluate(el => {
		const rgba = el.getContext('2d').getImageData(0, 0, el.width, el.height).data;

		const has = (r, g, b) => rgba.some((v, i) => i%4===0 && v===r && rgba[i+1]===g && rgba[i+2]===b);

		return {pickup: has(202, 255, 24),depot: has(255, 53, 40)};
	});

	expect(markers).toEqual({pickup: true,depot: true});
	await page.evaluate(() => window.lookAtPackage());
	await expect.poll(async() => await count(false), {timeout: slow(30000)}).toBeGreaterThan(12);
	expect(errors).toEqual([]);
});

test('the car refines roadside banks through the middle rings and releases the near grid off road', async({page}) => {
	await page.setViewportSize({width: 720,height: 460});
	await boot(page);

	const cut = fixture(
		{history: [[{type: 'road',points: [[0,-8,-900],[0,-8,900]],width: 18,shoulder: 6}]],revision: 1}
	);

	Object.assign(cut.landscape.recipe, {worldSize: 2048,spacing: 1});
	// High detail extends the banks only while driving. Balanced also extends flat roads in free flight.
	Object.assign(cut.settings, {waterLevel: -40,quality: 2});
	cut.camera = {position: [0,8,0],yaw: 0,pitch: -.25};
	await load(page, cut);
	expect((await settled(page)).renderer.roadsideCoverage).toBeNull();
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).renderer.roadsideCoverage).not.toBeNull();
	const near = (await status(page)).renderer;
	expect(near.roadsideRings).toHaveLength(4);

	for(const i of [1,2,3])
	{
		const [baseX,baseZ,width,spacing] = near.visibleCoverage[i];
		const [left,top,right,bottom] = near.roadsideRings[i];
		expect(spacing).toBe(2**i);
		expect(top).toBeLessThan(baseZ);
		expect(bottom).toBeGreaterThan(baseZ+width);

		if(i>=2)
		{
			// The straight road extends north/south. Its banks fit inside the regular width.
			expect(left).toBe(baseX);
			expect(right).toBe(baseX+width);
		}
	}

	const [x,z,span] = near.visibleCoverage[0];
	const [left,top,right,bottom] = near.roadsideCoverage;
	expect(left).toBeLessThanOrEqual(x);
	expect(right).toBeGreaterThanOrEqual(x+span);
	expect(Math.max(x-left, z-top, right-x-span, bottom-z-span)).toBeGreaterThan(0);
	await press(page, 'fly');
	await expect.poll(async() => (await status(page)).renderer.roadsideCoverage).toBeNull();

	cut.camera.position = [350,8,0];
	await load(page, cut);
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');
	await expect.poll(async() => (await status(page)).renderer.visibleCoverage[0]?.[2]).toBe(span);
	expect((await status(page)).renderer.roadsideCoverage).toBeNull();
});

test('a shoreline wipeout restarts the car on its approach', async({page}) => {
	await page.setViewportSize({width: 640, height: 400});
	await boot(page);
	const road = {type: 'road', points: [[0,8,-45],[0,0,45]], width: 10, shoulder: 1, crown: 0};
	const shore = fixture({history: [[road]], revision: 1});
	Object.assign(shore.landscape.recipe, {spacing: 1, waterLevel: 1});
	Object.assign(shore.settings, {waterLevel: 1, waterChoppiness: 0});
	shore.camera = {position: [0,20,0], yaw: Math.PI, pitch: -.4};

	await load(page, shore);
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');

	if((await status(page)).paused) await press(page, 'pause');

	await canvas(page).focus();
	await page.keyboard.down('w');
	await expect.poll(async() => (await status(page)).car.recoveries, {timeout: slow(60_000)}).toBeGreaterThan(0);
	await page.keyboard.up('w');
	const state = await status(page);
	expect(state.mode).toBe('car');
	expect(state.car.z).toBeGreaterThan(0);
	expect(state.car.y).toBeGreaterThan(1);
	await expect(page.locator('[data-status]')).toContainText('Engine flooded');
});

test('a racing water wipeout restarts on the course road across the dirt from the shore', async({page}) => {
	await page.setViewportSize({width: 480,height: 300});
	await boot(page);
	const road = {type: 'road',points: [[0,0,-60],[0,0,-20]],width: 10,shoulder: 2};
	const lake = {type: 'lower',x: 0,z: 20,radius: 20,amount: 5};
	const doc = fixture({history: [[road,lake]],revision: 1});
	Object.assign(doc.landscape.recipe, {spacing: 1,waterLevel: -1});
	Object.assign(doc.settings, {waterLevel: -1,waterChoppiness: 0});
	doc.camera = {position: [0,20,-48],yaw: Math.PI,pitch: -.4};

	doc.course = {
		gates: [
			{role: 'start',kind: 'road',x: 0,y: 0,z: -35,yaw: 0,laps: 1}
			, {role: 'checkpoint',kind: 'road',x: 25,y: 0,z: 42,yaw: 0,number: 1}
		]
	};

	await load(page, doc);
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');
	await canvas(page).focus();
	await page.keyboard.down('w');

	try
	{
		await expect.poll(async() => (await status(page)).race.state).toBe('running');
		await expect.poll(async() => (await status(page)).car.z, {timeout: slow(60_000)}).toBeGreaterThan(0);
		await expect.poll(async() => (await status(page)).car.floodedHold, {timeout: slow(60_000)}).toBe(true);
	}
	finally
	{
		await page.keyboard.up('w');
	}

	const {car,race} = await status(page);
	expect(car.x).toBeCloseTo(0);
	expect(car.z).toBeGreaterThanOrEqual(-60);
	expect(car.z).toBeLessThanOrEqual(-20);
	expect(car.yaw).toBeCloseTo(0);
	expect(car.roadHold).toBeGreaterThan(0);
	expect(race.state).toBe('running');
	expect(race.next.number).toBe(1);
	expect(race.splits).toEqual([]);
});

test('drive the Testarossa from a dry clearing and switch vehicles', async({page}) => {
	test.setTimeout(slow(180_000));
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await page.setViewportSize({width: 900, height: 600});

	await installCarPad(page);

	await boot(page);
	const dry = fixture();
	dry.landscape.recipe.worldSize = 512;
	dry.settings.waterLevel = -4;
	dry.camera = {position: [0,30,0], yaw: Math.PI, pitch: -.4};
	await load(page, dry);
	const cameraWidth = (await settled(page)).renderer.visibleCoverage[0][2];
	const view = canvas(page);

	const mesh = await fs.readFile(
		new URL('../../games/terrain-sandbox/assets/testarossa/mesh.bin.gz', import.meta.url)
	);

	await view.evaluate((element, count) => {
		const gl = element.getContext('webgl2'), draw = gl.drawElements.bind(gl);
		const viewport = gl.viewport.bind(gl);
		const triangle = gl.drawArrays.bind(gl);
		let chartDraw = false;
		element.carDraws = 0;

		gl.viewport = (x, y, w, h) => {
			chartDraw = x === 32 && y === 32;

			if(chartDraw) element.chartSize = [w,h];

			return viewport(x, y, w, h);
		};

		gl.drawArrays = (...args) => {
			if(!chartDraw || element.chartSamples) return triangle(...args);

			const [size] = element.chartSize;

			const pixels = () => {
				const data = new Uint8Array(size*size*4);
				gl.readPixels(32, 32, size, size, gl.RGBA, gl.UNSIGNED_BYTE, data);

				return new Uint32Array(data.buffer);
			};

			const before = pixels();
			triangle(...args);
			const after = pixels(), mid = Math.floor(size/2);

			// The center and four cardinal points get terrain. All four corners keep the driving scene.
			element.chartSamples = [[mid,mid],[mid,3],[mid,size-4],[3,mid],[size-4,mid]
				, [3,3],[3,size-4],[size-4,3],[size-4,size-4]
			].map(([x,y]) => before[y*size+x] !== after[y*size+x]);
		};

		gl.drawElements = (...args) => {
			if(args[1] === count)
			{
				element.carDraws++;

				if(!element.splitFrontSteering)
				{
					const program = gl.getParameter(gl.CURRENT_PROGRAM);
					const location = gl.getUniformLocation(program, 'uWheelAngles');
					const angles = location && gl.getUniform(program, location);
					element.carProgram = program;
					element.splitFrontSteering = angles?.length === 4 && angles[1] < angles[2] && angles[2] < 0;
				}
			}

			return draw(...args);
		};
	}, gunzipSync(mesh).readUInt32LE(4));

	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');
	await expect.poll(() => view.evaluate(element => element.carDraws)).toBeGreaterThan(0);
	await expect.poll(async() => (await status(page)).renderer.visibleCoverage[0]?.[2]).toBeGreaterThan(cameraWidth);
	const map = page.locator('.terrain-flight-map'), dial = page.locator('.terrain-speedometer');
	await expect(map).toBeVisible();
	await expect(dial).toHaveAttribute('aria-label', 'Speedometer, 0 miles per hour, nitrous 100%');
	await expect(page.locator('.terrain-instruments')).toBeHidden();
	const viewport = await page.locator('.terrain-instrument-space').boundingBox();
	const mapBox = await map.boundingBox(), dialBox = await dial.boundingBox();
	const face = await view.evaluate(element => element.chartSize[0]);
	const pad = (mapBox.width-face)/2;
	expect(pad).toBeGreaterThan(20);
	expect(dialBox.width).toBe(face + Math.ceil(face*9/160));

	const diameter = await dial.evaluate((el, size) => {
		const pad = el.width-size, y = pad+Math.floor(size/2);
		const rgba = el.getContext('2d').getImageData(pad, y, size, 1).data;

		return rgba.filter((value, i) => i%4 === 3 && value > 100).length;
	}, face
	);

	expect(diameter).toBe(face);
	expect(mapBox.width).toBe(mapBox.height);
	expect(await view.evaluate(el => el.chartSamples)).toEqual([true,true,true,true,true,false,false,false,false]);

	const outline = await map.evaluate((el, pad) => {
		const ctx = el.getContext('2d'), mid = Math.floor(el.width/2);

		return [[2,2],[el.width-3,el.height-3],[mid,pad+1]].map(([x,y]) => ctx.getImageData(x, y, 1, 1).data[3]);
	}, pad
	);

	expect(outline.slice(0, 2)).toEqual([0,0]);
	expect(outline[2]).toBeGreaterThan(200);
	const fromLeft = mapBox.x + mapBox.width/2 - viewport.x;
	const fromRight = viewport.x + viewport.width - (dialBox.x + dialBox.width - face/2);
	expect(fromLeft).toBeCloseTo(fromRight);
	expect(fromLeft).toBeCloseTo(viewport.y + viewport.height - (mapBox.y + mapBox.height/2));
	expect(fromRight).toBeCloseTo(viewport.y + viewport.height - (dialBox.y + dialBox.height - face/2));

	const statusBox = await page.locator('.terrain-hud').boundingBox();
	const fitsBetween = statusBox.x >= mapBox.x+mapBox.width && statusBox.x+statusBox.width <= dialBox.x;
	const clearsAbove = statusBox.y+statusBox.height <= Math.min(mapBox.y, dialBox.y);
	expect(fitsBetween || clearsAbove).toBe(true);

	const needle = () => dial.evaluate(element => {
		const size = element.width, ctx = element.getContext('2d');
		const pixels = ctx.getImageData(0, 0, size, size).data;
		let cx = 0, cy = 0, count = 0;

		for(let i = 0; i < pixels.length; i += 4)
		{
			if(pixels[i] !== 217 || pixels[i+1] !== 53 || pixels[i+2] !== 46) continue;

			cx += i/4 % size;
			cy += Math.floor(i/4/size);
			count++;
		}

		cx /= count;
		cy /= count;
		let xSum = 0, ySum = 0;

		for(let y = 0; y < size; y++)
		for(let x = 0; x < size; x++)
		{
			const i = 4*(y*size+x);

			if(Math.hypot(x-cx, y-cy) < .13*size || pixels[i] < 200 || pixels[i+1] > 90) continue;

			xSum += x-cx;
			ySum += y-cy;
		}

		return (Math.atan2(ySum, xSum) + 2*Math.PI) % (2*Math.PI);
	});

	expect(await needle()).toBeCloseTo(.75*Math.PI, 1);
	const parkedCarDial = await dial.evaluate(element => element.toDataURL());
	await expect(control(page, 'car')).toBeHidden();
	await expect(control(page, 'fly')).toBeVisible();
	await view.focus();
	await page.keyboard.press('m');
	await expect(map).toBeHidden();
	await expect(dial).toBeVisible();

	const setButton = (n, on) => page.evaluate(([n,on]) => window.testCarButton(n, on), [n,on]);
	await setButton(10, true);
	await expect.poll(async() => (await status(page)).carWideMap).toBe(true);
	await expect(map).toBeVisible();
	await setButton(10, false);
	await setButton(13, true);
	await expect.poll(async() => (await status(page)).carWideMap).toBe(false);
	await expect(map).toBeVisible();
	expect((await status(page)).mode).toBe('car');
	await setButton(13, false);
	await page.keyboard.press('n');
	await expect.poll(async() => (await status(page)).carWideMap).toBe(true);
	await setButton(10, true);
	await expect.poll(async() => (await status(page)).carWideMap).toBe(false);
	await expect(map).toBeVisible();
	await setButton(10, false);

	await dial.evaluate(element => {
		const ctx = element.getContext('2d'), arc = ctx.arc.bind(ctx);
		let previous = 100;
		element.fractionalCharge = {draining: false, filling: false};

		ctx.arc = (...args) => {
			if(ctx.strokeStyle === '#caff18' && args[2] === 85)
			{
				const percent = 100 * (args[4] - args[3]) / (Math.PI * 2/3);

				if(Math.abs(percent - Math.round(percent)) > 1e-6)
				{
					if(percent < previous) element.fractionalCharge.draining = true;
					else if(percent > previous) element.fractionalCharge.filling = true;
				}

				previous = percent;
			}

			return arc(...args);
		};
	});

	const chargeMotion = () => dial.evaluate(element => element.fractionalCharge);

	const renderedFov = () => view.evaluate(element => {
		const gl = element.getContext('webgl2'), program = element.carProgram;
		const matrix = gl.getUniform(program, gl.getUniformLocation(program, 'uViewProjection'));

		return 2 * Math.atan(1 / Math.hypot(matrix[1], matrix[5], matrix[9])) * 180 / Math.PI;
	});

	expect(await renderedFov()).toBeCloseTo(60, 3);
	await page.keyboard.down('w');
	await expect.poll(renderedFov, {timeout: slow(30_000)}).toBeGreaterThan(66.5);
	expect((await status(page)).car.nitrous).toBe(1);

	await page.keyboard.down('d');
	await setButton(4, true);
	await expect.poll(async() => (await status(page)).car.nitrous).toBeLessThan(.99);
	await expect(dial).toHaveAttribute('aria-label', /nitrous \d{1,2}%/);
	await expect.poll(renderedFov, {timeout: slow(30_000)}).toBeGreaterThan(74);

	await setButton(4, false);
	await expect.poll(chargeMotion).toEqual({draining: true, filling: true});
	expect(await renderedFov()).toBeGreaterThan(72.5);
	await expect.poll(async() => (await status(page)).car.x).toBeLessThan(-.2);
	await expect.poll(needle).toBeGreaterThan(.75*Math.PI + .15);
	await expect.poll(() => view.evaluate(element => element.splitFrontSteering)).toBe(true);

	await page.keyboard.up('d');
	await page.keyboard.up('w');
	await page.keyboard.down('s');
	await expect.poll(renderedFov, {timeout: slow(30_000)}).toBeLessThan(67.2);
	await page.keyboard.up('s');

	const beforeRestore = await view.evaluate(element => element.carDraws);
	await restoreContext(page);
	await expect.poll(() => view.evaluate(element => element.carDraws)).toBeGreaterThan(beforeRestore);
	expect(await view.evaluate(element => element.getContext('webgl2').getError())).toBe(0);

	await view.focus();
	await setButton(8, true);
	await setButton(13, true);
	await expect.poll(async() => (await status(page)).mode).toBe('fly');
	await setButton(13, false);
	await setButton(8, false);
	await expect(map).toBeHidden();
	await expect(dial).toBeHidden();
	await expect.poll(async() => (await status(page)).renderer.visibleCoverage[0]?.[2]).toBe(cameraWidth);

	await page.keyboard.press('c');
	await expect.poll(async() => (await status(page)).mode).toBe('car');
	await (await field(page, '[data-value="waterLevel"]')).fill('10');
	await expect.poll(async() => (await status(page)).mode).toBe('fly');
	await press(page, 'craft');
	await expect.poll(async() => (await status(page)).mode).toBe('craft');
	await expect(dial).toBeVisible();
	await expect(dial).toHaveAttribute('aria-label', 'Speedometer, 0 miles per hour');
	// Switching vehicles at the same viewport size must repaint the speed markings.
	expect(await dial.evaluate((element, car) => element.toDataURL() === car, parkedCarDial)).toBe(false);
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).message).toContain('No dry');
	expect((await status(page)).mode).toBe('craft');
	expect(errors).toEqual([]);
});

test('the Testarossa lights its lamps and the page keeps the headlight switch', async({page}) => {
	test.setTimeout(slow(180_000));
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await boot(page);

	const dry = fixture();
	Object.assign(dry.landscape.recipe, {worldSize: 512});
	dry.settings.waterLevel = -4;
	dry.camera = {position: [0,30,0], yaw: Math.PI, pitch: -.4};
	await load(page, dry);
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');

	await canvas(page).focus();
	await page.keyboard.down('w');
	await expect.poll(async() => (await status(page)).car.speed, {timeout: slow(60_000)}).toBeGreaterThan(12);
	await page.keyboard.up('w');
	await page.keyboard.down('s');

	const braking = async() => {
		const {car, lamps} = await status(page);

		return car.braking && !car.reversing && lamps.brake;
	};

	await expect.poll(braking, {intervals: [100], timeout: slow(60_000)}).toBe(1);
	await expect.poll(async() => (await status(page)).car.reversing, {timeout: slow(60_000)}).toBe(true);
	await page.keyboard.up('s');

	const headlights = page.locator('.terrain-sandbox [data-value="headlights"]');
	await expect(headlights).toHaveValue('auto');
	await page.keyboard.press('l');
	await expect.poll(async() => (await status(page)).headlights).toBe('on');
	await expect(headlights).toHaveValue('on');
	expect((await status(page)).message).toBe('Headlights on.');
	await expect.poll(async() => (await status(page)).lamps.pods, {timeout: slow(60_000)}).toBe(1);
	// By day the beams keep their physical brightness, so each open headlamp is already a spot light.
	await expect.poll(async() => (await status(page)).renderer.spotLights, {timeout: slow(30_000)}).toBe(2);
	expect(await page.evaluate(() => JSON.parse(localStorage.getItem('terrain-sandbox.car')).headlights)).toBe('on');

	// After sunset they stay the same two lights; only the night gain changes.
	await page.locator('.terrain-sandbox [data-value="elevation"]').evaluate(element => {
		element.value = -12;
		element.dispatchEvent(new Event('input', {bubbles: true}));
	});

	await expect.poll(async() => (await status(page)).renderer.spotLights, {timeout: slow(30_000)}).toBe(2);

	// While paused, the switch opens and closes the pods at once.
	await page.keyboard.press('p');
	await expect.poll(async() => (await status(page)).paused).toBe(true);

	const lit = async() => {
		const {paused, headlights: setting, lamps, renderer} = await status(page);

		return [paused, setting, lamps.headlamps, lamps.pods, renderer.spotLights];
	};

	await page.keyboard.press('l');
	await expect.poll(lit).toEqual([true, 'off', 0, 0, 0]);
	await page.keyboard.press('l');
	await expect.poll(lit).toEqual([true, 'auto', 1, 1, 2]);
	await page.keyboard.press('l');
	await expect.poll(lit).toEqual([true, 'on', 1, 1, 2]);
	await page.keyboard.press('p');
	await expect.poll(async() => (await status(page)).paused).toBe(false);
	await expect(headlights).toHaveValue('on');

	await page.reload();
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	await expect.poll(async() => (await status(page)).headlights).toBe('on');
	await expect(headlights).toHaveValue('on');
	expect((await status(page)).message).not.toContain('Headlights');
	expect((await status(page)).renderer.spotLights).toBe(0);
	expect(errors).toEqual([]);
});

test('both taillights brighten visibly in daylight for running lights and braking', async({page}) => {
	await page.setViewportSize({width: 820, height: 510});
	await page.goto('/games/terrain-sandbox/');
	const view = canvas(page);
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});

	const dry = fixture();
	Object.assign(dry.landscape.recipe, {worldSize: 256, spacing: 2});
	Object.assign(dry.settings, {waterLevel: -10, elevation: 30, azimuth: 180, clock: false});
	dry.camera = {position: [0,15,0], yaw: Math.PI, pitch: -.3};
	await load(page, dry);
	await view.evaluate(el => el.terrainSandboxDebug.action({type: 'car'}));
	await expect.poll(async() => (await status(page)).mode).toBe('car');

	// The soundtrack's credit appears over the lower half of the car for a few seconds after the first input.
	await page.addStyleTag({
		content: '.terrain-panel, .terrain-hud, .terrain-control-hints, .terrain-credit-space, .terrain-speedometer'
			+ ' { visibility: hidden !important; }'
	});

	async function rearLights(headlights, brake)
	{
		await view.evaluate((el, settings) => {
			el.terrainSandboxDebug.keys({Space: settings.brake});
			el.terrainSandboxDebug.values({headlights: settings.headlights});
		}, {headlights, brake});

		await expect.poll(async() => {
			const {lamps} = await status(page);

			return [lamps.headlamps, lamps.brake];
		}).toEqual([Number(headlights === 'on'), Number(brake)]);

		return PNG.sync.read(await page.screenshot({scale: 'css'}));
	}

	const dark = await rearLights('off', false);
	const running = await rearLights('on', false);
	const braking = await rearLights('on', true);

	// Compare each rear strip on the stationary car. Isolated bright lens pixels can disappear behind the grille.
	// The strips lie between rows 358 and 370 at this size; the band leaves room either side.
	for(const [before, after] of [[dark, running], [running, braking]])
	for(const left of [330, 440])
	{
		let brighter = 0;

		for(let y = 350; y < 380; ++y)
		for(let x = left; x < left + 50; ++x)
		{
			const i = 4 * (y * after.width + x);

			if(after.data[i] - before.data[i] > 15) ++brighter;
		}

		expect(brighter).toBeGreaterThan(60);
	}
});

test('brake and reverse lamps are distinct on both sides of every car in direct sun', async({page}) => {
	test.setTimeout(slow(120_000));
	await page.setViewportSize({width: 960, height: 540});
	await page.goto('/games/terrain-sandbox/');
	const view = canvas(page);
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});

	// Replay the same pose and exposure so only the bulbs change between screenshots.
	const dry = fixture();
	Object.assign(dry.settings, {waterLevel: -10, clock: false});
	const camera = [0,3.9,-8.3, Math.PI,-.23,0,.96];
	const body = [0,1.4,0, ...Array(19).fill(0)];
	const suspension = [0,0,0,0];
	const states = [[0,0,0], [1,0,0], [0,1,0], [0,0,1], [1,0,1], [0,0,0]];

	// World 0, car mode, external view, stationary clock, sun behind the camera.
	const pose = [0,1,0,0,180,35, ...camera, ...body, ...suspension];
	const floats = states.flatMap(([brake, reverse, lamps], time) => [time, ...pose, brake, reverse, lamps, lamps]);

	const bytes = Buffer.alloc(floats.length * 4);
	floats.forEach((value, index) => bytes.writeFloatLE(value, index * 4));
	const demo = {format: 'terrain-sandbox-demo', version: 2, worlds: [dry], samples: bytes.toString('base64')};

	await page.locator('[data-demo-file]').setInputFiles({
		name: 'daylight-lamps.json'
		, mimeType: 'application/json'
		, buffer: Buffer.from(JSON.stringify(demo))
	});

	await expect.poll(async() => (await status(page)).mode).toBe('car');

	await page.addStyleTag({
		content: '.terrain-panel,.terrain-hud,.terrain-control-hints,.terrain-credit-space,.terrain-speedometer'
			+ ' {visibility:hidden!important}'
	});

	const catalog = page.locator('[data-car-model] option');
	const models = await catalog.evaluateAll(options => options.map(option => option.value));
	expect(models).toContain('testarossa');

	for(const model of models)
	{
		await view.evaluate((el, carModel) => el.terrainSandboxDebug.values({carModel}), model);
		const frames = [];

		for(let seconds = 0; seconds < 5; ++seconds)
		{
			await view.evaluate(
				(el, time) => el.terrainSandboxDebug.action({type: 'demo-seek', seconds: time})
				, seconds
			);

			await expect.poll(async() => {
				const s = await status(page);

				return [s.carModel, s.demo.playhead];
			}).toEqual([model, seconds]);

			frames.push(PNG.sync.read(await page.screenshot({scale: 'css'})));
		}

		const [off, brake, reverse, running, runningBrake] = frames;

		const comparisons = [[off, brake, 'brake'], [running, runningBrake, 'brake'], [off, reverse, 'reverse']];

		for(const [before, after, signal] of comparisons)
		for(const left of [400, 480])
		{
			let bright = 0;

			for(let y = 270; y < 365; ++y)
			for(let x = left; x < left + 80; ++x)
			{
				const i = 4 * (y * after.width + x);
				const [r, g, b] = after.data.subarray(i, i + 3);
				const dr = r - before.data[i], dg = g - before.data[i + 1], db = b - before.data[i + 2];
				const white = Math.min(r, g, b) > 195 && Math.min(dr, dg, db) > 45;
				const red = r - g > 65 && Math.max(dr, dg) > 45;

				if(signal === 'reverse' ? white : red) ++bright;
			}

			expect(bright, model + ' ' + signal + (left === 400 ? ' left' : ' right')).toBeGreaterThan(20);
		}
	}
});

test.describe('on a touchscreen', () => {
	test.use({hasTouch: true, viewport: {width: 390, height: 844}});

	test('a finger drags to look, taps to use the tool, and reads a touch hint', async({page}) => {
		await page.goto('/games/terrain-sandbox/');
		await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
		await (await field(page, '[data-tool-pick="raise"]')).click();
		await page.locator('.terrain-panel > summary').click();
		const box = await canvas(page).boundingBox();
		const x = box.x + box.width / 2, y = box.y + box.height * .6;
		const cdp = await page.context().newCDPSession(page);

		const touch = (type, points) => cdp.send('Input.dispatchTouchEvent', {type, touchPoints: points});

		const before = await status(page);

		await touch('touchStart', [{x, y}]);

		for(let step = 1; step <= 6; step++) await touch('touchMove', [{x: x + step * 20, y}]);

		await touch('touchEnd', []);
		await expect.poll(async() => (await status(page)).camera.yaw).not.toBe(before.camera.yaw);
		expect((await status(page)).revision).toBe(before.revision);
		await expect.poll(async() => (await status(page)).inputTheme).toBe('touch');
		expect((await status(page)).hint).toEqual(['Drag to look', 'Tap the ground to use the tool']);

		await touch('touchStart', [{x, y}]);
		await touch('touchEnd', []);

		const revised = async() => (await status(page)).revision;

		await expect.poll(revised, {timeout: slow(90_000)}).toBeGreaterThan(before.revision);
	});
});

test('the default canyon lets all four wheels leave the ground and touch down again', async({page}) => {
	// The drive to the jump takes the same game time on any machine, and the game advances a tenth of a second for
	// each frame it draws. In software on two cores that came to between nine and more than sixteen minutes.
	test.setTimeout(slow(180_000));
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await page.setViewportSize({width: 672,height: 420});
	await page.goto('/games/terrain-sandbox/');
	const view = canvas(page);
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60000)});

	await (await field(page, '[name="preset"]')).selectOption('canyon');
	await press(page, 'generate');
	await expect.poll(async() => (await status(page)).recipe.preset).toBe('canyon');
	await press(page, 'car');
	await expect.poll(async() => (await status(page)).mode).toBe('car');

	await view.evaluate(el => {
		const gl = el.getContext('webgl2');
		const use = gl.useProgram.bind(gl), draw = gl.drawElements.bind(gl), strip = gl.drawArraysInstanced.bind(gl);
		const locations = new Map();
		let program = null;
		el.suspensionDraw = {drooped: false,compressed: false,terrainShadow: false};

		gl.useProgram = next => {
			program = next;

			if(next && !locations.has(next))
			locations.set(next, {
				travel: gl.getUniformLocation(next, 'uWheelTravel')
				, shade: gl.getUniformLocation(next, 'uShade')
			});

			return use(next);
		};

		gl.drawArraysInstanced = (...args) => {
			if(locations.get(program)?.shade && args[0] === gl.TRIANGLE_STRIP && args[3] > 0)
				el.suspensionDraw.terrainShadow = true;

			return strip(...args);
		};

		gl.drawElements = (...args) => {
			const location = locations.get(program)?.travel;

			if(location)
			{
				const travel = gl.getUniform(program, location);
				el.suspensionDraw.drooped ||= travel.every(v => v < -.12);
				el.suspensionDraw.compressed ||= travel.some(v => v > .04);
			}

			return draw(...args);
		};

		new MutationObserver(() => {
			if(el.landedCar) return;

			const {car, camera} = JSON.parse(el.dataset.terrainSandbox);

			if(car?.motion === 'airborne' && car.wheelContacts === 0)
			{
				el.airborneCar ??= car;
				const [x,y,z] = camera.position;
				const focus = Math.atan2(car.y+.65-y, Math.hypot(car.x-x, car.z-z));
				const frameY = Math.tan(focus-camera.pitch)/Math.tan(camera.fov/2);
				el.airborneFrameError = Math.max(el.airborneFrameError ?? 0, Math.abs(frameY));
			}

			if(el.airborneCar && car?.wheelContacts === 4) el.landedCar = car;
		}).observe(el, {attributes: true,attributeFilter: ['data-terrain-sandbox']});
	});

	await view.focus();
	await page.keyboard.down('w');
	await expect.poll(() => view.evaluate(el => !!el.landedCar), {timeout: slow(90000)}).toBe(true);
	await page.keyboard.up('w');

	const {airborneCar, landedCar, suspensionDraw, airborneFrameError, glError} = await view.evaluate(el => ({
		airborneCar: el.airborneCar
		, landedCar: el.landedCar
		, suspensionDraw: el.suspensionDraw
		, airborneFrameError: el.airborneFrameError
		, glError: el.getContext('webgl2').getError()
	}));

	expect(landedCar.z).toBeGreaterThan(airborneCar.z);
	expect(landedCar.recoveries).toBe(0);
	expect(suspensionDraw).toEqual({drooped: true,compressed: true,terrainShadow: true});
	expect(airborneFrameError).toBeLessThan(.51);
	expect(glError).toBe(0);
	expect(errors).toEqual([]);
});

test('circuit search controls preserve automatic minima and convert editor units', async({page}) => {
	await page.setViewportSize({width: 800,height: 600});
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	await press(page, 'pause');
	const lap = await field(page, '[data-value="circuitMinLap"]');

	const area = page.getByLabel('Minimum feature area');
	const grade = page.getByLabel('Grade preference');
	const radius = page.getByLabel('Minimum turn radius');
	const start = page.getByLabel('Start elevation');
	const tolerance = page.getByLabel('Elevation tolerance');
	const depth = page.getByLabel('Maximum causeway depth');
	const causeways = page.getByLabel('Allow causeways');

	const relief = page.getByLabel('Minimum feature height difference');
	await expect(lap).toHaveValue('');
	await expect(lap).toHaveAttribute('placeholder', '1.86');
	await expect(area).toHaveAttribute('placeholder', '197.68');
	await expect(lap).toHaveAccessibleDescription('Default 1.86 mi (regional), then 0.12 mi (local)');
	await expect(area).toHaveAccessibleDescription('Default 197.68 acres (regional), then 0.25 acres (local)');

	await expect(grade).toHaveValue('32');
	await expect(radius).toHaveValue('19.69');
	await expect(depth).toHaveValue('98.43');
	await expect(tolerance).toHaveValue('1.64');
	await expect(tolerance).toBeDisabled();
	await expect(depth).toBeDisabled();

	await relief.fill('-400');
	await expect(lap).toHaveAttribute('placeholder', '1.12');
	await expect(area).toHaveAttribute('placeholder', '44.48');
	await relief.fill('100');
	await expect(lap).toHaveAttribute('placeholder', '0.12');
	await expect(area).toHaveAttribute('placeholder', '0.25');

	await lap.fill('3');
	await area.fill('100');
	await grade.fill('64');
	await radius.fill('40');
	await start.fill('200');
	await tolerance.fill('5');
	await causeways.check();

	await expect(lap).toHaveValue('3');
	await expect(lap).toHaveAccessibleDescription('Default 0.25 mi (local), then 1.86 mi (regional)');
	await expect(radius).toHaveAccessibleDescription('Default 19.69 ft');
	await depth.fill('0');

	await expect.poll(async() => (await status(page)).settings).toMatchObject({
		circuitMinLap: 4828.032
		, circuitMinArea: 404685.64224
		, circuitGradePreference: 16
		, circuitTurnRadius: 12.192
		, circuitStartTolerance: 1.524
		, circuitCausewayDepth: 0
	});

	await lap.fill('');
	await area.fill('');
	await start.fill('');
	await causeways.uncheck();
	await expect(tolerance).toBeDisabled();
	await expect(depth).toBeDisabled();

	await expect.poll(async() => (await status(page)).settings).toMatchObject({
		circuitMinLap: null
		, circuitMinArea: null
		, circuitStartHeight: null
	});

	await load(page, fixture());
	await expect(lap).toHaveAccessibleDescription('Default 0.11 mi (local)');
	await expect(area).toHaveAccessibleDescription('Default 0.06 acres (local)');
});

test('Arctic Meltwater can place an editable causeway circuit at its original water level', async({page}) => {
	test.setTimeout(slow(480_000));
	await page.setViewportSize({width: 672, height: 420});
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});

	await (await field(page, '[name="preset"]')).selectOption('arctic-meltwater');
	await (await field(page, '[data-value="quality"]')).selectOption('0.5');
	await press(page, 'generate');
	await expect.poll(async() => (await status(page)).recipe.preset).toBe('arctic-meltwater');
	await press(page, 'pause');
	const water = (await status(page)).settings.waterLevel;

	await labPage(page, 'Circuit');
	const causeways = page.getByRole('checkbox', {name: 'Allow causeways'});

	await expect(causeways).not.toBeChecked();
	await causeways.check();
	await control(page, 'circuit-find').click();
	await expect(control(page, 'circuit-cancel')).toBeVisible();
	await control(page, 'circuit-cancel').click();
	await expect.poll(async() => (await status(page)).circuit).toMatchObject({searching: false, preview: false});
	await control(page, 'circuit-find').click();
	await expect.poll(async() => (await status(page)).circuit.preview, {timeout: slow(340_000)}).toBe(true);

	const preview = await status(page);
	expect(preview.revision).toBe(0);

	await control(page, 'circuit-dry').click();
	await expect.poll(async() => (await status(page)).circuit.active, {timeout: slow(80_000)}).toBe('dry');
	const applied = await status(page);

	expect(applied.settings.waterLevel).toBe(water);
	expect(applied.settings.circuitCauseways).toBe(true);

	expect(applied.course.gates).toHaveLength(preview.circuit.gates.length);
	expect(applied.course.gates.length).toBeGreaterThan(1);
	expect(applied.course.gates.length).toBeLessThanOrEqual(Math.max(3, Math.round(applied.circuit.length/1609.344)));

	await labPage(page, 'Roads');
	await expect(page.locator('[data-road-layer] > summary').nth(1)).toContainText(/Road/i);
});

test('preview, apply and switch between dry and flooded canyon circuits', async({page}) => {
	test.setTimeout(slow(330_000));
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await page.setViewportSize({width: 672,height: 420});
	await page.goto('/games/terrain-sandbox/');
	const view = canvas(page);
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});

	await (await field(page, '[name="preset"]')).selectOption('canyon');
	await (await field(page, '[data-value="quality"]')).selectOption('0.5');
	await press(page, 'generate');
	await expect.poll(async() => (await status(page)).recipe.preset).toBe('canyon');

	await press(page, 'pause');
	await labPage(page, 'Circuit');
	await page.getByLabel('Minimum feature height difference').fill(String(200/.3048));
	await page.getByLabel('Start elevation').fill(String(-360/.3048));
	await control(page, 'circuit-find').click();
	await expect.poll(async() => (await status(page)).circuit.preview, {timeout: slow(140_000)}).toBe(true);

	const preview = await status(page);
	expect(preview.course.gates).toHaveLength(0);
	expect(preview.circuit.length).toBeGreaterThan(12_000);
	expect(preview.circuit.gates).toHaveLength(11);
	expect(preview.circuit.featureArea).toBeGreaterThan(10_000_000);
	expect(preview.circuit.heightDifference).toBeGreaterThanOrEqual(200);
	expect(Math.abs(preview.circuit.startHeight + 360)).toBeLessThanOrEqual(.5);
	expect(preview.revision).toBe(0);
	await expect(page.getByRole('img', {name: 'Circuit route and gates'})).toBeVisible();

	// The preview's sections are roads, so the Circuit page links to the road editor, which lists them.
	await page.getByRole('button', {name: 'open the road editor'}).click();
	await expect(page.locator('.terrain-sandbox [data-tab="roads"]')).toHaveAttribute('aria-selected', 'true');
	const sections = page.locator('[data-road-layers]');
	await expect(sections.locator('[data-road-layer="-1"]')).toHaveAttribute('open', '');
	// The editor lists the roads a few at a time, so wait for the second section before counting.
	await expect(sections.locator('[data-road-layer="-2"]')).toBeAttached();
	const options = await sections.locator('[data-road-layer] > summary').allTextContents();
	const counts = options.filter(s => s.startsWith('Circuit section')).map(s => Number(/(\d+) points/.exec(s)[1]));
	expect(counts.reduce((a, b) => a+b, 0)).toBeLessThan(253); // This lap previously displayed 506 points.
	const controls = page.locator('[data-road-point] option');
	await expect(controls).toHaveCount(counts[0]);
	await sections.locator('[data-road-layer="-2"] > summary').click();
	await expect(controls).toHaveCount(counts[1]);

	await press(page, 'circuit-dry');

	await expect.poll(
		() => view.evaluate(
			element => element.terrainSandboxDebug.state.circuit.active
			, undefined
			, {timeout: slow(45_000)}
		)
		, {timeout: slow(75_000)}
	).toBe('dry');

	const dry = await status(page);
	expect(dry.revision).toBe(1);
	expect(dry.course.gates).toHaveLength(preview.circuit.gates.length);
	await labPage(page, 'Roads');
	await expect(sections.locator('[data-road-layer="1"]')).toHaveAttribute('open', '');
	await expect(controls).toHaveCount(counts[1]);


	expect(
		dry.course.gates.every(
			gate => gate.kind === 'road' && gate.width >= 37 && gate.width < 40
				&& gate.height === 2 * dry.gateSizes.road.height
		)
	).toBe(true);

	// Moving the clipmap over this road must not transfer height or paint samples from PHP.
	await expect.poll(async() => (await status(page)).renderer.roadTextureBytes).toBeGreaterThan(0);
	const start = await status(page);
	await view.evaluate(el => el.terrainSandboxDebug.keys({KeyW: true}));

	try
	{
		await expect.poll(async() => {
			const {camera} = await status(page);

			return Math.hypot(camera.position[0]-start.camera.position[0], camera.position[2]-start.camera.position[2]);
		}).toBeGreaterThan(12);
	}
	finally
	{
		await view.evaluate(el => el.terrainSandboxDebug.keys({}));
	}

	const moved = await status(page);
	expect(moved.renderer.heightTexelsWritten).toBeGreaterThan(start.renderer.heightTexelsWritten);
	expect(moved.renderer.editUploadBytes).toBe(start.renderer.editUploadBytes);

	// Start the CPU, then freeze and reset it to inspect its grid position before it accelerates again.
	const demo = await field(page, '.terrain-sandbox [data-action="cpu-demo"]');
	await expect(demo).toHaveText('Watch CPU racer');
	await demo.click();
	await expect(demo).toHaveText('Stop CPU demo');
	await expect.poll(async() => (await status(page)).car?.speed ?? 0).toBeGreaterThan(3);

	await view.focus();
	await page.keyboard.press('p');
	await expect.poll(async() => (await status(page)).paused).toBe(true);
	const rolling = await status(page);
	await page.keyboard.press('r');
	await expect.poll(async() => (await status(page)).car.speed).toBe(0);

	const restarted = await status(page);
	expect(restarted.race.state).toBe('idle');
	expect(Math.hypot(rolling.car.x-restarted.car.x, rolling.car.z-restarted.car.z)).toBeGreaterThan(.25);
	const line = restarted.course.gates.find(gate => gate.role === 'start');
	const behind = (line.x-restarted.car.x)*Math.sin(line.yaw) + (line.z-restarted.car.z)*Math.cos(line.yaw);
	expect(behind).toBeGreaterThan(1);
	expect(behind).toBeLessThanOrEqual(21);
	expect(restarted.car.speed).toBe(0);
	expect(restarted.race.splits).toEqual([]);

	await demo.click();
	await expect.poll(async() => (await status(page)).mode).toBe('fly');

	await press(page, 'circuit-flooded');
	await expect.poll(async() => (await status(page)).circuit.active).toBe('flooded');
	await labPage(page, 'Race');
	await expect(demo).toBeHidden();
	const flooded = await status(page);
	expect(flooded.revision).toBe(1);
	expect(flooded.course.gates.every(gate => gate.kind === 'water')).toBe(true);
	expect(flooded.settings.waterLevel).toBe(preview.circuit.floodedLevel);

	expect(flooded.course.gates).toHaveLength(dry.course.gates.length);

	flooded.course.gates.forEach(({x,z,yaw}, i) => {
		const road = dry.course.gates[i];
		expect(yaw).toBe(road.yaw);
		expect((x-road.x)*Math.sin(yaw)+(z-road.z)*Math.cos(yaw)).toBeCloseTo(0, 8);
	});

	await labPage(page, 'Circuit');
	await page.getByLabel('Start elevation').fill('');
	await expect.poll(async() => (await status(page)).settings.circuitStartHeight).toBeNull();

	await press(page, 'craft');
	await expect.poll(async() => (await status(page)).mode).toBe('craft');
	await expect(page.locator('.terrain-speedometer')).toBeVisible();
	const map = page.getByRole('img', {name: 'Heading-up terrain elevation map'});
	await expect(map).toBeVisible();
	await page.locator('.terrain-panel[open] > summary').click();
	await expect.poll(() => map.evaluate(el => el.width)).toBeGreaterThan(120);

	const sizes = await map.evaluate(el => {
		const padding = parseFloat(getComputedStyle(el).getPropertyValue('--chart-padding'));
		const speedometer = el.closest('.terrain-sandbox').querySelector('.terrain-speedometer');

		return [el.getBoundingClientRect().width - 2*padding, speedometer.getBoundingClientRect().width];
	});

	expect(sizes[0]).toBe(sizes[1]);
	await canvas(page).evaluate(el => el.terrainSandboxDebug.action('pad-down'));
	await expect.poll(async() => (await status(page)).carWideMap).toBe(true);
	expect((await status(page)).mode).toBe('craft');

	await expect.poll(() => map.evaluate(element => {
		const colors = element.getContext('2d').getImageData(0, 0, element.width, element.height).data;
		let left = Infinity, right = -Infinity;

		for(let i = 0; i < colors.length; i += 4)
			if(colors[i] === 255 && colors[i+1] === 210 && colors[i+2] === 114 && colors[i+3] > 200)
			{
				const x = (i/4)%element.width;
				left = Math.min(left, x);
				right = Math.max(right, x);
			}

		return right-left;
	})).toBeGreaterThan(12);

	expect(errors).toEqual([]);
});

test('a rollover settles on the roof before the Testarossa recovers', async({page}) => {
	test.setTimeout(slow(360_000));
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await page.setViewportSize({width: 400, height: 280});
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});

	const fixture = fileURLToPath(new URL('./fixtures/rollover.php', import.meta.url));
	const buffer = execFileSync('php', [fixture]);
	await page.locator('[data-demo-file]').setInputFiles({name: 'rollover.json', mimeType: 'application/json', buffer});
	await expect.poll(async() => (await status(page)).demo.available).toBe(true);
	await canvas(page).evaluate(el => el.terrainSandboxDebug.action({type: 'demo-seek', seconds: 0}));
	await expect.poll(async() => (await status(page)).demo.playhead).toBe(0);
	await canvas(page).evaluate(el => el.terrainSandboxDebug.action('demo-take-control'));
	await expect.poll(async() => (await status(page)).car?.motion).toBe('tumbling');
	await expect.poll(async() => (await status(page)).car.motion, {timeout: slow(120000)}).toBe('overturned');
	const landed = (await status(page)).car;
	expect(Math.cos(landed.pitch)*Math.cos(landed.roll)).toBeLessThan(-.8);

	await expect.poll(async() => (await status(page)).car.recoveries, {timeout: slow(60000)}).toBe(1);
	const righted = (await status(page)).car;
	expect(righted.motion).toBe('driving');
	expect(Math.hypot(righted.x-landed.x, righted.z-landed.z)).toBeLessThan(.1);
	expect(Math.abs(righted.roll)+Math.abs(righted.pitch)).toBeLessThan(.1);
	expect(errors).toEqual([]);
});

test('terrain without a mesh worker still renders and settles', async({page}) => {
	await page.addInitScript(() => {

		window.Worker = class extends Worker {

			constructor(url, options) {
				if(options?.name === 'terrain-patch-mesher') throw Error('Worker disabled for test');

				super(url, options);
			}
		};
	});

	await boot(page);
	expect((await settled(page)).renderer.visible).toBeGreaterThan(0);
});

test('atmospheric layers tint the scene, retain edits and settle while paused', async({page}) => {
	const errors = [];
	page.on('pageerror', e => errors.push(e.message));
	await boot(page);
	await settled(page);

	await labPage(page, 'Sky');
	const add = page.getByRole('button', {name: 'Add atmosphere layer',exact: true});
	const preset = page.getByRole('button', {name: 'Use preset layers',exact: true});
	const groups = page.locator('[data-air-list] fieldset');
	await add.click();
	await expect.poll(async() => (await status(page)).atmosphereLayers.length).toBe(1);

	const first = groups.nth(0);
	await expect(first.getByLabel('Top (ft above sea level)')).toHaveValue('3000');
	const density = first.getByLabel('Density per mile');
	await expect(density).toHaveValue('0.3');
	await density.press('ArrowUp');
	await expect(density).toHaveValue('0.301');

	await first.getByLabel('Layer name').fill('Sea mist');
	await first.getByLabel('Layer name').press('Tab');
	await first.getByLabel('Scattered light').fill('#6688aa');
	await first.getByLabel('Base (ft above sea level)', {exact: true}).fill('-1250');
	await first.getByLabel('Base (ft above sea level)', {exact: true}).press('Tab');
	await first.getByLabel('Top (ft above sea level)', {exact: true}).fill('-450');
	await first.getByLabel('Top (ft above sea level)', {exact: true}).press('Tab');
	await first.getByLabel('Density per mile').fill('0.6437376');
	await first.getByLabel('Density per mile').press('Tab');

	await expect.poll(async() => (await status(page)).atmosphereLayers[0]).toMatchObject({
		name: 'Sea mist'
		, color: '#6688aa'
		, bottom: -381
		, top: -137.16
		, density: .4
		, enabled: true
	});

	await add.click();
	await expect.poll(async() => (await status(page)).atmosphereLayers.length).toBe(2);
	await groups.nth(1).getByLabel('Visible').uncheck();
	await expect.poll(async() => (await status(page)).atmosphereLayers[1].enabled).toBe(false);
	const stable = await settled(page);
	await page.waitForTimeout(500);
	expect((await status(page)).renderer.frames).toBe(stable.renderer.frames);

	const saved = await save(page);
	expect(saved.atmosphereLayers).toEqual(stable.atmosphereLayers);
	expect(saved.atmosphereOrigin).toBe('authored');
	await load(page, fixture());
	await expect(groups).toHaveCount(0);
	await load(page, saved);

	await labPage(page, 'Sky');
	await expect(first.getByLabel('Layer name')).toHaveValue('Sea mist');
	await expect(groups.nth(1).getByLabel('Visible')).not.toBeChecked();
	await first.getByRole('button', {name: 'Remove atmosphere layer'}).click();
	await expect.poll(async() => (await status(page)).atmosphereLayers.length).toBe(1);
	await preset.click();
	await expect(first.getByLabel('Layer name')).toHaveValue('Sea spray');
	await expect(preset).toBeDisabled();

	await (await field(page, '[name="preset"]')).selectOption('arctic-meltwater');
	await press(page, 'generate');
	await labPage(page, 'Sky');
	await expect(first.getByLabel('Layer name')).toHaveValue('Ice haze');
	await first.getByLabel('Visible').uncheck();
	await expect(preset).toBeEnabled();
	expect(errors).toEqual([]);
});

test('terrain controls preserve input focus and return paused rendering to idle', async({page}) => {
	test.setTimeout(slow(240_000));
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await boot(page);
	let now = await settled(page);

	const frame = now.renderer.frames;
	const time = now.time;
	expect(now.generationBudgetMs).toBe(8);
	await page.waitForTimeout(1200);
	now = await status(page);
	expect(now.renderer.frames).toBe(frame);
	expect(now.time).toBe(time);

	const idleUpdates = await canvas(page).evaluate(async element => {
		let updates = 0;
		const observer = new MutationObserver(records => { updates += records.length; });

		observer.observe(element, {attributes: true, attributeFilter: ['data-terrain-sandbox']});
		await new Promise(resolve => setTimeout(resolve, 600));
		observer.disconnect();

		return updates;
	});

	expect(idleUpdates).toBe(0);

	// A water edit redraws a paused scene and is included in the portable save.
	await (await field(page, '[data-value="waterColor"]')).fill('#147083');
	await expect.poll(async() => (await status(page)).settings.waterColor).toBe('#147083');
	const waterEdit = await settled(page);
	expect(waterEdit.renderer.frames).toBeGreaterThan(frame);
	expect(waterEdit.time).toBe(time);
	expect((await save(page)).settings.waterColor).toBe('#147083');

	await field(page, '[data-value="nightGlow"]');
	const nightGlow = page.getByRole('slider', {name: /Night glow/});
	await nightGlow.focus();
	await nightGlow.press('End');
	await expect.poll(async() => (await status(page)).settings.nightGlow).toBe(1);

	await (await field(page, '[data-value="skyColor"]')).fill('#2c4fa8');
	await expect.poll(async() => (await status(page)).settings.skyColor).toBe('#2c4fa8');
	const skyLight = page.getByRole('slider', {name: /Sky light/});
	await skyLight.focus();
	await skyLight.press('End');
	await expect.poll(async() => (await status(page)).settings.skyLight).toBe(3);
	expect((await save(page)).settings).toMatchObject({skyColor: '#2c4fa8', skyLight: 3});

	// Renderer statistics stay off the HUD until this browser asks for them.
	const diagnostics = page.locator('[data-diagnostics]');
	await expect(diagnostics).toContainText('altitude');
	await expect(diagnostics).not.toContainText('terrain levels');
	await (await field(page, '[data-show-diagnostics]')).check();
	await expect(diagnostics).toContainText('terrain levels');
	expect(await page.evaluate(() => localStorage.getItem('terrain-sandbox.diagnostics'))).toBe('1');

	// Fog density is one logarithmic slider from clear water to one per meter: (1000^p - 1) / 999, to 3 digits.
	await field(page, '[data-fog]');
	const fog = page.getByRole('slider', {name: /Fog density/});
	await fog.focus();
	await fog.press('Home');
	await expect.poll(async() => (await status(page)).settings.waterFogDensity).toBe(0);

	await fog.press('ArrowRight');
	await expect.poll(async() => (await status(page)).settings.waterFogDensity).toBe(0.0000352);
	await fog.press('End');
	await expect.poll(async() => (await status(page)).settings.waterFogDensity).toBe(1);
	await fog.press('ArrowLeft');
	await expect.poll(async() => (await status(page)).settings.waterFogDensity).toBe(0.966);

	const level = page.getByLabel('Water level · ft', {exact: true});
	const chop = page.getByRole('slider', {name: /Choppiness/});
	await level.fill('-10');
	await expect.poll(async() => (await status(page)).renderer.waterDraws).toBe(0);
	await level.fill('6.5');

	await chop.focus();
	await chop.press('End');
	await expect.poll(async() => (await status(page)).settings.waterChoppiness).toBe(300);
	const rough = await settled(page);
	expect(rough.renderer.waterDraws).toBeGreaterThan(0);
	expect(rough.time).toBe(time);
	expect(rough.generation).toBe(now.generation);

	const sea = await save(page);
	expect(sea.settings.waterLevel).toBeCloseTo(6.5*.3048, 10);
	expect(sea.settings.waterFogDensity).toBe(0.966);

	// The footer loads the file from any page. Opening Water and Sky refreshes their fields from its settings.
	const chopField = page.locator('[data-value="waterChoppiness"]');
	const glowField = page.locator('[data-value="nightGlow"]');

	const levelField = page.locator('[data-value="waterLevel"]'), fogField = page.locator('[data-fog]');
	await load(page, fixture());
	await labPage(page, 'Water');
	await expect(chopField).toHaveValue('100');
	await labPage(page, 'Sky');
	await expect(glowField).toHaveValue('0.5');
	await load(page, sea);
	await expect(glowField).toHaveValue('1');

	await labPage(page, 'Water');
	await expect(levelField).toHaveValue('6.5');
	await expect(chopField).toHaveValue('300');
	await expect(fogField).toHaveValue('0.995');
	await expect(page.locator('[data-fog-output]')).toHaveText('0.294');

	// Native fields keep WASD and pause shortcuts as text while focused.
	const position = now.camera.position;
	await (await field(page, '[name="seed"]')).fill('wasd-pause');
	await page.keyboard.press('p');
	await page.waitForTimeout(500);
	expect((await status(page)).camera.position).toEqual(position);
	expect((await status(page)).paused).toBe(true);

	await canvas(page).focus();
	await page.keyboard.down('e');
	await expect.poll(async() => (await status(page)).camera.position[1]).toBeGreaterThan(position[1]);
	await expect.poll(async() => (await status(page)).generationBudgetMs).toBe(2);
	await (await field(page, '[name="seed"]')).focus();
	await page.keyboard.up('e');
	await expect.poll(async() => (await status(page)).generationBudgetMs).toBe(8);

	await settled(page);
	const stopped = (await status(page)).camera.position;
	await page.waitForTimeout(500);
	expect((await status(page)).camera.position).toEqual(stopped);

	// A right drag changes orientation; left clicks in Navigate cannot edit terrain.
	const box = await canvas(page).boundingBox();
	const yaw = (await status(page)).camera.yaw;
	await page.mouse.move(box.x + box.width * .4, box.y + box.height * .4);
	await page.mouse.down({button: 'right'});
	await page.mouse.move(box.x + box.width * .45, box.y + box.height * .42, {steps: 3});
	await page.mouse.up({button: 'right'});
	await expect.poll(async() => (await status(page)).camera.yaw).not.toBe(yaw);
	await page.mouse.click(box.x + box.width * .4, box.y + box.height * .4);
	expect((await status(page)).revision).toBe(0);

	for(const [name,value] of [['exposure',1.5],['haze',2]])
	{
		await page.locator(`[data-value="${name}"]`).evaluate((element, next) => {
			element.value = next;
			element.dispatchEvent(new Event('input', {bubbles: true}));
		}, value
		);
	}

	await expect.poll(async() => (await status(page)).settings.haze).toBe(2);
	expect((await status(page)).settings.exposure).toBe(1.5);
	await (await field(page, '[name="preset"]')).selectOption('mountain');
	await (await field(page, '[name="seed"]')).fill('mountain-browser-check');
	await press(page, 'generate');
	await expect.poll(async() => (await status(page)).recipe.seed).toBe('mountain-browser-check');
	expect((await status(page)).recipe.heightScale).toBe(1400);
	await settled(page);
	expect(errors).toEqual([]);
});

test('terrain brushes, undo, roads, files, and craft share complete terrain revisions', async({page}) => {
	test.setTimeout(slow(420_000));
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await boot(page);
	await settled(page);

	const initialGeneration = (await status(page)).generation;
	await stroke(page, 'raise');
	let saved = await save(page);
	expect(saved.landscape.history[0][0].type).toBe('raise');
	expect(saved.landscape.cursor).toBe(1);
	expect((await status(page)).generation).toBe(initialGeneration);

	await press(page, 'undo');
	await expect.poll(async() => (await status(page)).surface.operations, {timeout: slow(90_000)}).toBe(0);
	await settled(page);
	await press(page, 'redo');
	await expect.poll(async() => (await status(page)).surface.operations, {timeout: slow(90_000)}).toBe(1);
	await settled(page);

	await stroke(page, 'material', .4, .5);
	await stroke(page, 'crater', .55, .4);
	await stroke(page, 'smooth', .55, .4);
	await stroke(page, 'flatten', .45, .6);
	await stroke(page, 'lower', .5, .5);
	await (await field(page, '[data-tool-pick="road"]')).click();
	await expect.poll(async() => (await status(page)).settings.tool).toBe('road');
	await page.locator('.terrain-panel > summary').click();
	const box = await canvas(page).boundingBox();

	for(const x of [.3,.6]) await page.mouse.click(box.x + box.width * x, box.y + box.height * .5);
	await expect.poll(async() => (await status(page)).roadPoints.length).toBe(2);
	await expect(page.locator('[data-road-marker]')).toHaveCount(2);
	await expect(page.locator('[data-road-path]')).toHaveAttribute('d', /^M.+L/);

	const preview = page.locator('[data-road-preview]');
	const pointerEvents = await preview.evaluate(element => getComputedStyle(element).pointerEvents);

	expect(pointerEvents).toBe('none');
	const lookX = box.x + box.width * .4, lookY = box.y + box.height * .5;
	await page.mouse.move(lookX, lookY);
	await page.mouse.down({button: 'right'});
	await page.mouse.move(lookX, lookY - 900);
	await page.mouse.up({button: 'right'});
	await expect(page.locator('[data-road-marker]')).toHaveCount(0);

	await page.mouse.move(lookX, lookY);
	await page.mouse.down({button: 'right'});
	await page.mouse.move(lookX, lookY + 900);
	await page.mouse.up({button: 'right'});
	await expect(page.locator('[data-road-marker]')).toHaveCount(2);

	const placed = (await status(page)).roadPoints;

	// Points placed on the terrain are the Roads tab's new road, and that tab applies them.
	await (await field(page, '[data-road-apply]')).click();
	await expect.poll(async() => (await status(page)).surface.operations, {timeout: slow(90_000)}).toBe(7);
	await settled(page);

	saved = await save(page);
	expect(saved.landscape.history.at(-1)[0].type).toBe('road');

	// Grading keeps both placed ends and may add knots between them where the ground leaves a straight ramp.
	const graded = saved.landscape.history.at(-1)[0].points;

	expect(placed).toHaveLength(2);
	expect(graded.length).toBeGreaterThanOrEqual(2);

	for(const [point, end] of [[graded[0], placed[0]], [graded.at(-1), placed[1]]])
	{
		expect(point[0]).toBeCloseTo(end[0], 3);
		expect(point[2]).toBeCloseTo(end[2], 3);
	}

	expect((await status(page)).roadPoints).toEqual([]);
	await expect(page.locator('[data-road-marker]')).toHaveCount(0);
	await load(page, saved);
	await settled(page);
	expect((await save(page)).landscape).toEqual(saved.landscape);

	// The craft sees the same persisted seabed as the visible landscape.
	await load(page, fixture({history: [[{type: 'lower', x: 0, z: 0, radius: 100, amount: 20}]], revision: 1}));
	await settled(page);
	const mesh = await fs.readFile(new URL('../../games/terrain-sandbox/assets/jetski/mesh.bin.gz', import.meta.url));
	const indexCount = gunzipSync(mesh).readUInt32LE(4);

	await canvas(page).evaluate((element, count) => {
		const gl = element.getContext('webgl2');
		const draw = gl.drawElements.bind(gl);
		element.craftDraws = 0;

		gl.drawElements = (...args) => {
			if(args[1] === count) element.craftDraws++;

			return draw(...args);
		};
	}, indexCount
	);

	await press(page, 'craft');
	await expect.poll(async() => (await status(page)).mode).toBe('craft');
	expect((await status(page)).paused).toBe(false);
	expect((await status(page)).generationBudgetMs).toBe(2);
	await expect.poll(() => canvas(page).evaluate(element => element.craftDraws)).toBeGreaterThan(0);

	await restoreContext(page);
	const priorDraws = await canvas(page).evaluate(element => element.craftDraws);
	await expect.poll(() => canvas(page).evaluate(element => element.craftDraws)).toBeGreaterThan(priorDraws);
	expect(await canvas(page).evaluate(element => element.getContext('webgl2').getError())).toBe(0);
	const before = (await status(page)).craft;
	await canvas(page).focus();
	await page.keyboard.down('w');

	await expect.poll(async() => {
		const after = (await status(page)).craft;

		return Math.hypot(after.x - before.x, after.z - before.z);
	}).toBeGreaterThan(.5);

	for(const [key, direction] of [['d', 1], ['a', -1]])
	{
		const heading = (await status(page)).camera.yaw;
		await page.keyboard.down(key);

		await expect.poll(async() => direction * Math.sin((await status(page)).camera.yaw - heading))
			.toBeGreaterThan(.05);

		await page.keyboard.up(key);
	}

	await page.keyboard.up('w');
	await press(page, 'fly');
	await expect.poll(async() => (await status(page)).mode).toBe('fly');
	await press(page, 'pause');
	await settled(page);
	expect(errors).toEqual([]);
});

test('the Landscape Lab explains each parameter, reflows, and folds to one round control', async({page}) => {
	await page.setViewportSize({width: 1180, height: 760});
	await page.goto('/games/terrain-sandbox/');
	const panel = page.locator('.terrain-panel');
	const toggle = panel.locator(':scope > summary');
	const landform = panel.locator('[data-landform]');
	const pages = panel.locator('.lab-pages');
	await landform.locator('summary').click();

	const fields = landform.locator('input,select');

	const descriptions = await fields.evaluateAll(
		nodes => nodes.map(
			field => document.getElementById(field.getAttribute('aria-describedby'))?.textContent.trim() || ''
		)
	);

	expect(descriptions).toHaveLength(36);
	expect(descriptions).not.toContain('');
	expect(new Set(descriptions).size).toBe(descriptions.length);

	const height = landform.locator('[name=heightScale]');
	const bias = landform.locator('[name=baseBias]');
	const first = await height.boundingBox(), second = await bias.boundingBox();
	expect(second.y).toBe(first.y);
	expect(second.x).toBeGreaterThanOrEqual(first.x + first.width);

	const navigation = panel.getByRole('tablist');
	const tabsBefore = await navigation.boundingBox();
	await landform.getByRole('combobox', {name: 'Surround', exact: true}).scrollIntoViewIfNeeded();
	expect(await navigation.boundingBox()).toEqual(tabsBefore);
	expect(await pages.evaluate(el => el.scrollTop)).toBeGreaterThan(0);
	await expect(panel.getByRole('button', {name: 'Generate', exact: true})).toBeInViewport();

	await toggle.focus();
	await page.keyboard.press('Enter');
	await expect(toggle).toHaveAccessibleName('Landscape Lab');
	await expect(navigation).toBeHidden();
	const circle = await panel.boundingBox();
	expect(circle.width).toBe(44);
	expect(circle.height).toBe(circle.width);
	expect(await panel.evaluate(el => getComputedStyle(el).borderRadius)).toBe('50%');

	await page.keyboard.press('Space');
	await expect(navigation).toBeVisible();
	await expect(landform).toHaveAttribute('open', '');

	await page.setViewportSize({width: 375, height: 680});
	const narrowHeight = await height.boundingBox(), narrowBias = await bias.boundingBox();
	expect(narrowBias.x).toBe(narrowHeight.x);
	expect(narrowBias.y).toBeGreaterThan(narrowHeight.y + narrowHeight.height);
	expect(await pages.evaluate(el => el.scrollWidth)).toBe(await pages.evaluate(el => el.clientWidth));
	await labPage(page, 'Water');
	await expect(panel.getByLabel('Water level · ft', {exact: true})).toBeInViewport();
	expect(await pages.evaluate(el => el.scrollTop)).toBe(0);
});

test('the terrain canvas follows the frame when the viewport height changes', async({page}) => {
	await boot(page);

	for(const height of [900, 600, 800])
	{
		await page.setViewportSize({width: 1280, height});

		await expect.poll(() => canvas(page).evaluate(el => {
			const frame = el.closest('.terrain-sandbox').getBoundingClientRect();
			const stage = el.parentElement.getBoundingClientRect();

			return Math.max(
				Math.abs(frame.height - el.height)
				, Math.abs(frame.width - el.width)
				, Math.abs(frame.bottom - stage.bottom)
				, Math.abs(frame.top - stage.top)
			);
		})).toBeLessThanOrEqual(1);
	}
});

test('the Landscape Lab docks to the right edge at full height, slides away and resizes', async({page}) => {
	test.setTimeout(slow(120_000));
	await page.setViewportSize({width: 1280, height: 720});
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	const frame = page.locator('.terrain-sandbox'), panel = page.locator('.terrain-panel');
	const handle = panel.locator(':scope > summary');
	const view = await frame.boundingBox(), bar = await panel.boundingBox();

	const fromRight = async locator => {
		const box = await locator.boundingBox();

		return Math.round(view.x + view.width - box.x - box.width);
	};

	// The bar runs the height of the view against its right edge.
	expect(bar.width).toBe(600);
	expect(Math.round(bar.x + bar.width)).toBe(Math.round(view.x + view.width));
	expect(Math.round(bar.y)).toBe(Math.round(view.y));
	expect(Math.round(bar.height)).toBe(Math.round(view.height));

	// Its handle rides just outside the inner edge.
	expect(await fromRight(handle)).toBe(600 + 12);

	// Sliding away leaves the round handle in the corner.
	await handle.click();
	await expect(panel).not.toHaveAttribute('open', '');
	expect((await panel.boundingBox()).width).toBe(44);
	expect(await fromRight(panel)).toBe(12);
	expect(await page.evaluate(() => localStorage.getItem('terrain-sandbox.lab-open'))).toBe('0');

	// The page remembers that it was closed, and H brings it back.
	await page.reload();
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	await expect(panel).not.toHaveAttribute('open', '');
	await canvas(page).focus();
	await page.keyboard.press('h');
	await expect(panel).toHaveAttribute('open', '');
	// The slide takes a fifth of a second of drawn frames, which a slow renderer spreads over several seconds.
	await expect.poll(() => fromRight(panel), {timeout: slow(15_000)}).toBe(0);
	await expect.poll(() => fromRight(handle), {timeout: slow(15_000)}).toBe(600 + 12);
	expect(await page.evaluate(() => localStorage.getItem('terrain-sandbox.lab-open'))).toBe('1');

	// Dragging the inner edge widens the bar, the arrow keys nudge it, and a double click returns its own width.
	const edge = page.locator('[data-lab-resize]');
	const grip = await edge.boundingBox();
	await page.mouse.move(grip.x + 4, view.y + 300);
	await page.mouse.down();
	await page.mouse.move(grip.x + 4 - 100, view.y + 300, {steps: 4});
	await page.mouse.up();
	await expect.poll(async() => (await panel.boundingBox()).width).toBe(700);
	expect(await page.evaluate(() => localStorage.getItem('terrain-sandbox.lab-width'))).toBe('700');

	await edge.focus();
	await page.keyboard.press('ArrowRight');
	await expect.poll(async() => (await panel.boundingBox()).width).toBe(676);
	await edge.dblclick();
	await expect.poll(async() => (await panel.boundingBox()).width).toBe(600);
	expect(await page.evaluate(() => localStorage.getItem('terrain-sandbox.lab-width'))).toBeNull();

	// On a narrow view the bar is a sheet across the top with the areas in a row, and its handle hangs below it.
	await page.setViewportSize({width: 390, height: 780});
	const narrow = await frame.boundingBox(), sheet = await panel.boundingBox(), knob = await handle.boundingBox();
	expect(Math.round(sheet.width)).toBe(Math.round(narrow.width));
	expect(Math.round(sheet.y)).toBe(Math.round(narrow.y));
	expect(sheet.height).toBeLessThan(narrow.height);
	expect(knob.y).toBeGreaterThanOrEqual(sheet.y + sheet.height);

	const strip = await page.locator('.lab-areas [data-lab-area]').evaluateAll(
		buttons => buttons.map(button => Math.round(button.getBoundingClientRect().y))
	);

	expect(new Set(strip).size).toBe(1);
});

test('gates and balloons are placed from Play, and Settings holds the controls, display and sound', async({page}) => {
	test.setTimeout(slow(120_000));
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	const tool = page.locator('.terrain-sandbox [data-value="tool"]');

	const pick = name => page.locator(`.terrain-sandbox [data-tool-pick="${name}"]`);

	// The Race page's button sets the click tool to gates and shows their fields. Pressing it again lets go.
	await labPage(page, 'Race');
	const gates = page.locator('[data-gate-tool]');
	await expect(gates).toBeHidden();
	await expect(page.locator('#terrain-section-race [data-gate-laps]')).toBeVisible();

	await pick('gate').click();
	await expect(pick('gate')).toHaveAttribute('aria-pressed', 'true');
	await expect.poll(async() => (await status(page)).settings.tool).toBe('gate');
	await expect(gates.locator('[data-value="gateRole"]')).toBeVisible();
	await expect(gates.locator('[data-gate-sizes]')).toHaveText(/Road: .* ft wide/);

	await pick('gate').click();
	await expect(pick('gate')).toHaveAttribute('aria-pressed', 'false');
	await expect.poll(async() => (await status(page)).settings.tool).toBe('navigate');
	await expect(gates).toBeHidden();
	await expect(page.locator('#terrain-section-race [data-online-race]')).toBeVisible();

	// The Drive page does the same for balloons, and choosing one tool lets go of the other.

	await pick('gate').click();
	await labPage(page, 'Drive');
	await expect(page.locator('[data-balloon-tool]')).toBeHidden();
	await pick('balloon').click();
	await expect.poll(async() => (await status(page)).settings.tool).toBe('balloon');
	await expect(page.locator('[data-balloon-tool] [data-value="balloonTool"]')).toBeVisible();
	await expect(pick('gate')).toHaveAttribute('aria-pressed', 'false');

	// The Sculpt page shows its tools as a row of buttons, of which one at most is pressed. They hold their tool when
	// pressed again, and Move view lets go of any tool.
	await labPage(page, 'Sculpt');
	const tools = page.locator('#terrain-section-shape .lab-tools [data-tool-pick]');

	const toolNames = ['Move view', 'Raise', 'Lower', 'Flatten', 'Smooth', 'Crater', 'Paint', 'Road points'];
	await expect(tools).toHaveText(toolNames);

	await expect(tool).toBeHidden();
	await expect(tool).toHaveValue('balloon');
	await expect(page.locator('#terrain-section-shape [data-tool-pick][aria-pressed="true"]')).toHaveCount(0);

	await pick('raise').click();
	await expect.poll(async() => (await status(page)).settings.tool).toBe('raise');
	await expect(pick('raise')).toHaveAttribute('aria-pressed', 'true');
	await expect(pick('balloon')).toHaveAttribute('aria-pressed', 'false');

	await pick('raise').click();
	await expect(pick('raise')).toHaveAttribute('aria-pressed', 'true');
	await pick('navigate').click();
	await expect.poll(async() => (await status(page)).settings.tool).toBe('navigate');
	await expect(pick('navigate')).toHaveAttribute('aria-pressed', 'true');
	await expect(pick('raise')).toHaveAttribute('aria-pressed', 'false');

	// Demos have a page of their own.
	await labPage(page, 'Demos');
	await expect(page.locator('#terrain-section-demos [data-action="demo-record"]')).toBeVisible();

	// Settings holds what is about the player and the device, not the landscape.
	await labPage(page, 'Settings');
	const settings = page.locator('#terrain-section-settings');
	await expect(settings.getByRole('heading', {level: 2})).toHaveText(['Controls', 'Display', 'Sound']);
	await settings.locator('[data-value="quality"]').selectOption('0.5');
	await expect.poll(async() => (await status(page)).settings.quality).toBe(.5);
	await settings.locator('[data-value="quality"]').selectOption('1');
	await expect(settings.locator('[data-music-level]')).toBeVisible();
	await expect(settings.locator('[data-value="jetControls"]')).toBeVisible();
	await expect(settings.getByRole('button', {name: 'Fullscreen', exact: true})).toBeVisible();

	// The soundtrack's transport stays in the title bar, in reach from every page.
	const transport = page.locator('.lab-head').getByRole('group', {name: 'Soundtrack controls'});
	await expect(transport).toBeVisible();
	await labPage(page, 'Weather');
	await expect(transport).toBeVisible();
});

test(
	'the Grass page loads a preset, changes one setting at a time, grows none and follows the surface again'
	, async({page}) => {
		test.setTimeout(slow(180_000));
		await boot(page);
		await load(page, fixture());
		await labPage(page, 'Grass');
		const grass = page.locator('.terrain-sandbox [data-tab-panel="grass"]');
		const picker = grass.getByRole('combobox', {name: 'Grass preset', exact: true});

		const setting = async() => (await status(page)).grassSetting;

		// The coast grows its own grass, and the page shows it.
		await expect(picker).toHaveValue('');
		await expect(picker.locator('option').first()).toHaveText('Follows the surface · Coast');
		expect((await setting()).origin).toBe('surface');
		await expect(grass.getByLabel('Height · in')).toHaveValue(String(Number((.3/.0254).toFixed(1))));

		// No grass grows on the coast's sand or snow. A layer that repeats in bands cannot be followed.
		const sand = grass.getByRole('checkbox', {name: 'Sand · base color', exact: true});
		await expect(sand).not.toBeChecked();
		await expect(grass.getByRole('checkbox', {name: 'Snow', exact: true})).not.toBeChecked();
		await expect(grass.getByRole('checkbox', {name: 'Grass', exact: true})).toBeChecked();
		await expect(grass.getByRole('checkbox', {name: /Coastal bands/})).toBeDisabled();

		await picker.selectOption('rolling-prairie');
		await expect.poll(async() => (await setting()).preset).toBe('rolling-prairie');
		await expect(grass.getByLabel('Height · in')).toHaveValue(String(Number((.8/.0254).toFixed(1))));

		// One slider changes one setting, and the grass becomes the landscape's own.
		await grass.getByLabel('Height · in').fill('20');
		await expect.poll(async() => (await setting()).style.height).toBeCloseTo(20*.0254, 6);
		expect((await setting()).preset).toBeNull();
		await expect(picker).toHaveValue('custom');
		expect((await setting()).style.density).toBe(13);

		// A slope band that would end before it starts pushes its other end along.
		await grass.getByLabel('Thins on slopes from · °').fill('60');
		await expect.poll(async() => (await setting()).style.slope[0]).toBeCloseTo(.5, 6);
		expect((await setting()).style.slope[1]).toBeGreaterThan(.5);

		// The elevation limit appears when it is turned on.
		const top = grass.getByLabel('Thins above elevation · ft');
		await expect(top).toBeHidden();
		await grass.getByLabel('Thins out high up').check();
		await expect.poll(async() => (await setting()).style.top).toEqual([600, 700]);
		await expect(top).toBeVisible();

		// Whether grass grows on a layer belongs to the layer, whatever the grass. Ticking the sand lets it grow there,
		// and the Surface page shows the same box.

		const layer = async id => (await status(page)).surfaceLayers.find(row => row.id === id);
		await expect(sand).not.toBeChecked();
		await sand.check();
		await expect.poll(async() => (await layer('sand')).grass).toBe(true);
		await labPage(page, 'Surface');
		await page.locator('.terrain-sandbox [data-layer="sand"] > summary').click();
		await expect(page.locator('.terrain-sandbox [data-layer="sand"] [data-layer-key="grass"]')).toBeChecked();
		await page.locator('.terrain-sandbox [data-layer="sand"] [data-layer-key="grass"]').uncheck();
		await expect.poll(async() => (await layer('sand')).grass).toBe(false);
		await labPage(page, 'Grass');
		await expect(sand).not.toBeChecked();

		// A layer with a pattern color has a second box for that color, and a plain layer has none. The sand's flecks
		// can grow grass while its base color stays bare.
		const sandPattern = grass.getByRole('checkbox', {name: 'Sand · pattern color', exact: true});
		await expect(sandPattern).not.toBeChecked();
		await expect(grass.getByRole('checkbox', {name: 'Grass · pattern color', exact: true})).toHaveCount(0);

		await sandPattern.check();
		await expect.poll(async() => (await layer('sand')).patternGrass).toBe(true);
		expect((await layer('sand')).grass).toBe(false);

		// The Surface page shows both boxes, and names the first for its color.
		await labPage(page, 'Surface');
		const sandForm = page.locator('.terrain-sandbox [data-layer="sand"]');
		const surfacePattern = sandForm.locator('[data-layer-key="patternGrass"]');
		await expect(surfacePattern).toBeVisible();
		await expect(surfacePattern).toBeChecked();
		await expect(sandForm.locator('[data-layer-key="grass"]')).not.toBeChecked();
		await expect(sandForm.getByRole('checkbox', {name: 'Grass on the base color', exact: true})).toBeVisible();
		await labPage(page, 'Grass');

		// The cutoff is a grass setting: past it the grass grows full or not at all.
		const cutoff = grass.getByLabel('Grass cutoff · %');
		await expect(cutoff).toHaveValue('0');
		await cutoff.fill('70');
		await expect.poll(async() => (await setting()).style.cutoff).toBeCloseTo(.7, 6);

		await picker.selectOption('none');
		await expect.poll(async() => (await setting()).style).toBeNull();
		await expect(grass.getByLabel('Height · in')).toBeDisabled();

		await picker.selectOption('');
		await expect.poll(async() => (await setting()).origin).toBe('surface');
		await expect(grass.getByLabel('Height · in')).toBeEnabled();
	}
);

test('the foot of the Lab keeps the file and the view in reach and lists what waits to be applied', async({page}) => {
	test.setTimeout(slow(180_000));
	await boot(page);
	await load(page, fixture());
	const foot = page.locator('.terrain-sandbox .lab-foot');
	const waiting = foot.locator('[data-lab-waiting]');

	// Save, Load and Home view are on every page, and nothing waits at first.
	for(const name of ['Weather', 'Race', 'Settings', 'Landscape'])
	{
		await labPage(page, name);
		await expect(foot.getByRole('button')).toHaveText(['Save file', 'Load file', 'Home view']);
	}

	await expect(waiting).toBeHidden();
	await expect(page.locator('#terrain-section-landscape [data-action="generate"]')).toBeVisible();
	await expect(page.locator('#terrain-section-landscape [data-action="save"]')).toHaveCount(0);

	// A changed landform setting waits for Generate, and says so on every page. Putting it back stops the wait.
	const seed = page.locator('[name="seed"]');
	const first = await seed.inputValue();
	await seed.fill('another-shore');
	const landform = waiting.locator('[data-waiting="landform"]');
	await expect(landform).toBeVisible();
	await expect(landform).toContainText('Landform settings changed');

	await seed.fill(first);
	await expect(waiting).toBeHidden();
	await seed.fill('another-shore');
	await labPage(page, 'Sky');
	await expect(landform).toBeVisible();

	// Its button generates from where you are, and the new land has nothing waiting.
	const generation = (await status(page)).generation;
	await landform.getByRole('button', {name: 'Generate now', exact: true}).click();
	await expect.poll(async() => (await status(page)).generation, {timeout: slow(90_000)}).toBe(generation + 1);
	expect((await status(page)).recipe.seed).toBe('another-shore');
	await expect(waiting).toBeHidden();

	// Material layers that were edited wait for Apply layers, and the foot applies them too.
	await labPage(page, 'Surface');
	await page.locator('[data-layer-add]').click();
	const layers = waiting.locator('[data-waiting="layers"]');
	await expect(layers).toBeVisible();
	const count = (await status(page)).surfaceLayers.length;
	await labPage(page, 'Weather');
	await layers.getByRole('button', {name: 'Apply', exact: true}).click();
	await expect.poll(async() => (await status(page)).surfaceLayers.length).toBe(count + 1);
	await expect(waiting).toBeHidden();

	// Save works from any page, with the bar open or sent away.
	await page.locator('.terrain-panel > summary').click();
	await expect(page.locator('.terrain-panel')).not.toHaveAttribute('open', '');
	const file = await save(page);
	expect(file.landscape.recipe.seed).toBe('another-shore');
});

test('surface title-bar eyes toggle the rendered layer independently of its editor', async({page}) => {
	test.setTimeout(slow(180_000));
	await page.setViewportSize({width: 860, height: 600});
	await boot(page);
	const doc = fixture();
	doc.settings.waterLevel = -30;
	await load(page, doc);
	await labPage(page, 'Surface');
	const view = canvas(page);

	const pixel = async() => {
		const png = PNG.sync.read(await view.screenshot({style: '.terrain-panel{visibility:hidden!important}'}));
		const i = 4*(Math.floor(png.height/2)*png.width + Math.floor(png.width/2));

		return [...png.data.subarray(i, i+3)];
	};

	const top = page.getByRole('button', {name: 'Leaves visibility'});
	const base = page.getByRole('button', {name: 'Earth visibility'});

	for(const channel of ['color','both'])
	{
		const rows = [{id: 'earth', name: 'Earth', color: '#ff0000', channel}
			, {id: 'leaves', name: 'Leaves', color: '#00ff00', parent: 'earth'}
		];

		await view.evaluate((el, layers) => el.terrainSandboxDebug.action({type: 'surface-layers',layers}), rows);
		await expect.poll(async() => (await status(page)).surfaceLayers[0].channel).toBe(channel);
		await expect(top).toHaveAttribute('aria-pressed', 'true');
		const green = await pixel();
		expect(green[1]).toBeGreaterThan(green[0]);

		await top.click();
		await expect.poll(async() => (await status(page)).hiddenSurfaceLayers).toEqual(['leaves']);
		await expect(page.locator('[data-layer="leaves"]')).not.toHaveAttribute('open', '');
		const red = await pixel();
		expect(red[0]).toBeGreaterThan(red[1]);

		await base.click();
		await expect.poll(async() => (await status(page)).hiddenSurfaceLayers).toHaveLength(2);
		expect(await pixel()).not.toEqual(red);
		await top.focus();
		await page.keyboard.press('Space');
		await expect.poll(async() => (await status(page)).hiddenSurfaceLayers).toEqual(['earth']);
		expect(await pixel()).toEqual(green);

		await base.click();
		await expect.poll(async() => (await status(page)).hiddenSurfaceLayers).toEqual([]);
	}

	const row = page.locator('[data-layer="leaves"]');
	await row.locator('summary').click();
	await row.getByRole('textbox', {name: 'Layer name'}).fill('Unsaved name');
	await top.click();
	await expect.poll(async() => (await status(page)).hiddenSurfaceLayers).toEqual(['leaves']);
	await expect(row).toHaveAttribute('open', '');
	await expect(row.getByRole('textbox', {name: 'Layer name'})).toHaveValue('Unsaved name');
	await expect(page.getByRole('button', {name: 'Apply layers',exact: true})).toBeEnabled();
});

test('sky sliders step and display tenths', async({page}) => {
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});

	for(const key of ['azimuth','elevation','exposure'])
	{
		const slider = await field(page, `[data-value="${key}"]`);
		const value = Number(await slider.inputValue());
		await slider.focus();
		await page.keyboard.press('ArrowRight');

		const next = (value+.1).toFixed(1);
		await expect(page.locator(`[data-output="${key}"]`)).toHaveText(next);
		await expect.poll(async() => (await status(page)).settings[key]).toBe(Number(next));
	}
});

test('Surface keeps field help with its control and column widths steady when scrolling', async({page}) => {
	await page.setViewportSize({width: 1180, height: 1280});
	await boot(page);
	const panel = page.locator('.terrain-panel');
	await labPage(page, 'Surface');
	const layers = [{id: 'base'}, {id: 'ribs', channel: 'relief', relief: 'ribs'}, {id: 'top'}];

	await canvas(page).evaluate(
		(el, rows) => el.terrainSandboxDebug.action({type: 'surface-layers', layers: rows})
		, layers
	);

	const base = panel.locator('[data-layer="base"]'), ribs = panel.locator('[data-layer="ribs"]');
	await base.locator('summary').click();
	const name = base.getByRole('textbox', {name: 'Layer name', exact: true});
	await expect(name).toHaveAccessibleDescription(/choosing this layer as a mask/);
	const pages = panel.locator('.lab-pages');
	await expect(pages).toHaveCSS('scrollbar-gutter', 'stable');
	await expect(pages).toHaveCSS('scrollbar-width', 'thin');

	const layout = () => name.evaluate(field => {
		const pages = field.closest('.lab-pages');
		const hint = document.getElementById(field.getAttribute('aria-describedby'));
		const box = hint.getBoundingClientRect();

		return {
			overflow: pages.scrollHeight > pages.clientHeight
			, horizontal: pages.scrollWidth - pages.clientWidth
			, column: [box.x, box.width, box.height, field.getBoundingClientRect().width]
		};
	});

	// Keep the first layer in view while opening the second makes the page scroll.
	for(const [width, height] of [[1180, 1350], [375, 2780]])
	{
		await page.setViewportSize({width, height});
		const before = await layout();
		expect(before.overflow).toBe(false);
		expect(before.horizontal).toBe(0);

		await ribs.locator('summary').click();
		expect(await layout()).toEqual({...before, overflow: true, horizontal: 0});
		await ribs.locator('summary').click();
		expect(await layout()).toEqual(before);
	}

	await ribs.locator('summary').click();
	const source = ribs.getByRole('combobox', {name: 'Relief source', exact: true});
	const pattern = ribs.getByRole('combobox', {name: 'Pattern', exact: true});
	await expect(source).toHaveAccessibleDescription(/Gully spacing under Shared field settings/);
	await expect(pattern).toHaveAccessibleDescription(/Choose Pattern as the relief source/);

	await source.selectOption('pattern');
	await expect(pattern).toHaveAccessibleDescription(/shapes the bumps/);
	await pattern.selectOption('ripples');
	await expect(ribs.getByLabel('Pattern scale · ft', {exact: true})).toHaveAccessibleDescription(/wider texture/);
	await ribs.getByRole('button', {name: 'Move down'}).click();
	await expect(pattern).toHaveAccessibleDescription(/shapes the bumps/);
	await panel.getByRole('button', {name: 'Apply layers', exact: true}).click();
	await expect.poll(async() => (await status(page)).surfaceLayers[2].pattern).toBe('ripples');

	const bindings = await panel.locator('[data-layer-key],[data-shared]').evaluateAll(fields => fields.map(field => {
		const id = field.getAttribute('aria-describedby'), help = document.getElementById(id);

		return help?.textContent.trim() && help.closest('.surface-field')===field.closest('.surface-field') ? id : null;
	}));

	expect(bindings).not.toContain(null);
	expect(new Set(bindings).size).toBe(bindings.length);
});

test('the panel tabs work from the keyboard and the Surface tab changes the ground', async({page}) => {
	test.setTimeout(slow(120_000));
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});

	const tab = name => page.locator(`.terrain-sandbox #terrain-tab-${name}`);
	await expect(page.locator('.terrain-sandbox [role="tab"]')).toHaveCount(15);
	await expect(tab('landscape')).toHaveAttribute('aria-selected', 'true');

	// The active landscape already has layers. Its unopened editor has no rows to reconcile.
	expect((await status(page)).surfaceLayers.length).toBeGreaterThan(0);
	await expect(page.locator('[data-layer-fields] [data-layer]')).toHaveCount(0);

	// The strip lists six areas. Each shows its own pages in the row of tabs, and returns to the page it last showed.

	const area = name => page.locator(`.terrain-sandbox [data-lab-area="${name}"]`);
	const title = page.locator('.terrain-sandbox [data-lab-area-title]');
	await expect(page.locator('.terrain-sandbox [data-lab-area]')).toHaveCount(6);
	await expect(area('terrain')).toHaveAttribute('aria-pressed', 'true');
	await expect(title).toHaveText('Terrain');
	await expect(tab('shape')).toBeVisible();
	await expect(tab('sky')).toBeHidden();

	await area('sky').click();
	await expect(title).toHaveText('Sky and weather');
	await expect(area('sky')).toHaveAttribute('aria-pressed', 'true');
	await expect(area('terrain')).toHaveAttribute('aria-pressed', 'false');
	await expect(tab('sky')).toHaveAttribute('aria-selected', 'true');
	await expect(tab('weather')).toBeVisible();
	await expect(tab('landscape')).toBeHidden();
	await tab('weather').click();
	await expect(page.locator('#terrain-section-weather')).toBeVisible();

	await area('play').click();

	const playTabs = page.locator('.terrain-tabs [role="tab"]:not([hidden])');
	await expect(playTabs).toHaveText(['Drive', 'Race', 'Off-road', 'Demos']);

	await expect(page.locator('#terrain-section-explore')).toBeVisible();
	await area('settings').click();
	await expect(page.locator('.terrain-sandbox [role="tablist"]')).toBeHidden();
	await expect(page.locator('#terrain-section-settings')).toBeVisible();

	await area('sky').click();
	await expect(tab('weather')).toHaveAttribute('aria-selected', 'true');
	await area('terrain').click();
	await expect(tab('landscape')).toHaveAttribute('aria-selected', 'true');

	// Arrow keys, Home and End move between the pages of the area on show and wrap round. Home on a tab does not
	// reset the camera.
	await tab('landscape').focus();
	await page.keyboard.press('ArrowRight');
	await expect(tab('shape')).toBeFocused();
	await expect(tab('shape')).toHaveAttribute('aria-selected', 'true');
	await expect(page.locator('#terrain-section-landscape')).toBeHidden();

	await page.keyboard.press('ArrowRight');
	await expect(tab('landscape')).toHaveAttribute('aria-selected', 'true');
	await page.keyboard.press('End');
	await expect(tab('shape')).toHaveAttribute('aria-selected', 'true');
	const position = (await status(page)).camera.position;
	await page.keyboard.press('Home');
	await expect(tab('landscape')).toBeFocused();
	expect((await status(page)).camera.position).toEqual(position);

	// Paused, the view stops drawing, and a surface change must still redraw it. Pausing also stops terrain
	// refinement, so the test waits for the drawing to stop rather than for the detail to finish.
	await press(page, 'pause');
	await expect.poll(async() => (await status(page)).paused).toBe(true);

	await labPage(page, 'Surface');
	const grass = page.locator('[data-layer="grass"]');
	await expect(grass.locator('[data-layer-key]')).toHaveCount(0);
	await grass.locator('summary').click();
	await expect(page.locator('[data-layer="coastal-bands"]')).toBeVisible();
	await expect(page.locator('[data-layer="granite-slabs"]')).toHaveCount(0);

	let frames = -1;

	await expect.poll(async() => {
		const now = (await status(page)).renderer.frames;
		const still = now === frames;
		frames = now;

		return still;
	}, {timeout: slow(120_000), intervals: [1500]}).toBe(true);

	await grass.locator('[data-layer-key="color"]').fill('#ff0000');
	await expect.poll(async() => (await status(page)).surfaceLayers[0].color).toBe('#ff0000');
	await expect.poll(async() => (await status(page)).renderer.frames).toBeGreaterThan(frames);
	await page.getByText('Paint inks', {exact: true}).click();
	await page.locator('[data-ink="grassColor"]').fill('#112211');
	await expect.poll(async() => (await status(page)).paintInks.grassColor).toBe('#112211');

	const file = await save(page);
	expect(file.surface.layers[0].color).toBe('#ff0000');
	expect(file.surface.paint.grassColor).toBe('#112211');

	await labPage(page, 'Surface');
	await page.locator('[data-layer-reset]').click();
	await expect.poll(async() => (await status(page)).surfaceLayers[0].color).toBe('#55693a');
	await expect.poll(async() => (await status(page)).paintInks.grassColor).toBe('#112211');

	// The page opens on the tab shown last.
	await page.reload();
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	await expect(tab('surface')).toHaveAttribute('aria-selected', 'true');
	await expect(page.locator('#terrain-section-surface')).toBeVisible();
});

test('terrain restores a lost WebGL context and releases page ownership on navigation', async({page}) => {
	test.setTimeout(slow(180_000));
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await boot(page);
	await settled(page);
	await stroke(page, 'raise');
	const before = await settled(page);

	await restoreContext(page);
	await expect.poll(async() => (await status(page)).renderer.frames).toBeGreaterThan(before.renderer.frames);
	const restored = await settled(page);
	expect(restored.renderer.frames - before.renderer.frames).toBeLessThanOrEqual(restored.renderer.visible + 2);
	expect(restored.renderer.pending).toBe(0);
	expect(restored.revision).toBe(before.revision);
	expect(restored.surface.operations).toBe(before.surface.operations);
	await page.waitForTimeout(1000);
	expect((await status(page)).renderer.frames).toBe(restored.renderer.frames);

	// Exercise the host's actual navigation cleanup handler while its old DOM is inspectable.
	await page.evaluate(() => dispatchEvent(new PageTransitionEvent('pagehide')));
	await expect(page.locator('.terrain-sandbox')).toHaveCount(0);
	expect(await page.locator('canvas').evaluate(element => 'terrainSandboxDebug' in element)).toBe(false);
	await page.getByRole('link', {name: '← All examples'}).click();
	await expect(page.locator('.terrain-sandbox')).toHaveCount(0);
	expect(errors).toEqual([]);
});

test('survey a draft and reopen the same landform and camera from its link', async({page}) => {
	await page.setViewportSize({width: 640,height: 400});
	await page.goto('/games/terrain-sandbox/?preset=painted-badlands&seed=survey-test&camera=64,-32,80,40,-9');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(90000)});
	await expect.poll(async() => (await status(page)).recipe.seed, {timeout: slow(90000)}).toBe('survey-test');
	const initial = await status(page);
	expect(initial.camera.position[0]).toBe(64);
	expect(initial.camera.pitch).toBeCloseTo(-9*Math.PI/180);
	// The draft works while simulation is paused and never regenerates the live world.
	await canvas(page).evaluate(el => el.terrainSandboxDebug.action('pause'));

	await page.locator('[name="ridgeStretch"]').evaluate(
		el => { el.value = '3'; el.dispatchEvent(new Event('input', {bubbles: true})); }
	);

	await page.locator('.terrain-panel').evaluate(el => el.open = true);
	await page.locator('[data-survey]').evaluate(el => el.open = true);
	await page.locator('[data-analyze]').evaluate(el => el.click());
	await expect(page.locator('[data-survey-note]')).toContainText('steeper than 30°', {timeout: slow(90000)});
	expect((await status(page)).generation).toBe(initial.generation);
	const url = new URL(await page.locator('[data-view-link]').getAttribute('href'));
	expect(JSON.parse(url.searchParams.get('landform')).ridgeStretch).toBe(3);

	await page.locator('[data-fit-water]').evaluate(el => el.click());
	await expect(page.locator('[data-survey-note]')).toContainText('water level updated');
	await page.goto(url.href);
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(90000)});
	await expect.poll(async() => (await status(page)).recipe.ridgeStretch, {timeout: slow(90000)}).toBe(3);

	const [x,z] = url.searchParams.get('camera').split(',').map(Number);
	const pose = (await status(page)).camera.position;
	expect([pose[0],pose[2]]).toEqual([x,z]);
});

test('Limestone Plain generates its skyline and round-trips as a named preset', async({page}) => {
	await page.setViewportSize({width: 720, height: 460});
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});

	const preset = page.locator('[name="preset"]');
	const seed = page.locator('[name="seed"]');
	await preset.selectOption({label: 'Limestone Plain'});
	await expect(seed).toHaveValue('limestone-plain');
	await expect(page.locator('[name="floorWidth"]')).toHaveValue('0.18');
	await expect(page.locator('[data-landform] :invalid')).toHaveCount(0);

	await press(page, 'generate');
	await expect.poll(async() => (await status(page)).recipe.preset).toBe('limestone');
	const {surfaceLayers} = await status(page);
	expect(surfaceLayers[0]).toMatchObject({color: '#566b40', pattern: 'fractal'});
	const veins = surfaceLayers.find(layer => layer.pattern === 'veins');
	expect(surfaceLayers[veins.parent].color).toBe('#8a9193');
	const document = await save(page);

	expect(document.landscape.recipe).toMatchObject({
		seed: 'limestone-plain'
		, version: 2
		, heightScale: 3950
		, wallWidth: .91
		, terraceSpacing: 175
		, terraceStrength: .44
	});

	expect(document.camera.position).toEqual([2440, 105, -4880]);
	expect(document.settings).toMatchObject({grassColor: '#566b40', snowline: 3000, waterLevel: -40, azimuth: 106});
	await preset.selectOption('coast');
	await expect(seed).toHaveValue('first-light');
	await seed.fill('my-karst');
	await preset.selectOption('limestone');
	await expect(seed).toHaveValue('my-karst');

	await load(page, fixture());
	await load(page, document);
	await expect(preset).toHaveValue('limestone');
	await expect(seed).toHaveValue('limestone-plain');
	await seed.fill('another-plain');
	await press(page, 'generate');

	const reseeded = {...document.landscape.recipe, seed: 'another-plain'};

	await expect.poll(async() => (await status(page)).recipe).toEqual(reseeded);
});

const surfacePresetPairs = [
	[{label: 'Basalt Fjords', name: 'basalt-fjords', layer: 'basalt-faces'}
		, {label: 'Amber Dunes', name: 'amber-dunes', layer: 'wind-ripples'}
	]
	, [{label: 'Arctic Meltwater', name: 'arctic-meltwater', layer: 'glacier-ice'}
		, {label: 'Tidal Lagoon', name: 'tidal-lagoon', layer: 'seagrass-beds'}
	]

	, [{label: 'Red Mesas', name: 'red-mesas', layer: 'cap-rock'}
		, {label: 'Heather Moor', name: 'heather-moor', layer: 'peat-banks'}
	]
	, [{label: 'Salt Pans', name: 'salt-pans', layer: 'salt-crust'}
		, {label: 'Cinder Highlands', name: 'cinder-highlands', layer: 'oxidized-scoria'}
	]

	, [{label: 'Rolling Prairie', name: 'rolling-prairie', layer: 'green-swales'}
		, {label: 'River Valley & Floodplain', name: 'river-valley', layer: 'gravel-bars'}
	]
	, [{label: 'Wooded Foothills', name: 'wooded-foothills', layer: 'woodland-canopy'}
		, {label: 'High Desert Steppe', name: 'high-desert-steppe', layer: 'sagebrush'}
	]

	, [{label: 'Alaska Range', name: 'alaska-range', layer: 'firn-snowfields'}
		, {label: 'Chalk Headlands', name: 'chalk-headlands', layer: 'flint-nodules'}
	]
	, [{label: 'Karst Bay', name: 'karst-bay', layer: 'rain-streaks'}
		, {label: 'Tepui Highlands', name: 'tepui-highlands', layer: 'algae-streaks'}
	]

	, [{label: 'Painted Badlands', name: 'painted-badlands', layer: 'rills'}
		, {label: 'Emerald Ridges', name: 'emerald-ridges', layer: 'mossy-cliffs'}
	]
	, [{label: 'Autumn Folds', name: 'autumn-folds', layer: 'hemlock-stands'}
		, {label: 'Namib Coast', name: 'namib-coast', layer: 'wind-ripples'}
	]

	, [{label: 'Black Sand Coast', name: 'black-sand-coast', layer: 'basalt-scree'}
		, {label: 'Yardang Desert', name: 'yardang-desert', layer: 'clay-flanks'}
	]
	, [{label: 'Terrace Farms', name: 'rice-terraces', layer: 'earth-bunds'}
		, {label: 'Boreal Lakes', name: 'boreal-lakes', layer: 'bog-margins'}
	]
	, [{label: 'Paamayim Nekudotayim', name: 'paamayim-nekudotayim', layer: 'red-earth'}
		, {label: 'Rolling Prairie', name: 'rolling-prairie', layer: 'green-swales'}
	]
];

for(const [first, second] of surfacePresetPairs)
{
	test(
		`${first.label} and ${second.label} are available as landscapes and as independent surface presets`
		, async({page}) => {
			await page.setViewportSize({width: 700, height: 440});
			await page.goto('/games/terrain-sandbox/');
			await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
			const picker = page.locator('[name="preset"]');

			for(const {label, name, layer} of [first, second])
			{
				await picker.selectOption({label});
				await expect(page.locator('[name="seed"]')).toHaveValue(name);
				await expect(page.locator('[data-landform] :invalid')).toHaveCount(0);

				await press(page, 'generate');
				await expect.poll(async() => (await status(page)).surfacePreset).toBe(name);
				const doc = await save(page);
				expect(doc.landscape.recipe).toMatchObject({preset: name, seed: name});
				expect(doc.surface.layers.map(row => row.id)).toContain(layer);
			}

			await labPage(page, 'Surface');
			await page.getByLabel('Material preset', {exact: true}).selectOption({label: first.label});
			await page.getByRole('button', {name: 'Load preset surface', exact: true}).click();
			await expect.poll(async() => (await status(page)).surfacePreset).toBe(first.name);
			expect((await status(page)).recipe.preset).toBe(second.name);
		}
	);
}

test('a coastal angle and offset survive reload and reset on a new canyon', async({page}) => {
	await page.setViewportSize({width: 640, height: 400});
	await boot(page);
	await labPage(page, 'Landscape');
	await page.locator('[name="preset"]').selectOption('paamayim-nekudotayim');
	await page.getByText('Landform parameters', {exact: true}).click();
	const angle = page.getByLabel('Shoreline angle · °');
	const offset = page.getByLabel('Shoreline offset · mi');
	await expect(angle).toHaveValue('0');
	await expect(offset).toHaveValue('0');

	await angle.fill('27');
	await offset.fill('0.5');
	await press(page, 'generate');
	await expect.poll(async() => (await status(page)).recipe.coastBearing).toBe(27);
	const document = await save(page);
	expect(document.landscape.recipe.coastOffset).toBeCloseTo(804.672, 6);

	await load(page, document);
	await expect(angle).toHaveValue('27');
	await expect(offset).toHaveValue('0.5');

	await page.locator('[name="preset"]').selectOption('canyon');
	await press(page, 'generate');
	await expect.poll(async() => (await status(page)).recipe.surround).toBe('plateau');
	expect((await status(page)).recipe).not.toHaveProperty('coastOffset');
});

test('landform parameters and nested colors survive a save and reload', async({page}) => {
	await page.setViewportSize({width: 720, height: 460});
	await boot(page);
	await labPage(page, 'Landscape');
	await page.locator('[name="preset"]').selectOption('canyon');
	await page.getByText('Landform parameters', {exact: true}).click();
	const frequency = page.getByLabel('Base frequency · cycles/mi');
	await expect(frequency).toHaveValue('0.402');

	const offsetX = page.getByLabel('X noise offset · mi');
	const offsetZ = page.getByLabel('Z noise offset · mi');
	await expect(offsetX).toHaveValue('0');
	await expect(offsetZ).toHaveValue('0');
	await offsetX.fill('1.25');
	await offsetZ.fill('-0.5');

	const terrace = page.getByLabel('Terrace spacing · ft');
	await expect(terrace).toHaveValue('262');
	const wall = page.getByLabel('Wall width', {exact: true});
	await expect(wall).toHaveValue('0.006');
	await wall.press('ArrowUp');
	await expect(wall).toHaveValue('0.0061');
	await wall.fill('0.0085');

	await page.getByRole('combobox', {name: 'Surround', exact: true}).selectOption('plateau');
	await press(page, 'generate');
	await expect.poll(async() => (await status(page)).recipe.wallWidth).toBe(.0085);
	await expect.poll(async() => (await status(page)).recipe.version).toBe(2);

	await labPage(page, 'Surface');
	const layers = page.locator('[data-layer-fields] [data-layer]');
	const child = layers.nth(1);
	await child.locator('summary').click();
	await child.locator('[data-layer-key="parent"]').selectOption('canyon-dust');
	await child.locator('[data-layer-key="color"]').fill('#7e513d');
	await child.getByRole('combobox', {name: 'Pattern',exact: true}).selectOption('streaks');

	await child.locator('[data-layer-key="patternColor"]').fill('#2f2120');
	await child.locator('[data-layer-key="patternAmount"]').fill('0.7');
	await child.locator('[data-layer-key="patternScale"]').fill('18');
	await child.locator('[data-layer-key="patternStretch"]').fill('6');
	await child.getByLabel('Reflection strength · 0–1', {exact: true}).fill('0.8');
	await child.getByLabel('Reflection roughness · 0–1', {exact: true}).fill('0.22');

	await page.getByRole('button', {name: 'Apply layers', exact: true}).click();
	await expect.poll(async() => (await status(page)).surfaceLayers[1].color).toBe('#7e513d');

	const document = await save(page);
	expect(document.version).toBe(5);
	expect(document.landscape.recipe.wallWidth).toBe(.0085);
	expect(document.landscape.recipe.noiseOffsetX).toBeCloseTo(2011.68, 9);
	expect(document.landscape.recipe.noiseOffsetZ).toBeCloseTo(-804.672, 9);
	expect(document.landscape.recipe.terraceSpacing).toBe(80);
	expect(document.landscape.recipe.baseFrequency).toBe(1/4000);
	expect(document.landscape.recipe.surround).toBe('plateau');

	expect(document.surface.layers[1]).toMatchObject({
		color: '#7e513d'
		, parent: 'canyon-dust'
		, pattern: 'streaks'
		, patternColor: '#2f2120'
		, patternAmount: .7
		, patternScale: 5.4864
		, patternStretch: 6

		, reflectivity: .8
		, roughness: .22
	});

	await load(page, fixture());
	await load(page, document);

	await expect.poll(async() => (await status(page)).surfaceLayers).toEqual(document.surface.layers.map(row => ({
		...row
		, parent: row.parent===-1 ? -1 : document.surface.layers.findIndex(parent => parent.id===row.parent)
	})));

	await expect(wall).toHaveValue('0.0085');
	await expect(offsetX).toHaveValue('1.25');
	await expect(offsetZ).toHaveValue('-0.5');
});

test('the signed clipmap grid covers the ground after relocation', async({page}) => {
	await page.setViewportSize({width: 640, height: 420});
	await boot(page);
	const doc = fixture();
	doc.landscape.recipe.worldSize = 4096;
	doc.landscape.recipe.spacing = 1;

	doc.settings.quality = 1;
	doc.settings.waterLevel = -50;
	doc.settings.elevation = 55;
	doc.version = 4;
	doc.layers = [{color: '#da492b'}];

	// The control hints, the Lab panel are bluish and would count as sky in the crop below.
	await page.addStyleTag({
		content: '.terrain-panel, .terrain-hud, .terrain-control-hints'
			+ ' { visibility: hidden !important; }'
	});

	for(const position of [[-701, 550, -703], [709, 550, 717]])
	{
		doc.camera = {position, yaw: .71, pitch: -1.52};
		await load(page, doc);
		const result = await settled(page);
		expect(result.renderer.visible).toBeGreaterThan(4);
		expect(result.renderer.proceduralVertexBytes).toBe(0);

		// The settled state can be published a frame before the canvas shows it. The capture repeats until the
		// ground is whole. A lasting hole still fails when the limit runs out.
		await expect.poll(async() => {
			const image = PNG.sync.read(await canvas(page).screenshot());
			let sky = 0;

			// Left-hand crop is clear of the controls. A missing triangle in this down-facing
			// view shows the sky's blue or the blue clear color through the red ground.
			for(let y = 45; y < image.height - 110; ++y)
			for(let x = 35; x < 265; ++x)
			{
				const index = 4 * (y * image.width + x);

				if(image.data[index + 2] > image.data[index] + 5) ++sky;
			}

			return sky;
		}).toBe(0);
	}
});

test('the coastal palette shows inland grass and shore sand', async({page}) => {
	await page.setViewportSize({width: 640, height: 460});
	await boot(page);
	const coast = fixture();
	Object.assign(coast.settings, {waterLevel: -40, waterChoppiness: 0, elevation: 55});
	await load(page, coast);
	await settled(page);

	// The expanded control window can cover the previous sample point at this viewport.
	const overlays = page.locator('.terrain-panel, .terrain-hud');
	await overlays.evaluateAll(nodes => nodes.forEach(node => { node.style.visibility = 'hidden'; }));


	const groundColor = async() => {
		const image = PNG.sync.read(await canvas(page).screenshot());
		const offset = 4 * (Math.floor(image.height * .42) * image.width + Math.floor(image.width * .3));

		return [...image.data.subarray(offset, offset + 3)];
	};

	let [red, green, blue] = await groundColor();
	expect(green).toBeGreaterThan(red + 5);
	expect(green).toBeGreaterThan(blue + 5);

	await canvas(page).evaluate(element => element.terrainSandboxDebug.values({waterLevel: -2}));
	await expect.poll(async() => (await status(page)).settings.waterLevel).toBe(-2);
	await settled(page);
	[red, green, blue] = await groundColor();
	expect(red).toBeGreaterThan(green + 5);
	expect(green).toBeGreaterThan(blue + 5);
});

test('Mountain Ridges shades lichen and custom layers can stipple their interiors', async({page}) => {
	await page.setViewportSize({width: 520, height: 360});
	await boot(page);
	const mountain = fixture();

	Object.assign(mountain.landscape.recipe, {
		preset: 'mountain'
		, seed: 'visual-mountain'
		, worldSize: 8192
		, spacing: 2
		, heightScale: 1400
		, baseFrequency: 1/2200
		, surround: 'mountains'
	});

	Object.assign(mountain.settings, {lichenAmount: 0, waterLevel: 0, elevation: 45, azimuth: 140});
	mountain.camera = {position: [-1880,235,-1328], yaw: -2.02, pitch: -.42};
	await load(page, mountain);

	await page.locator('.terrain-panel, .terrain-hud').evaluateAll(nodes => nodes.forEach(node => {
		node.style.visibility = 'hidden';
	}));

	const view = canvas(page);

	const capture = async() => {
		await settled(page);

		return PNG.sync.read(await view.screenshot()).data;
	};

	const changedFraction = (first, second) => {
		let changed = 0;

		for(let i = 0; i < first.length; i += 4)
			if(Math.abs(first[i+1]-second[i+1]) > 2) changed++;

		return changed/(first.length/4);
	};

	const withoutLichen = await capture();
	await view.evaluate(el => el.terrainSandboxDebug.values({lichenAmount: 1}));
	await expect.poll(async() => (await status(page)).settings.lichenAmount).toBe(1);
	const withLichen = await capture();
	const stack = (await status(page)).surfaceLayers;

	await view.evaluate(
		(el, layers) => el.terrainSandboxDebug.action({type: 'surface-layers',layers,request: 17})
		, stack
	);

	await expect.poll(async() => (await status(page)).materialReply).toBe(17);
	expect(Buffer.compare(withLichen, await capture())).toBe(0);
	expect(changedFraction(withLichen, withoutLichen)).toBeGreaterThan(.01);

	// One unbounded layer gives the pattern no edges to hide behind.

	const setStipple = async amount => {
		await view.evaluate(
			(el, patternAmount) => el.terrainSandboxDebug.action({
				type: 'surface-layers'
				, layers: [{
					color: '#aa906f'

					, pattern: 'stipple'
					, patternColor: '#514431'
					, patternScale: 1.6
					, patternAmount
				}]
			})
			, amount
		);

		const stippled = {pattern: 'stipple', patternAmount: amount};

		await expect.poll(async() => (await status(page)).surfaceLayers[0]).toMatchObject(stippled);

		return capture();
	};

	const solidRock = await setStipple(0);
	const stippledRock = await setStipple(.8);
	expect(changedFraction(solidRock, stippledRock)).toBeGreaterThan(.02);
	await view.evaluate(el => el.terrainSandboxDebug.action({type: 'surface-layers'}));
	await expect.poll(async() => (await status(page)).surfaceLayers[0].color).not.toBe('#aa906f');
	expect(changedFraction(await capture(), withLichen)).toBeLessThan(.005);
});

test('the distant face in the default canyon stays sunlit at the starting viewpoint', async({page}) => {
	test.setTimeout(slow(150_000));
	await page.setViewportSize({width: 960,height: 600});
	await page.goto('/games/terrain-sandbox/');
	const view = canvas(page);
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});

	await (await field(page, '[name="preset"]')).selectOption('canyon');
	await press(page, 'generate');
	await expect.poll(async() => (await status(page)).recipe.preset).toBe('canyon');
	await press(page, 'pause');
	await settled(page);

	// This sunlit sandstone band is about six kilometers away. The coarse mesh used
	// to drop a blue triangle into it until the camera had traveled about 1.2 km.
	const image = PNG.sync.read(await view.screenshot());
	const cx = Math.round(image.width/2 - image.height*11/561);
	const cy = Math.round(image.height*203/561);

	for(let y = cy-1; y<=cy+1; y++)
	{
		const adjacent = image.data[4*(image.width*y+cx-6)];

		for(let x = cx-1; x<=cx+1; x++)
			expect(Math.abs(image.data[4*(image.width*y+x)]-adjacent)).toBeLessThan(28);
	}
});

test('the F5 keeps the canyon wall in the fine grid as it flies past clipmap joins', async({page}) => {
	test.setTimeout(slow(180_000));
	await page.setViewportSize({width: 720, height: 440});
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await boot(page);

	const canyon = fixture();
	canyon.landscape.recipe = {
		preset: 'canyon'
		, version: 2
		, seed: 'visual-canyon'
		, heightScale: 650
		, baseFrequency: 1/4000
		, terraceSpacing: 80
		, waterLevel: -450
	};

	canyon.settings.quality = 1;
	canyon.camera = {position: [791,570,-1771], yaw: .09, pitch: -.38};
	await load(page, canyon);

	// This wall is about 1.5 km from the starting camera. The old 64 m mesh smoothed
	// the ledges and changed their shape as the aircraft advanced.

	const wallSpacing = ({renderer}) => renderer.visibleCoverage.find(
		([left,front,size]) => left <= 1867 && 1867 < left+size && front <= -3217 && -3217 < front+size
	)?.[3];

	const before = await settled(page);
	expect(wallSpacing(before)).toBeLessThanOrEqual(16);

	await press(page, 'jet');
	await expect.poll(async() => (await status(page)).mode).toBe('jet');
	await canvas(page).focus();
	await page.keyboard.press('v');
	await expect.poll(async() => (await status(page)).jetView).toBe('cockpit');

	const initial = await status(page);
	await expect.poll(async() => (await status(page)).jet.z, {timeout: slow(90_000)}).toBeLessThan(initial.jet.z - 65);
	const moving = await status(page);
	expect(moving.renderer.pending).toBe(0);
	expect(moving.renderer.visible).toBe(before.renderer.visible);
	expect(wallSpacing(moving)).toBeLessThanOrEqual(16);
	expect(moving.renderer.proceduralVertexBytes).toBe(0);
	expect(errors).toEqual([]);
});

test('the wider landscape can be generated, saved, and flown beyond the original boundary', async({page}) => {
	test.setTimeout(slow(180_000));
	await page.setViewportSize({width: 640, height: 420});
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await boot(page);

	await labPage(page, 'Landscape');
	const worldSize = page.getByRole('combobox', {name: 'World size', exact: true});
	await expect(worldSize).toHaveValue('128');
	await worldSize.selectOption('65536');
	await page.locator('[name="preset"]').selectOption('canyon');
	await expect(worldSize).toHaveValue('65536');
	await press(page, 'generate');
	await expect.poll(async() => (await status(page)).recipe.worldSize).toBe(65536);

	const wide = await save(page);
	expect(wide.landscape.recipe.worldSize).toBe(65536);
	wide.camera = {position: [32550,850,-32000], yaw: Math.PI/2, pitch: -.22};
	await load(page, wide);
	const nearEdge = await settled(page);
	expect(nearEdge.camera.position[0]).toBe(32550);
	expect(nearEdge.camera.position[2]).toBe(-32000);
	expect(nearEdge.renderer.visible).toBeGreaterThan(0);
	await expect(worldSize).toHaveValue('65536');

	await canvas(page).focus();
	await page.keyboard.press('j');
	await expect.poll(async() => (await status(page)).mode).toBe('jet');
	await expect.poll(async() => (await status(page)).jet.x).toBeGreaterThan(32550);
	await page.keyboard.press('n');
	await expect.poll(async() => (await status(page)).jetWideMap).toBe(true);
	await expect(page.locator('.terrain-flight-map')).toBeVisible();
	expect(await canvas(page).evaluate(element => element.getContext('webgl2').getError())).toBe(0);
	expect(errors).toEqual([]);
});

test('a relief-only layer changes sun shading while a painted road keeps its ink and normal', async({page}) => {
	await page.setViewportSize({width: 480,height: 360});
	await boot(page);
	const road = {type: 'road',points: [[-60,0,0],[60,0,0]],width: 14,shoulder: 4,crown: 0};
	const doc = fixture({history: [[road]],revision: 1});
	doc.version = 4;
	doc.layers = [{id: 'sand',name: 'Sand',color: '#9e8053'}];
	Object.assign(doc.settings, {waterLevel: -25,waterChoppiness: 0,elevation: 27,azimuth: 100,roadColor: '#545150'});
	doc.camera = {position: [0,45,0],yaw: 0,pitch: -1.52};
	await load(page, doc);

	const overlays = page.locator('.terrain-panel, .terrain-hud');
	await overlays.evaluateAll(nodes => nodes.forEach(node => { node.style.visibility = 'hidden'; }));

	const view = canvas(page);

	const image = async() => {
		await settled(page);

		return PNG.sync.read(await view.screenshot());
	};

	const before = await image();
	const relief = {
		id: 'ripples'
		, name: 'Sand ripples'
		, parent: 'sand'

		, channel: 'relief'
		, relief: 'pattern'
		, pattern: 'ripples'
		, patternScale: 4
		, patternAmount: 1
		, strength: 4
	};

	await view.evaluate(
		(e, layers) => e.terrainSandboxDebug.action({type: 'surface-layers',layers})
		, [...doc.layers,relief]
	);

	await expect.poll(async() => (await status(page)).surfaceLayers.length).toBe(2);
	const after = await image();

	const difference = (y0, y1) => {
		let sum = 0,count = 0;

		for(let y = Math.floor(y0*before.height); y<y1*before.height; y++)
		for(let x = 90; x<before.width-90; x++)
		{
			const i = 4*(y*before.width+x);
			sum += Math.abs(before.data[i]-after.data[i]);
			count++;
		}

		return sum/count;
	};

	expect(difference(.46, .51)).toBeLessThan(.1);
	expect(difference(.18, .26)).toBeGreaterThan(1);
	await view.evaluate(e => e.terrainSandboxDebug.values({azimuth: 280}));
	await expect.poll(async() => (await status(page)).settings.azimuth).toBe(280);
	const rotated = await image();
	expect(rotated.data.equals(after.data)).toBe(false);
});

test('car sounds both exhaust banks, skids on pavement and raises dust', async({page}, testInfo) => {
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	page.on('console', message => { if(message.type() === 'error') errors.push(message.text()); });

	await page.setViewportSize({width: 760, height: 480});

	await page.addInitScript(() => {
		// Observe the PHAR's running audio graph, including PCM at the output.
		const probe = window.driveAudio = {buffers: 0, live: new Set(), starts: 0, skids: 0, analyser: null};
		const decode = BaseAudioContext.prototype.decodeAudioData;

		BaseAudioContext.prototype.decodeAudioData = async function(...args) {
			const buffer = await decode.apply(this, args);
			probe.buffers++;

			return buffer;
		};

		const analysers = new WeakMap();
		const connect = AudioNode.prototype.connect;

		AudioNode.prototype.connect = function(destination, ...args) {
			if(destination instanceof AudioDestinationNode && this instanceof GainNode && !analysers.has(this.context))
			{
				const analyser = this.context.createAnalyser();
				analyser.fftSize = 8192;
				analyser.smoothingTimeConstant = 0;
				connect.call(this, analyser);
				analysers.set(this.context, analyser);
			}

			return connect.call(this, destination, ...args);
		};

		const start = AudioBufferSourceNode.prototype.start;

		AudioBufferSourceNode.prototype.start = function(...args) {
			if(this.loop && this.buffer)
			{
				probe.live.add(this);

				if(this.buffer.numberOfChannels === 2 && Math.abs(this.buffer.duration - 1) < .001)
				{
					probe.analyser = analysers.get(this.context);
					probe.starts++;
				}

				if(Math.abs(this.buffer.duration - 2.92) < .001) probe.skids++;

				this.addEventListener('ended', () => probe.live.delete(this), {once: true});
			}

			return start.apply(this, args);
		};
	});

	await boot(page);
	const dry = fixture();
	dry.landscape.recipe.worldSize = 512;
	dry.settings.waterLevel = -5;
	dry.camera = {position: [0,30,0],yaw: Math.PI,pitch: -.4};
	await load(page, dry);
	const view = canvas(page);

	await view.evaluate(element => {
		const gl = element.getContext('webgl2'), draw = gl.drawArraysInstanced.bind(gl);
		element.dustPixels = 0;

		gl.drawArraysInstanced = (mode, first, count, instances) => {
			const isDust = count === 6 && instances >= 6 && element.dustPixels < 30
				&& gl.getUniformLocation(gl.getParameter(gl.CURRENT_PROGRAM), 'clock') !== null;

			if(!isDust) return draw(mode, first, count, instances);

			const w = gl.drawingBufferWidth, h = gl.drawingBufferHeight;

			const pixels = () => {
				const bytes = new Uint8Array(w*h*4);
				gl.readPixels(0, 0, w, h, gl.RGBA, gl.UNSIGNED_BYTE, bytes);

				return new Uint32Array(bytes.buffer);
			};

			const before = pixels();
			draw(mode, first, count, instances);
			element.dustPixels = pixels().reduce((sum, color, i) => sum + Number(color !== before[i]), 0);
		};
	});

	await press(page, 'car');
	await expect.poll(async() => (await status(page)).car?.rpm).toBe(950);
	await expect.poll(() => page.evaluate(() => window.driveAudio.buffers)).toBe(2);
	await expect.poll(() => page.evaluate(() => window.driveAudio.starts)).toBe(1);

	const firingHz = () => page.evaluate(() => {
		const analyser = window.driveAudio.analyser;

		if(!analyser) return 0;

		const bins = new Float32Array(analyser.frequencyBinCount);
		analyser.getFloatFrequencyData(bins);
		const peak = bins.indexOf(Math.max(...bins));

		return peak*analyser.context.sampleRate/analyser.fftSize;
	});

	/** At idle each bank fires at 47.5 Hz. That note or its octave leads. */
	const firing = hz => [47.5, 95].some(note => Math.abs(hz - note) < 7);
	await expect.poll(async() => firing(await firingHz())).toBe(true);

	await page.locator('.terrain-panel[open] > summary').click();
	await view.focus();
	await page.keyboard.down('w');
	await page.keyboard.down('Shift');
	await expect.poll(() => view.evaluate(element => element.dustPixels)).toBeGreaterThan(30);
	await expect.poll(firingHz).toBeGreaterThan(107);
	expect(await page.evaluate(() => window.driveAudio.starts)).toBe(1);
	await page.keyboard.down('d');
	await expect.poll(async() => (await status(page)).car.roll).toBeGreaterThan(.025);
	await page.screenshot({path: testInfo.outputPath('tire-dust.png')});

	await page.keyboard.up('d');
	await page.keyboard.up('Shift');
	await page.keyboard.up('w');
	await page.keyboard.press('p');
	await expect.poll(() => page.evaluate(() => window.driveAudio.live.size)).toBe(0);
	await expect.poll(() => page.evaluate(() => window.driveAudio.analyser.context.state)).toBe('suspended');

	await page.keyboard.press('p');
	await expect.poll(() => page.evaluate(() => window.driveAudio.live.size)).toBeGreaterThan(0);

	const road = fixture(
		{history: [[{type: 'road',points: [[0,0,-90],[0,0,90]],width: 10,shoulder: 1,crown: 0}]],revision: 1}
	);

	road.landscape.recipe.worldSize = 512;
	road.settings.waterLevel = -5;
	road.camera = dry.camera;
	await load(page, road);
	await press(page, 'car');
	await view.focus();

	await page.keyboard.down('w');
	await expect.poll(async() => (await status(page)).car?.speed ?? 0).toBeGreaterThan(6);
	await page.keyboard.up('w');

	// Launch can scrub the rear tires. Wait for it to finish so the lock must start its own voice.
	await expect.poll(
		() => page.evaluate(
			() => [...window.driveAudio.live].some(node => node.buffer && Math.abs(node.buffer.duration - 2.92) < .001)
		)
	).toBe(false);

	const previousSkids = await page.evaluate(() => window.driveAudio.skids);
	await page.keyboard.down('Space');
	await expect.poll(() => page.evaluate(() => window.driveAudio.skids)).toBeGreaterThan(previousSkids);
	await page.keyboard.up('Space');

	await page.keyboard.press('f');
	await expect.poll(async() => (await status(page)).mode).toBe('fly');
	await expect.poll(() => page.evaluate(() => window.driveAudio.live.size)).toBe(0);
	expect(await page.evaluate(() => window.driveAudio.buffers)).toBe(2);
	expect(errors).toEqual([]);
});

test('rendered exhaust holds a steady note and follows an upshift through the throttle cut', async({page}) => {
	const synth = new URL('../../games/terrain-sandbox/browser/car-audio.mjs', import.meta.url);
	const module = 'data:text/javascript;base64,' + (await fs.readFile(synth)).toString('base64');
	const autoload = fileURLToPath(new URL('../../games/terrain-sandbox/autoload.php', import.meta.url));

	const file = new URL('../../games/terrain-sandbox/assets/car-audio/flat-twelve.wav', import.meta.url);
	const wav = await fs.readFile(file);

	const targets = JSON.parse(execFileSync('php', ['-r'
		, `
		require $argv[1];
		use TerrainSandbox\\CarEngineSound;
		$states = [[2500,1],[2500,0],[7400,1],[5650,0],[5650,1],[8000,1]];
		echo json_encode(array_map(fn($s) => CarEngineSound::controls($s[0],$s[1],0), $states));
	`
		, autoload
	], {encoding: 'utf8'}));

	const measured = await page.evaluate(async({module, wav, targets}) => {
		const {startEngine} = await import(module);
		const sampleRate = 44100, context = new OfflineAudioContext(1, 5*sampleRate, sampleRate);
		const recording = await context.decodeAudioData(Uint8Array.from(atob(wav), char => char.charCodeAt(0)).buffer);

		const tones = targets.map(([cycle,level,cutoff,bite]) => ({cycle, level, cutoff, bite}));

		const engine = startEngine(context, recording, tones[0]);
		const stops = [.9,1.6,2.45,3.05,3.65,4.45].map(t => context.suspend(t));
		const rendered = context.startRendering();

		for(const [i, stop] of stops.entries())
		{
			await stop;

			if(i+1 < tones.length) engine.update(tones[i+1]);
			else engine.stop();

			await context.resume();
		}

		const pcm = (await rendered).getChannelData(0);

		const section = (time, duration) => pcm.subarray(
			Math.round(time*sampleRate)
			, Math.round((time+duration)*sampleRate)
		);

		const rms = wave => Math.sqrt(wave.reduce((sum, x) => sum+x*x, 0)/wave.length);

		function spectrum(time, shaftHz)
		{
			const samples = section(time, .36);
			const wave = samples.map((v, i) => v*(.5-.5*Math.cos(2*Math.PI*i/(samples.length-1))));
			const binHz = sampleRate/wave.length, cycleHz = shaftHz/2;
			// Parseval's identity gives total one-sided power with the same normalization as the bins below.
			const total = wave.reduce((sum, x) => sum+x*x, 0)*wave.length/2;
			let loudest = 0, peak = 0, bass = 0, overtones = 0, broadband = 0;
			// Strongest bin within one bin of the shaft rate, the growl, the note (one bank's firings) and its octave.
			const lines = {shaft: 0, growl: 0, note: 0, octave: 0};

			/** Whether a bin lies within one bin of an engine order. */
			const near = (hz, order) => Math.abs(hz - order*shaftHz) <= binHz;

			for(let bin = Math.ceil(30/binHz); bin*binHz <= 5000; bin++)
			{
				// Goertzel power for this frequency bin.
				const coefficient = 2*Math.cos(2*Math.PI*bin/wave.length);
				let previous = 0, older = 0;

				for(let i = 0; i < wave.length; i++)
				{
					const next = wave[i] + coefficient*previous - older;
					older = previous;
					previous = next;
				}

				const energy = previous*previous + older*older - coefficient*previous*older;
				const hz = bin*binHz;

				if(hz >= 40 && hz < 160) bass += energy;

				for(const [line, order] of [['shaft', 1], ['growl', 1.5], ['note', 3], ['octave', 6]])
				if(near(hz, order)) lines[line] = Math.max(lines[line], energy);

				if(hz >= 1000) overtones += energy;

				// Exclude the Hann main lobe around each harmonic of the four-stroke cycle.
				if(hz >= 700 && hz <= 4000 && Math.abs(hz - Math.round(hz/cycleHz)*cycleHz) > 2*binHz)
				{
					broadband += energy;
				}

				if(energy > loudest)
				{
					loudest = energy;
					peak = hz;
				}
			}

			return {
				peak
				, note: peak/(3*shaftHz)
				, bass: bass/total
				, overtones: overtones/total
				, broadband: broadband/total

				, growl: 10*Math.log10(lines.growl/lines.note)
				, octave: 10*Math.log10(lines.octave/lines.note)
				, shaft: 10*Math.log10(lines.shaft/lines.note)
			};
		}

		const levels = Array.from({length: 13}, (_, i) => rms(section(.2+i*.05, .05))).sort((a, b) => a-b);

		return {
			spectra: [.3,1.1,1.9,2.66,3.22,3.92].map((time, i) => spectrum(time, 2*tones[i].cycle))
			, variation: 20*Math.log10(levels.at(-2)/levels[1])
			, pull: rms(section(.3, .5))
			, coast: rms(section(1.1, .4))
			, stopped: rms(section(4.65, .15))
		};
	}, {module, wav: wav.toString('base64'), targets});

	// Every state sounds one bank's firings as the note, with a growl an octave below, a quieter octave above, and no
	// hum at the shaft's rotation rate.
	for(const spectrum of measured.spectra)
	{
		expect(Math.abs(spectrum.note-1)).toBeLessThan(.01);
		expect(spectrum.growl).toBeGreaterThan(-10);
		expect(spectrum.growl).toBeLessThan(0);
		expect(spectrum.octave).toBeLessThan(-4);
		expect(spectrum.shaft).toBeLessThan(-18);
	}

	// At high revs the exhaust grows brighter while the power stays in the firing harmonics.
	for(const i of [2,5])
	{
		expect(measured.spectra[i].bass).toBeLessThan(.05);
		expect(measured.spectra[i].overtones).toBeGreaterThan(.015);
		expect(measured.spectra[i].overtones).toBeLessThan(.15);
		expect(measured.spectra[i].broadband).toBeLessThan(.002);
	}

	// The throttle cut quiets the upper harmonics.
	expect(measured.spectra[3].overtones).toBeLessThan(.6*measured.spectra[4].overtones);

	expect(measured.variation).toBeLessThan(1.5);
	expect(measured.pull).toBeGreaterThan(1.3*measured.coast);
	expect(measured.coast).toBeGreaterThan(.005);
	expect(measured.stopped).toBeLessThan(.00001);
});

test('a single sounding burst moves between ears with a direction-dependent arrival time', async({page}) => {
	const file = new URL('../../games/terrain-sandbox/browser/car-audio.mjs', import.meta.url);
	const module = 'data:text/javascript;base64,' + (await fs.readFile(file)).toString('base64');

	const hits = await page.evaluate(async module => {
		const {playBurstTap} = await import(module);
		const rate = 48000, context = new OfflineAudioContext(2, rate, rate);
		const buffer = context.createBuffer(1, rate, rate);
		const times = [.04,.28,.53,.78];

		for(const t of times) buffer.getChannelData(0)[Math.round(t*rate)] = .7;

		const voice = playBurstTap(context, buffer, context.destination, 0, 1, .8, 9000, 1);
		const stops = [.08,.33,.58].map(t => context.suspend(t));
		const render = context.startRendering();
		const changes = [[.2,2000,1],[.8,9000,-1],[.8,9000,0]];

		for(const [i, stop] of stops.entries())
		{
			await stop;
			voice.update(...changes[i], 1);
			await context.resume();
		}

		const sound = await render;

		return times.map(t => [0,1].map(channel => {
			const start = Math.round(t*rate);
			const samples = sound.getChannelData(channel).slice(start, start+360).map(Math.abs);
			const peak = Math.max(...samples);

			return {peak, time: samples.indexOf(peak)};
		}));
	}, module
	);

	const delays = hits.map(([left,right]) => left.time-right.time);
	expect(delays[0]).toBeCloseTo(115, 0);
	// Fractional-sample interpolation can move the filtered peak by one sample.
	expect(Math.abs(delays[1]-delays[0])).toBeLessThanOrEqual(1);
	expect(delays[2]).toBe(-delays[0]);
	expect(delays[3]).toBe(0);
	expect(hits[1][1].peak).toBeLessThan(hits[0][1].peak/4);
	expect(hits[2][0].peak).toBeGreaterThan(5*hits[2][1].peak);
	expect(hits[3][0].peak).toBeCloseTo(hits[3][1].peak, 4);
});

test('record a terrain run, save it, and replay it without moving the live camera', async({page}) => {
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));

	page.on(
		'console'
		, msg => { if(/PHP Fatal error|Uncaught RuntimeException/.test(msg.text())) errors.push(msg.text()); }
	);

	await page.setViewportSize({width: 720,height: 480});
	await boot(page);
	await press(page, 'demo-record');
	await expect.poll(async() => (await status(page)).demo.recording).toBe(true);

	const view = canvas(page);
	await view.focus();
	await page.keyboard.down('w');
	await expect.poll(async() => (await status(page)).demo.duration).toBeGreaterThan(1.5);
	await page.keyboard.up('w');
	await press(page, 'demo-stop');
	await expect.poll(async() => (await status(page)).demo.recording).toBe(false);

	const download = page.waitForEvent('download');
	await press(page, 'demo-save');
	const saved = await download;
	expect(saved.suggestedFilename()).toBe('terrain-demo.json');
	const file = await fs.readFile(await saved.path());
	expect(JSON.parse(file).format).toBe('terrain-sandbox-demo');

	await view.focus();
	await page.keyboard.down('a');
	await page.waitForTimeout(600);
	await page.keyboard.up('a');
	await press(page, 'pause');
	const parked = (await status(page)).camera.position;

	await page.locator('[data-demo-file]').setInputFiles({name: 'take.json',mimeType: 'application/json',buffer: file});
	await expect.poll(async() => (await status(page)).demo.playhead).not.toBeNull();
	const replay = await status(page);
	expect(replay.camera.position).not.toEqual(parked);
	await expect.poll(async() => (await status(page)).demo.playhead, {timeout: slow(60_000)}).toBeNull();
	expect((await status(page)).camera.position).toEqual(parked);
	expect((await status(page)).paused).toBe(true);

	await press(page, 'demo-play');
	await expect.poll(async() => (await status(page)).demo.playhead).not.toBeNull();
	await press(page, 'demo-stop');
	await expect.poll(async() => (await status(page)).demo.playhead).toBeNull();
	expect(errors).toEqual([]);
});

test('a mid-drive demo can be scrubbed and forked into an independently playable take', async({page}) => {
	const errors = [];
	page.on('pageerror', e => errors.push(e.message));

	page.on(
		'console'
		, msg => { if(/PHP Fatal error|Uncaught RuntimeException/.test(msg.text())) errors.push(msg.text()); }
	);

	await page.setViewportSize({width: 480,height: 320});
	await boot(page);
	const dry = fixture();
	dry.landscape.recipe.worldSize = 1024;
	dry.settings.waterLevel = -8;
	await load(page, dry);

	await press(page, 'car');
	const view = canvas(page);
	await view.focus();
	await page.keyboard.down('w');
	await expect.poll(async() => (await status(page)).car?.speed ?? 0).toBeGreaterThan(2);
	await page.keyboard.up('w');

	await press(page, 'demo-record');
	await expect.poll(async() => (await status(page)).demo.duration).toBeGreaterThan(.25);
	await press(page, 'jet');
	await expect.poll(async() => (await status(page)).mode).toBe('jet');
	await press(page, 'demo-stop');
	await expect.poll(async() => (await status(page)).demo.recording).toBe(false);
	const duration = (await status(page)).demo.duration;

	await press(page, 'demo-back');
	await expect.poll(async() => (await status(page)).demo.held).toBe(true);
	await expect(page.locator('.terrain-speedometer')).toBeVisible();
	await press(page, 'demo-forward');
	await expect.poll(async() => (await status(page)).mode).toBe('jet');
	await expect(page.locator('.terrain-instruments')).toBeVisible();

	const time = page.locator('[data-demo-time]');
	await time.fill('0.10');
	await time.press('Enter');
	await expect.poll(async() => (await status(page)).demo.playhead).toBeCloseTo(.1, 3);
	await press(page, 'demo-step-back');
	await expect.poll(async() => (await status(page)).demo.playhead).toBeLessThan(.1);
	const selected = await status(page);

	await press(page, 'menu');
	await expect.poll(async() => (await status(page)).menu).toBe(true);
	await view.focus();
	await page.keyboard.down('Escape');
	await expect.poll(async() => (await status(page)).menu).toBe(false);
	await page.keyboard.up('Escape');
	expect((await status(page)).demo.playhead).toBe(selected.demo.playhead);

	await press(page, 'demo-take-control');
	await expect.poll(async() => (await status(page)).demo.recording).toBe(true);
	expect((await status(page)).mode).toBe('car');
	await press(page, 'demo-stop');
	await press(page, 'demo-swap');
	await expect.poll(async() => (await status(page)).demo.held).toBe(true);
	expect((await status(page)).demo.duration).toBeCloseTo(duration, 3);

	await press(page, 'demo-forward');
	await expect.poll(async() => (await status(page)).mode).toBe('jet');
	await press(page, 'demo-stop');
	expect(errors).toEqual([]);
});

test('the paused Lab keeps its drawer state and leaves room for the menu below a narrow sheet', async({page}) => {
	await page.setViewportSize({width: 520, height: 740});
	await page.emulateMedia({reducedMotion: 'reduce'});
	await boot(page);
	const panel = page.locator('.terrain-panel'), handle = panel.locator(':scope > summary');
	const view = canvas(page);

	await handle.click();
	await expect(panel).not.toHaveAttribute('open', '');
	await view.focus();
	await page.keyboard.press('Escape');
	await expect.poll(async() => (await status(page)).menu).toBe(true);
	await expect(handle).toBeVisible();
	await expect(panel).not.toHaveAttribute('open', '');

	await handle.click();
	await expect(panel).toHaveAttribute('open', '');

	await expect.poll(async() => {
		const sheetBottom = await panel.evaluate(el => el.getBoundingClientRect().bottom);

		return Math.abs((await view.boundingBox()).y - sheetBottom);
	}).toBeLessThan(1);

	await labPage(page, 'Weather');
	expect((await status(page)).menu).toBe(true);
	await page.locator('[data-weather="coverage"]').fill('55');
	await expect.poll(async() => (await status(page)).weather.controls.coverage).toBe(55);
	expect((await status(page)).menu).toBe(false);
	expect((await status(page)).paused).toBe(true);
	await expect(panel).toBeVisible();

	await view.focus();
	await page.keyboard.press('Escape');
	await expect.poll(async() => (await status(page)).menu).toBe(true);
	await handle.click();
	await expect(panel).not.toHaveAttribute('open', '');
	await view.focus();
	await page.keyboard.press('Escape');
	await expect.poll(async() => (await status(page)).menu).toBe(false);
	await expect(panel).not.toHaveAttribute('open', '');
});

test('fullscreen toggles the entire sandbox from the pause menu and keeps play paused', async({page}) => {
	await page.setViewportSize({width: 960, height: 540});
	await page.goto('/games/terrain-sandbox/');
	const view = canvas(page);
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	await view.focus();
	await page.keyboard.press('Escape');

	const row = async() => (await status(page)).menuRow?.id;
	await expect.poll(row).toBe('resume');

	// Fullscreen is the last option before Back: Down to Options, Enter, End, then Up.
	for(const [name, id] of [['ArrowDown', 'options'], ['Enter', 'audio'], ['End', '@back'], ['ArrowUp', 'fullscreen']])
	{
		await page.keyboard.down(name);

		await page.waitForFunction(selected => {
			const view = document.querySelector('canvas[data-terrain-sandbox]');

			return JSON.parse(view.dataset.terrainSandbox).menuRow?.id === selected;
		}, id
		);

		await page.keyboard.up(name);
		// SDL polls held buttons each frame. Let it observe the release before the next press.
		await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done))));
	}

	const frozen = (await status(page)).time;
	const labButton = control(page, 'fullscreen');

	const inFullscreen = () => page.locator('.terrain-sandbox').evaluate(frame => document.fullscreenElement === frame);

	for(const active of [true, false])
	{
		await page.keyboard.press('Enter', {delay: 100});
		await expect.poll(inFullscreen).toBe(active);
		await expect(page.locator('[data-menu-live]')).toHaveText('Options: Fullscreen, ' + (active ? 'On' : 'Off'));
		await expect(labButton).toHaveAttribute('aria-pressed', String(active));

		expect(await row()).toBe('fullscreen');
		expect((await status(page)).time).toBe(frozen);
	}

	await page.keyboard.press('Escape');
	await expect.poll(row).toBe('options');
	await page.keyboard.press('Escape');
	await expect.poll(async() => (await status(page)).paused).toBe(false);
});

test('the pause menu opens from Escape, gamepad Start and Lab Settings and acts through the session', async({page}) => {
	test.setTimeout(slow(360_000));
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	page.on('console', message => { if(message.type() === 'error') errors.push(message.text()); });

	await page.addInitScript(() => {
		localStorage.setItem('terrain-sandbox.music.off', '1');
		const buttons = Array.from({length: 17}, () => ({pressed: false, touched: false, value: 0}));

		const pad = {
			id: 'Menu test controller'
			, index: 0
			, timestamp: 1
			, mapping: 'standard'
			, connected: true
			, axes: [0,0,0,0]
			, buttons
		};

		Object.defineProperty(navigator, 'getGamepads', {value: () => [pad]});

		window.testMenuButton = (n, on) => {
			pad.timestamp++;
			buttons[n] = {pressed: on, touched: on, value: on ? 1 : 0};
		};
	});

	await boot(page);
	await settled(page);
	const view = canvas(page);
	const KNOT = 1852 / 3600;

	/** Resolve once the canvas status shows a menu state, checked every frame so a held key cannot repeat past it. */
	const until = (check, arg) => page.waitForFunction(({check, arg}) => {
		const state = JSON.parse(document.querySelector('canvas[data-terrain-sandbox]').dataset.terrainSandbox);

		return new Function('state', 'arg', 'return ' + check)(state, arg);
	}, {check, arg}, {polling: 'raf', timeout: slow(60_000)});

	/** Wait until the menu stops redrawing, so the frames have seen the last release before the next press. */
	const idle = async() => {
		let frames = -1;

		while(frames !== (frames = (await status(page)).renderer.frames)) await page.waitForTimeout(600);
	};

	/** Hold a key until the menu selects a row, then let go. */
	const key = async(name, row) => {
		await page.keyboard.down(name);
		await until('state.menuRow?.id === arg', row);
		await page.keyboard.up(name);
		await idle();
	};

	/** Hold a key until the menu opens or closes, then let go. */
	const toggle = async(name, open) => {
		await page.keyboard.down(name);
		await until('state.menu === arg', open);
		await page.keyboard.up(name);

		if(open) await idle();
	};

	await view.focus();
	await toggle('Escape', true);
	let state = await status(page);
	expect(state.paused).toBe(true);
	expect(state.menuRow).toEqual({page: 'PAUSED', id: 'resume', label: 'Resume'});
	await expect(page.locator('.terrain-sandbox')).toHaveClass(/terrain-menu-open/);
	await expect(page.locator('.terrain-hud')).toBeHidden();

	const panel = page.locator('.terrain-panel');
	await expect(panel).toBeVisible();
	await expect(panel).toHaveAttribute('open', '');
	await expect.poll(async() => (await view.boundingBox()).width).toBeCloseTo((await panel.boundingBox()).x, 0);
	await expect(page.locator('[data-menu-live]')).toHaveText('PAUSED: Resume');

	// Escape on the top page resumes with the Lab still open.
	await toggle('Escape', false);
	expect((await status(page)).paused).toBe(false);
	await expect(page.locator('.terrain-panel')).toHaveAttribute('open', '');

	/** Hold a pad button until the menu reaches a state, then let go. */
	const pad = async(button, check, arg) => {
		await page.evaluate(n => window.testMenuButton(n, true), button);
		await until(check, arg);
		await page.evaluate(n => window.testMenuButton(n, false), button);
	};

	// Start opens the menu, and the press that opened it does not close it again. B closes it from the top page.
	await pad(9, 'state.menu === arg', true);
	await idle();
	expect((await status(page)).menu).toBe(true);
	await pad(1, 'state.menu === arg', false);

	await view.evaluate(el => el.terrainSandboxDebug.values({waterLevel: -5}));
	await press(page, 'car');
	await until('state.mode === arg', 'car');
	const dial = page.locator('.terrain-speedometer'), map = page.locator('.terrain-flight-map');
	await expect(dial).toBeVisible();
	await expect(map).toBeVisible();

	// The D-pad moves the selection, wrapping from Resume to the foot of the page, and Start closes the menu.
	await pad(9, 'state.menu === arg', true);
	await idle();
	await pad(12, 'state.menuRow?.id === arg', 'screenshot');
	const menuPicture = await view.screenshot();
	await pad(0, 'state.screenshotView === arg', true);
	const frozen = await status(page);

	await expect(view).toHaveCSS('cursor', 'grab');
	await expect(page.locator('[data-road-preview]')).toHaveCSS('visibility', 'visible');
	await expect(page.locator('.terrain-control-hints')).toBeVisible();
	await expect(page.locator('.terrain-hud')).toBeVisible();
	await expect(dial).toBeVisible();
	await expect(map).toBeVisible();
	await expect(panel).toBeHidden();
	await expect(panel).toHaveAttribute('open', '');
	await expect.poll(async() => (await view.boundingBox()).width).toBeCloseTo(page.viewportSize().width, 0);
	await expect(page.locator('.terrain-credit-space')).toHaveCSS('visibility', 'visible');
	// The screenshot shortcut switches the visible button hints from the pad to the keyboard.
	await page.keyboard.down('Control');
	await until('state.inputTheme === arg', 'keyboard');
	await idle();
	const picture = await view.screenshot();
	expect(picture.equals(menuPicture)).toBe(false);

	await page.keyboard.press('Shift+s');
	await page.keyboard.up('Control');
	await page.keyboard.press('w');
	await expect.poll(async() => (await status(page)).screenshotView).toBe(true);
	expect((await status(page)).time).toBe(frozen.time);
	expect((await view.screenshot()).equals(picture)).toBe(true);

	await pad(1, 'state.screenshotView === arg', false);
	await expect(panel).toBeVisible();
	await expect(panel).toHaveAttribute('open', '');
	expect((await status(page)).paused).toBe(true);
	await expect(dial).toBeHidden();

	await key('Enter', '@back');
	await view.click({position: {x: 20, y: 20}});
	await until('state.menuRow?.id === arg', 'screenshot');
	expect((await status(page)).paused).toBe(true);
	await pad(9, 'state.menu === arg', false);
	await press(page, 'fly');
	await until('state.mode === arg', 'fly');

	// The Lab has the only pause-menu button. The driving view has none to cover its instruments.
	await expect(control(page, 'menu')).toHaveCount(1);
	await expect(page.locator('#terrain-section-settings [data-action="menu"]')).toHaveCount(1);
	await press(page, 'menu');
	await until('state.menu === arg', true);
	await view.focus();

	// End jumps to Leave at the foot of the page, and Up walks back to Options.
	// Its settings end in rendering detail and fullscreen.
	await key('End', 'leave');
	await key('ArrowUp', 'lab');
	await key('ArrowUp', 'options');
	await key('Enter', 'audio');
	await key('End', '@back');
	await key('ArrowUp', 'fullscreen');
	await key('ArrowUp', 'quality');
	await key('ArrowUp', 'grass');

	// Grass detail starts off in tests. Right raises it, and the session reports the new level.
	await page.keyboard.down('ArrowRight');
	await until('state.grass > arg', 0);
	await page.keyboard.up('ArrowRight');
	await key('ArrowUp', 'speed');

	await page.keyboard.down('ArrowRight');
	await until('state.settings.speed > arg', 202 * KNOT);
	await page.keyboard.up('ArrowRight');
	state = await status(page);
	const knots = state.settings.speed / KNOT;
	expect(Math.abs(knots - Math.round(knots / 5) * 5)).toBeLessThan(1e-6);
	await expect(page.locator('[data-value="speed"]')).toHaveValue(String(Math.round(knots)));

	// The menu can audition a song while the simulation is paused. Both surfaces share transport and volume.
	await key('ArrowUp', 'audio');
	await key('Enter', 'master');
	await key('ArrowDown', 'track');
	const pauseMusic = page.locator('[data-music-pause]');
	await expect(pauseMusic).toHaveAttribute('aria-pressed', 'true');

	await page.keyboard.down('ArrowRight');
	await page.waitForFunction(() => document.querySelector('[data-music-pause]').ariaPressed === 'false');
	await page.keyboard.up('ArrowRight');
	await expect(page.locator('[data-music-credit] strong')).toHaveText('Drift');
	expect((await status(page)).paused).toBe(true);
	await idle();

	await page.keyboard.down('ArrowLeft');
	await page.waitForFunction(() => document.querySelector('[data-music-pause]').ariaPressed === 'true');
	await page.keyboard.up('ArrowLeft');
	expect(await page.evaluate(() => localStorage.getItem('terrain-sandbox.music.off'))).toBe('1');
	await idle();

	await key('ArrowDown', 'music');
	const volume = page.locator('[data-music-level]');
	const initialVolume = Number(await volume.inputValue());
	await page.keyboard.down('ArrowRight');

	await page.waitForFunction(
		initial => document.querySelector('[data-music-level]').valueAsNumber > initial
		, initialVolume
	);

	await page.keyboard.up('ArrowRight');
	expect(Number(await volume.inputValue())).toBe(Math.round((initialVolume+5)/5)*5);
	await idle();

	await key('ArrowDown', 'engine');
	await page.keyboard.down('ArrowLeft');

	/** The engine level this browser remembers. */
	const engineLevel = async() => {
		const saved = await page.evaluate(() => localStorage.getItem('terrain-sandbox.audio'));

		return JSON.parse(saved ?? '{}').engine;
	};

	await expect.poll(engineLevel).toBeLessThan(100);
	await page.keyboard.up('ArrowLeft');
	expect((await engineLevel()) % 5).toBe(0);
	await idle();

	// The Landscape Lab row closes the menu, keeps the world frozen and opens the editor.
	await key('Escape', 'audio');
	await key('Escape', 'options');
	await key('End', 'leave');
	await key('ArrowUp', 'lab');
	await toggle('Enter', false);
	expect((await status(page)).paused).toBe(true);
	await expect(page.locator('.terrain-panel')).toHaveAttribute('open', '');
	expect(errors).toEqual([]);

	// Leave asks first, then Quit leaves for the examples index.
	await view.focus();
	await toggle('Escape', true);
	await key('ArrowUp', 'leave');
	await key('Enter', 'quit');
	await page.keyboard.down('Enter');
	await page.waitForURL(url => !url.pathname.includes('terrain-sandbox'), {timeout: slow(30_000)});
	expect(new URL(page.url()).pathname).toBe('/');
});

test('a landscape journey boards the car on the western road and offers signed branches at the fork', async({page}) => {
	test.setTimeout(slow(420_000));

	await page.addInitScript(() => {
		const stroke = CanvasRenderingContext2D.prototype.stroke;

		CanvasRenderingContext2D.prototype.stroke = function(...args) {
			if(this.canvas.classList.contains('terrain-flight-map') && this.strokeStyle === '#ffd272'
				&& args[0] instanceof Path2D
			)
				window.journeyRoadDrawn = true;

			return stroke.apply(this, args);
		};
	});

	await page.setViewportSize({width: 620, height: 400});
	await page.goto('/games/terrain-sandbox/');
	const view = canvas(page);
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	await view.evaluate(el => el.terrainSandboxDebug.values({quality: .5}));
	const section = await field(page, '[data-journey="fork"]');

	const worldSize = page.locator('[name="worldSize"]');
	await expect(worldSize).toHaveValue('32768');
	await expect(worldSize.locator('option[value="16384"]')).toHaveText('10.2 mi per side');
	await expect(page.getByRole('tab', {name: 'Journey',exact: true})).toHaveAttribute('aria-selected', 'true');
	await expect(page.locator('[data-journey="span"]')).toHaveValue('16384');
	await expect(section).toHaveValue('network');
	await expect(section.locator('option[value="rejoin"]')).toHaveCount(0);

	const picker = page.locator('[data-stage-picker]');
	await expect(picker.locator('option')).toHaveCount(6);
	await expect(page.locator('[data-exit="0"]')).toHaveValue('B');
	await expect(page.locator('[data-exit="1"]')).toHaveValue('C');
	await expect(page.locator('[data-map-status]')).toHaveText('Terrain before road survey', {timeout: slow(60000)});

	const image = () => page.locator('[data-journey-map]').evaluate(el => el.toDataURL());
	const departureMap = await image();
	await page.getByRole('button', {name: 'Inspect B · Canyon'}).click();
	await expect(picker).toHaveValue('B');
	await expect(page.locator('[data-map-status]')).toHaveText('Terrain before road survey', {timeout: slow(60000)});
	expect(await image()).not.toBe(departureMap);

	await picker.selectOption('F');
	const origins = page.locator('[data-stage-origins]');
	await expect(origins).toContainText('Rejoin from');
	await expect(origins.locator('[data-origin]')).toHaveText(['B · Canyon','C · Mountain Ridges']);
	const canyonOrigin = origins.locator('[data-origin="B"]');
	await canyonOrigin.scrollIntoViewIfNeeded();
	await expect(canyonOrigin.locator('canvas')).toHaveCount(1, {timeout: slow(60000)});
	await canyonOrigin.click();
	await expect(picker).toHaveValue('B');
	await expect(origins).toBeHidden();

	await picker.selectOption('F');
	await expect(page.locator('[data-map-status]')).toHaveText('End of route', {timeout: slow(60000)});
	await page.locator('[data-exit="0"]').selectOption('+');
	await expect(picker.locator('option')).toHaveCount(7);
	await expect(picker).toHaveValue('D');
	await expect(control(page, 'journey-build')).toBeEnabled();
	await expect(page.locator('[data-journey-outline]')).toHaveAttribute('open', '');

	const junctionCard = page.locator('[data-outline] [data-square="C"]');
	await junctionCard.scrollIntoViewIfNeeded();
	await expect(junctionCard.locator('canvas')).toHaveCount(1, {timeout: slow(60000)});
	await page.locator('[data-stage-name]').fill('Lake');
	await page.locator('[data-rename-stage]').click();
	await expect(page.locator('[data-journey=network]')).toHaveValue(/F river-valley -> Lake/);
	await page.locator('[data-undo-edit]').click();
	await expect(picker).toHaveValue('D');
	await page.locator('[data-undo-edit]').click();
	await expect(picker.locator('option')).toHaveCount(6);

	const originalPlan = await page.locator('[data-journey=network]').inputValue();
	await page.locator('[data-add-layer]').click();
	const board = page.locator('.journey-level');
	await expect(board).toHaveCount(4);
	const fourth = board.nth(3).locator('[data-square]');
	await expect(fourth).toHaveCount(4);

	const middle = await fourth.nth(1).getAttribute('data-square');
	await fourth.nth(1).click();
	await expect(picker).toHaveValue(middle);
	await expect(origins.locator('[data-origin]')).toHaveCount(2);
	await page.locator('[data-stage-preset]').selectOption('salt-pans');
	await expect(page.locator('[data-journey=network]')).toHaveValue(new RegExp(middle + ' salt-pans'));
	await page.locator('[data-undo-edit]').click();
	await page.locator('[data-undo-edit]').click();
	await expect(page.locator('[data-journey=network]')).toHaveValue(originalPlan);

	await section.selectOption('divide');
	await page.locator('[data-journey="east"]').selectOption('river-valley');
	await page.locator('[data-journey="south"]').selectOption('coast');
	await control(page, 'journey-build').click();
	await expect(control(page, 'journey-build')).toBeDisabled();
	await expect(page.locator('[data-journey-progress]')).toContainText(/survey|following|finding|fitting/i);
	await expect.poll(async() => (await status(page)).mode, {timeout: slow(315_000)}).toBe('car');

	const west = await status(page);
	expect(west.recipe.join.span).toBe(16_384);
	expect(west.recipe.worldSize).toBe(36_864);
	expect(west.recipe.join.version).toBe(2);
	expect(west.car.x).toBeLessThan(-west.recipe.worldSize / 2 + 55);
	await expect(page.locator('[data-map-status]')).toHaveText('Current highway', {timeout: slow(60000)});

	await expect(control(page, 'journey-build')).toBeHidden();

	await page.locator('[data-edit-flight]').click();
	await expect.poll(async() => (await status(page)).mode).toBe('fly');
	await labPage(page, 'Drive');
	await labPage(page, 'Journey');
	await expect(control(page, 'journey-build')).toHaveText('Rebuild and drive');
	await expect(control(page, 'journey-drive')).toBeVisible();

	await control(page, 'journey-fork').click();
	await expect.poll(async() => (await status(page)).journeyForkAhead).toBe(true);
	expect((await status(page)).generation).toBe(west.generation);
	await page.locator('.terrain-panel > summary').click();
	await expect(page.getByText('Left · River Valley & Floodplain / Right · Coast', {exact: true})).toBeVisible();
	await view.focus();
	await page.keyboard.down('w');

	try
	{
		const departure = (await status(page)).car.x;

		const position = async() => (await status(page)).car.x;

		await expect.poll(position, {timeout: slow(90_000)}).toBeGreaterThan(departure + 2);
	}
	finally
	{
		await page.keyboard.up('w');
	}

	await expect.poll(() => page.evaluate(() => window.journeyRoadDrawn)).toBe(true);

	await expect.poll(() => page.locator('canvas.terrain-flight-map').evaluate(map => {
		const {data} = map.getContext('2d').getImageData(0, 0, map.width, map.height);
		let pixels = 0;

		for(let i = 0; i < data.length; i += 4)
			if(data[i] > 245 && data[i+1] >= 200 && data[i+1] <= 218 && data[i+2] >= 100 && data[i+2] <= 125
				&& data[i+3] > 220
			)
			pixels++;

		return pixels;
	})).toBeGreaterThan(12);

	expect((await status(page)).journeyViews).toHaveLength(3);
	expect(await view.evaluate(el => el.getContext('webgl2').getError())).toBe(0);
});

test('a Journey layer plots its own square and jumps to its surveyed checkpoints', async({page}) => {
	test.setTimeout(slow(120_000));
	await page.setViewportSize({width: 1100, height: 800});
	await page.emulateMedia({reducedMotion: 'no-preference'});
	await observeCheckpointDraws(page);
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	const points = [[-18432,5,-2048],[-10240,5,4096],[-2048,5,4096],[8192,5,4096],[18432,5,4096]];

	const roads = points.slice(1).map((p, i) => ({
		type: 'road'
		, points: [points[i], p]
		, width: 28
		, shoulder: 18
		, stationSpacing: 8
	}));

	const doc = fixture({history: [roads], revision: 1});
	const r = doc.landscape.recipe;
	r.worldSize = 16384;
	r.waterLevel = doc.settings.waterLevel = -24;
	r.join = {version: 2, span: 16384, destinations: [{...r, preset: 'rolling-prairie'}]};
	doc.journeyNetwork = {plan: 'A coast -> B\nB rolling-prairie', square: 'A'};

	await load(page, doc);
	const picker = await field(page, '[data-journey-checkpoint]');
	await expect(picker.locator('option')).toHaveText(['Start','¼ checkpoint','½ checkpoint','¾ checkpoint']);
	const thumb = page.locator('[data-square="A"] .journey-thumb canvas');
	await thumb.scrollIntoViewIfNeeded();

	// Halfway along the square's X axis the known bend is three quarters of the way down (+4096 m).
	await expect.poll(() => thumb.evaluate(c => {
		const {data} = c.getContext('2d').getImageData(c.width/2-2, .75*c.height-2, 5, 5);

		for(let at = 0; at<data.length; at += 4)
			if(data[at]>210 && data[at+1]>168 && data[at+1]<225 && data[at+2]<140) return true;

		return false;
	})).toBe(true);

	await picker.selectOption({label: '¾ checkpoint'});
	await control(page, 'journey-checkpoint').click();
	await expect.poll(async() => (await status(page)).mode).toBe('car');
	const boarded = await status(page);
	expect(boarded.journeySquare).toBe('A');
	expect(boarded.car.z).toBeCloseTo(4096, 1);
	expect(boarded.car.yaw).toBeCloseTo(Math.PI/2, 2);
	expect(boarded.journeySplit).toBeNull();
	const view = canvas(page);
	await view.evaluate(el => el.terrainSandboxDebug.keys({KeyW: true}));

	try
	{
		await expect.poll(async() => (await status(page)).journeySplit?.label).toBe('Journey split');
		await expect(page.locator('[data-split-time]')).toHaveText('CHECKPOINT');
	}
	finally
	{
		await view.evaluate(el => el.terrainSandboxDebug.keys({}));
	}

	await page.locator('[data-stage-picker]').selectOption('B');
	await expect(control(page, 'journey-drive')).toBeVisible();
	await expect(control(page, 'journey-fork')).toBeHidden();

	await expect(picker.locator('option')).toContainText(
		['¼ checkpoint','½ checkpoint','¾ checkpoint','Finish']
		, {timeout: slow(60_000)}
	);

	await picker.selectOption({label: 'Finish'});
	await control(page, 'journey-checkpoint').click();
	await expect.poll(async() => (await status(page)).journeySquare, {timeout: slow(60_000)}).toBe('B');
	const terminal = await status(page);
	expect(terminal.car.x).toBeGreaterThan(7800);
	expect(terminal.journeySplit).toBeNull();
	await page.locator('.terrain-panel[open] > summary').click();
	await view.evaluate(el => el.terrainSandboxDebug.keys({KeyW: true}));

	try
	{
		await expect(page.locator('[data-split-time]')).toHaveText('FINISH CONGRATULATIONS');
	}
	finally
	{
		await view.evaluate(el => el.terrainSandboxDebug.keys({}));
	}

	// A checkpoint jump skips the start, so the finish caption wipes in directly below the title.

	const wiped = () => {
		const glyphCount = 'FINISHCONGRATULATIONS'.length;

		const partial = ([, time, , caption, count]) => count === glyphCount && time === 1 && caption > 0
			&& caption < 1;

		return window.checkpointDraws.some(partial);
	};

	await expect.poll(() => page.evaluate(wiped)).toBe(true);
});

// Locate a boundary on the chart using the surveyed pin centers, independently of the hit test.

async function dragWeatherLine(page, index, from, to, editable = true)
{
	const map = page.locator('[data-journey-map]'), pins = page.locator('[data-pins] button');
	await map.scrollIntoViewIfNeeded();
	const box = await map.boundingBox();

	const centers = await pins.evaluateAll(items => items.map(pin => [
		parseFloat(pin.style.left)/100, parseFloat(pin.style.top)/100
	]));

	const width = centers.length===1 ? 1 : (centers[1][0]-centers[0][0])*16384/(16384+4096);
	const [cx,cy] = centers[index];

	const x = percent => box.x+(cx+(percent/100-.5)*width)*box.width;
	const y = box.y+(cy-.25*width)*box.height;
	await page.mouse.move(x(from), y);
	await expect(map).toHaveCSS('cursor', editable ? 'ew-resize' : /^(auto|default)$/);
	await page.mouse.down();
	await page.mouse.move(x(to), y, {steps: 4});
	await page.mouse.up();
}

test('Lab number arrows stop repeating on mouse release', async({page, browserName}) => {
	test.skip(browserName !== 'chromium', 'Uses the native Chromium spin button hit area.');
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/);
	await load(page, fixture());
	await labPage(page, 'Grass');
	const input = page.getByRole('spinbutton', {name: 'Starts above the water · ft', exact: true});
	await input.scrollIntoViewIfNeeded();

	const value = () => input.evaluate(node => node.valueAsNumber);
	const box = await input.boundingBox();
	const x = box.x + box.width - 17, y = box.y + box.height / 2;
	const start = await value();
	await page.mouse.click(x, y - 4);
	await expect.poll(value).toBeCloseTo(start + .1);
	await page.waitForTimeout(700);
	expect(await value()).toBeCloseTo(start + .1);

	await page.mouse.move(x, y + 4);
	await page.mouse.down();

	try
	{
		await expect.poll(value).toBeLessThan(start - .1);
	}
	finally
	{
		await page.mouse.up();
	}

	const released = await value();
	await page.waitForTimeout(700);
	expect(await value()).toBe(released);
	await input.press('ArrowUp');
	expect(await value()).toBeCloseTo(released + .1);
});

test('the sun has a solid core and partially covered edge pixels', async({page}) => {
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/);

	for(const width of [640,1280])
	{
		await page.setViewportSize({width, height: width * 5 / 8});
		const doc = fixture();
		Object.assign(doc.settings, {exposure: .3, haze: .12, azimuth: 180, elevation: 32});
		doc.camera = {position: [0,300,0], yaw: 0, pitch: 32 * Math.PI / 180};
		await load(page, doc);
		const exposure = await field(page, '[data-value="exposure"]');

		// Read the actual sky pass before any canvas or screenshot resampling can soften a hard edge.
		await canvas(page).evaluate(el => {
			const gl = el.getContext('webgl2'), draw = gl.drawArrays;
			window.solarPixels = null;

			gl.drawArrays = function(mode, first, count) {
				draw.call(this, mode, first, count);

				if(count !== 3 || !gl.getUniformLocation(gl.getParameter(gl.CURRENT_PROGRAM), 'uSkyDim')) return;

				gl.drawArrays = draw;
				const [, , w, h] = gl.getParameter(gl.VIEWPORT), pixels = new Uint8Array(64 * 64 * 4);
				gl.readPixels(Math.floor(w/2)-32, Math.floor(h/2)-32, 64, 64, gl.RGBA, gl.UNSIGNED_BYTE, pixels);

				const red = pixels.filter((_, i) => i % 4 === 0);
				const sky = red[0];
				window.solarPixels = {
					core: red.filter(r => r >= 250).length
					, edge: red.filter(r => r > sky + .1 * (255 - sky) && r < 247).length
				};
			};
		});

		await exposure.press('ArrowUp');
		await page.waitForFunction(() => window.solarPixels);
		const pixels = await page.evaluate(() => window.solarPixels);
		expect(pixels.core).toBeGreaterThan(1);
		expect(pixels.edge).toBeGreaterThan(3);
	}
});

test('the Sky tab groups the sun and moon and saves their size sliders', async({page}) => {
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/);
	await load(page, fixture());
	const size = await field(page, '[data-value="diskSize"]');
	const horizon = page.locator('[data-value="horizonMagnification"]');

	await expect(page.locator('#terrain-section-sky h2')).toHaveText([
		'Sun & Moon', 'Sun halo', 'Stars', 'Light & Haze', 'Northern Lights', 'Layers'
	]);

	await expect(size).toHaveValue('100');
	await expect(horizon).toHaveValue('0');
	await size.press('End');
	await horizon.press('End');
	await expect.poll(async() => (await status(page)).settings.horizonMagnification).toBe(200);
	const world = await save(page);
	expect(world.settings).toMatchObject({diskSize: 300, horizonMagnification: 200});

	await load(page, world);
	await expect(size).toHaveValue('300');
	await expect(horizon).toHaveValue('200');
});

test('the Lab remembers visibility of the bottom-left status box', async({page}) => {
	await page.goto('/games/terrain-sandbox/');
	const box = page.locator('.terrain-hud');
	const toggle = await field(page, '[data-show-status]');
	await expect(toggle).toBeChecked();
	await expect(box).toBeVisible();
	await toggle.uncheck();
	await expect(box).toBeHidden();

	await page.reload();
	await expect(await field(page, '[data-show-status]')).not.toBeChecked();
	await expect(box).toBeHidden();
	await toggle.check();
	await expect(box).toBeVisible();
});

test('journey weather boundaries can be plotted, applied and restored', async({page}) => {
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	const doc = fixture();
	const r = doc.landscape.recipe;
	r.worldSize = 16384;
	r.join = {version: 2, span: 16384, destinations: [{...r,preset: 'canyon'}]};
	doc.camera.position = [-14336,200,0];
	await load(page, doc);
	await labPage(page, 'Journey');

	const editor = page.locator('[data-journey-climate]');
	await editor.locator('summary').click();
	await editor.locator('[data-enable]').check();

	const setSky = async values => {
		for(const [key,value] of Object.entries(values))
		{
			const input = editor.locator('[data-field=' + key + ']');
			await input.fill(String(value));
			await input.press('Tab');
		}
	};

	await setSky({moonPhase: 29, moonGlow: 40, moonHalo: 0, aurora: 0, auroraSkyDim: 20, auroraWarmth: 10});
	const elevation = editor.locator('[data-field=elevation]');
	await elevation.fill('-47');
	await elevation.press('Tab');

	await editor.locator('[data-add]').click();
	await editor.locator('[data-position]').fill('50');
	await editor.locator('[data-position]').press('Tab');
	await setSky({moonPhase: 1, moonGlow: 160, moonHalo: 80, aurora: 150, auroraSkyDim: 80, auroraWarmth: 70});
	await elevation.fill('-25');
	await elevation.press('Tab');

	await editor.locator('[data-preset]').selectOption('rain');
	await editor.locator('[data-apply]').click();
	await expect.poll(async() => (await status(page)).settings.elevation).toBeCloseTo(-36);
	const midSky = (await status(page)).settings;
	expect(midSky).toMatchObject({moonGlow: 100, moonHalo: 40, aurora: 75, auroraSkyDim: 50, auroraWarmth: 40});
	expect(midSky.moonPhase).toBeCloseTo(.2347055, 5);
	await expect.poll(async() => (await status(page)).weather.controls.coverage).toBeCloseTo(44);
	const generation = (await status(page)).generation;

	await expect(page.locator('[data-pins] button')).toHaveCount(2);
	await editor.locator('[data-plot]').click();
	const map = page.locator('[data-journey-map]');
	const rect = await map.boundingBox();
	await map.click({position: {x: rect.width*.83, y: rect.height*.52}});
	await expect(editor.locator('[data-square]')).toHaveValue('E');
	await expect(editor.locator('[data-position]')).toBeVisible();
	await editor.locator('[data-preset]').selectOption('snow');
	await editor.locator('[data-apply]').click();
	await expect.poll(async() => (await status(page)).message).toBe('Journey weather applied.');

	const saved = await save(page);
	expect(saved.journeyClimate.stages.E[0].state.kind).toBe('snow');
	expect(saved.journeyClimate.stages.W[0].state).toMatchObject({elevation: -25, moonPhase: 1, auroraWarmth: 70});
	expect((await status(page)).generation).toBe(generation);

	await load(page, saved);
	await labPage(page, 'Journey');
	await expect(editor.locator('[data-enable]')).toBeChecked();
	await editor.locator('[data-square]').selectOption('E');
	await editor.locator('[data-stop]').selectOption('0');
	await expect(editor.locator('[data-preset]')).toHaveValue('snow');

	await editor.locator('[data-stop]').selectOption('');
	await expect(elevation).toBeDisabled();
	await expect(elevation).toHaveValue('-25');
	await expect(editor.locator('[data-field=aurora]')).toHaveValue('150');
	await expect(editor.locator('[data-preset]')).toHaveValue('rain');

	await dragWeatherLine(page, 0, 50, 70);
	await dragWeatherLine(page, 1, saved.journeyClimate.stages.E[0].at, 35);
	await editor.locator('[data-apply]').click();
	const moved = (await save(page)).journeyClimate;
	expect(moved.initial.elevation).toBe(-47);
	expect(Math.abs(moved.stages.W[0].at-70)).toBeLessThan(1);
	expect(Math.abs(moved.stages.E[0].at-35)).toBeLessThan(1);
	expect(moved.stages.E[0].state.kind).toBe('snow');
});

test('journey boundaries copy a snapshot of the current sky and weather', async({page}) => {
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	await press(page, 'pause');
	await expect.poll(async() => (await status(page)).paused).toBe(true);

	const home = await status(page), doc = fixture(), recipe = doc.landscape.recipe;
	recipe.worldSize = 16384;
	recipe.join = {version: 2, span: 16384, destinations: [{...recipe, preset: 'canyon'}]};
	doc.camera.position = [-14336,200,0]; // Halfway to the first boundary.

	const initial = {
		...home.settings
		, ...home.weather.controls
		, elevation: -48.5
		, coverage: 0
		, kind: 'none'
		, intensity: 0
	};

	const rain = {...initial, elevation: 8, coverage: 77, wind: 21.5, kind: 'rain', intensity: 84};
	doc.journeyClimate = {initial, stages: {W: [{at: 50, state: rain}], E: [{at: 75, state: initial}]}};
	await load(page, doc);
	await expect.poll(async() => (await status(page)).settings.elevation).toBe(-20.25);

	await labPage(page, 'Journey');
	const editor = page.locator('[data-journey-climate]');
	await editor.evaluate(node => {node.open = true;});

	const copy = editor.getByRole('button', {name: 'Copy current sky and weather'});
	await editor.locator('[data-square]').selectOption('E');
	await expect(copy).toBeDisabled();
	await editor.locator('[data-stop]').selectOption('0');

	const live = await status(page), conditions = {...live.settings, ...live.weather.controls};
	await copy.click();
	await expect(editor.locator('[data-position]')).toHaveValue('75');
	await expect(editor.locator('[data-field=elevation]')).toHaveValue('-20.25');
	await expect(editor.locator('[data-field=coverage]')).toHaveValue('38.5');
	await expect(editor.locator('[data-kind]')).toHaveValue('rain');

	const before = (await save(page)).journeyClimate;
	expect(before.stages.E[0].state).toMatchObject({elevation: -48.5, kind: 'none'});

	await (await field(page, '[data-weather-preset=snow]')).click();
	await expect.poll(async() => (await status(page)).weather.controls.kind).toBe('snow');
	await labPage(page, 'Journey');
	await expect(editor.locator('[data-kind]')).toHaveValue('rain');
	await editor.locator('[data-apply]').click();
	const after = (await save(page)).journeyClimate;
	const copied = Object.fromEntries(Object.keys(before.initial).map(key => [key, conditions[key]]));
	expect(after).toEqual({...before, stages: {...before.stages, E: [{at: 75, state: copied}]}});

	await labPage(page, 'Journey');
	await editor.locator('[data-square]').selectOption('W');
	await expect(editor.locator('[data-stop]')).toHaveValue('');
	await copy.click();
	await expect(editor.locator('[data-field=elevation]')).toHaveValue('-20.25');
});

test('weather boundary dragging follows the inspected network stage and both simple fork arms', async({page}) => {
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	await canvas(page).evaluate(el => el.terrainSandboxDebug.action('pause'));
	await expect.poll(async() => (await status(page)).paused).toBe(true);
	const active = await status(page);
	const initial = {...active.settings,...active.weather.controls,elevation: 8};

	const boundary = elevation => [{at: 50,state: {...initial,elevation}}];
	const editor = page.locator('[data-journey-climate]');
	const pins = page.locator('[data-pins] button');

	for(const named of [false,true])
	{
		const doc = fixture(), r = doc.landscape.recipe;
		r.worldSize = 16384;
		r.join = {version: 2, span: 16384, destinations: [{...r,preset: 'canyon'},{...r,preset: 'mountain'}]};
		const ids = named ? ['Origin','B','C'] : ['W','L','R'];

		if(named) doc.journeyNetwork = {plan: 'Origin coast -> B,C\nB canyon\nC mountain',square: 'Origin'};

		doc.journeyClimate = {initial, stages: Object.fromEntries(ids.map((id, i) => [id,boundary(20+10*i)]))};
		await load(page, doc);
		await labPage(page, 'Journey');
		await editor.evaluate(node => {node.open = true;});

		await expect(pins).toHaveCount(3);
		await dragWeatherLine(page, 0, 50, 25);
		await dragWeatherLine(page, 1, 50, 65, !named);
		await dragWeatherLine(page, 2, 50, 75, !named);
		await editor.locator('[data-apply]').click();
		const {initial: start,stages} = (await save(page)).journeyClimate;
		expect(start.elevation).toBe(8);

		for(const [i,target] of (named ? [25,50,50] : [25,65,75]).entries())
			expect(Math.abs(stages[ids[i]][0].at-target)).toBeLessThan(1);

		if(named)
		{
			await page.locator('[data-stage-picker]').selectOption('B');
			await expect(pins).toHaveText(['B']);
			await expect(editor.locator('[data-stop] option:checked')).toContainText('Entry conditions from Origin');
			await expect(editor.locator('[data-field=elevation]')).toHaveValue('20');

			await dragWeatherLine(page, 0, 50, 60);
			await expect(editor.locator('[data-square]')).toHaveValue('B');
			const position = Number(await editor.locator('[data-position]').inputValue());
			expect(Math.abs(position-60)).toBeLessThan(1);
		}
	}
});

test('journey seeds follow individual landscapes through editing, preview and save', async({page}) => {
	test.setTimeout(slow(360_000));
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	const layout = await field(page, '[data-journey=fork]');
	await layout.selectOption('network');

	const stage = page.locator('[data-stage-picker]'), seed = page.locator('[data-journey-seed=stage]');
	const source = page.locator('[data-journey=network]');
	await stage.selectOption('B');
	const original = await source.inputValue();
	await expect(seed).toHaveAttribute('placeholder', /\/B$/);
	const literal = 'ridge "B", -> 雪';
	await seed.fill(literal);
	await seed.press('Enter');
	expect(await source.inputValue()).toContain('B canyon seed=' + JSON.stringify(literal));

	const name = page.locator('[data-stage-name]');
	await name.fill('West');
	await page.locator('[data-rename-stage]').click();
	await expect(stage).toHaveValue('West');
	await expect(seed).toHaveValue(literal);
	await page.locator('[data-undo-edit]').click();
	await expect(seed).toHaveValue(literal);
	await page.locator('[data-undo-edit]').click();
	await expect(source).toHaveValue(original);
	await expect(seed).toHaveValue('');

	await layout.selectOption('divide');
	const roles = ['west','east','south'], seeds = ['0','prairie west','prairie east'];

	for(const role of roles) await page.locator('[data-journey="' + role + '"]').selectOption('rolling-prairie');
	const mapStatus = page.locator('[data-map-status]');
	await expect(mapStatus).toHaveText('Terrain before road survey', {timeout: slow(60_000)});
	const map = page.locator('[data-journey-map]');
	const originalMap = await map.evaluate(c => c.toDataURL());

	for(const [i,role] of roles.entries())
	{
		const input = page.locator('[data-journey-seed="' + role + '"]');
		await input.fill(seeds[i]);
		await input.press('Enter');
	}

	await expect(mapStatus).toHaveText('Terrain before road survey', {timeout: slow(60_000)});
	expect(await map.evaluate(c => c.toDataURL())).not.toBe(originalMap);
	await control(page, 'journey-build').click();
	await expect.poll(async() => (await status(page)).mode, {timeout: slow(300_000)}).toBe('car');
	const built = (await status(page)).recipe;
	expect([built.seed,...built.join.destinations.map(d => d.seed)]).toEqual(seeds);
	await expect(mapStatus).toHaveText('Current highway', {timeout: slow(60_000)});

	const east = page.locator('[data-journey-seed=east]');
	await east.fill('different seed');
	await east.press('Enter');
	await expect(mapStatus).toHaveText('Terrain before road survey', {timeout: slow(60_000)});
	const saved = await save(page);
	await load(page, saved);
	await labPage(page, 'Journey');
	await expect(east).toHaveValue(seeds[1]);
	await expect(mapStatus).toHaveText('Current highway', {timeout: slow(60_000)});
});

test('journey files restore editable coasts, branches and weather before building', async({page}) => {
	test.setTimeout(slow(260_000));
	await page.setViewportSize({width: 560, height: 400});
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/);
	await canvas(page).evaluate(c => c.terrainSandboxDebug.values({quality: .5}));

	const layout = await field(page, '[data-journey=fork]');
	const route = page.locator('[data-journey=network]'), stage = page.locator('[data-stage-picker]');
	const savePlan = page.getByRole('button', {name: 'Save journey', exact: true});
	const loadPlan = page.getByRole('button', {name: 'Load journey', exact: true});
	const message = page.locator('[data-journey-file-status]');
	const climate = page.locator('[data-journey-climate]');

	const flip = role => page.locator('[data-journey-flip="' + role + '"]');

	const file = async() => {
		const waiting = page.waitForEvent('download');
		await savePlan.click();
		const download = await waiting;
		expect(download.suggestedFilename()).toMatch(/\.journey\.json$/);

		return JSON.parse(await fs.readFile(await download.path(), 'utf8'));
	};

	const open = async doc => {
		const waiting = page.waitForEvent('filechooser');
		await loadPlan.click();

		await (await waiting).setFiles(
			{name: 'roundtrip.journey.json',mimeType: 'application/json',buffer: Buffer.from(JSON.stringify(doc))}
		);
	};

	const generation = (await status(page)).generation;
	const direction = page.locator('[data-journey=direction]');
	await expect(direction).toHaveValue('eastbound');
	await direction.selectOption('westbound');

	await layout.selectOption('network');
	await stage.selectOption('B');
	await page.locator('[data-stage-preset]').selectOption('coast');
	await flip('stage').check();
	await expect(route).toHaveValue(/B coast flip-ns ->/);
	await climate.locator('summary').click();
	await climate.locator('[data-enable]').check();
	await climate.locator('[data-add]').click();
	const networkFile = await file();
	expect(networkFile.stage).toBe('B');
	expect(networkFile.direction).toBe('westbound');
	expect(networkFile.climate.stages.B).toHaveLength(1);

	for(const mode of ['direct','divide'])
	{
		await layout.selectOption(mode);
		await page.locator('[data-journey=east]').selectOption('coast');
		await flip('east').check();
		const seed = page.locator('[data-journey-seed=east]');
		await seed.fill('shore "0"');
		await seed.press('Enter');

		if(mode==='divide') await flip('south').check();

		const simple = await file();
		expect(simple.squares[1]).toEqual({preset: 'coast',seed: 'shore "0"',flipNorthSouth: true});

		await flip('east').uncheck();
		await open(simple);
		await expect(message).toHaveText('Loaded roundtrip.journey.json.');
		await expect(flip('east')).toBeChecked();
		expect(await file()).toEqual(simple);
	}

	await direction.selectOption('eastbound');
	await open(networkFile);
	await expect(direction).toHaveValue('westbound');
	await expect(layout).toHaveValue('network');
	await expect(stage).toHaveValue('B');
	await expect(flip('stage')).toBeChecked();
	expect(await file()).toEqual(networkFile);
	await open({...networkFile,plan: 'X coast -> Missing'});
	await expect(message).toContainText('Could not load journey');
	expect(await file()).toEqual(networkFile);
	expect((await status(page)).generation).toBe(generation);
});

test('a night boundary near a journey seam fades the aurora into the framebuffer', async({page}) => {
	await page.setViewportSize({width: 540,height: 360});
	await page.goto('/games/terrain-sandbox/');
	await expect(canvas(page)).toHaveAttribute('data-terrain-sandbox', /"recipe":/);
	const current = await status(page);
	const doc = fixture(), span = 16384, edge = 2048;
	doc.landscape.recipe.join = {version: 2,span,destinations: [{...doc.landscape.recipe,preset: 'alaska-range'}]};
	doc.camera = {position: [edge + .01 * span,5000,0],yaw: 0,pitch: .1};
	const initial = {...current.settings,...current.weather.controls,elevation: -35,aurora: 0,auroraSkyDim: 100};
	doc.journeyClimate = {initial,stages: {E: [{at: 2,state: {...initial,aurora: 100}}]}};

	await canvas(page).evaluate(el => {
		const gl = el.getContext('webgl2'), draw = gl.drawArrays;

		gl.drawArrays = function(mode, first, count) {
			draw.call(gl, mode, first, count);

			if(count !== 3) return;

			const program = gl.getParameter(gl.CURRENT_PROGRAM);
			const visibility = gl.getUniformLocation(program, 'uVisibility');

			if(!visibility || !gl.getUniformLocation(program, 'uEdgeOnShown')) return;

			gl.drawArrays = draw;
			const strength = gl.getUniform(program, visibility);
			const viewport = gl.getParameter(gl.VIEWPORT), target = gl.getParameter(gl.DRAW_FRAMEBUFFER_BINDING);

			const readTarget = gl.getParameter(gl.READ_FRAMEBUFFER_BINDING);
			const texture = gl.getParameter(gl.TEXTURE_BINDING_2D);

			const blending = gl.isEnabled(gl.BLEND), depth = gl.isEnabled(gl.DEPTH_TEST);
			const fb = gl.createFramebuffer(), result = gl.createTexture(), light = gl.createTexture();
			const pixel = new Uint8Array(4), samples = [];

			function texel(handle, bytes)
			{
				gl.bindTexture(gl.TEXTURE_2D, handle);
				gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA8, 1, 1, 0, gl.RGBA, gl.UNSIGNED_BYTE, bytes);
				gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.NEAREST);
			}

			try
			{
				// Keep the same curtain radiance throughout the sweep, including a bright core.
				texel(result, null);
				gl.bindFramebuffer(gl.FRAMEBUFFER, fb);
				gl.framebufferTexture2D(gl.FRAMEBUFFER, gl.COLOR_ATTACHMENT0, gl.TEXTURE_2D, result, 0);
				texel(light, new Uint8Array([64,255,128,255]));
				gl.viewport(0, 0, 1, 1);
				gl.disable(gl.BLEND);
				gl.disable(gl.DEPTH_TEST);

				for(const value of [0,.01,.1,.5,1,.5,.1,.01,0])
				{
					gl.uniform1f(visibility, value);
					draw.call(gl, mode, first, count);
					gl.readPixels(0, 0, 1, 1, gl.RGBA, gl.UNSIGNED_BYTE, pixel);
					samples.push([pixel[1],pixel[3]]);
				}

				window.auroraFade = {strength,samples};
			}
			finally
			{
				gl.uniform1f(visibility, strength);
				gl.bindTexture(gl.TEXTURE_2D, texture);
				gl.bindFramebuffer(gl.DRAW_FRAMEBUFFER, target);
				gl.bindFramebuffer(gl.READ_FRAMEBUFFER, readTarget);
				gl.viewport(...viewport);

				if(blending) gl.enable(gl.BLEND);

				if(depth) gl.enable(gl.DEPTH_TEST);

				gl.deleteFramebuffer(fb);
				gl.deleteTexture(result);
				gl.deleteTexture(light);
			}
		};
	});

	await load(page, doc);
	await page.waitForFunction(() => window.auroraFade);
	const {strength,samples} = await page.evaluate(() => window.auroraFade);
	expect(strength).toBeCloseTo(.5, 3);

	for(const channel of [0,1])
	{
		const values = samples.map(pair => pair[channel]);
		expect(values[4]).toBeGreaterThan(180);
		expect(values).toEqual([...values].reverse());

		for(const [i,fraction] of [0,.01,.1,.5,1].entries())
			expect(Math.abs(values[i] - fraction * values[4])).toBeLessThanOrEqual(1);
	}
});

test('circuit lap weather saves regular and first-place settings independently', async({page}) => {
	test.setTimeout(360_000);
	await page.setViewportSize({width: 640, height: 480});
	await boot(page);
	await labPage(page, 'Circuit');

	const panel = page.locator('[data-tab-panel=circuit]');
	const editor = panel.locator('[data-lap-weather]');
	await panel.locator('[data-value=gateLaps]').selectOption('3');
	await editor.locator('summary').click();

	const lap = editor.getByLabel('Lap number');
	const regular = editor.getByLabel('Set weather for this lap');
	const first = editor.getByLabel('Use different weather while in first place');
	const preset = editor.getByLabel('Weather preset');

	await regular.check();
	await preset.selectOption('rain');
	await first.check();
	await preset.selectOption('snow');
	await editor.getByLabel('Sun elevation').fill('-9');
	await editor.getByLabel('Sun elevation').press('Tab');
	await editor.getByLabel('Edit conditions').selectOption('regular');
	await expect(preset).toHaveValue('rain');

	await lap.fill('2');
	await regular.check();
	await preset.selectOption('storm');
	await expect(first).not.toBeChecked();

	const world = await save(page);
	expect(world.circuitWeather['1'].first).toMatchObject({kind: 'snow', elevation: -9});
	expect(world.circuitWeather['1'].regular).toMatchObject({kind: 'rain'});
	expect(world.circuitWeather['2'].regular.lightning).toBeGreaterThan(0);
	expect(world.circuitWeather['2']).not.toHaveProperty('first');
	expect(world.circuitWeather).not.toHaveProperty('3');

	await load(page, world);
	await labPage(page, 'Circuit');

	if(!await editor.evaluate(node => node.open)) await editor.locator('summary').click();

	await expect(lap).toHaveValue('1');
	await expect(first).toBeChecked();
	await editor.getByLabel('Edit conditions').selectOption('first');
	await expect(preset).toHaveValue('snow');
	await expect(editor.getByLabel('Sun elevation')).toHaveValue('-9');

	await first.uncheck();
	await lap.fill('2');
	await regular.uncheck();
	const edited = await save(page);
	expect(Object.keys(edited.circuitWeather)).toEqual(['1']);
	expect(edited.circuitWeather['1']).not.toHaveProperty('first');
});
