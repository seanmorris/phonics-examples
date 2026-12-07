/**
 * The rules of an online table: one race, or a match of three or five races over a list of circuits.
 *
 * Everything here is a pure function of the table's settings and of the results the drivers have agreed, so both
 * drivers, a spectator and the tests reach the same standing from the same finishes.
 */

/** The settings layout this build opens. Tables in another layout are listed but cannot be joined. */
export const VERSION = 2;

/** Races a match may run to. A match ends as soon as one driver has won more than half of them. */
export const LENGTHS = [1, 3, 5];

/** Lap choices for packaged circuits. Zero races each circuit over the laps it was saved with. */
export const LAPS = [0, 1, 2, 3, 5];

/** Milliseconds the drivers have to choose their cars before a match. Both choosing ends it sooner. */
export const GARAGE = 20000;

/** Milliseconds a driver has to finish once the other driver has. */
export const SUDDEN_DEATH = 30000;

/** Milliseconds more for that driver's result to arrive before the finished driver stops waiting. */
export const RESULT_GRACE = 15000;

/** The circuit the host has open, sent to the other driver, as against one both builds carry. */
export const CURRENT = 'current';

const FIELDS = {1: ['single'], 3: ['three1', 'three2', 'three3'], 5: ['five1', 'five2', 'five3', 'five4', 'five5']};
const HEX = /^[0-9a-f]{64}$/;

/**
 * The circuits a table races, in order.
 * @param {object} settings The table's settings.
 * @returns {string[]} For each race a packaged circuit's ID, or CURRENT.
 */
export const circuits = settings => (FIELDS[settings?.series] ?? []).map(name => settings[name]);

const validCurrent = current => Boolean(current) && typeof current === 'object' && HEX.test(current.course)
	&& current.ref?.version === 1 && Number.isInteger(current.laps) && current.laps >= 1 && current.laps <= 20;

/**
 * Say why this build cannot race a table, or null when it can.
 * @param {object} settings The table's settings.
 * @param {{accepts: string[], circuits: {id: string}[]}|null} catalog What this build can race, once known.
 * @returns {string|null} The reason, for the lobby to show beside the table.
 */
export function problem(settings, catalog = null)
{
	if(!settings || typeof settings !== 'object') return 'This race has no settings.';

	if(settings.version !== VERSION)
		return 'This race was started by another version of the game. Reload both games to join it.';

	if(!HEX.test(settings.simulator) || (catalog && !catalog.accepts.includes(settings.simulator)))
		return 'This race was started by a version of the game with different race physics.'
			+ ' Reload both games to join it.';

	if(!LENGTHS.includes(settings.series) || !LAPS.includes(settings.laps))
	return 'This race has invalid settings.';

	for(const circuit of circuits(settings))
	{
		if(circuit === CURRENT)
		{
			if(!validCurrent(settings.current)) return 'This race did not send its circuit.';

			continue;
		}

		const named = typeof circuit === 'string' && /^[a-z0-9][a-z0-9-]{0,63}$/.test(circuit);

		if(!named || (catalog && !catalog.circuits.some(known => known.id === circuit)))
			return 'This race uses a circuit this version of the game does not have.';
	}

	return null;
}

const lapText = laps => laps + (laps === 1 ? ' lap' : ' laps');

/**
 * One line for a table in the lobby's list.
 * @param {object} settings The table's settings.
 * @param {{circuits: {id: string, name: string}[]}|null} catalog Names for the packaged circuits, once known.
 * @returns {string} For example "Best of 3 · Canyon, Karst Bay, Limestone · 1 lap each".
 */
export function describe(settings, catalog = null)
{
	if(problem(settings) !== null) return 'Incompatible race';

	const name = circuit => circuit === CURRENT
		? 'the host\'s circuit'
		: catalog?.circuits.find(known => known.id === circuit)?.name ?? circuit.replaceAll('-', ' ');

	const list = circuits(settings);
	const packaged = list.some(circuit => circuit !== CURRENT);

	if(settings.series === 1)
	{
		if(list[0] === CURRENT) return String(settings.current.summary ?? 'The host\'s circuit').slice(0, 160);

		return name(list[0]) + (settings.laps ? ' · ' + lapText(settings.laps) : '');
	}

	return 'Best of ' + settings.series + ' · ' + list.map(name).join(', ')
		+ (packaged && settings.laps ? ' · ' + lapText(settings.laps) + ' each' : '');
}

/**
 * The form the lobby shows a host who opens a table or sends a challenge.
 * @param {object} options
 * @param {{simulator: string, circuits: {id: string, name: string}[]}} options.catalog This build's circuits.
 * @param {object|null} options.current The host's open circuit as sent, or null when it cannot be raced online.
 * @param {object|null} options.remembered The settings the host chose last time, to start from.
 * @returns {object} A form for the engine's match settings dialog. Its values are the table's settings.
 */
