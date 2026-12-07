import {readFile, writeFile} from 'node:fs/promises';
import {gzipSync} from 'node:zlib';
import {PNG} from 'pngjs';

// Pack what the front menu draws with one texture: its lettering at three sizes, the logos and PRESS START.
const assets = new URL('../games/terrain-sandbox/assets/', import.meta.url);
const width = 2048, padding = 2, letters = new Set('ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789()-+&!' + 'Press A or Enter'.replaceAll(' ', ''));
const glyphs = {}, metrics = {}, images = {}, placed = [];
let x = padding, y = padding, rowHeight = 0;

function place(sheet, source, w, h)
{
	if(x + w + padding > width)
	{
		x = padding;
		y += rowHeight + 2 * padding;
		rowHeight = 0;
	}

	const at = [x, y];
	placed.push({sheet, source, at, w, h});
	rowHeight = Math.max(rowHeight, h);
	x += w + 2 * padding;

	return at;
}

for(const name of ['small', 'font', 'large'])
{
	const font = JSON.parse(await readFile(new URL(`fonts/cruisin-php-menu-${name}.json`, assets)));
	const sheet = PNG.sync.read(await readFile(new URL(`fonts/cruisin-php-menu-${name}.png`, assets)));
	const tall = font.chars.find(g => g.id === 72);
	glyphs[name] = {};
	// Capitals run from capTop down to the baseline. The shadow baked under each letter hangs below it.
	metrics[name] = {capTop: tall.yoffset, cap: font.common.base - tall.yoffset, space: font.chars.find(g => g.id === 32).xadvance};

	for(const char of letters)
	{
		const g = font.chars.find(g => g.id === char.codePointAt(0));
		glyphs[name][char] = [...place(sheet, [g.x, g.y], g.width, g.height), g.width, g.height, g.xoffset, g.yoffset, g.xadvance];
	}
}

// The title overlay holds the logo and, below it, PRESS START. They are drawn apart, so the prompt can blink.
const overlay = PNG.sync.read(await readFile(new URL('menu/title-overlay.png', assets)));

for(const [name, [left, top, w, h]] of Object.entries({logo: [90, 15, 1025, 357], start: [570, 850, 530, 76]}))
	images[name] = [...place(overlay, [left, top], w, h), w, h, left, top];

// The SEAN MORRIS card from moving-boxes-2 (app/intro/LogoSplash.js), rendered from its HTML and CSS at five times
// its 512 by 288 screen: the shown logo above the glint that sweeps it first. Only the lettering ships, not its font.
const logo = PNG.sync.read(await readFile(new URL('menu/sean-morris.png', assets)));

for(const [name, top] of Object.entries({sean: 0, seanGlint: logo.height / 2}))
	images[name] = [...place(logo, [0, top], logo.width, logo.height / 2), logo.width, logo.height / 2, 0, top];

// The small logo that pulses in a corner while the title's demo plays.
const small = PNG.sync.read(await readFile(new URL('menu/cruisin-php-logo-small.png', assets)));
images.logoSmall = [...place(small, [0, 0], small.width, small.height), small.width, small.height, 0, 0];

const height = y + rowHeight + padding;
const pixels = Buffer.alloc(width * height * 4);

for(const {sheet, source, at, w, h} of placed)
{
	for(let dy = 0; dy < h; dy++)
	{
		for(let dx = 0; dx < w; dx++)
		{
			const src = 4 * ((source[1] + dy) * sheet.width + source[0] + dx), dst = 4 * ((at[1] + dy) * width + at[0] + dx);
			const alpha = sheet.data[src + 3];

			// Premultiply before bilinear filtering so the antialiased edges retain their color.
			for(let c = 0; c < 3; c++) pixels[dst + c] = Math.round(sheet.data[src + c] * alpha / 255);
			pixels[dst + 3] = alpha;
		}
	}
}

for(const [file, data] of [
	['menu/menu.json', Buffer.from(JSON.stringify({width, height, overlay: [overlay.width, overlay.height], metrics, glyphs, images}) + '\n')]
	, ['menu/menu.rgba.gz', gzipSync(pixels, {level: 9})]
]){
	const path = new URL(file, assets);

	if(process.argv.includes('--check'))
	{
		if(!(await readFile(path)).equals(data)) throw Error('Regenerate ' + file);
	}
	else await writeFile(path, data);
}
