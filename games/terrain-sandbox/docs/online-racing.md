# Race another driver

Choose **Online racing** under **Play → Race**, on the pause menu's **Race** page, or **Multiplayer** on the front menu, and sign in with Matrix. The lobby holds live races and the chat. **Solo & ghosts**, beside **Start a race**, opens **Solo & ghost races** in a dialog with three parts: your last drive, **Record a challenge**, and **Race a ghost**. The dialog closes when a drive starts and comes back with its result.

## Race live

Sign in with Matrix. **Start a race** invites anyone in the room. **Challenge** invites a particular driver. Either one first asks what to race:

- **Length** is a single race, a best of 3 or a best of 5.
- Each race has its own circuit: one of the circuits the game comes with, or **The circuit I have open**, which is sent to the other driver.
- **Laps on packaged circuits** sets every packaged circuit to 1, 2, 3 or 5 laps, or leaves each at the laps it was saved with. The circuit you have open races over its own laps.

You can preview a race's first course before joining. A race started by a version of the game with different race physics, or one that names a circuit your version lacks, is listed with the reason and cannot be joined. Reloading both games fixes the first.

Before the first race each driver chooses a car. The host's choice shows on the left and the guest's on the right, each turning in its own paint and tint. Left and right change your car and confirm says you are ready. The screen closes once both drivers are ready, or after 20 seconds, while the course loads and the two browsers connect behind it. Each driver keeps that car for the whole match, and the other driver sees it.

The countdown starts once both drivers have chosen and stand on the grid. Drive with the ordinary car controls. The host starts in the left lane and the guest in the right, level with each other, and the cars pass through each other. Checkpoints, road recovery and penalties use the same rules on both machines.

Once one driver finishes, the other has 30 seconds to finish too. **SUDDEN DEATH** and the seconds left show at the top of both screens. A driver who runs out of time, or whose car cannot recover, has not finished and loses that race to a driver who did. Each driver's time is counted from their own start, so a late start costs nothing.

In a match the next race loads by itself once both results are checked. The bar shows which race you are on and the score, with your wins first. The match ends as soon as one driver has won more than half the races: two of three, or three of five. A drawn race gives neither driver a win. The result lists every race with both times. **Rematch** invites the same driver to the same match.

**Watch** opens a seat as a spectator. A brief network interruption lets both browsers reconnect and fill in missing inputs. Closing the driving page mid-race counts as not finishing that race; the match goes on from the next one. A completed drive is sent again after a reload when browser storage is available.

## Leave a ghost for later

**Record a challenge** shows the circuit before you start: its relief, its route, and chips for its laps, length, sun and weather. **Circuit** offers the circuit you have open or any of the game's own. **Laps** keeps the circuit's own, or sets 1, 2, 3, 5 or 10; an endless circuit has no laps of its own and starts at 3. With no circuit open, the game's own are offered. Choose **Record a challenge** and finish the course. **Save recorded run** downloads the course and driving inputs together. **Post my ghost** publishes them to the room. Once the upload finishes, the author can close the game.

**Race a ghost** lists the room's ghosts by circuit, time and driver. Choosing one shows its route and who drove it. **Race ghost** replays the recorded drive through the car physics and then puts both cars on the grid, yours in the lane beside the ghost's. **Copy link** copies a link that opens this ghost. The clock shows how your checkpoint times compare. A faster finish unlocks **Post my ghost**. Each reply keeps a link to the run it beat. Drivers who beat the same record can both publish. If the homeserver removes the uploaded media, **Restore missing media** accepts an exact saved copy.

**Stop checking** drops the replay of a long recording. **Open saved run** imports a competitive recording for verification. Ordinary sandbox demos, including branched recordings, remain available in the demo player. A verified result establishes that the recorded inputs drove a car through the required gates.

## Connect a room

The default race room is `#cruisin-php:matrix.org`. A room administrator can add it to the Phonics discovery Space. Hosts can point the terrain sandbox's Matrix configuration at their own room. Local recording and saving work without a Matrix account.

## Keep published races replayable

A race is replayed from its inputs, so every build must drive a recorded race exactly as the build that recorded it did. `CircuitTrial::simulator()` identifies a build's race physics: a digest of the car, course and terrain sources, the gate shapes and a revision number. Builds with different digests refuse each other's races unless `CircuitOnline` lists them as the same physics.

`tests/races` holds races recorded on real circuits, with a tumble and recoveries. `tests/online-table.php` replays them in native PHP and `tests/browser/terrain-race.spec.mjs` replays them in the browser. Both must reach the recorded finish tick.

- A change to a digested file changes the digest even when the physics is the same. If the recorded races still replay, add the new digest to `CircuitOnline::GYRO_BUILDS`.
- A change that fails the recorded races changed the physics. It needs its own compatibility entry in `CircuitOnline`, and new recordings from `scripts/record-terrain-race.php`.
- A change outside the digested files that fails the recorded races also needs `CircuitTrial::REVISION` raised, so that builds either side of it stop accepting each other.