export function form({catalog, current = null, remembered = null})
{
	const ids = catalog.circuits.map(circuit => circuit.id);

	const options = [
		...(current ? [{value: CURRENT, label: 'The circuit I have open'}] : [])
		, ...catalog.circuits.map(circuit => ({value: circuit.id, label: circuit.name}))
	];

	const values = {version: VERSION, simulator: catalog.simulator, current, series: 1, laps: 0};
	const fields = [];

	for(const [length, names] of Object.entries(FIELDS))
	{
		for(const [index, name] of names.entries())
		{
			// A single race starts on the host's own circuit, as before. A match starts on the first packaged ones.
			const first = Number(length) === 1 && current ? CURRENT : ids[index % Math.max(1, ids.length)] ?? CURRENT;
			const kept = remembered?.[name];

			values[name] = options.some(option => option.value === kept) ? kept : first;

			fields.push({
				name
				, type: 'select'
				, label: names.length === 1 ? 'Circuit' : 'Race ' + (index + 1)
				, options
				, visibleWhen: {field: 'series', equals: Number(length)}
			});
		}
	}

	if(LENGTHS.includes(remembered?.series)) values.series = remembered.series;

	if(LAPS.includes(remembered?.laps)) values.laps = remembered.laps;

	const length = {
		name: 'series'
		, type: 'select'
		, label: 'Length'
		, default: 1
		, options: LENGTHS.map(races => ({value: races, label: races === 1 ? 'Single race' : 'Best of ' + races}))
	};

	const laps = {
		name: 'laps'
		, type: 'select'
		, label: 'Laps on packaged circuits'
		, default: 0
		, options: LAPS.map(count => ({value: count, label: count ? lapText(count) : 'As each circuit is set'}))
		, help: 'The circuit you have open races over its own laps.'
	};

	const rules = 'Standing start · pass-through rivals · verified finishes · '
		+ (SUDDEN_DEATH / 1000) + ' s sudden death after the first finish';

	return {
		title: 'Start a race'
		, intro: 'Race once, or play a match over several circuits. Each race goes to the faster verified time.'
		, values

		, groups: [
			{legend: 'Match', open: true, fields: [length, laps]}
			, {legend: 'Circuits', open: true, fields}
			, {legend: 'Race rules', summary: () => rules, fields: []}
		]
	};
}

/**
 * The race the drivers are on: each race takes one result from each driver.
 * @param {object[]} entries The results agreed so far, in order.
 * @returns {number} The race's index, from zero.
 */
export const round = entries => Math.floor(entries.length / 2);

/**
 * Work out where a match stands.
 * @param {string[]} players The two drivers, host first.
 * @param {{actor: string, round: number, ticks: number|null}[]} entries Agreed results in order; null ticks is a
 *     driver who did not finish.
 * @param {number} length Races the match may run to.
 * @returns {{wins: number[], rounds: object[], over: boolean, winner: string|null, outcome: object|null}} Wins per
 *     driver, each completed race's times and winner, and once the match is over the outcome both drivers report.
 */
export function standing(players, entries, length)
{
	const wins = [0, 0], rounds = [];

	for(let index = 0; index < round(entries); index++)
	{
		const times = players.map(
			player => entries.find(entry => entry.round === index && entry.actor === player)?.ticks ?? null
		);

		let winner = null;

		if(times[0] !== null && (times[1] === null || times[0] < times[1])) winner = 0;
		else if(times[1] !== null && (times[0] === null || times[1] < times[0])) winner = 1;

		if(winner !== null) wins[winner]++;

		rounds.push({times, winner: winner === null ? null : players[winner]});
	}

	const over = Math.max(...wins) > length / 2 || rounds.length >= length;
	const winner = wins[0] === wins[1] ? null : players[wins[0] > wins[1] ? 0 : 1];
	let outcome = null;

	if(over)
	{
		const single = length === 1 ? rounds[0].times : null;

		const reason = length > 1
			? (winner === null ? 'Match tied' : 'Match finished')
			: winner !== null ? 'Race finished' : single.includes(null) ? 'Neither driver finished' : 'Tie';

		outcome = {
			winner
			, reason
			, times: single && !single.includes(null) ? single : null
			, wins
			, rounds: rounds.map(row => row.times)
		};
	}

	return {wins, rounds, over, winner, outcome};
}

export function activate({session})
{
	const constants = {VERSION, LENGTHS, LAPS, GARAGE, SUDDEN_DEATH, RESULT_GRACE, CURRENT};

	session.terrainRaceSeries = {...constants, circuits, problem, describe, form, round, standing};

	return () => { delete session.terrainRaceSeries; };
}
