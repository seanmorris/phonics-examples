import {test, expect} from '@playwright/test';
import {PNG} from 'pngjs';
import {slow} from './slow.mjs';
import {labPage} from './lab.mjs';

const canvas = page => page.locator('canvas[data-terrain-sandbox]');

const status = page => canvas(page).evaluate(element => JSON.parse(element.dataset.terrainSandbox));

/** Wait until generation has finished and the game has stopped drawing new frames. */
async function settled(page)
{
	let previous = -1;

	await expect.poll(async() => {
		const now = await status(page);
		const unchanged = previous === now.renderer.frames;
		previous = now.renderer.frames;

		return !now.preparing && !now.renderer.pending && !now.renderer.transitions && unchanged;
	}, {timeout: slow(90_000), intervals: [400,800,1200]}).toBe(true);
}

const light = (image, at) => .2126*image.data[at] + .7152*image.data[at+1] + .0722*image.data[at+2];

/** Use a dry, flat field for measuring light on the ground, including below the distant strike. */
async function dryField(page)
{
	await page.addInitScript(() => {
		localStorage.setItem('terrain-sandbox.grass', '0');
		localStorage.setItem('terrain-sandbox.lab-open', '0');
	});

	await page.goto('/games/terrain-sandbox/');
	const view = canvas(page);
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	await expect.poll(async() => (await status(page)).preparing).toBe(false);

	const act = action => view.evaluate((element, value) => element.terrainSandboxDebug.action(value), action);
	await act({type: 'generate', preset: 'coast', seed: 'dry-light-test', worldSize: 16384,
		heightScale: 0, detailAmplitude: 0, waterLevel: -100});
	await expect.poll(async() => (await status(page)).recipe.seed).toBe('dry-light-test');

	return act;
}

/**
 * Open the sandbox on its first landscape with still cloud, hide everything but the canvas, stand 150 meters above
 * land looking east-northeast under the cloud, and freeze the world. A strike called from here lands about 1,400
 * meters away, 24 degrees right of center. The horizon lies two fifths of the way down the view.
 */
async function stage(page, controls = {})
{
	await page.setViewportSize({width: 640, height: 400});

	const act = await dryField(page);
	await page.addStyleTag({content: 'body *{visibility:hidden!important}'
		+ 'canvas[data-terrain-sandbox]{visibility:visible!important}'});
	await act({type: 'weather', controls: {coverage: 96, wind: 0, ...controls}});
	await expect.poll(async() => (await status(page)).weather.controls.coverage).toBe(96);
	await act({type: 'survey-view', camera: [5000, 0, 150, 60, -6]});
	await expect.poll(async() => (await status(page)).camera.position[0]).toBe(5000);
	await act('pause');
	await expect.poll(async() => (await status(page)).paused).toBe(true);
	await settled(page);

	return act;
}

/** Take the canvas as pixels once the game has stopped drawing. */
async function frame(page)
{
	await settled(page);

	return PNG.sync.read(await canvas(page).screenshot());
}

/** Call a strike and wait for the frame that shows it. Frozen, it stays at the moment it begins. */
async function strike(page, act)
{
	const frames = (await status(page)).renderer.frames;
	await act({type: 'weather', strike: true});
	await expect.poll(async() => (await status(page)).renderer.frames, {timeout: slow(30_000)}).toBeGreaterThan(frames);
}

/** Mean brightness, from 0 to 255, of the rows between two shares of the view's height. */
function band(image, from, to)
{
	let sum = 0, count = 0;

	for(let y = Math.round(image.height*from); y < Math.round(image.height*to); y++)
	for(let x = 0; x < image.width; x++, count++) sum += light(image, 4*(image.width*y+x));

	return sum/count;
}

