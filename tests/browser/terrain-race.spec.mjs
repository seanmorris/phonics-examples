import {test,expect} from '@playwright/test';
import {execFileSync} from 'node:child_process';
import {readFile} from 'node:fs/promises';
import {gunzipSync} from 'node:zlib';
import {MatrixFixture} from './fixtures/terrain-race-room.mjs';

test('the mouse can highlight and open front menu items', async({page}) => {
	await page.goto('/games/terrain-sandbox/?menu');
	const canvas = page.locator('.terrain-stage canvas').first();
	const row = page.locator('[data-menu-live]');
	await expect(row).toContainText('Press any key', {timeout: 60000});
	await canvas.click({position: {x: 10, y: 10}});
	await expect(row).toHaveText('Main Menu: Single Player');

	// The menu is centered on a 1280 by 720 design surface, including on a letterboxed canvas.
	const box = await canvas.boundingBox();
	const scale = Math.min(box.width / 1280, box.height / 720);
	const x = box.x + box.width / 2 + (352 - 640) * scale;
	const y = box.y + box.height / 2 + (386 - 360) * scale;
	await page.mouse.move(x, y);
	await expect(row).toHaveText('Main Menu: Multiplayer');
	await page.mouse.click(x, y);
	await expect(page.getByRole('button', {name: 'Continue with Matrix'})).toBeVisible();
});

test('Multiplayer in the front menu opens Matrix sign-in for a new driver', async({page}) => {
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await page.goto('/games/terrain-sandbox/?menu');
	const row = page.locator('[data-menu-live]');
	await expect(row).toContainText('Press any key', {timeout: 60000});
	const canvas = page.locator('.terrain-stage canvas').first();
	await canvas.press('Enter', {delay: 100});
	await expect(row).toHaveText('Main Menu: Single Player');
	await canvas.press('ArrowDown', {delay: 100});
	await expect(row).toHaveText('Main Menu: Multiplayer');
	await canvas.press('Enter', {delay: 100});
	await expect(page.getByRole('button', {name: 'Continue with Matrix'})).toBeVisible();
	expect(errors).toEqual([]);
});

// A live race's news shows in the lobby. A recorded or ghost drive's shows in the dialog it was started from.
const notice=p=>p.locator('p[data-race-status]');
const drive=p=>p.locator('p[data-drive-status]');
// Who drove the chosen ghost and in what time, shown as soon as it is chosen.
const ghostFacts=p=>p.locator('.terrain-race-ghost .terrain-race-facts');
const button=(p,name)=>p.getByRole('button',{name,exact:true}).first();
const click=(p,name)=>button(p,name).click({force:true});
// The bar reads "Go!" at the green and then the running clock, which a match prefixes with the race and the score.
const start=p=>p.waitForFunction(()=>/^Go!|(^|· )0:\d\d\.\d\d( \/ \d+:\d\d\.\d\d)?$/.test(document.querySelector('.terrain-race-bar span')?.textContent??''),null,{timeout:120000});
const accelerate=p=>p.evaluate(()=>document.querySelector('canvas').terrainSandboxDebug.keys({KeyW:true}));
// The lobby prints a time as the game does: minutes, seconds and hundredths from sixtieths of a second.
const clock=ticks=>{
	const cs=Math.round(ticks*100/60);
	return Math.floor(cs/6000)+':'+String(Math.floor(cs/100)%60).padStart(2,'0')+'.'+String(cs%100).padStart(2,'0');
};

/** A room and the drivers in it, each in a browser context of their own with the flat test course loaded. */
async function raceRoom(browser,baseURL,info)
{
	const file=info.outputPath('course.json');
	execFileSync('php',['games/terrain-sandbox/tests/online-circuit.php'],{env:{...process.env,TERRAIN_RACE_FIXTURE:file}});
	const fixture=JSON.parse(await readFile(file,'utf8'));
	const room=new MatrixFixture(), contexts=[];
	async function player(name) {
		const context=await browser.newContext({viewport:{width:740,height:500},baseURL});
		contexts.push(context);
		await room.attach(context,'@'+name+':example.test');
		await context.addInitScript(()=>{
			// This test exercises PHP simulation and the real network channels. Other specs cover rasterization.
			for(const method of ['drawElements','drawElementsInstanced','drawArrays','drawArraysInstanced'])
				WebGL2RenderingContext.prototype[method]=()=>{};
			const Original=window.RTCPeerConnection;
			window.raceConnections=[];
			window.RTCPeerConnection=class extends Original {
				constructor(...args){super(...args);window.raceConnections.push(this);}
			};
		});
		const p=await context.newPage();
		p.setDefaultTimeout(90000);
		await p.goto('/games/terrain-sandbox/');
		await p.waitForFunction(()=>document.querySelector('canvas')?.terrainSandboxDebug?.state?.mode,null,{timeout:120000});
		await p.evaluate(world=>document.querySelector('canvas').terrainSandboxDebug.action({type:'load',json:JSON.stringify(world)}),fixture.spec.world);
		await p.waitForFunction(()=>document.querySelector('canvas')?.terrainSandboxDebug?.state?.settings?.waterLevel===-5);
		await p.locator('[data-online-race]').evaluate(e=>e.click());
		await p.waitForSelector('.phonics-room-game.is-connected');
		return p;
	}
	return {file,player,close:async()=>{ for(const context of contexts) await context.close(); }};
}

