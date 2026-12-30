<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/vendor/autoload.php';

use kirde\KobametalBot\Helpers\{InstagramTranscode, LibreGet, LibreGetJob};

$root = sys_get_temp_dir().'/instagram-video-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
putenv('LIBREGET_BIN_DIR='.$root);
$tool = static function (string $name, string $script) use ($root): void {
    file_put_contents("$root/$name", "#!/bin/sh\nset -eu\n".str_replace("\r\n", "\n", $script));
    chmod("$root/$name", 0700);
};
$streams = static function (string $video, ?string $audio, array $metadata = []): string {
    $tracks = [$metadata + ['codec_type'=>'video', 'codec_name'=>$video, 'width'=>1080, 'height'=>1920,
        'duration'=>1, 'avg_frame_rate'=>'30000/1001', 'r_frame_rate'=>'30/1', 'nb_frames'=>'30']];
    if ($audio !== null) { $tracks[] = ['codec_type'=>'audio', 'codec_name'=>$audio]; }
    return json_encode(['streams'=>$tracks, 'format'=>['format_name'=>'mp4']]);
};
$refuse = static function (callable $work, string $reason) use ($root): void {
    $calls = file_get_contents("$root/calls");
    try { $work(); }
    catch (RuntimeException $error) {
        if (str_contains($error->getMessage(), $reason) && $calls === file_get_contents("$root/calls")) { return; }
        throw $error;
    }
    throw new RuntimeException("Expected rejection before FFmpeg: $reason");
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
        -preset) preset=$arg ;;
        -threads) encode=$arg ;;
        -threads:v) decode=$arg ;;
        -frames:v) frames=$arg ;;
        -max_pixels) pixels=$arg ;;
    esac
    case "$arg" in -vf|-s|-filter:v) exit 2 ;; esac
    prev=$arg
done
if [ "$video" = libx264 ]; then
    [ "$(ulimit -t)" = 90 ] && [ "$(ulimit -v)" = 2097152 ] || exit 3
    expected=31
    if [ "$input" = item_5 ]; then expected=3601; fi
    [ "$decode" = 2 ] && [ "$encode" = 2 ] && [ "$frames" = "$expected" ] && [ "$pixels" = 16777216 ] || exit 4
    [ "$preset" = ultrafast ] || exit 5
