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
        if (str_contains($sql, 'LOWER(COALESCE(user_first_name')) {
            return in_array('ihor', $params, true)
                ? new SocialContextStatement([
                    [
                        'user_id' => 5,
                        'user_first_name' => 'Ihor',
                        'user_last_name' => 'Example',
                        'user_username' => 'DemoRiver007',
                    ],
                    [
                        'user_id' => 6,
                        'user_first_name' => 'Игорь',
                        'user_last_name' => '',
                        'user_username' => '',
                    ],
                ])
                : new SocialContextStatement([]);
        }
        if (str_contains($sql, 'MAX(message_id) AS last_message_id')) {
            return new SocialContextStatement([[
                'last_message_id' => ($params[':activity_user_id'] ?? null) === '5' ? 90 : 12,
            ]]);
        }
        if (str_contains($sql, 'REGEXP :activity_pattern')) {
            return new SocialContextStatement([
                ['message_id' => 80, 'user_id' => 5, 'type' => 'text', 'message' => 'Пиво завтра', 'date' => '2026-09-13 19:00:00'],
                ['message_id' => 76, 'user_id' => 5, 'type' => 'text', 'message' => '3,5 литра пива', 'date' => '2026-09-09 19:00:00'],
                ['message_id' => 77, 'user_id' => 5, 'type' => 'text', 'message' => 'Всего лишь 3 пивка', 'date' => '2026-09-10 19:00:00'],
                ['message_id' => 78, 'user_id' => 5, 'type' => 'text', 'message' => 'Средняя пшеничка', 'date' => '2026-09-11 19:00:00'],
                ['message_id' => 79, 'user_id' => 5, 'type' => 'text', 'message' => 'Четвёртый портер', 'date' => '2026-09-12 19:00:00'],
            ]);
        }
        if (str_contains($sql, 'LOWER(user_username)')) {
            return new SocialContextStatement([
                ['user_id' => 2, 'user_username' => 'akula_demo'],
                ['user_id' => 1, 'user_username' => 'DemoObserver'],
            ]);
        }
        if (str_contains($sql, 'MATCH(m.message)')) {
            if (($params[':search_match'] ?? '') === 'игор*') {
                return new SocialContextStatement([[
                    'message_id' => 81,
                    'user_id' => 5,
                    'message' => 'Ты сейчас про Игоря говоришь?',
                    'parent_message_id' => 80,
                    'parent_user_id' => 6,
                    'parent_message' => 'Ну 3.5 литра за вечер вроде бы нормально.',
                    'relevance' => 1.0,
                ]]);
            }
            if (str_contains((string)($params[':search_match'] ?? ''), 'игор*')) {
                return new SocialContextStatement([[
                    'message_id' => 82,
                    'user_id' => 7,
                    'message' => 'Пока не бухали.',
                    'parent_message_id' => 79,
                    'parent_user_id' => 8,
                    'parent_message' => 'Мы вместе бухали.',
                    'relevance' => 20.0,
                ]]);
            }
            if (str_contains($sql, 'm.date DESC, relevance DESC')) {
                return new SocialContextStatement([[
                    'message_id' => 90,
                    'user_id' => 3,
                    'message' => 'Акула купила билет.',
                    'parent_message_id' => 89,
                    'parent_user_id' => 1,
                    'parent_message' => 'Ладно, @akula_demo, но спросим и @DemoObserver',
                    'relevance' => 2.0,
                ]]);
            }
            return new SocialContextStatement([[
                'message_id' => 50,
                'user_id' => 2,
                'message' => 'Акула акула акула акула.',
                'parent_message_id' => null,
                'parent_user_id' => null,
                'parent_message' => null,
                'relevance' => 50.0,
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
$retriever = new SocialContextRetriever($db, 'test_', '@FixtureBot',['другой']);
$terms = SocialContextRetriever::extractTerms('Другой, кто такая Акула и почему её так называют?',['другой']);
$result = $retriever->retrieve(-100, 100, 'Кто такая акула?', 1, 2);
$quantityResult = $retriever->retrieve(-100, 100, 'Другой, сколько бухал Игорь?', 1, null);
$drinkingResult = $retriever->retrieve(-100, 100, 'Другой, сколько дней пьёт Игорь?', 1, null);
$migration = file_get_contents(__DIR__ . '/../migrations/012_social_context_search.sql');
$deploySmoke = file_get_contents(__DIR__ . '/../cli_social_context_smoke.php');
$questionSource = file_get_contents(__DIR__ . '/../Modules/QuestionModule.php');

$assertions = [
    'rare local entity is selected for retrieval' => in_array('акула', $terms, true),
    'question and koba stop words are excluded' =>
        !in_array('коба', $terms, true) && !in_array('кто', $terms, true) && !in_array('такая', $terms, true),
    'quantity question word is excluded from topical terms' =>
        !in_array('сколько', $quantityResult['terms'], true) &&
        $quantityResult['terms'] === ['игорь', 'бухал'],
    'Russian inflections use a conservative fulltext prefix' =>
        SocialContextRetriever::buildBooleanSearch(['акула']) === 'акул*' &&
        SocialContextRetriever::buildBooleanSearch(['акулой']) === 'акул*' &&
        SocialContextRetriever::buildBooleanSearch(['игорь']) === 'игор*',
    'historical topic search uses fulltext and current chat boundary' =>
        str_contains($db->queries[0][0], 'MATCH(m.message)') &&
        ($db->queries[0][1][':chat_id'] ?? null) === '-100' &&
        ($db->queries[0][1][':before_message_id'] ?? null) === 100,
    'retrieval includes historical evidence' =>
        ($result['topic_episodes'][0]['message_id'] ?? null) === 90,
    'resolved username near a matching reply outranks repeated keywords' =>
        ($result['entity_links'][0]['username'] ?? null) === 'akula_demo' &&
        ($result['entity_links'][0]['user_id'] ?? null) === 2 &&
        ($result['entity_links'][0]['parent_message_id'] ?? null) === 89 &&
        count($result['entity_links']) === 1,
    'resolved identity is explicitly labelled in the model context' =>
        str_contains($questionSource, 'Resolved participant identity evidence:') &&
        str_contains($questionSource, "' resolves to User ['"),
    'topic retrieval combines relevance and recency candidate pools' =>
        count(array_filter(array_slice($db->queries, 0, 6), static fn (array $query): bool =>
            str_contains($query[0], 'MATCH(m.message)')
        )) >= 2,
    'per-term pool preserves named quantitative evidence' =>
        ($quantityResult['topic_episodes'][0]['message_id'] ?? null) === 81 &&
        str_contains((string)($quantityResult['topic_episodes'][0]['parent_message'] ?? ''), '3.5'),
    'capitalized name resolves through Igor-Ihor profile variants' =>
        count($quantityResult['named_participants'] ?? []) === 1 &&
        ($quantityResult['named_participants'][0]['user_id'] ?? null) === 5 &&
        ($quantityResult['named_participants'][0]['term'] ?? null) === 'игорь',
    'resolved participant activity is grouped into dated evidence' =>
        count($quantityResult['entity_activity'] ?? []) === 4 &&
        ($quantityResult['entity_activity'][0]['message_id'] ?? null) === 79 &&
        ($quantityResult['entity_activity'][3]['message_id'] ?? null) === 76,
    'future activity is excluded and consecutive lower bound is calculated' =>
        ($quantityResult['entity_activity_summary']['days'] ?? null) === 4 &&
        ($quantityResult['entity_activity_summary']['from'] ?? null) === '2026-09-09' &&
        ($quantityResult['entity_activity_summary']['to'] ?? null) === '2026-09-12',
    'present-tense drinking form activates dated participant evidence' =>
        ($drinkingResult['entity_activity_summary']['days'] ?? null) === 4,
    'duration answers are postconditioned on the computed lower bound' => (static function () use ($questionSource): bool {
        if (!str_contains($questionSource, 'enforceConsecutiveActivityAnswer')) {
            return false;
        }
        require_once __DIR__ . '/../Modules/Module.php';
        require_once __DIR__ . '/../Modules/QuestionModule.php';
        $method = new ReflectionMethod(kirde\KobametalBot\Modules\QuestionModule::class, 'enforceConsecutiveActivityAnswer');
        $answer = $method->invoke(
            null,
            "Два дня.\n— Другой-метал",
            'Другой, сколько дней пьёт Игорь?',
            'Conservative consecutive lower bound from these dated messages: 4 days, 2026-09-09 through 2026-09-12.'
        );
        return str_contains($answer, '**4 дня подряд — 09.09–12.09**') &&
            !str_contains($answer, 'Два дня') && str_ends_with($answer, '— Другой-метал');
    })(),
    'legacy evidence labels retained, q uses demand-driven tools instead of eager dialogue search' =>
        str_contains($questionSource, 'matches registered Telegram profile User [') &&
        str_contains($questionSource, 'Recent dated activity from the resolved participant') &&
        str_contains($questionSource, 'HistoryTools::instructions()') &&
        !str_contains($questionSource, '$dialogSearchContext'),
    'retrieval includes direct exchanges for the active pair' =>
        ($result['pair_exchanges'][0]['message_id'] ?? null) === 40,
    'retrieval includes reply-author style evidence' =>
        ($result['reply_author_examples'][0]['message_id'] ?? null) === 30,
    'invalid table prefix is rejected' => (static function (): bool {
        try {
            new SocialContextRetriever(new SocialContextDb(), 'bad-prefix;', '@FixtureBot',['другой']);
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
