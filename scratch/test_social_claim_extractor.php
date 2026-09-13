<?php

declare(strict_types=1);

require_once __DIR__ . '/../Helpers/StringsHelper.php';
require_once __DIR__ . '/../Helpers/SocialClaimExtractor.php';

use kirde\KobametalBot\Helpers\SocialClaimExtractor;

final class ClaimStatement
{
    public function __construct(private array $rows = [])
    {
    }

    public function fetchAll(int $mode): array
    {
        return $this->rows;
    }
}

final class ClaimDb
{
    public array $queries = [];

    public function query(string $sql, array $params): ClaimStatement
    {
        $this->queries[] = [$sql, $params];
        return new ClaimStatement([]);
    }
}

$db = new ClaimDb();
$extractor = new SocialClaimExtractor($db, 'test_', '@KobaMetalBot');
$planCalls = 0;
$plan = $extractor->plan(
    'Коба, кто был в Турции?',
    static function (string $prompt, string $fixed, array $schema, string $name) use (&$planCalls): array {
        $planCalls++;
        return [
            'requires_claims' => true,
            'intent' => 'who visited a place',
            'relation' => 'visited',
            'object' => 'Turkey',
            'answer_mode' => 'list',
            'search_terms' => ['Турция', 'Турции', 'Стамбул'],
        ];
    }
);
$candidates = [
    [
        'message_id' => 9,
        'user_id' => 2,
        'user_first_name' => 'DemoShark',
        'user_last_name' => '',
        'user_username' => 'akula_demo',
        'message' => 'Я ещё не была в Турции.',
        'date' => '2026-06-01 10:00:00',
    ],
    [
        'message_id' => 10,
        'user_id' => 1,
        'user_first_name' => 'Rin',
        'user_last_name' => '',
        'user_username' => 'demo_visitor42',
        'message' => 'Если когда-то будет концерт в Турции и я поеду...',
        'date' => '2026-07-01 10:00:00',
    ],
    [
        'message_id' => 11,
        'user_id' => 2,
        'user_first_name' => 'DemoShark',
        'user_last_name' => '',
        'user_username' => 'akula_demo',
        'message' => 'Я вот на них летала в Турцию.',
        'date' => '2026-07-02 10:00:00',
    ],
    [
        'message_id' => 12,
        'user_id' => 3,
        'user_first_name' => 'Иван',
        'user_last_name' => '',
        'user_username' => 'demo_reader',
        'message' => 'Я последний раз пил 2 июля, ещё в Турции.',
        'date' => '2026-07-03 10:00:00',
    ],
];

