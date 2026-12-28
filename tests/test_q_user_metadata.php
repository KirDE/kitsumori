<?php

$questionSource = file_get_contents(__DIR__ . '/../Modules/QuestionModule.php');
$botSource = file_get_contents(__DIR__ . '/../Bot.php');
$migrationSource = file_get_contents(__DIR__ . '/../migrations/003_message_sender_tag.sql');

$assertions = [
    'incoming sender tag is persisted' => str_contains($botSource, '"sender_tag" =>'),
    'sender tag is included in AI user labels' => str_contains($questionSource, "'sender tag: ' . \$senderTag"),
    'admin role is included in AI user labels' => str_contains($questionSource, "'role: admin' : 'role: member'"),
    'current q author includes sender tag' => str_contains($questionSource, "\$message->data['message']['sender_tag'] ?? null"),
    'dialog history reads stored sender tag' => str_contains($questionSource, "['user_id', 'sender_tag']"),
    'recent chat uses message-specific labels' => str_contains($questionSource, "getDialogUserLabel(\$chatId, \$row['message_id'])"),
    'direct reply context explicitly identifies its author' => str_contains(
        $questionSource,
        "\$entry['direct'] ? 'Directly replied-to message' : 'Earlier message'"
    ),
    'nested reply link is recovered from stored message metadata' => str_contains(
        $questionSource,
        "\$storedReply['reply_to_message_id']"
    ),
    'direct reply author memory is separated from current user memory' => str_contains(
        $questionSource,
        'Stored long-term memory for directly replied-to user ['
    ),
    'migration adds sender tag column' => str_contains($migrationSource, 'ADD COLUMN IF NOT EXISTS `sender_tag`'),
];

foreach ($assertions as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
    echo "PASS: {$description}\n";
}
