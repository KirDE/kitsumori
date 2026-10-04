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
        if (str_contains($sql, 'SELECT user_first_name, user_last_name')) {
            return new EarliestStatement([['user_first_name' => 'livya', 'user_last_name' => '']]);
        }
        if (str_contains($sql, 'message_id < :candidate_id')) {
            return new EarliestStatement([[
                'message_id' => 608582, 'user_id' => 810000027,
                'date' => '2026-02-11 21:04:31',
            ]]);
        }
        if (str_contains($sql, 'm.message LIKE :bot_word')) {
            if (str_contains($sql, 'MATCH(m.message) AGAINST (:profile_alias')) {
                return ($params[':profile_alias'] ?? null) === 'ливь*'
                    ? new EarliestStatement([
                        [
                            'message_id' => 608583, 'user_id' => 810000036,
                            'message' => 'А вы замечали, что ливья это бот?',
                            'date' => '2026-02-11 21:05:37', 'parent_user_id' => null,
                        ],
                        [
                            'message_id' => 715959, 'message' => 'ливязаместителю — бот',
                            'date' => '2026-05-10 09:12:31', 'parent_user_id' => null,
                        ],
                    ])
                    : new EarliestStatement([]);
            }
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
        count($queries) >= 4 &&
        str_contains($queries[0][0], 'MATCH(m.message) AGAINST (:handle') &&
        str_contains($queries[1][0], 'p.user_id = :target_user_id') &&
        str_contains($queries[1][0], 'm.message_id ASC') &&
        ($queries[1][1][':chat_id'] ?? null) === '-1009000000004' &&
        ($queries[1][1][':before_message_id'] ?? null) === 858248,
    'profile spelling variants find the earlier claim without @mention or reply' =>
        in_array('ливья', $evidence['aliases'], true) &&
        array_column($evidence['candidates'], 'message_id') === [608583, 769723, 858239] &&
        ($evidence['candidates'][0]['matched_profile_alias'] ?? null) === 'ливья' &&
        ($evidence['candidates'][0]['nearby_target_message_id'] ?? null) === 608582 &&
        ($evidence['candidates'][2]['parent_user_id'] ?? null) === 810000027 &&
        ($evidence['complete'] ?? false) === true,
    'ordinary questions do not run chronological searches' =>
        $normal['earliest_bot_mentions'] === null && count($queries) >= 4,
    'model receives source and parent identity, not an asserted claim' =>
        str_contains($questionSource, 'Chronological bot-related candidates') &&
        str_contains($questionSource, "these are NOT verified claims") &&
        str_contains($questionSource, 'are search hypotheses, not historical identity proof') &&
        str_contains($questionSource, 'A question or hypothesis about the target being a bot counts as a mention') &&
        str_contains($questionSource, "' by User ['") &&
        str_contains($questionSource, "' (reply to Message '") &&
        str_contains($questionSource, "'A search stream was truncated; do not assert the first occurrence.'") &&
        str_contains($questionSource, 'later omitted candidates cannot precede a verified earliest shown mention'),
];
foreach ($assertions as $label => $passed) {
    if (!$passed) { fwrite(STDERR, "FAIL: $label\n"); exit(1); }
    echo "PASS: $label\n";
}
