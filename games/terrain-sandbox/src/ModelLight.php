<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\{Atmosphere, Camera};

/**
 * Lighting that is the same for every model drawn in one frame, worked out once.
 *
 * Each car used to ask the atmosphere for its whole state, and for the sunlight reaching its own height, every
 * time it was drawn. With six cars on the road that was six times the work for answers that barely differ.
 */
final class ModelLight
{
	/** The atmosphere's uniforms for this frame. */
	public readonly array $environment;
	/** Sunlight by height, in steps of 10 meters. */
	private array $sunlight = [];
	/** The last view matrix worked out, and what it was worked out for. */
	private array $view = [];

	public function __construct(private Atmosphere $sky) { $this->environment = $sky->uniforms(); }

	/** Sunlight left after the air above a height, as red, green and blue. Heights within 10 meters share an answer. */
	public function sunlight(float $altitude): array
	{
		$step = (int)round($altitude / 10.);

		return $this->sunlight[$step] ??= $this->sky->transmittance(10. * $step, $this->environment['sunDirection'][1], 8);
	}

	/** The camera's view and projection for a picture of this size. */
	public function viewProjection(Camera $camera, int $width, int $height): array
	{
		if(($this->view[0] ?? null) !== $camera || $this->view[1] !== $width || $this->view[2] !== $height)
			$this->view = [$camera, $width, $height, $camera->viewProjection($width, $height)];

		return $this->view[3];
	}
}
