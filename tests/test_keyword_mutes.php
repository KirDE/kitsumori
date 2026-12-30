<?php

declare(strict_types=1);

namespace kirde\KobametalBot;

use kirde\KobametalBot\Helpers\RuntimeConfig;
use Medoo\Medoo;
use PDO;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

require dirname(__DIR__) . '/vendor/autoload.php';

function time(): int { return KeywordMuteBot::$now; }

function checkMute(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

final class KeywordMuteBot extends Bot
{
    public static int $now;
    public string|false $role = 'member';
    public array $response = ['ok' => true, 'result' => true];
    public array $requests = [], $logs = [];

    public function __construct(Medoo $db, string $name)
    {
        $this->db = $db;
        $this->botName = $name;
        $this->urlBase = 'https://fixture.invalid';
        $this->chatActions = new ChatActions($this);
    }

    public function deliver(int $chat, int $message, int $user = 42): void
    {
        $this->chatId = $chat;
        $this->userId = $user;
        $this->messageId = $message;
        $this->incomingMessage = new IncomingMessage('fixture', json_encode(['message' => [
            'chat' => ['id' => $chat, 'type' => 'supergroup'], 'message_id' => $message,
            'from' => ['id' => $user], 'text' => 'fixture',
        ]], JSON_THROW_ON_ERROR));
        $this->chatActions->keywordCheck('fixture');
    }

    public function themeProfile(int|string|null $chatId = null): array
    {
        $rule = ['keywords' => ['fixture'], 'match' => 'exact', 'reply' => 'test', 'mute_seconds' => 60];
        return ['keywords' => [$rule, $rule]]; // Overlapping rules cannot restrict twice.
    }

    public function getDbPrefix(): string { return 'ci_'; }
    public function checkMemberStatus($chatId, $userId, ?array &$memberUser = null) { return $this->role; }
    public function sendMessage($text, $param = []) { return ['ok' => true]; }
    public function log($text) { $this->logs[] = $text; }
    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string { return $key; }

    protected function send($url, $postString, $retries = 0)
    {
        $this->requests[] = [$url, $postString['chat_id'], $postString['user_id'], $postString['until_date'] - time()];
        if (isset($this->response['throw'])) { throw new RuntimeException('fixture transport disconnected'); }
        return $this->response;
    }

    public function successes(): int
    {
        return count(array_filter($this->logs, static fn($line) => str_starts_with($line, 'muteUser: muted ')));
    }
}

date_default_timezone_set('UTC');
KeywordMuteBot::$now = strtotime('2026-03-29 21:59:30 UTC'); // Berlin is UTC+2 after the DST change.
$pdo = new PDO('sqlite::memory:');
$db = new Medoo(['type' => 'sqlite', 'pdo' => $pdo, 'prefix' => 'ci_']);
$pdo->exec('CREATE TABLE ci_bot_state(bot_name, state, value, PRIMARY KEY(bot_name, state));
    CREATE TABLE ci_bot_chat_settings(bot_name, chat_id INTEGER, config_json, revision);
    CREATE TABLE ci_bot_messages(id, bot_name, user_id, type, message_id, message, chat_id, reply_to_message_id, date);
    CREATE TABLE ci_bot_settings(bot_name, user_id, setting, value)');
$db->insert('bot_chat_settings', ['bot_name' => 'one', 'chat_id' => -501, 'revision' => 1,
    'config_json' => '{"timezone":"Europe/Berlin"}']);
$a = new KeywordMuteBot($db, 'one');
$b = new KeywordMuteBot($db, 'two');
$a->setState('mute_count_42', 17);
$a->deliver(-501, 1);
$a->deliver(-501, 2);
$a->deliver(-501, 1);
$a->deliver(-502, 1);
$a->deliver(-501, 3, 43);
$b->deliver(-501, 1);
$endpoint = 'https://fixture.invalid/restrictChatMember';
checkMute($a->requests === [
    [$endpoint, -501, 42, 75], [$endpoint, -501, 42, 135],
    [$endpoint, -502, 42, 75], [$endpoint, -501, 43, 75],
] && $b->requests === [[$endpoint, -501, 42, 75]], 'independent bots, chats and users, out-of-order duplicate');
checkMute($a->successes() === 4 && $b->successes() === 1, 'one success log per confirmed restriction');

// Run a real report with an empty archive and no subscribers, without loading external configuration.
(new ReflectionProperty(RuntimeConfig::class, 'config'))->setValue(null, ['alertChatId' => -501]);
$alerts = (new ReflectionClass(BotAlerts::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(BotAlerts::class, 'bot'))->setValue($alerts, $a);
$_GET['alert'] = 'stats';
checkMute($alerts->processAlert() && (int)$a->getState('mute_count_42') === 17, 'report keeps legacy counters intact');

$a = new KeywordMuteBot($db, 'one');
$a->deliver(-501, 2);
foreach (['administrator', 'creator', false] as $i => $role) {
    $a->role = $role;
    $a->deliver(-501, 10 + $i);
}
checkMute(!$a->requests, 'restart, admin, creator and unknown membership must not send a restriction');
$a->role = 'member';
$failures = [
    ['ok' => false, 'result' => true], ['ok' => true, 'result' => false],
    ['ok' => true], ['ok' => true, 'result' => 1], ['ok' => true, 'result' => true, 'delivery_uncertain' => true],
    ['throw' => true],
];
foreach ($failures as $i => $response) {
    $a->response = $response;
    $a->deliver(-501, 20 + $i);
}
$a->response = ['ok' => true, 'result' => true];
$a->deliver(-501, 24);
checkMute(!$a->successes() && $a->requests === array_fill(0, count($failures), [$endpoint, -501, 42, 195]),
    'report, skips, failures and ambiguous retries do not reset or advance escalation, or log success');
$a->deliver(-501, 30);
checkMute(end($a->requests) === [$endpoint, -501, 42, 195] && $a->successes() === 1, 'confirmed third mute');

KeywordMuteBot::$now += 60;
$a->deliver(-501, 30);
$a->deliver(-501, 31);
$a->deliver(-502, 31);
checkMute(array_slice($a->requests, -2) === [[$endpoint, -501, 42, 75], [$endpoint, -502, 42, 135]]
    && $a->successes() === 3, 'local midnight expires only that chat and preserves duplicate protection');
KeywordMuteBot::$now += 86400;
$a->deliver(-502, 32);
checkMute(end($a->requests) === [$endpoint, -502, 42, 75], 'rollover without a report');
echo "Keyword mute escalation tests passed.\n";
