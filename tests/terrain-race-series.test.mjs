import test from 'node:test';
import assert from 'node:assert/strict';
import * as series from '../games/terrain-sandbox/browser/race-series.mjs';
import {LiveCircuit, validLook} from '../games/terrain-sandbox/browser/race-live.mjs';

const simulator = 'a'.repeat(64);

const catalog = {
	simulator
	, accepts: [simulator, 'b'.repeat(64)]
	, circuits: ['canyon', 'karst-bay', 'limestone', 'arctic-meltwater', 'salt-pans'].map(
		id => ({id, name: id.replaceAll('-', ' ').replace(/\b\w/g, letter => letter.toUpperCase())})
	)
};

const current = {course: 'c'.repeat(64), ref: {version: 1}, summary: 'canyon · 2 laps', laps: 2};

/** What the settings dialog hands the lobby: the form's values, with each hidden field at its default. */
function chosen(form, picks = {})
{
	const values = {...form.values, ...picks};

	for(const field of form.groups.flatMap(group => group.fields))
	{
		const rule = field.visibleWhen;

		if(rule && values[rule.field] !== rule.equals) values[field.name] = field.default ?? null;
	}

	return values;
}

test('the form opens on a single race on the host\'s circuit and offers matches on the packaged ones', () => {
	const form = series.form({catalog, current});
	const single = chosen(form);

	assert.equal(series.problem(single, catalog), null);
	assert.deepEqual(series.circuits(single), [series.CURRENT]);
	assert.equal(series.describe(single, catalog), 'canyon · 2 laps');

	const three = chosen(form, {series: 3, laps: 1});

	assert.equal(series.problem(three, catalog), null);
	assert.deepEqual(series.circuits(three), ['canyon', 'karst-bay', 'limestone']);
	assert.equal(series.describe(three, catalog), 'Best of 3 · Canyon, Karst Bay, Limestone · 1 lap each');
	assert.equal(three.single, null, 'a hidden field does not travel with the table');

	const five = chosen(form, {series: 5, five5: series.CURRENT});

	assert.deepEqual(series.circuits(five), ['canyon', 'karst-bay', 'limestone', 'arctic-meltwater', series.CURRENT]);
	assert.equal(series.problem(five, catalog), null);
	assert.ok(JSON.stringify(five).length < 4096, 'a table\'s settings fit the room\'s limit');
});

test('a host with no circuit of their own is offered the packaged ones, and choices are remembered', () => {
	const form = series.form({catalog});
	const single = chosen(form);

	assert.deepEqual(series.circuits(single), ['canyon']);
	assert.equal(series.problem(single, catalog), null);
	assert.ok(form.groups[1].fields.every(field => field.options.every(option => option.value !== series.CURRENT)));

	const again = series.form({catalog, remembered: chosen(form, {series: 3, three2: 'salt-pans', laps: 2})});

	assert.equal(again.values.series, 3);
	assert.equal(again.values.three2, 'salt-pans');
	assert.equal(again.values.laps, 2);
});

test('a table this build cannot race says why', () => {
	const form = series.form({catalog, current});
	const three = chosen(form, {series: 3});

	assert.match(series.problem({ref: {version: 1}, course: 'c'.repeat(64), laps: 1}, catalog), /another version/);
	assert.match(series.problem({...three, simulator: 'd'.repeat(64)}, catalog), /different race physics/);

	assert.equal(
		series.problem({...three, simulator: 'b'.repeat(64)}, catalog)
		, null
		, 'an accepted earlier build can be raced'
	);

	assert.match(series.problem({...three, three2: 'not-here'}, catalog), /does not have/);

	assert.equal(
		series.problem({...three, three2: 'not-here'})
		, null
		, 'before the catalog arrives only the shape is checked'
	);

	assert.match(series.problem({...three, three2: '../x'}), /does not have/);
	assert.match(series.problem({...three, three1: series.CURRENT, current: null}, catalog), /did not send/);
	assert.match(series.problem({...three, series: 4}, catalog), /invalid/);
	assert.match(series.problem({...three, laps: 4}, catalog), /invalid/);
	assert.match(series.problem(null, catalog), /no settings/);
	assert.equal(series.describe({...three, series: 4}, catalog), 'Incompatible race');
});

