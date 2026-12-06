import {expect, test} from '@playwright/test';
import {readFileSync} from 'node:fs';
import {slow, slowdown} from './slow.mjs';
import {labPage} from './lab.mjs';

const catalog = JSON.parse(readFileSync(new URL('../../games/terrain-sandbox/assets/soundtrack.json', import.meta.url)));

// Standing grass changes the color of the ground near the eye. Tests start with it off unless a test has chosen
// a level, so measurements of the ground keep their meaning.
test.beforeEach(async({page}) => {
	await page.addInitScript(() => {
		if(localStorage.getItem('terrain-sandbox.grass') === null) localStorage.setItem('terrain-sandbox.grass', '0');
	});
});

test('streamed songs show their ID3 credits, clear the minimap, and remember the next title', async({page}, testInfo) => {
	test.setTimeout(slow(150_000));

	// The page hides a song's credit six seconds after showing it, and a song plays for only a few minutes. On a
	// slow machine the steps below can outlast both. The credit's timer is stretched by the same factor as the
	// limits, and each measurement first shows the playing song's credit again, as the player does when a song
	// starts.
	await page.addInitScript(factor => {
		const set = window.setTimeout;

		window.setTimeout = (callback, delay, ...rest) => set(callback, delay === 6000 ? delay * factor : delay, ...rest);
	}, slowdown
	);

	// The credit is measured at its full size, so the Lab starts closed and leaves the view its whole width. A reload
	// later keeps the Lab as the test left it.
	await page.addInitScript(() => {
		if(sessionStorage.getItem('lab-closed-once')) return;

		sessionStorage.setItem('lab-closed-once', '1');
		localStorage.setItem('terrain-sandbox.lab-open', '0');
	});
	await page.setViewportSize({width: 760,height: 490});
	const requested = new Set(), errors = [];
	page.on('pageerror', error => errors.push(error.message));

	page.on('request', request => {
		if(request.url().endsWith('.mp3')) requested.add(new URL(request.url()).pathname);
	});

	const view = page.locator('canvas[data-terrain-sandbox]');
	const credit = page.locator('[data-music-credit]');
	const map = page.locator('canvas.terrain-flight-map');
	const next = page.locator('[data-music-next]');
	await page.goto('/games/terrain-sandbox/');
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	// Hosts can already have user activation by the time PHP finishes loading.
	expect(requested.size).toBeLessThanOrEqual(1);
	await view.focus();
	await page.keyboard.press('Control');
	await expect(credit).toContainText('Drift');
	await expect(credit).toContainText('Creo');
	await expect.poll(() => credit.locator('img').evaluate(img => img.naturalWidth)).toBeGreaterThan(0);
	await expect(credit).toHaveCSS('height', '128px');
	await expect(credit.locator('img')).toHaveCSS('width', '96px');
	await expect(credit.locator('strong')).toHaveCSS('font-size', '28px');
	expect(requested.size).toBe(1);
	await view.evaluate(el => el.terrainSandboxDebug.action('car'));
	await expect(map).toBeVisible({timeout: slow(45_000)});
	// The soundtrack's buttons are in the Lab's title bar.
	await page.locator('.terrain-panel:not([open]) > summary').click();
	const explore = () => labPage(page, 'Drive');
	await explore();
	await next.click();
	await expect(credit).toContainText('Slaughterhouse');
	await expect(credit).toContainText('HypercubeRecords');

	/** Index in the catalog of the song whose credit the page holds, shown or hidden. */
	const playing = async() => {
		const title = await credit.locator('strong').textContent();

		return catalog.findIndex(track => track.title === title);
	};

	/** Show the playing song's credit afresh. */
	const shown = async() => {
		const detail = catalog[await playing()];

		await view.evaluate((element, track) => {
			element.dispatchEvent(new CustomEvent('phonics-music-track', {detail: track}));
		}, detail
		);

		await expect(credit).toBeVisible();
	};

	async function space()
	{
		await shown();

		return page.evaluate(() => {
			const root = document.querySelector('.terrain-sandbox');
			const popup = root.querySelector('[data-music-credit]').getBoundingClientRect();
			const chart = root.querySelector('.terrain-flight-map').getBoundingClientRect();

			return {clearance: popup.left-chart.right,left: popup.left-root.getBoundingClientRect().left};
		});
	}

	expect((await space()).clearance).toBeGreaterThanOrEqual(6);
	await testInfo.attach('music-map', {body: await page.screenshot(), contentType: 'image/png'});
	await view.focus();
	await page.keyboard.press('m');
	await expect(map).toBeHidden();
	await next.click();
	await expect(credit).toContainText('Shiawase VIP (Vorlex Remix)');
	await expect(credit).toBeVisible();
	expect((await space()).left).toBeCloseTo(12, 0);
	await page.setViewportSize({width: 520,height: 440});
	await view.focus();
	await page.keyboard.press('m');
	await expect(map).toBeVisible();
	await next.click();
	await expect(credit.locator('strong')).toHaveText(catalog[3].title);
	expect((await space()).clearance).toBeGreaterThanOrEqual(6);
	await testInfo.attach('music-map-compact', {body: await page.screenshot(), contentType: 'image/png'});
	await page.setViewportSize({width: 360, height: 480});
	await expect(credit).toHaveCSS('height', '96px');
	expect((await space()).clearance).toBeGreaterThanOrEqual(6);
	const popup = await credit.boundingBox(), dial = await page.locator('.terrain-speedometer').boundingBox();
	expect(popup.y+popup.height).toBeLessThanOrEqual(dial.y-4);
	await expect(credit).toBeHidden({timeout: slow(10_000)});

	// A slow run can reach this point after the fourth song has ended. Whichever song is playing, the page
	// remembers the one after it.
	const resumed = await playing() + 1;

	expect(resumed).toBeGreaterThanOrEqual(4);
	await page.reload();
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	await view.focus();
	await page.keyboard.press('Control');
	await expect(credit).toContainText(catalog[resumed].title);

	for(const detail of [catalog[resumed].artist, catalog[resumed].album])
	if(detail) await expect(credit).toContainText(detail);

	expect(requested.size).toBe(resumed + 1);
	await explore();
	for(const track of catalog.slice(resumed + 1)) {
		await next.click();
		await expect(credit.locator('strong')).toHaveText(track.title);
		await expect(credit.locator('[data-artist]')).toHaveText(track.artist ?? '');
		if(track.cover) await expect.poll(() => credit.locator('img').evaluate((img, path) =>
			img.currentSrc.endsWith(path) && img.complete && img.naturalWidth > 0, track.cover)).toBe(true);
		else await expect(credit.locator('img')).toBeHidden();
	}
	expect(requested.size).toBe(catalog.length);
	await next.click();
	await expect(credit.locator('strong')).toHaveText(catalog[0].title);
	await view.evaluate(el => el.dispatchEvent(new CustomEvent('phonics-music-track', {
		detail: {id: 'encore', title: 'Encore', artist: 'Soloist'}
	})));
	await expect(credit).toContainText('Soloist');
	await expect(credit.locator('img')).toBeHidden();
	await expect(credit.locator('[data-album]')).toBeEmpty();
	expect(errors).toEqual([]);
});

