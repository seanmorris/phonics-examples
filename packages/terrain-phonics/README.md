# Terrain Phonics

Editable landscapes, directional water waves, and a scattering atmosphere for Phonics applications.
The package is optional and does not depend on a map editor or change the engine's 2D collision API.
The companion **Landscape Sandbox** demonstrates the public interfaces with a flight camera, terrain tools,
roads, and a test watercraft.

## Start with a surface

```php
require 'terrain-phonics/autoload.php';

$ground = new TerrainPhonics\Landscape([
    'seed' => 'first-light',
    'preset' => 'coast',
    'worldSize' => 32768,
    'spacing' => 1,
]);
$contact = $ground->sample(120, -80);
// height, dx, dz, upward normal, material, and committed revision
```

Coordinates are meters, Y is up, and the square world's X/Z bounds are centered on zero.
Queries outside the bounded world are rejected. `height()` and `sample()` use the same authoritative
Catmull–Rom reconstruction. A renderer can change its mesh resolution without changing these queries.

### Join full-size landscapes

A journey places a departure map west of one or two destinations. Each map is 16,384, 32,768, or 65,536 meters across. A separate 4,096-meter strip blends heights and surface colors between their edges. Each map retains its local noise coordinates, and its elevations are offset to align its own sea level with the departure map's water level.

In the strip, surface colors fade from one map to the next, but only the leading map at a pixel runs its whole surface shader. The others add a plain color and finish from the height and slope bands of their layers, without noise fields, patterns or relief. A pixel in the strip then costs about what the more expensive of its maps costs alone. Within 3% of an even split the runner-up's detail fades in, so that no line shows where the lead changes hands. Measured with GPU timer queries on an AMD Radeon RX 580 at 2560×1264, a prairie-to-rice strip seen from 260 m up took 21.4 ms a frame while every map ran its whole shader and 14.8 ms now, against 11.1 ms over the prairie and 14.7 ms over the rice.

```php
$journey = new TerrainPhonics\Landscape([
    'preset' => 'rolling-prairie',
    'join' => [
        'version' => 2,
        'span' => 32768,
        'destinations' => [['preset' => 'mountain'], ['preset' => 'coast']],
    ],
]);
```

Version 2 blends ridge roundness, valley floor width, and cliff width before evaluating each region’s contours. The facing edges extend smoothly into the strip, preserving their slopes at the seam. World-space noise breaks up the transition between surface materials. Recipes saved without a junction version keep their original heights and material blend.

With two destinations, the first sits northeast and the second southeast, with a second transition strip between them. The recipe and ordinary road edits travel together in the landscape save. The sandbox road editor can generate a highway across this layout.

The generator combines finite smooth Perlin bands with a separate larger-scale slope guide.
Steeper guide slopes attenuate fine-detail **amplitude**, especially at the finer octaves.
The guide never feeds back from an already attenuated surface. Rounded mountain ridges avoid absolute-value cusps.
Surface normals differentiate the final reconstructed height, including all terrain edits.
Optional domain warps and quintic terraces retain continuous derivatives; the guide includes their full derivative chain.
`warpAmplitude` bends the larger landforms, while `terraceSpacing` and `terraceStrength` add smooth terrace-like steps.
`noiseOffsetX` and `noiseOffsetZ` select the point in the seeded landscape that appears at the world origin. Both default to zero and use signed meters. Heights, slopes and procedural surface patterns at `(x, z)` sample `(x + noiseOffsetX, z + noiseOffsetZ)`. With `flipNorthSouth: true`, the same world position samples `(x + noiseOffsetX, -z + noiseOffsetZ)`. Each landscape in a junction can set its own orientation. The playable square and authored edits keep their world coordinates.
In new canyon recipes, exposed rock and physical ledges share a sequence of dipping beds. Terrace spacing scales the thickness of the sequence in meters. Resistant beds form cliffs above shelves, and softer beds form debris slopes. Version-one recipes retain their original canyon geometry for replay.
Smooth joins preserve derivatives; a heightfield still cannot represent an exactly vertical face or an overhang.

Only requested lattice nodes are generated. Packed tiles have a bounded LRU cache; `pin()` reserves a small
region for a physical body independently of camera travel. `unpin()` and `close()` release ownership.

`localBounds($x, $z, $cells)` bounds the surface over the square block of lattice cells around a point without
generating a node. The interval includes terrain edits and cubic interpolation, and it stays valid until the next
committed revision. A body that only has to stay above the ground can compare its height with the block's `maxY`
and take an exact `height()` sample only when that test fails. The sandbox's jet does this with blocks from 2 to
256 cells, so it generates no nodes while it cruises.

`heightEditIndex()` returns a shared index for the current revision. Use `isEmpty()` to check whether any active
edit can change elevation, or `intersect([$minX, $minZ, $maxX, $maxZ])` to check one area. The bounds include
the interpolation border. Each road uses its enclosing rectangle, and material paint contributes no footprint.

## Edit and preserve a landscape

```php
$ground->queue(['type' => 'raise', 'x' => 120, 'z' => -80, 'radius' => 24, 'amount' => 8]);
$ground->commit();
$ground->queue([
    'type' => 'road',
    'points' => [[100, 20, -100], [150, 24, -60], [210, 26, -20]],
    'width' => 8, 'shoulder' => 5, 'crown' => .2,
]);
$ground->commit();
$saved = $ground->save();
$restored = TerrainPhonics\Landscape::load($saved);
```

Road edits accept an optional `endBlend` distance in meters. Set it on overlapping spline sections to fade their grade and paint into each other. It defaults to zero.

A transaction contains all operations queued before one `commit()`. Supported operations are raise, lower,
flatten, smooth, crater, material, and road. Undo/redo works on transactions. Saved data includes the generator
version and edit history; derived sample caches and road acceleration indexes are rebuilt on load.
Finite operation and road-kernel limits keep malformed files from allocating unbounded work.
For distant pointer picking, use `rayQuery()` and advance it with a time budget and a maximum number of traversal steps.
The picker skips blocks whose full height range misses the ray, including the effects of edits and cubic
interpolation. It solves the remaining cells in front-to-back order. Both picking APIs return the same first hit.

A visible application should prepare a candidate with `$ground->fork()`, edit that candidate,
and call `Scene::prepareLandscape()`. Continue simulating and drawing the old surface while preparation runs.
At a fixed-update boundary, `takePreparedLandscape()` publishes the prepared mesh revision and returns the
surface to install in physics. New operations must wait until the pending transaction completes.

Roads grade terrain using smoothly blended sampled spline kernels, including their shoulders and ends.
A road stores ordered control points as `[x,y,z]` in meters. The default tangents follow a Catmull-Rom curve. To shape a bend or a crest, supply a `handles` list alongside `points`. Each entry can set `in` and `out` to cubic Bézier control offsets `[dx,dy,dz]`. Omit either side to calculate it automatically.

`roadRecords()` lists the active roads by their position in the edit sequence. Queue a revised record with `replaceAt` set to that position to move the original road and preserve any later paint or grading. Version 2 saves retain these edits and handles through undo and redo. Roads with automatic handles and ordinary append-only history still save as version 1.

Queue `['type'=>'delete-road', 'id'=>$id]` to remove an applied road. Other roads keep their IDs and later brushes keep their order. A history containing a deletion saves as version 3 and supports undo and redo after loading. For a temporary rendering comparison, `previewWithoutRoads([$id])` returns a landscape showing the remaining edits.

For interactive grading, advance `queueSteps($road)` within the frame budget. It yields while sampling and indexing a long spline and queues the entire road once it finishes. Call `commit()` to publish the edit. Roads normally sample their spline every 4 meters or less. For long highways, set `stationSpacing` to a value from 1 to 8 meters. The interval also stays within one quarter of the pavement width. One landscape supports 65,536 active road samples across all its roads.

At a junction, operations apply in authoring order. Roads should agree on their crossing elevation. Both terrain renderers draw a 40 cm ochre centerline along graded pavement, with alternating 10-foot dashes and 10-foot gaps measured along the curve. A solid white stripe 24 cm wide runs along each side, centered 35 cm inside the authored road edge. Same-width sections that meet end-to-start at a unique shared control point carry the stripes and dash spacing through the join. Where three or more asphalt ends share a control point, the map and terrain show the union of the arms’ paved widths. White lines follow its outside edges and the edges of the median as it opens. A yellow dash straddles the junction, and the centerline continues along each branch through splits and merges. A closed circuit fits a whole number of dash-and-gap pairs around the lap. The markings narrow to fit very small roads and glow faintly in their own colors after sunset. The authored width sets the pavement edge. The grading shoulder blends the earthwork into the terrain. A road-color brush paints solid pavement. On both graded and brushed roads, pavement and its markings fade from 60° to 75° above horizontal, exposing the terrain layers on steep cut faces.
Bridges remain separate meshes. There is one ground height at each X/Z position, so this representation
cannot describe caves or overhangs.

