<?php
declare(strict_types=1);

require_once __DIR__ . '/../Bot.php';
require_once __DIR__ . '/../Helpers/QuestionMedia.php';
require_once __DIR__ . '/../Helpers/ArchivedMedia.php';
use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\QuestionMedia;
use kirde\KobametalBot\Helpers\ArchivedMedia;

final class FixtureMediaBot extends Bot
{
    public int $downloads = 0;
    public string $fixture = '';
    public array $paths = [];
    public function __construct() {}
    public function downloadFileToPath($fileId, string $destination, int $maxBytes = 0, int $readyTimeoutMs = 0): bool {
        $this->downloads++; $this->paths[] = $destination;
        return strlen($this->fixture) <= $maxBytes && file_put_contents($destination, $this->fixture) !== false;
    }
}
function demand(bool $ok, string $name): void { if (!$ok) { throw new RuntimeException('FAIL: '.$name); } echo 'PASS: '.$name."\n"; }
$bot = new FixtureMediaBot();
$image = QuestionMedia::detect(['photo'=>[['file_id'=>'image']]]);
$bot->fixture = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK9sAAAAASUVORK5CYII=');
$loaded = ArchivedMedia::load($bot, $image, false);
demand($loaded['contents_loaded'] && str_starts_with($loaded['_model_content'][0]['image_url'],'data:image/png;'), 'archived image is downloaded, MIME-sniffed and passed visually');
demand(!is_file(end($bot->paths)), 'temporary downloaded attachment removed');
$bot->fixture = 'A readable archived text document.';
$document = QuestionMedia::detect(['document'=>['file_id'=>'doc']]);
$text = ArchivedMedia::load($bot,$document,false);
demand($text['contents_loaded'] && str_contains($text['note'],$bot->fixture) && !isset($text['_model_content']), 'legacy document MIME discovered and text extracted');
$oversize = $image; $oversize['file_size'] = 11*1024*1024;
$before = $bot->downloads;
$rejected = ArchivedMedia::load($bot,$oversize,false);
demand(!$rejected['contents_loaded'] && $bot->downloads === $before, 'known oversize attachment rejected before download');
$bot->fixture = 'not an image';
$invalid = ArchivedMedia::load($bot,$image,false);
demand(!$invalid['contents_loaded'] && !isset($invalid['_model_content']), 'unsupported legacy sticker/image never masquerades as visual input');
$fixture = tempnam(sys_get_temp_dir(),'engine_silent_').'.mp4';
$process = proc_open(['ffmpeg','-nostdin','-loglevel','error','-y','-f','lavfi','-i','color=red:s=32x32:r=2','-t','2','-c:v','libx264','-pix_fmt','yuv420p',$fixture],[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes);
if (!is_resource($process) || proc_close($process) !== 0) { throw new RuntimeException('ffmpeg fixture failed'); }
$bot->fixture = file_get_contents($fixture); @unlink($fixture);
$video = QuestionMedia::detect(['video'=>['file_id'=>'legacy-video']]);
$frames = ArchivedMedia::load($bot,$video,false);
demand($frames['contents_loaded'] && str_contains($frames['note'],'contact sheet') && str_starts_with($frames['_model_content'][0]['image_url'],'data:image/jpeg;'), 'legacy video without duration is probed and actually converted to contact sheet');
