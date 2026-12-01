# Landscape Sandbox

Landscape Sandbox is a 20-mile-square world you can reshape, pave and race across. It is written in PHP and runs in your browser tab. No map of the ground is stored. Each height comes from a seed and a recipe, computed where the camera or a wheel needs it.

![Eight of the 28 landscapes](eight-landscapes.jpg)

Start with these:

1. **Pick a landscape.** On the **Landscape** tab, choose one of 28 presets and select **Generate**.
2. **Drive it.** Under **Play → Drive**, choose **Drive car**, or press **C**. The car reaches 240 mph. Hold the handbrake and the nitrous together to slide it through a bend without losing speed.
3. **Race it.** In free flight, open **Roads → Circuit** and choose **Find circuit near camera**. The sandbox searches the terrain for a closed course. **Apply dry course** lays the road and sets the gates. **Watch CPU racer** puts the computer in the same car.
4. **Change it.** Raise a hill, dig a crater or lay your own road under **Terrain → Sculpt**. The ground under your wheels changes with what you see.

[How the sandbox works](how-it-works.md) explains how PHP and the GPU share one surface, and how the computer driver plans a lap.

## Use the Landscape Lab panel

The Landscape Lab is the bar on the right edge. A strip down its inner edge lists six areas, and the row of tabs under the title lists the pages of the area you chose.

- **Terrain**: **Landscape** generates terrain. **Sculpt** holds the sculpting and painting tools and road placement.
- **Roads**: **Roads** opens a zoomable terrain map for editing a route, its curves and its elevation profile. **Circuit** finds a loop of road around a hill or a lake. **Journey** plans a drive across several landscapes.
- **Surface**: **Surface** sets terrain colors, relief and paint inks. **Grass** sets the grass that stands up from the ground. **Water** sets the water.
- **Sky**: **Sky** sets the sun, stars and atmosphere. **Weather** sets cloud, rain, snow, lightning and fireworks.
- **Play**: **Drive** boards the vehicles and starts the activities. **Race** places gates and runs races. **Demos** records and replays a run.
- **Settings**: your controls, the display and the music volume.

Click an area, then a tab, or move between an area's tabs with the arrow keys, **Home** and **End**. Each area returns to the page it last showed, and the bar opens on the page you used last. Click the round handle beside the bar or press **H** to slide it away. The handle stays in the top corner, and clicking it brings the bar back. Drag the bar's inner edge to make it wider or narrower. A double click on that edge returns its own width.

The foot of the bar is the same on every page. It has **Save file**, **Load file** and **Home view**. Some changes take effect only when you apply them: landform settings wait for **Generate**, edited material layers for **Apply layers**, and an edited road for **Apply road**. While one of these waits, the foot says so and offers the button, whichever page you are on.

Each group of controls shows the few that most people touch. The rest are under a **More** heading that opens when you click it.

The top left of the view lists the controls for what you are doing, drawn as the buttons of the device you used last: the keyboard, an Xbox, PlayStation or other gamepad, or a touchscreen. Switching devices switches the list. The F5's cockpit view hides it behind its own instruments.

On a touchscreen, drag a finger across the view to look around and tap the ground to use the chosen tool. Flying and driving need a gamepad or keyboard.

The soundtrack starts after your first input. The Landscape Lab's title bar has **Previous track**, **Play music**, **Pause music** and **Next track**. These work from every page. On a controller, hold **Back** and tap **L1/LB** for the previous track or **R1/RB** for the next. Pausing the music lets you keep driving. **Settings → Sound** has the music volume slider. The lower-left credit shows the title, artist and available cover art beside the minimap. The player buffers the next song shortly before the current one ends. A race finish briefly crossfades to a jingle, then resumes the song where it paused. Opening the sandbox again starts the next song in the rotation.

On the **Landscape** tab, expand **Landform parameters** to see what each setting changes. The fields sit side by side when there is room and stack on narrow screens. Select **Generate** to apply your changes.

## Color the ground