## Draw and simulate

`Camera` supplies flight motion, a perspective matrix, and picking rays. `Scene` draws the ground and water
using nested grids. Each grid has an elevation texture that the GPU fills from the seed and recipe. As the
camera travels, only the newly exposed strips need to be evaluated. The grid edges share vertices across
levels. Coarse levels draw first after a jump or context restore, and finer levels follow. Steep terrain gets
wider midrange grids to hold detail on visible cliffs. Transition weights follow the continuous camera
position. The fine and coarse grids share interpolated heights and normals where their coverage meets.

Call `update()` before `render()`. For a ground vehicle, pass a world-space `[x, z]` look-ahead point as the third argument to `update()`. This widens the finest grid by about a third and shifts its center toward the point by up to one sixth of the new width. Beside a graded road, the four nearest driving grids with spacing up to eight meters retain steep banks and cut lips farther into the approach. Each transition spreads over the available distance to the next grid. The expanded rectangles follow the bounds of nearby roads, and only newly exposed rows or columns need new height samples. Level ground follows the usual distance transition.

The caller owns frame presentation. Call `restore()` after context loss and
`close()` when unloading. `stats()` reports resident levels, pending work, texture bytes, and edit uploads.
Pass `useClipmap: false` to `Scene` for the PHP patch renderer, which uses the selection interval and work
budget settings. Its GPU resources and update path are independent of the clipmap.

Collision and picking use `Landscape::height()` and its related samplers. The clipmap uploads a spatially
indexed texture of road splines when the roads change. It retains each road's packed grade and paint overlay, composites them in edit order, and uploads changed texture rows when the atlas dimensions stay the same. As the camera moves, the elevation shader reads the
nearby spline samples to grade the surface and paint the road and shoulders. Where a brush overlaps a road,
PHP supplies the final samples in edit order. The world overview also uses PHP reconstruction in edited
areas when its pixels fall between terrain lattice nodes. `Scene::drawChart()` draws
a heading-up chart at two zoom levels from the same elevation and surface layers. It keeps the vehicle centered
and limits the wider view near the map boundary. Pass `circular: true` to draw a disc within the chart viewport.
For a route planner, `Scene::drawRecipeChart()` draws a north-up map of an unedited landscape with the same
height and material shaders. It allocates the overview on demand. The playing scene keeps its camera and terrain rings.

Applications that reserve uniform-buffer binding zero for terrain scenes can pass
`retainJourneyBinding: true` to `Scene`. The ground and chart then share the bound journey palette across
frames. Drawing a different terrain scene switches to its palette.

Joined clipmaps keep the broad color variation, grass patches and junction noise in a 1 MiB world-space
texture near the camera. Moving the window fills the newly exposed strips. The shader evaluates the same
fields outside the window. Sculpting, painting and grading roads reuse those noise values and draw from the
current heights, normals and paint. Ridge relief depends on the camera footprint and is evaluated each frame.

On Economical and Balanced, road landscapes keep finer grids around the pavement and shoulders ahead
of the camera. This works in free flight and while driving. The Balanced cliff profile already has
wide midrange grids for its road cuts.

At viewports of 1280 × 720 pixels or equivalent area and above, Economical and Balanced evaluate distant
materials at half the width and height on journeys and on standalone landscapes with rib relief, including
Mountain Ridges. Detailed uses three quarters of each dimension for distant standalone rib relief.
Close terrain uses full-resolution materials, with a short transition whose distance follows viewport
height and field of view. The renderer matches color, relief and reflectivity to the current frame’s depth
and slope. Road markings, paint, shadows and silhouettes use native resolution at every distance.

Recipe presets fill in a common set of shape coefficients. These coefficients can combine broad directional
rise, rounded ridges, canyon walls, rolling relief and terracing. The `limestone` preset uses a 3,050 m
base wavelength and a wide wall transition to give isolated peaks broad foothills. Partial terraces at
175 m elevation intervals form sloping benches below the summits. `basalt-fjords` cuts flooded valleys
between rolling headlands. Terracing starts at zero on this preset. `amber-dunes` uses narrow ridges and rolling relief to give the
two faces of a dune different slopes. `arctic-meltwater` raises broad shelves above flooded channels.
`tidal-lagoon` brings low, curving ridges just above sea level to form chains of sand cays. `red-mesas` turns the canyon
wall inside out. A floor width of 0.35 leaves most of the plain low, and a narrow, bedded wall lifts about 9% of the ground
into flat-topped buttes 340 m high. `heather-moor` rolls rounded ridges over a broad swell, from about 50 m below its water
level to 210 m above it, so peat lochans fill the lowest 9% or so. Existing recipes expand to the values of
their versioned preset. `salt-pans` holds a nearly level playa between alluvial slopes. `cinder-highlands` combines a wider wall transition with rolling relief to form volcanic cones and saddles. `surround` can be `none`, `sea`, `plateau`, `mountains` or `natural`. A natural surround continues the current landform across the playable boundary. It extends the scenery without
changing the landscape's playable extent.

### Add weather

Assign a `TerrainPhonics\Weather` to `$scene->weather` and pass simulation seconds to its controls and to `Scene::render()`.

```php
$weather = $scene->weather = new TerrainPhonics\Weather;
$weather->edit(TerrainPhonics\Weather::PRESETS['rain'], $time);
$weather->edit(['altitude' => 6000, 'wind' => 20, 'heading' => 90], $time);
```

Cloud altitude is in feet above the water datum. Wind is in mph toward a compass heading. Coverage, shadow strength, and precipitation intensity are percentages. The cloud sheet, projected shadows, and water reflections sample the same moving, mipmapped noise texture. Rain uses up to 98,304 GPU instances within 24 meters of the camera, and snow up to 36,864 within 32 meters. Rain falls at 9 meters a second (20 mph) and snow at 1.5. A raindrop is drawn as the streak it covers in a thirtieth of a second, about a pixel wide, slanted by the wind and by the camera's own speed, and brighter the nearer it is. From a fast car the streaks therefore fan out from a point ahead and a little above the road, as real rain does. A snowflake stays within a narrow range of sizes on screen: nearer flakes are brighter and glow, and farther ones are faint. Ground cover affects shading, and snow hides a share of the standing grass blade by blade. Wet ground is darker, and wet pavement shows a low sun as a narrow streak running along the road toward it. Past the 120 meters to which blades are drawn, grass is marked out to 1,200 meters with single-pixel dots that stay where they are and grow paler with distance: dark tips on snow, and a speckle of light and dark on bare ground. `roadSnow` is the most snow cover, as a percentage, that pavement may show; the default 100 lets roads fill in with the ground.

Broken cloud dims the sun's beam where it shades the ground, by the `shadow` control. As `coverage` rises from 55 to 95 the deck comes to stop the whole beam, so under a closed deck the land has no sunlit and shaded sides and casts no sun shadows. The `cloudLight` control, from 0 to 100, is the share of the stopped sunlight that comes down again as even light from the whole sky.

At its default a closed deck is a mild overcast. The `stormDark` control, from 0 to 100, makes the deck heavy, and everything under it darkens together: the cloud's underside, the even light and what is left of the open sky's fill on the land, the haze over distant ground, the strip of open sky at the horizon, and the rain. At 100 the land is close to night. The `storm` preset sets it to 65 and the other presets to 0.

`cover($snow, $time)` sets the snow lying on the ground outright, from 0 to 1, and `soak($wet, $time)` sets its wetness. The weather goes on from there. Set the `hold` control to 1 to keep the ground's wetness and snow as they are whatever the weather, and to 0 to let them change again.