test('a called lightning strike darkens the land and the cloud away from it', async({page}) => {
	test.setTimeout(slow(150_000));
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	const act = await stage(page);
	const before = await frame(page);

	// The same place seen looking the other way, for a strike that will be behind the camera.
	await act({type: 'survey-view', camera: [5000, 0, 150, 240, -6]});
	const away = await frame(page);
	await act({type: 'survey-view', camera: [5000, 0, 150, 60, -6]});
	await settled(page);

	// The bolt has not come down yet and shines at half its full strength. The darkening follows the square of
	// that, a quarter.
	await strike(page, act);
	const lit = await frame(page);

	// Land fills the view below the horizon. A flash this strong, 1,400 meters off, takes a sixth of its brightness.
	const land = band(lit, .45, 1)/band(before, .45, 1);
	expect(band(before, .45, 1)).toBeGreaterThan(20);
	expect(land).toBeLessThan(.93);
	expect(land).toBeGreaterThan(.7);

	// The cloud just above the horizon is kilometers from the strike, so it darkens too.
	const cloud = band(lit, .27, .38)/band(before, .27, .38);
	expect(cloud).toBeLessThan(.93);
	expect(cloud).toBeGreaterThan(.7);

	// A strike whose bolt is behind the camera leaves the view as it was.
	await act({type: 'survey-view', camera: [5000, 0, 150, 240, -6]});
	const behind = await frame(page);
	expect(Math.abs(band(behind, .45, 1)/band(away, .45, 1) - 1)).toBeLessThan(.02);
	expect(Math.abs(band(behind, .27, .38)/band(away, .27, .38) - 1)).toBeLessThan(.02);
	await act({type: 'survey-view', camera: [5000, 0, 150, 60, -6]});

	// With the darkening turned down to a hundredth, a lit strike leaves the land as it was: nothing else dims or
	// tints it while a strike is on.
	await act({type: 'weather', controls: {flashDark: 1}});
	await expect.poll(async() => (await status(page)).weather.controls.flashDark).toBe(1);
	const faint = await frame(page);
	expect(Math.abs(band(faint, .45, 1)/band(before, .45, 1) - 1)).toBeLessThan(.015);
	await act({type: 'weather', controls: {flashDark: 70}});

	// Once the world moves on, the strike ends within a second and the view is as it was.
	const struck = (await status(page)).time;
	await act('pause');
	await expect.poll(async() => (await status(page)).time, {timeout: slow(30_000)}).toBeGreaterThan(struck + 1);
	await act('pause');
	await expect.poll(async() => (await status(page)).paused).toBe(true);
	const after = await frame(page);

	expect(Math.abs(band(after, .45, 1)/band(before, .45, 1) - 1)).toBeLessThan(.03);
	expect(Math.abs(band(after, .27, .38)/band(before, .27, .38) - 1)).toBeLessThan(.03);
	expect(errors).toEqual([]);
});

test('a flash that lights the land brightens ground near the strike and dims the rest', async({page}) => {
	test.setTimeout(slow(150_000));
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	const act = await stage(page, {flashLight: 100});
	const before = await frame(page);

	await strike(page, act);
	const lit = await frame(page);

	// The same frozen strike with the slider at nothing: the land is darkened evenly and nothing is lit.
	await act({type: 'weather', controls: {flashLight: 0}});
	await expect.poll(async() => (await status(page)).weather.controls.flashLight).toBe(0);
	const flat = await frame(page);
	let darker = 0, shone = 0, land = 0;

	for(let y = Math.round(before.height*.42); y < before.height; y++)
	for(let x = 0; x < before.width; x++, land++)
	{
		const at = 4*(before.width*y+x);

		if(light(lit, at) < light(before, at)*.95) darker++;

		if(light(lit, at) > light(flat, at)*1.15 + 4) shone++;
	}

	// At half strength the flash lifts the ground nearest the strike, about a tenth of the land in view, well
	// above what the even darkening would leave. Most of the land, farther off, ends darker than it began.
	console.log('Flash on the land', JSON.stringify({darker: darker/land, shone: shone/land}));
	expect(shone/land).toBeGreaterThan(.04);
	expect(darker/land).toBeGreaterThan(.3);
	expect(errors).toEqual([]);
});

