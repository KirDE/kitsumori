<?php

declare(strict_types=1);

$botSource = file_get_contents(__DIR__ . '/../Bot.php');
$moduleSource = file_get_contents(__DIR__ . '/../Modules/InstagramModule.php');

if (!str_contains($moduleSource, "claimSourceMessageAction('media_download', \$url)")) {
    throw new RuntimeException('Media downloads are not reserved by source message and URL.');
}

if (!str_contains($moduleSource, "releaseSourceMessageAction('media_download', \$url)")) {
    throw new RuntimeException('Failed downloads do not release their reservation.');
}

if (!str_contains($botSource, "'source_message_id' => (string)\$this->messageId")) {
    throw new RuntimeException('The deduplication key is not scoped to the source message.');
}

if (!str_contains($botSource, "'payload' => \$payload")) {
    throw new RuntimeException('The deduplication key does not include the normalized media URL.');
}

echo "Edited media download deduplication test passed.\n";