test('the browser buffers one song ahead, crossfades over four seconds and skips MP3 padding', async({page}) => {
	await page.setViewportSize({width:480,height:320});
	await page.addInitScript(() => {
		const create = AudioContext.prototype.createMediaElementSource;
		window.streams = [];
		AudioContext.prototype.createMediaElementSource = function(media) {
			const previous = window.streams.at(-1);
			if(previous)
			{
				const play = media.play.bind(media);
				media.play = () => {
					window.handoff = {time: previous.currentTime, rate: previous.playbackRate, playing: !previous.paused};
					return play();
				};
			}
			window.streams.push(media);
			return create.call(this,media);
		};
	});
	const requests = new Set();
	page.on('request',r => { if(r.url().endsWith('.mp3')) requests.add(r.url()); });
	await page.goto('/games/terrain-sandbox/');
	const view = page.locator('canvas[data-terrain-sandbox]');
	const title = page.locator('[data-music-credit] strong');
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout:slow(60_000)});
	await view.focus();
	await page.keyboard.press('Control');
	await expect(title).toHaveText(catalog[0].title);
	expect(requests.size).toBe(1);
	// Play through even on a sequential HTTP stream whose server does not advertise seekable byte ranges.
	await page.evaluate(() => { window.streams[0].playbackRate = 12; });
	await expect.poll(() => requests.size, {timeout:slow(45_000)}).toBe(2);
	await expect(title).toHaveText(catalog[0].title);
	expect(await page.evaluate(() => window.streams[1].paused)).toBe(true);
	await expect(title).toHaveText(catalog[1].title, {timeout:slow(35_000)});
	expect(await page.evaluate(() => window.streams.length === 2 && !window.streams[1].paused)).toBe(true);
	expect(requests.size).toBe(2);
	const handoff = await page.evaluate(() => window.handoff);
	expect(handoff.playing).toBe(true);
	expect((catalog[0].duration-handoff.time)/handoff.rate).toBeCloseTo(4, 0);
	await expect.poll(() => page.evaluate(() => window.streams[0].paused && !window.streams[1].paused)).toBe(true);

	const intro = catalog.find(track => track.sourceTrim?.start > 0);
	if(!intro) return;

	await page.evaluate(id => localStorage.setItem('terrain-sandbox.music.next.v1', id), intro.id);
	await page.reload();
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout:slow(60_000)});
	await view.focus();
	await page.keyboard.press('Control');
	await expect(title).toHaveText(intro.title);
	const duration = await page.evaluate(() => window.streams[0].duration);
	expect(Math.abs(duration-intro.duration)).toBeLessThan(.08);
});

