<?php

declare(strict_types=1);

require_once __DIR__ . '/../Helpers/QuestionMedia.php';

use kirde\KobametalBot\Helpers\QuestionMedia;

$video = QuestionMedia::detect([
    'video' => [
        'file_id' => 'video-id',
        'file_size' => 1024,
        'duration' => 25,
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

$assertions = [
    'video replies are detected' => $video['kind'] === 'video' && $video['file_id'] === 'video-id',
    'oversized audio is not downloaded for processing' =>
        QuestionMedia::unavailableReason($largeAudio) === 'size limit exceeded',
    'large-media note tells the model not to invent contents' => str_contains(
        QuestionMedia::unavailableNote($largeAudio, 'size limit exceeded'),
        'do not pretend'
    ),
    'plain text documents are added to model context' =>
        str_contains($preparedText['note'], 'one') && str_contains($preparedText['note'], 'three'),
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
        'QuestionMedia::prepare($questionMedia, $downloadedBytes, $isCurrentMessageMedia)'
    ),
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