The `lightning` control, from 0 to 100, sets how often the cloud strikes, and the `storm` preset turns it on with heavy rain. Strikes are a function of the clock and the place, so a replay shows the same storm. Each bolt leaves opaque cloud, lands on the highest ground within about 800 meters and lights the cloud around its top. While it is lit, the land and the rest of the cloud darken against it. `strike($x, $z, $time)` calls a single bolt down over a place. Eight more controls shape a strike: `boltSeconds` (how long it lasts, 0.3 to 2), `flashDark` (how far the land and unlit cloud darken, 0 to 100), `flashGlow` (the glow in the cloud, 0 to 200), `boltWidth`, `boltZigzag` and `boltForks` (percentages of the designed bolt), `boltReach` (how far it may move toward high ground, 0 to 1,500 meters) and `boltColor` (a six-digit hex color).

`flashLight`, from 0 to 100, hands that share of the darkening to the strike's own light. The land's exposure drops in place of the even darkening, ground that faces the bolt is lit by it, and ground with a hill between it and the bolt is not. The nearest lit strike is the one that lights the land. Its shadows come from one 256 by 256 map of the 8 kilometers around it, drawn before the first flash. The map reads the scene's fine grid of heights near the eye, so cliffs cast shadows, and the coarse heights beyond it. A strike's landing point is looked up as much as a second before it begins. The sky keeps its exposure, and the sandbox's own models are not lit by the flash. `Lightning::lit($weather, $time, $x, $z)` lists the strikes lit around a viewer, for a game that adds thunder or effects of its own.

The `fireworks` control, from 0 to 120, is the number of shells a show launches each minute from the site at `fireworkX` and `fireworkZ`. `fireworkHeight` is how far above the site the shells open, from 80 to 500 meters, and `fireworkSize` scales every burst, from 50 to 300 percent. `launch($time)` fires one shell whatever the rate. Like strikes, shells are a function of the clock: `Fireworks::flying()` lists the shells in the air at a time and `Fireworks::shell()` derives a shell's climb, height, kind and colors from its seed, so a replay shows the same show. For a finite display, `Weather::startFinale($time, $x, $y, $z, $rise)` launches eight shells over 5.6 seconds at a world-space site and preserves their timing in replays. For a camera-directed celebration, pass `directed: true` and call `advanceFinale($time, $site)` on simulation steps. It schedules 120 shells in irregular volleys over 24 seconds. Their seeds set both the firing intervals and the angle of each climb. The callback receives the launch index and seed and returns world X, ground height, world Z and burst rise, or null to skip that launch. Snapshots retain the sites of airborne shells so they stay put when the camera moves or a demo resumes. A shell climbs for about two seconds and opens as one of six kinds. No star is simulated or uploaded. The vertex shader places each of a shell's 269 pieces from the seed and the shell's age, and the pass adds them to the picture behind the land's depth. The brightest open burst lights the land in its own color through the light a strike uses, with the same prepared shadow map, when no strike is lit. A burst on the far side of the cloud deck from the eye is dimmed by the cloud's cover. `Scene::bolt()` reports that light's position and strength, so an application's own models can flash with a strike or a burst.

For a save, store `snapshot($time)` and call `restore($snapshot, $newTime)` when loading. For rewindable playback, record `snapshot()` on edits and restore that anchor against the original simulation clock. Call `translate($dx, $dz, $time)` when changing a journey’s local coordinate origin.

Other things in the sky and on the ground come and go with the same controls. Each is a percentage that is 100 for its usual look and 0 to leave it out, unless said otherwise.

- `iceCloud`, from 0 to 100, lays a thin veil of ice cloud over the sky by day. With it comes a ring 22 degrees from the sun (`sunHalo`) and a bright patch on each side of the sun at the sun's own height (`sunDogs`), which stand farther out the higher the sun is and are gone once it is 61 degrees up.
- `milkyWay` is the galaxy's band across a dark sky. Twilight, the moon and haze near the horizon wash it out as they do the faint stars.
- `sunRays` draws straight rays that fan out from the sun where it shines through gaps in broken cloud, and `rayShadow` darkens the lanes between them. `raySpread`, from 20 to 250, is how far across the sky they reach. At 100 they have thinned to a fiftieth about 66 degrees from the sun, and at 250 about 78. The rays are worked out round the sun's direction in the sky, from all the cloud near it whether or not it is in view, so they stay where they are when the camera turns.
- `rainbow` and `rainbowSecond` draw the two bows opposite the sun while rain falls, the sun is lower than about 42 degrees and sunlight reaches the rain between the clouds. A bow shows in full against the sky and far land and fades toward land close behind it: half strength at about 920 meters (3,000 feet), and none nearer than 150 meters (500 feet). One pass reads how far off the scene is from a copy of the picture's depth. It draws only the two bands of the view the bows' light falls in, and copies only the part of the depth those bands cover. Where a browser will not allow that copy, the bow is laid down in two or three sheets at growing distances instead.
- `fogBanks`, from 0 to 100, makes the atmosphere's haze layers thicker in some places and thinner in others, in patches about 600 meters (2,000 feet) across that drift at half the wind. It applies only while some layer stops at least 0.3 of the light a kilometer, and not at economical detail.
- `blowSnow` and `blowSand`, from 0 to 100, drive streamers low across the ground and the road: snow wherever snow lies, sand wherever the ground is bare and dry, in the color `sandColor`. Snow starts to drift with the first of it to lie, faintly, and comes to full strength once half the ground is covered, so wisps crossing a road that is still bare are the first sign of the snow to come. Blown snow is drawn stronger than sand, because white drifts hardly show on a road already pale with snow. Nothing blows below a `wind` of 8 miles an hour and all of it by 25. `blowTurbulence` is how much the streamers bend and whip, `blowEddy` the width of the wind's eddies in meters, and `blowHeight` the height the streamers reach in meters, which sets how soon they pile up into a veil toward the distance. They are a layer with height, drawn as the ground is shaded: each sight line is followed through the layer in three steps, so the streamers shift against the ground as the eye moves and lie over all open ground, a little thinner off the road. Gusts cross the land in patches a few kilometers long. The streamers are soft drifts in an even veil, never thin lines: each is read from a blurred copy of its pattern, none is drawn thinner than 8 pixels, and the veil averages the same with streamers as without, so no step in brightness shows where they fade into the distance. A thin layer seen at a shallow angle would hide the road ahead entirely, so the veil rises with distance along one smooth curve toward a share it never reaches, set by how much is blowing: a fifth of the light at an eighth of full strength and under two thirds at full. Some of the road's own tone always shows, and no edge hangs at any one distance. The layer is lit as loose grains are, by the whole sky and by the sun from any side. It is part of the ground's own picture, so it passes under a car's wheels, not in front of them, and it is left out at economical detail. Its ragged noise picture is `textures/blowing-noise.r8`, which `scripts/make-terrain-blowing-noise.php` makes; it shares a texture with the cloud's noise.

Some controls are kept with the weather but drawn or sounded by the caller, which knows where its own cars and listeners are. `Scene::strikes()` lists the lightning strikes lit in the last frame drawn, nearest first: a name that stays the same while the strike is lit, the point it lands on and the point it leaves the cloud at. A caller can sound each one's thunder from that list. The `thunder`, `thunderStrike`, `thunderCarry`, `thunderMuffle`, `thunderBass` and `thunderRoll` controls are there for it to shape the sound by distance. In the same way `mist`, `mistRise`, `mistSeconds` and `mistNear` are for the spray a caller's cars lift from a wet road, and `lampHalos` for the glow fog spreads round their lamps.

At night a haze layer is taken to glow with as much of the night sky's light as it hides. Land lost in a dense layer and the sky behind it fade to the same dim glow.

### Surface materials

`SurfaceLayers::landscape($recipe, $appearance)` returns the editable material recipe used by the ground and the minimap. Assign a replacement to `Scene::$layers`. The stack holds up to sixteen ordered layers with stable IDs. Heights, slope, water level, dipping beds, noise and an earlier layer’s mask can restrict coverage. A parent can be given by ID or by its earlier index.

A layer's `channel` selects `color`, `relief` or `both`. For example, add this layer above an existing layer with ID `sand` to give that sand small directional ripples under changing light.

```php
$rows = $surface->layers;
$rows[] = ['id'=>'ripples', 'name'=>'Sand ripples', 'parent'=>'sand',
    'channel'=>'relief', 'relief'=>'pattern', 'pattern'=>'ripples',
    'patternScale'=>1.4, 'strength'=>0.25];
$scene->layers = new SurfaceLayers($rows, $surface->fields, $surface->bounce);
```