test('a single race goes to the faster finish, and a driver who does not finish loses it', () => {
	const players = ['@host:x', '@guest:x'];

	const finish = (actor, round, ticks) => ({actor, round, ticks});

	assert.equal(series.standing(players, [finish(players[0], 0, 900)], 1).over, false);

	assert.deepEqual(series.standing(players, [finish(players[0], 0, 900), finish(players[1], 0, 880)], 1).outcome, {
		winner: players[1]
		, reason: 'Race finished'
		, times: [900, 880]
		, wins: [0, 1]
		, rounds: [[900, 880]]
	});

	assert.deepEqual(series.standing(players, [finish(players[0], 0, 900), finish(players[1], 0, null)], 1).outcome, {
		winner: players[0]
		, reason: 'Race finished'
		, times: null
		, wins: [1, 0]
		, rounds: [[900, null]]
	});

	assert.equal(
		series.standing(players, [finish(players[1], 0, 900), finish(players[0], 0, 900)], 1).outcome.reason
		, 'Tie'
	);

	assert.equal(
		series.standing(players, [finish(players[0], 0, null), finish(players[1], 0, null)], 1).outcome.reason
		, 'Neither driver finished'
	);
});

test('a match ends as soon as one driver has the majority', () => {
	const [host, guest] = ['@host:x', '@guest:x'];
	const players = [host, guest];
	const entries = [];

	const race = (index, hostTicks, guestTicks) => entries.push(
		{actor: index % 2 ? guest : host, round: index, ticks: index % 2 ? guestTicks : hostTicks}
		, {actor: index % 2 ? host : guest, round: index, ticks: index % 2 ? hostTicks : guestTicks}
	);

	race(0, 900, 950);
	assert.equal(series.round(entries), 1);
	assert.deepEqual(series.standing(players, entries, 3).wins, [1, 0]);
	assert.equal(series.standing(players, entries, 3).over, false);

	race(1, null, 1000);
	assert.equal(series.standing(players, entries, 3).over, false);

	race(2, 870, 871);

	assert.deepEqual(series.standing(players, entries, 3).outcome, {
		winner: host
		, reason: 'Match finished'
		, times: null
		, wins: [2, 1]
		, rounds: [[900, 950], [null, 1000], [870, 871]]
	});

	// Two straight wins decide a best of three, and three a best of five.
	assert.equal(series.standing(players, entries.slice(0, 2), 3).over, false);

	const sweep = [];

	for(let index = 0; index < 3; index++)
		sweep.push({actor: host, round: index, ticks: 800}, {actor: guest, round: index, ticks: 900});

	assert.equal(series.standing(players, sweep.slice(0, 4), 3).outcome.winner, host);
	assert.equal(series.standing(players, sweep.slice(0, 4), 5).over, false);
	assert.deepEqual(series.standing(players, sweep, 5).outcome.wins, [3, 0]);

	// Drawn races give no win. A match that runs its length level is tied.
	const level = [0, 1, 2].flatMap(
		index => [{actor: host, round: index, ticks: 800}, {actor: guest, round: index, ticks: 800}]
	);

	assert.deepEqual(series.standing(players, level, 3).outcome, {
		winner: null
		, reason: 'Match tied'
		, times: null
		, wins: [0, 0]
		, rounds: [[800, 800], [800, 800], [800, 800]]
	});
});

/** One driver's end of the live link, with what it sent and what it told the lobby. */
function driver(me, players)
{
	const sent = [], heard = {notices: [], countdowns: [], starts: 0};

	const provider = {
		profile: () => ({id: me})

		, addEventListener() {}
		, signalPeer: async() => {}
	};

	const link = new LiveCircuit({protocol: {provider}}, {root: 'table', role: 'player', players}, {
		notice: text => heard.notices.push(text)
		, error: text => heard.notices.push(text)
		, countdown: at => heard.countdowns.push(at)
		, go: () => heard.starts++
		, look: (id, look) => (heard.looks ??= []).push([id, look])

		, disconnect() {}
	});

	link.links.set(
		link.peer
		, {
			open: true
			, transport: {
				send: (channel, data) => sent.push(JSON.parse(new TextDecoder().decode(data)))

				, close() {
				}
			}
		}
	);

	return {link, sent, heard};
}

