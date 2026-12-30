<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, IncomingMessage, TelegramApiClient};
use kirde\KobametalBot\Helpers\{AntiSpam, ChatSettings, JoinRequestInbox, PlatformDatabase, WebhookSubscription};
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';
putenv('BOT_PLATFORM_CONFIG_FILE='.sys_get_temp_dir().'/missing-'.bin2hex(random_bytes(6)));

function joinCheck(bool $valid, string $test): void
{
    if (!$valid) { throw new RuntimeException($test); }
}

final class JoinHttp
{
    public array $methods = [], $rights = [], $responses = [];
    public bool $ordinary = false;
    public ?Closure $duringAction = null;
    public function __invoke(string $url, array $opts): array
    {
        $method = basename($url);
        $params = $opts[CURLOPT_POSTFIELDS];
        if (is_string($params)) { parse_str($params, $params); }
        $this->methods[$method][] = $params;
        $result = true;
        if ($method === 'getChatMember') {
            $id = (int)$params['user_id'];
            $result = ['user'=>['id'=>$id], 'status'=>'administrator', 'can_invite_users'=>$this->rights[$id] ?? true];
        } elseif ($method === 'sendMessage') {
            $result = $this->ordinary ? ['message_id'=>88] : ['message_id'=>0,'ephemeral_message_id'=>900];
        } elseif (in_array($method, ['approveChatJoinRequest','declineChatJoinRequest'], true)) {
            if ($this->duringAction) {
                $compete = $this->duringAction;
                $this->duringAction = null;
                $compete();
            }
            if ($this->responses) { return array_shift($this->responses); }
        }
        return [json_encode(['ok'=>true,'result'=>$result]),200,0];
    }

    public function last(string $method): array
    {
        $calls = $this->methods[$method] ?? [];
        return end($calls) ?: [];
    }

    public function buttons(): array
    {
        $buttons = json_decode($this->last('editEphemeralMessageText')['reply_markup'],true)['inline_keyboard'];
        return array_column(array_merge(...$buttons), 'callback_data');
    }

    public function decisions(): int
    {
        return count($this->methods['approveChatJoinRequest'] ?? []) + count($this->methods['declineChatJoinRequest'] ?? []);
    }
}

final class RequestBot extends Bot
{
    public array $logs = [], $sent = [], $answers = [], $registered = [];
    public function log($text) { $this->logs[] = $text; }
    public function register() { $this->registered[] = $this->userId; }
    public function getSettings($id) { return []; }
    public function processPendingDeletions(): void {}
    public function antiSpamService(): ?AntiSpam { return null; }
    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string { return $key; }
    public function sendMessage($text, $params = []) { $this->sent[] = $text; }
    public function answerCallbackQuery($id, $text = null, $alert = false) { $this->answers[] = $text; }

    public function deliver(int $id, array $update): void
    {
        $this->processUpdate(new IncomingMessage('Fixture', json_encode(['update_id'=>$id]+$update, JSON_THROW_ON_ERROR)));
    }
    public function view(int $id, int $chat = -21): void
    {
        $this->deliver($id, ['message'=>['chat'=>['id'=>$chat,'type'=>'supergroup'], 'from'=>['id'=>71],
            'message_id'=>0, 'ephemeral_message_id'=>$id, 'text'=>'/joinrequests']]);
    }
    public function click(string $button, int $chat = -21, int $user = 71, bool $public = false): ?string
    {
        $this->answers = [];
        $target = $public ? ['message_id'=>12] : ['message_id'=>0, 'ephemeral_message_id'=>900,'receiver_user'=>['id'=>$user]];
        $this->deliver(999,['callback_query'=>['id'=>'tap','from'=>['id'=>$user],'data'=>$button,
            'message'=>$target+['text'=>'Applicant details','chat'=>['id'=>$chat,'type'=>'supergroup']]]]);
        joinCheck(count($this->answers)===1,'Exactly one callback acknowledgement');
        return $this->answers[0];
    }
}

$mysql = getenv('TEST_JOIN_MYSQL') === '1';
$db = $mysql ? PlatformDatabase::connect([
    'dbHost'=>getenv('TEST_MARIADB_HOST'), 'dbPort'=>getenv('TEST_MARIADB_PORT') ?: 3306,
    'dbName'=>getenv('TEST_MARIADB_DATABASE'), 'dbUser'=>getenv('TEST_MARIADB_USER'), 'dbPass'=>(string)getenv('TEST_MARIADB_PASSWORD'),
]) : new PDO('sqlite::memory:');
$sql = str_replace(['{{prefix}}','CREATE TABLE'], ['jr_', 'CREATE TEMPORARY TABLE'],
    file_get_contents(dirname(__DIR__).'/migrations/029_join_requests.sql'));
