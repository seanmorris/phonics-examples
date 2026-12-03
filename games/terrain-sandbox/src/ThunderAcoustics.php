<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Camera;

/**
 * Thunder for each lightning strike, once, shaped by how far off the strike is.
 *
 * One recording is cut in two: the strike itself, and the echoes that roll on after it. A close strike plays the
 * strike and then the echoes. A distant one plays only the echoes. In between the strike fades and loses its top
 * end, as the air takes the high sound first. The sound arrives after the flash, about 3 seconds a kilometer.
 */
final class ThunderAcoustics
{
	/** How fast sound travels, in meters a second. */
	private const SOUND = 343.;
	/** Strikes already sounded, by name, with the scene time each was heard of. */
	private array $heard = [];

	/**
	 * Tell how distance shapes a strike's thunder.
	 *
	 * @param float $meters How far the listener is from the bolt.
	 * @param array $controls The weather's controls.
	 * @return array{0:float,1:float,2:float,3:float} The strike's level, the echoes' level, the frequency in hertz
	 * above which the sound is filtered away, and the strike's share from 0 to 1.
	 */
	public static function shape(float $meters, array $controls): array
	{
		$within = max(1., $controls['thunderStrike']);
		// The strike is whole up close and gone by the distance set; only the echoes carry farther.
		$t = min(1., max(0., ($meters - .35 * $within) / (.65 * $within)));
		$strike = 1. - $t * $t * (3. - 2. * $t);
		// Louder near, never silent: half as loud at the distance set, a third at twice that.
		$level = $controls['thunder'] / 100. / (1. + $meters / max(1., $controls['thunderCarry']));
		// Air takes the top end first: wide open close by, a low rumble far off.
		$cutoff = max(160., 16000. / (1. + ($meters / max(1., $controls['thunderMuffle'])) ** 1.6));

		return [$level * $strike, $level * $controls['thunderRoll'] / 100. * (1.35 - .35 * $strike), $cutoff, $strike];
	}

	/**
	 * Sound the thunder of any strike that has just begun.
	 *
	 * @param array $strikes Strikes lit this frame from Scene::strikes(): a name, the landing point and the top each.
	 * @param Camera $ear The listener.
	 * @param array $controls The weather's controls.
	 * @param mixed $play The page's thunder player: the seconds until the sound arrives, the strike's level, the
	 * echoes' level, the filter's frequency, the bass lift in decibels, the direction from -1 at the left ear to 1 at
	 * the right, and the strike's share.
	 * @param float $time Scene time in seconds.
	 * @return void No value.
	 */
	public function frame(array $strikes, Camera $ear, array $controls, mixed $play, float $time): void
	{
		foreach($this->heard as $id => $at) if(abs($time - $at) > 30.) unset($this->heard[$id]);

		if(!$strikes || $controls['thunder'] <= 0) return;

		$right = $ear->basis()[1];

		foreach($strikes as [$id, $land, $top])
		{
			if(isset($this->heard[$id])) continue;

			$this->heard[$id] = $time;
			// The whole bolt sounds at once, and what is heard first comes from the part of it nearest the ear: the
			// foot for a listener on the ground, higher up for one in the air.
			$bolt = [$top[0] - $land[0], $top[1] - $land[1], $top[2] - $land[2]];
			$from = [$ear->position[0] - $land[0], $ear->position[1] - $land[1], $ear->position[2] - $land[2]];
			$length = $bolt[0] ** 2 + $bolt[1] ** 2 + $bolt[2] ** 2;
			$along = $length > 0. ? max(0., min(1., ($from[0] * $bolt[0] + $from[1] * $bolt[1] + $from[2] * $bolt[2]) / $length)) : 0.;
			$x = $along * $bolt[0] - $from[0];
			$y = $along * $bolt[1] - $from[1];
			$z = $along * $bolt[2] - $from[2];
			$meters = sqrt($x * $x + $y * $y + $z * $z);
			[$strike, $roll, $cutoff, $share] = self::shape($meters, $controls);

			if($strike + $roll < .004) continue;

			$bearing = $meters > .001 ? max(-1., min(1., ($right[0] * $x + $right[1] * $y + $right[2] * $z) / $meters)) : 0.;
			$play($meters / self::SOUND, $strike, $roll, $cutoff, (float)$controls['thunderBass'], $bearing, $share);
		}
	}
}
