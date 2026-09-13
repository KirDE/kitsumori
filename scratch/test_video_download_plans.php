<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/Instagram.php';

use kirde\KobametalBot\Instagram;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$links = [
    ['link' => 'ready-720', 'quality' => 'video_720p', 'height' => 720, 'contentLength' => 10_000],
    ['link' => 'video-1080', 'quality' => 'video_only_1080p', 'height' => 1080, 'contentLength' => 20_000],
    ['link' => 'audio-best', 'quality' => 'audio_only', 'audioBitrate' => 160, 'contentLength' => 2_000],
];
$plans = Instagram::buildVideoDownloadPlans($links);
$assert(($plans[0]['kind'] ?? null) === 'assemble', 'Higher-resolution separate streams must win.');
$assert(($plans[0]['height'] ?? null) === 1080, 'The assembled plan must preserve the best resolution.');
$assert(($plans[0]['audio']['link'] ?? null) === 'audio-best', 'The best audio stream must be selected.');

$equalQuality = $links;
$equalQuality[0]['height'] = 1080;
$equalQuality[0]['quality'] = 'video_1080p';
$plans = Instagram::buildVideoDownloadPlans($equalQuality);
$assert(($plans[0]['kind'] ?? null) === 'ready', 'A ready file must win at equal resolution.');
$assert(($plans[1]['kind'] ?? null) === 'assemble', 'A mislabeled ready stream needs an assembly fallback.');

$tooLarge = [
    ['link' => 'video', 'quality' => 'only_video_2160p', 'height' => 2160,
        'contentLength' => Instagram::TELEGRAM_VIDEO_LIMIT_BYTES - 100],
    ['link' => 'audio', 'quality' => 'only_audio', 'contentLength' => 200],
    ['link' => 'ready', 'quality' => 'video_720p', 'height' => 720, 'contentLength' => 1_000],
];
$plans = Instagram::buildVideoDownloadPlans($tooLarge);
$oversizedPlanSurvived = array_filter(
    $plans,
    static fn(array $plan): bool => ($plan['kind'] ?? '') === 'assemble' && ($plan['height'] ?? 0) === 2160
);
$assert(!$oversizedPlanSurvived, 'A stream pair above the final Telegram limit must be rejected.');
$assert(($plans[0]['kind'] ?? null) === 'ready', 'A valid ready fallback must remain available.');

$codecPlans = Instagram::buildVideoDownloadPlans([
    ['link' => 'https://cdn/video-av1', 'quality' => 'video_only_2160p', 'height' => 2160,
        'vcodec' => 'av01.0.12M.08', 'contentLength' => 10_000],
    ['link' => 'https://cdn/video-h264', 'quality' => 'video_only_1080p', 'height' => 1080,
        'vcodec' => 'avc1.640028', 'contentLength' => 20_000],
    ['link' => 'https://cdn/audio', 'quality' => 'audio_only', 'contentLength' => 2_000],
]);
$assert(($codecPlans[0]['height'] ?? null) === 1080, 'Known incompatible AV1 streams must be skipped.');

$directory = sys_get_temp_dir() . '/koba-video-plan-' . bin2hex(random_bytes(5));
mkdir($directory, 0770, true);
$video = $directory . '/video.mp4';
$audio = $directory . '/audio.m4a';
$output = $directory . '/output.mp4';

$run = static function (string $command): void {
    exec($command . ' 2>&1', $lines, $exitCode);
    if ($exitCode !== 0) {
        throw new RuntimeException("Command failed: " . implode(' ', $lines));
    }
};

$run("ffmpeg -y -loglevel error -f lavfi -i testsrc=size=320x240:rate=10 -t 1 " .
    "-c:v libx264 -pix_fmt yuv420p -an " . escapeshellarg($video));
$run("ffmpeg -y -loglevel error -f lavfi -i sine=frequency=440:duration=1 " .
    "-c:a aac -vn " . escapeshellarg($audio));

$reflection = new ReflectionClass(Instagram::class);
$instagram = $reflection->newInstanceWithoutConstructor();
$assemble = $reflection->getMethod('assembleTelegramVideo');
$compatible = $reflection->getMethod('isTelegramCompatibleVideo');
$normalize = $reflection->getMethod('normalizeReadyTelegramVideo');
$assert($assemble->invoke($instagram, $video, $audio, $output) === true, 'FFmpeg assembly failed.');
$assert($compatible->invoke($instagram, $output) === true, 'Assembled output is not Telegram-compatible.');

$silentOutput = $directory . '/silent-output.mp4';
$assert(
    $normalize->invoke($instagram, $video, $silentOutput) === true,
    'Silent H.264 video must be accepted.'
);
$assert(
    $compatible->invoke($instagram, $silentOutput) === true,
    'Silent H.264 output is not Telegram-compatible.'
);
$silentProbeOutput = shell_exec(
    'ffprobe -v error -print_format json -show_streams ' . escapeshellarg($silentOutput)
);
$silentProbe = json_decode((string)$silentProbeOutput, true);
$silentStreamTypes = array_column($silentProbe['streams'] ?? [], 'codec_type');
$assert(in_array('video', $silentStreamTypes, true), 'Silent output must contain video.');
$assert(!in_array('audio', $silentStreamTypes, true), 'Silent output must remain without audio.');

foreach (glob($directory . '/*') ?: [] as $file) {
    unlink($file);
}
rmdir($directory);

echo "video_download_plan_tests=ok\n";
