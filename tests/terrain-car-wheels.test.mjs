import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import {gunzipSync} from 'node:zlib';

test('both Jaguar front wheels roll concentrically around the animated axle', () => {
	const root = new URL('../games/terrain-sandbox/assets/jaguar-xj220/', import.meta.url);
	const mesh = gunzipSync(readFileSync(new URL('mesh.bin.gz', root)));
	const {wheelLayout: [, , axleZ, axleY]} = JSON.parse(readFileSync(new URL('lamps.json', root)));
	const wheels = [[], []];

	for(let i = 0; i < mesh.readUInt32LE(0); i++)
	{
		const vertex = 16 + 28*i;
		const z = mesh.readFloatLE(vertex+8);

		if(mesh[vertex+27] !== 225 || z < 0) continue;

		const x = mesh.readFloatLE(vertex);
		wheels[Number(x > 0)].push([Math.abs(x), mesh.readFloatLE(vertex+4) - axleY, z - axleZ]);
	}

	for(const wheel of wheels)
	{
		assert.ok(wheel.length > 0);
		// The outer sidewall ring should be centered on the spin axis on both sides.
		const outerX = Math.max(...wheel.map(([x]) => x));
		const ring = wheel.filter(([x]) => x >= outerX - .003);

		for(const axis of [1, 2])
		{
			const coords = ring.map(vertex => vertex[axis]);
			const offset = (Math.min(...coords) + Math.max(...coords))/2;
			assert.ok(Math.abs(offset) < .003, 'The outer sidewall ring wobbles around the hub');
		}

		const heights = [];

		for(let degree = 0; degree < 360; degree += 5)
		{
			const angle = degree*Math.PI/180;
			const c = Math.cos(angle), s = Math.sin(angle);
			heights.push(Math.min(...wheel.map(([,y,z]) => y*c - z*s)));
		}

		// The faceted tire has a small variation between tread vertices.
		const runout = Math.max(...heights) - Math.min(...heights);
		assert.ok(runout < .004, `Front wheel moves vertically by ${(runout*1000).toFixed(1)} mm per turn`);
	}
});
