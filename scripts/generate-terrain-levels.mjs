// List the front menu's levels in the terrain sandbox's package manifest.
//
// The menu's circuits and journeys are sandbox saves in games/terrain-sandbox/assets/circuits and assets/journeys,
// shown in the order of each directory's manifest.json. The engine packs only the files that phonics.json names,
// so this writes those two directories into its asset list as they stand. Add, replace or remove a save, run this
// (npm run generate does), then refresh the hashes with phonics integrity. With --check it changes nothing and
// fails if the list is out of date.
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';

const game = path.join(path.dirname(fileURLToPath(import.meta.url)), '../games/terrain-sandbox');
const file = path.join(game, 'phonics.json');
const source = fs.readFileSync(file, 'utf8');
const data = JSON.parse(source);
const check = process.argv.includes('--check');
const directories = ['assets/circuits/', 'assets/journeys/'];
const levels = [];

for(const directory of directories)
{
	const names = fs.readdirSync(path.join(game, directory)).filter(name => /\.json(\.gz)?$/.test(name)).sort();

	if(!names.includes('manifest.json')) throw Error(directory + ' needs a manifest.json');

	// The manifest first, then the saves by name. The menu takes its order from the manifest, not from here.
	levels.push(directory + 'manifest.json', ...names.filter(name => name !== 'manifest.json').map(name => directory + name));

	const listed = JSON.parse(fs.readFileSync(path.join(game, directory, 'manifest.json'), 'utf8'))[directory.split('/')[1]] ?? [];

	for(const entry of listed)
	{
		const name = typeof entry === 'string' ? entry : entry?.file;

		if(!names.includes(name)) throw Error(`${directory}manifest.json lists ${name}, which is not in the directory`);
	}
}

// The levels take the place they already have in whichever asset list holds them, or follow the menu's own art.
const list = [data.assets, data.application?.assets].find(assets => assets?.some(name => name.startsWith('assets/menu/')));

if(!list) throw Error('phonics.json lists no menu assets to put the levels beside');

const kept = list.filter(name => !directories.some(directory => name.startsWith(directory)));
const at = Math.max(...kept.map((name, index) => name.startsWith('assets/menu/') ? index : -1)) + 1;
list.splice(0, list.length, ...kept.slice(0, at), ...levels, ...kept.slice(at));

const output = JSON.stringify(data, null, 2) + '\n';

if(output === source) process.exit(0);

if(check) throw Error('games/terrain-sandbox/phonics.json does not list the levels in assets/circuits and assets/journeys. Run npm run generate.');

fs.writeFileSync(file, output);
console.log('Listed ' + levels.length + ' level files in games/terrain-sandbox/phonics.json. Run phonics integrity games/terrain-sandbox to refresh its hashes.');
