<?php

declare(strict_types=1);

require_once __DIR__ . '/../Helpers/SocialContextRetriever.php';

use kirde\KobametalBot\Helpers\SocialContextRetriever;

final class EarliestStatement
{
    public function __construct(private array $rows) {}
    public function fetchAll(int $mode): array { return $this->rows; }
}

final class EarliestDb
{
    public array $queries = [];

    public function query(string $sql, array $params): EarliestStatement
    {
        $this->queries[] = [$sql, $params];
        if (str_contains($sql, 'LOWER(user_username)')) {
            return new EarliestStatement([['user_id' => 810000027, 'user_username' => 'demo_vesta']]);
        }
        if (str_contains($sql, 'm.message LIKE :bot_word')) {
            if (str_contains($sql, 'MATCH(m.message) AGAINST (:handle')) {
                return new EarliestStatement([[
                    'message_id' => 73903, 'message' => '@demo_vesta твой макет саботирует',
                    'parent_user_id' => null,
                ]]);
            }
            return new EarliestStatement([
                [
                    'message_id' => 858239, 'user_id' => 810000036, 'message' => 'Да, ты идеальный бот😍',
                    'parent_message_id' => 858232, 'parent_user_id' => 810000027,
                    'parent_message' => 'Ссылка на песню', 'date' => '2026-10-04 11:38:36',
                ],
                [
                    'message_id' => 769723, 'user_id' => 810000036, 'message' => 'Ева не бот',
                    'parent_message_id' => 769719, 'parent_user_id' => 810000027,
                    'parent_message' => 'Полина', 'date' => '2026-07-03 09:32:36',
                ],
            ]);
        }
        return new EarliestStatement([]);
    }
}

$db = new EarliestDb();
$retriever = new SocialContextRetriever($db, 'test_', '@KobaMetalBot');
$result = $retriever->retrieve(-1009000000004, 858248,
    'первое упоминание в чате о том, что @demo_vesta бот', 810000036, null);
$evidence = $result['earliest_bot_mentions'];
$normal = $retriever->retrieve(-1009000000004, 858248, 'Коба, кто такая акула?', 810000036, null);
$queries = array_values(array_filter($db->queries, static fn(array $query): bool =>
    str_contains($query[0], 'm.message LIKE :bot_word')));
$questionSource = file_get_contents(__DIR__ . '/../Modules/QuestionModule.php');
$assertions = [
    'earliest mode recognizes a Cyrillic question and exact handle' =>
        ($evidence['handle'] ?? null) === 'demo_vesta' && ($evidence['user_id'] ?? null) === 810000027,
    'searches direct mentions and replies to the resolved participant' =>
        count($queries) === 2 &&
        str_contains($queries[0][0], 'MATCH(m.message) AGAINST (:handle') &&
        str_contains($queries[1][0], 'p.user_id = :target_user_id') &&
        str_contains($queries[1][0], 'm.message_id ASC') &&
        ($queries[1][1][':chat_id'] ?? null) === '-1009000000004' &&
        ($queries[1][1][':before_message_id'] ?? null) === 858248,
    'filters sabotage and chronologically orders candidate replies' =>
        array_column($evidence['candidates'], 'message_id') === [769723, 858239] &&
        ($evidence['candidates'][1]['parent_user_id'] ?? null) === 810000027 &&
        ($evidence['complete'] ?? false) === true,
    'ordinary questions do not run chronological searches' =>
        $normal['earliest_bot_mentions'] === null && count($queries) === 2,
    'model receives source and parent identity, not an asserted claim' =>
        str_contains($questionSource, 'Chronological bot-related candidates') &&
        str_contains($questionSource, "these are NOT verified claims") &&
        str_contains($questionSource, "' by User ['") &&
        str_contains($questionSource, "' (reply to Message '") &&
        str_contains($questionSource, "'The candidate list was capped; do not assert the first occurrence.'"),
];
foreach ($assertions as $label => $passed) {
    if (!$passed) { fwrite(STDERR, "FAIL: $label\n"); exit(1); }
    echo "PASS: $label\n";
}