test('a fired shell bursts in front of the camera and lights the land, and the panel runs a show', async({page}) => {
	test.setTimeout(slow(240_000));
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await page.setViewportSize({width: 640, height: 400});

	const act = await dryField(page);
	const view = canvas(page);
	const hidden = await page.addStyleTag({content: 'body *{visibility:hidden!important}'
		+ 'canvas[data-terrain-sandbox]{visibility:visible!important}'});

	// Night, from 30 meters above the land and looking a little upward, with the horizon three fifths of the way
	// down the view. A shell fired from here opens in the upper third of the view.
	await view.evaluate(element => element.terrainSandboxDebug.values({elevation: -12, starTwinkle: 0, shootingStars: 0}));
	await act({type: 'weather', controls: {fireworkHeight: 150}});
	await act({type: 'survey-view', camera: [5000, 0, 30, 60, 8]});
	await expect.poll(async() => (await status(page)).camera.position[0]).toBe(5000);
	await expect.poll(async() => {
		const {preparing, renderer} = await status(page);
		return !preparing && !renderer.pending && !renderer.transitions;
	}).toBe(true);

	/** Count the bright pixels in the upper half of the view: the night's stars, and a shell's when one is open. */
	const sparks = image => {
		let count = 0;

		for(let at = 0; at < 4*image.width*Math.floor(image.height/2); at += 4) if(light(image, at) > 140) count++;

		return count;
	};

	const quiet = PNG.sync.read(await view.screenshot());
	const stars = sparks(quiet);
	const land = band(quiet, .72, 1);

	/** Distance in whole meters from the camera to the launch site. */
	const away = async() => {
		const {camera, weather} = await status(page);

		return Math.round(Math.hypot(
			weather.controls.fireworkX - camera.position[0]
			, weather.controls.fireworkZ - camera.position[2]
		));
	};

	await act({type: 'weather', here: true, launch: true});
	await expect.poll(away).toBe(350);
	const {fireworkX} = (await status(page)).weather.controls;

	// The shell climbs for about two seconds and opens. While it is open the land below is brighter than before.
	let burst = 0;
	let shone = 0;

	await expect.poll(async() => {
		const now = PNG.sync.read(await view.screenshot());
		const open = sparks(now) - stars;
		burst = Math.max(burst, open);

		if(open > 80) shone = Math.max(shone, band(now, .72, 1)/land);

		return burst > 80 && shone > 1.06;
	}, {timeout: slow(120_000), intervals: [250]}).toBe(true);

	// The panel sets the pace of a show, moves the site in front of the camera and fires single shells.
	await hidden.evaluate(element => element.remove());
	const collapsed = page.locator('.terrain-panel:not([open]) > summary');

	if(await collapsed.count()) await collapsed.click();

	await labPage(page, 'Weather');
	const panel = page.locator('#terrain-section-weather');
	await expect(panel.locator('[data-weather="fireworkHeight"]')).toHaveValue('150');
	await panel.locator('[data-weather="fireworks"]').fill('20');
	await panel.locator('[data-weather="fireworkSize"]').fill('150');

	await expect.poll(async() => {
		const {fireworks, fireworkSize} = (await status(page)).weather.controls;

		return [fireworks, fireworkSize];
	}).toEqual([20, 150]);

	// Turning the camera around and launching from here moves the site to the other side of it. The show's own
	// controls left the site where it was.
	expect((await status(page)).weather.controls.fireworkX).toBe(fireworkX);
	await act({type: 'survey-view', camera: [5000, 0, 30, 240, 8]});
	await panel.locator('[data-weather-here]').click();
	await expect.poll(async() => (await status(page)).weather.controls.fireworkX).not.toBe(fireworkX);
	expect(await away()).toBe(350);

	await expect(panel.locator('[data-weather-launch]')).toBeEnabled();
	await panel.locator('[data-weather="fireworks"]').fill('0');
	await expect.poll(async() => (await status(page)).weather.controls.fireworks).toBe(0);
	expect(errors).toEqual([]);
});

