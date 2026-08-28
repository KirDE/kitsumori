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
];

foreach ($assertions as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
    echo "PASS: {$description}\n";
}
