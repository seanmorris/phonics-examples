import {execFileSync} from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

/** Locate quiet padding in the decoded audio timeline, in seconds from the first sample. */
export function detectMusicCues(file)
{
	const padding = .08;
	const filter = 'asetpts=N/SR/TB,silencedetect=noise=-55dB:d=0.4,ametadata=mode=print:file=-';
	const metadata = execFileSync('ffmpeg', [
		'-nostdin', '-v', 'error', '-threads', '1', '-filter_threads', '1', '-i', file
		, '-map', '0:a:0', '-af', filter, '-f', 'null', '-'
	], {encoding: 'utf8'});
	const cues = {};
	let start = null;

	// A silence_end tag is emitted only when a sample becomes audible again.
	// A start still open at EOF is trailing padding. Closed interior gaps belong to the music.
	for(const [,event,value] of metadata.matchAll(/^lavfi\.silence_(start|end)=([^\r\n]+)/gm))
	{
		if(event === 'start') start = Number(value);
		else
		{
			if(start === 0) cues.start = Math.floor((Number(value)-padding)*100)/100;

			start = null;
		}
	}

	if(start === 0) return {end: 0};

	if(start !== null) cues.end = Math.ceil((start+padding)*100)/100;

	return cues;
}

/** Copy whole MP3 frames, tags and embedded pictures into a stream whose media clock starts at zero. */
function trimMusic(source, target, {start = 0, end})
{
	const args = ['-nostdin', '-v', 'error', '-y'];
	if(start > 0) args.push('-ss', String(start));
	args.push('-i', source);
	if(end !== undefined) args.push('-t', String(end-start));
	args.push('-map', '0:a:0', '-map', '0:v?', '-map_metadata', '0', '-c', 'copy', '-fflags', '+bitexact', target);
	execFileSync('ffmpeg', args);
}

/** MP3 frame boundaries and encoder padding determine the duration the browser will actually see. */
export function trimmedMusicDuration(file, cues)
{
	const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'phonics-music-'));
	try
	{
		const clip = path.join(dir, 'clip.mp3');
		trimMusic(file, clip, cues);
		return Number(execFileSync('ffprobe', [
			'-v', 'error', '-show_entries', 'format=duration', '-of', 'default=nw=1:nk=1', clip
		], {encoding: 'utf8'}));
	}
	finally { fs.rmSync(dir, {recursive: true, force: true}); }
}

/** Both the standalone application and the site publish audio at the paths in the catalog. */
export async function copyApplicationMedia(game, metadata, destination)
{
	const source = path.resolve(game, metadata.mediaDirectory);
	const clips = new Map();
	if(metadata.soundtrackCatalog)
	{
		const tracks = JSON.parse(await fs.promises.readFile(path.join(game, metadata.soundtrackCatalog), 'utf8'));
		for(const {src, sourceTrim} of tracks)
		{
			if(!sourceTrim) continue;
			const file = path.resolve(game, decodeURIComponent(src));
			if(!file.startsWith(source+path.sep)) throw Error('Soundtrack is outside the media directory: ' + src);
			clips.set(file, sourceTrim);
		}
	}

	await fs.promises.cp(source, destination, {recursive: true, filter: file => !clips.has(file)});
	if(!clips.size) return;

	const temp = await fs.promises.mkdtemp(path.join(destination, '.phonics-music-'));
	try
	{
		const clip = path.join(temp, 'clip.mp3');
		for(const [file, cues] of clips)
		{
			trimMusic(file, clip, cues);
			await fs.promises.rename(clip, path.join(destination, path.relative(source, file)));
		}
	}
	finally { await fs.promises.rm(temp, {recursive: true, force: true}); }
}
