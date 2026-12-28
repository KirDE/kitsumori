<?php

declare(strict_types=1);

require_once __DIR__ . '/../Helpers/OriginalMediaLogBackfill.php';

use kirde\KobametalBot\Helpers\OriginalMediaLogBackfill;

$log = <<<'LOG'
2026-09-10 10:00:00;1;user;image;
Request: http://127.0.0.1:8081/botREDACTED/sendPhoto
Payload: Array
(
    [chat_id] => -1001
    [photo] => CURLFile Object
        (
            [name] => /app/images/generated/ai.png
        )
)
2026-09-10 10:00:01;1;user;image;
Response: {"ok":true,"result":{"message_id":101,"chat":{"id":-1001},"photo":[{"file_id":"photo"}]}}
2026-09-10 10:01:00;1;user;instagram;
Request: http://127.0.0.1:8081/botREDACTED/sendMediaGroup
Payload: Array
(
    [chat_id] => -1001
    [media0] => CURLFile Object
        (
            [name] => /app/images/downloaded/images/a.jpg
        )
    [media1] => CURLFile Object
        (
            [name] => /app/images/downloaded/videos/b.mp4
        )
    [media2] => CURLFile Object
        (
            [name] => /app/images/downloaded/images/c.jpg
        )
)
2026-09-10 10:01:02;1;user;instagram;
Response: {"ok":true,"result":[{"message_id":201,"chat":{"id":-1001},"photo":[{"file_id":"a"}]},{"message_id":202,"chat":{"id":-1001},"video":{"file_id":"b"}},{"message_id":203,"chat":{"id":-1001},"photo":[{"file_id":"c"}]}]}
LOG;

$mappings = OriginalMediaLogBackfill::extract($log);
$expected = [
    ['chat_id' => -1001, 'message_id' => 101, 'path' => '/app/images/generated/ai.png'],
    ['chat_id' => -1001, 'message_id' => 201, 'path' => '/app/images/downloaded/images/a.jpg'],
    ['chat_id' => -1001, 'message_id' => 203, 'path' => '/app/images/downloaded/images/c.jpg'],
];

if ($mappings !== $expected) {
    fwrite(STDERR, "Backfill parser did not preserve photo-to-source ordering.\n");
    fwrite(STDERR, json_encode($mappings, JSON_PRETTY_PRINT) . "\n");
    exit(1);
}

$path = tempnam(sys_get_temp_dir(), 'koba-backfill-log-');
file_put_contents($path, $log);
$streamed = iterator_to_array(OriginalMediaLogBackfill::extractFile($path), false);
unlink($path);
if ($streamed !== $expected) {
    fwrite(STDERR, "Streaming backfill parser differs from the in-memory parser.\n");
    exit(1);
}

echo "original_media_log_backfill_tests=ok\n";
