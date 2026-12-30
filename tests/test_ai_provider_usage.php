<?php

declare(strict_types=1);

namespace kirde\KobametalBot;

use kirde\KobametalBot\Helpers\{AiUsage, AiUsageLedger, AiUsageLimit, MemoryModel, ProfileSpamMatcher, SemanticSpamMatcher};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/vendor/autoload.php';
putenv('BOT_PLATFORM_CONFIG_FILE='.sys_get_temp_dir().'/missing-'.bin2hex(random_bytes(6)));

// Intercept both adapter namespaces before cURL, file writes and retry sleeps.
final class ProviderWire
{
    public static array $responses = [];
    public static int $calls = 0;
}

function file_put_contents(...$args): int { return 0; }
function sleep(int $seconds): int { return 0; }
function curl_init(string $url): object { return new \stdClass(); }
function curl_setopt($ch, $key, $value): bool { return true; }
function curl_setopt_array($ch, $options): bool { return true; }
function curl_exec($ch): string
{
    ProviderWire::$calls++;
    if (!ProviderWire::$responses) throw new \RuntimeException('Unexpected provider request');
    [$body, $ch->status] = array_shift(ProviderWire::$responses);
    return is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR);
}
function curl_getinfo($ch, $key): int { return $ch->status; }
function curl_close($ch): void {}

function providerCheck(bool $ok, string $test): void
{
    if (!$ok) throw new \RuntimeException($test);
}

$db = new \PDO('sqlite::memory:');
$sql = str_replace('{{prefix}}', '', file_get_contents(dirname(__DIR__).'/migrations/031_ai_usage.sql'));
$sql = preg_replace('/^\s*KEY [^\n]+\n/m', '', $sql);
$db->exec(preg_replace('/,?\s*\) ENGINE=InnoDB[^;]+;/', ');', $sql));
$policy = ['chats'=>[-2=>['requests'=>0]]];
$ledger = new AiUsageLedger($db, '', 'synthetic', $policy);
$config = ['aiUsage'=>$policy];
$chunk = static fn(string $text, int $count) => [
    'candidates'=>[['content'=>['parts'=>[['text'=>$text]]]]],
    'usageMetadata'=>['promptTokenCount'=>1,'candidatesTokenCount'=>$count,'totalTokenCount'=>1+$count],
];
$chunks = [$chunk('first', 1), $chunk('second', 3)];
$stream = "event: message\r\ndata: ".json_encode($chunks[0])."\r\n\r\ndata: ".json_encode($chunks[1])."\r\n\r\ndata: [DONE]\r\n";
$answer = ['choices'=>[['message'=>['content'=>'reply']]],'usage'=>['prompt_tokens'=>7,'completion_tokens'=>2]];
$structured = static fn(array $result) => ['status'=>'completed', 'usage'=>['input_tokens'=>4,'output_tokens'=>2],
    'output'=>[['content'=>[['type'=>'output_text','text'=>json_encode($result)]]]]];
ProviderWire::$responses = [
    [$stream, 200], [$chunks, 200], [$chunk('media', 4), 200],
    [['error'=>['message'=>'Internal error encountered']], 500], [['data'=>'image'], 200],
    [$answer, 200], [$answer, 200],
    [['output'=>['choices'=>[['message'=>['content'=>[['image'=>'https://asset.invalid/private']]]]]]], 200],
    ['image-bytes', 200],
    [$structured(['entries'=>[]]), 200], [['data'=>[['index'=>0,'embedding'=>[0.4]]],
        'usage'=>['prompt_tokens'=>5,'total_tokens'=>5]], 200],
    [$structured(['spam'=>false,'confidence'=>0,'reason'=>'none','evidence'=>'']), 200],
    [$structured(['rule_id'=>null,'same_abuse'=>false,'unsolicited_solicitation'=>false,'confidence'=>0,'reason'=>'none']), 200],
];
AiUsage::run($config, -1, static fn()=>'question', static function () {
    providerCheck(Gemini::query('private', '', 'gem-sse') === 'firstsecond', 'SSE output preserved');
    providerCheck(Gemini::query('private', '', 'gem-list') === 'firstsecond', 'stream array preserved');
    providerCheck(Gemini::uploadImage('private', '', '', 'gem-media') === 'media', 'Gemini media response');
    providerCheck(Gemini::imageCreate('private')['data'] === 'image', 'image retry succeeds');
    providerCheck(Perplex::query('private') === 'reply' && QwenAI::query('private', '', 'qwen-fixture') === 'reply',
        'non-stream output preserved');
    providerCheck(QwenAI::imageCreate('private')['data'] === base64_encode('image-bytes'), 'asset downloaded');
    $model = new MemoryModel('fixture', ['model'=>'extract-fixture','embedding_model'=>'embed-fixture']);
    providerCheck($model->extract([])['entries'] === [] && $model->embeddings(['private']) === [[0.4]], 'memory responses');
    providerCheck((new ProfileSpamMatcher('fixture'))(['first_name'=>'private'])['available'], 'profile response');
    providerCheck((new SemanticSpamMatcher('fixture'))('private', [['id'=>1,'example'=>'private']])['available'],
        'semantic response');
}, $ledger);
providerCheck(ProviderWire::$responses === [] && ProviderWire::$calls === 13, 'all transport fixtures consumed');
$rows = $ledger->report(0, time()+1, -1);
$byModel = array_column($rows, null, 'model');
providerCheck(array_sum(array_column($rows, 'attempts')) === 12 && !str_contains(json_encode($rows), 'private'),
    'asset GET excluded and private input absent');
