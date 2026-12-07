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
	private ?float $seconds = -1.;
	private int|string|null $number = null;
	private string $title = '';
	private string $caption = '';
	private ?int $place = null;
	private bool $topCenter = false;

	private string $timerText = '', $lapText = '', $lapBytes = '';

	private const SPLIT = 0, TIMER = 1;
	private const LABEL_WIPE = .24;
	private const CLOCK_START = .12;
	private const CLOCK_WIPE = .32;
	private const FLASH_BEAT = .16;
	public const NOTICE_FLASH_END = self::CLOCK_WIPE + 6*self::FLASH_BEAT;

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
	float reveal=lineSpan.z==0. ? checkpointPhase.x : (lineSpan.z==1. ? checkpointPhase.y : checkpointPhase.w-(lineSpan.z-2.));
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

	/** Each extra line gets a full wipe before the usual flash and hold. */
	public static function duration(bool $hasCaption,bool $hasPlace): float
	{
		return 4. + ((int)$hasPlace+(int)$hasCaption)*self::LABEL_WIPE;
	}

	public static function suffix(int $place): string
	{
		if($place%100 >= 11 && $place%100 <= 13) return 'th';
		return match($place%10) { 1=>'st', 2=>'nd', 3=>'rd', default=>'th' };
	}

	/** Atlas pixels a pair of capitals closes up by, as on the menus, which use the same face. */
	private static function kern(?string $previous,string $char,array $glyphs): float
	{
		return (MenuArt::KERN[$previous.$char] ?? 0.) * $glyphs['I'][3];
	}

	/** Bounds of the visible ink and the final pen position in atlas pixels. */
	private static function bounds(array $letters,array $glyphs): array
	{
		$pen = 0; $left = $top = INF; $right = $bottom = -INF; $previous = null;
		foreach($letters as $char) {
			$pen += self::kern($previous,$char,$glyphs);
			$previous = $char;
			[,,$w,$h,$dx,$dy,$advance] = $glyphs[$char];
			if($w && $h) {
				$left = min($left,$pen+$dx); $right = max($right,$pen+$dx+$w);
				$top = min($top,$dy); $bottom = max($bottom,$dy+$h);
			}
			$pen += $advance;
		}
		return [$left,$top,$right,$bottom,$pen];
	}

	private function line(string $text,float $y,float $lineHeight,int $row,bool $rightAligned=false,string $suffix='',bool $large=false): string
	{
		$glyphs = $this->font['glyphs'][$row === 1 || $suffix !== '' || $large ? 'font' : 'small'];
		$letters = str_split($text);
		[$left,$top,$right,$bottom,$pen] = self::bounds($letters,$glyphs);
		$runs = [[$letters,$glyphs,1.,0.,0.]];
		if($suffix !== '') {
			$small = $this->font['glyphs']['small']; $tail = str_split($suffix);
			[$l,$t,$r,$b] = self::bounds($tail,$small);
			$h = $bottom-$top;
			$ratio = .42*$h/($b-$t);
			$x = $right+.045*$h-$l*$ratio;
			$runs[] = [$tail,$small,$ratio,$x,$top+.035*$h-$t*$ratio];
			$right = $x+$r*$ratio;
		}
		// Keep the hundredths cells right-aligned even when their italic strokes overhang differently.
		if($rightAligned && $row === 1) $right = $pen + $glyphs['0'][4] + $glyphs['0'][2] - $glyphs['0'][6];
		$span = $right-$left;
		$maxWidth = $rightAligned ? min(.33*$this->width,max(1.,$this->width-$this->rightInset-20.)) : .9*$this->width;
		$scale = min($lineHeight/($bottom-$top),$maxWidth/$span);
		$origin = $rightAligned ? 1.-2.*($this->rightInset+10.)/$this->width : 0.;
		$anchor = $rightAligned ? $span : .5*$span;
		$sx = 2*$scale/$this->width; $sy = -2*$scale/$this->height;
		$fw = $this->font['width']; $fh = $this->font['height'];
		$bytes = '';
		foreach($runs as [$chars,$atlas,$ratio,$start,$rise]) {
			$pen = $start-$left; $previous = null;
			foreach($chars as $char) {
				$pen += self::kern($previous,$char,$atlas)*$ratio;
				$previous = $char;
				[$u,$v,$w,$h,$dx,$dy,$advance] = $atlas[$char];
				$x = $pen+$dx*$ratio; $pen += $advance*$ratio;
				if(!$w || !$h) continue;
				$bytes .= pack('g*',$origin+($x-$anchor)*$sx,1.-2*$y/$this->height+($rise+$dy*$ratio-$top)*$sy,
					$w*$ratio*$sx,$h*$ratio*$sy,$u/$fw,$v/$fh,$w/$fw,$h/$fh,$x/$span,$w*$ratio/$span,(float)$row);
			}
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
		$text = $timer['score'] ?? self::clock($timer['time']);
		$lap = isset($timer['score']) ? 'YOU   CPU' : ($timer['lap'] === null ? '' : 'LAP '.$timer['lap'].($timer['laps'] ? ' OF '.$timer['laps'] : ''));
		$standing = $timer['standing'] ?? '';
		if($standing === 'GO' || str_starts_with($standing,'READY ')) $standing = '';
		if(!isset($timer['score']) && $standing === 'YOU WIN') $standing = 'POS 1 OF 2';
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
		$seconds = isset($split['seconds']) ? (float)$split['seconds'] : null;
		$number = $split['numeral'] ?? $split['progress'] ?? null;
		$word = in_array($split['title'],['GO!','YOU WIN','FINAL LAP'],true);
		// A banner is two lines of the large lettering at the top: its title, then a number that counts down under it.
		$banner = $split['banner'] ?? false;
		$topCenter = ($split['startSignal'] ?? false) || $banner;
		$circuitNotice = $word && !$topCenter && !($split['scoreRow'] ?? false);
		if($this->seconds !== $seconds || $this->number !== $number || $this->title !== $split['title']
			|| $this->caption !== ($split['caption'] ?? '') || $this->place !== ($split['place'] ?? null)
			|| $this->topCenter !== $topCenter) {
			$width = $this->width; $height = $this->height;
			$this->title = $split['title']; $this->seconds = $seconds; $this->number = $number;
			$this->caption = $split['caption'] ?? '';
			$this->place = $split['place'] ?? null;
			$this->topCenter = $topCenter;
			$y = $topCenter ? max(10.,.035*$height) : 12.+min(166.,.182*$height,.272*$width);
			$titleHeight = max(16.,min(32.,.035*$height));
			$gap = max(2.,min(6.,.005*$height));
			$clockHeight = max(28.,min(66.,.068*$height));
			if($seconds !== null || ($word && !$topCenter)) {
				// Fit the widest replacement on a narrow screen before drawing either phase.
				[$l,$t,$r,$b] = self::bounds(str_split('FINAL LAP'),$this->font['glyphs']['font']);
				$clockHeight = min($clockHeight,.9*$width*($b-$t)/($r-$l));
			}
			if($banner) {
				$bytes = $this->line($this->title,$y,$clockHeight,1);
				$y += $clockHeight+$gap;
				$bytes .= $this->line((string)$number,$y,$clockHeight,2,false,'',true);
			} else {
				$bytes = $word ? '' : $this->line($this->title,$y,$titleHeight,0);
				$y += $titleHeight+$gap;
			}
			if(!$banner && ($word || $number !== null || $seconds !== null)) {
				$value = $seconds !== null ? self::clock($seconds) : ($word ? $this->title : (string)$number);
				$bytes .= $this->line($value,$y,$clockHeight,1);
				$y += $clockHeight+$gap;
			}
			$row = 2;
			if($this->place !== null) {
				$bytes .= $this->line((string)$this->place,$y,$clockHeight,$row++,false,self::suffix($this->place));
				$y += $clockHeight+$gap;
			}
			if($this->caption !== '') $bytes .= $this->line($this->caption,$y,$titleHeight,$row);
			glBindBuffer(GL_ARRAY_BUFFER,$this->buffer[self::SPLIT]);
			glBufferData(GL_ARRAY_BUFFER,strlen($bytes),$bytes,GL_DYNAMIC_DRAW);
			$this->instances = intdiv(strlen($bytes),44);
		}
		$age = $split['age'];
		if($banner) {
			// The title wipes in from the left, then the number under it. Later numbers replace it in place.
			glUniform4f($this->program->location('checkpointPhase'),1.,
				$reducedMotion ? 1. : min(1.,$age/self::CLOCK_WIPE),1.,
				$reducedMotion ? 1. : max(0.,min(1.,($age-self::CLOCK_WIPE)/self::LABEL_WIPE)));
		} elseif($word) {
			if($circuitNotice) {
				// Finish the wipe, then flash three times. Hold the last bright beat.
				$afterWipe = $age - self::CLOCK_WIPE;
				$off = $afterWipe >= 0. && $age < self::NOTICE_FLASH_END && fmod($afterWipe,2*self::FLASH_BEAT) < self::FLASH_BEAT;
			} else {
				$beat = min(4,(int)floor(max(0.,$age-.24)/.16));
				$off = $beat%2===1;
			}
			glUniform4f($this->program->location('checkpointPhase'),1.,
				$reducedMotion ? 1. : min(1.,$age/self::CLOCK_WIPE), $reducedMotion || !$off ? 1. : 0.,1.);
		} elseif(isset($split['numeral'])) {
			$first = $number === 3;
			glUniform4f($this->program->location('checkpointPhase'),
				$reducedMotion || !$first ? 1. : min(1.,$age/self::LABEL_WIPE),
				$reducedMotion ? 1. : max(0.,min(1.,($age-($first ? self::CLOCK_START : 0.))/self::CLOCK_WIPE)),1.,1.);
		} else {
			$flashAge = $age - (self::duration($this->caption !== '',$this->place !== null)-4.);
			$dim = !$reducedMotion && $flashAge >= .52 && $flashAge < 1.32 && fmod($flashAge-.52,.4) < .16;
			glUniform4f($this->program->location('checkpointPhase'),
				$reducedMotion ? 1. : min(1.,$age/self::LABEL_WIPE),
				$reducedMotion ? 1. : max(0.,min(1.,($age-self::CLOCK_START)/self::CLOCK_WIPE)),
				$dim ? .25 : 1.,
				$reducedMotion ? 2. : min($this->place !== null && $this->caption !== '' ? 2. : 1.,
					max(0.,($age-self::CLOCK_START-self::CLOCK_WIPE)/self::LABEL_WIPE)));
		}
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