Patterns use world-space meters and fade with the pixel footprint. Stipple has five scales of grain. At the 1.6 m scale used on Mountain Ridges, these range from about 53 cm to 7 mm. A layer can use one pattern for tint and bump, sample a shared coverage field such as scree, or add facets, crown, block and rib relief. `flatten` controls how much previous relief is removed under its coverage. Lighting normals affect presentation only. The chart samples the same stack for color. Paint inks apply last on both views. Fully painted road uses its road ink and geometric normal, with shoulders blending by coverage. `Scene::$paint` can supply a separate ink palette.

The `jointed` pattern blends weathered stone into freshly exposed rock across patches of a face. Its scale sets horizontal joint spacing in meters. Vertical stretch multiplies that spacing along the dip. Mountain Ridges uses 13 m by 23 m to match its granite fractures. Smaller mineral inclusions and grains become visible as you approach.

The `contacts` pattern marks thin boundaries between rock units. Each boundary dips, varies in thickness and gradually disappears along the face. `patternScale` sets the horizontal scale of exposed patches. Multiplying it by `patternStretch` gives the mean vertical spacing. Basalt Fjords uses 84 m and 0.30 for flows averaging about 25 m apart. These controls affect the material independently of geometric terraces.

`Water` evaluates analytic directional waves and bounded wake packets. Its shader include uses the same
parameters and derivatives as PHP. `Watercraft` samples several buoyancy points and adds damping, drag,
steering, planing, and shoreline contacts. It is an arcade test craft, not a full rigid-body engine.

`Water::windSea($wind, $height, $seed)` builds eight waves for a sea raised by one steady wind: lengths
from about 48 m down to 5 m, each within 40° of the wind, with random phases and a root-mean-square
height of `$height` meters (0.38 m, about 1.2 ft, by default). The same seed always gives the same sea.
The third constructor argument, `$chop`, adds sixteen shorter waves from 5 m down to 0.3 m (about 1 ft)
that only change the shading: they tilt the surface's normal and leave its height alone, so hulls and
floating props ride the longer waves. Gusts make the chop rougher in broad drifting patches. Each chop
wave fades out once it is too fine for its pixel. `setWaveScale()` scales the chop with the swell.
The optional `gravity` constructor argument defaults to 9.81 m/s². Increasing it shortens free fall
and adjusts buoyancy to keep the resting hull at the same waterline.

Above 2 m/s, a hull in contact with the water emits a wake about every 0.2 seconds.
Foam follows the stern and spreads as the trail ages. The sandbox’s **Shore and wake foam**
control sets the amount visible.

`Atmosphere` models Rayleigh and Mie single scattering. The default sun disc has an angular radius of 0.00935 radians (0.536°). Changing its radius spreads the same total sunlight over a different solid angle.

Pass a list to `Atmosphere::setLayers()` to add up to six colored aerosol layers. For example, `[['name'=>'Sea mist', 'bottom'=>0, 'top'=>350, 'density'=>0.2, 'color'=>'#b5ccd4']]` adds a low coastal mist. Base and top are signed elevations in meters relative to sea level. Density is mean optical depth per kilometer through the column. It peaks halfway up and fades continuously to zero at both boundaries. Color is the sRGB tint of scattered sunlight. A perpendicular path through a one-kilometer layer at density 0.2 transmits about 82% of its direct light. Overlapping layers contribute together, and sight lines cross them in altitude order. Set `enabled` to false to hide a layer and keep its settings.

The sky, reflected sky and distant terrain use cached scattering. Editing a color rebuilds the scattering caches. The sunlight transmittance texture holds clear air only; the shaders add each active layer's extinction exactly, because the texture's altitude rows are too far apart for sub-kilometer layers. Changing a layer's bounds or density still rebuilds the texture, whose alpha keeps the layers' transmission. Camera rotation and repeated draws at a fixed altitude reuse the caches.

The aerial cache also samples direct sunlight at one-meter elevation intervals around the camera.
Terrain looks up sunlight using its current elevation. Near the horizon, outside that altitude range
and wherever transmission changes rapidly, the shader evaluates sunlight directly.

`Atmosphere::setSkyColor($hex)` recolors the sky through its molecular scattering law. The color is how the zenith should display with the sun 35° up at an exposure of 1; the default `#4b698a` keeps Earth's coefficients. Each channel's radiance is compared with the default sky's, and a density and a wavelength exponent are fitted to the ratios (Earth's air has exponent 4). The exponent stays between 3 and 5: freer channels turn sunsets yellow-green. A deeper blue raises the exponent and thins the air, so distant land stays clearer, and `#41659a` displays as `#436590`. A paler blue lowers the exponent or thickens the air, which also deepens sunsets. Colors outside the fitted family land on the nearest sky in it. The change rebuilds the sunlight texture and the sky caches.

Sunlight paths also cross an ozone layer (peak absorption (0.650, 1.881, 0.085) × 10⁻⁶ per meter at 25 km, falling to zero at 10 and 40 km). It takes green out of a low sun, so sunsets turn orange instead of yellow-green. It lies far above any view of the terrain, so it enters only through the sunlight texture and costs nothing per pixel. Pass `'ozone' => [0, 0, 0]` to remove it.

`Atmosphere::setHazeColor($hex)` tints the light the general aerosol haze scatters. Only the hue counts: the brightest channel scatters fully, so white and every gray leave the haze neutral, and `setHaze()` alone sets its strength. The haze's extinction stays gray, so sunlight and its texture are unchanged. Because aerosols scatter mostly forward, the tint shows most in the glow around the sun and along the horizon.

Terrain's diffuse sky light comes from the model's own sky. `Atmosphere::skyIrradiance($sine)` integrates single-scattered sky radiance over the hemisphere above level ground, for a sun at that sine of elevation, and divides by π so it multiplies albedo like the shaders' sunlight. Each whole degree is integrated once per atmosphere (12 sky rays, about 3 ms natively) and interpolated between. `uniforms()` returns it as `skyAmbient`, scaled by `Atmosphere::setSkyLight($strength)`; the default 1 is the model's own value. It changes with haze, sky color, haze color and the layers, and it dims and warms as the sun sets.

Use `Atmosphere::setNightGlow($strength)` to set the blue night fill. The default is 0.5. Custom materials can read the linear RGB `nightAmbient` from `Atmosphere::uniforms()`. By default the glow and stars fade in between sunset and a solar elevation of −10°. The stars keep fixed directions as the camera moves.

Assign a `TerrainPhonics\Starfield` to `$atmosphere->stars` to tune the sky. For example, `new Starfield(brightness: 150, twinkle: 30, perMinute: 6)` brightens the stars, adds a little twinkle and sends six meteors per minute across the whole sky after sunset. Brightness runs from 0 to 200%, with higher settings bringing stars out earlier at dusk. Meteors run up to 300 per minute: up to 60, one crosses at a time, and beyond that several fly at once. Twinkle runs from 0 to 300%. Up to 100% each star brightens and dims alike; beyond that it flares higher at the top of its swing and dims no further at the bottom. Stars and the Milky Way turn together with the sun. With a fixed sun the default field is steady and has no meteors. Both effects sample simulation time, so pausing or seeking a demo preserves the view.

Call `Atmosphere::setAurora($strength)` to show northern lights, as a percentage from 0 (none, the default) to 200, where 100 is a typical display. `auroraVisibility()` fades the display in along the night fill's dusk curve. `setAuroraLook($skyDim, $warmth)` takes two percentages from 0 to 100: how much of the sky's own light the brightest curtains hide, and how far their green leans toward yellow-green. Both default to 0.

The display is three curtains of light, 70 to 330 km up, whose nearest points rest 100, 180 and 500 km from the eye. The lower edge of each curtain is a string of 512 points simulated on the GPU, so its folds take tens of seconds to roll along it. The curtains morph between crossing the sky and snaking north over the horizon, and every five minutes the nearest one drifts overhead to about 40 km south of the eye. Their rays lean about 11° toward the south, as the magnetic field does at auroral latitudes. A display goes through a cycle of about 12 minutes: quiet, a build over a few minutes, a surge within about 30 seconds, then a recovery that breaks into pulsing patches. The display is a function of the scene time passed to `Scene::render()`, so a saved moment shows the same curtains again. A jump back in time, or more than 10 seconds forward, rebuilds the strings from a 150-second warm-up, which takes about 140 ms in browser PHP.

