/** Transparent navigation symbols over the GPU-rendered terrain chart. */
const headings = ['N','NE','E','SE','S','SW','W','NW'];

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
		frame.classList.remove('has-flight-map');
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

		if(map.hidden || map.width !== size)
		{
			map.hidden = false;
			map.width = map.height = size;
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

		ctx.clearRect(0, 0, size, size);

		if(circular)
		{
			ctx.save();
			ctx.beginPath();
			ctx.arc(mid, mid, mid, 0, 2*Math.PI);
			ctx.clip();
		}

		const state = session.terrainSandbox?.state;
		const circuit = state?.circuit;
		const route = circuit?.preview ? circuit.activePoints : circuit?.active && circuit.points;

		if(chart.journeyGeneration != null && module.journeyMap?.generation === chart.journeyGeneration)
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
				ctx.stroke(module.journeyMap.path);
			}

			ctx.restore();

			for(const [x, z] of module.journeyMap.viewpoints ?? [])
			{
				const [px, py] = offset(x, z);

				if(edgeDistance(px, py) > mid-5) continue;

				ctx.beginPath();
				ctx.moveTo(mid+px, mid+py-4);
				ctx.lineTo(mid+px+4, mid+py);
				ctx.lineTo(mid+px, mid+py+4);
				ctx.lineTo(mid+px-4, mid+py);
				ctx.closePath();

				paintMarker('#eff8e6');
			}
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
		else if(chart.showRoute && state?.course?.gates?.length > 1)
		{
			// A course made of gates has no surveyed road between them.
			for(const gate of state.course.gates)
			{
				const [x, y] = offset(gate.x, gate.z);

				if(edgeDistance(x, y) > mid-4) continue;

				ctx.beginPath();
				ctx.arc(mid+x, mid+y, 2.5, 0, 2*Math.PI);
				paintMarker('#ffd272');
			}
		}

		for(const [x, z] of chart.mileMarkers ?? [])
		{
			const [dx, dy] = offset(x, z);

			if(edgeDistance(dx, dy) > mid-5) continue;

			ctx.beginPath();
			ctx.arc(mid+dx, mid+dy, 3.5, 0, 2*Math.PI);
			paintMarker('#80edaf');
		}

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
			ctx.restore();
		}
		else ctx.strokeRect(.5, .5, size-1, size-1);

		// Use the longest labeled interval that fits in a quarter of this chart.
		const feet = [10560, 5280, 1320, 500, 100, 50, 10, 1].find(length => length*FOOT <= span/4) ?? 1;
		const label = feet >= 1320 ? (feet/5280) + ' mi' : feet + ' ft';
		const bar = feet*FOOT*scale;
		// On the full circuit put the labels in the unused corners so a turn cannot take the road under them.
		const centeredLabels = circular && !chart.overview;
		ctx.font = 'bold 10px monospace';
		const scaleWidth = Math.max(bar, ctx.measureText(label).width)+10;
		const headingX = centeredLabels ? mid : 11;
		const headingTop = centeredLabels ? Math.round(size*.06) : 1;
		const barCenter = centeredLabels ? mid : size-1-scaleWidth/2;
		const barY = centeredLabels ? size-Math.ceil(size*.10) : size-5;
		ctx.fillStyle = '#10201edc';
		ctx.fillRect(headingX-10, headingTop, 20, 15);
		ctx.fillRect(barCenter-scaleWidth/2, barY-14, scaleWidth, 18);

		ctx.fillStyle = '#edf8db';
		ctx.textAlign = 'center';
		const octant = Math.round(bearing/(Math.PI/4)) + (data.westbound ? 4 : 0);
		ctx.fillText(headings[(octant%8+8)%8], headingX, headingTop+11);
		ctx.fillText(label, barCenter, barY-3);
		ctx.fillRect(barCenter-bar/2, barY, bar, 1);
		ctx.fillRect(barCenter-bar/2, barY-2, 1, 3);
		ctx.fillRect(barCenter+bar/2-1, barY-2, 1, 3);

		ctx.lineJoin = 'round';

		for(const objective of chart.markers)
		{
			const [dx,dy] = offset(objective.x, objective.z);
			const fit = Math.min(1, (mid-11)/Math.max(1, edgeDistance(dx, dy)));
			const x = mid+dx*fit, y = mid+dy*fit;
			ctx.beginPath();

			if(objective.offroad)
			{
				const [ex,ey] = offset(
					objective.x+Math.cos(objective.yaw)*objective.halfWidth
					, objective.z-Math.sin(objective.yaw)*objective.halfWidth
				);

				const size = Math.hypot(ex-dx, ey-dy) || 1, scale = Math.max(5, Math.min(13, size))/size;
				const ax = (ex-dx)*scale, ay = (ey-dy)*scale;
				ctx.moveTo(x-ax, y-ay);
				ctx.lineTo(x+ax, y+ay);
				paintMarker(objective.color, 2);

				for(const side of [-1,1])
				{
					ctx.beginPath();
					ctx.arc(x+side*ax, y+side*ay, 2, 0, 2*Math.PI);
					paintMarker(objective.color);
				}

				continue;
			}

			if(objective.kind === 'pickup') ctx.rect(x-4, y-4, 8, 8);
			else ctx.arc(x, y, objective.kind === 'drop' ? 7 : 4, 0, 2*Math.PI);

			// Leave the depot ring open around a car or box at the same position.
			paintMarker(objective.color, objective.kind === 'drop' ? 2 : 0);
		}

		for(const [id,pos] of Object.entries(data.targets ?? {}))
		{
			const [x,y] = offset(pos[0], pos[2]);
			const edge = (mid-8)/Math.max(1, edgeDistance(x, y));

			ctx.save();
			ctx.translate(mid+x*Math.min(1, edge), mid+y*Math.min(1, edge));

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

		const [vehicleX, vehicleY] = offset(...(chart.vehiclePosition ?? position));
		const vehicleFit = Math.min(1, (mid-10)/Math.max(1, edgeDistance(vehicleX, vehicleY)));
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

		// Paint small airborne contacts last so a seeker over the bumper remains visible inside the car square.
		for(const [kind, x, z, paint] of data.traffic ?? [])
		{
			const [dx, dy] = offset(x, z);
			const fit = Math.min(1, (mid-10)/Math.max(1, edgeDistance(dx, dy)));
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
	};

	return () => {
		hide();
		delete module.drawTerrainMap;
		map.remove();
	};
}
