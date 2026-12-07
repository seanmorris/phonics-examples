import {readFile, writeFile} from 'node:fs/promises';
import {gzipSync} from 'node:zlib';
import {PNG} from 'pngjs';

const root = new URL('../games/terrain-sandbox/assets/fonts/', import.meta.url);
const width = 512, padding = 2, glyphs = {};
const rows = [];
let x = padding, y = padding, rowHeight = 0;

// Keep both sizes in one texture so the HUD can draw every letter and digit in one batch.
const labels
	= 'CHECKPOINTFINISH LAP#0123456789 READY GO POS OF YOU WIN CPU WINS TIE DNF stndrh PACKAGE ACQUIRED LOST STOLEN DELIVERED';

for(const [name, letters] of [['small', labels], ['font', '0123456789:.GO!YOU WIN/FINAL LAP SUDDEN DEATH']])
{
	const file = 'cruisin-php-menu-' + name;
	const font = JSON.parse(await readFile(new URL(file + '.json', root)));
	const sheet = PNG.sync.read(await readFile(new URL(file + '.png', root)));
	glyphs[name] = {};

	for(const char of new Set(letters))
	{
		let g = font.chars.find(g => g.id === char.codePointAt(0));
		let source = sheet;

		if(char === '/' && !g)
		{
			// The original face lacks the slash. Use the matching glyph from the extended Cruisin' sheet.
			source = PNG.sync.read(await readFile(new URL('./assets/terrain-checkpoint-slash.png', import.meta.url)));
			g = {x: 0, y: 0, width: source.width, height: source.height, xoffset: 2, yoffset: 7, xadvance: 48};
		}

		if(x + g.width + padding > width)
		{
			x = padding;
			y += rowHeight + 2 * padding;
			rowHeight = 0;
		}

		glyphs[name][char] = [x, y, g.width, g.height, g.xoffset, g.yoffset, g.xadvance];
		rows.push({sheet: source, g, x, y});
		rowHeight = Math.max(rowHeight, g.height);
		x += g.width + 2 * padding;
	}
}

const height = y + rowHeight + padding;
const pixels = Buffer.alloc(width * height * 4);

for(const {sheet, g, x, y} of rows)
{
	for(let dy = 0; dy < g.height; dy++)
	{
		for(let dx = 0; dx < g.width; dx++)
		{
			const src = 4 * ((g.y + dy) * sheet.width + g.x + dx), dst = 4 * ((y + dy) * width + x + dx);
			const alpha = sheet.data[src + 3];

			// Premultiply before bilinear filtering so the antialiased edges retain their color.
			for(let c = 0; c < 3; c++) pixels[dst + c] = Math.round(sheet.data[src + c] * alpha / 255);
			pixels[dst + 3] = alpha;
		}
	}
}

for(const [file, data] of [
	['checkpoint.json', Buffer.from(JSON.stringify({width, height, glyphs}) + '\n')]
	, ['checkpoint.rgba.gz', gzipSync(pixels, {level: 9})]
]){
	const path = new URL(file, root);

	if(process.argv.includes('--check'))
	{
		if(!(await readFile(path)).equals(data)) throw Error('Regenerate ' + file);
	}
	else await writeFile(path, data);
}
