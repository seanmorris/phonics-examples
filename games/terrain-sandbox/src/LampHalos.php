<?php
declare(strict_types=1);
namespace TerrainSandbox;

use Phonics\Render\Program;
use TerrainPhonics\Camera;

/**
 * The glow that fog spreads round a car's lit tail lamps.
 *
 * Fog scatters a lamp's light on its way to the eye, so the lamp is seen inside a soft red halo. The more fog lies
 * between, the wider the halo, until there is enough to hide the lamp altogether. In clear air there is none. Each
 * halo is one flat patch facing the eye, added to the finished picture.
 */
final class LampHalos
{
	/** Bytes that describe one halo. */
	private const STRIDE = 20;
	/** Where a tail lamp sits on a car: meters behind its middle, either side of its center line, and above its middle. */
	private const BEHIND = 2.1, ASIDE = .62, ABOVE = .17;

	private ?Program $program = null;
	private array $vao = [], $buffers = [];

	/**
	 * Tell how much light the haze layers stop for each meter crossed at one height.
	 *
	 * @param array $layers The atmosphere's layers: each one's 'bottom' and 'top' in meters, its 'density' as the
	 * light stopped a kilometer, and whether it is 'enabled'.
	 * @param float $height Meters above sea level.
	 * @return float The share of light stopped a meter.
	 */
	public static function fog(array $layers, float $height): float
	{
		$stopped = 0.;

		foreach($layers as $row)
		if(($row['enabled'] ?? true) && $height > $row['bottom'] && $height < $row['top']) $stopped += $row['density'] / 1000.;

		return $stopped;
	}

	/**
	 * Describe the halo round each lit tail lamp.
	 *
	 * @param array $cars Car poses as Car::state() gives them, each with its 'lamps' levels.
	 * @param array $eye The eye's position in meters.
	 * @param array $layers The atmosphere's layers, as fog() reads them.
	 * @param float $night How far night has fallen, from 0 to 1.
	 * @param float $strength The halos' strength: 1 for the usual look.
	 * @return string For each halo, its place from the eye in meters, its radius in meters and its brightness.
	 */
	public static function lamps(array $cars, array $eye, array $layers, float $night, float $strength): string
	{
		$bytes = '';

		if($strength <= 0. || !$layers) return $bytes;

		foreach($cars as $pose)
		{
			// The tail lamps glow dimly with the headlights on and brightly under braking.
			$lit = max($pose['lamps']['brake'] ?? 0., .5 * ($pose['lamps']['headlamps'] ?? 0.));
			$stopped = self::fog($layers, $pose['y']);

			if($lit <= .01 || $stopped <= 0.) continue;

			$sin = sin($pose['yaw']);
			$cos = cos($pose['yaw']);

			foreach([-self::ASIDE, self::ASIDE] as $side)
			{
				$x = $pose['x'] - self::BEHIND * $sin + $side * $cos - $eye[0];
				$y = $pose['y'] + self::ABOVE - $eye[1];
				$z = $pose['z'] - self::BEHIND * $cos - $side * $sin - $eye[2];
				$far = sqrt($x * $x + $y * $y + $z * $z);
				$fog = $stopped * $far;
				$spread = 1. - exp(-$fog);
				// The lamps face backward, so their glow is seen from behind the car and not from ahead of it.
				$facing = max(0., min(1., .3 + 2. * ($sin * $x + $cos * $z) / max($far, 1.)));
				$glow = $strength * $lit * $facing * $spread * exp(-.7 * $fog) * (.35 + .65 * $night);

				if($glow < .004) continue;

				$bytes .= pack('g*', $x, $y, $z, .35 + 2.4 * $spread, $glow);
			}
		}

		return $bytes;
	}