foreach (['gem-sse'=>4, 'gem-list'=>4, 'gem-media'=>5, 'qwen-fixture'=>9, 'gpt-4o'=>9] as $model=>$tokens) {
    providerCheck($byModel[$model]['total_tokens'] === $tokens && $byModel[$model]['feature'] === 'question',
        'usage for '.$model);
}
$images = $byModel[Gemini::IMAGE_MODEL];
providerCheck($images['attempts'] === 2 && $images['failures'] === 1 && $images['requests'] === 1
    && $images['missing_usage'] === 1, 'one failed retry and one successful request with missing usage');
providerCheck($byModel['extract-fixture']['feature'] === 'memory' && $byModel['extract-fixture']['total_tokens'] === 6
    && $byModel['embed-fixture']['feature'] === 'embedding' && $byModel['embed-fixture']['total_tokens'] === 5,
    'memory and embedding features');
providerCheck($byModel[ProfileSpamMatcher::MODEL]['feature'] === 'moderation'
    && $byModel[ProfileSpamMatcher::MODEL]['requests'] === 2, 'both moderation adapters accounted');
ProviderWire::$responses = [
    [$structured(['spam'=>false,'confidence'=>0,'reason'=>'none','evidence'=>'']), 200],
    [$structured(['rule_id'=>null,'same_abuse'=>false,'unsolicited_solicitation'=>false,'confidence'=>0,'reason'=>'none']), 200],
];
AiUsage::run($config, -2, static fn()=>'question', static function () {
    try {
        QwenAI::query('private');
        throw new \RuntimeException('Expected exhausted allowance');
    } catch (AiUsageLimit) {}
    providerCheck((new ProfileSpamMatcher('fixture'))(['first_name'=>'private'])['available']
        && (new SemanticSpamMatcher('fixture'))('private', [['id'=>1,'example'=>'private']])['available'],
        'An exhausted chat budget leaves profile and semantic moderation available');
}, $ledger);
providerCheck(ProviderWire::$calls === 15 && $ledger->report(0, time()+1, -2)[0]['requests'] === 2,
    'Only anti-spam adapters reached the provider');
AiUsage::run($config, -3, static fn()=>'question', static function () {
    foreach ([
        ['error'=>'upstream'], ['status'=>'failed'], ['code'=>'InvalidParameter','message'=>'private'],
        ['status'=>'cancelled'], [['usageMetadata'=>['totalTokenCount'=>5]],['error'=>['message'=>'private']]],
    ] as $body) {
        $raw = json_encode($body, JSON_THROW_ON_ERROR);
        providerCheck(AiUsage::request('rejected', static fn()=>$raw, static fn()=>200) === $raw, 'error returned untouched');
    }
    foreach (['bad json', '[]', '{}', 'true', 'data: [DONE]', "data: {\"candidates\":[]}\ndata: broken",
        "event: error\ndata: {\"message\":\"private\"}"] as $raw) {
        AiUsage::request('rejected', static fn()=>$raw, static fn()=>200);
    }
    AiUsage::request('rejected', static fn()=>'{"usage":{"total_tokens":5}}', static fn()=>503);
    AiUsage::request('rejected', static fn()=>false, static fn()=>0);
    AiUsage::request('https://invalid.test/?key=private', static fn()=>'{"usage":{"total_tokens":0}}', static fn()=>200);
}, $ledger);
$status = array_column($ledger->report(0, time()+1, -3), null, 'model');
providerCheck($status['rejected']['failures'] === 14 && $status['rejected']['requests'] === 0,
    'malformed replies, provider errors, HTTP and transport failures release reservations');
providerCheck($status['unknown']['total_tokens'] === 0 && !str_contains(json_encode($status), 'private'),
    'explicit zero recorded, invalid model identifiers redacted');
echo "ai_provider_usage=passed\n";

namespace kirde\KobametalBot\Helpers;

function curl_init(string $url): object { return new \stdClass(); }
function curl_setopt_array($ch, $options): bool { return true; }
function curl_exec($ch): string { return \kirde\KobametalBot\curl_exec($ch); }
function curl_getinfo($ch, $key): int { return $ch->status; }
function curl_close($ch): void {}