The scene draws the curtains into blurred light layers at half the viewport's resolution before its own drawing, and adds them over the sky after the stars. Land, water and cloud drawn in front hide them. Curtains nearer than about 600 km are blurred about 11 pixels and farther ones 3. Where a curtain turns edge-on, its light takes the next wider blur, 48 pixels for a near curtain, so its outline fades instead of cutting off. Water reflects the curtains from a blurred 1024 by 256 panorama of the sky, drawn only while water is on screen. At 2560 by 1264 on a Radeon RX 580, the aurora adds about 0.8 ms of GPU time and 0.2 ms of CPU time a frame. With `Scene::$quality` below 1, the economical setting, it draws its light at a quarter of the viewport's resolution, skips the far blur and the edge-on layer, and halves its column strip; it then adds about 0.42 ms of GPU time, against 0.70 ms at balanced detail in the same view. It needs float color targets, and turns itself off on a GPU that cannot render to them.

`Atmosphere::setMoonPhase($days)` sets the moon's phase in days since new moon, from 0 to 29.53; the default 14.77 is full. The moon is placed from the sun. It travels a great circle through the sun, square to the direction of a pole 55° up in the north, 12.2° behind the sun for each day of phase and 5° toward the pole, so a full moon is opposite the sun and a new moon passes beside it. `moon()` returns its direction, the disc's up and right axes across the line of sight, and the lit share of the disc. The scene draws it the size of the sun's disc, shaded from the sun's direction over a photograph of the full moon, with faint earthlight on the dark side of a crescent. Its light is added over the sky, so by day it is a pale disc. It hides the stars behind it, and land, water and cloud hide it. `moonlight()` scales the night fill: a full moon 9° or more up keeps all of it, and a new moon, or one below the horizon, leaves 35%. Cloud cover takes away up to three quarters of the moon's share.

`setMoonLook($glow, $halo)` takes two percentages from 0 to 200. The glow is haze lit around the moon: a core about 1.5° wide and a faint skirt reaching about 25°, stronger as `setHaze()` rises; the default is 100. The halo stands for thin, icy high cloud: a milky veil of scattered moonlight that fades out by about 50°, and on it the 22° ring. Its shape comes from photographs: the ring rises over about 2° to 22°, fades over about 2° more, stands about a tenth brighter than the veil just inside it, and is close to white, a little warmer on its inner edge. The default 0 leaves it off, and 100 is a clear halo. A bright moon high up washes out the faint stars, and a halo's veil hides most of them.

Water reflects the moon and the light around it. Ripples break the reflected disc into a glitter path, and still water mirrors it. A moon above the horizon lights the cloud deck at night: the underside turns a silvery gray, and thin cloud near the moon glows with the light it lets through.

At night the sky, ground, water and cloud add an 8 by 8 ordered dither of up to half a display level, so dark gradients do not break into visible steps. It fades in as the sun sinks to 1° below the horizon.
The world shadow map stores the elevation below which a ridge blocks the sun and the sunlit fraction of the
terrain overview. Nearby ledges compare their own elevation against the ridge. As the mesh loses detail,
lighting blends into the overview’s visibility, filtered over the area each pixel covers. The map refreshes
when terrain changes or the sun moves by a tenth of a degree. Around the camera the clipmap also tests sunlight
at shared vertices on a world-aligned terrain grid. Where the vertices disagree it refines the crossing edges.
Where they agree it checks the center for a shadow or a sunbeam. Nearby pixels resolve the edge. Small projected triangles
use their sunlit area. The close shadow fades with distance from the eye so crossing a cache boundary leaves
the blend continuous. Both local passes stay cached across ordinary frames and refresh when the camera crosses
a grid block, the terrain changes, or the sun moves by a tenth of a degree. Water reflects the cached sky with
a lower-environment approximation; it does not reflect individual terrain objects. Distant wave normals and
foam are filtered for their pixel footprint without changing the physical waves.

`Scene::setSpotLights($lights)` sets up to two spot lights, such as a vehicle's headlights, that light the ground
and the water from the next `render()`. Call it on each frame the lamps move; an empty list clears them. Each light
is an array with exactly these keys:

| Key | Unit | Meaning |
| --- | --- | --- |
| `position` | meters | World position of the lamp, `[x, y, z]`. |
| `direction` | | Axis of the beam, `[x, y, z]`, of any nonzero length. |
| `color` | | Linear RGB, each channel nonnegative, scaling the intensity per channel. White is `[1, 1, 1]`. |
| `intensity` | candela | Luminous intensity along the axis. |
| `range` | meters | Distance at which the light has faded out; at least 0.01. |
| `inner`, `outer` | radians | Half-angles of the cone: full light inside `inner`, none outside `outer`. `0 <= inner <= outer` and `0 < outer <= π/2`. |

```php
$scene->setSpotLights([
    ['position' => [12, 3.1, -40], 'direction' => [0, -.05, 1], 'color' => [1, .9, .75],
        'intensity' => 20000, 'range' => 80, 'inner' => .15, 'outer' => .4],
]);
```

A list that breaks any of these rules throws `InvalidArgumentException` and leaves the previous lights in place.
A lamp's irradiance is its intensity times the cosine of incidence, divided by the squared distance. It fades to
zero at the range, as `(1 - (d/range)^4)^2`, and across the band between the cones, as the square of the linear
blend of their cosines. `SpotLights::LUX` converts lux to scene units: Atmosphere's default `sunIntensity` of 20
stands for about 128,000 lux of sunlight above the atmosphere. By day a lamp adds that physical share and little
shows. At night the renderer multiplies lamp light by `SpotLights::NIGHT_GAIN`, 10,000, along the dusk curve of
the night fill. The default fill lights level ground as about 4,200 lux of sunlight would, standing for moonlit
ground seen by eyes adapted to the dark. Under the same gain it matches about 0.4 lux; a full moon on a clear night
gives 0.05 to 0.3 lux.

A second argument, `Scene::setSpotLights($lights, $adaptation)`, gives the gain for eyes adapted to a shadow around
the lamps by day; the larger of it and the night gain applies. `Atmosphere::shadeAdaptation()` measures how dark a
shadow is: the sun's and sky's light on level ground over the sky's alone, about 11 with the sun 35° up and 1 once it
sets. The terrain sandbox scales its shade gain from that ratio.

On level ground a low lamp's irradiance falls with the cube of distance, so the ground 3 m ahead of a car receives
hundreds of times what the ground 50 m ahead does, more than the tone map can show without turning the near ground
white. The shaders therefore compress the lamps' summed irradiance above `SpotLights::KNEE`, 1 scene unit after the
night gain. With m the largest channel of the sum the lamps would give with their cones wide open, they scale the
sum through the cones by `KNEE ln(1 + m / KNEE) / m`, which keeps the lamps' color. Light well below the knee passes
almost unchanged; ten times the knee comes out as 2.4 times it, and a hundred times as 4.6 times. Because the scale
ignores the cones, a beam on a nearby slope fades across its whole band between the cones. Scaled by the light
through the cones instead, such a beam would stay near full brightness until close to its outer cone and show as a
flat disc with a hard rim.
Exposure and tone mapping then treat the compressed lamp light like sunlight.

The terrain reflects lamp light diffusely from its albedo. Light that reaches submerged ground loses the water's
`waterFogDensity` for each meter of its path below the water level. The water between the eye and submerged ground
scatters the lamp light that falls where the sightline enters it. The water surface adds lamp light to its foam
and its body color; it does not reflect the lamps. No surface casts a shadow from a lamp, so a lamp lights the
far side of a hill within its range. Models drawn by the `drawOpaque` callback do not receive lamp light.
The scene links each of its ground and water programs twice: once with `SpotLights::shaderSource()` and once with
`SpotLights::shaderSource(false)`, which defines `TERRAIN_NO_SPOT_LIGHTS` so that both lamp functions return zero.
`render()` draws with the lit pair while at least one light is set and with the lamp-free pair otherwise, and then
uploads nothing for the lights. A GL implementation may compile a program's pipeline only when the program first
draws. In SwiftShader the first draw of the lit ground and water programs took 0.19 and 0.24 s, against 3 and 1 ms
for later draws, so the frame in which the first lamp lit stalled. Each lit program therefore also draws once in the
first frame that has patches to draw, and again after `restore()`, even without a light. After that, changing pair
costs nothing more than drawing with the same one. A lit program receives the lights again only when they change
and after `restore()`, and keeps them while the lamp-free pair draws.
An application that draws only changed frames must draw one after changing the lights. A custom shader can include
either source and upload `SpotLights::uniforms($nightVisibility)` to a program built with the lit one.