test('the Weather panel sets wetness and lightning and refuses a strike from a clear sky', async({page}) => {
	test.setTimeout(slow(120_000));
	await page.goto('/games/terrain-sandbox/');
	const view = canvas(page);
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	const collapsed = page.locator('.terrain-panel:not([open]) > summary');

	if(await collapsed.count()) await collapsed.click();

	await labPage(page, 'Weather');
	const panel = page.locator('#terrain-section-weather');

	await panel.locator('[data-weather-strike]').click();
	await expect.poll(async() => (await status(page)).message).toBe('Lightning needs cloud to strike from.');

	await panel.locator('[data-weather-hold]').check();
	await panel.locator('[data-weather-wet]').fill('65');
	await expect.poll(async() => (await status(page)).weather.ground[0]).toBeCloseTo(.65, 5);
	await expect(panel.locator('[data-weather-ground]')).toHaveText(/Wetness 65%/);

	// Each group shows the few controls most people touch. The rest wait under More, folded until asked for.
	const more = name => panel.locator(`[data-more="${name}"]`);
	await expect(panel.locator('[data-weather="coverage"]')).toBeVisible();
	await expect(panel.locator('[data-weather="lightning"]')).toBeVisible();
	await expect(panel.locator('[data-weather="cloudLight"]')).toBeHidden();
	await expect(panel.locator('[data-weather="boltForks"]')).toBeHidden();
	await more('cloud').locator('summary').click();
	await more('lightning').locator('summary').click();
	await expect(more('lightning').locator('[data-weather]')).toHaveCount(15);

	// Half the sunlight a deck stops comes back as even light unless the slider says otherwise.
	await expect(panel.locator('[data-weather="cloudLight"]')).toHaveValue('50');
	await panel.locator('[data-weather="cloudLight"]').fill('30');
	await expect.poll(async() => (await status(page)).weather.controls.cloudLight).toBe(30);

	// The storm opens dark, and choosing rain afterward lifts the darkness. Neither touches the light through
	// the cloud.
	await panel.locator('[data-weather-preset="storm"]').click();
	await expect.poll(async() => (await status(page)).weather.controls.lightning).toBe(60);
	expect((await status(page)).weather.controls.stormDark).toBe(65);
	await expect(panel.locator('[data-weather="stormDark"]')).toHaveValue('65');
	await panel.locator('[data-weather="stormDark"]').fill('90');
	await expect.poll(async() => (await status(page)).weather.controls.stormDark).toBe(90);
	await expect(panel.locator('[data-weather="lightning"]')).toHaveValue('60');
	await panel.locator('[data-weather="lightning"]').fill('25');
	await expect.poll(async() => (await status(page)).weather.controls.lightning).toBe(25);

	// The options that shape a strike are weather controls, and choosing another preset keeps them.
	await panel.locator('[data-weather="boltColor"]').fill('#ff8800');
	await panel.locator('[data-weather="boltForks"]').fill('40');
	await panel.locator('[data-weather="boltSeconds"]').fill('1.5');

	await expect.poll(async() => {
		const {boltColor, boltForks, boltSeconds} = (await status(page)).weather.controls;

		return [boltColor, boltForks, boltSeconds];
	}).toEqual(['#ff8800', 40, 1.5]);

	await panel.locator('[data-weather-preset="rain"]').click();
	await expect.poll(async() => (await status(page)).weather.controls.lightning).toBe(0);
	expect((await status(page)).weather.controls.stormDark).toBe(0);
	expect((await status(page)).weather.controls.cloudLight).toBe(30);
	expect((await status(page)).weather.controls.boltColor).toBe('#ff8800');
	await expect.poll(async() => (await status(page)).weather.ground[0]).toBeCloseTo(.65, 5);
});