fi
printf '%s %s %s\n' "$input" "$video" "$audio" >> "$root/calls"
if [ -f "$root/fail" ]; then exit 1; fi
cp "$root/$input" "$prev"
SH);
    $url = 'https://www.instagram.com/p/fixture/';
    $cases = [['hevc','aac'], ['h264','opus'], ['h264','aac'], ['vp9',null], ['vp9','opus']];
    foreach ($cases as $index => [$video, $audio]) {
        $i = $index + 1;
        // A 3,600-frame portrait VP9 Reel exhausted the CPU limit with veryfast.
        $metadata = $i === 5 ? ['duration'=>120, 'avg_frame_rate'=>'30/1', 'nb_frames'=>'3600'] : [];
        file_put_contents("$root/input_$i", $streams($video, $audio, $metadata));
        file_put_contents("$root/item_$i", $streams('h264', $audio ? 'aac' : null, $metadata));
    }
    $reject('https://www.tiktok.com/@fixture/video/123', 'H.264');
    $album = LibreGet::verify($url);
    if ($album['items'] !== array_fill(0, count($cases), 'video') || file("$root/calls", FILE_IGNORE_NEW_LINES) !== [
        'item_1 libx264 copy', 'item_2 copy aac', 'item_3 copy copy', 'item_4 libx264 copy', 'item_5 libx264 aac',
    ]) { throw new RuntimeException('Preserve carousel order and encode only incompatible Instagram tracks'); }

    foreach ([
        ['duration'=>181], ['duration'=>null], ['duration'=>'NaN'], ['duration'=>0], ['height'=>0],
        ['avg_frame_rate'=>'61/1'], ['r_frame_rate'=>'120/1'], ['avg_frame_rate'=>'25/0'],
        ['avg_frame_rate'=>'0/0', 'r_frame_rate'=>null], ['nb_frames'=>'-1'], ['nb_frames'=>'61'],
        ['width'=>640, 'height'=>360, 'duration'=>121, 'avg_frame_rate'=>'60/1'],
        ['duration'=>101, 'avg_frame_rate'=>'60/1'], ['coded_width'=>4097],
        ['width'=>4096, 'height'=>4096, 'duration'=>30],
    ] as $invalid) {
        file_put_contents("$root/input_1", $streams('hevc', 'aac', $invalid));
        $refuse(fn()=>LibreGet::verify($url), 'workload');
    }
    file_put_contents("$root/input_1", $streams('hevc', 'aac'));
    file_put_contents("$root/item_1", $streams('h264', 'aac', ['nb_frames'=>31]));
    try {
        LibreGet::verify($url);
        throw new RuntimeException('A truncated clip must never pass validation');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'frame count')) { throw $error; }
    }
    file_put_contents("$root/item_1", $streams('hevc', 'aac'));
    $reject($url, 'H.264');
    file_put_contents("$root/item_1", $streams('h264', 'opus'));
    $reject($url, 'AAC');
    file_put_contents("$root/item_1", $streams('h264', null));
    $reject($url, 'AAC');

    $portrait = ['codec_name'=>'vp9', 'width'=>1080, 'height'=>1920, 'avg_frame_rate'=>'60/1'];
    $work = new InstagramTranscode();
    if ($work->reserve($portrait, ['duration'=>90]) !== 5400
        || $work->reserve($portrait + ['duration'=>10], []) !== 600) {
        throw new RuntimeException('Allow 1080x1920 carousel slides at 60 fps with container or stream duration');
    }
    $refuse(fn()=>$work->reserve($portrait, ['duration'=>1]), 'workload');
    $work = new InstagramTranscode();
    $work->reserve(['avg_frame_rate'=>'30/1'] + $portrait, ['duration'=>180]);
    $refuse(fn()=>$work->reserve($portrait, ['duration'=>1]), 'workload');

    $platform = ['version'=>2, 'shared'=>['runtimeRoot'=>$root, 'dbPrefix'=>'fixture_'],
        'deployment'=>['webhookUrl'=>'https://example.invalid/fixture'],
        'bots'=>['one'=>['botName'=>'Fixture_A', 'botApiToken'=>'token-a']]];
    file_put_contents("$root/config.php", '<?php return '.var_export($platform, true).';');
    putenv('BOT_PLATFORM_CONFIG_FILE='.$root.'/config.php');
    putenv('BOT_ID=one');
    file_put_contents("$root/item_1", $streams('h264', 'aac'));
    LibreGet::download($url, 11, -21);
    LibreGet::download($url, 11, -22);
    $refuse(fn()=>LibreGet::download($url, 11, -23), 'processing limit');
    $shared = "$root/temp";
    $reserve = static function (int $sender, int $chat) use ($shared, $portrait): InstagramTranscode {
        $job = new InstagramTranscode($shared, $sender, $chat);
        $job->reserve($portrait, ['duration'=>1]);
        return $job;
    };
    $held = $reserve(12, -21);
    $refuse(fn()=>$reserve(13, -22), 'busy');
    $held->release();
    foreach (range(13, 16) as $sender) { $reserve($sender, -21)->release(); }
    $refuse(fn()=>LibreGet::download($url, 17, -21), 'processing limit');

    touch("$root/fail");
    foreach ([-24, -25] as $chat) {
        try {
            LibreGet::download($url, 18, $chat);
            throw new RuntimeException('Expected an encoder failure');
        } catch (RuntimeException $error) {
            if (!str_contains($error->getMessage(), 'ffmpeg failed')) { throw $error; }
        }
    }
    unlink("$root/fail");
    $refuse(fn()=>LibreGet::download($url, 18, -26), 'processing limit');

    // Compatible video does not spend the budget, even in a limited chat.
    foreach (range(1, 5) as $i) {
        copy("$root/item_$i", "$root/input_$i");
    }
    file_put_contents("$root/input_1", $streams('h264', 'aac', ['duration'=>900, 'avg_frame_rate'=>'120/1']));
    if (count(LibreGet::download($url, 11, -21)['media']) !== 5) {
        throw new RuntimeException('Copy compatible video even when transcode admission is exhausted');
    }
    $history = "$shared/instagram-transcode";
    $records = json_decode(file_get_contents($history), true, flags: JSON_THROW_ON_ERROR);
    if (count($records) !== 9) { throw new RuntimeException('Charge each admitted post once, including failures'); }
    foreach ($records as $i => $record) { $records[$i][0] = time() - 600; }
    file_put_contents($history, json_encode($records));
    $reserve(11, -21)->release();
    if (count(json_decode(file_get_contents($history), true)) !== 1) {
        throw new RuntimeException('Expired admissions must be pruned');
    }
} finally {
    LibreGetJob::remove($root);
}
echo "instagram_video_tests=ok\n";