test('durable ghost, verified successor, live race, spectator, recovery and rematch',async({browser,baseURL},info)=>{
	test.setTimeout(600000);
	const {file,player,close}=await raceRoom(browser,baseURL,info);
	try {
		const author=await player('pilot');
		await click(author,'Record a challenge');
		await author.locator('.terrain-race-card input[type=file]').setInputFiles(file);
		await click(author,'Post my ghost');
		await expect(author.locator('.terrain-race-ghost select option:not([disabled])')).toHaveCount(1);
		await author.context().close();

		const challenger=await player('racer');
		await click(challenger,'Race a ghost');
		await expect(ghostFacts(challenger)).toContainText('Driven by pilot',{timeout:90000});
		await click(challenger,'Race ghost');
		await start(challenger);
		await accelerate(challenger);
		// The dialog comes back with how the drive went.
		await expect(drive(challenger)).toContainText('Faster',{timeout:90000});
		await challenger.evaluate(()=>document.querySelector('canvas').terrainSandboxDebug.keys({}));
		await click(challenger,'Post my ghost');
		await expect(challenger.locator('.terrain-race-ghost select option:not([disabled])')).toHaveCount(2);
		await click(challenger,'Close Race a ghost');

		const host=await player('leader');
		await expect(ghostFacts(host)).toContainText('Driven by racer',{timeout:90000});
		await click(host,'Start a race');
		await host.getByRole('dialog').getByRole('button',{name:'Start race',exact:true}).click();
		await click(challenger,'Preview course');
		await expect(notice(challenger)).toContainText('Hosted by');
		await click(challenger,'Join');
		await Promise.all([start(host),start(challenger)]);

		const watcher=await player('watcher');
		// The course preview action changes the live row's layout when the listing arrives.
		await expect(button(watcher,'Preview course')).toBeVisible();
		await button(watcher,'Watch').click();
		await watcher.waitForFunction(()=>window.raceConnections.some(c=>c.connectionState==='connected'),null,{timeout:90000});
		await host.evaluate(async()=>{
			// Exercise the same recovery notification the browser emits when its interface briefly drops.
			const peer=window.raceConnections[0];
			Object.defineProperty(peer,'connectionState',{configurable:true,value:'disconnected'});
			peer.dispatchEvent(new Event('connectionstatechange'));
			await new Promise(resolve=>setTimeout(resolve,250));
			delete peer.connectionState;
			peer.dispatchEvent(new Event('connectionstatechange'));
		});
		await expect(notice(host)).toContainText('reconnected',{timeout:30000});
		await Promise.all([accelerate(host),accelerate(challenger)]);
		for(const p of [host,challenger,watcher]) await expect(notice(p)).toContainText(/wins · .* \/ |Tie · .* \/ /,{timeout:180000});
		expect(await notice(host).textContent()).toBe(await notice(challenger).textContent());
		// Both peers can show the finish times before Matrix confirms the result. Rematch opens after confirmation.
		await expect(button(host,'Rematch')).toBeVisible();
		// A finished table leaves nothing behind in the driver's browser.
		expect(await host.evaluate(()=>Object.keys(localStorage).filter(key=>key.startsWith('terrain.live.')))).toEqual([]);
		await expect(button(watcher,'Rematch')).toHaveCount(0);
		await click(host,'Rematch');
		await click(challenger,'Decline');
	} finally {
		await close();
	}
});

