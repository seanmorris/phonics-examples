/** Draw each line once at the source font's resolution. The wipe clips the finished lettering. */
async function loadFont(archive, name)
{
	const root = 'application/assets/fonts/';
	const metrics = JSON.parse(new TextDecoder().decode(await archive.read(root + name + '.json')));
	const image = await createImageBitmap(new Blob([await archive.read(root + metrics.pages[0])], {type: 'image/png'}));
	const glyphs = new Map(metrics.chars.map(glyph => [String.fromCodePoint(glyph.id), glyph]));

	function draw(canvas, text)
	{
		const line = Array.from(text, character => glyphs.get(character));
		let pen = 0, left = Infinity, right = -Infinity, top = Infinity, bottom = -Infinity;
		for(const g of line)
		{
			left = Math.min(left, pen + g.xoffset);
			right = Math.max(right, pen + g.xoffset + g.width);
			top = Math.min(top, g.yoffset);
			bottom = Math.max(bottom, g.yoffset + g.height);
			pen += g.xadvance;
		}
		canvas.width = right - left;
		canvas.height = bottom - top;
		const ctx = canvas.getContext('2d');
		pen = -left;
		for(const g of line)
		{
			ctx.drawImage(image, g.x, g.y, g.width, g.height, pen + g.xoffset, g.yoffset - top, g.width, g.height);
			pen += g.xadvance;
		}
	}

	return {draw, close: () => image.close()};
}

function clock(seconds)
{
	const ticks = Math.round(seconds * 100);
	return Math.floor(ticks / 6000) + ':' + String(Math.floor(ticks / 100) % 60).padStart(2, '0')
		+ '.' + String(ticks % 100).padStart(2, '0');
}

function wipe(line, elapsed, duration)
{
	const remaining = 100 * (1 - Math.min(1, Math.max(0, elapsed / duration)));
	const clip = remaining === 0 ? 'none' : 'inset(0 ' + remaining.toFixed(2) + '% 0 0)';
	if(line.style.clipPath !== clip) line.style.clipPath = clip;
}

export async function activate({archive, canvas, module})
{
	const panel = canvas.closest('.terrain-sandbox').querySelector('[data-split-time]');
	const [heading, time] = panel.querySelectorAll('canvas');
	const [small, large] = await Promise.all(['cruisin-php-menu-small','cruisin-php-menu-font'].map(name => loadFont(archive, name)));
	const motion = matchMedia('(prefers-reduced-motion: reduce)');
	let lastHeading, lastSeconds;

	module.drawCheckpoint = split => {
		if(!split)
		{
			if(!panel.hidden) panel.hidden = true;
			return;
		}

		const {age, seconds, finish} = split;
		const label = finish ? 'FINISH' : 'CHECKPOINT';
		if(lastHeading !== label || lastSeconds !== seconds)
		{
			const value = clock(seconds);
			if(lastHeading !== label) small.draw(heading, label);
			if(lastSeconds !== seconds) large.draw(time, value);
			panel.setAttribute('aria-label', label + ' ' + value);
			lastHeading = label;
			lastSeconds = seconds;
		}

		panel.hidden = false;
		wipe(heading, motion.matches ? 1 : age, .24);
		wipe(time, motion.matches ? 1 : age - .12, .32);
		const dim = !motion.matches && age >= .52 && age < 1.32 && (age - .52) % .4 < .16;
		time.style.opacity = dim ? '.25' : '1';
	};

	return () => {
		delete module.drawCheckpoint;
		small.close();
		large.close();
	};
}