test('the two drivers agree a start for each race of a table', t => {
	const players = ['@host:x', '@guest:x'];
	const host = driver(players[0], players), guest = driver(players[1], players);

	t.after(() => { host.link.close(); guest.link.close(); });

	// The guest measures the host's clock before it can say it is ready.
	guest.link.arm(0);
	assert.deepEqual(guest.sent.map(message => message.type), ['ping']);
	guest.link.offset = 0;
	guest.link.pings.clear();
	guest.link.negotiate();
	assert.deepEqual(guest.sent.at(-1), {type: 'ready', round: 0});

	// The host names the start only once it is on the same race's grid.
	host.link.message(players[1], 'control', guest.sent.at(-1));
	assert.equal(host.heard.countdowns.length, 0);
	host.link.arm(0);
	assert.equal(host.heard.countdowns.length, 1);
	assert.equal(host.sent.at(-1).type, 'start');
	assert.equal(host.sent.at(-1).round, 0);

	guest.link.message(players[0], 'control', host.sent.at(-1));
	assert.ok(Math.abs(guest.heard.countdowns[0] - host.heard.countdowns[0]) < 5, 'both count down to the same moment');

	// A guest that asks again, as after a reconnection, is told the same start.
	const first = host.sent.at(-1).at;

	host.link.message(players[1], 'control', {type: 'ready', round: 0});
	assert.equal(host.sent.at(-1).at, first);
	assert.equal(host.heard.countdowns.length, 1);

	// Poses and inputs carry their race, and the next race starts clean.
	guest.link.frame({tick: 6, pose: [0, 0, 0, 0, 0, 0], mapLeg: [1, 0], from: 0, data: 'AAAA'});
	assert.deepEqual(guest.sent.slice(-2).map(message => [message.type, message.round]), [['pose', 0], ['inputs', 0]]);
	host.link.message(players[1], 'control', guest.sent.at(-1));
	assert.equal(host.link.inputs.get(players[1]), 'AAAA');

	host.link.arm(1);
	assert.equal(host.link.inputs.size, 0);
	assert.equal(host.heard.countdowns.length, 1, 'the host waits for the guest to reach the next grid');
	host.link.message(players[1], 'control', guest.sent.at(-1));
	assert.equal(host.link.inputs.size, 0, 'inputs from the race before are dropped');
	host.link.message(players[1], 'realtime', {type: 'pose', round: 0, tick: 9, pose: [0, 0, 0, 0, 0, 0]});
	assert.equal(host.link.view(players[1]), null, 'so are its poses');

	guest.link.arm(1);
	assert.deepEqual(guest.sent.at(-1), {type: 'ready', round: 1});
	host.link.message(players[1], 'control', guest.sent.at(-1));
	assert.equal(host.heard.countdowns.length, 2);
	assert.equal(host.sent.at(-1).round, 1);
});

test('a start signal that arrives late still starts the driver', t => {
	const players = ['@host:x', '@guest:x'];
	const guest = driver(players[1], players);

	t.after(() => guest.link.close());

	guest.link.offset = 0;
	guest.link.arm(0);

	// A start for another race is not this one's.
	guest.link.message(players[0], 'control', {type: 'start', round: 1, at: performance.now() + 3000});
	assert.equal(guest.heard.countdowns.length, 0);

	guest.link.message(players[0], 'control', {type: 'start', round: 0, at: performance.now() - 5000});
	assert.equal(guest.heard.countdowns.length, 1);
	assert.ok(Math.abs(guest.heard.countdowns[0] - performance.now() - 3000) < 50, 'it counts down from now');
	assert.match(guest.heard.notices.at(-1), /arrived late/);

	// A follower takes poses for its race without starting in it.
	const watcher = driver(players[1], players);

	t.after(() => watcher.link.close());
	watcher.link.offset = 0;
	watcher.link.arm(2, false);
	assert.equal(watcher.sent.length, 0);
	watcher.link.message(players[0], 'control', {type: 'start', round: 2, at: performance.now() + 3000});
	assert.equal(watcher.heard.countdowns.length, 0);
	watcher.link.message(players[0], 'realtime', {type: 'pose', round: 2, tick: 9, pose: [1, 0, 0, 0, 0, 0]});
	assert.notEqual(watcher.link.view(players[0]), null);
});

test('each driver\'s car reaches the other driver, and only what this game can draw is kept', t => {
	const players = ['@host:x', '@guest:x'];
	const host = driver(players[0], players), guest = driver(players[1], players);

	t.after(() => { host.link.close(); guest.link.close(); });

	host.link.setLook({car: 'mclaren-f1', paint: '#1b6fa8', tint: null, ready: false});

	assert.deepEqual(
		host.sent.at(-1)
		, {type: 'look', look: {car: 'mclaren-f1', paint: '#1b6fa8', tint: null, ready: false}}
	);

	guest.link.message(players[0], 'control', host.sent.at(-1));

	assert.deepEqual(
		guest.heard.looks
		, [[players[0], {car: 'mclaren-f1', paint: '#1b6fa8', tint: null, ready: false}]]
	);

	// The look is sent again whenever a link opens, so a driver who connects late still sees it.
	assert.equal(host.link.look.car, 'mclaren-f1');

	guest.link.message(players[0], 'control', {type: 'look', look: {car: '../x'}});
	guest.link.message('@stranger:x', 'control', {type: 'look', look: {car: 'srt-viper'}});
	assert.equal(guest.heard.looks.length, 1, 'a bad car or a look from someone not seated is ignored');

	assert.deepEqual(
		validLook({car: 'srt-viper', paint: 'red', tint: 'x'.repeat(40), ready: 'yes'})
		, {car: 'srt-viper', paint: null, tint: null, ready: false}
	);

	assert.equal(validLook(null), null);
	assert.ok(series.GARAGE >= 10000 && series.GARAGE <= 30000, 'the drivers have a while to choose');
});
