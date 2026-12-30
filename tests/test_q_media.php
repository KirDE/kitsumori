<?php

declare(strict_types=1);

require_once __DIR__ . '/../Helpers/QuestionMedia.php';
require_once __DIR__ . '/../Bot.php';

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\QuestionMedia;

$video = QuestionMedia::detect([
    'video' => [
        'file_id' => 'video-id',
        'file_size' => 1024,
        'duration' => 25,
        'mime_type' => 'video/mp4',
    ],
]);
$observedProductionVideo = QuestionMedia::detect([
    'video' => [
        'file_id' => 'production-video-id',
        'file_size' => 43547909,
        'duration' => 117,
        'mime_type' => 'video/mp4',
    ],
]);
$slightlyOverThreeMinuteVideo = QuestionMedia::detect([
    'video' => [
        'file_id' => 'message-454217-video-id',
        'file_size' => 59362716,
        'duration' => 186,
        'mime_type' => 'video/mp4',
    ],
]);
$overDurationVideo = QuestionMedia::detect([
    'video' => [
        'file_id' => 'over-duration-video-id',
        'file_size' => 1024,
        'duration' => QuestionMedia::VIDEO_MAX_DURATION + 1,
        'mime_type' => 'video/mp4',
    ],
]);
$oversizedVideo = QuestionMedia::detect([
    'video' => [
        'file_id' => 'oversized-video-id',
        'file_size' => QuestionMedia::VIDEO_MAX_BYTES + 1,
        'duration' => 117,
        'mime_type' => 'video/mp4',
    ],
]);
$largeAudio = QuestionMedia::detect([
    'voice' => [
        'file_id' => 'voice-id',
        'file_size' => QuestionMedia::AUDIO_MAX_BYTES + 1,
        'duration' => 30,
    ],
]);
$textDocument = QuestionMedia::detect([
    'document' => [
        'file_id' => 'text-id',
        'file_size' => 12,
        'mime_type' => 'text/plain',
        'file_name' => 'notes.txt',
    ],
]);
$preparedText = QuestionMedia::prepare($textDocument, "one\ntwo\nthree");
$russianText = QuestionMedia::prepare($textDocument, "\xCF\xF0\xE8\xE2\xE5\xF2, \xA8\xE6!");
$westernText = QuestionMedia::prepare($textDocument, "Caf\xE9 \x96 Gr\xF6\xDFe \x80\x80");
$unicodeText = QuestionMedia::prepare($textDocument, 'Привет, 東京!');
$currentImage = QuestionMedia::detect([
    'photo' => [['file_id' => 'small'], ['file_id' => 'best', 'file_size' => 42]],
]);
$preparedCurrentImage = QuestionMedia::prepare($currentImage, "\xFF\xD8fake-jpeg", true);
$staticSticker = QuestionMedia::detect([
    'sticker' => ['file_id' => 'sticker-id', 'file_size' => 99],
]);
$videoSticker = QuestionMedia::detect([
    'sticker' => ['file_id' => 'video-sticker-id', 'is_video' => true],
]);
$questionModuleSource = file_get_contents(__DIR__ . '/../Modules/QuestionModule.php');
$imageModuleSource = file_get_contents(__DIR__ . '/../Modules/ImageModule.php');
$botSource = file_get_contents(__DIR__ . '/../Bot.php');
$streamSource = tempnam(sys_get_temp_dir(), 'engine_stream_source_');
$streamDestination = tempnam(sys_get_temp_dir(), 'engine_stream_destination_');
$oversizedDestination = tempnam(sys_get_temp_dir(), 'engine_stream_oversized_');
$delayedSource = tempnam(sys_get_temp_dir(), 'engine_delayed_source_');
$delayedDestination = tempnam(sys_get_temp_dir(), 'engine_delayed_destination_');
@unlink($delayedSource);
file_put_contents($streamSource, str_repeat('a', 4096));
$copyFileStream = new ReflectionMethod(Bot::class, 'copyFileStream');
$copyLocalFileWhenReady = new ReflectionMethod(Bot::class, 'copyLocalFileWhenReady');
$botWithoutConstructor = (new ReflectionClass(Bot::class))->newInstanceWithoutConstructor();
$streamCopySucceeded = $copyFileStream->invoke($botWithoutConstructor, $streamSource, $streamDestination, 4096);
$oversizedStreamRejected = !$copyFileStream->invoke($botWithoutConstructor, $streamSource, $oversizedDestination, 4095);
$sleepCalls = 0;
$delayedCopySucceeded = $copyLocalFileWhenReady->invoke(
    $botWithoutConstructor,
    $delayedSource,
    $delayedDestination,
    4096,
    1000,
    1,
    static function (int $microseconds) use (&$sleepCalls, $delayedSource): void {
        $sleepCalls++;
        file_put_contents($delayedSource, str_repeat('b', 4096));
    }
);

