<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__).'/Helpers/LibreGetMedia.php';
require_once dirname(__DIR__).'/Helpers/LibreGetJob.php';

use kirde\KobametalBot\Helpers\LibreGetJob;
use kirde\KobametalBot\Helpers\LibreGetMedia;
use kirde\KobametalBot\Instagram;

$check = static function (bool $ok, string $reason): void {
    if (!$ok) { throw new RuntimeException($reason); }
};
$run = static function (array $argv, int $timeout = 10): string {
    $process = proc_open(['timeout', (string)$timeout, ...$argv],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0) { throw new RuntimeException($argv[0].' failed'); }
    return $out;
};
$reject = static function (string $file, string $class = RuntimeException::class) use ($run): void {
    try { LibreGetMedia::validate($file, $run); }
    catch (Throwable $error) {
        if ($error instanceof $class) { return; }
        throw $error;
    }
    throw new RuntimeException('Invalid download was accepted');
};
$dir = sys_get_temp_dir().'/libreget-media-'.bin2hex(random_bytes(6));
mkdir($dir, 0700);
try {
    $image = imagecreatetruecolor(40, 30);
    imagepng($image, "$dir/slide.jpg");
    $photo = LibreGetMedia::validate("$dir/slide.jpg", $run);
    $check($photo['type'] === 'photo' && $photo['extension'] === 'png', 'Check actual image type');
    imagewebp($image, "$dir/slide.webp");
    $photo = LibreGetMedia::validate("$dir/slide.webp", $run);
    $check(getimagesize($photo['path'])[2] === IMAGETYPE_JPEG, 'Convert WebP to a Telegram photo');
    symlink("$dir/slide.jpg", "$dir/link.jpg");
    $reject("$dir/link.jpg");
    file_put_contents("$dir/bad.jpg", '<html>denied</html>');
    $reject("$dir/bad.jpg");
    imagejpeg($image, "$dir/frame.jpg");
    $check(LibreGetMedia::validate("$dir/frame.jpg", $run)['extension'] === 'jpg', 'Read ordinary JPEG');
    file_put_contents("$dir/bad.jpg", substr(file_get_contents("$dir/frame.jpg"), 0, -2));
    $reject("$dir/bad.jpg");
    file_put_contents("$dir/bad.mp4", "#EXTM3U\n#EXTINF:5,\ninvalid.ts\n");
    $reject("$dir/bad.mp4");
    $sparse = fopen("$dir/large.mp4", 'wb');
    ftruncate($sparse, Instagram::TELEGRAM_VIDEO_LIMIT_BYTES);
    fclose($sparse);
    $reject("$dir/large.mp4", LengthException::class);

    $source = ['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=128x72:duration=1'];
    $run([...$source, '-c:v', 'mpeg4', "$dir/incompatible.mp4"]);
    $reject("$dir/incompatible.mp4", LengthException::class);
    LibreGetJob::withSlot($dir, static function (LibreGetJob $job) use ($dir, $check, $run): void {
        copy("$dir/incompatible.mp4", "$dir/media");
        $result = LibreGetMedia::prepareYoutube("$dir/media", $job);
        $codec = $run(['ffprobe','-v','error','-show_entries','stream=codec_name','-of','csv=p=0',$result['path']]);
        $check(trim($codec) === 'h264' && $result['width'] === 128, 'Transcode the NAS input on the server');
    });
    $run([...$source, '-c:v', 'libx264', '-vf', 'setsar=2/1', '-an', "$dir/silent.mp4"]);
    $run(['ffmpeg', '-v', 'error', '-display_rotation', '90', '-i', "$dir/silent.mp4", '-c', 'copy', "$dir/rotated.mp4"]);
    $silent = LibreGetMedia::validate("$dir/rotated.mp4", $run);
    $check([$silent['width'], $silent['height'], $silent['duration']] === [72, 256, 1], 'Display size and duration');
    $codecs = ['ffprobe', '-v', 'error', '-show_entries', 'stream=codec_name', '-of', 'csv=p=0'];
    $run(['ffmpeg','-v','error','-f','lavfi','-i','testsrc2=size=1920x1080:rate=3:duration=1',
        '-an','-c:v','libx264','-preset','ultrafast',"$dir/full.mp4"]);
    $run(['ffmpeg','-v','error','-f','lavfi','-i','anullsrc=d=1','-c:a','aac',"$dir/sound.m4a"]);
    $run(['ffmpeg','-v','error','-f','lavfi','-i','anullsrc=d=1','-c:a','libopus',"$dir/sound.webm"]);
    LibreGetJob::withSlot($dir, static function (LibreGetJob $job) use ($dir, $check, $run, $codecs): void {
        foreach ([['full.mp4','sound.m4a',1080], ['full.mp4','sound.webm',1080], ['incompatible.mp4','sound.m4a',72]]
            as [$picture, $sound, $height]) {
            copy("$dir/$picture", "$dir/video");
            copy("$dir/$sound", "$dir/audio");
            $item = LibreGetMedia::prepareYoutube("$dir/video", $job, "$dir/audio");
            $check($item['height'] === $height && trim($run([...$codecs, $item['path']])) === "h264\naac",
                'Mux independent NAS tracks and preserve video resolution');
        }
    });
    $check(trim($run([...$codecs, $silent['path']]), ", \n") === 'h264', 'Preserve silent video');
    $run([...$source, '-f', 'lavfi', '-i', 'anullsrc=d=1', '-c:v', 'libx264', '-c:a', 'libopus', "$dir/audio.mkv"]);
    $video = LibreGetMedia::validate("$dir/audio.mkv", $run);
    $check($video['extension'] === 'mp4' && trim($run([...$codecs, $video['path']])) === "h264\naac",
        'Validate H.264 and normalized AAC');
    $bytes = file_get_contents($video['path']);
    $check(str_contains($bytes, 'moov') && strpos($bytes, 'moov') < strpos($bytes, 'mdat'), 'Faststart MP4');
    $ready = LibreGetMedia::validate($video['path'], $run);
    $check(trim($run([...$codecs, $ready['path']])) === "h264\naac", 'Preserve ready MP4 audio');
    file_put_contents("$dir/cut.mp4", substr($bytes, 0, (int)(strlen($bytes) / 2)));
    $reject("$dir/cut.mp4");
} finally {
    foreach (glob("$dir/*") as $item) { unlink($item); }
    rmdir($dir);
}
echo "libreget_media_tests=ok\n";
