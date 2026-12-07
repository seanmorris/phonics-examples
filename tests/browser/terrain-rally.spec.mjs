import {test, expect} from '@playwright/test';
import fs from 'node:fs/promises';
import {slow} from './slow.mjs';

test('Rally Lab edits route points, builds a paved stage and reloads its draft', async({page}) => {
	test.setTimeout(slow(180_000));
	await page.setViewportSize({width: 900, height: 640});
	await page.goto('/games/terrain-sandbox/?menu&lab=rally');
	const panel = page.locator('[data-tab-panel=rally]');
	const control = name => panel.locator(`[data-rally="${name}"]`);
	const status = () => page.locator('canvas[data-terrain-sandbox]').evaluate(el => JSON.parse(el.dataset.terrainSandbox));
	await expect(panel).toBeVisible({timeout: slow(60_000)});
	await expect(control('drive')).toBeDisabled();
	await expect(control('gradePreference')).toHaveValue('32');
	await expect(control('turnRadius')).toHaveValue('19.69');
	for(const [key, value] of Object.entries({width:'80', shoulder:'24', crown:'1', gradePreference:'48', turnRadius:'28'}))
	{
		await control(key).fill(value);
		await control(key).press('Tab');
	}
	await control('tool').selectOption('via');
	const map = panel.locator('canvas');
	await map.click({position: await map.evaluate(el => ({x: el.clientWidth*.5, y: el.clientHeight*.45}))});
	await expect(control('unpin')).toBeEnabled();

	const downloaded = page.waitForEvent('download');
	await control('save').click();
	const file = await downloaded;
	const doc = JSON.parse(await fs.readFile(await file.path(), 'utf8'));
	expect(doc.format).toBe('phonics-rally');
	expect(doc.pins).toHaveLength(3);
	expect(doc.road).toEqual({width:24.384, shoulder:7.3152, crown:.3048, gradePreference:12, turnRadius:8.5344});

	await control('unpin').click();
	await control('build').click();
	await expect(control('drive')).toBeEnabled({timeout: slow(85_000)});
	await expect.poll(async() => (await status()).rallyActive).toBe(true);
	await expect(control('note')).toContainText('mi');
	await control('watch').click();
	await expect.poll(async() => (await status()).offroadCPU).toBe(true);
	await control('drive').click();
	await expect.poll(async() => (await status()).offroadCPU).toBe(false);

	await control('example').click();
	await expect(control('drive')).toBeDisabled();
	await control('file').setInputFiles({name: 'saved-stage.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify(doc))});
	await expect(control('drive')).toBeEnabled({timeout: slow(85_000)});
	const again = page.waitForEvent('download');
	await control('save').click();
	const reopened = JSON.parse(await fs.readFile(await (await again).path(), 'utf8'));
	await expect(control('width')).toHaveValue('80');
	expect(reopened.road).toEqual(doc.road);
	expect(reopened.pins).toEqual(doc.pins);
	expect(reopened.layout.tiles).toEqual(doc.layout.tiles);
});

test('the three-tile rally example opens for driving across the two landscape seams', async({page}) => {
	test.setTimeout(slow(200_000));
	await page.setViewportSize({width: 900, height: 600});
	await page.goto('/games/terrain-sandbox/?menu&lab=rally');
	const field = name => page.locator(`[data-rally="${name}"]`);
	await expect(field('example')).toBeVisible({timeout: slow(60_000)});
	await field('example').click();
	await field('spacing').fill('0.1');
	await field('spacing').press('Tab');
	await field('build').click();
	await expect(field('drive')).toBeEnabled({timeout: slow(135_000)});
	await expect(field('note')).toHaveText(/4\.1[67] mi · 34 gates · Split spacing widened to 0\.13 mi on average/);
	const canvas = page.locator('canvas[data-terrain-sandbox]');
	const state = await canvas.evaluate(el => JSON.parse(el.dataset.terrainSandbox));
	expect(state.rallyActive).toBe(true);
	expect(state.mode).toBe('car');
	expect(state.recipe.grid.tiles).toHaveLength(3);
	expect(state.course.gates).toHaveLength(34);
	for(const gate of state.course.gates) expect(gate.height).toBeCloseTo(2 * state.gateSizes.road.height, 4);
});

test('the Rally Lab warns about a tile join and only applies the suggested sea level on request', async({page}) => {
	test.setTimeout(slow(150_000));
	await page.goto('/games/terrain-sandbox/?menu&lab=rally');
	const panel = page.locator('[data-tab-panel=rally]');
	const field = name => panel.locator(`[data-rally="${name}"]`);
	await expect(field('preset')).toBeVisible({timeout: slow(60_000)});
	await field('preset').selectOption('amber-dunes');
	const map = panel.locator('canvas');
	// First empty square east of the only tile.
	await map.click({position: await map.evaluate(el => ({x:el.clientWidth*.69,y:el.clientHeight*.5}))});
	await field('preset').selectOption('painted-badlands');
	await expect(field('seams')).toContainText('Steep join.', {timeout: slow(35_000)});
	await expect(field('presetSea')).toBeDisabled();

	const save = async() => {
		const pending = page.waitForEvent('download');
		await field('save').click();
		return JSON.parse(await fs.readFile(await (await pending).path(), 'utf8'));
	};
	expect((await save()).layout.tiles.every(tile => tile.waterLevel===undefined)).toBe(true);
	await field('matchSea').click();
	await expect(field('seams')).not.toContainText('Steep join.');
	const applied = await save();
	expect(applied.layout.tiles[1].waterLevel).toBeCloseTo(-800.0813, 2);
	expect(applied.layout.tiles[0].waterLevel).toBeUndefined();
	await field('waterLevel').fill('-2500');
	await field('waterLevel').press('Tab');
	expect((await save()).layout.tiles[1].waterLevel).toBeCloseTo(-762, 5);
	await field('presetSea').click();
	await expect(field('seams')).toContainText('Steep join.', {timeout: slow(35_000)});

	await field('file').setInputFiles({name:'matched-rally.json',mimeType:'application/json',buffer:Buffer.from(JSON.stringify(applied))});
	await expect(field('drive')).toBeEnabled({timeout: slow(90_000)});
	expect((await save()).layout.tiles).toEqual(applied.layout.tiles);
});
