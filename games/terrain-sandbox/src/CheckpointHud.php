<?php
declare(strict_types=1);
namespace TerrainSandbox;

use Phonics\Render\Program;

/** Bitmap race lettering rendered in the same framebuffer as the navigation arrow. */
final class CheckpointHud
{
	private Program $program;
	private array $font, $texture = [], $vao = [], $buffer = [];
	private int $instances = 0, $width = 0, $height = 0;
	private float $seconds = -1.;
	private bool $finish = false;

	public function __construct()
	{
		$dir = dirname(__DIR__).'/assets/fonts/';
		$this->font = json_decode(file_get_contents($dir.'checkpoint.json'), true, flags: JSON_THROW_ON_ERROR);
		$this->program = new Program(<<<'GLSL'
#version 300 es
layout(location=0) in vec4 screenRect;
layout(location=1) in vec4 atlasRect;
layout(location=2) in vec3 lineSpan;
uniform vec3 checkpointPhase;
out vec2 uv;
flat out float opacity;
const vec2 corners[6]=vec2[6](vec2(0,0),vec2(1,0),vec2(1,1),vec2(0,0),vec2(1,1),vec2(0,1));
void main(){
	vec2 corner=corners[gl_VertexID];
	float reveal=mix(checkpointPhase.x,checkpointPhase.y,lineSpan.z);
	corner.x=min(corner.x,clamp((reveal-lineSpan.x)/lineSpan.y,0.,1.));
	uv=atlasRect.xy+corner*atlasRect.zw;
	opacity=mix(1.,checkpointPhase.z,lineSpan.z);
	gl_Position=vec4(screenRect.xy+corner*screenRect.zw,0,1);
}
GLSL, <<<'GLSL'
#version 300 es
precision mediump float;
uniform sampler2D letters;
in vec2 uv;
flat in float opacity;
out vec4 color;
void main(){color=texture(letters,uv)*opacity;}
GLSL);
		glGenTextures(1,$this->texture);
		glActiveTexture(GL_TEXTURE0);
		glBindTexture(GL_TEXTURE_2D,$this->texture[0]);
		glTexParameteri(GL_TEXTURE_2D,GL_TEXTURE_MIN_FILTER,GL_LINEAR);
		glTexParameteri(GL_TEXTURE_2D,GL_TEXTURE_MAG_FILTER,GL_LINEAR);
		glTexParameteri(GL_TEXTURE_2D,GL_TEXTURE_WRAP_S,GL_CLAMP_TO_EDGE);
		glTexParameteri(GL_TEXTURE_2D,GL_TEXTURE_WRAP_T,GL_CLAMP_TO_EDGE);
		glTexImage2D(GL_TEXTURE_2D,0,GL_RGBA8,$this->font['width'],$this->font['height'],0,
			GL_RGBA,GL_UNSIGNED_BYTE,gzdecode(file_get_contents($dir.'checkpoint.rgba.gz')));
		glGenVertexArrays(1,$this->vao);
		glBindVertexArray($this->vao[0]);
		glGenBuffers(1,$this->buffer);
		glBindBuffer(GL_ARRAY_BUFFER,$this->buffer[0]);
		foreach([4,4,3] as $i=>$size) {
			glVertexAttribPointer($i,$size,GL_FLOAT,false,44,16*$i);
			glEnableVertexAttribArray($i);
			glVertexAttribDivisor($i,1);
		}
		glBindVertexArray(0);
		$this->program->use();
		glUniform1i($this->program->location('letters'),0);
	}

	public static function clock(float $seconds): string
	{
		$ticks = (int)round($seconds*100);
		return sprintf('%d:%02d.%02d',intdiv($ticks,6000),intdiv($ticks,100)%60,$ticks%100);
	}

	private function line(string $text,float $y,float $lineHeight,int $row): string
	{
		$glyphs = $this->font['glyphs'];
		$pen = 0; $left = $top = INF; $right = $bottom = -INF;
		$letters = str_split($text);
		foreach($letters as $char) {
			[,,$w,$h,$dx,$dy,$advance] = $glyphs[$char];
			$left = min($left,$pen+$dx); $right = max($right,$pen+$dx+$w);
			$top = min($top,$dy); $bottom = max($bottom,$dy+$h);
			$pen += $advance;
		}
		$span = $right-$left;
		$scale = min($lineHeight/($bottom-$top),.9*$this->width/$span);
		$pen = -$left;
		$sx = 2*$scale/$this->width; $sy = -2*$scale/$this->height;
		$fw = $this->font['width']; $fh = $this->font['height'];
		$bytes = '';
		foreach($letters as $char) {
			[$u,$v,$w,$h,$dx,$dy,$advance] = $glyphs[$char];
			$x = $pen+$dx;
			$bytes .= pack('g*',($x-.5*$span)*$sx,1.-2*$y/$this->height+($dy-$top)*$sy,$w*$sx,$h*$sy,
				$u/$fw,$v/$fh,$w/$fw,$h/$fh,$x/$span,$w/$span,(float)$row);
			$pen += $advance;
		}
		return $bytes;
	}

	public function draw(array $split,int $width,int $height,bool $reducedMotion): void
	{
		glBindVertexArray($this->vao[0]);
		if($this->seconds !== (float)$split['seconds'] || $this->finish !== $split['finish']
			|| $width !== $this->width || $height !== $this->height) {
			$this->width = $width; $this->height = $height;
			$this->finish = $split['finish']; $this->seconds = $split['seconds'];
			$y = 12.+min(166.,.182*$height,.272*$width);
			$titleHeight = max(16.,min(32.,.035*$height));
			$bytes = $this->line($this->finish ? 'FINISH' : 'CHECKPOINT',$y,$titleHeight,0);
			$y += $titleHeight+max(2.,min(6.,.005*$height));
			$bytes .= $this->line(self::clock($this->seconds),$y,max(28.,min(66.,.068*$height)),1);
			glBindBuffer(GL_ARRAY_BUFFER,$this->buffer[0]);
			glBufferData(GL_ARRAY_BUFFER,strlen($bytes),$bytes,GL_DYNAMIC_DRAW);
			$this->instances = intdiv(strlen($bytes),44);
		}
		$age = $split['age'];
		$this->program->use();
		glUniform3f($this->program->location('checkpointPhase'),
			$reducedMotion ? 1. : min(1.,$age/.24),
			$reducedMotion ? 1. : max(0.,min(1.,($age-.12)/.32)),
			!$reducedMotion && $age >= .52 && $age < 1.32 && fmod($age-.52,.4) < .16 ? .25 : 1.);
		glActiveTexture(GL_TEXTURE0);
		glBindTexture(GL_TEXTURE_2D,$this->texture[0]);
		glDisable(GL_DEPTH_TEST);
		glDisable(GL_CULL_FACE);
		glEnable(GL_BLEND);
		glBlendFunc(GL_ONE,GL_ONE_MINUS_SRC_ALPHA);
		glDrawArraysInstanced(GL_TRIANGLES,0,6,$this->instances);
		glDisable(GL_BLEND);
		glBindVertexArray(0);
	}

	public function close(): void
	{
		glDeleteTextures(1,$this->texture);
		glDeleteBuffers(1,$this->buffer);
		glDeleteVertexArrays(1,$this->vao);
		$this->program->close();
	}
}
