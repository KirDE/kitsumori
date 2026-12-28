<?php
declare(strict_types=1);

require_once __DIR__ . '/../Helpers/ResponseToolRunner.php';
use kirde\KobametalBot\Helpers\ResponseToolRunner;

function verify(bool $ok, string $name): void { if (!$ok) { throw new RuntimeException('FAIL: ' . $name); } echo 'PASS: ' . $name . "\n"; }
function callItem(string $id, string $arguments = '{}', string $name = 'search_messages'): array { return ['type' => 'function_call', 'call_id' => $id, 'name' => $name, 'arguments' => $arguments]; }
function answer(): array { return ['output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"reply":"19","memory_action":"none","memory":""}']]]], 'usage' => ['input_tokens' => 5, 'output_tokens' => 3]]; }
$base = ['model' => 'gpt-6.3-astra', 'input' => [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'count']]]],
    'tools' => [['type' => 'function', 'name' => 'count_mentions']], 'text' => ['format' => ['type' => 'json_schema']]];
$requests = []; $executed = []; $metrics = null;
$result = ResponseToolRunner::run($base, static function(array $request) use (&$requests): array {
    $requests[] = $request;
    return match (count($requests)) {
        1 => ['output' => [['type' => 'reasoning', 'id' => 'rs1', 'encrypted_content' => 'opaque'], callItem('call1', '{"phrase":"джо джо"}', 'count_mentions')]],
        2 => ['output' => [callItem('call2', '{"message_id":"2"}', 'get_message_context')]],
        default => answer(),
    };
}, static function(string $name, array $args) use (&$executed): array { $executed[] = [$name,$args]; return ['complete' => true,'occurrence_count' => 19]; }, static function(array $m) use (&$metrics): void { $metrics = $m; });
verify(count($requests) === 3 && count($executed) === 2 && $metrics['tool_calls'] === 2 && $metrics['usage']['input_tokens'] === 5, 'iterative search then context then strict final response; measured usage aggregated');
verify($requests[1]['input'][1]['encrypted_content'] === 'opaque' && $requests[1]['input'][3]['call_id'] === 'call1', 'reasoning and tool call IDs retained across requests');
verify(!$requests[0]['store'] && $requests[2]['model'] === 'gpt-6.3-astra' && $requests[2]['text'] === $base['text'], 'stateless loop preserves requested model and memory schema');
$ordinaryCalls = 0; $ordinaryTools = 0;
ResponseToolRunner::run($base, static function(array $request) use (&$ordinaryCalls): array { $ordinaryCalls++; return answer(); }, static function() use (&$ordinaryTools): array { $ordinaryTools++; return []; });
verify($ordinaryCalls === 1 && $ordinaryTools === 0, 'ordinary query has one model call and zero archive reads');
foreach ([
    ['error' => ['code' => 429]],
    ['error' => ['code' => 503], 'output' => [callItem('must-not-run')]],
    ['status' => 'failed', 'error' => null],
    ['status' => 'incomplete', 'output' => []],
    ['output' => []],
    ['output' => [null]],
    [],
] as $failure) {
    $attempts = $toolCalls = 0;
    $result = ResponseToolRunner::run($base,
        static function () use (&$attempts, $failure): array { $attempts++; return $failure; },
        static function () use (&$toolCalls): array { $toolCalls++; return []; },
        null, static fn() => true, static fn() => 'search_messages');
    verify($attempts === 1 && $toolCalls === 0 && isset($result['error']), 'provider failure ends mandatory research immediately');
}
$badRequests=[];
ResponseToolRunner::run($base, static function(array $r) use (&$badRequests): array { $badRequests[]=$r; return count($badRequests) === 1 ? ['output' => [callItem('bad','{bad')]] : answer(); }, static fn(): array => throw new RuntimeException('must not execute'));
verify(str_contains($badRequests[1]['input'][2]['output'], 'invalid_arguments'), 'malformed arguments return recoverable tool error');
$errorRequests=[];
ResponseToolRunner::run($base, static function(array $r) use (&$errorRequests): array { $errorRequests[]=$r; return count($errorRequests) === 1 ? ['output' => [callItem('err')]] : answer(); }, static fn(): array => throw new RuntimeException('mysql password SECRET'));
verify(!str_contains(json_encode($errorRequests), 'SECRET') && str_contains($errorRequests[1]['input'][2]['output'], 'archive_unavailable'), 'database exceptions do not leak connection secrets');
$budgetRequests=[]; $budgetCalls=0;
ResponseToolRunner::run($base, static function(array $r) use (&$budgetRequests): array {
    $budgetRequests[]=$r; return isset($r['tool_choice']) ? answer() : ['output'=>[callItem('a'.count($budgetRequests)),callItem('b'.count($budgetRequests)),callItem('c'.count($budgetRequests))]];
}, static function() use (&$budgetCalls): array { $budgetCalls++; return ['ok'=>true]; });
verify($budgetCalls === 10 && end($budgetRequests)['tool_choice'] === 'none', 'unbounded/multiple tool-call attempts stop at total budget');
$imageRequests=[];
ResponseToolRunner::run($base, static function(array $r) use (&$imageRequests): array { $imageRequests[]=$r; return count($imageRequests)===1 ? ['output'=>[callItem('media')]] : answer(); }, static fn(): array => ['contents_loaded'=>true,'source'=>['message_id'=>'4'],'_model_content'=>[['type'=>'input_image','image_url'=>'data:image/png;base64,aGVsbG8=']]]);
verify(!str_contains($imageRequests[1]['input'][2]['output'], 'base64') && $imageRequests[1]['input'][3]['content'][1]['type'] === 'input_image', 'media is real visual input, not base64 text in JSON tool results');
$largeRequests=[];
ResponseToolRunner::run($base, static function(array $r) use (&$largeRequests): array { $largeRequests[]=$r; return count($largeRequests)===1 ? ['output'=>[callItem('large')]] : answer(); }, static fn(): array => ['note'=>str_repeat('x',40000), '_model_content'=>[['type'=>'input_image','image_url'=>'data:image/png;base64,aGVsbG8=']]]);
verify(str_contains($largeRequests[1]['input'][2]['output'], 'tool_result_budget_exhausted') && $largeRequests[1]['tool_choice']==='none' && count($largeRequests[1]['input'])===4, 'oversized result is explicitly rejected instead of silently truncating evidence');