	/**
	 * Add the halos to the finished picture.
	 *
	 * @param string $halos What lamps() returned.
	 * @param Camera $camera The eye.
	 * @param int $width Width of the picture in pixels.
	 * @param int $height Height of the picture in pixels.
	 * @return void No value.
	 */
	public function draw(string $halos, Camera $camera, int $width, int $height): void
	{
		if($halos === '') return;

		if(!$this->program)
		{
			$this->program = new Program(<<<'GLSL'
				#version 300 es
				layout(location=0) in vec2 corner;
				layout(location=1) in vec4 lamp; // its place from the eye and the halo's radius, in meters
				layout(location=2) in float glow;
				uniform mat4 viewProjection;
				uniform vec2 projectionScale;
				out vec2 disk;
				out float brightness;
				void main() {
					disk = corner;
					brightness = glow;
					// The halo hangs in the air between the lamp and the eye, so it stands a little clear of the car.
					vec3 from = lamp.xyz - normalize(lamp.xyz) * min(.6, .5 * length(lamp.xyz));
					vec4 at = viewProjection * vec4(from, 1.);
					at.xy += corner * projectionScale * lamp.w;
					gl_Position = at;
				}
				GLSL, <<<'GLSL'
				#version 300 es
				precision mediump float;
				in vec2 disk;
				in float brightness;
				out vec4 color;
				void main() {
					// Bright at the lamp, falling away, and gone by the edge of the patch.
					float r2 = dot(disk, disk);
					color = vec4(vec3(1.2, .07, .03) * brightness * exp(-5. * r2) * (1. - smoothstep(.6, 1., r2)), 0.);
				}
				GLSL);
			glGenVertexArrays(1, $this->vao);
			glGenBuffers(2, $this->buffers);
			glBindVertexArray($this->vao[0]);
			glBindBuffer(GL_ARRAY_BUFFER, $this->buffers[0]);
			glBufferData(GL_ARRAY_BUFFER, 48, pack('g*', -1, -1, 1, -1, 1, 1, -1, -1, 1, 1, -1, 1), GL_STATIC_DRAW);
			glEnableVertexAttribArray(0);
			glVertexAttribPointer(0, 2, GL_FLOAT, false, 8, 0);
			glBindBuffer(GL_ARRAY_BUFFER, $this->buffers[1]);

			foreach([[4, 0], [1, 16]] as $i => [$size, $offset])
			{
				glEnableVertexAttribArray($i + 1);
				glVertexAttribPointer($i + 1, $size, GL_FLOAT, false, self::STRIDE, $offset);
				glVertexAttribDivisor($i + 1, 1);
			}
		}

		glBindVertexArray($this->vao[0]);
		glBindBuffer(GL_ARRAY_BUFFER, $this->buffers[1]);
		glBufferData(GL_ARRAY_BUFFER, strlen($halos), $halos, GL_DYNAMIC_DRAW);

		$p = $this->program;
		$p->use();
		$focal = 1. / tan($camera->fov / 2);
		glUniform2f($p->location('projectionScale'), $focal * $height / $width, $focal);
		// The view is measured from the eye, as the lamps' places are.
		glUniformMatrix4fv($p->location('viewProjection'), 1, false, $camera->viewProjection($width, $height));

		// Light is added where the picture is dark and less where it is already bright, so nothing burns out.
		glDepthMask(false);
		glEnable(GL_BLEND);
		glBlendFuncSeparate(GL_ONE_MINUS_DST_COLOR, GL_ONE, GL_ZERO, GL_ONE);
		glDrawArraysInstanced(GL_TRIANGLES, 0, 6, intdiv(strlen($halos), self::STRIDE));
		glDisable(GL_BLEND);
		glBlendFuncSeparate(GL_SRC_ALPHA, GL_ONE_MINUS_SRC_ALPHA, GL_ONE, GL_ONE_MINUS_SRC_ALPHA);
		glDepthMask(true);
		glBindVertexArray(0);
	}

	/** Free the halos' buffers and shader. */
	public function close(): void
	{
		if(!$this->program) return;

		glDeleteBuffers(2, $this->buffers);
		glDeleteVertexArrays(1, $this->vao);
		$this->program->close();
		$this->program = null;
		$this->vao = $this->buffers = [];
	}
}
