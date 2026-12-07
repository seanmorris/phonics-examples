/** Transparent navigation symbols over the GPU-rendered terrain chart. */
const padding = 24;
const northFont = 'bold 14px sans-serif';

// The two exits share a stage. At a fork, favor the chosen arm (or the nearer gantry until then).

function nextJourneyGate(gates, passed, state, position)
{
	if(!gates.length) return null;

	const stages = [state?.journeySquare, ...(state?.journeyExits ?? [])];
	const progress = new Map();

	const order = station => station === 'start' ? 0 : station === 'finish' ? 4 : 4 * Number(station);

	for(const key of Object.keys(passed))
	{
		const [stage, station] = key.split('/');

		if(station === 'finish') return null;

		progress.set(stage, Math.max(progress.get(stage) ?? -1, order(station)));
	}

	let next = null, bestOrder = Infinity, bestDistance = Infinity;

	for(const gate of gates)
	{
		const stage = stages[gate.square] ?? gate.square;

		if(gate.square && state?.journeyBranch && stage !== state.journeyBranch) continue;

		const station = order(gate.station);

		if(station <= (progress.get(String(stage)) ?? -1)) continue;

		const rank = station + (gate.square ? 5 : 0);
		const distance = (gate.x-position[0])**2 + (gate.z-position[1])**2;

		if(rank < bestOrder || (rank === bestOrder && distance < bestDistance))
		{
			next = gate;
			bestOrder = rank;
			bestDistance = distance;
		}
	}

	return next;
}

// A split compass-rose point attached to the rim. Keep the letter upright through a full turn.

function drawNorth(ctx, x, y, angle, label)
{
	ctx.save();
	ctx.translate(x, y);
	ctx.rotate(angle);

	ctx.beginPath();
	ctx.moveTo(-17, 2);
	ctx.lineTo(0, -21);
	ctx.lineTo(17, 2);
	ctx.lineTo(0, -1);
	ctx.closePath();

	ctx.lineJoin = 'round';
	ctx.lineWidth = 2;
	ctx.strokeStyle = '#bdc8c6';
	ctx.stroke();
	ctx.fillStyle = '#303b41';
	ctx.fill();

	ctx.beginPath();
	ctx.moveTo(0, -21);
	ctx.lineTo(17, 2);
	ctx.lineTo(0, -1);
	ctx.closePath();
	ctx.fillStyle = '#172024';
	ctx.fill();

	ctx.translate(0, -8);
	ctx.rotate(-angle);
	ctx.font = northFont;
	ctx.textAlign = 'left';
	ctx.textBaseline = 'alphabetic';
	ctx.fillStyle = '#fff';
	ctx.fillText('N', label.x, label.y);
	ctx.restore();
}

function drawGate(ctx, x, y, angle, width, checked, next)
{
	const height = checked ? 6 : 4;

	ctx.save();
	ctx.translate(x, y);
	ctx.rotate(angle);
	ctx.strokeStyle = '#17251f';
	ctx.lineWidth = next && checked ? 5 : 3;
	ctx.strokeRect(-width/2, -height/2, width, height);
	ctx.fillStyle = next && !checked ? '#ffdc35' : '#f5f1df';
	ctx.fillRect(-width/2, -height/2, width, height);

	if(checked)
	{
		const columns = 2*Math.max(2, Math.round(width/(2*height)));
		const cell = width/columns;
		ctx.fillStyle = '#18221f';

		for(let i = 0; i < columns; i++)
			ctx.fillRect(-width/2+i*cell, (i%2-1)*height/2, cell, height/2);

		if(next)
		{
			ctx.lineWidth = 2;
			ctx.strokeStyle = '#ffdc35';
			ctx.strokeRect(-width/2-1, -height/2-1, width+2, height+2);
		}
	}

	ctx.restore();
}