test('a best of three is won in two races, the first by sudden death',async({browser,baseURL},info)=>{
	test.setTimeout(600000);
	const {player,close}=await raceRoom(browser,baseURL,info);
	try {
		const host=await player('leader'), challenger=await player('racer');
		await click(host,'Start a race');
		const dialog=host.getByRole('dialog');
		await dialog.locator('select[name=series]').selectOption({label:'Best of 3'});
		// The packaged circuits need steering. Every race here is on the straight the host has open.
		for(const race of ['three1','three2','three3']) await dialog.locator('select[name='+race+']').selectOption({label:'The circuit I have open'});
		await dialog.getByRole('button',{name:'Start race',exact:true}).click();
		await expect(challenger.locator('.phonics-room-game')).toContainText('Best of 3');
		await click(challenger,'Join');

		// Both drivers choose a car while the course loads behind the screen. The challenger takes the next car.
		const said=p=>p.locator('[data-menu-live]');
		const canvas=p=>p.locator('.terrain-stage canvas').first();
		await Promise.all([host,challenger].map(p=>expect(said(p)).toContainText('Choose your car',{timeout:120000})));
		await canvas(challenger).press('ArrowRight',{delay:100});
		await canvas(challenger).press('Enter',{delay:100});
		await canvas(host).press('Enter',{delay:100});
		await Promise.all([start(host),start(challenger)]);
		const [hostState,challengerState]=await Promise.all([host,challenger].map(p=>p.evaluate(()=>document.querySelector('canvas').terrainSandboxDebug.state)));
		expect(challengerState.carModel).not.toBe(hostState.carModel);
		expect(hostState.onlineRivalCar).toBe(challengerState.carModel);
		expect(challengerState.onlineRivalCar).toBe(hostState.carModel);

		// Race 1: only the host drives. The first finish gives the other driver thirty seconds, shown on both HUDs.
		await accelerate(host);
		await expect(challenger.getByText(/^SUDDEN DEATH \d+$/)).toBeAttached({timeout:90000});
		await expect(host.getByText(/^SUDDEN DEATH \d+$/)).toBeAttached({timeout:90000});
		await Promise.all([host,challenger].map(p=>expect(notice(p)).toContainText(/Race 1 · @leader:example\.test wins · \d+:\d\d\.\d\d \/ DNF/,{timeout:180000})));

		// Race 2 starts by itself on the next grid, with the score in the bar.
		await Promise.all([start(host),start(challenger)]);
		for(const p of [host,challenger]) await expect(p.locator('.terrain-race-bar span')).toContainText(/Race 2 of 3 · [01]–[01]/);
		await expect(challenger.getByText(/^SUDDEN DEATH \d+$/)).toHaveCount(0);
		await accelerate(host);
		await challenger.waitForTimeout(2000);
		await accelerate(challenger);
		await Promise.all([host,challenger].map(p=>expect(notice(p)).toContainText('@leader:example.test wins the match · 2–0',{timeout:180000})));
		expect(await challenger.evaluate(()=>Object.keys(localStorage).filter(key=>key.startsWith('terrain.live.')))).toEqual([]);
		await expect(host.locator('.terrain-race-live details')).toHaveCount(4);
	} finally {
		await close();
	}
});

test('a driver who forfeits a race leaves no news behind, and the other hears they won',async({browser,baseURL},info)=>{
	test.setTimeout(600000);
	const {player,close}=await raceRoom(browser,baseURL,info);
	try {
		const host=await player('leader'), challenger=await player('racer');
		await click(host,'Start a race');
		await host.getByRole('dialog').getByRole('button',{name:'Start race',exact:true}).click();
		await click(challenger,'Join');
		await Promise.all([start(host),start(challenger)]);
		// Leaving a race under way asks first: the race is forfeit.
		await click(challenger,'Return to lobby');
		await click(challenger,'Forfeit and leave?');
		await expect(notice(host)).toHaveText('@racer:example.test left the race · you win',{timeout:90000});
		await expect(challenger.locator('.terrain-race-live')).toBeHidden();
		await expect(challenger.locator('.terrain-race-bar')).toBeHidden();
	} finally {
		await close();
	}
});

test('races recorded by an earlier build replay in the browser',async({browser,baseURL},info)=>{
	test.setTimeout(600000);
	const {player,close}=await raceRoom(browser,baseURL,info);
	const races=new URL('../../games/terrain-sandbox/tests/races/',import.meta.url);
	const expected=JSON.parse(await readFile(new URL('expected.json',races),'utf8'));
	try {
		const p=await player('archivist');
		for(const [name,want] of Object.entries(expected)) {
			// What "Save recorded run" wrote on that build. Its finish must fall on the same tick in WebAssembly PHP.
			const buffer=gunzipSync(await readFile(new URL(name+'.json.gz',races)));
			await p.locator('.terrain-race-card input[type=file]').setInputFiles({name:name+'.json',mimeType:'application/json',buffer});
			await expect(drive(p)).toContainText('Finished · '+clock(want.ticks),{timeout:240000});
			await expect(p.locator('.terrain-race-card details p')).toHaveCount(want.splits.length);
		}
	} finally {
		await close();
	}
});
