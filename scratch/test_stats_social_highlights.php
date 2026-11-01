<?php

declare(strict_types=1);

require_once __DIR__ . '/../Helpers/StringsHelper.php';
require_once __DIR__ . '/../Bot.php';
require_once __DIR__ . '/../Stats.php';

use kirde\KobametalBot\Stats;

$invoke = static function (string $method, array $arguments): mixed {
    $reflection = new ReflectionMethod(Stats::class, $method);
    return $reflection->invoke(null, ...$arguments);
};

$messages = [
    ['user_id' => 10, 'chat_id' => -100123, 'message_id' => 1, 'reply_to_message_id' => null, 'type' => 'text'],
    ['user_id' => 20, 'chat_id' => -100123, 'message_id' => 2, 'reply_to_message_id' => 1, 'type' => 'text'],
    ['user_id' => 30, 'chat_id' => -100123, 'message_id' => 3, 'reply_to_message_id' => 2, 'type' => 'text'],
    ['user_id' => 20, 'chat_id' => -100123, 'message_id' => 4, 'reply_to_message_id' => 1, 'type' => 'text'],
];
$lookup = [];
foreach ($messages as $message) {
    $lookup[$message['chat_id'] . ':' . $message['message_id']] = $message;
}
$replySummary = $invoke('summarizeReplies', [$messages, $lookup, $lookup]);

$editSummary = $invoke('summarizeEdits', [[
    ['user_id' => 10, 'chat_id' => -100123, 'message_id' => 1],
    ['user_id' => 10, 'chat_id' => -100123, 'message_id' => 1],
    ['user_id' => 20, 'chat_id' => -100123, 'message_id' => 2],
]]);

$reactionSummary = $invoke('summarizeReactions', [[
    ['message_user_id' => 10, 'actor_type' => 'user', 'actor_id' => 20, 'reaction_key' => 'emoji:❤', 'chat_id' => -100123, 'message_id' => 1],
    ['message_user_id' => 10, 'actor_type' => 'user', 'actor_id' => 20, 'reaction_key' => 'emoji:🔥', 'chat_id' => -100123, 'message_id' => 1],
    ['message_user_id' => 10, 'actor_type' => 'user', 'actor_id' => 30, 'reaction_key' => 'emoji:👍', 'chat_id' => -100123, 'message_id' => 1],
    ['message_user_id' => 20, 'actor_type' => 'user', 'actor_id' => 10, 'reaction_key' => 'emoji:❤', 'chat_id' => -100123, 'message_id' => 2],
]]);

$channelMessages = [
    ['user_id' => 777000, 'chat_id' => -100123, 'message_id' => 5, 'reply_to_message_id' => null, 'type' => 'text'],
    ['user_id' => 40, 'chat_id' => -100123, 'message_id' => 6, 'reply_to_message_id' => 5, 'type' => 'text'],
];
$channelLookup = [];
foreach ($channelMessages as $message) {
    $channelLookup[$message['chat_id'] . ':' . $message['message_id']] = $message;
}
$channelReplySummary = $invoke('summarizeReplies', [$channelMessages, $channelLookup, $channelLookup]);
$channelReactionSummary = $invoke('summarizeReactions', [[
    ['message_user_id' => 777000, 'actor_type' => 'user', 'actor_id' => 20, 'reaction_key' => 'emoji:❤', 'chat_id' => -100123, 'message_id' => 5],
]]);

$messageLink = $invoke('buildMessageLink', [-100123, 42]);
$statsSource = file_get_contents(__DIR__ . '/../Stats.php');

$checks = [
    'sent replies are counted for the replying user' =>
        ($replySummary['stats']['replies_sent'][20] ?? 0) === 2 &&
        ($replySummary['stats']['replies_sent'][30] ?? 0) === 1,
    'received replies are attributed to the parent author' =>
        ($replySummary['stats']['replies_received'][10] ?? 0) === 2 &&
        ($replySummary['stats']['replies_received'][20] ?? 0) === 1,
    'longest reply chain identifies its starter' =>
        ($replySummary['longest_chain']['count'] ?? 0) === 3 &&
        ($replySummary['longest_chain']['starter_id'] ?? 0) === 10 &&
        ($replySummary['longest_chain']['first_message_id'] ?? 0) === 1,
    'repeated edits of one message count once' =>
        ($editSummary[10] ?? 0) === 1 && ($editSummary[20] ?? 0) === 1,
    'reaction summary preserves the most reacted message' =>
        ($reactionSummary['top_message']['message_id'] ?? 0) === 1 &&
        ($reactionSummary['top_message']['recipient_user_id'] ?? 0) === 10 &&
        ($reactionSummary['top_message']['count'] ?? 0) === 3,
    'reaction totals remain attributed to recipients and actors' =>
        ($reactionSummary['stats']['reactions_received'][10] ?? 0) === 3 &&
        ($reactionSummary['stats']['reactions_given'][20] ?? 0) === 2,
    'multiple active reactions from one actor are summed' =>
        ($reactionSummary['stats']['reactions_given'][20] ?? 0) === 2,
    'replies to the Telegram channel are excluded completely' =>
        ($channelReplySummary['stats'] ?? []) === [] &&
        ($channelReplySummary['longest_chain'] ?? null) === null,
    'reactions on Telegram channel posts are excluded completely' =>
        ($channelReactionSummary['stats'] ?? []) === [] &&
        ($channelReactionSummary['top_message'] ?? null) === null,
    'private supergroup message link is generated' =>
        $messageLink === 'https://t.me/c/123/42',
    'top message is rendered inline with received reactions' =>
        str_contains($statsSource, "'stats.top_message'") &&
        str_contains(file_get_contents(__DIR__ . '/../translations/ru/stats.php'), 'топ-сообщение</a> от {name}'),
    'reaction statistics use current state instead of add-only audit events' =>
        str_contains($statsSource, "select('bot_message_reactions'") &&
        !str_contains($statsSource, "'action' => 'add'"),
    'reply chain is rendered after the combo streak' =>
        strpos($statsSource, "'stats.combo_title'") <
        strpos($statsSource, "'stats.chain_title'"),
    'reply chain names its starter' =>
        str_contains($statsSource, "'stats.started', ['name' => \$starterMention]"),
];

foreach ($checks as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAILED: {$description}\n");
        exit(1);
    }
    echo "PASS: {$description}\n";
}

echo "Stats social highlights tests passed.\n";