In **Surface**, open a named material layer to edit its color, coverage or relief. Choose **Load preset surface** to use another preset’s materials on this landform. **Follow landform preset** resumes automatic selection when generating terrain. Paint inks cover the completed stack, so a painted road stays visible when the surrounding ground changes. [Shape a landscape](authoring.md#author-a-surface) includes a sand-ripple example.

In **Grass**, the grass is a set of settings: blade height, spacing, width, lean and sway; how much the tips brighten the ground's color in red, green and blue, and how much light is left at the roots; the slopes on which it thins and ends; how far above the water it starts and is full; and an optional elevation above which it thins out. Each landscape that grows grass has a preset of these settings, and a landscape grows its surface's preset until you choose another. Choose a preset from **Grass preset** to load it, or **None** for no grass, then change any setting to make the grass this landscape's own. **Follows the surface** returns to the surface's grass. Each surface layer has a **Grass grows here** box, on its form under **Surface** and listed again under **Surface layers** on this page. Untick it to keep the grass off that layer, or untick every layer but one to grow grass only there. Near the car the grass grows where the layer showing at each spot allows it, following that layer's patches and edges. Farther out it goes by the heights and slopes each layer covers. A layer with a pattern color, such as bare earth between bushes or red earth mottled through scrub, has two boxes instead, **Grass on the base color** and **Grass on the pattern color**, so either color can keep the grass off while the other keeps it. Where the layers allow only part of the grass, as on a half-opaque layer or between a pattern's two colors, the blades shorten. **Grass cutoff** changes that: above 0%, the grass grows full where the layers allow at least that share and not at all below it, so its edge follows the layers' patches. A layer that repeats in bands, such as terrace bunds, is passed over. The landscapes start with no grass on their beaches, gravel, wet silt, peat banks, snowfields and bare rock knobs. The grass is saved with the landscape. On a journey each landscape grows its own grass.

**Basalt Fjords** pairs smoky olive heath with blue-black cliffs and dark tidal gravel. **Limestone Plain** has deep green valleys and silver-gray karst. **Mountain Ridges** grades from spruce forest through sage-green meadow to blue-gray granite and snow.

**Arctic Meltwater** opens over a channel between snow-covered shelves. Look along the banks for exposed blue ice and dark moraine gravel. **Tidal Lagoon** has low sand cays with scrub on their crests. Board the watercraft from either opening view. In the lagoon, the clear shallows reveal pale sand and patches of seagrass. **Red Mesas** opens on a red sand plain facing a long flat-topped mesa in low side light, with more buttes on the horizon. Its walls rise 1,115 ft in soft red bands. **Heather Moor** looks down on a peat lochan from a heather ridge. Straw grass fills the hollows, rust bracken patches the steeper slopes and granite shows where the ground steepens most.

**Salt Pans** opens on a pale salt flat with shallow brine pools and a distant rim of dusty foothills. **Cinder Highlands** faces a volcanic cone across a charcoal lava field. Look for lichen and pale ash on the lower ground, then rusty scoria on the upper slopes.

- **Rolling Prairie** opens in tallgrass. Green swales alternate with straw-colored rises, with occasional buttes breaking the horizon.
- **River Valley & Floodplain** starts on a dry bank overlooking a bend. Drive along the meadow and gravel terraces, or board the watercraft to follow the channel.
- **Wooded Foothills** looks across spurs patched with dark woodland canopy. Meadow clearings and exposed rock mark the changes in slope.
- **High Desert Steppe** opens on a sagebrush and gravel apron. Bunchgrass grows in clumps on the basin flats, and bare, sandy washes wind across them between banks of shrubs. They drive like tracks between long benches of rim rock.
- **Alaska Range** looks across a tundra valley toward snowfields broken by dark schist. Follow the low gravel floor to see the mountains from below.
- **Chalk Headlands** overlooks a cove between grass-topped white cliffs. Follow the shore by water to see the flint in the chalk and the shingle at its foot.
- **Karst Bay** starts on the water among sheer limestone towers. Forest clings to their ledges, rain streaks the bare rock, and the tide cuts a dark notch at the foot of each tower. Board the watercraft to weave between them.
- **Tepui Highlands** looks across a rainforest floor at flat-topped sandstone tables about 1,000 m high. Fly up through the cloud to land on a summit, where scrub replaces the forest.
- **Painted Badlands** opens in a dry wash below a maze of knife-edged clay ridges banded maroon, lavender, gold and cream. Rills run down every bare slope. Drive the grassy washes between them.
- **Emerald Ridges** opens over a deep bay below knife-edged green ridges. Moss-covered flutes run down their steep faces, and black sand lines the coves. Board the watercraft to explore the inlets between them.
- **Autumn Folds** opens on a lake between long parallel ridges in rust and gold, patched with dark hemlock. Board the watercraft to follow the flooded valleys, or fly across the folds as they fade into blue haze.
- **Namib Coast** opens offshore, where red linear dunes meet a cold Atlantic shore under a low bank of fog. Land on the beach and drive up between the dunes.
- **Black Sand Coast** opens on a cold sea below dark, fluted peaks with snow in their high gullies. Sail in to the black sand and yellow lyme grass at their foot.
- **Yardang Desert** opens in a sand corridor between streamlined clay hulls carved by the wind. Drive down the corridors, or fly up to see the hulls lined up across the desert.
- **Rice Terraces** opens on a terraced hillside above a valley lake. Every slope is stepped into narrow paddies of young rice, and forest crowns the hills.
- **Boreal Lakes** opens at floatplane height over a maze of dark lakes and long spruce islands with yellow bog rims. Descend to the water to explore by watercraft.
- **Paamayim Nekudotayim** opens offshore on a warm eastern sea, looking up a straight coast. Pale golden sand runs up the foot of a low sandstone bluff to a coastal plain of orchards and fields, and limestone hills cut by dry ravines climb inland past 3,300 ft. Dry golden grass, dark scrub and red earth cover the hills, with pine woods higher up.

## Fly over the landscape

Right-drag on the view to look around. Use **W/A/S/D** to move horizontally and **Q/E** to descend or climb. Hold **Shift** to fly at 583 kts. The **Flight speed** slider, in knots, changes the ordinary movement speed.

With a gamepad, the left stick moves, the right stick looks around, and the right and left triggers climb and descend. Hold the left stick pressed in to fly at 583 kts.

**Home view** returns to the starting viewpoint. **H** folds or opens the controls. On supported browsers the sandbox keeps the screen awake while its tab is visible, including during gamepad play. **Fullscreen** enlarges the whole sandbox, including its controls.

Choose a preset and seed, then select **Generate** to create a new landscape. Generation replaces the current landscape and its edits, so save your work first. A seed reproduces its landscape under the saved generator version.

## Fly the F5

Press **J**, choose **Fly F5**, or press up on a gamepad's D-pad to start airborne at your current location, facing the same direction as the camera. The jet handles like AirForce Delta on the Dreamcast and offers its two control types. Choose one under **Jet controls**, or press **Back** on a gamepad, even in flight.

**Novice**, the default, banks into turns and levels itself. **A/D** or the left stick turn. **E/Q**, or pulling and pushing the stick, climb and dive. Let go and the jet levels its wings and nose.

**Expert** turns the jet about its own axes and holds whatever attitude you leave it in, so it can roll inverted and loop. **A/D** or the left stick rolls the jet. **E/Q** or the left stick controls pitch. **LT/RT** works the rudder left/right, as does **Z/X** or the horizontal right stick. In a bank the wings support only part of the jet's weight unless you pull, so a banked jet turns slowly and one on its side slides toward the ground. Switching back to Novice keeps the jet's orientation and then levels it.

Hold **RT** in Novice or **Y** in Expert to speed up. Hold **LT** in Novice or **B** in Expert to slow down. On the keyboard, **W/S** controls speed in either mode. Airspeed ranges from 107 to 506 kts and returns to 272 kts on release. ENG reads 30% at minimum power, 75% at cruise and 140% at full power. Above 100% the dial warms from green through amber to red as the engine spools up. Novice trigger travel sets the requested power proportionally. Pulling the left stick back raises the nose. **Push the stick forward to climb** reverses pitch. The browser remembers handling and pitch preferences.

Both chase cameras keep the horizon level. The Novice camera looks along the jet's heading. The Expert camera swings in behind the nose, so it follows loops. It turns round quickly as the nose passes straight up or down. **P** or **Start** pauses the flight. Press **F**, or hold **Back** and press **D-pad down**, to leave the jet and explore from the current camera position. Reaching the map edge also returns you to free flight.

### Cockpit and balloon practice

Press **V**, press **Y+B** together, or click the right stick to switch between the chase camera and the pilot’s view. The cockpit looks along the nose and rolls with the wings. The winged diamond marks your direction of travel. Pull up and it drops below center while the jet carries forward. Bank into a turn and it shows how far your flight path trails the nose. It settles back to center in steady, straight flight. The tapes flank the central ring. **SPD** shows speed in mph and **ALT** shows feet above the ground or water.

In both chase and cockpit views, the bottom-left minimap turns with the nose. Straight ahead is always up. The corner label shows the compass heading at the top of the map. Its shaded relief follows the terrain, water level and surface colors. Amber diamonds mark balloons, red identifies the selected one and an edge chevron points toward a balloon outside the map. Press **D-pad down** or **N** to zoom out around the vehicle. The wide view narrows as you approach the boundary so terrain fills the square where possible. Press again to return to the local view.

A green triangle just outside the cockpit ring points toward the nearest balloon within 2.5 miles, including one behind the aircraft. The triangle disappears when that balloon enters the circle. The bottom-right radar uses the same heading. An upward triangle marks a balloon above the aircraft, a downward triangle marks one below and a square marks one at the same altitude. **H** opens the Landscape Lab in flight.

Choose **Balloon practice** under **Play → Drive** and look for the red blip on the minimap. On a full-size landscape the balloon appears 1.1–2.0 miles away, usually 30–75 degrees to either side of your heading. Near the map edge you may need to turn back inland. Follow the blip even if a ridge hides the balloon. The number beside **BAL** shows the straight-line distance in yards. Within about 1,312 yd, hold the selected balloon inside the HUD ring with a clear view. A second diamond moves from the flight-path marker toward the balloon during the 0.3 seconds it takes to lock. It reaches the balloon as the target box turns red. Losing alignment or sight interrupts the approach. **T** or **D-pad up** selects the next target.

Choose **Play → Drive → Spawn beach ball** to drop a striped ball ahead of you. The F5 marks it **BALL**. Gun hits nudge it and missile hits give it a larger bounce. You can also push it with the car, watercraft or jet. On water it floats, rising and falling with the waves and drifting with them, and balls bounce off each other.

| Action | Keyboard | Standard gamepad |
| --- | --- | --- |
| Launch a projectile | Space | A |
| Fire Vulcan tracers | Hold G | Hold X |
| Toggle minimap | M | Left stick click |
| Toggle wide-area map | N | D-pad down |
| Switch view | V | Y+B or right stick click |
| Cycle balloons | T | D-pad up |

A projectile follows the balloon selected at launch if you have a lock. Otherwise it travels straight ahead. In chase view, both exhaust nozzles brighten with delivered thrust. Their cores turn bright amber as **ENG** climbs above 100%. You can see one projectile beneath each wing. Launches alternate between loaded wings. Each empty mount refills after three seconds of flight. Projectiles leave a widening smoke trail. On contact with a balloon, ground or water, a flash expands into a fireball and fades to smoke. Tracers have their own firing cadence. A loaded banked turn draws short condensation trails from both wingtips. After a practice balloon pops, the next one favors the opposite side of your current heading. Pause freezes the practice clock.

## Watch the atmosphere

**Sun azimuth** moves the sun around the horizon. **Sun elevation** raises or lowers it. **Haze** adjusts aerosol scattering throughout the atmosphere, and **Exposure** adjusts display brightness. Enable **Animate the sun** to watch the light move.

**Sky light** sets how strongly the sky lights ground the sun misses. The light comes from the sky itself, so it is blue at midday and dimmer and warmer near sunset. **Sky color** picks the blue of the sky overhead with the sun 35° up. A deeper blue also keeps distant land clearer. A paler blue thickens the air and deepens the sunset. The sandbox keeps the sky's colors physically plausible, so an unusual choice lands on the nearest sky it can make. **Haze color** tints the haze. Its effect shows most in the glow around the sun and along the horizon. Each landform starts with its own sky. Mountain Ridges, Canyon, Arctic Meltwater and Tidal Lagoon have deeper blues. Basalt Fjords has a paler northern sky. Canyon and Amber Dunes have dusty haze.

Each landform starts with its own atmosphere. In **Basalt Fjords**, mist softens distant headlands while their tops stay clear. In **Amber Dunes**, suspended sand warms the low horizon. **Arctic Meltwater** has just a trace of ice haze across the water. Open **Sky** and toggle the layer’s **Visible** checkbox to compare the view from the same spot. Fine dust hangs over **Red Mesas**, and a low mist fills the hollows of **Heather Moor**.

To shape the air yourself, edit a layer or choose **Add atmosphere layer**. Set its base and top in feet relative to sea level. Negative elevations place haze down in a canyon. The layer thins toward both boundaries. Choose the color of the scattered light. **Density per mile** controls how quickly haze builds with distance. Looking along a layer shows more color than looking through it from above. Your edits carry over when you generate another landform and are saved with the landscape. **Use preset layers** restores the current landform’s air and follows future preset selections.

As the sun drops below the horizon, stars appear and a blue ambient light picks out the terrain, water, and jet ski. **Night glow** sets the strength of the sky glow and this reflected light. At zero you can see the stars against a dark sky. Set **Sun elevation** to −12° for a quick night preview. The glow setting travels with the saved landscape.

### Set the night sky

In **Sky → Stars**, **Star brightness** also sets when the first stars appear. At 100% they begin fading in at sunset. At 200% the brightest are already visible before sunset. **Twinkle** varies each star’s brightness independently. **Shooting stars** sets the number of streaks per minute across the entire sky after sunset. Look up for a wider view. A value of zero turns either effect off.

### Watch the moon

In **Sky → Moon**, **Moon phase** sets the days since new moon: 7.4 is first quarter, 14.8 full and 22.1 last quarter. The moon follows the sun. A full moon rises opposite it, a waxing crescent hangs above the sunset with its lit side toward the sun, and a waning moon is still below the horizon in the evening. By day the moon shows as a pale disc. Moonlight brightens the night: under a full moon well above the horizon the land is as bright as before, and with a crescent, or with the moon down, it darkens to about a third of that. Cloud cover dims the moonlight further. Animate the sun carries the moon with it.

**Moon glow** sets the haze lit around the moon, and **Haze** strengthens it. **Moon halo** brings in thin, icy high cloud: a milky veil around the moon with a faint ring 22° out, a little warm on its inner edge. The veil hides most of the stars, and a bright moon washes out the faintest ones even without it. The sea breaks the moon's reflection into a glittering path, and still lakes mirror it. At night the moon lights the cloud deck silver, and thin cloud near it glows. The moon settings travel with the saved landscape.

The moon is based on "FullMoon2010" by Gregory H. Revera, licensed under CC BY-SA 3.0.

### Watch the northern lights

In **Sky → Northern lights**, **Northern lights** sets how strong the display is. **Alaska Range**, **Black Sand Coast** and **Boreal Lakes** start at 100%, and the other landforms at 0%. The curtains hang to the north after sunset and fade in as the sun sinks to 10° below the horizon. Set **Sun elevation** to −12° to see them at once. A display builds for a few minutes, surges, then breaks into pulsing patches, and starts again about every 12 minutes. Every five minutes the nearest curtain drifts overhead and back.

**Sky dim behind the light** darkens the sky behind the brightest curtains so their green reads cleaner. **Warmth** leans the green toward yellow. Water reflects the curtains, and cloud hides them. Pausing freezes the display, and the settings travel with the saved landscape.

## Change the weather

Open **Landscape Lab → Sky → Weather** and choose **Cloudy**, **Rain**, **Snow**, or **Storm**. Cloud cover controls how much sky the deck occupies. Altitude sets its height above sea level. Each landform starts with a deck above most of its ground: 3,500 ft on most, and up to 8,500 ft over **Alaska Range**, so only its highest peaks reach the cloud. Wind heading is the direction the clouds and precipitation travel, with 0° pointing north. The next three controls are under **More cloud settings**. Cloud shadow sets how much direct sunlight broken cloud blocks. As cover rises from 55% to 95% the deck comes to block all of it, so under a closed deck the light is even: slopes lose their bright and dark sides, and hills stop casting sun shadows. Light through the cloud sets how much of the blocked sunlight comes back as that even light. **Storm darkness** makes the deck heavy: at 0% a closed deck is a mild overcast, and as it rises the cloud base turns toward charcoal and the land, the haze over distant ground, the horizon, and the rain all darken with it, down to near night at 100%. **Storm** starts at 65%, and the other presets return it to 0%.

Full rain wets dry ground in 20 seconds. Full snow covers level ground in one minute and leaves exposed rock on steep faces. Choose **Clear** to stop precipitation and watch existing snow melt and the ground dry. **Reset ground** removes both immediately. **Snow on the ground** and **Wetness of the ground** set each outright, without waiting for the weather to bring them, and the weather carries on from there. Check **Hold the ground as it is** to keep the wetness and snow where they are whatever the weather. **Most snow on roads** caps how white the pavement gets: at 100% roads fill in with the ground, and at 0% they stay clear while snow builds up beside them. Pausing freezes the weather. Landscape saves and demo recordings retain it.

**Fireworks** run a show from a launch site on the ground, in any weather and at any hour. **Shells per minute** sets the pace, **Burst size** scales every burst, and **Burst height** sets how far above the site the shells open, in meters. **Launch from here** moves the site 350 meters (about 1,150 feet) in front of the camera and fires a shell, and **Fire one** fires a single shell from the site. Each shell climbs for about two seconds, then opens as one of six kinds: a round ball, a ball with tails, a drooping gold willow, a ring, a palm, or a crackling ball. A burst lights the land around it in its own color, hills hide the stars behind them, and road signs glint with each burst. The show follows the clock, so a saved landscape or a demo replays the same shells.

**Storm** adds lightning to heavy rain. **How often it strikes** sets the rate, and lightning needs cloud to strike from. Each bolt lands on the highest ground near where it leaves the cloud, so hilltops and ridges are hit most. While a bolt is lit the cloud around it glows, and the land and the rest of the cloud go dark against it. **Strike ahead** calls a single bolt down 1,200 meters (about three quarters of a mile) in front of the camera. A demo replays the same strikes it recorded.

The rest of the Lightning controls are under **More lightning settings** and shape the strike. **Strike lasts** stretches its flashes from 0.3 to 2 seconds. **Land and cloud darken** sets how dark everything but the lit cloud goes, and **Glow in the cloud** how brightly the cloud lights up around the bolt. **Flash lights the land** swaps the even darkening for the strike's own light: at 100% the ground facing the bolt lights up, hills and cliffs cast shadows away from it, and the rest goes dark. The car, signs, and gates are not lit by the flash. **Bolt thickness**, **Zigzag**, and **Forks** change the bolt itself: at 0% Zigzag it is a straight line, and at 0% Forks a single channel. **Reach for high ground** is how far a strike may move to find a hilltop; at 0 it lands straight below where it left the cloud. **Color** tints the bolt's glow and the lit cloud.

## Adjust the water

**Water level** raises or lowers the surface immediately, in feet. **Choppiness** controls the height and steepness of the waves the jet ski rides. At 0% the surface is calm between wakes, 100% gives the original swell, and 300% triples its height. Both controls work while paused and are included in saved landscapes.

Use **Water color** to tint the surface and underwater haze. Raise **Transparency** to see through the surface. Lower the fog density for a longer view through the water, or raise it for a murkier lake. **Fog density** runs from clear water at the left end to about 0.305 per foot at the right. Its scale is logarithmic, so the low densities of clear lakes get most of the slider's travel. **Reflectivity** controls sky and sun reflections, strongest toward the horizon. **Shore foam** controls the white fringe in the shallows. These settings take effect while riding or paused and travel with a saved landscape.

## Drive on land

Select **Drive car**, press **C**, or press left on a gamepad's D-pad to start driving. **Play → Drive → Car model** switches between the Ferrari Testarossa, Jaguar XJ220, McLaren F1, SRT Viper GTS, Ford Mustang GT and Toyota Supra A80. You can change cars mid-race and your browser remembers the selection. The sandbox checks the ground below you first, then searches nearby for a dry, gently sloping patch with room to pull away. Graded roads use the same ground surface. If you start over water or a cliff and the search finds nothing, fly closer to land and try again.

The round minimap in the lower left keeps the car's heading at the top. Press **M** or click the left stick to show or hide it. Press **N** or tap **D-pad down** to change the zoom. The speedometer in the lower right reads in mph.

Above 40 mph the chase camera moves closer to the road. On level ground its position behind the car is 2.25° lower at 80 mph and 4.5° lower from 120 mph onward. The camera looks about 10° below the horizon while parked and 5.4° below it at high speed. It rises again as you slow down. The vertical field of view opens from 60° while parked to about 70° at 30 mph, 77° at 60 mph and 86° at 120 mph. It reaches 90° at the car's 240 mph top speed.

The automatic gearbox shifts through five forward gears. A light pedal shifts earlier. Full throttle holds each gear longer, and you can hear the revs drop as the next gear engages. Sliding tires squeal on pavement. Ordinary cornering leaves the pavement clear. Wheelspin, locked wheels, and sideways slides leave progressively darker tracks as slip increases. Marks stay within half a mile of you, so you can see your braking line on the way back through a hairpin. On dry, unpaved ground, a hard launch, a skid, or nitrous throws dust from the tires touching the ground.

Hold **Shift** or **LB** for nitrous. The lime arc around the speedometer shows the charge. A full bottle gives four seconds of boost. It pulls a skid toward the steered heading and presses the tires into the road over small crests. Release the button and drive forward on the ground to recharge. A quarter mile fills an empty bottle. Boost becomes available again at 3%, about 40 feet after running dry.

**W** or the right trigger accelerates. **S** or the left trigger brakes while moving forward and reverses once the car stops. **A/D** or the left stick steer. The triggers and stick act in proportion to how far you move them. **Space** or **A** pulls the handbrake. The rear tires lock, slow the car and let the tail swing out into a turn. Release it and the car carries on the way it points. On a gamepad the right stick looks around the car; pull it back to look behind. An inward bank helps the tires carry speed through a corner. The wheels move independently over bumps. A crest you can roll over slowly can launch the car at speed. Pitch and roll slow gradually in the air, and the suspension compresses on landing. The tires can hold a steep bank, but enough sideways load or a sharp ramp can still turn the car over. During an airborne tumble, hold the left stick left or right to nudge the roll. As soon as it lands steadily on its tires, you can steer, accelerate or brake through the remaining slide. If the car comes to rest on its roof, it waits 1.5 seconds before righting itself. It uses the last stable patch if the landing spot is too steep. Shallow water slows the car as its tires sink deeper. If water reaches the engine intake during free driving, the car returns to the last dry, stable spot on its approach. During a race it returns to the course. The race clock runs through the 1.5-second restart. Press **F** to return to flight.

The inside front wheel steers farther than the outside wheel in a turn. The outside springs compress under cornering load and settle as you straighten out. An inward bank supports the turn and reduces body lean. A bank also gently pulls the rolling car toward the lower side with the steering released.

In daylight, watch the two rear light clusters. Braking lights them bright red even with the running lights on. Reversing lights a separate white lamp on each side. On the Testarossa, braking also lights the high center lamp above the grille. The brakes respond to **S** or the left trigger while the car rolls forward, **W** or the right trigger while it rolls backward, and the handbrake at any speed. The white lamps come on when **S** or the left trigger engages reverse. They stay lit while you coast backward from that maneuver or hold reverse at a standstill. While the car tumbles or lies on its roof, the tail lamps glow brightly only while you hold **S**, the left trigger or the handbrake, and the white lamps stay dark.

Press **L**, press **X** on a gamepad, or choose **Car headlights** in the panel to switch the headlights between **Auto**, **On** and **Off**. Auto lights them while the sun is below 5 degrees, and by day wherever a hill or canyon wall hides the sun from the car. It turns them off again after two seconds back in the sun, so driving along the edge of a shadow does not flicker them. When the headlights come on, the pop-up headlights open over 1.2 seconds, the front lamps glow and the tail lamps glow dimly; braking brightens them. Once the pop-up headlights rise clear of the nose, two beams light the road, the ground and the water ahead of the car; on level ground they dim with distance and fade out about 295 ft ahead. By day the beams barely show in direct sun. In a shadow, as at night, your eyes adjust to the dark over about a second, and the beams light the ground about 100 to 130 feet ahead. The deeper the shadow compared with the sunlit ground, the brighter they look. The beams pass through hills and light neither the car nor the race gates. Water shows a faint glow from them but no reflection. The headlights keep to their switch while the car tumbles or lies on its roof, and the beams point wherever the nose points. While the game is paused, changing the switch, or moving the sun past 5 degrees with the switch on Auto, opens or closes the pop-up headlights at once. Leaving the car puts the beams out. The sandbox remembers the headlight switch in this browser. Saved landscapes do not carry it.

### Drive with the F5 patrol

Under **Play → Drive**, check **F5 air patrol above 60 mph** to enable the experimental patrol. Drive above **60 mph** on an open stretch of a standalone landscape or circuit. The patrol F5 banks and changes heading twice as quickly as the player’s jet. It can climb and descend more steeply while pacing your car. Before entering, it looks for an off-camera approach with room to fly. On a road, it looks ahead along the pavement in your direction of travel. If you cut across the shoulder or catch air, it remembers that heading for up to 1.25 seconds, then follows your steering. It checks for clear terrain either way. In a narrow valley it holds a steady line until there’s room to bank out on both sides. If a ridge spans the whole turn, a patrolling F5 climbs over it and eases down past the crest. It banks in, then weaves across the road ahead, from your ten o’clock to your two o’clock and back. Watch for twin trails from the wingtips as it banks. It crosses your path about every five seconds. Brake hard or take a hairpin and it can overshoot, circle, and catch up. The chase camera stays on the road as the F5 arrives. Move the right stick to take over the view immediately. Center it to let the camera ease back.

The F5 arrives with a speed-seeker under each wing. The smoking speed-seeker darts ahead of the plane, slows, and swings wide and down behind your car. Its tail sways around a balance point near the nose, trailing smoke from the nozzle. The seeker stays locked through its approach. The seeker hangs above roof height behind your rear bumper, then dips toward it over three to four seconds. If the car rolls or comes to rest upside down, the seeker skips the hover and goes straight for the car. An ordinary jump still gives you the usual warning. Drift while the seeker is behind your bumper to flick it forward. As it breaks free, you have a tenth of a second to carry the same drift into line with the F5. The seeker can lock when its nose comes within 22° of the plane during that flick. An aimed flick carries its speed into the climb and accelerates toward the jet. On a miss, the tail also rocks up and down. The seeker passes through your driving view and bursts about 240 feet down the road, or farther to clear the F5 by roughly 105 feet. Terrain can interrupt its flight.

When the seeker locks onto the F5, the chase camera eases partway toward the seeker so you can still see the road. It lingers briefly on the flash, then eases back. A return hit wins the chase and cuts the engines. The afterburner goes dark at impact. The pilot levels the wings and carries speed into a shallow glide. Each puff of smoke briefly glows amber as the aircraft lurches forward. Between puffs the smoke cools, and the plane settles back into its glide before flaring into a belly slide. A head-on wall strike stops the slide, while a glancing hit can carry the disabled plane along the face. On water it floats, riding the waves even after it stops. The stopped plane stays until you are roughly 550 yards away and it is out of view. You can keep speeding after a win. A ground hit bursts on the surface. On a direct hit, the flash travels briefly with the car and the seeker stays lodged nose-first until just before the burst fades or the car leaves the fireball. You can drive on after landing or recovery.

On an active patrol the spent wing reloads after 10 seconds, and the pilot launches from the opposite wing on the next pass. Stay below **55 mph** for **45 continuous seconds** to end the chase.

At night, steady red on the pilot’s left, green on the right, and white aft show its heading. A red beacon flashes, and the exhausts glow under power. The car minimap marks your car with a square, the patrol plane with an upward triangle, and airborne missiles with dots. Missiles also appear as dots on the F5 minimap and radar.

## Run packages

Select **Play → Drive → Package run** to take the car. The red depot stays where the run starts. If you start on a canyon mesa, the game boards the car on a nearby dry valley floor first. Follow the lime arrow to a box beneath yellow-green smoke and drive through it to collect it. The box stops emitting smoke when collected. The puffs already in the air rise and disperse over the next nine seconds, and the arrow turns red for the return trip. Drive between the four depot posts to deliver the box and start the next pickup. You can also jump over the box or depot and score up to 26.2 ft above the site's ground level. The minimap keeps the depot marked with a red ring throughout the run and shows the current box as a lime square. Markers at its edge show which way to drive to a site beyond the map.

Every pickup must be at least one mile from the depot in a straight line. If the reachable ground offers no hidden site that far away, the run waits for a valid site. In a full-size canyon, the search looks 2.6–3.5 miles from the depot for a valley floor on the far side of a plateau. It checks that a broad stretch of rock hides the entire smoke column. Successive trips favor different branches and give the last three pickups room. In confined valleys or lower terrain, smaller ridges can hide the crate while the smoke rises above them.

Pickups need a dry, car-width route to the depot. The search tries 630 ft links, then retries at 315 ft to catch distant bends and at a finer scale near the depot. Where the height bounds establish a dry, gentle crossing, the search can skip detailed sampling. Elsewhere it checks both tire tracks and the center every 6.6 ft. If there is no reachable cover, drive to another position to search again. Editing the terrain or changing the water level triggers a fresh route check.

The smoke rises about 361 ft. The HUD shows yards to the pickup or depot and keeps a delivery count until you choose **End package run** or leave the car. Ending the run restores checkpoint navigation on a course.

## Ride the water

Select **Watercraft**, press **B**, or press right on a gamepad's D-pad to find nearby water deep enough for the craft. Use **W/S** or the triggers for throttle and reverse, and **A/D** or the left stick to steer. The right stick looks around the craft. The speedometer in the lower right shows your speed in mph. Hold full throttle on open water to pass 90 mph. The craft responds to the same large waves shown by the renderer and leaves local wake disturbances.

Select **Return to flight**, or press **F**, to explore and edit again. The craft is an arcade physics demonstration, not a complete racing game.

## Race through gates

Press **Place gates** under **Play → Race** to build a course in free flight. Click the ground to place a gate. It faces the way the camera looks, so you pass through it traveling that way. Where you click decides the kind of gate:

- On water, an inflatable arch for the jet ski, 29.2 ft wide and 11.8 ft high inside. It floats and rises and falls with the waves.
- On land with **Height above ground** at 0, a gantry on two solid posts for the car, 43.6 ft wide and 10.2 ft high inside. The car collides with the posts. On a slope the gantry stands on the higher ground across its span, so the board stays clear of the hill; each post reaches down into the ground under it, and the opening reaches down to the lower side. Shaping the ground under a gate afterward fits the gate to it again.
- On land with a height above 0, a banner for the F5 that hangs that many feet above the ground. Fly through the space below it, 131 ft wide and 28.9 ft high. The F5 starts at least 246 ft above the ground, so a height of 233 ft puts the opening in its path.

**Opening width** and **Opening height** size the next gate you place; 0 keeps the kind's own size. Road and water gates open up to 197 ft wide and 131 ft high, and air gates up to 984 by 492 feet. The road gate’s posts move to the sides of the opening. The board above them centers the lettering between two checker bands. On narrow gates the letters shrink proportionally so the checks remain visible. The arch stretches, at most twice as much one way as the other, so a wide arch must also be tall. A size beyond a kind's range takes the nearest one it allows, and the message says so. The note under the two fields lists each kind's range and own size.

The F5 keeps at least 26.2 ft above the ground and the water, so it flies under a road gate's board only when the opening is at least 29.5 ft high. When the vehicle you are in cannot reach the next gate's opening, such as the F5 at a road gate of its own size, the car at a gate on the water, or the jet ski at a gate on land, the race line says so, and for the F5 gives the opening height it needs. The car passes through an air gate whose opening starts up to 1.6 feet above the ground, and the jet ski one up to 9.8 ft above the water.

**Gate role** chooses what a click does. A course has one start gate and one finish gate, and placing another moves it. A finish gate placed within one gate width of the start gate is not added; the start gate becomes a start / finish gate instead. Checkpoints are numbered in the order you place them, up to 32. A gate that would overlap another gate is refused. **Remove** takes away the gate you click on or beside, and the checkpoints after it move up a number. **Clear gates** removes every gate.

**Laps** belongs to the start gate. Choose 1–20 or **∞ · Endless** on a course that finishes at its start gate. Each lap then passes the checkpoints in order and returns through the start gate, which reads START / FINISH. A course with a finish gate runs once, from the start gate through the checkpoints to the finish gate. The note under **Laps** says which of the two the course you have built does.

Drive, ride or fly through the start gate to start the clock; you do not need to stop first. Pass each gate in order and in its direction. In the car, jumping over a road gate counts when you cross between its posts. The race ignores every other crossing. A course without a finish gate ends each lap back at the start gate, and the lap counts only once you have been at least three half widths of that gate's frame away from it since you last passed through it: 75.5 ft from a road gate, 59.1 ft from a water gate or 223 ft from an air gate at their own sizes. Rocking back and forth through the start gate, or through it and a checkpoint just clear of it, counts no lap. The line under the status message shows the time, the lap, the next gate and its distance in yards, the last split and the best time. The sandbox keeps your best time for each course until you reload the page. **Back + Y**, **R**, or **Restart race** returns your vehicle to the grid facing the start gate. Your best time stays on record. The clock starts on the next forward crossing. In the car or watercraft, **Y** alone resets a finished race. Pausing stops the clock. Leaving the vehicle, boarding again, reaching the map edge or changing the course stops the race.

The chase camera never passes through a gate. Behind a vehicle that goes through the opening, it lowers itself under the board, banner or arch and rises again once past, keeping clear of the posts and legs, at whatever size the gate is. The car's camera starts lowering 32.8 ft before a gate, the jet ski's 26.2 ft and the F5's 197 ft. Behind a vehicle that goes over a gate, the camera passes over it too, and when the F5 climbs away before it reaches a gate, as it does looping up in front of one, the camera lets that gate go and follows the jet up. When the look stick swings the camera into a post, the camera stays on its side of the post, or goes round the post's face when the stick swings it farther across.

**Save file** stores the gates and their sizes with the landscape, and **Load file** brings them back. Gates in files saved before gates had sizes load at their kinds' own sizes. **Generate** starts the new landscape without gates.

The chase camera keeps at least 1.6 feet above the road while it dodges a gate, including on banks and crests.

The overhead arrow shows its underside. Straight ahead points down the screen, a U-turn points up, and the end nearest you appears larger. During a race it turns amber and points to the nearest point along the next opening. It holds its direction within 4.9 ft and turns smoothly toward the following gate. The minimap marks the gate’s center. Crossing the finish clears the arrow, checkpoint marker and route overlay. Your final time pulses three times, then stays steady until the readout clears four seconds after the finish. With reduced motion enabled, the time stays steady throughout. Crossing the start again brings them back.

During a road race, click the right stick if you leave the road. Right-stick recovery and a flooded engine both return the car to a dry, safe point on the current leg, facing forward with at least 32.8 ft of road before the next checkpoint. If that leg is submerged, recovery works back from the last gate you passed. On a course built with gates alone, a flooded car restarts on a cleared gate’s approach. You keep your splits, and the clock runs through the 1.5-second restart.

### Read roadside warnings

Yellow chevrons mark paved bends that turn at least 30° with a radius of 300 ft or less. Their faces measure about 13 by 16 ft. The signs stand about six yards apart along the outside shoulder and point into the bend for forward traffic. At night the faces and the printed checkpoint banners reflect the car’s headlights back toward the driver. You can drive straight through the signs and their posts.

On journeys and paved circuits, reflective yellow diamonds stand about 400 driving feet before a hazard. Their faces are about 17 ft across. The arrow shows the first turn you’ll take. A single bend gets a curve or hairpin sign. Two close, opposite bends get a swerve sign, or a kink sign if both are sharp. Compatible warnings within 100 driving feet on the same approach share a pole. Each pole carries at most one turn symbol, which can be paired with a merge, hill or dip warning. Read the diamonds from top to bottom in the order you’ll reach the hazards. One diamond covers repeated warnings that fall within the same approach. If the next turn needs a different sign, it appears just after the first bend. At a highway merge, each incoming road shows which side the other road joins from.

Hill and dip signs mark places where the road falls away fast enough for the car to catch air above 100 mph. A hill sign means you climb into the crest. A dip sign means the road drops away from a level or downhill approach. On closed circuits, advance warnings can appear before the start line for a hazard just beyond it.

### Drive between landscapes

Open **Landscape Lab → Roads → Journey** to edit a **Multi-stage network**. For a shorter drive, **One destination** builds a single road between two landscapes. **Two destinations** splits the highway into a left and a right branch. The north-up map shows the terrain on both sides of the junction at the selected landscape width. **Preview roads** surveys the contours and overlays the proposed highway in gold. Switching stages or leaving the tab cancels an unfinished preview.

In free flight, choose **Build and drive**. This builds every stage, including both approaches to a shared destination. The progress bar counts completed stages and names the one under construction. Once all stages are ready, you start at the western edge. Each map defaults to 10.2 miles per side. Choose 20.4 or 40.7 miles for longer stretches between forks. Between maps, a separate 2.55-mile stretch shares a common sea level. Valley floors, cliff widths, and ridge profiles change gradually through the fork. Patches of each landscape’s surface materials mingle across the transition. After building, select a map under **Inspect stage**. **Drive from west edge** starts you on that map’s western road. On stages with two exits, **Drive from fork** starts you just before the split. To drive a shorter stretch, select a **Checkpoint** and choose **Jump to checkpoint**. The car starts facing forward about 130 ft before that timing gantry. The list includes the start, quarter marks and finish where they exist in the selected square.

A checkered **START** banner spans the road just ahead of the first spawn. At each final destination, a checkered banner reads **FINISH** from both directions. Bunches of colored balloons mark the two corners of the finish gantry. The cul-de-sac reaches the driving boundary on open ground. A steep face in the proposed pavement keeps the turnaround inland. Cross the banner to start a 24-second fireworks display. Shells rise straight up or at an angle, in uneven volleys across the visible arc beyond the boundary. The car brakes in the cul-de-sac while the camera looks up at the fireworks. Driving controls return four seconds after crossing the banner. The right stick lets you look around throughout the stop.

Automatically generated journeys and circuits add gentle S-bends where the road would otherwise run straight for more than three miles. The bends narrow or turn inland where a wider sweep would enter water or require a deep cut.

The road survey checks which valleys and passes lead across each landscape before choosing the fork and the exit. On steep ground it tries a longer traverse along the hillside, measuring the cut or fill at the center and both edges of the pavement. It keeps the detour when it reduces earthworks and clears the rest of the road. For separate destinations, the survey works back from both exits and compares junction locations along the approach. The roads can split earlier to reach different passes. Once the lanes separate, each branch follows a continuous route to its own destination. It weighs steep climbs, water crossings, and the slope across the pavement against extra mileage. Within each full square it looks for a reachable overlook. The car minimap shows the highway and both fork arms in gold, with a white diamond at the selected overlook. If you leave the highway, click the right stick to return to the nearest safe pavement facing along the route. Controls return after 1.5 seconds. Mountain crossings can still require earthworks.

In a multi-stage network, **Inspect stage** groups the landscapes into successive layers. Each layer thumbnail shows the pavement within that square. Select a stage or click a destination pin on the larger map to inspect its landscape and outgoing roads. In **Journey layers**, click a landscape thumbnail to inspect its junction and edit the stage. The highlighted name marks your location as you drive. The dashed outlines mark the named landscape squares. Built roads appear on neighboring stage maps as soon as you open them. **Preview onward roads** surveys the rest of a junction you have yet to reach. Opening a completed junction uses its existing road curves. The current stage shows the built roads, including edits.

**Add layer** extends every stage in the last row. Each stage forks to two neighbors in the new row. The right exit of one stage shares a landscape with the left exit of the next. Taking left then right brings you to the same map as right then left. Each new layer adds one more landscape than the previous one, and **Undo route edit** removes the entire addition in one step.

Set **Stage landscape** and choose its exits. Choose **+ New stage…** to extend the route. To make two routes rejoin, select the same destination stage from each of the two origins. On the shared stage, **Rejoin from** shows a map for each origin. Select either map to inspect its approach. **End route here** makes a stage a final destination. The inspector also lets you rename or remove the selected stage. If a stage becomes disconnected, reconnect or remove it before building. **Route text** accepts the same plan syntax as saved journeys.

```text
A rolling-prairie -> B,C
B canyon -> E,F
C mountain -> F,G
E limestone
F river-valley -> H
G coast
H rolling-prairie
```

A forks toward B or C. B and C each have an exit to F, so their roads rejoin in the same River Valley landscape. When both approaches reach the same stretch of ground early, the planner moves the merge there and keeps a single highway for the rest of the stage. From F, one highway continues to H. A row without exits is a destination where the journey ends. Add named squares to extend the drive. On A → C → F, C appears on both junction maps. You cross C once. As you drive, the game loads the prepared pavement for the next junction and carries your position and speed across the map boundary. Save files keep the network and the active stretch of highway.

After building a journey, choose **Watch journey driver** in the Journey tab or pause menu. The CPU takes the wheel of your car on the highway. From free flight or when inspecting a different stage, it starts at that stage’s west entrance. It cuts across open bends within the painted road and can tap the handbrake more than once through a long turn. When its nose lines up with the exit, it catches the slide with nitrous. It can reach 240 mph on clear straights and brakes for tight bends and crests. It picks an available exit at each fork, follows the joined pavement through stage changes, and parks before the end of the highway. Choose **Take the wheel** to resume driving in place.

Overhead signs mark one-quarter, one-half and three-quarters of the road through each landscape. Each mileage sign appears as a green dot on the vehicle minimap. Drive beneath one to see **CHECKPOINT** and the elapsed journey time at the top center of the screen. The finish banner shows **FINISH** and your total time. The start banner starts the clock. A drive begun at a fork is timed from departure. The signs give the driving distance to the next surveyed junction, or to the end of the stage when there is no junction ahead in the surveyed road. Half a mile before a fork, a gantry carries both lane-exit signs. Red **WRONG WAY** signs face reverse traffic roughly every three driving miles on paved routes. The backs of mileage and exit gantries count toward that spacing. Roadside signs fill the gaps, including around circuit laps. The yellow fork sign stands between the two roads, just beyond the point where their pavement separates.

Return to free flight to reshape the highway with the road editor. Edits to a shared endpoint move the adjoining roads together. Use **Landscape → Save file** to keep the terrain, roads and forks together.

### Generate a circuit

In free flight, open **Roads → Circuit**. Choose **Race laps** (1–20 or **∞ · Endless**) for both the player and the CPU racer. Set **Minimum feature height difference** to a positive value to circle high ground or a negative value to circle a lake below the road. For example, **+656 ft** in the default Canyon looks for a feature whose high point rises at least 656 ft above the road. **−197 ft** in the default Mountain Ridges looks for a road at least 197 ft above a lake at the current water level.

Leave **Start elevation** blank to put the start near the camera, or enter an absolute terrain elevation to put it on a straight near that height. A start near the camera stands on the closest stretch with room for its gate, clear of sharp corners. **Elevation tolerance** sets how close it must be and defaults to 1.64 ft. This sets the height of the start station. The rest of the road follows the route's natural elevation. Select **Find circuit near camera** to preview a match. Large height differences favor a regional search that follows connected corridors and places waypoints after junctions where possible. Checkpoint gates are spread evenly around the lap. A gate that would fall beside a sharp corner moves up to 210 ft along the road, so both posts stand at the pavement's edge and neither blocks the next leg.

**Minimum lap length** sets the shortest lap in miles. **Minimum feature area** sets the smallest hill, plateau, or lake to circle in acres. Each field shows the first search’s default and lists the fallback below it. Clear an entry to restore automatic selection. For example, a regional plateau search normally requires a 1.86 mi lap and about 198 enclosed acres. A regional lake search normally requires 1.12 mi and about 44 acres.

**Grade preference** is the extra travel cost the planner assigns to a 20% slope. The default is 32%. Increase it to favor longer, gentler routes. **Minimum turn radius** defaults to 19.7 ft. A larger radius rounds the corners farther back and rejects bends that are still too tight.

To cross water, turn on **Allow causeways** before finding the circuit. The search favors dry ground and can raise a paved embankment over water up to **Maximum causeway depth**, which defaults to 98.4 ft. It checks both road edges against the highest configured waves. In **Arctic Meltwater**, keep the preset water level, leave **Start elevation** blank, and choose **Apply dry course** to drive the raised crossings.

The preview shows the route and gate positions. Each circuit section has a collapsible road layer containing its fitted curves. To adjust part of a bend, choose **Place points** and click the curve to add a control point. To lay out your own course, place three or more points in **Roads** and choose **Close loop and create circuit**. A regional course grades a 118 ft road on application. It rounds off short crests and eases the grade through tight bends while carrying natural banks into the turns. The shoulders blend into the surrounding terrain. The road is one terrain edit that **Undo** can remove. Choose **Apply dry course** for the car, or **Apply flooded course** if the loop can hold enough water for the jet ski. On a paved dry circuit, the start/finish and checkpoint posts sit 2.5 ft outside each edge of the pavement. The vertical clearance is 20 ft. Both variants use the same route and checkpoint order. Applying a variant replaces the current gates, sets its water level and moves the camera just before the start. Board the vehicle there and follow the line on the minimap. The amber blip marks the next gate.

To watch a demonstration, apply a dry circuit and choose **Watch CPU racer** in the Road editor or pause menu from free flight. The CPU uses the width of the painted pavement to cut a smoother line through each bend. Where several bends share a straight strip of asphalt, it holds one heading through them. Narrow pavement, painted interruptions, and gate posts limit how far it can cut. The chase camera follows as it takes bends the way a fast player does. It locks the rear wheels and steers in, which swings the nose toward the exit. It adds nitrous while the tail is out, which pulls the car round after its nose while it keeps its speed. It holds that slide through a tight bend and repeats short ones round a long curve. This carries it through most bends far faster than the tires alone could, so it brakes only for the tightest, and it plans less of a slide on narrow pavement. It crosses a crest at full speed where the road beyond is straight enough to land on. Where a bend or a braking zone follows, it slows enough to stay on the road, or holds the boost over the crest to press the tires down. It keeps enough of the bottle for the bends ahead and spends the rest on open straights. Where a road turns sharper than the car can steer, it rounds the corner as far as the pavement allows and slows for the rest. If it is ever left facing the wrong way, it slows right down and turns back to its line. It runs the configured laps and records its own times. Choose **Restart race** to watch another run or **Stop CPU demo** to return to flight.

Generated and hand-drawn circuits have up to 11 physical gates per lap, including start/finish, with at least 150 ft of road between them. Drive through the numbered gates in order. The top-right clock shows total race time. It moves left with the speedometer when the Lab opens beside the road. Beneath it, the smaller text shows your current lap and the scheduled lap count. Endless circuits show just the current lap. On a journey, the clock shows elapsed time across stages.

At a numbered gate, **CHECKPOINT** and your current lap time wipe in below the arrow. The time flashes twice, then stays visible until four seconds after the crossing. At the lap line, **LAP #2**, for example, shows the time you took to complete lap 2. When you enter the last lap, **FINAL LAP** wipes in beneath the time and both lines flash and linger together. Crossing the line at the end of the race shows **FINISH** with your total time. Between gates, the arrow guides you through unmarked openings. Each spans the pavement or the width of a water arch. The arrow points to the closest point across the opening, so you can stay in your lane as you pass.

Longer laps get more waypoints per mile, down to a target spacing of 200 ft. Waypoints always leave at least 100 ft to the next waypoint or gate, including across the lap line. If you leave the racing line, the arrow picks up the route near you when you rejoin.

Landscape files save the applied variant and both available water levels, so you can switch variants after loading. Run the search again after changing the terrain.

## Use a gamepad

The sandbox reads gamepads that the browser maps to the standard layout, such as Xbox and PlayStation controllers. Browsers report a pad only after you press one of its buttons with the page open. Outside the F5, the D-pad chooses your vehicle: up for the jet, left for the car, right for the watercraft and down for free flight. **Start** pauses, **Back + Y** resets a race and **X** switches the car headlights or fires the F5’s Vulcan. The gamepad keeps working while a panel control has focus, and stops while the page is in the background.

## Pause menu

Press **Escape**, press **Start** on a gamepad, or choose **Pause menu** in the Lab’s **Settings** area to open the pause menu. The world freezes and the Lab stays as you left it. Editing a Lab control returns you to the editor with the world still paused. Choose **Resume**, or press Escape, Start or **B** again, to carry on. Choose **Screenshot view** to hide the pause menu and Landscape Lab. The scene stays frozen with its usual HUD, including vehicle instruments and race guidance. Take a screenshot with your usual shortcut. Press **Escape** or **B**, or tap the scene, to return to the pause menu. **Start** resumes play directly.

The menu also offers these actions:

- In free flight: **Drive car**, **Watercraft**, **Fly F5** and **Package run**. In a vehicle: **Return to flight**, plus **Restart race** during a race, and **Balloon practice** and **Reset balloons** in the F5.
- **Controls** lists the buttons for what you are doing, drawn for the keyboard or gamepad you used last.
- In **Audio**, choosing a song from the Landscape Lab playlist starts it while the menu is open. The next song follows it in playlist order. **Off** pauses the soundtrack. The menu and the Lab share your saved volume and playback choice. The **Master** level controls the music, engine, tires and projectile bursts together. The direct burst sounds with the flash. In **Landscape Lab → Explore**, enable **Delay direct burst sound by distance** to hear it travel at the speed of sound. The browser remembers this choice. In a canyon, nearby walls can send back up to three darker echoes. Their timing and stereo direction depend on the burst location and the camera. The car’s exhaust repeats the same pressure pulse through a short resonant pipe, following engine RPM.
- **Settings** sets the car headlights, jet handling, pitch direction, flight speed in knots and **Grass detail**. Grass, rice and heath stand up from the ground near you on landscapes that grow them. It reaches about 360 ft at the default surface quality and grows up to the edge of a road's pavement. On a journey each landscape brings its own grass, and the grasses merge where the landscapes meet. **High** traces each blade more finely, **Low** costs less and **Off** leaves the ground flat. Your choice is remembered in this browser.
- **Landscape Lab** closes the menu and opens the editor with the world still frozen.
- **Quit to examples** asks first, because unsaved landscape edits are lost.

Use the arrow keys or **W/S**, the D-pad or the left stick to move, and **Enter**, **Space** or **A** to choose. You can also click or tap a row.

### Record and replay a demo

Choose **Pause → Demos → Record run** to start at your current position, even partway through a drive or flight. Choose **Stop recording**, then **Play last demo**. **Landscape Lab → Play → Demos** has the same controls, plus **Save demo** and **Open demo** for sharing a `terrain-demo.json` file. Save a take before starting another one or leaving the page.

The demo includes the landscape, camera and vehicle motion, race progress and delivery markers. The engine interpolates between recorded poses during playback. Time spent in the pause menu adds no recording time. During playback, **Escape** or **Start** opens the playback menu. Resume from that frame or choose **Stop playback**. When the demo ends, your original session is waiting, paused where you left it.

To redo a section, open **Landscape Lab → Play → Demos**. Drag **Timeline** or enter a **Time in seconds** to hold the view there. **Previous frame** and **Next frame** step between recorded samples. The five-second buttons move farther through the run.

Choose **Take control & record** to drive or fly from the recorded sample at or immediately before the selected time. The new take includes everything up to that frame and records your new ending. After stopping, **Save demo** downloads the whole edited run. **Switch takes** returns you to the previous version. Save any versions you want to keep before branching again or closing the page.

## Freeze and save

**P** freezes waves, the moving sun, and vehicle motion without opening the menu. Camera movement and authoring remain available. Once terrain preparation settles, an unchanged paused view stops submitting rendered frames.

**Save file** downloads a JSON document containing the landscape recipe, committed edits, environment controls, camera and race gates. **Load file** opens a file picker. Files are local to your device; the sandbox does not upload them.

## Choose detail

**Rendering detail** under **Settings** offers Economical, Balanced, and Detailed, which adjust terrain mesh density. They do not change collision heights or saved terrain. Check **Show diagnostics** under **Settings** to add renderer statistics below the status line: rendered patches, mesh memory, generation time, and render submission time. This browser remembers the choice. Render submission measures how long the application spends issuing the scene and presenting it. The interval between draws includes the rest of the frame and any idle time. During continuous animation, 16.7 ms between draws corresponds to 60 frames per second.

The sandbox gives terrain generation an eight-millisecond work budget while the view is stationary and reduces it to two milliseconds while flying, looking, or driving. Work stops when the requested terrain is ready; this budget does not make settled paused views redraw.

The first target is a desktop with hardware-accelerated WebGL2. Terrain and shaders also run with software WebGL, but comparable frame rates are not expected.
