<?php

declare(strict_types=1);

namespace kirde\KobametalBot;

require dirname(__DIR__) . '/vendor/autoload.php';

putenv('BOT_PLATFORM_CONFIG_FILE=' . sys_get_temp_dir() . '/missing-' . bin2hex(random_bytes(6)));

// Intercept the clients' actual cURL options. No network, provider keys, logs or sleeps.
final class Wire
{
    public static array $responses = [], $requests = [], $delays = [];

    public static function reset(array $responses): void
    {
        self::$responses = $responses;
        self::$requests = self::$delays = [];
    }
}

function file_put_contents(...$args): int { return 0; }
function sleep(int $seconds): int { Wire::$delays[] = $seconds; return 0; }
function curl_init(string $url): object { return (object)['url' => $url, 'options' => []]; }
function curl_setopt($ch, $key, $value): bool { $ch->options[$key] = $value; return true; }
function curl_setopt_array($ch, $options): bool { $ch->options = $options + $ch->options; return true; }
function curl_exec($ch): string|false
{
    Wire::$requests[] = $ch;
    if (!Wire::$responses) { throw new \RuntimeException('Unexpected retry'); }
    [$ch->body, $ch->status, $ch->errno] = array_shift(Wire::$responses);
    return $ch->body;
}
function curl_getinfo($ch, $key): int { return $ch->status; }
function curl_errno($ch): int { return $ch->errno; }
function curl_error($ch): string { return 'fixture'; }
function curl_close($ch): void {}

function verify(bool $condition, string $test): void
{
    if (!$condition) { throw new \RuntimeException($test); }
}

final class FixtureTransport extends Bot
{
    public function __construct()
    {
        parent::__construct(['botApiToken'=>'fixture','botApiHost'=>'http://example.invalid','botName'=>'wire']);
        $this->chatId = 123;
        $this->db = new class {
            public function log(): array { return []; }
            public \PDO $pdo;
            public function __construct() { $this->pdo = new \PDO('sqlite::memory:'); }
        };
    }

    public function log($text) {}
    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string { return $key; }
    public function request(array $params = []): array { return $this->send($this->urlBase . '/sendMessage', $params); }
}

$bot = new FixtureTransport();
$ok = ['{"ok":true,"result":{"message_id":1}}', 200, 0];
$limit = static fn(int $seconds) => [json_encode([
    'ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => $seconds],
]), 429, 0];
Wire::reset([$limit(2), $ok]);
verify($bot->request()['ok'] && Wire::$delays === [2], 'honour retry_after');
$ordinary = Wire::$requests[0]->options;
Wire::reset([$ok]);
$bot->request(['file' => new \CURLFile(__FILE__)]);
verify($ordinary[CURLOPT_CONNECTTIMEOUT] > 0 && $ordinary[CURLOPT_TIMEOUT] > 0
    && Wire::$requests[0]->options[CURLOPT_TIMEOUT] > $ordinary[CURLOPT_TIMEOUT], 'bounded regular and upload requests');
Wire::reset([$limit(6), $limit(5)]);
verify(!$bot->request()['ok'] && Wire::$delays === [6], 'total wait capped');
Wire::reset([$limit(99)]);
verify(!$bot->sendRichMessage(['html' => 'text'])['ok'] && !Wire::$delays, 'long delay is not bypassed by a fallback');
Wire::reset([[false, 0, CURLE_COULDNT_CONNECT], $ok]);
verify($bot->request()['ok'] && Wire::$delays === [1], 'retry a failed connection');
Wire::reset(array_fill(0, 3, [false, 0, CURLE_COULDNT_RESOLVE_HOST]));
verify(!$bot->request()['ok'] && Wire::$delays === [1, 2], 'bounded attempts');
foreach ([['', 200, 0], ['invalid', 502, 0], [false, 0, CURLE_OPERATION_TIMEDOUT], [false, 0, CURLE_RECV_ERROR]] as $failure) {
    Wire::reset([$failure]);
    $result = $bot->sendRichMessage(['html' => 'text']);
    verify(!$result['ok'] && $result['delivery_uncertain'] && !Wire::$delays, 'no replay after uncertain delivery');
}
Wire::reset([['{"ok":false,"error_code":404}', 404, 0], $ok]);
verify($bot->request()['ok'] && parse_url(Wire::$requests[1]->url, PHP_URL_HOST) === 'api.telegram.org',
    'local API rejection allows a single official fallback');