$assertions = [
    'video replies are detected' => $video['kind'] === 'video' && $video['file_id'] === 'video-id',
    'video processing limit is 200 MiB' => QuestionMedia::VIDEO_MAX_BYTES === 200 * 1024 * 1024,
    'video processing duration limit is 10 minutes' => QuestionMedia::VIDEO_MAX_DURATION === 600,
    'observed 41.5 MiB production video is accepted' =>
        QuestionMedia::unavailableReason($observedProductionVideo) === null,
    'message 454217 video lasting 186 seconds is accepted' =>
        QuestionMedia::unavailableReason($slightlyOverThreeMinuteVideo) === null,
    'videos above 10 minutes are rejected before download' =>
        QuestionMedia::unavailableReason($overDurationVideo) === 'duration limit exceeded',
    'videos above 200 MiB are rejected before download' =>
        QuestionMedia::unavailableReason($oversizedVideo) === 'size limit exceeded',
    'oversized audio is not downloaded for processing' =>
        QuestionMedia::unavailableReason($largeAudio) === 'size limit exceeded',
    'large-media note tells the model not to invent contents' => str_contains(
        QuestionMedia::unavailableNote($largeAudio, 'size limit exceeded'),
        'do not pretend'
    ),
    'plain text documents are added to model context' =>
        str_contains($preparedText['note'], 'one') && str_contains($preparedText['note'], 'three'),
    'Windows-1251 documents retain Russian letters' => str_ends_with($russianText['note'], 'Привет, Ёж!'),
    'Windows-1252 accents and punctuation remain intact' => str_ends_with($westernText['note'], 'Café – Größe €€'),
    'valid UTF-8 documents stay intact' => str_ends_with($unicodeText['note'], 'Привет, 東京!'),
    'current-message images are identified as user dialogue content' =>
        $currentImage['file_id'] === 'best' &&
        str_contains($preparedCurrentImage['note'], 'current user message') &&
        str_contains($preparedCurrentImage['note'], 'contribution to the dialogue'),
    'static stickers are passed as WebP images' =>
        $staticSticker['kind'] === 'image' && $staticSticker['mime_type'] === 'image/webp',
    'video stickers are processed as WebM videos' =>
        $videoSticker['kind'] === 'video' && $videoSticker['mime_type'] === 'video/webm',
    'current message media is detected' => str_contains(
        $questionModuleSource,
        "QuestionMedia::detect(\$message->data['message'])"
    ),
    'current media takes precedence over replied-to media' => str_contains(
        $questionModuleSource,
        '$questionMedia = $currentMedia ?? $replyMedia'
    ),
    'media-only passive replies bypass the empty-question growl' => str_contains(
        $questionModuleSource,
        "\$params = ['[media attachment]']"
    ),
    'provider receives current media bytes' => str_contains(
        $questionModuleSource,
        'QuestionMedia::prepare($questionMedia, $downloadedBytes, $isCurrentMessageMedia, $identifySong)'
    ),
    '/q streams video to disk before media preparation' =>
        str_contains($questionModuleSource, 'downloadFileToPath(') &&
        str_contains($questionModuleSource, 'QuestionMedia::prepareFile('),
    '/i detects media on the current message' => str_contains(
        $imageModuleSource,
        "QuestionMedia::detect(\$message->data['message'])"
    ),
    '/i detects media on the replied-to message' => str_contains(
        $imageModuleSource,
        'QuestionMedia::detect($reply)'
    ),
    '/i gives current media precedence over replied-to media' => str_contains(
        $imageModuleSource,
        '$questionMedia = $currentMedia ?? $replyMedia'
    ),
    '/i uses the shared media preparation path' => str_contains(
        $imageModuleSource,
        'QuestionMedia::prepare('
    ),
    '/i streams video to disk before media preparation' =>
        str_contains($imageModuleSource, 'downloadFileToPath(') &&
        str_contains($imageModuleSource, 'QuestionMedia::prepareFile('),
    'Telegram streaming download avoids CURLOPT_RETURNTRANSFER' =>
        str_contains($botSource, 'function downloadFileToPath') &&
        str_contains(file_get_contents(__DIR__ . '/../TelegramApiClient.php'), 'CURLOPT_FILE'),
    'streamed download accepts an exact byte limit' =>
        $streamCopySucceeded && filesize($streamDestination) === 4096,
    'streamed download removes files exceeding the byte limit' =>
        $oversizedStreamRejected && !file_exists($oversizedDestination),
    'local mode waits for a large file path to become readable' =>
        $delayedCopySucceeded && $sleepCalls === 1 && filesize($delayedDestination) === 4096,
    '/i sends prepared visual media to the prompt model' => str_contains(
        $imageModuleSource,
        '$ai->uploadMedia('
    ),
    '/i includes replied-to text or caption context' => str_contains(
        $imageModuleSource,
        'Replied-to message context:'
    ),
];

foreach ($assertions as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
    echo "PASS: {$description}\n";
}

@unlink($streamSource);
@unlink($streamDestination);
@unlink($oversizedDestination);
@unlink($delayedSource);
@unlink($delayedDestination);
