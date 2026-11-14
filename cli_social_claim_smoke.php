<?php

declare(strict_types=1);
require_once __DIR__.'/Helpers/RuntimeConfig.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/vendor/autoload.php';

use kirde\KobametalBot\ChatGPT;
use kirde\KobametalBot\Helpers\SocialClaimExtractor;
use kirde\KobametalBot\Helpers\SocialContextRetriever;

$config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
$prefix = (string)($config['dbPrefix'] ?? '');
if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
    throw new RuntimeException('Invalid database prefix.');
}
$pdo = new PDO(
    'mysql:host=localhost;dbname=ingress_missions;charset=utf8mb4',
    (string)$config['dbUser'],
    (string)$config['dbPass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$db = new class($pdo) {
    public function __construct(private PDO $pdo)
    {
    }

    public function query(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement;
    }
};

$botName = '@' . ltrim((string)$config['botName'], '@');
$chatId = (string)($config['socialClaimSmokeChatId']??'');
if($chatId===''){echo "social_claims=skipped reason=not_configured\n";exit(0);}
$question = 'По сохранённой истории этого группового Telegram-чата найди участников, которые уже лично побывали в Турции. Нужны совершённые поездки, не планы и не обсуждение чужих поездок.';
$planQuery = static fn(string $prompt, string $fixedPrompt, array $schema, string $schemaName): array =>
    ChatGPT::queryStructured($prompt, $fixedPrompt, $schema, $schemaName, ChatGPT::MINI_MODEL);
$extractionQuery = static fn(string $prompt, string $fixedPrompt, array $schema, string $schemaName): array =>
    ChatGPT::queryStructured($prompt, $fixedPrompt, $schema, $schemaName, ChatGPT::CURRENT_MODEL);
$extractor = new SocialClaimExtractor($db, $prefix, $botName);
new ChatGPT();
$plan = $extractor->plan($question, $planQuery);
if (!($plan['requires_claims'] ?? false) || empty($plan['search_terms'])) {
    fwrite(STDERR, "social_claims=failed reason=planner_error\n");
    exit(1);
}
$retriever = new SocialContextRetriever($db, $prefix, $botName);
$candidates = $retriever->retrieveClaimCandidates($chatId, 842105, $question, $plan['search_terms']);
if (count($candidates) < 5) {
    fwrite(STDERR, "social_claims=failed reason=insufficient_candidates\n");
    exit(1);
}

$result = $extractor->extractClaims(
    $question,
    $candidates,
    $extractionQuery,
    $plan
);
if ($result === null) {
    fwrite(STDERR, "social_claims=failed reason=extractor_error\n");
    exit(1);
}
$context = SocialClaimExtractor::formatContext($result);
$eligible = explode("Contradictory, planned, hypothetical, uncertain or discussion-only claims", $context, 2)[0];
if (!str_contains($eligible, 'akula_demo') || str_contains($eligible, 'demo_visitor42')) {
    fwrite(STDERR, "social_claims=failed reason=turkey_classification\n");
    exit(1);
}

$eligibleCount = substr_count($eligible, "\n- ");
$excludedCount = max(0, count($result['claims'] ?? []) - $eligibleCount);
echo "social_claims=ready candidates=" . count($candidates) .
    " eligible={$eligibleCount} excluded={$excludedCount}\n";