Measured in the sandbox in Chromium with SwiftShader, PHP compiled to WebAssembly takes 0.034 ms to validate and
pack two lights, 0.013 ms to upload changed lights to one program and 0.006 ms to find a program's lights unchanged.
Moving lamps cost about 0.06 ms a frame for both programs. Choosing the pair costs native PHP nothing measurable:
`render()` took the same time within 1% with the lamp-free pair as with the single pair before it.

Full-screen passes of the linked shaders at 960 by 540 pixels in SwiftShader, timed in pairs against the shaders
from before the lamp code existed, gave these ratios on a shared machine. The first two columns come from two runs.
The third comes from a later 40-round run of the current shaders, whose knee takes its scale from the open cones; that
run gave the lamp-free programs 0.98, 1.01 and 1.01:

| Pass | Lamp code, no light set | Lamp-free program | Lit program, two lights |
| --- | --- | --- | --- |
| Terrain | 1.10 to 1.14 | 0.95 to 0.96 | 1.26 |
| Submerged terrain | 1.07 to 1.15 | 0.95 to 1.04 | 1.34 |
| Water | 1.06 to 1.14 | 1.02 to 1.06 | 1.14 |

The first column is what every frame without a light paid before the lamp-free programs; the second is within the
spread between runs. In Mesa's llvmpipe every variant stayed within 0.87 to 1.20 of the old shaders, as widely as the same variant
varied between runs, so these runs show no reliable lamp cost there. No GPU was available to measure. Compiling,
linking and first drawing one ground or water program took 0.4 to 0.7 s in SwiftShader on the same machine, and the
scene now links four of them where it linked two.

Call `$water->setLevel($meters)` to move the mean surface and `$water->setWaveScale($multiplier)` to change swell height and steepness during play. A scale of zero leaves only local wakes, and one restores the authored waves. Rendering, buoyancy samples, and visibility bounds share those values.

Set `$water->appearance = new WaterAppearance([...])` to tune water rendering. Use `waterColor` (sRGB hex), `waterTransparency`, `waterReflectivity`, and `waterFoam` (fractions), and `waterFogDensity` (extinction per meter). The renderer blends sky reflection and foam over the opaque scene. Submerged terrain fades toward the water tint according to the length of the sightline below mean water level. Draw custom opaque objects with the optional `drawOpaque` callback to `Scene::render()` so the water surface covers only their submerged portions. Their shaders can use `WaterAppearance::shaderSource()` and `bind()` for the same underwater fog.

## Terrain appearance

`Scene::$appearance` supplies preset parameters and default paint inks. With `Scene::$layers` set to null, replacing the appearance rebuilds the preset stack on the next render. Assigning a `SurfaceLayers` object commits its own colors and field settings. An application that draws only changed frames must request a draw after either change.

```php
$scene->appearance = new TerrainPhonics\TerrainAppearance(['snowline' => 220, 'snowColor' => '#f4f8ff'] + $saved);
```

The constructor reads the keys of `TerrainAppearance::DEFAULTS` and ignores others, so an application can pass its whole
settings array. It throws `InvalidArgumentException`, naming the setting, for a color that is not a six-digit hex
string and for a number that is not a finite integer or float; numeric strings are rejected. Numbers outside
`TerrainAppearance::RANGES` are clamped. Each start and end listed in `TerrainAppearance::ORDER` stays apart by a
minimum gap: an end that is too low moves up to the start plus the gap, rounded to nine decimal places, and when that
passes the top of the end's range the end stays at the top and the start moves down. Values one gap apart, such as 0.2
and 0.21, stay as they are, although their binary difference is slightly less than 0.01. `settings` holds the result, in
the order of `DEFAULTS`, with colors in lower case. `GROUPS` lists the settings in panel order under `colors`,
`banding`, `blending` and `rock`. `uniforms()` returns the values `bind()` uploads, for a custom terrain shader.
`TerrainAppearance::linear($hex)` converts one color to linear RGB and throws `InvalidArgumentException` for anything
but a six-digit hex string.

Coast starts with grass, exposed rock, shore sand and snow. Its optional coastal bands have zero coverage. Mountain Ridges uses reusable fields for jointed slabs, iron stains, lichen, talus and forest crowns. On Mountain Ridges, dark conifers give way to sage-green meadow, cool granite and blue-white snow. Early canyons have horizontal strata, and current canyons use dipping beds. Limestone Plain sets deep green valleys against silver-gray karst and pale calcite veins.

Basalt Fjords pairs smoky olive heath with charcoal-blue lava faces, dark tidal gravel and green-blue water. Weathered flow contacts break across the cliffs. Amber Dunes puts fine wind ripples on sand and flattens them where gravel or salt covers the basin floor. Each preset has an editable surface stack, and the five paint inks cover any of these surfaces.

In Arctic Meltwater, snow collects on gentler ground and its coverage controls the wind ripples. Steeper banks expose veined ice and rock. Tidal Lagoon measures the height of its shoals, seagrass, beaches and scrub from the waterline. Changing the water level moves those material boundaries with it.

Red Mesas draws with the canyon program and its own bed colors, with lower band contrast, over a red sand plain. Heather Moor lays olive-brown heather with muted purple bloom over the uplands. Straw grass fills the hollows within about 30 m of the lochans. Rust bracken patches the steeper flanks, dark peat and moss edge the water, and lichened granite marks the steepest 2% of the ground. Moor slopes are gentle: half the ground is under 6° and the steepest is near 18°, so its slope thresholds are small.

Salt Pans layers pale, fractured salt over lake clay. The crust follows the elevation of the basin floor. A separate wet margin follows the waterline, so draining a pool exposes the deposits underneath. Cinder Highlands layers charcoal clinker, lichen and pockets of pale ash on low ground. The upper flanks carry rusty scoria with dark lava exposed on steep faces.

Four road-trip presets use the same height field and editable material layers. `rolling-prairie` places green swales between straw-colored rises and reserves rock for steep outcrops. `river-valley` floods winding low contours at a single water level. Its silt and gravel track the waterline. `wooded-foothills` breaks rolling spurs into meadow, fern slopes and patches of canopy relief. `high-desert-steppe` raises a dry gravel apron above sea level and cuts washes between benches of rim rock.

