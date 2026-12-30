<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/vendor/autoload.php';

use kirde\KobametalBot\Helpers\{LibreGet, LibreGetJob};

$root = sys_get_temp_dir().'/instagram-video-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
putenv('LIBREGET_BIN_DIR='.$root);
$tool = static function (string $name, string $script) use ($root): void {
    file_put_contents("$root/$name", "#!/bin/sh\nset -eu\n".str_replace("\r\n", "\n", $script));
    chmod("$root/$name", 0700);
};
$streams = static function (string $video, ?string $audio): string {
    $tracks = [['codec_type'=>'video', 'codec_name'=>$video, 'width'=>1080, 'height'=>1920, 'duration'=>1]];
    if ($audio !== null) { $tracks[] = ['codec_type'=>'audio', 'codec_name'=>$audio]; }
    return json_encode(['streams'=>$tracks, 'format'=>['format_name'=>'mp4']]);
};
$reject = static function (string $url, string $reason): void {
    try { LibreGet::verify($url); }
    catch (LengthException $error) {
        if (str_contains($error->getMessage(), $reason)) { return; }
        throw $error;
    }
    throw new RuntimeException("Expected rejection: $reason");
};
try {
    // The CLI reports generic for both sites. Only the resolved Instagram URL may opt in.
    $tool('libreget-cli', <<<'SH'
if [ "$2" = info ]; then
    printf '{"url":"%s","platform":"generic","media_type":"Carousel","format_count":5}\n' "$3"
else
    for i in 5 4 3 2 1; do cp "$(dirname "$0")/input_$i" "$5/item_$i.mp4"; done
    printf '{"type":"complete","success":true,"platform":"generic","file_path":"%s/item_5.mp4"}\n' "$5"
fi
SH);
    // Each synthetic file contains its ffprobe report.
    $tool('ffprobe', 'for last do :; done; cat "$last"');
    $tool('ffmpeg', <<<'SH'
root=$(dirname "$0")
prev=''
for arg do
    case "$prev" in
        -i) input=$(basename "$arg" .mp4) ;;
        -c:v) video=$arg ;;
        -c:a) audio=$arg ;;
    esac
    case "$arg" in -vf|-s|-filter:v) exit 2 ;; esac
    prev=$arg
done
printf '%s %s %s\n' "$input" "$video" "$audio" >> "$root/calls"
cp "$root/$input" "$prev"
SH);
    $url = 'https://www.instagram.com/p/fixture/';
    $cases = [['hevc','aac'], ['h264','opus'], ['h264','aac'], ['vp9',null], ['vp9','opus']];
    foreach ($cases as $index => [$video, $audio]) {
        $i = $index + 1;
        file_put_contents("$root/input_$i", $streams($video, $audio));
        file_put_contents("$root/item_$i", $streams('h264', $audio ? 'aac' : null));
    }
    $reject('https://www.tiktok.com/@fixture/video/123', 'H.264');
    $album = LibreGet::verify($url);
    if ($album['items'] !== array_fill(0, count($cases), 'video') || file("$root/calls", FILE_IGNORE_NEW_LINES) !== [
        'item_1 libx264 copy', 'item_2 copy aac', 'item_3 copy copy', 'item_4 libx264 copy', 'item_5 libx264 aac',
    ]) { throw new RuntimeException('Preserve carousel order and encode only incompatible Instagram tracks'); }

    file_put_contents("$root/item_1", $streams('hevc', 'aac'));
    $reject($url, 'H.264');
    file_put_contents("$root/item_1", $streams('h264', 'opus'));
    $reject($url, 'AAC');
    file_put_contents("$root/item_1", $streams('h264', null));
    $reject($url, 'AAC');
} finally {
    LibreGetJob::remove($root);
}
echo "instagram_video_tests=ok\n";
