<?php

declare(strict_types=1);

require_once __DIR__ . '/../Helpers/SocialContextRetriever.php';

use kirde\KobametalBot\Helpers\SocialContextRetriever;

final class SocialContextStatement
{
    public function __construct(private array $rows)
    {
    }

    public function fetchAll(int $mode): array
    {
        return $this->rows;
    }
}

final class SocialContextDb
{
    public array $queries = [];

    public function query(string $sql, array $params): SocialContextStatement
    {
        $this->queries[] = [$sql, $params];
        if (str_contains($sql, 'MATCH(m.message)')) {
            return new SocialContextStatement([[
                'message_id' => 50,
                'user_id' => 2,
                'message' => 'Акулу так прозвали после поездки.',
                'parent_message_id' => 49,
                'parent_user_id' => 3,
                'parent_message' => 'Почему именно акула?',
            ]]);
        }
        if (str_contains($sql, 'AND m.user_id = :reply_user')) {
            return new SocialContextStatement([[
                'message_id' => 30,
                'user_id' => 2,
                'message' => 'Сухая шутка без смайлика.',
                'parent_message_id' => 29,
                'parent_user_id' => 4,
                'parent_message' => 'Ты серьёзно?',
            ]]);
        }
        return new SocialContextStatement([[
            'message_id' => 40,
            'user_id' => 1,
            'message' => 'Да я же шучу.',
            'parent_message_id' => 39,
            'parent_user_id' => 2,
            'parent_message' => 'Опять начинаешь?',
        ]]);
    }
}

$db = new SocialContextDb();
$retriever = new SocialContextRetriever($db, 'test_', '@KobaMetalBot');
$terms = SocialContextRetriever::extractTerms('Коба, кто такая Акула и почему её так называют?');
$result = $retriever->retrieve(-100, 100, 'Кто такая акула?', 1, 2);
$migration = file_get_contents(__DIR__ . '/../migrations/012_social_context_search.sql');
$deploySmoke = file_get_contents(__DIR__ . '/../cli_social_context_smoke.php');

$assertions = [
    'rare local entity is selected for retrieval' => in_array('акула', $terms, true),
    'question and koba stop words are excluded' =>
        !in_array('коба', $terms, true) && !in_array('кто', $terms, true) && !in_array('такая', $terms, true),
    'Russian inflections use a conservative fulltext prefix' =>
        SocialContextRetriever::buildBooleanSearch(['акула']) === 'акул*' &&
        SocialContextRetriever::buildBooleanSearch(['акулой']) === 'акул*',
    'historical topic search uses fulltext and current chat boundary' =>
        str_contains($db->queries[0][0], 'MATCH(m.message)') &&
        ($db->queries[0][1][':chat_id'] ?? null) === '-100' &&
        ($db->queries[0][1][':before_message_id'] ?? null) === 100,
    'retrieval includes historical evidence' =>
        ($result['topic_episodes'][0]['message_id'] ?? null) === 50,
    'retrieval includes direct exchanges for the active pair' =>
        ($result['pair_exchanges'][0]['message_id'] ?? null) === 40,
    'retrieval includes reply-author style evidence' =>
        ($result['reply_author_examples'][0]['message_id'] ?? null) === 30,
    'invalid table prefix is rejected' => (static function (): bool {
        try {
            new SocialContextRetriever(new SocialContextDb(), 'bad-prefix;', '@KobaMetalBot');
            return false;
        } catch (RuntimeException) {
            return true;
        }
    })(),
    'migration creates a reusable fulltext history index' =>
        str_contains($migration, 'FULLTEXT INDEX IF NOT EXISTS `ft_bot_messages_message`'),
    'deploy smoke verifies the fulltext index type' =>
        str_contains($deploySmoke, "social_context_fulltext=ready") &&
        str_contains($deploySmoke, "Index_type"),
];

foreach ($assertions as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
    echo "PASS: {$description}\n";
}
