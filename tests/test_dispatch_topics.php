<?php
declare(strict_types=1);

use kirde\KobametalBot\{Bot, IncomingMessage};
use kirde\KobametalBot\Helpers\StringsHelper;
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';

function check(bool $valid, string $message): void
{
    if (!$valid) throw new RuntimeException($message);
}

$bot = new class extends Bot {
    public array $requests = [];
    public bool $failRich = false;
    public function __construct()
    {
        $this->botName = '@Fixture';
        $this->chatId = -42;
        $this->messageId = 99;
        $this->userId = 8;
        $this->urlBase = 'https://transport.invalid';
        $this->db = new Medoo(['type'=>'sqlite', 'database'=>':memory:']);
        $this->incomingMessage = new IncomingMessage($this->botName, '{}');
    }
    public function log($text) {}
    protected function send($url, $postString, $retries = 0)
    {
        $this->requests[] = $postString;
        return ['ok'=>!($this->failRich && str_ends_with($url, '/sendRichMessage'))];
    }
};

$module = new class {
    public array $calls = [];
    public bool $enabled = true;
    public function getName() { return 'commands'; }
    public function getCommands() { return ['/q','/settings','/rebuild','/rebuild_wallets','/lyrics']; }
    public function isEnabledForUser($id) { return $this->enabled; }
    public function handle($message, $params) { $this->calls[] = $params; }
};
(new ReflectionProperty(Bot::class,'modules'))->setValue($bot, [$module]);
$dispatch = new ReflectionMethod(Bot::class,'dispatchToModules');
foreach ([
    "/q@Fixture\nfirst\t  second"=>['first','second'],
    '/REBUILD_WALLETS'=>[],
    '/rebuild_wallets now'=>['now'],
    '/settings_allow_c_fixture_extra'=>['allow','c','fixture_extra'],
    '/lyrics_id_123'=>['id:123'],
] as $input => $params) {
    $module->calls = [];
    check($dispatch->invoke($bot, $input) && $module->calls === [$params], 'Routing '.$input);
}
$module->calls = [];
$module->enabled = false;
check($dispatch->invoke($bot, '/rebuild_wallets') && $dispatch->invoke($bot, '/q@other x')
    && !$dispatch->invoke($bot, '/unknown') && !$module->calls, 'Disabled and foreign commands');

$topic = ['chat'=>['id'=>-42], 'is_topic_message'=>true, 'message_thread_id'=>71];
$bot->incomingMessage->data = ['message'=>$topic];
$bot->sendChatAction();
$bot->sendDocument(__FILE__);
$bot->sendPhoto(__FILE__);
$bot->sendImage(array_fill(0, 11, __FILE__));
$bot->sendVideo(__FILE__);
$bot->sendAudio(__FILE__);
$bot->sendMessage('short');
$bot->sendMessage(str_repeat("section\n", 1200), ['expand'=>true]);
$bot->failRich = true;
$body = str_repeat('Я', 8060);
$fence = str_repeat(chr(96), 3);
$initial = count($bot->requests);
$bot->sendMessage($fence.$body.$fence, ['parse_mode'=>'markdown', 'reply'=>true]);
check(count($bot->requests) >= $initial+3, 'Rich failure delivered multiple fallback parts');
foreach ($bot->requests as $request) {
    check(($request['message_thread_id']??null)===71, 'Missing topic on same-chat delivery');
}
$bot->requests = [];
$bot->sendMessage('elsewhere', ['chatId'=>-43]);
$bot->sendPhoto(__FILE__, ['chatId'=>-43, 'reply'=>true]);
check($bot->requests[1]['chat_id'] === -43 && !isset($bot->requests[1]['reply_to_message_id']), 'Cross-chat media destination');
$bot->sendMessage('override', ['message_thread_id'=>72]);
$bot->sendPhoto(__FILE__, ['message_thread_id'=>null]);
$bot->incomingMessage->data = ['callback_query'=>['message'=>$topic]];
$bot->sendMessage('callback');
$bot->incomingMessage->data = ['message'=>['is_topic_message'=>false]+$topic];
$bot->sendMessage('ordinary reply');
check(array_map(fn($r)=>$r['message_thread_id']??null, $bot->requests) === [null,null,72,null,71,null], 'Topic scope');
$bot->requests = [];
$bot->sendMediaGroup([__FILE__, __FILE__]);
$bot->sendMediaGroup([['path'=>__FILE__, 'type'=>'video'], ['path'=>__FILE__, 'has_spoiler'=>false]],
    ['has_spoiler'=>true]);
$bot->sendImage(array_fill(0, 11, __FILE__), ['has_spoiler'=>true]);
$ordinary = json_decode($bot->requests[0]['media'], true);
$mixed = json_decode($bot->requests[1]['media'], true);
check(!array_column($ordinary, 'has_spoiler') && $mixed[0]['has_spoiler'] === true
    && !isset($mixed[1]['has_spoiler']), 'Spoilers are opt-in and individual items may override them');
check(count(array_column(json_decode($bot->requests[2]['media'], true), 'has_spoiler')) === 10
    && $bot->requests[3]['has_spoiler'] === 'true', 'Spoiler survives a final single photo');

foreach ([8, 32, 4040] as $limit) {
    $parts = StringsHelper::splitMarkdownMessage($fence.$body.$fence, $limit);
    check(substr_count(implode('', $parts), 'Я')===8060 && max(array_map('mb_strlen', $parts)) <= $limit,
        'Long inline fence must terminate without duplicating text');
}
$parts = StringsHelper::splitMarkdownMessage($fence."php\n".$body."\n".$fence, 4040);
check(str_starts_with($parts[1], $fence."php\n") && str_ends_with($parts[0], $fence), 'Safe fence language retained');
echo "Command routing, topic propagation and bounded fallback passed.\n";