Set `reflectivity` on a color layer to give it a clear dielectric coating. The range is 0 (matte) to 1 (fully coated). `roughness` ranges from 0 (polished) to 1 (frosted). The shader samples the atmosphere in the reflected view direction and filters the solar highlight by roughness and pixel size. Snow, rock and paint cover the finish with the same masks as the layer color. The minimap shows the underlying tint. The Arctic ice uses an air-to-ice refractive index of about 1.31. [Warren and Brandt’s optical constants of ice](https://atmos.washington.edu/ice_optical_constants/)

In `alaska-range`, the broad floor of the shared contour field carries tundra and outwash gravel. Snow accumulates above the snowline and thins on steep schist faces. In `chalk-headlands`, the same field has a narrow wall transition. The sea floods the low side of the scarp, flint nodules follow the exposed chalk, and wet chalk and shingle follow the waterline.

Three presets close the contour rings into isolated landforms. In `karst-bay`, a wavelength of 300 m and narrow walls
raise limestone towers up to about 290 m straight out of a bay about 20 m deep. Forest holds the ledges and tops, rain
streaks the bare faces, and the water cuts a dark notch at the foot of each tower. `tepui-highlands` uses a 4 km
wavelength and walls only a few tens of meters wide, so sandstone tables stand about 1,000 m above a rainforest floor.
The treeline sits about 850 m up, which leaves scrub and mats on the summits, and black algae streaks run down the walls.
`painted-badlands` runs sharp ridge crests over clusters of low mounds on a 222 m wavelength. The result is a maze of
clay ridges about 60 m high with flat washes between them. Its 8 m beds draw with the canyon program, like `red-mesas`,
in maroon, lavender, gold and cream clays. Dry grass holds the washes, and close rib relief rills every bare slope.
`emerald-ridges` runs knife-edged crests on an 1,100 m wavelength and lowers the land toward negative x. The sea floods
the valleys between ridges that rise to over 600 m. Fern and rainforest cover the gentler ground, and moss covers the
steep faces, where 60 m rib relief draws vertical flutes. Red earth shows on the steepest faces, and black sand at the
waterline.

Two presets use the oriented terrain controls. `autumn-folds` stretches sharp ridge crests six times along a bearing of
35 degrees, so long parallel folds stand about 400 m above their valleys, and the deepest valleys flood into lakes.
Ridged detail and 16 m gullies at 120 m spacing cut the flanks. Rust and gold crowns cover the slopes, with dark
hemlock in patches hundreds of meters across, over harvest fields on the valley floors. `namib-coast` stretches its
crests along a bearing of 70 degrees into linear dunes. A 900 m coastal rise lifts the dune field out of the sea along a
straight shore. Billowed detail keeps the red sand smooth, with darker slip faces, wind ripples, gravel flats and a
wet beach.

`black-sand-coast` sharpens its crests with ridged detail and cuts 30 m gullies at 80 m spacing into every slope,
behind a coastal rise 1.5 km wide. Its peaks reach about 880 m. Black basalt scree streaks down the fall line and tilts
into flutes, over moss and olive heath. Black sand lines the shore, with yellow lyme grass, and snow lies in the high
gullies. `yardang-desert` stretches narrow contour walls ten times along the wind, turning the rings into streamlined
clay hulls about 45 m high with flat sand corridors between them. Their flanks streak down the fall line and pale toward
their caps.

`rice-terraces` steps steep rolling hills every 3.5 m from the valley floor to the crowns. Wet young rice covers the
flats. The earth risers repeat as height bands with the same period, so every terrace edge draws as a contour line even
where the mesh is coarser than a step. Forest crowns the hills above 95 m. `boreal-lakes` stretches low knobs 2.5
times along a bearing of 150 degrees, the direction of the old ice flow. About 60% of the ground stands above the
water, as long islands and knobs up to about 45 m high. Dark spruce and lichen heath cover it, pinkish granite breaks
out on the steeper faces and knob crowns, and yellow-green sedge bog rings every lake.

`paamayim-nekudotayim` is a straight sea coast. Broad wall floors under a strong coastal rise make a low plain that meets
the sea in a bluff 30 to 70 m high, and rounded limestone hills cut by 18 m ravines at 140 m spacing climb inland past
1,000 m. Pale golden sand runs up the foot of the bluff, orchards and fields cover the plain, dry golden grass, dark
scrub and patches of red earth cover the hills, pine woods hold them above about 320 m, and limestone breaks out on the
steep faces.

The table lists the appearance settings for the coastal, mountain and canyon recipes.

| Setting | Coast | Mountain | Version-one canyon | Canyon |
| --- | --- | --- | --- | --- |
| `grassColor` | Cover | Level valley floors | Paint only | Paint only |
| `soilColor` | | | Cover | |
| `rockColor`, `rockBandColor`, `bandSpacing` | Rock | | Rock | |
| `bandContrast` | | | Rock | Beds |
| `bandSharpness` | | | Rock | Bed contacts |
| `sandColor`, `beachHeight`, `beachWidth` | Beach | Beach | Beach | Beach |
| `snowColor` | Snow | Snow | Paint only | Paint only |
| `roadColor` | Paint | Paint | Paint | Paint |
| `canyonRustColor`, `canyonShaleColor`, `canyonSandstoneColor`, `canyonCapColor` | | | | Beds |
| `forestColor`, `meadowColor`, `tundraColor`, `graniteColor`, `stainColor`, `talusColor` | | Ground | | |
| `rockSlopeStart`, `rockSlopeEnd` | Rock | Bare rock, talus | Rock | Rock |
| `snowline` | Snow | Snow, and the zones that follow it | | |
| `snowTransition`, `snowSlopeStart`, `snowSlopeEnd` | Snow | Snow | | |
| `alpineStart`, `alpineEnd` | | Bare rock | | |
| `treeline`, `tundraStart` | | Zones | | |
| `talusAmount`, `stainAmount`, `lichenAmount` | | Rock | | |
| `macroVariation` | Grass, snowline | Granite, talus, snowline and zones | Soil | Dust and debris |

### Colors

Colors are sRGB hex strings.

| Setting | Default | Effect |
| --- | --- | --- |
| `grassColor` | `#55693a` | Grass cover on coast and mountain terrain, and grass paint. |
| `soilColor` | `#815f40` | Base soil color on version-one canyons. |
| `rockColor` | `#867c6f` | Exposed rock, and the rock between the light bands on version-one canyon terrain. |
| `rockBandColor` | `#af957c` | The light bands in version-one canyon rock, and the coast's optional bands, which have zero coverage by default. |
| `sandColor` | `#bfaf8b` | Sand on level ground near the water, and sand paint. |
| `snowColor` | `#eaf1f8` | Snow on coast and mountain terrain, and snow paint. |
| `roadColor` | `#373b3d` | Road paint. |
| `canyonRustColor` | `#8a4f35` | The lowest bed of each canyon section. The red beds are a brighter shade of it. |
| `canyonShaleColor` | `#6b5546` | The soft shale above the rust. |
| `canyonSandstoneColor` | `#b07a4f` | Both sandstone cliffs. |
| `canyonCapColor` | `#c2aa86` | The pale cap rock at the top of the section. The ledges are a darker shade of it. |
| `forestColor` | `#1d291b` | Spruce-fir forest below the mountain treeline. |
| `meadowColor` | `#48581f` | Subalpine shrubs and meadow above the treeline. Shrub clumps mix it about halfway to the forest color. |
| `tundraColor` | `#484230` | Tundra between the meadow and the snow. |
| `graniteColor` | `#565a5c` | Mountain rock. Lichen tints it gray-green. |
| `stainColor` | `#74605a` | Iron stains on the granite. |
| `talusColor` | `#7b7b77` | Talus, and the block fields on gentle bare ground near the snowline. |

The red beds and ledges keep the ratio, channel by channel, that they had to the rust and the cap rock in the default
palette. Canyon dust and debris, beds too fine to resolve at a distance, and the light the walls throw into shadow
follow the average of the beds weighted by their thickness. The red beds and the dust are lighter than the colors they
follow, so each derived channel stops at 1: red beds under a white rust are white.

### Banding

| Setting | Default | Range | Effect |
| --- | --- | --- | --- |
| `bandSpacing` | 52.36 m (2π / 0.12) | 5 to 1000 | Height of one dark and one light band in version-one canyon rock, and in the coast's optional bands. |
| `bandContrast` | 1 | 0 to 1 | 0 paints banded rock one color: halfway between the two rock colors, or the canyon's distant color. |
| `bandSharpness` | 1 | 1 to 8 | Higher values narrow the transitions between canyon beds. |

Current canyon beds take their spacing from the recipe's `terraceSpacing` so material contacts align with ledges. As a pixel begins to span several beds, their colors converge to the average weighted by bed thickness.

### Blending

A slope is 1 minus the upward component of the surface normal: 0 on level ground, 1 on a vertical face. A slope of
0.08 is about 23° and 0.38 about 52°.

| Setting | Default | Range | Effect |
| --- | --- | --- | --- |
| `rockSlopeStart` | 0.08 | 0 to 1 | Slope where rock starts to replace grass, soil or canyon debris. |
| `rockSlopeEnd` | 0.38 | 0 to 1 | Slope where rock has replaced them. At least 0.01 above the start. |
| `beachHeight` | 3 m | −100 to 500 | Height above the water up to which level ground is sand. |
| `beachWidth` | 15 m | 0.5 to 500 | Height over which the sand fades into the ground above it. |
| `snowline` | 340 m | −1000 to 5000 | World height where snow begins on coast and mountain terrain. |
| `snowTransition` | 65 m | 1 to 1000 | Height above the snowline over which snow becomes complete. |
| `alpineStart` | −110 m | −2000 to 0 | Height relative to the snowline where mountain terrain starts turning to bare rock. |
| `alpineEnd` | −30 m | −2000 to 0 | Height relative to the snowline where it is bare rock. At least 1 m above the start. |
| `treeline` | −150 m | −2000 to 0 | Height relative to the snowline where mountain forest gives way to subalpine meadow. |
| `tundraStart` | −90 m | −2000 to 0 | Height relative to the snowline where the meadow gives way to tundra. At least 1 m above the treeline. |
| `snowSlopeStart` | 0.25 | 0 to 1 | Slope where snow starts to thin. |
| `snowSlopeEnd` | 0.65 | 0 to 1 | Slope beyond which ground stays bare. At least 0.01 above the start. |
| `macroVariation` | 1 | 0 to 3 | Strength of the broad noise that varies the brightness and warmth of grass and plain layers, soil cover, canyon dust and debris, granite brightness, mountain talus, the snowline and the mountain zones. At 1 the snowline moves up to 25 m either way. 0 removes the variation. |

On mountains, winding ribs and patchy noise lower the treeline, the foot of the tundra and the start of bare rock
locally. Gullies raise those boundaries, so rock runs down the ribs and vegetation climbs the gullies.
The broad noise moves these zones 70 m against the snowline at a `macroVariation` of 1: where it raises the snowline
25 m, the zones lie 45 m lower. The transitions break into clumps of trees, shrubs and rock, and avalanche chutes open
the forest down the gullies of steeper slopes. Below the treeline, soil holds on slopes about 0.07 steeper than it does
above it.

### Rock

The scree, slab and lichen fields read these settings wherever a stack uses them.

The `ribs` relief source shades shallow cuts that run in the local downhill direction. Their spacing and course vary across a hillside. `gullySize` sets the typical spacing in meters. The cuts taper into the face at their shoulders and fade into the meadow as the ground levels out.

Natural rock relief follows the landform’s `damping` and `slopeScale`. Fine fractures and loose stones lose their lighting contrast on steep faces before broad gullies do. At a grade equal to `slopeScale` and a damping of 1, the shader gives an eight-meter feature half its original lighting gradient. A damping of 0 gives full relief at every grade. The color layers still place granite, lichen and forest according to their own masks.

| Setting | Default | Range | Effect |
| --- | --- | --- | --- |
| `talusAmount` | 0.5 | 0 to 1 | Share of the moderately steep ground covered by talus. 0 leaves none. |
| `stainAmount` | 0.3 | 0 to 1 | Share of the granite stained with iron. |
| `lichenAmount` | 0.5 | 0 to 1 | Strength of the lichen that tints the granite gray-green in patches. |

### Standing grass

`GrassShells` draws grass, rice and heath that stand up from the ground around the eye. It draws the nearest terrain
grids once more, at the height of the tallest blades, after the terrain and before anything that stands on it:

```php
$styles = [GrassShells::style('rolling-prairie')];
if(array_filter($styles)) {
	$grass->draw($scene, $camera, $styles, $waterLevel, $seconds, GrassShells::steps(2), $width, $height, $eyeAboveGround);
}
```

Grass is placed by its height above the water and by slope, not by what the ground is painted with. A style names the
surface layers that grow nothing in `bare`, such as Coast's sand, which is painted to 3 meters above the water and
fades out over the next 15. `GrassShells::clear($style, $layers)` returns the style with its grass starting where
half of that fade is behind it and full where nine tenths is, so the grass keeps off the layer and follows it when
the layer is edited or removed.

Each pixel of that surface follows its view ray down through the grass and stops at the first blade it meets. Near
blades hide far ones, and every pixel is shaded once however tall or dense the grass is. A blade is a hash of its
world cell: thin, flat, tapering to a point, facing one of four ways and leaning with its neighbors. The ray is split
into 6 segments at quality 1 and 10 at quality 2, fewer beyond 12 m, and each segment tests the blade rooted under
its middle. A different starting depth per pixel joins a blade's pieces into one stroke. The segments start at the
height the tallest blade could reach at that pixel, not at the surface, so grass that is short for its place is
sampled as finely as tall grass. Started at the surface, short grass came out as speckle.

The pass does not light the grass. It multiplies what the terrain pass drew, so the grass keeps the terrain's
sunlight, shadows, haze and tone mapping, and it writes no depth. Ground between the blades is slightly shaded, a blade
runs from shaded at its foot to brighter than the bare ground at its tip, and the shades are balanced so a field
averages the same light as the bare ground beside it.

`GrassShells::STYLES` lists, per surface, the blade height, density, width, lean, shades and where grass grows: a slope
limit, a height above the water and an optional upper limit. Styles without an entry grow nothing. The pass covers up
to four terrain grids, enough to reach 120 m, tapers to nothing from 60% of its reach, and is skipped when the eye is
more than 60 m above the ground.

Grass stays off painted ground. A road is the exception, because it marks a band about twice as wide as its pavement.
The vertex shader reads each road cell's distance from the centerline, as the terrain shader does, with its change
per meter. Each blade is then tested at its own foot: grass starts just past the pavement's edge and reaches its
height a little further out. A pixel that shows pavement draws no blade, since the pass could only darken it.

On a journey, pass one style per landscape in the order west, northeast, southeast, with null for a landscape that
grows nothing. Where landscapes meet, their grasses merge by the weights the terrain blends them with. Each gives its
height, shape and color in proportion to how much of it grows at that point, and the lattice comes from whichever
there is more of. A destination's `top` limit must be shifted by the height the journey moved that landscape.

Measured with GPU timer queries on an AMD Radeon RX 580 at 2560×1264, from the car's chase view over 0.8 m prairie
grass reaching about 110 m: the frame took 6.5 ms of GPU time without grass, 7.9 ms at quality 1 and 8.5 ms at
quality 2. On a journey's highway, where the road fills much of the view, it took 5.2 ms without grass and 5.6 ms
at either quality. An earlier design that stacked 10 to 15 blended shells cost 2.4 to 3.7 ms for a 28 m reach.
Software WebGL had put that design at under 10% of the frame, so measure this pass on hardware.

## Verify changes

From the engine checkout run `npm run test:terrain`. The appearance suite checks validation, the defaults against the
old shader constants, and the uniform values `bind()` uploads. The surface suite checks derivatives and seams,
transaction replay, roads, residency, and picking. Water tests cover derivative parity, wakes, buoyancy,
shoreline contacts, and fixed-step behavior. Atmosphere tests cover optical depth, boundary cases and cache
invalidation. Renderer tests check bounded residency, complete coverage and revision publication. The grass suite
checks every style's settings, the quality steps and the radius the terrain grids allow.
Run `npm run test:terrain:gpu` with Chromium installed to compare cached scattering against direct GLSL
integration and to check GPU wave heights, derivatives, velocities, and normals against PHP. It also checks that every
appearance uniform is read, that banded rock does not alias, that mountain rock has no bands, and that talus and stain
colors show nowhere at an amount of 0.

The performance target is hardware-accelerated desktop WebGL2 at 1080p/60 FPS. Record the browser and GPU
alongside measured frame distributions; software WebGL results are correctness evidence, not proof of that
target. A paused and unchanged sandbox should stop issuing draws after outstanding preparation settles.

## Surveying a landform

Run `phonics terrain preview --preset painted-badlands --size 128 --out badlands` to write a north-up hillshade and an oblique view. The command prints JSON with the seed, camera, water level, grid interval, elevation histogram and percentiles, land fraction, fraction steeper than 30 degrees at a subsample of sites using short local probes, and average distance between crests along east–west and north–south transects. Results describe the unedited playable square at the stated sampling interval. A finer survey can resolve narrower landforms. With `--file world.json` the command reads a saved recipe or sandbox file and uses its camera if present. Supply `--camera x,z,clearance,heading,pitch` to compare views. Coordinates and clearance are in meters. Heading and pitch are in degrees, with zero heading facing north and positive pitch looking up.

`domainRotation` rotates the seeded landform about its translated origin. `ridgeStretch` elongates the coarse field along `ridgeBearing`. `coastBearing` and `coastWidth` independently orient and scale directional rise. Both bearings run clockwise from east before domain rotation. A signed `coastOffset` moves the coastal rise along its inland bearing, in meters. Positive offsets move the shoreline inland. The `coastline` surround blends each of the four edges and four corners into open water or mainland according to the same bearing and offset. The seeded beach continues in both directions. `detailShape` blends from billowed detail at −1 through fractal noise at zero to ridged detail at +1. Positive `gullyDepth` cuts bounded channels into slopes at one scale, `gullySpacing`. Lengths in recipes use meters.

Surface layers can select `fall-line` for downhill pigment or `rib-tilt` for a lighting tilt in degrees using the strength field. Existing `ribs` layers use their original strength scale.

## Credits

`textures/moon.rg8` is based on "FullMoon2010" (https://commons.wikimedia.org/wiki/File:FullMoon2010.jpg) by Gregory H. Revera, licensed under CC BY-SA 3.0 (https://creativecommons.org/licenses/by-sa/3.0/). Its background is removed and it is scaled to 256 by 256 pixels and stored as luminance and alpha. The adapted texture is licensed under CC BY-SA 3.0; see `textures/moon-license.txt`.