if (!$mysql) {
    $sql = preg_replace('/^\s*KEY [^\n]+\n/m', '', $sql);
    $sql = preg_replace('/,\s*\) ENGINE=InnoDB[^;]+;/', ');', $sql);
}
$db->exec($sql);
$db->exec('CREATE TEMPORARY TABLE jr_bot_chat_settings (bot_name VARCHAR(100),chat_id BIGINT,config_json TEXT,revision INTEGER);
    CREATE TEMPORARY TABLE jr_bot_messages (bot_name VARCHAR(100),chat_id BIGINT,message_id BIGINT,user_id BIGINT,type TEXT,message TEXT,
        sender_tag TEXT,media_group_id TEXT,reply_to_message_id BIGINT,PRIMARY KEY(bot_name,chat_id,message_id));
    CREATE TEMPORARY TABLE jr_bot_state (bot_name VARCHAR(100),state VARCHAR(100),value TEXT,PRIMARY KEY(bot_name,state))');
$store = new Medoo(['type'=>$mysql ? 'mysql' : 'sqlite', 'pdo'=>$db, 'prefix'=>'jr_']);
$http = new JoinHttp();
$base = ['modules'=>['welcome'], 'activation_required'=>false, 'features'=>ChatSettings::defaults(0,[]),
    'ai'=>['enabled'=>false, 'model'=>'gpt-6-luna', 'web_search'=>false, 'images'=>false, 'image_analysis'=>false]];
$config = ['botApiToken'=>'99:fixture', 'botName'=>'FixtureA', 'dbPrefix'=>'jr_', 'superAdminIds'=>[71],
    'profiles'=>['default'=>['features'=>[], 'modules'=>[], 'legacy_reactions'=>false]], 'runtimePolicies'=>[0=>$base]];
joinCheck(!in_array('chat_join_request',WebhookSubscription::plan($config)['updates'],true),'Inbox off by default');
$factory = static fn(array $settings) => new RequestBot($settings,$store,new TelegramApiClient($settings,$http));
$off = $factory($config);
$config['runtimePolicies'][-21] = $config['runtimePolicies'][-22] = ['modules'=>['welcome','join_requests']];
joinCheck(in_array('chat_join_request',WebhookSubscription::plan($config)['updates'],true),'Opt-in webhook subscription');
$bot = $factory($config);
$rival = $factory($config);
$other = $factory(['botName'=>'FixtureB','botApiToken'=>'98:fixture']+$config);
$now = time();
$applicant = 456789012345;
$application = static fn(int $chat, int $user, int $date): array => ['chat_join_request'=>[
    'chat'=>['id'=>$chat,'type'=>'supergroup'], 'from'=>['id'=>$user, 'first_name'=>'Applicant <tag>'],
    'date'=>$date,'user_chat_id'=>12345678909,'bio'=>'private biography','invite_link'=>['invite_link'=>'private link']]];
$first = $application(-21,$applicant,$now-30);
$scope = new JoinRequestInbox($db, 'jr_', '@FixtureA');
$off->deliver(1,$first);
$bot->deliver(2,$application(-23,$applicant,$now));
$bot->deliver(3,$application(-21,$applicant,$now-8*86400));
joinCheck(!$store->count('bot_join_requests') && !$http->methods && !$off->logs, 'Disabled and expired requests ignored');
$bot->deliver(4,$first);
$bot->deliver(4,$first);
$bot->deliver(5,$application(-22,$applicant,$now-30));
$other->deliver(4,$first);
joinCheck($store->count('bot_join_requests')===3 && !$http->methods && !$bot->sent && !$bot->registered
    && !$store->count('bot_messages') && !$bot->logs, 'No greetings, registration, archive, API or raw logs before admission');
$rows = json_encode($db->query('SELECT * FROM jr_bot_join_requests')->fetchAll(PDO::FETCH_ASSOC));
joinCheck(!str_contains($rows,'private') && !str_contains($rows,'12345678909'),'No bios, invite links or contact IDs stored');

$http->rights[71] = false;
$bot->view(8);
joinCheck(!$http->last('editEphemeralMessageText'),'Platform superadmin cannot bypass Telegram invitation rights');
$http->rights[71] = true;
$http->ordinary = true;
$bot->view(9);
joinCheck(!$http->last('editEphemeralMessageText'),'No details sent when Telegram returns an ordinary message');
$http->ordinary = false;
$bot->view(10);
$panel = $http->last('editEphemeralMessageText');
joinCheck($panel['receiver_user_id']==='71' && $panel['chat_id']==='-21' && str_contains($panel['text'],'Applicant &lt;tag&gt;')
    && str_contains($panel['text'],'tg://user?id='.$applicant), 'Escaped private applicant links in moderator inbox');
[$approve,$decline] = $http->buttons();
joinCheck(max(array_map('strlen',$http->buttons()))<=64 && !str_contains($approve,(string)$applicant),'Opaque callback tokens');
$http->rights[99] = false;
joinCheck($bot->click($approve)==='joins.denied','Bot rights checked again on click');
$http->rights[99] = true;
$http->rights[71] = false;
joinCheck($bot->click($approve)==='joins.denied','Moderator rights checked again on click');
$http->rights[71] = true;
joinCheck($bot->click($approve,public:true)==='joins.denied' && $off->click($approve)===null
    && $bot->click($approve,-22)==='joins.resolved' && $other->click($approve)==='joins.resolved'
    && !$http->decisions(), 'Public, disabled, cross-chat and cross-bot actions blocked');
$competing = null;
$http->duringAction = static function () use (&$competing,$rival,$decline) {
    $competing = $rival->click($decline,user:72);
};
joinCheck($bot->click($approve)==='joins.approved' && $competing==='joins.resolved' && $http->decisions()===1
    && $http->last('approveChatJoinRequest')===['chat_id'=>'-21','user_id'=>(string)$applicant],
    'Competing decision loses even while the first API call is in flight');
$bot->deliver(4,$first);
joinCheck($bot->click($decline)==='joins.resolved' && !$bot->sent && !$scope->pending(-21,0,$now)['rows']
    && count($scope->pending(-22,0,$now)['rows'])===1 && $http->decisions()===1,'Redelivery cannot reopen an approval');
$bot->view(11,-22);
joinCheck($bot->click($http->buttons()[1],-22)==='joins.declined'
    && $http->last('declineChatJoinRequest')===['chat_id'=>'-22','user_id'=>(string)$applicant], 'Independent explicit decline');
joinCheck(!str_contains(json_encode([$bot->logs,$http->methods['sendMessage']]),'Applicant'), 'Applicant details never enter logs or public messages');
$bot->deliver(12,['message'=>['message_id'=>14,'date'=>$now,'from'=>['id'=>71],'chat'=>['id'=>-21,'type'=>'supergroup'],
    'new_chat_members'=>[['id'=>$applicant,'first_name'=>'Member']]]]);
joinCheck(count($bot->sent)===1 && str_contains($bot->sent[0], 'tg://user?id='.$applicant),'Only a real join triggers welcome');

$bot->deliver(13,$application(-21,$applicant,$now-10));
joinCheck($bot->click($approve)==='joins.resolved' && $http->decisions()===2,'Old button cannot decide a new application');
$http->responses[] = ['{"ok":false,"error_code":400,"description":"Bad Request: HIDE_REQUESTER_MISSING"}',400,0];
joinCheck($bot->click($http->buttons()[0])==='joins.resolved' && !$scope->pending(-21,0,$now)['rows'], 'Withdrawn request closes gracefully');
$bot->deliver(14,$application(-21,$applicant,$now-8));
$bot->view(15);
$button = $http->buttons()[1];
$http->responses[] = ['{"ok":false,"error_code":403}',403,0];
joinCheck($bot->click($button)==='joins.retry' && count($scope->pending(-21,0,$now)['rows'])===1, 'Explicit failure remains actionable');
$http->responses[] = [false,0,CURLE_OPERATION_TIMEDOUT];
joinCheck($bot->click($button)==='joins.uncertain' && $bot->click($button)==='joins.resolved'
    && $http->decisions()===5,'Timeout cannot replay a decision');
$queued = $application(-21,$applicant,$now-5);
$queued['chat_join_request']['query_id'] = 'fixture-query';
$bot->deliver(16,$queued);
$bot->deliver(16,$queued);
joinCheck(count($http->methods['answerChatJoinRequestQuery'])===1 && $http->last('answerChatJoinRequestQuery')['result']==='queue',
    'Assigned queries remain for human review, including redeliveries');
$bot->deliver(17,['chat_member'=>['chat'=>['id'=>-21,'type'=>'supergroup'],'from'=>['id'=>72],'date'=>$now,
    'old_chat_member'=>['status'=>'left'],'new_chat_member'=>['status'=>'member','user'=>['id'=>$applicant]]]]);
joinCheck(!$scope->pending(-21,0,$now)['rows'] && count($bot->sent)===1,'Another moderator resolved the request');
foreach (range(1,6) as $i) { $bot->deliver(20+$i,$application(-21,$applicant+$i,$now)); }
$bot->view(30);
joinCheck(in_array('jr|1|page',$http->buttons(),true) && $bot->click('jr|1|page')===null
    && str_contains($http->last('editEphemeralMessageText')['text'],(string)($applicant+6)), 'Private inbox pagination');
$scope->expire($now+7*86400);
joinCheck($store->count('bot_join_requests')===1 && $store->get('bot_join_requests','bot_name')==='@FixtureB',
    'Scoped cleanup removes expired requests and closed rows without affecting other bots');
echo "join_requests=passed\n";
