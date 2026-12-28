<?php

declare(strict_types=1);

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Stats;
use Medoo\Medoo;

require_once dirname(__DIR__) . '/vendor/autoload.php';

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

final class StatsPingFixtureBot extends Bot
{
    public function __construct()
    {
        $this->botName = '@FixtureStats';
        $this->db = new Medoo([
            'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'test_', 'error' => PDO::ERRMODE_EXCEPTION,
        ]);
        $this->db->pdo->exec('CREATE TABLE test_bot_messages (
            id INTEGER PRIMARY KEY, bot_name TEXT, chat_id INTEGER, user_id INTEGER,
            message_id INTEGER, reply_to_message_id INTEGER, type TEXT, message TEXT, date TEXT
        )');
        $this->db->pdo->exec('CREATE TABLE test_bot_users (
            bot_name TEXT, user_id INTEGER, user_username TEXT, user_first_name TEXT, user_last_name TEXT
        )');
        $this->db->pdo->exec('CREATE TABLE test_bot_token_ledger (
            bot_name TEXT, user_id INTEGER, chat_id INTEGER, ref_id INTEGER, amount_milli INTEGER,
            reason TEXT, created_at TEXT
        )');
        $this->db->pdo->exec('CREATE TABLE test_bot_message_edits (
            bot_name TEXT, user_id INTEGER, chat_id INTEGER, message_id INTEGER, edit_date TEXT
        )');
        $this->db->pdo->exec('CREATE TABLE test_bot_message_reactions (
            bot_name TEXT, message_user_id INTEGER, actor_type TEXT, actor_id INTEGER, chat_id INTEGER,
            message_id INTEGER, reaction_key TEXT, created_at TEXT
        )');
    }

    public function chatLocale(int|string|null $chatId = null): string
    {
        return 'ru';
    }

    public function themeProfile(int|string|null $chatId = null): array
    {
        return [];
    }

    public function archive(int $chat, int $user, string $type, string $message, string $date, ?string $bot = null): void
    {
        static $messageId = 0;
        $this->db->insert('bot_messages', [
            'bot_name' => $bot ?? $this->botName, 'chat_id' => $chat, 'user_id' => $user,
            'message_id' => ++$messageId, 'type' => $type, 'message' => $message, 'date' => $date,
        ]);
    }

    public function profile(int $user, string $name, ?string $bot = null): void
    {
        $this->db->insert('bot_users', [
            'bot_name' => $bot ?? $this->botName, 'user_id' => $user,
            'user_username' => $name, 'user_first_name' => 'Fixture',
        ]);
    }
}

$bot = new StatsPingFixtureBot();
$chat = -100101;
$otherChat = -100202;
$emptyPingChat = -100303;
$date = '2024-06-15 12:00:00';
$earlier = '2024-05-01 12:00:00';
$from = '2024-06-01 00:00:00';
$to = '2024-06-30 23:59:59';
$otherBot = '@FixtureOther';

$bot->profile(10, 'SenderName');
$bot->profile(20, 'TargetName');
$bot->profile(30, 'OutsideChat');
$bot->profile(40, 'ForeignHistory');
$bot->profile(50, 'ForeignProfile', $otherBot);
$bot->profile(60, 'AmbiguousName');
$bot->profile(61, 'ambiguousname');

$bot->archive($chat, 20, 'text', 'Earlier activity', $earlier);
$bot->archive($otherChat, 30, 'text', 'Earlier activity elsewhere', $earlier);
$bot->archive($chat, 40, 'text', 'Earlier activity of another bot', $earlier, $otherBot);
$bot->archive($chat, 50, 'text', 'Earlier activity without a local profile', $earlier);
$bot->archive($chat, 60, 'text', 'Earlier activity', $earlier);
$bot->archive($chat, 61, 'text', 'Earlier activity', $earlier);
$bot->archive($chat, 20, 'text', '@SenderName outside report', $earlier);

$bot->archive($chat, 10, 'text', '👋 (@targetNAME), @TargetName! @SenderName @OutsideChat @ForeignHistory @ForeignProfile @AmbiguousName @UnknownName', $date);
$bot->archive($chat, 10, 'bot_command', '/help@TargetName @TargetName', $date);
$bot->archive($chat, 10, 'text', 'person+@TargetName.test https://example.test/?to=@TargetName t.me/@TargetName tg://resolve?name=@TargetName x@TargetName @@TargetName @TargetName_suffix', $date);
$bot->archive($chat, 10, 'pinned_message', '@TargetName', $date);
$bot->archive($chat, 777000, 'text', '@TargetName', $date);
$bot->archive($chat, 10, 'photo', '@TargetName', $date); // Legacy file ID.
$bot->archive($chat, 20, 'text', '@SenderName', $date, $otherBot);
$bot->archive($chat, 20, 'text', '@SenderName', $date);
$bot->archive($otherChat, 10, 'text', '@TargetName @OutsideChat', $date);
$bot->archive($emptyPingChat, 10, 'text', '@SenderName @OutsideChat', $date);

foreach ([
    ['photo' => [['file_id' => 'fixture_photo']], 'caption' => 'Caption @TARGETname'],
    ['rich_message' => ['blocks' => [['text' => 'Rich @TargetName']]]],
] as $message) {
    $incoming = new IncomingMessage($bot->botName, json_encode(['message' => $message], JSON_THROW_ON_ERROR));
    $bot->archive($chat, 10, $incoming->type, $incoming->dbMessage, $date);
}

$stats = new Stats($bot);
$chatStats = $stats->countMessagesByTypeAndUser(24, $chat, $from, $to);
$allChats = $stats->countMessagesByTypeAndUser(24, null, $from, $to);
$zeroPings = $stats->countMessagesByTypeAndUser(24, $emptyPingChat, $from, $to);
$monthly = $stats->generateTopMessage(0, $chat, $from, $to);
$bot->archive($chat, 10, 'text', '@TargetName', date('Y-m-d H:i:s'));
$daily = $stats->generateTopMessage(24, $chat);

$checks = [
    'count each mention in text, commands, captions and rich messages for its author' =>
        ($chatStats['pings'] ?? []) === [10 => 5, 20 => 1],
    'resolve participants within each chat when aggregating across chats' =>
        ($allChats['pings'] ?? []) === [10 => 6, 20 => 1],
    'omit the category when there are no pings' =>
        !isset($zeroPings['pings']),
    'render the localized leaderboard row in the period report' =>
        preg_match('~🔔 <b>Пинги:</b> [^\n]*tg://user\?id=10[^\n]* — 5 шт\.~u', $monthly) === 1,
    'render the same category in the daily report using its own time window' =>
        preg_match('~🔔 <b>Пинги:</b> [^\n]*tg://user\?id=10[^\n]* — 1 шт\.~u', $daily) === 1,
];

foreach ($checks as $description => $passed) {
    if (!$passed) {
        throw new RuntimeException('FAILED: ' . $description);
    }
    echo "PASS: {$description}\n";
}

echo "Stats social highlights tests passed.\n";
