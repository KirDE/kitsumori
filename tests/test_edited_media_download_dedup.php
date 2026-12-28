<?php

declare(strict_types=1);

$botSource = file_get_contents(__DIR__ . '/../Bot.php');
foreach (['InstagramModule', 'SpotifyModule'] as $module) {
    $moduleSource = file_get_contents(__DIR__ . '/../Modules/'.$module.'.php');

    if (!str_contains($moduleSource, "claimSourceMessageAction('media_download', \$url)")) {
        throw new RuntimeException($module.' did not reserve the source message and URL.');
    }

    if (!str_contains($moduleSource, "releaseSourceMessageAction('media_download',")) {
        throw new RuntimeException($module.' did not release a failed reservation.');
    }
}

if (!str_contains($botSource, "'source_message_id' => (string)\$this->messageId")) {
    throw new RuntimeException('The deduplication key is not scoped to the source message.');
}

if (!str_contains($botSource, "'payload' => \$payload")) {
    throw new RuntimeException('The deduplication key does not include the normalized media URL.');
}

echo "Edited media download deduplication test passed.\n";
