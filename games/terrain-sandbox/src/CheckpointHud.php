<?php
declare(strict_types=1);
namespace TerrainSandbox;

use Phonics\Render\Program;

/** Bitmap race lettering rendered in the same framebuffer as the navigation arrow. */
final class CheckpointHud
{
	private Program $program;
	private array $font, $texture = [], $vao = [], $buffer = [];
	private int $instances = 0, $timerInstances = 0, $rightInset = 0, $width = 0, $height = 0;
	private float $seconds = -1.;
	private string $title = '';
	private bool $finalLap = false;

	private string $timerText = '', $lapText = '', $lapBytes = '';

	private const SPLIT = 0, TIMER = 1;
	private const LABEL_WIPE = .24;
	private const CLOCK_START = .12;
	private const CLOCK_WIPE = .32;

	public function __construct()
	{
		$dir = dirname(__DIR__).'/assets/fonts/';
		$this->font = json_decode(file_get_contents($dir.'checkpoint.json'), true, flags: JSON_THROW_ON_ERROR);
		$this->program = new Program(<<<'GLSL'
#version 300 es
layout(location=0) in vec4 screenRect;
layout(location=1) in vec4 atlasRect;
layout(location=2) in vec3 lineSpan;
uniform vec4 checkpointPhase;
out vec2 uv;
flat out float opacity;
const vec2 corners[6]=vec2[6](vec2(0,0),vec2(1,0),vec2(1,1),vec2(0,0),vec2(1,1),vec2(0,1));
void main(){
	vec2 corner=corners[gl_VertexID];
	float reveal=lineSpan.z==0. ? checkpointPhase.x : (lineSpan.z==1. ? checkpointPhase.y : checkpointPhase.w);
	corner.x=min(corner.x,clamp((reveal-lineSpan.x)/lineSpan.y,0.,1.));
	uv=atlasRect.xy+corner*atlasRect.zw;
	opacity=lineSpan.z==0. ? 1. : checkpointPhase.z;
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
		glGenVertexArrays(2,$this->vao);
		glGenBuffers(2,$this->buffer);
		foreach([self::SPLIT,self::TIMER] as $slot) {
			glBindVertexArray($this->vao[$slot]);
			glBindBuffer(GL_ARRAY_BUFFER,$this->buffer[$slot]);
			foreach([4,4,3] as $i=>$size) {
				glVertexAttribPointer($i,$size,GL_FLOAT,false,44,16*$i);
				glEnableVertexAttribArray($i);
				glVertexAttribDivisor($i,1);
			}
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

	/** Give the final-lap notice its wipe time before starting the usual flash and hold. */
	public static function duration(bool $finalLap): float
	{
		return 4. + ($finalLap ? self::LABEL_WIPE : 0.);
	}

	private function line(string $text,float $y,float $lineHeight,int $row,bool $rightAligned = false): string
	{
		$glyphs = $this->font['glyphs'][$row === 1 ? 'font' : 'small'];
		$pen = 0; $left = $top = INF; $right = $bottom = -INF;
		$letters = str_split($text);
		foreach($letters as $char) {
			[,,$w,$h,$dx,$dy,$advance] = $glyphs[$char];
			if($w && $h) {
				$left = min($left,$pen+$dx); $right = max($right,$pen+$dx+$w);
				$top = min($top,$dy); $bottom = max($bottom,$dy+$h);
			}
			$pen += $advance;
		}
		// Clock digits have equal advances but different italic overhangs. Anchor the cells
		// to the same right edge so changes in the hundredths never shift the earlier digits.
		if($rightAligned && $row === 1) $right = $pen + $glyphs['0'][4] + $glyphs['0'][2] - $glyphs['0'][6];
		$span = $right-$left;
		$maxWidth = $rightAligned ? min(.33*$this->width,max(1.,$this->width-$this->rightInset-20.)) : .9*$this->width;
		$scale = min($lineHeight/($bottom-$top),$maxWidth/$span);
		$inset = $this->rightInset + 10.;
		$origin = $rightAligned ? 1.-2.*$inset/$this->width : 0.;
		$pen = -$left;
		$anchor = $rightAligned ? $span : .5*$span;
		$sx = 2*$scale/$this->width; $sy = -2*$scale/$this->height;
		$fw = $this->font['width']; $fh = $this->font['height'];
		$bytes = '';
		foreach($letters as $char) {
			[$u,$v,$w,$h,$dx,$dy,$advance] = $glyphs[$char];
			$x = $pen+$dx;
			$pen += $advance;
			if(!$w || !$h) continue;
			$bytes .= pack('g*',$origin+($x-$anchor)*$sx,1.-2*$y/$this->height+($dy-$top)*$sy,$w*$sx,$h*$sy,
				$u/$fw,$v/$fh,$w/$fw,$h/$fh,$x/$span,$w/$span,(float)$row);
		}
		return $bytes;
	}

	public function draw(?array $split,?array $timer,int $width,int $height,bool $reducedMotion,int $rightInset): void
	{
		if($this->width !== $width || $this->height !== $height) {
			$this->width = $width; $this->height = $height;
			$this->seconds = -1.;
			$this->rightInset = -1;
		}
		if($rightInset !== $this->rightInset) {
			$this->rightInset = $rightInset;
			$this->timerText = $this->lapText = $this->lapBytes = '';
		}
		$this->program->use();
		glActiveTexture(GL_TEXTURE0);
		glBindTexture(GL_TEXTURE_2D,$this->texture[0]);
		glDisable(GL_DEPTH_TEST);
		glDisable(GL_CULL_FACE);
		glEnable(GL_BLEND);
		glBlendFunc(GL_ONE,GL_ONE_MINUS_SRC_ALPHA);
		if($timer !== null) $this->drawTimer($timer);
		if($split !== null) $this->drawSplit($split,$reducedMotion);
		glDisable(GL_BLEND);
		glBindVertexArray(0);
	}

	private function drawTimer(array $timer): void
	{
		glBindVertexArray($this->vao[self::TIMER]);
		$text = self::clock($timer['time']);
		$lap = $timer['lap'] === null ? '' : 'LAP '.$timer['lap'].($timer['laps'] ? ' OF '.$timer['laps'] : '');
		$standing = $timer['standing'] ?? '';
		$labels = $lap.'|'.$standing;
		if($text !== $this->timerText || $labels !== $this->lapText) {
			$y = min(12.,max(6.,.015*$this->height));
			$clockHeight = min(42.,max(20.,.047*$this->height));
			if($labels !== $this->lapText) {
				$this->lapText = $labels;
				$this->lapBytes = $lap === '' ? '' : $this->line($lap,$y+$clockHeight+3.,
					min(21.,max(11.,.025*$this->height)),0,true);
				if($standing !== '') {
					$h = min(21.,max(11.,.025*$this->height));
					$this->lapBytes .= $this->line($standing,$y+$clockHeight+$h+7.,$h,0,true);
				}
			}
			$this->timerText = $text;
			$bytes = $this->line($text,$y,$clockHeight,1,true).$this->lapBytes;
			glBindBuffer(GL_ARRAY_BUFFER,$this->buffer[self::TIMER]);
			glBufferData(GL_ARRAY_BUFFER,strlen($bytes),$bytes,GL_STREAM_DRAW);
			$this->timerInstances = intdiv(strlen($bytes),44);
		}
		glUniform4f($this->program->location('checkpointPhase'),1.,1.,1.,1.);
		glDrawArraysInstanced(GL_TRIANGLES,0,6,$this->timerInstances);
	}

	private function drawSplit(array $split,bool $reducedMotion): void
	{
		glBindVertexArray($this->vao[self::SPLIT]);
		if($this->seconds !== (float)$split['seconds'] || $this->title !== $split['title']
			|| $this->finalLap !== $split['finalLap']) {
			$width = $this->width; $height = $this->height;
			$this->title = $split['title']; $this->seconds = $split['seconds'];
			$this->finalLap = $split['finalLap'];
			$y = 12.+min(166.,.182*$height,.272*$width);
			$titleHeight = max(16.,min(32.,.035*$height));
			$gap = max(2.,min(6.,.005*$height));
			$clockHeight = max(28.,min(66.,.068*$height));
			$bytes = $this->line($this->title,$y,$titleHeight,0);
			$y += $titleHeight+$gap;
			$bytes .= $this->line(self::clock($this->seconds),$y,$clockHeight,1);
			if($this->finalLap) $bytes .= $this->line('FINAL LAP',$y+$clockHeight+$gap,$titleHeight,2);
			glBindBuffer(GL_ARRAY_BUFFER,$this->buffer[self::SPLIT]);
			glBufferData(GL_ARRAY_BUFFER,strlen($bytes),$bytes,GL_DYNAMIC_DRAW);
			$this->instances = intdiv(strlen($bytes),44);
		}
		$age = $split['age'];
		$flashAge = $age - ($this->finalLap ? self::LABEL_WIPE : 0.);
		$dim = !$reducedMotion && $flashAge >= .52 && $flashAge < 1.32 && fmod($flashAge-.52,.4) < .16;
		glUniform4f($this->program->location('checkpointPhase'),
			$reducedMotion ? 1. : min(1.,$age/self::LABEL_WIPE),
			$reducedMotion ? 1. : max(0.,min(1.,($age-self::CLOCK_START)/self::CLOCK_WIPE)),
			$dim ? .25 : 1.,
			$reducedMotion ? 1. : max(0.,min(1.,($age-self::CLOCK_START-self::CLOCK_WIPE)/self::LABEL_WIPE)));
		glDrawArraysInstanced(GL_TRIANGLES,0,6,$this->instances);
	}

	public function close(): void
	{
		glDeleteTextures(1,$this->texture);
		glDeleteBuffers(2,$this->buffer);
		glDeleteVertexArrays(2,$this->vao);
		$this->program->close();
	}
}