test('the Lab title bar plays, pauses and steps through the soundtrack independently of the game', async({page}, testInfo) => {
	await page.setViewportSize({width: 680, height: 460});
	await page.addInitScript(() => {
		const create = AudioContext.prototype.createMediaElementSource;
		window.transportMedia = [];
		AudioContext.prototype.createMediaElementSource = function(media) {
			window.transportMedia.push(media);
			return create.call(this, media);
		};
	});

	await page.goto('/games/terrain-sandbox/');
	const view = page.locator('canvas[data-terrain-sandbox]');
	const panel = page.locator('.terrain-panel');
	const group = panel.getByRole('group', {name: 'Soundtrack controls'});
	const play = group.getByRole('button', {name: 'Play music'});
	const pause = group.getByRole('button', {name: 'Pause music'});
	const previous = group.getByRole('button', {name: 'Previous track'});
	const next = group.getByRole('button', {name: 'Next track'});
	const title = page.locator('[data-music-credit] strong');
	await expect(view).toHaveAttribute('data-terrain-sandbox', /"recipe":/, {timeout: slow(60_000)});
	await play.click();
	await expect(title).toHaveText(catalog[0].title);
	await expect.poll(() => page.evaluate(() => window.transportMedia[0].currentTime)).toBeGreaterThan(.1);
	await pause.focus();
	await page.keyboard.press('Space');
	await expect(pause).toHaveAttribute('aria-pressed', 'true');
	await expect.poll(() => page.evaluate(() => window.transportMedia[0].paused)).toBe(true);
	const parkedAt = await page.evaluate(() => window.transportMedia[0].currentTime);
	const gamePaused = () => view.evaluate(el => JSON.parse(el.dataset.terrainSandbox).paused);
	expect(await gamePaused()).toBe(false);
	await view.focus();
	await page.keyboard.press('p');
	await expect.poll(gamePaused).toBe(true);
	await page.keyboard.press('p');
	await expect.poll(gamePaused).toBe(false);
	expect(await page.evaluate(() => window.transportMedia[0].currentTime)).toBe(parkedAt);

	// The transport sits in the Lab's title bar, so it works from every area and page.
	await labPage(page, 'Sky');
	await expect(pause).toHaveAttribute('aria-pressed', 'true');
	await play.click();
	await expect(play).toHaveAttribute('aria-pressed', 'true');
	await expect.poll(() => page.evaluate(() => window.transportMedia[0].currentTime)).toBeGreaterThan(parkedAt);
	await pause.click();
	await expect.poll(() => page.evaluate(() => window.transportMedia[0].paused)).toBe(true);
	await previous.click();
	await expect(title).toHaveText(catalog.at(-1).title);
	await next.click();
	await expect(title).toHaveText(catalog[0].title);
	await previous.click();
	await expect(title).toHaveText(catalog.at(-1).title);
	expect(await page.evaluate(() => window.transportMedia.length)).toBe(1);
	await play.click();
	await expect.poll(() => page.evaluate(() => window.transportMedia[1]?.currentTime ?? 0)).toBeGreaterThan(0);
	await next.click();
	await expect(title).toHaveText(catalog[0].title);

	await page.setViewportSize({width: 320, height: 500});
	// The transport shares the title bar with the area's title. Neither covers nor clips the other.
	const heading = panel.locator(':scope > summary'), area = panel.locator('.lab-area-title');
	const titleBox = await area.boundingBox(), buttons = await group.boundingBox(), sheet = await panel.boundingBox();
	expect(titleBox.x+titleBox.width).toBeLessThanOrEqual(buttons.x+1);
	expect(buttons.y).toBeLessThanOrEqual(titleBox.y+titleBox.height);
	expect(buttons.y+buttons.height).toBeGreaterThanOrEqual(titleBox.y);
	expect(buttons.x+buttons.width).toBeLessThanOrEqual(sheet.x+sheet.width+1);
	expect(await area.evaluate(el => el.scrollWidth <= el.clientWidth+1)).toBe(true);
	await heading.click();
	await expect(group).toBeHidden();
	await heading.click();
	await expect(group).toBeVisible();
	await previous.click();
	await expect(title).toHaveText(catalog.at(-1).title);
	await next.click();
	await expect(title).toHaveText(catalog[0].title);
	await expect(title).toBeVisible();
	expect(await title.evaluate(el => el.scrollHeight <= el.clientHeight+1)).toBe(true);
	await testInfo.attach('music-transport', {body: await page.screenshot(), contentType: 'image/png'});
});
