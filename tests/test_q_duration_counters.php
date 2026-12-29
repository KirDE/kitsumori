<?php
declare(strict_types=1);

require_once __DIR__ . '/../Bot.php';
require_once __DIR__ . '/../IncomingMessage.php';
require_once __DIR__ . '/../Modules/Module.php';
require_once __DIR__ . '/../Modules/QuestionModule.php';
require_once __DIR__ . '/../Helpers/StringsHelper.php';
require_once __DIR__ . '/../Helpers/SocialContextRetriever.php';

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\ChatClock;
use kirde\KobametalBot\Modules\QuestionModule;
use kirde\KobametalBot\Helpers\SocialContextRetriever;

final class DurationDb
{
    public array $queries = [];
    public function query(string $sql, array $params): object
    {
        $this->queries[] = [$sql, $params];
        $rows = [];
        if (str_contains($sql, 'LOWER(user_username)')) {
            $rows = [['user_id' => 810000027, 'user_username' => 'demo_vesta']];
        } elseif (isset($params[':duration_user_id'])) {
            $rows = [
                ['message_id' => 862323, 'user_id' => 810000027, 'type' => 'text', 'message' => 'грущу без Мики день 75', 'date' => '2026-10-13 14:02:50'],
                ['message_id' => 859860, 'user_id' => 810000027, 'type' => 'text', 'message' => 'грущу без Мики день 70', 'date' => '2026-10-08 17:13:31'],
                ['message_id' => 842498, 'user_id' => 810000027, 'type' => 'photo', 'message' => json_encode(['_format' => 'telegram_message_v1', 'file_id' => 'day999', 'text' => 'грущу без Мики день 46']), 'date' => '2026-09-14 14:23:52'],
                ['message_id' => 808776, 'user_id' => 810000027, 'type' => 'text', 'message' => 'мне грустно без знакомой Мики :с', 'date' => '2026-08-07 10:03:56'],
                ['message_id' => 808775, 'user_id' => 810000027, 'type' => 'photo', 'message' => json_encode(['_format' => 'telegram_message_v1', 'file_id' => 'день 999', 'text' => 'Мика']), 'date' => '2026-08-07 10:02:56'],
            ];
        }
        return new class($rows) {
            public function __construct(private array $rows) {}
            public function fetchAll(int $mode): array { return $this->rows; }
        };
    }
    public function get(string $table, mixed $columns, array $where): mixed
    {
        return $table === 'bot_users' ? ['user_id' => 810000027, 'user_username' => 'demo_vesta'] : null;
    }
}
final class DurationBot extends Bot
{
    public function __construct() {}
    public function getDbPrefix(): string { return 'test_'; }
}

$db = new DurationDb();
$retriever = new SocialContextRetriever($db, 'test_', '@FixtureBot');
$question = 'сколько дней уже @demo_vesta грустит без Мики';
$result = $retriever->retrieve(-1009000000004, 862702, $question, null, null);
$counters = $result['duration_counters'];
$bot = new DurationBot();
$bot->botName = '@FixtureBot';
$bot->db = $db;
$module = new QuestionModule($bot);
$context = (new ReflectionMethod(QuestionModule::class, 'buildSocialContext'))->invoke($module,
    -1009000000004, 862702, $question, null, null, [862323]);
date_default_timezone_set('UTC');
$clock = new ChatClock('Europe/Berlin', strtotime('2026-10-13 23:30:00 UTC'), 'UTC');
$time = $clock->context(strtotime('2026-10-12 22:30:00 UTC'));
$fallback = ChatClock::forMessage($bot, ['date'=>strtotime('2026-10-14 13:21:25 UTC'), 'chat'=>['id'=>-100]])->context();
$durationQuery = array_values(array_filter($db->queries, fn(array $q): bool => isset($q[1][':duration_user_id'])))[0];
$assertions = [
    'newest authored counter wins over stale 70 and generic sadness' => array_column($counters, 'counter_days') === [75, 70, 46],
    'caption counter decoded, file metadata ignored' => $counters[2]['plain_text'] === 'грущу без Мики день 46',
    'search scopes author, chat, bot, before-question boundary' =>
        str_contains($durationQuery[0], 'user_id = :duration_user_id') &&
        str_contains($durationQuery[0], 'message_id < :before_message_id') &&
        $durationQuery[1][':duration_user_id'] === '810000027' &&
        $durationQuery[1][':chat_id'] === '-1009000000004' && $durationQuery[1][':before_message_id'] === 862702,
    'state inflections and intent words cannot drown out subject' => $durationQuery[1][':duration_search'] === 'мики*',
    'source date and newest counter retained even if dialog excludes duplicate' =>
        str_contains($context, '2026-10-13 14:02:50 — Message 862323') && str_contains($context, 'explicit day counter: 75'),
    'self-reports not counted as one observed day or proven emotions' => str_contains($context, "continuation of the author's counter"),
    'Telegram instant determines local day across midnight' => str_contains($time, 'Current question time: 2026-10-14 01:30:00 +02:00 (Europe/Berlin)')
        && str_contains($time, 'Yesterday = 2026-10-13, today = 2026-10-14, tomorrow = 2026-10-15'),
    'reply instant and offset-aware sources converted while unzoned history stays raw' =>
        str_contains($time, 'Directly replied-to Telegram message time: 2026-10-13 00:30:00 +02:00')
        && $clock->archiveTime('2026-10-13T23:30:00Z') === '2026-10-14 01:30:00 +02:00'
        && $clock->archiveTime('2026-10-13 23:30:00') === '2026-10-13 23:30:00',
    'fallback date is explicit with timezone uncertainty' => str_contains($fallback, '2026-10-14 13:21:25 +00:00') && str_contains($fallback, 'historical storage timezone is unknown'),
    'multiple participants not silently reduced to first handle' =>
        $retriever->retrieve(-100, 99, 'сколько дней @demo_vesta и @other_user грустят без Мики', null, null)['duration_counters'] === [],
    'appended unrelated dialog does not trigger duration search' =>
        $retriever->retrieve(-100, 99, "Кто такая Мика\n" . $question, null, null)['duration_counters'] === [],
];
foreach ($assertions as $description => $passed) {
    if (!$passed) { fwrite(STDERR, "FAIL: $description\n"); exit(1); }
    echo "PASS: $description\n";
}