test('a journey finish stops the car and draws a volley beyond the boundary in the chase view', async({page}, testInfo) => {
	test.setTimeout(slow(120_000));
	await page.setViewportSize({width: 800, height: 480});
	await page.addInitScript(() => {
		localStorage.setItem('terrain-sandbox.grass', '0');
		// Observe the actual shell draw's camera-relative burst center and projection.
		const gl = WebGL2RenderingContext.prototype;
		const names = new WeakMap(), matrices = new WeakMap();
		const location = gl.getUniformLocation, matrix = gl.uniformMatrix4fv, vector = gl.uniform3f, shell = gl.uniform4f;
		gl.getUniformLocation = function(program, name) {
			const result = location.call(this, program, name);
			if(result) names.set(result, [program, name]);
			return result;
		};
		gl.uniformMatrix4fv = function(loc, transpose, data, offset = 0, ...rest) {
			const info = names.get(loc);
			if(info?.[1] === 'uViewProjection') matrices.set(info[0], data.slice(offset, offset + 16));
			return matrix.call(this, loc, transpose, data, offset, ...rest);
		};
		let visible = false, inclined = false, ground;
		gl.uniform3f = function(loc, x, y, z) {
			const info = names.get(loc);
			if(info?.[1] === 'uGround') ground = [x,y,z];
			if(info?.[1] === 'uBurst') {
				inclined = ground && Math.hypot(x-ground[0], z-ground[2]) > .28*(y-ground[1]);
				const m = matrices.get(info[0]);
				if(m) {
					const clip = i => m[i]*x + m[i+4]*y + m[i+8]*z + m[i+12];
					visible = clip(3) > 0 && Math.abs(clip(0)) < clip(3) && Math.abs(clip(1)) < clip(3);
				}
			}
			return vector.call(this, loc, x, y, z);
		};
		window.finishBursts = new Set();
		window.inclinedBursts = new Set();
		gl.uniform4f = function(loc, seed, age, climb, burn) {
			if(names.get(loc)?.[1] === 'uShell' && visible && age >= climb && age < climb + burn) {
				window.finishBursts.add(seed);
				if(inclined) window.inclinedBursts.add(seed);
			}
			return shell.call(this, loc, seed, age, climb, burn);
		};
	});
	await page.goto('/games/terrain-sandbox/');
	const view = canvas(page);
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	const generation = (await status(page)).generation;
	const recipe = {preset: 'rolling-prairie', seed: 'finish-drive', worldSize: 16384, spacing: 4,
		surround: 'none', heightScale: 0, detailAmplitude: 0, waterLevel: -24};
	const road = {type: 'road', points: [[7600,4,0], [8192,4,0]], width: 28, shoulder: 18};
	const world = {schema: 'phonics-landscape-sandbox', version: 1, camera: {position: [8040,8,0], yaw: Math.PI/2, pitch: -.08},
		landscape: {format: 'terrain-phonics', version: 1, recipe, history: [[road]], cursor: 1, revision: 1},
		settings: {elevation: -8, waterLevel: -24, quality: .5}, journeyNetwork: {plan: 'A rolling-prairie -> B\nB rolling-prairie', square: 'B'}};
	await page.locator('[data-file]').setInputFiles({name: 'last-stage.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify(world))});
	await expect.poll(async() => (await status(page)).generation).toBe(generation + 1);
	await expect.poll(async() => (await status(page)).journeyCheckpoints.some(([, , order]) => order === 4)).toBe(true);
	await view.evaluate(el => {
		const s = el.terrainSandboxDebug.state;
		const [checkpoint] = s.journeyCheckpoints.find(([, , order]) => order === 4);
		el.terrainSandboxDebug.action({type: 'journey-checkpoint', stage: 'B', checkpoint, generation: s.generation, revision: s.revision});
	});
	await expect.poll(async() => (await status(page)).mode).toBe('car');
	await view.evaluate(el => el.terrainSandboxDebug.keys({KeyW: true}));
	try {
		await expect.poll(async() => (await status(page)).journeyBraking, {intervals: [80]}).toBe(true);
		await expect(page.locator('[data-split-time]')).toHaveText(/^FINISH /);
		await expect.poll(async() => {
			const s = await status(page);
			return s.journeyBraking && s.time - s.journeySplit.at >= 3.5 && Math.abs(s.car.speed) < .05 && s.car.braking;
		}, {intervals: [40]}).toBe(true);
		await expect.poll(async() => {
			const s = await status(page);
			return !s.journeyBraking && s.car.speed > .5;
		}, {intervals: [80]}).toBe(true);
	} finally {
		await view.evaluate(el => el.terrainSandboxDebug.keys({}));
	}
	const final = await status(page);
	expect(final.journeySplit.label).toBe('Journey finish');
	expect(final.recipe.surround).toBe('natural');
	expect(final.car.x).toBeGreaterThan(8080);
	expect(final.car.x).toBeLessThan(8192);
	await expect.poll(() => page.evaluate(() => window.finishBursts.size), {intervals: [200], timeout: slow(45_000)}).toBeGreaterThan(65);
	const [all, tilted] = await page.evaluate(() => [window.finishBursts.size, window.inclinedBursts.size]);
	expect(tilted).toBeGreaterThan(8);
	expect(all-tilted).toBeGreaterThan(8);
	await testInfo.attach('finish-fireworks', {body: await view.screenshot(), contentType: 'image/png'});
});
