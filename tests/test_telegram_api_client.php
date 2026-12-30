<?php
declare(strict_types=1);

use kirde\KobametalBot\{Bot, TelegramApiClient};

require dirname(__DIR__).'/vendor/autoload.php';
putenv('BOT_PLATFORM_CONFIG_FILE='.sys_get_temp_dir().'/missing-'.bin2hex(random_bytes(6)));

function expectTelegram(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

final class FakeTelegramHttp
{
    public array $requests = [], $responses = [], $pauses = [];

    public function __invoke(string $url, array $options): array
    {
        $this->requests[] = [$url,$options];
        $response = array_shift($this->responses);
        if ($response === null) throw new RuntimeException($url);
        if (isset($options[CURLOPT_FILE])) {
            fwrite($options[CURLOPT_FILE], $response[0]);
            $response[0] = true;
        }
        return $response;
    }

    public function pause(int $seconds): void { $this->pauses[] = $seconds; }
}

$a = ['botName'=>'first','botApiToken'=>'11:tokenA','botApiHost'=>'http://example.invalid/local/','webhookSecret'=>'hookA'];
$b = ['botName'=>'second','botApiToken'=>'22:tokenB','botApiHost'=>'http://example.invalid/local/'];
$wire = new FakeTelegramHttp();
$client = new TelegramApiClient($a, $wire, $wire->pause(...));
$other = new TelegramApiClient($b, $wire, $wire->pause(...));
$ok = ['{"ok":true,"result":{"message_id":1}}',200,0];
$notFound = ['{"ok":false,"error_code":404}',404,0];
$limited = ['{"ok":false,"error_code":429,"parameters":{"retry_after":2}}',429,0];
$wire->responses = [$notFound, $limited, $ok, $ok, $ok];
expectTelegram($client->request('sendMessage',['text'=>'a'])['ok'] && $wire->pauses===[2], 'explicit fallback and retry_after');
$other->request('sendPhoto',['photo'=>new CURLFile(__FILE__)]);
$client->request('sendMessage',['reply_markup'=>['inline_keyboard'=>[]]]);
expectTelegram(array_column($wire->requests,0)===[
    'http://example.invalid/local/bot11:tokenA/sendMessage',
    'https://api.telegram.org/bot11:tokenA/sendMessage',
    'https://api.telegram.org/bot11:tokenA/sendMessage',
    'http://example.invalid/local/bot22:tokenB/sendPhoto',
    'http://example.invalid/local/bot11:tokenA/sendMessage',
], 'cloud routing and credentials belong to one request');
expectTelegram($wire->requests[3][1][CURLOPT_POSTFIELDS]['photo'] instanceof CURLFile
    && $wire->requests[3][1][CURLOPT_TIMEOUT]===180
    && $wire->requests[4][1][CURLOPT_POSTFIELDS]===['reply_markup'=>'{"inline_keyboard":[]}']
    && $wire->requests[4][1][CURLOPT_TIMEOUT]===30, 'uploads and nested JSON fields are isolated');
foreach ([$b, ['botApiHost'=>'https://other.invalid']+$a, ['storageBotName'=>'other']+$a] as $wrong) {
    try {
        new Bot($wrong, telegram:$client);
        throw new RuntimeException('Client accepted another platform, token or storage identity');
    } catch (InvalidArgumentException) {}
}
$wire->responses = [$limited, $notFound, ['{"ok":false,"error_code":400,"description":"11:tokenA 11%3AtokenA hookA"}',400,0]];
$failure = $client('banChatMember',['chat_id'=>1,'user_id'=>2]);
expectTelegram($failure['parameters']['retry_after']===2 && $wire->pauses===[2], 'moderation returns delays to the scheduler');
expectTelegram($client('getWebhookInfo')['error_code']===404, 'no webhook fallback');
$failure = $client('setWebhook',['secret_token'=>'hookA','allowed_updates'=>[]]);
expectTelegram(!str_contains(json_encode($failure),'tokenA') && !str_contains(json_encode($failure),'hookA')
    && count($wire->requests)===8 && $wire->requests[7][1][CURLOPT_CONNECTTIMEOUT]===2
    && $wire->requests[7][1][CURLOPT_TIMEOUT]===8, 'fast bounded operations and safe errors');
foreach ([
    ['broken',502,0], [false,0,CURLE_OPERATION_TIMEDOUT], ['{"ok":true}',200,0],
    ['{"ok":true,"result":true}',503,0], ['{"ok":false,"error_code":404}',500,0],
    ['{"ok":true,"result":null}',200,0], ['{"ok":true,"result":false}',200,0],
    ['{"ok":false,"error_code":502}',502,0], null,
] as $failure) {
    $wire->responses = [$failure];
    $before = count($wire->requests);
    $reply = $client->request('sendDocument');
    expectTelegram(!$reply['ok'] && $reply['delivery_uncertain'] && count($wire->requests)===$before+1
        && !str_contains(json_encode($reply),'tokenA'), 'unconfirmed submissions are not replayed or exposed');
}

$bot = new class($a,null,$client) extends Bot {
    public array $logLines = [];
    public function log($text) { $this->logLines[] = $text; }
};
$wire->responses = [$ok, ['{"ok":true,"result":{"status":"member"}}',200,0]];
expectTelegram($bot->sendOutbound(1,'11:tokenA hookA')['ok'] && $bot->checkMemberStatus(1,2)==='member'
    && !str_contains(implode('',$bot->logLines),'tokenA') && !str_contains(implode('',$bot->logLines),'hookA'),
    'bound runtime send and membership lookup, redacted request log');

$destination = tempnam(sys_get_temp_dir(),'telegram-copy-');
$source = tempnam(sys_get_temp_dir(),'telegram-original-');
$path = static fn(string $name) => [json_encode(['ok'=>true,'result'=>['file_path'=>$name]]),200,0];
try {
    file_put_contents($source,'1234');
    $wire->responses = [$path($source)];
    expectTelegram($bot->downloadFileToPath('id',$destination,4,0) && file_get_contents($destination)==='1234',
        'local filesystem copy accepts the exact bound');
    $wire->requests = [];
    $wire->responses = [$path('images/a b.jpg'), ['partial',503,0], $path('images/data.jpg'), ['data',200,0]];
    expectTelegram($bot->downloadFileToPath('a/b',$destination,8,0) && file_get_contents($destination)==='data',
        'a failed local transfer is replaced by the complete cloud response');
    expectTelegram(str_ends_with($wire->requests[0][0],'/getFile?file_id=a%2Fb')
        && str_ends_with($wire->requests[1][0],'/file/bot11:tokenA/images/a%20b.jpg')
        && $wire->requests[3][0]==='https://api.telegram.org/file/bot11:tokenA/images/data.jpg'
        && $wire->requests[0][1][CURLOPT_TIMEOUT]===20 && $wire->requests[3][1][CURLOPT_TIMEOUT]===180
        && isset($wire->requests[3][1][CURLOPT_FILE]) && !isset($wire->requests[3][1][CURLOPT_RETURNTRANSFER]),
        'file requests retain identity, escaping, streaming and deadlines');
    $wire->responses = [$path('img'),['large',200,0],$path('img'),['large',200,0]];
    expectTelegram(!$bot->downloadFileToPath('id',$destination,4,0) && !file_exists($destination), 'no oversized file retained');
    $wire->responses = [$limited,$ok];
    expectTelegram(!$bot->downloadFileToPath('id',$destination,4,0) && count($wire->responses)===1, 'no cloud bypass for getFile rate limit');
} finally {
    @unlink($destination);
    unlink($source);
}
echo "telegram_api_client=passed\n";
