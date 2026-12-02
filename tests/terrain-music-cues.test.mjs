import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync} from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import {copyApplicationMedia, detectMusicCues, trimmedMusicDuration} from '../scripts/music-cues.mjs';

test('published MP3s skip sustained silence at either edge and retain stereo sound and interior rests', async t => {
	const dir = mkdtempSync(path.join(os.tmpdir(), 'phonics-music-'));
	t.after(() => rmSync(dir, {recursive: true, force: true}));
	const music = path.join(dir, 'music');
	mkdirSync(music);
	const file = path.join(music, 'Song #1.mp3');

	function scan(channels, seconds)
	{
		execFileSync('ffmpeg', [
			'-nostdin', '-v', 'error', '-y', '-filter_threads', '1', '-f', 'lavfi'
			, '-i', `aevalsrc='${channels}':s=44100:d=${seconds}`
			, '-c:a', 'libmp3lame', '-q:a', '2', '-threads', '1', file
		]);

		return detectMusicCues(file);
	}

	const tone = '0.25*sin(2*PI*330*t)';
	const phrase = `if(between(t,1,1.5)+between(t,3,4),${tone},0)`;
	// Opposite stereo phases cancel in a mono mix, even though both channels are audible.
	const sourceTrim = scan(`${phrase}|-(${phrase})`, 5);
	assert.ok(Math.abs(sourceTrim.start-.92) < .03);
	assert.ok(Math.abs(sourceTrim.end-4.08) < .03);

	const original = readFileSync(file);
	const target = path.join(dir, 'dist/music');
	writeFileSync(path.join(music, 'unchanged.mp3'), original);
	writeFileSync(path.join(dir, 'songs.json'), JSON.stringify([{src: 'music/Song%20%231.mp3', sourceTrim}]));
	await copyApplicationMedia(dir, {mediaDirectory: 'music', soundtrackCatalog: 'songs.json'}, target);
	const published = path.join(target, path.basename(file));
	assert.deepEqual(detectMusicCues(published), {});
	assert.ok(Math.abs(trimmedMusicDuration(file, sourceTrim)-3.16) < .07);
	assert.deepEqual(readFileSync(file), original);
	assert.deepEqual(readFileSync(path.join(target, 'unchanged.mp3')), original);

	// Short edge gaps and an interior rest followed by a quiet right-channel note all play through.
	assert.deepEqual(scan('0|if(between(t,0.16,0.8)+between(t,2.5,2.86),0.006*sin(2*PI*440*t),0)', 3), {});
	assert.deepEqual(scan('0|0', 1), {end: 0});
});
