<?php

declare(strict_types=1);

namespace kirde\KobametalBot;

use kirde\KobametalBot\Helpers\{AiUsage,AiUsageLedger,AiUsageLimit};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/vendor/autoload.php';

function checkUsage(bool $ok, string $test): void
{
    if (!$ok) throw new \RuntimeException($test);
}

function curl_exec($handle): string
{
    $handle->calls++;
    if ($handle->calls === 1) throw new \RuntimeException('transport');
    return '{"text":"private reply","usage":{"input_tokens":3,"output_tokens":0}}';
}

function curl_getinfo($handle, int $key): int { return 200; }

$db = new \PDO('sqlite::memory:');
$sql = str_replace('{{prefix}}', '', file_get_contents(dirname(__DIR__).'/migrations/031_ai_usage.sql'));
$sql = preg_replace('/^\s*KEY [^\n]+\n/m', '', $sql);
$db->exec(preg_replace('/,?\s*\) ENGINE=InnoDB[^;]+;/', ');', $sql));
$config = ['aiUsage'=>['chats'=>[-2=>['requests'=>1]]]];
$ledger = new AiUsageLedger($db, '', 'synthetic', $config['aiUsage']);
$wire = (object)['calls'=>0];
$chat = new \ReflectionMethod(ChatGPT::class, 'transport');
$request = static fn() => $chat->invoke(null, $wire, 'fixture');
AiUsage::run($config, -2, fn() => 'question', static function() use ($request, $wire, $ledger, $config) {
    try {
        $request();
        throw new \RuntimeException('Swallowed provider error');
    } catch (\RuntimeException $error) {
        checkUsage($error->getMessage() === 'transport', 'Preserve the transport exception');
    }
    checkUsage(str_contains($request(), 'private reply'), 'Retry released the failed reservation');
    try {
        $request();
        throw new \RuntimeException('Exceeded budget');
    } catch (AiUsageLimit) {
        checkUsage($wire->calls === 2 && AiUsage::denied() === 'chat_requests', 'No transport after denial');
    }
    AiUsage::run($config, -3, fn() => 'translate', static function() use ($request) {
        checkUsage(AiUsage::denied() === null, 'No denial inherited');
        $request();
    }, $ledger);
    checkUsage(AiUsage::denied() === 'chat_requests', 'Nested contexts restore the parent');
}, $ledger);
checkUsage(AiUsage::denied() === null && $wire->calls === 3, 'Reset after dispatch');
$rows = $ledger->report(0, time()+1, -2);
checkUsage(count($rows) === 1 && $rows[0]['feature'] === 'question' && $rows[0]['model'] === 'fixture'
    && $rows[0]['attempts'] === 2 && $rows[0]['failures'] === 1 && $rows[0]['requests'] === 1
    && $rows[0]['output_tokens'] === 0 && $rows[0]['total_tokens'] === 3, 'Attempts and measured zero');
checkUsage(!str_contains(json_encode($db->query('SELECT * FROM bot_ai_usage')->fetchAll()), 'private reply'),
    'Provider contents never persisted');
checkUsage($ledger->report(0, time()+1, -3)[0]['feature'] === 'translate', 'Independent chat');
$broken = new AiUsageLedger($db, 'missing_', 'synthetic');
checkUsage(AiUsage::run($config, -2, fn() => 'help', fn() => 'ok', $broken) === 'ok', 'No database work for non-AI');
checkUsage(is_string(AiUsage::run([], -2, fn() => 'question', $request, $broken)), 'Reporting outage does not block');
try {
    AiUsage::run($config, -2, fn() => 'question', $request, $broken);
    throw new \RuntimeException('Bypassed quota during accounting outage');
} catch (AiUsageLimit) {
    checkUsage($wire->calls === 4 && AiUsage::denied() === null, 'Budgeted calls fail closed, then reset');
}
echo "ai_usage=passed\n";