$calls = 0;
$context = $extractor->buildContext(
    -100,
    'Коба, кто был в Турции?',
    $candidates,
    static function (string $prompt, string $fixed, array $schema, string $name) use (&$calls): array {
        $calls++;
        if (!str_contains($prompt, 'Telegram ID 1') || !str_contains($fixed, 'not automatically the subject')) {
            throw new RuntimeException('Extractor prompt lacks identity or subject guard.');
        }
        if (($schema['properties']['claims']['items']['properties']['modality']['enum'] ?? []) === []) {
            throw new RuntimeException('Extractor schema lacks modality enum.');
        }
        return [
            'intent' => 'who visited a place',
            'relation' => 'visited',
            'object' => 'Turkey',
            'answer_mode' => 'list',
            'claims' => [
                [
                    'subject_user_id' => '2', 'subject_label' => 'DemoShark @akula_demo',
                    'relation' => 'visited', 'object' => 'Turkey', 'polarity' => 'denied',
                    'modality' => 'direct', 'confidence' => 0.99,
                    'source_message_ids' => [9], 'evidence' => 'Had not visited yet.',
                ],
                [
                    'subject_user_id' => '1', 'subject_label' => 'Rin @demo_visitor42',
                    'relation' => 'visited', 'object' => 'Turkey', 'polarity' => 'unknown',
                    'modality' => 'hypothetical', 'confidence' => 0.99,
                    'source_message_ids' => [10], 'evidence' => 'If I go.',
                ],
                [
                    'subject_user_id' => '2', 'subject_label' => 'DemoShark @akula_demo',
                    'relation' => 'visited', 'object' => 'Turkey', 'polarity' => 'affirmed',
                    'modality' => 'direct', 'confidence' => 0.98,
                    'source_message_ids' => [11], 'evidence' => 'I flew to Turkey.',
                ],
                [
                    'subject_user_id' => '3', 'subject_label' => 'Иван @demo_reader',
                    'relation' => 'visited', 'object' => 'Turkey', 'polarity' => 'affirmed',
                    'modality' => 'direct', 'confidence' => 0.95,
                    'source_message_ids' => [12, 999], 'evidence' => 'I was still in Turkey.',
                ],
                [
                    'subject_user_id' => '2', 'subject_label' => 'Wrong direct attribution',
                    'relation' => 'visited', 'object' => 'Turkey', 'polarity' => 'affirmed',
                    'modality' => 'direct', 'confidence' => 1,
                    'source_message_ids' => [12], 'evidence' => 'Wrong author ID.',
                ],
                [
                    'subject_user_id' => '999', 'subject_label' => 'Invented person',
                    'relation' => 'visited', 'object' => 'Turkey', 'polarity' => 'affirmed',
                    'modality' => 'direct', 'confidence' => 1,
                    'source_message_ids' => [999], 'evidence' => 'Invented source.',
                ],
            ],
        ];
    }
);

$migration = file_get_contents(__DIR__ . '/../migrations/013_social_claim_cache.sql');
$questionSource = file_get_contents(__DIR__ . '/../Modules/QuestionModule.php');
$assertions = [
    'planner expands the object before history retrieval' =>
        $planCalls === 1 && ($plan['requires_claims'] ?? false) &&
        in_array('Стамбул', $plan['search_terms'] ?? [], true),
    'structured extractor is called exactly once' => $calls === 1,
    'direct affirmed visitors are eligible' =>
        str_contains($context, 'Supported claims eligible for the answer:') &&
        str_contains($context, 'DemoShark @akula_demo') && str_contains($context, 'Иван @demo_reader'),
    'later direct affirmation supersedes an earlier direct denial' =>
        str_contains(explode('Contradictory, planned', $context, 2)[0], 'DemoShark @akula_demo'),
    'hypothetical visitor is explicitly excluded' =>
        str_contains($context, 'discussion-only claims') && str_contains($context, 'Rin @demo_visitor42') &&
        str_contains($context, 'modality=hypothetical'),
    'invented source claim is rejected' => !str_contains($context, 'Invented person'),
    'direct claim subject must match a cited message author' => !str_contains($context, 'Wrong direct attribution'),
    'unsupported source id is removed from a valid claim' => !str_contains($context, '12,999'),
    'claim rows and query metadata are cached' =>
        count(array_filter($db->queries, static fn(array $query): bool => str_contains($query[0], 'INSERT INTO `test_bot_social_claim_queries`'))) === 1 &&
        count(array_filter($db->queries, static fn(array $query): bool => str_contains($query[0], 'INSERT INTO `test_bot_social_claims`'))) === 4,
    'migration creates query and claim caches' =>
        str_contains((string)$migration, 'bot_social_claim_queries') &&
        str_contains((string)$migration, 'bot_social_claims') &&
        str_contains((string)$migration, 'source_message_ids'),
    'question pipeline consumes verified claims' =>
        str_contains((string)$questionSource, 'retrieveClaimCandidates') &&
        str_contains((string)$questionSource, '$claimExtractor->plan') &&
        str_contains((string)$questionSource, 'ChatGPT::MINI_MODEL') &&
        str_contains((string)$questionSource, 'Verified historical claims') &&
        str_contains((string)$questionSource, 'Не называй человека участником события'),
];

foreach ($assertions as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
    echo "PASS: {$description}\n";
}