Wire::reset([$ok, [false, 0, CURLE_OPERATION_TIMEDOUT]]);
$result = $bot->sendMessage(str_repeat("line\n", 1800), ['expand' => true]);
verify(!$result['ok'] && $result['partial_delivery'] && count(Wire::$requests) === 2, 'partial failure reaches the caller and stops later parts');
Wire::reset([['{"ok":false,"error_code":400}', 400, 0], $ok]);
verify($bot->sendRichMessage(['html' => 'text'])['ok'], 'plain fallback for explicit format rejection');

$cache = new Helpers\CacheHelper();
$token = bin2hex(random_bytes(8));
$key = 'long_response_' . $bot->botName . '_' . $token;
$cache->set($key, ['pages' => ['a', 'b']], 60);
$callback = static function () use ($token, $bot): void {
    (new \ReflectionMethod(Bot::class, 'handleLongResponseCallback'))->invoke($bot, "long_response|$token|1",
        ['id' => 1, 'message' => ['message_id' => 1, 'chat' => ['id' => 123]]]);
};
Wire::reset([$limit(60), $ok]);
$callback();
verify($cache->get($key) !== null && Wire::$requests[1]->options[CURLOPT_POSTFIELDS]['text'] === 'common.page_failed',
    'a rate-limited page can be requested again');
Wire::reset([$ok, $ok, $ok]);
$callback();
verify($cache->get($key) === null, 'confirmed last page expires');

// A failure after a confirmed publication must not cause a full alert replay.
$alerts = (new \ReflectionClass(BotAlerts::class))->newInstanceWithoutConstructor();
(new \ReflectionProperty(BotAlerts::class, 'bot'))->setValue($alerts, $bot);
$bot->db = new class {
    public function select(...$args): array { return [1, 2]; }
    public function log(): array { throw new \RuntimeException('post-send log unavailable'); }
};
$_GET = ['alert' => 'fixture'];
$_REQUEST = ['text' => 'sample'];
Wire::reset([$ok]);
ob_start();
try {
    verify(!$alerts->processAlert() && count(Wire::$requests) === 1, 'alert reports an unsafe partial publication');
} finally {
    ob_end_clean();
}

Wire::reset([['{"output":[{"type":"message"}]}', 503, 0]]);
verify(isset((new \ReflectionMethod(ChatGPT::class, 'call'))->invoke(null, 'fixture', [])['error']),
    'non-success HTTP status overrides a misleading JSON body');

foreach ([
    [ChatGPT::class, 'call', ['fixture', []], 90],
    [ChatGPT::class, 'call', ['fixture', [], 150], 150],
    [ChatGPT::class, 'imageCreate', ['fixture'], 300],
    [ChatGPT::class, 'imageEdit', ['fixture', 'fixture'], 300],
    [Gemini::class, 'call', ['fixture', []], 90],
    [Gemini::class, 'callWithApiKeyHeader', ['fixture', []], 300],
    [Gemini::class, 'callStream', ['fixture', []], 60],
    [Perplex::class, 'call', ['fixture', []], 90],
    [QwenAI::class, 'callJson', ['fixture', []], 90],
    [QwenAI::class, 'imageCreate', ['fixture'], 600],
] as [$class, $method, $args, $timeout]) {
    Wire::reset([[false, 0, CURLE_OPERATION_TIMEDOUT]]);
    (new \ReflectionMethod($class, $method))->invoke(null, ...$args);
    $options = Wire::$requests[0]->options;
    verify($options[CURLOPT_CONNECTTIMEOUT] > 0 && $options[CURLOPT_TIMEOUT] === $timeout, "$class::$method deadline");
}
echo "Transport limits and delivery checks passed.\n";
