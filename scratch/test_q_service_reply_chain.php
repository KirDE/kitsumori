<?php

$source = file_get_contents(__DIR__ . '/../Modules/QuestionModule.php');

$assertions = [
    'memory service replies use the dialog-aware sender' => str_contains(
        $source,
        '$this->sendServiceDialogResponse($message, $memory'
    ),
    'forget service replies use the dialog-aware sender' => str_contains(
        $source,
        '$this->sendServiceDialogResponse($message, \'Я удалил сохранённую долгосрочную память о тебе.\')'
    ),
    'service command is recorded as a user dialog' => str_contains(
        $source,
        "'role' => 'user'"
    ),
    'service response is recorded as an assistant dialog anchor' => str_contains(
        $source,
        "'role' => 'assistant'"
    ) && str_contains($source, "'message_id' => \$botMessageId"),
    'existing conversation id is preserved for service replies' => str_contains(
        $source,
        '$conversationId = $replyConversationId'
    ),
];

foreach ($assertions as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
    echo "PASS: {$description}\n";
}