export function activate({module, canvas, session})
{
	const {FOOT} = module.terrainUnits;
	const map = document.createElement('canvas');
	map.className = 'terrain-flight-map';
	map.setAttribute('role', 'img');
	map.setAttribute('aria-label', 'Heading-up terrain elevation map');
	map.hidden = true;

	canvas.parentElement.append(map);
	const frame = map.closest('.terrain-sandbox'), ctx = map.getContext('2d');
	frame.style.setProperty('--chart-padding', padding + 'px');

	// Center the visible ink at the pin's rotated anchor while keeping the N upright.
	ctx.font = northFont;
	const ink = ctx.measureText('N');
	const northLabel = {
		x: (ink.actualBoundingBoxLeft - ink.actualBoundingBoxRight) / 2
		, y: (ink.actualBoundingBoxAscent - ink.actualBoundingBoxDescent) / 2
	};

	/** Stroke behind the ink so even the smallest dot keeps its full colored center. */
	function paintMarker(color, ringWidth = 0)
	{
		ctx.strokeStyle = '#21302a';
		ctx.lineWidth = ringWidth + 5;
		ctx.stroke();

		ctx.strokeStyle = '#fff';
		ctx.lineWidth = ringWidth + 3.5;
		ctx.stroke();

		if(ringWidth)
		{
			ctx.strokeStyle = color;
			ctx.lineWidth = ringWidth;
			ctx.stroke();

			return;
		}

		ctx.fillStyle = color;
		ctx.fill();
	}

	function hide()
	{
		if(map.hidden) return;

		map.hidden = true;
		frame.classList.remove('has-flight-map', 'stack-map-hud');
	}

	module.drawTerrainMap = data => {
		const chart = data?.map;

		if(!chart)
		{
			hide();

			return;
		}

		const {span, bearing, position, circular} = chart;
		const size = chart.size ?? Math.round(Math.min(184, data.width*.235, data.height*.245));

		frame.classList.toggle('stack-map-hud', Boolean(chart.stackHud));

		const extent = size + 2*padding;

		if(map.hidden || map.width !== extent)
		{
			map.hidden = false;
			map.width = map.height = extent;
			ctx.setTransform(1, 0, 0, 1, padding, padding);
			frame.style.setProperty('--flight-map-size', size + 'px');
			frame.classList.add('has-flight-map');
		}

		const mid = size/2;
		const c = Math.cos(bearing), s = Math.sin(bearing);
		const scale = size/span;
		const [centerX, centerZ] = position;

		function offset(x, z)
		{
			const dx = (x-centerX)*scale, dz = (z-centerZ)*scale;

			return [c*dx+s*dz, -s*dx+c*dz];
		}

		const edgeDistance = (x, y) => circular ? Math.hypot(x, y) : Math.max(Math.abs(x), Math.abs(y));

		const edgeFit = (x, y) => mid / Math.max(mid, edgeDistance(x, y));
		ctx.clearRect(-padding, -padding, extent, extent);

		if(size < 16) return;

		ctx.save();
		ctx.beginPath();

		if(circular) ctx.arc(mid, mid, mid, 0, 2*Math.PI);
		else ctx.rect(0, 0, size, size);

		ctx.clip();

		const state = session.terrainSandbox?.state;
		const circuit = state?.circuit;
		const route = circuit?.preview ? circuit.activePoints : circuit?.active && circuit.points;

		const journey = chart.journeyGeneration != null && module.journeyMap?.generation === chart.journeyGeneration
			? module.journeyMap
			: null;

		if(journey)
		{
			ctx.save();
			ctx.translate(mid, mid);
			ctx.transform(c*scale, -s*scale, s*scale, c*scale, 0, 0);
			ctx.translate(-centerX, -centerZ);
			ctx.lineJoin = 'round';

			for(const [width, color] of [[4, '#162a23'], [2, '#ffd272']])
			{
				ctx.strokeStyle = color;
				ctx.lineWidth = width/scale;
				ctx.stroke(journey.path);
			}

			ctx.restore();
		}

		if(route && chart.showRoute !== false)
		{
			ctx.beginPath();

			for(const [i,[x,z]] of route.entries())
			{
				const [px,py] = offset(x, z);

				if(i) ctx.lineTo(mid+px, mid+py);
				else ctx.moveTo(mid+px, mid+py);
			}

			ctx.closePath();
			ctx.lineJoin = 'round';
			ctx.lineWidth = 4;
			ctx.strokeStyle = '#162a23';
			ctx.stroke();

			ctx.lineWidth = 2;
			ctx.strokeStyle = '#ffd272';
			ctx.stroke();
		}

		ctx.restore();

		ctx.lineWidth = 1;
		ctx.strokeStyle = '#bad5b5';

		if(circular)
		{
			ctx.beginPath();
			ctx.arc(mid, mid, Math.max(0, mid-1.5), 0, 2*Math.PI);
			ctx.lineWidth = 3;
			ctx.strokeStyle = '#26372f';
			ctx.stroke();

			ctx.lineWidth = 1;
			ctx.strokeStyle = '#bad5b5';
			ctx.stroke();
		}
		else ctx.strokeRect(.5, .5, size-1, size-1);

		// Use the longest labeled interval that fits in a quarter of this chart.
		const feet = [10560, 5280, 1320, 500, 100, 50, 10, 1].find(length => length*FOOT <= span/4) ?? 1;
		const label = feet >= 1320 ? (feet/5280) + ' mi' : feet + ' ft';
		const bar = feet*FOOT*scale;
		// Keep the scale in a spare corner on the full circuit.
		const centeredLabels = circular && !chart.overview;
		ctx.font = 'bold 10px monospace';
		const scaleWidth = Math.max(bar, ctx.measureText(label).width)+10;
		const barCenter = centeredLabels ? mid : size-1-scaleWidth/2;
		const barY = centeredLabels ? size-Math.ceil(size*.10) : size-5;
		ctx.fillStyle = '#10201edc';
		ctx.fillRect(barCenter-scaleWidth/2, barY-14, scaleWidth, 18);

		ctx.fillStyle = '#edf8db';
		ctx.textAlign = 'center';
		ctx.fillText(label, barCenter, barY-3);
		ctx.fillRect(barCenter-bar/2, barY, bar, 1);
		ctx.fillRect(barCenter-bar/2, barY-2, 1, 3);
		ctx.fillRect(barCenter+bar/2-1, barY-2, 1, 3);

		ctx.lineJoin = 'round';

		// Gates stay on their surveyed coordinates at both zooms. Clip them at the chart boundary.
		ctx.save();
		ctx.beginPath();

		if(circular) ctx.arc(mid, mid, mid, 0, 2*Math.PI);
		else ctx.rect(0, 0, size, size);

		ctx.clip();
		const journeyGates = chart.journeyGates ?? [];
		const [vx, vz] = chart.vehiclePosition ?? position;
		const nextJourney = nextJourneyGate(journeyGates, chart.journeyPassed ?? {}, state, [vx, vz]);
		let next = null;

		function gateSymbol(gate, active)
		{
			const [x, y] = offset(gate.x, gate.z);
			const width = Math.min(44, Math.max(14, gate.width*scale));

			if(edgeDistance(x, y) > mid+width/2+5) return;

			drawGate(
				ctx
				, mid+x
				, mid+y
				, -gate.yaw-bearing
				, width
				, gate.role === 'start' || gate.role === 'finish'
				, active
			);
		}

		for(const gate of state?.course?.gates ?? [])
		{
			if(chart.nextCheckpoint && gate.x === chart.nextCheckpoint[0] && gate.z === chart.nextCheckpoint[1])
			next = gate;
			else gateSymbol(gate, false);
		}

		for(const gate of journeyGates)
		{
			if(gate !== nextJourney) gateSymbol(gate, false);
		}

		if(nextJourney) gateSymbol(nextJourney, true);

		if(next) gateSymbol(next, true);

		ctx.restore();

		for(const [x, z] of journey?.viewpoints ?? [])
		{
			const [dx, dy] = offset(x, z);
			const fit = edgeFit(dx, dy), px = dx*fit, py = dy*fit;

			ctx.beginPath();
			ctx.moveTo(mid+px, mid+py-4);
			ctx.lineTo(mid+px+4, mid+py);
			ctx.lineTo(mid+px, mid+py+4);
			ctx.lineTo(mid+px-4, mid+py);
			ctx.closePath();

			paintMarker('#eff8e6');
		}

		for(const objective of chart.markers)
		{
			const [dx,dy] = offset(objective.x, objective.z);
			const fit = edgeFit(dx, dy);
			const x = mid+dx*fit, y = mid+dy*fit;
			ctx.beginPath();

			if(objective.kind === 'pickup') ctx.rect(x-4, y-4, 8, 8);
			else ctx.arc(x, y, objective.kind === 'drop' ? 12 : 4, 0, 2*Math.PI);

			// Leave the depot ring open around a car or box at the same position.
			paintMarker(objective.color, objective.kind === 'drop' ? 2 : 0);
		}

		for(const [id,pos] of Object.entries(data.targets ?? {}))
		{
			const [x,y] = offset(pos[0], pos[2]);
			const edge = edgeFit(x, y);

			ctx.save();
			ctx.translate(mid+x*edge, mid+y*edge);

			ctx.beginPath();

			if(edge < 1)
			{
				ctx.rotate(Math.atan2(y, x));

				ctx.moveTo(4, 0);
				ctx.lineTo(-3, -3.5);
				ctx.lineTo(-1, 0);
				ctx.lineTo(-3, 3.5);
			}
			else
			{
				// On-map contacts use a fixed diamond. Only off-map arrows rotate toward the target.
				ctx.moveTo(0, -4.5);
				ctx.lineTo(4, 0);
				ctx.lineTo(0, 4.5);
				ctx.lineTo(-4, 0);
			}

			ctx.closePath();
			paintMarker(Number(id) === data.range.selected ? '#ff6357' : '#ffdc69');
			ctx.restore();
		}

		function drawVehicle()
		{
			const [vehicleX, vehicleY] = offset(...(chart.vehiclePosition ?? position));
			const vehicleFit = edgeFit(vehicleX, vehicleY);
			ctx.save();
			ctx.translate(mid+vehicleX*vehicleFit, mid+vehicleY*vehicleFit);

			ctx.beginPath();

			if(data.vehicle === 'car') ctx.rect(-5, -5, 10, 10);
			else
			{
				ctx.moveTo(0, -7);
				ctx.lineTo(4.5, 5);
				ctx.lineTo(0, 3);
				ctx.lineTo(-4.5, 5);
			}

			ctx.closePath();
			// A car is marked in its paint. Other vehicles keep the cream marker.
			paintMarker(data.vehicle === 'car' && data.paint ? data.paint : '#fffce4');
			ctx.restore();
		}

		function drawContact([kind, x, z, paint])
		{
			const [dx, dy] = offset(x, z);
			const fit = edgeFit(dx, dy);
			const px = mid+dx*fit, py = mid+dy*fit;
			ctx.beginPath();

			if(kind === 'plane')
			{
				ctx.moveTo(px, py-6);
				ctx.lineTo(px+5, py+4);
				ctx.lineTo(px-5, py+4);
				ctx.closePath();

				paintMarker('#82e6ff');
			}
			else if(kind === 'car')
			{
				ctx.rect(px-3.5, py-3.5, 7, 7);

				paintMarker(paint ?? '#fd9e47');
			}
			else
			{
				ctx.arc(px, py, 2.6, 0, 2*Math.PI);
				paintMarker('#ff9354');
			}
		}

		const traffic = data.traffic ?? [];

		if(chart.driverOrder)
		{
			const rivals = traffic.filter(([kind]) => kind === 'car');

			for(const driver of chart.driverOrder)
			{
				if(driver === 0) drawVehicle();
				else if(rivals[driver-1]) drawContact(rivals[driver-1]);
			}

			for(const contact of traffic) if(contact[0] !== 'car') drawContact(contact);
		}
		else
		{
			drawVehicle();

			for(const contact of traffic) drawContact(contact);
		}

		if(size >= 32)
		{
			const angle = -bearing + (data.westbound ? Math.PI : 0);
			const nx = Math.sin(angle), ny = -Math.cos(angle);
			const radius = mid / edgeDistance(nx, ny);
			drawNorth(ctx, mid+nx*radius, mid+ny*radius, angle, northLabel);
		}
	};

	return () => {
		hide();
		delete module.drawTerrainMap;
		map.remove();
	};
}
