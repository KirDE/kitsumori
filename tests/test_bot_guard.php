<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\BotGuard;
use kirde\KobametalBot\Helpers\BotGuardRepository;

require_once dirname(__DIR__) . '/Helpers/BotGuardRepository.php';
require_once dirname(__DIR__) . '/Helpers/BotGuard.php';

const GUARD_TIME = 1793538000;
const GUARD_CHAT = -1001234567890;
const GUARD_SELF = 999;
$checks = 0;
function check(bool $ok, string $name): void {
    global $checks;
    if (!$ok) { throw new RuntimeException('FAILED: ' . $name); }
    $checks++;
}
final class GuardFakeApi {
    public array $roles = [];
    public array $calls = [];
    public array $failures = [];
    public function __construct() {
        $this->roles[GUARD_SELF] = ['status'=>'administrator','can_restrict_members'=>true,'can_delete_messages'=>true];
        $this->roles[10] = ['status'=>'member'];
        $this->roles[20] = ['status'=>'administrator'];
    }
    public function __invoke(string $method, array $params): array {
        $this->calls[] = [$method,$params];
        $id = (int)($params['user_id'] ?? 0);
        $key = $method . ':' . $id;
        if (!empty($this->failures[$key])) { return array_shift($this->failures[$key]); }
        if ($method === 'getChatMember') {
            $role = array_key_exists($id,$this->roles) ? $this->roles[$id] : ['status'=>'member'];
            return $role === null ? ['ok'=>false,'error_code'=>500] : ['ok'=>true,'result'=>$role];
        }
        if ($method === 'banChatMember') {
            $this->roles[$id] = ['status'=>'kicked'];
            return ['ok'=>true,'result'=>true];
        }
        if ($method === 'deleteMessage') { return ['ok'=>true,'result'=>true]; }
        if ($method === 'sendMessage') { return ['ok'=>true,'result'=>['message_id'=>1]]; }
        throw new RuntimeException('Unexpected API method');
    }
    public function bans(): array {
        return array_values(array_map(fn($x)=>(int)$x[1]['user_id'],array_filter($this->calls,fn($x)=>$x[0]==='banChatMember')));
    }
    public function notices(): array {
        return array_values(array_filter($this->calls,fn($x)=>$x[0]==='sendMessage'));
    }
}
function fixture(?string $file=null): array {
    $mysqlConfig=getenv('KOBA_GUARD_MYSQL_TEST_CONFIG');
    $mysql=$file===null && is_string($mysqlConfig) && $mysqlConfig!=='';
    if($mysql){
        $config=include $mysqlConfig;
        $pdo=new PDO('mysql:host=localhost;port='.(int)($config['dbPort']??3306).';dbname=ingress_missions;charset=utf8mb4',
            $config['dbUser'],$config['dbPass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    } else {
        $pdo = new PDO('sqlite:' . ($file ?? ':memory:'));
        $pdo->exec('PRAGMA busy_timeout=2000');
    }
    $sql = file_get_contents(dirname(__DIR__) . '/migrations/014_bot_guard.sql').file_get_contents(dirname(__DIR__) . '/migrations/018_guest_bot_guard.sql');
    $sql = str_replace('{{prefix}}','',$sql);
    if($mysql){
        // Connection-local temporary tables ONLY; never writes live moderation tables.
        $sql=str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',$sql);
    } else {
        $sql = preg_replace('/^\s*KEY `[^\n]+\n/m','',$sql);
        $sql = preg_replace('/,\s*\)/',')',$sql);
        $sql = preg_replace('/ ENGINE=InnoDB[^;]*;/',';',$sql);
    }
    $pdo->exec($sql);
    $repo = new BotGuardRepository($pdo,'','@Koba');
    $api = new GuardFakeApi();
    return [$pdo,$repo,$api,new BotGuard($repo,$api,GUARD_SELF)];
}
function admission(array $ids,int $actor=10,int $date=GUARD_TIME,int $chat=GUARD_CHAT): array {
    return ['update_id'=>123,'message'=>['chat'=>['id'=>$chat,'type'=>'supergroup'],
        'date'=>$date,'from'=>['id'=>$actor,'is_bot'=>false],
        'new_chat_members'=>array_map(fn($id)=>['id'=>$id,'is_bot'=>true],$ids)]];
}
function membership(int $id,int $actor=10,int $date=GUARD_TIME,string $old='left',string $new='member'): array {
    return ['update_id'=>124,'chat_member'=>['chat'=>['id'=>GUARD_CHAT,'type'=>'supergroup'],
        'date'=>$date,'from'=>['id'=>$actor,'is_bot'=>false],
        'old_chat_member'=>['status'=>$old,'user'=>['id'=>$id,'is_bot'=>true]],
        'new_chat_member'=>['status'=>$new,'user'=>['id'=>$id,'is_bot'=>true]]]];
}

if (($argv[1] ?? '') === '--lock-worker') {
    $connection = new PDO('sqlite:' . $argv[2]);
    $connection->exec('PRAGMA busy_timeout=2000');
    $ledger = new BotGuardRepository($connection,'','@Koba');
    $ledger->locked(GUARD_CHAT,function () use ($connection,$ledger,$argv): void {
        $value=(int)$connection->query('SELECT value FROM guard_concurrency')->fetchColumn();
        usleep(100000); // Deliberately overlap two independent processes inside the critical section.
        $connection->exec('UPDATE guard_concurrency SET value='.($value+1));
        $ledger->join(GUARD_CHAT,(int)$argv[3],10,GUARD_TIME);
        foreach($ledger->pendingJoins(GUARD_CHAT,GUARD_TIME) as $join) {
            $ledger->decision($join,'denied');
            if($ledger->distinctBots($join)>=2){$ledger->enqueue($join,'user');}
        }
    });
    exit;
}

[$db,$repo,$api,$guard] = fixture();
check(!$guard->handle(admission([101]),GUARD_TIME),'service message allows human greeting path');
check($api->bans()===[101],'one unauthorized bot removed, inviter not banned');
$guard->handle(admission([101]),GUARD_TIME);
$guard->handle(membership(101),GUARD_TIME);
$guard->handle(membership(101,10,GUARD_TIME+1),GUARD_TIME+1);
check($api->bans()===[101],'replays and two membership channels never reban/count a second bot');
check((int)$db->query("SELECT COUNT(DISTINCT bot_id) FROM bot_guard_joins WHERE decision='denied'")->fetchColumn()===1,'one distinct bot after duplicates');
$guard->handle(admission([102],10,GUARD_TIME+59),GUARD_TIME+59);
check($api->bans()===[101,102,10],'second distinct bot inside rolling minute bans inviter');
check(count($api->notices())===1,'burst notifications throttled');
$guard->tick(GUARD_CHAT,GUARD_TIME+61);
check(count($api->notices())===2,'worker sends accumulated burst summary');
foreach ($api->calls as [$method,$params]) {
    check(in_array($method,['getChatMember','banChatMember','sendMessage'],true),'only authorized moderation API methods');
    if ($method==='banChatMember') { check($params['until_date']===0,'bans are permanent, no kick/unban'); }
}

[$db,$repo,$api,$guard] = fixture();
$guard->handle(admission([101,102,103],20),GUARD_TIME);
check($api->bans()===[],'Telegram admin may add multiple bots');
check((int)$db->query("SELECT COUNT(*) FROM bot_guard_joins WHERE decision='approved'")->fetchColumn()===3,'admin decisions audited');
check($api->notices()===[],'approved joins do not create noise');

[$db,$repo,$api,$guard] = fixture();
$guard->handle(admission([101,102]),GUARD_TIME);
check($api->bans()===[101,102,10],'batch joining counts each distinct bot, inviter banned once');

[$db,$repo,$api,$guard] = fixture();
$guard->handle(admission([101]),GUARD_TIME);
$guard->handle(admission([102],10,GUARD_TIME+60),GUARD_TIME+60);
check($api->bans()===[101,102],'exactly 60 seconds starts outside the rolling window');

[$db,$repo,$api,$guard] = fixture();
$guard->handle(admission([102],10,GUARD_TIME+59),GUARD_TIME+59);
$guard->handle(admission([101]),GUARD_TIME+59);
check($api->bans()===[102,101,10],'out-of-order joins still establish the correct offence');

[$db,$repo,$api,$guard] = fixture();
$guard->handle(admission([101]),GUARD_TIME);
$guard->handle(admission([102],10,GUARD_TIME+1,GUARD_CHAT-1),GUARD_TIME+1);
check($api->bans()===[101,102],'offences never cross chat boundaries');

[$db,$repo,$api,$guard] = fixture();
$api->roles[GUARD_SELF]=['status'=>'member'];
$guard->handle(admission([101,102]),GUARD_TIME);
check($api->bans()===[],'non-admin Koba has no moderation scope');
check((int)$db->query("SELECT COUNT(*) FROM bot_guard_joins WHERE decision='inactive'")->fetchColumn()===2,'non-admin joins do not become later historical cleanup');

[$db,$repo,$api,$guard] = fixture();
$api->roles[GUARD_SELF]=['status'=>'administrator','can_restrict_members'=>false];
$guard->handle(admission([101,102]),GUARD_TIME);
check($api->bans()===[],'missing restriction right prevents attempted bans');
check(str_contains($api->notices()[0][1]['text'],'нет права'),'missing right is explicitly reported');
$api->roles[GUARD_SELF]['can_restrict_members']=true;
$guard->tick(GUARD_CHAT,GUARD_TIME+61);
check($api->bans()===[101,102,10],'durable join work resumes when restriction right returns');

[$db,$repo,$api,$guard] = fixture();
$api->roles[GUARD_SELF]=null;
$guard->handle(admission([101,102]),GUARD_TIME);
check($api->bans()===[],'unknown self role is not interpreted as permission');
$api->roles[GUARD_SELF]=['status'=>'administrator','can_restrict_members'=>true];
$guard->tick(GUARD_CHAT,GUARD_TIME+61);
check($api->bans()===[101,102,10],'unknown self role is retried rather than losing the admission');

[$db,$repo,$api,$guard] = fixture();
$api->roles[10]=null;
$guard->handle(admission([101,102]),GUARD_TIME);
check($api->bans()===[101,102],'unknown inviter cannot cause human ban; unapproved bots are still blocked');
$api->roles[10]=['status'=>'member'];
$guard->tick(GUARD_CHAT,GUARD_TIME+61);
check($api->bans()===[101,102,10],'verified non-admin inviter can be evaluated after API recovery');

[$db,$repo,$api,$guard] = fixture();
$update=admission([101,102]);unset($update['message']['from']);
$guard->handle($update,GUARD_TIME);
check($api->bans()===[101,102],'unattributed admission never guesses a responsible person');
check((int)$db->query("SELECT COUNT(*) FROM bot_guard_joins WHERE decision='unattributed'")->fetchColumn()===2,'unattributed events are audited without infinite attribution retries');
$guard->handle(membership(101),GUARD_TIME);
$guard->handle(membership(102),GUARD_TIME);
check($api->bans()===[101,102,10],'companion membership events can safely restore missing inviter identity');

[$db,$repo,$api,$guard] = fixture();
$update=admission([101,102]);unset($update['message']['date']);
$guard->handle($update,GUARD_TIME);
check($api->bans()===[101,102],'missing timestamp does not manufacture a rate-limit offence');

[$db,$repo,$api,$guard] = fixture();
$guard->handle(admission([GUARD_SELF]),GUARD_TIME);
check($api->bans()===[],'Koba never bans itself or its installer');
check($guard->handle(membership(101),GUARD_TIME),'membership-only update is consumed before message-only initialization');
check($api->bans()===[101],'chat_member alone is sufficient to block an unauthorized bot');
$guard->handle(membership(102,10,GUARD_TIME,'member','administrator'),GUARD_TIME);
check($api->bans()===[101],'role changes are not admissions');
$update=membership(103);$update['chat_member']['new_chat_member']['user']['is_bot']=false;
$guard->handle($update,GUARD_TIME);
check($api->bans()===[101],'ordinary human admission is not moderated');

[$db,$repo,$api,$guard] = fixture();
$api->roles[101]=['status'=>'administrator'];
$guard->handle(admission([101]),GUARD_TIME);
check($api->bans()===[],'administrator bot cannot be banned');
check(count($api->notices())===1,'administrator bot blocking failure is reported');

[$db,$repo,$api,$guard] = fixture();
$api->failures['banChatMember:101']=[['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>180]]];
$guard->handle(admission([101]),GUARD_TIME);
check($api->bans()===[101],'first ban attempt made');
$guard=new BotGuard(new BotGuardRepository($db,'','@Koba'),$api,GUARD_SELF);
$guard->tick(GUARD_CHAT,GUARD_TIME+61);
check($api->bans()===[101],'Telegram retry_after honored after guard reconstruction');
$guard->tick(GUARD_CHAT,GUARD_TIME+180);
check($api->bans()===[101,101],'pending ban retried when due');
check($db->query("SELECT state FROM bot_guard_actions")->fetchColumn()==='done','successful retry persisted');

[$db,$repo,$api,$guard] = fixture();
$api->failures['banChatMember:101']=[['ok'=>false,'error_code'=>500]];
$guard->handle(admission([101]),GUARD_TIME);
$api->roles[10]=['status'=>'administrator'];
$guard->tick(GUARD_CHAT,GUARD_TIME+61);
check($api->bans()===[101],'promotion of inviter cancels pending removal');
check($db->query("SELECT state FROM bot_guard_actions")->fetchColumn()==='cancelled','promotion cancellation audited');

[$db,$repo,$api,$guard] = fixture();
$api->failures['banChatMember:101']=[['ok'=>false,'error_code'=>500]];
$guard->handle(admission([101]),GUARD_TIME);
$guard->handle(admission([101],20,GUARD_TIME+1),GUARD_TIME+1);
$guard->tick(GUARD_CHAT,GUARD_TIME+61);
check($api->bans()===[101],'later admin-approved admission cancels older pending ban');

[$db,$repo,$api,$guard] = fixture();
$update=['my_chat_member'=>['chat'=>['id'=>GUARD_CHAT,'type'=>'supergroup'],'date'=>GUARD_TIME]];
check($guard->handle($update,GUARD_TIME),'self membership events consumed');
check($repo->chats()===[GUARD_CHAT],'new admin chat automatically registered without hardcoded allowlist');
check($api->bans()===[],'scope discovery never cleans existing bots');
$guard->tick(GUARD_CHAT,GUARD_TIME+61);
check($api->bans()===[],'periodic worker does not scan or ban old bots');

[$db,$repo,$api,$guard] = fixture();
$update=admission([101]);$update['message']['chat']['type']='private';
$guard->handle($update,GUARD_TIME);
check($api->calls===[],'private chats excluded');
$update=admission([101,102]);$update['message']['from']['is_bot']=true;
$guard->handle($update,GUARD_TIME);
check($api->bans()===[101,102],'anonymous/system identity never treated as a bannable person');

[$db,$repo,$api,$guard] = fixture();
$anonymous=admission([101,102]);
$anonymous['message']['from']['is_bot']=true;
$anonymous['message']['sender_chat']=$anonymous['message']['chat'];
$guard->handle($anonymous,GUARD_TIME);
$guard->handle(membership(101),GUARD_TIME);
$guard->tick(GUARD_CHAT,GUARD_TIME+61);
check($api->bans()===[] && (int)$db->query("SELECT COUNT(*) FROM bot_guard_joins WHERE decision='approved'")->fetchColumn()===2,
    'anonymous group administrator admits bots, including a companion membership event');

foreach ([['id'=>GUARD_CHAT-1,'type'=>'supergroup'], ['id'=>GUARD_CHAT,'type'=>'channel'], ['id'=>(string)GUARD_CHAT]] as $sender) {
    [$db,$repo,$api,$guard] = fixture();
    $wrongSender=$anonymous;
    $wrongSender['message']['sender_chat']=$sender;
    $guard->handle($wrongSender,GUARD_TIME);
    check($api->bans()===[101,102],'only the exact originating group may act anonymously');
}

[$db,$repo,$api,$guard] = fixture();
$api->failures['banChatMember:101']=[['ok'=>false,'error_code'=>500]];
$guard->handle(membership(101),GUARD_TIME);
$guard->handle($anonymous,GUARD_TIME);
$guard->tick(GUARD_CHAT,GUARD_TIME+61);
check($api->bans()===[101] && $db->query("SELECT state FROM bot_guard_actions")->fetchColumn()==='cancelled',
    'anonymous approval prevents queued removal from a companion membership event');

$file=tempnam(sys_get_temp_dir(),'guard-test-');
try {
    [$db,$repo,$api,$guard]=fixture($file);
    $guard->handle(admission([101]),GUARD_TIME);
    unset($guard,$repo,$db);
    $db=new PDO('sqlite:'.$file);
    $guard=new BotGuard(new BotGuardRepository($db,'','@Koba'),$api,GUARD_SELF);
    $guard->handle(admission([102],10,GUARD_TIME+20),GUARD_TIME+20);
    check($api->bans()===[101,102,10],'counter persists across database reconnection/process restart');
} finally { @unlink($file); }

$file=tempnam(sys_get_temp_dir(),'guard-concurrent-');
try {
    [$db,$repo,$api,$guard]=fixture($file);
    $db->exec('CREATE TABLE guard_concurrency (value INTEGER NOT NULL)');
    $db->exec('INSERT INTO guard_concurrency VALUES (0)');
    $processes=[];
    foreach([101,102] as $botId){
        $process=proc_open([PHP_BINARY,__FILE__,'--lock-worker',$file,(string)$botId],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        check(is_resource($process),'parallel test process started');
        fclose($pipes[0]);
        $processes[]=[$process,$pipes];
    }
    foreach($processes as [$process,$pipes]){
        $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);
        check(proc_close($process)===0,'parallel process completes: '.$out.$err);
    }
    check((int)$db->query('SELECT value FROM guard_concurrency')->fetchColumn()===2,'per-chat lock prevents lost concurrent updates');
    check((int)$db->query('SELECT COUNT(*) FROM bot_guard_joins')->fetchColumn()===2,'concurrent admissions both persist');
    check((int)$db->query("SELECT COUNT(*) FROM bot_guard_actions WHERE kind='user'")->fetchColumn()===1,'second concurrent bot queues the inviter ban exactly once');
} finally { @unlink($file); }

$invalid=false;
try { new BotGuardRepository($db,'unsafe;','@Koba'); } catch (RuntimeException) { $invalid=true; }
check($invalid,'table prefix validated');
$botSource=file_get_contents(dirname(__DIR__).'/Bot.php');
check(strpos($botSource,'BotGuard::supports')<strpos($botSource,"// Reaction updates"),'guard runs before message-only initialization');
check(str_contains($botSource,"if (!empty(\$new_member['is_bot']))"),'bots never receive a welcome');
check(str_contains($botSource,'http_response_code(503)'),'DB/locking failure requests webhook redelivery');
function guest(int $bot=201,int $actor=10,int $message=501,int $at=GUARD_TIME): array {
    return ['update_id'=>$message,'message'=>['message_id'=>$message,'date'=>$at,
        'chat'=>['id'=>GUARD_CHAT,'type'=>'supergroup'],'from'=>['id'=>$bot,'is_bot'=>true],
        'guest_bot_caller_user'=>['id'=>$actor,'is_bot'=>false]]];
}
function deletions(GuardFakeApi $api): array { return array_values(array_filter($api->calls,fn($c)=>$c[0]==='deleteMessage')); }
[$db,$repo,$api,$guard]=fixture();
check(BotGuard::supports(guest()),'recorded guest message path is supported');
$guestAsGroup = guest();
$guestAsGroup['message']['sender_chat'] = $guestAsGroup['message']['chat'];
$guestAsGroup['message']['new_chat_members'] = [['id'=>101,'is_bot'=>true]];
check($guard->handle($guestAsGroup,GUARD_TIME) && $api->bans()===[201] && count(deletions($api))===1,
    'sender_chat cannot grant anonymous service privileges on a guest invocation');
[$db,$repo,$api,$guard]=fixture();
check($guard->handle(guest(),GUARD_TIME),'unauthorized guest consumed before ordinary handlers');
check($api->bans()===[201] && count(deletions($api))===1,'guest bot blocked and message deleted without join');
$guard->handle(guest(),GUARD_TIME+1);
check($api->bans()===[201] && count(deletions($api))===1,'guest redelivery is idempotent');
$guard->handle(guest(201,10,502,GUARD_TIME+2),GUARD_TIME+2);
check(!in_array(10,$api->bans(),true),'same guest bot repeated never counts as second distinct bot');
$guard->handle(guest(202,10,503,GUARD_TIME+3),GUARD_TIME+3);
check(in_array(10,$api->bans(),true),'second distinct guest bot in 60 seconds bans caller');
[$db,$repo,$api,$guard]=fixture();$guard->handle(admission([301]),GUARD_TIME);
$guard->handle(guest(302,10,504,GUARD_TIME+1),GUARD_TIME+1);
check(in_array(10,$api->bans(),true),'guest and member admission share distinct-bot counter');
[$db,$repo,$api,$guard]=fixture();
check(!$guard->handle(guest(201,20),GUARD_TIME) && !$api->bans() && !deletions($api),'administrator guest invocation is allowed');
[$db,$repo,$api,$guard]=fixture();$chatGuest=guest();unset($chatGuest['message']['guest_bot_caller_user']);$chatGuest['message']['guest_bot_caller_chat']=['id'=>-123];
$guard->handle($chatGuest,GUARD_TIME);$chatGuest['message']['from']['id']=202;$chatGuest['message']['message_id']++;
$guard->handle($chatGuest,GUARD_TIME);
check($api->bans()===[201,202] && count(deletions($api))===2,'chat-only callers cannot manufacture human bans');
[$db,$repo,$api,$guard]=fixture();$api->roles[10]=null;
$guard->handle(guest(),GUARD_TIME);$guard->handle(guest(202,10,502),GUARD_TIME);
check($api->bans()===[201,202],'unknown caller role blocks bots but never bans a human');
[$db,$repo,$api,$guard]=fixture();$api->failures['deleteMessage:0']=[['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>120]]];
$guard->handle(guest(),GUARD_TIME);
check($repo->guestMessage(GUARD_CHAT,501)['state']==='pending','failed deletion is persisted');
$restarted=new BotGuard(new BotGuardRepository($db,'','@Koba'),$api,GUARD_SELF);$restarted->tick(GUARD_CHAT,GUARD_TIME+60);
check(count(deletions($api))===1,'guest deletion honors Telegram retry_after');
$restarted->tick(GUARD_CHAT,GUARD_TIME+120);
check($repo->guestMessage(GUARD_CHAT,501)['state']==='done' && count(deletions($api))===2,'guest deletion resumes after service restart');
[$db,$repo,$api,$guard]=fixture();$api->roles[GUARD_SELF]['can_delete_messages']=false;
$guard->handle(guest(),GUARD_TIME);check($api->bans()===[201] && !deletions($api),'missing deletion right does not stop bot ban');
$api->roles[20]=['status'=>'administrator'];$api->roles[10]=['status'=>'administrator'];$api->roles[GUARD_SELF]['can_delete_messages']=true;
$guard->tick(GUARD_CHAT,GUARD_TIME+60);
check(!deletions($api) && $repo->guestMessage(GUARD_CHAT,501)['state']==='approved','retry rechecks newly promoted caller');
[$db,$repo,$api,$guard]=fixture();$api->failures['deleteMessage:0']=[['ok'=>false,'error_code'=>500]];
$guard->handle(guest(),GUARD_TIME);$repo->disable(GUARD_CHAT);$guard->tick(GUARD_CHAT,GUARD_TIME+1000);
check(count(deletions($api))===1 && $repo->guestMessage(GUARD_CHAT,501)['state']==='cancelled','disabling guard cancels queued guest deletions');
[$db,$repo,$api,$guard]=fixture();$api->failures['deleteMessage:0']=[['ok'=>false,'error_code'=>400,'description'=>'Bad Request: message to delete not found']];
$guard->handle(guest(),GUARD_TIME);
check($repo->guestMessage(GUARD_CHAT,501)['state']==='done','already deleted guest message is terminal success');
[$db,$repo,$api,$guard]=fixture();$guard->handle(guest(201,10,501,GUARD_TIME),GUARD_TIME);$guard->handle(guest(202,10,502,GUARD_TIME+60),GUARD_TIME+60);
check(!in_array(10,$api->bans(),true),'exact 60 second boundary does not ban caller');
[$db,$repo,$api,$guard]=fixture();$guard->handle(guest(GUARD_SELF),GUARD_TIME);
check(!$api->bans() && !deletions($api),'protecting bot is never guest moderated');
$ordinary=guest();unset($ordinary['message']['guest_bot_caller_user']);
check(!BotGuard::supports($ordinary),'ordinary bot messages without guest metadata are not retrospectively moderated');
require_once dirname(__DIR__).'/Helpers/ChatSettingsRepository.php';
[$db,$repo,$api,$guard]=fixture();
$sql=str_replace('{{prefix}}','',file_get_contents(dirname(__DIR__).'/migrations/015_chat_settings.sql'));
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') { $sql=str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',$sql); }
else { $sql=preg_replace('/^\s*KEY `[^\n]+\n/m','',$sql);$sql=preg_replace('/,\s*\)/',')',$sql);$sql=preg_replace('/ ENGINE=InnoDB[^;]*;/',';',$sql); }
$db->exec($sql);$settings=new \kirde\KobametalBot\Helpers\ChatSettingsRepository($db,'','@Koba',[20]);
$guard=new BotGuard($repo,$api,GUARD_SELF,$settings);
$settings->change(GUARD_CHAT,'bot_guard',false,20,0,GUARD_TIME);
check(!$guard->handle(guest(),GUARD_TIME) && !$api->bans() && !deletions($api),'guest guard switch off is enforced without effects');
$settings->change(GUARD_CHAT,'bot_guard',true,20,1,GUARD_TIME+20);
$guard->handle(guest(203,10,505,GUARD_TIME+10),GUARD_TIME+30);
check(!$api->bans() && !deletions($api),'old guest event before reenable is not retrospectively moderated');
// Successful summaries use the existing durable cleanup callback, including worker notices.
[$db,$repo,$api]=$f=fixture();$jobs=[];
$guard=new BotGuard($repo,$api,GUARD_SELF,null,function($chat,$id,$due)use(&$jobs){$jobs[]=[$chat,$id,$due];});
$guard->handle(admission([101]),GUARD_TIME);
check($jobs===[[GUARD_CHAT,1,GUARD_TIME+120]],'summary is queued for deletion exactly two minutes later');
$guard->handle(admission([102],10,GUARD_TIME+1),GUARD_TIME+1);
check(count($jobs)===1,'throttled burst does not schedule a nonexistent summary');
$guard->tick(GUARD_CHAT,GUARD_TIME+60);
check(count($jobs)===2&&$jobs[1][2]===GUARD_TIME+180,'worker summary receives its own two-minute deadline');
[$db,$repo,$api]=fixture();$jobs=[];$api->failures['sendMessage:0']=[['ok'=>false,'error_code'=>500]];
$guard=new BotGuard($repo,$api,GUARD_SELF,null,function(...$args)use(&$jobs){$jobs[]=$args;});
$guard->handle(admission([103]),GUARD_TIME);
check($jobs===[],'failed notice send never schedules cleanup');
$guard->tick(GUARD_CHAT,GUARD_TIME+60);
check(count($jobs)===1,'successful notice retry schedules cleanup');
[$db,$repo,$api]=fixture();$jobs=[];$api->failures['sendMessage:0']=[['ok'=>true,'result'=>['message_id'=>44,'date'=>GUARD_TIME+7]]];
$guard=new BotGuard($repo,$api,GUARD_SELF,null,function(...$args)use(&$jobs){$jobs[]=$args;});
$guard->handle(admission([104]),GUARD_TIME);
check($jobs===[[GUARD_CHAT,44,GUARD_TIME+127]],'expiry follows Telegram creation time, not webhook arrival');
require_once dirname(__DIR__).'/Helpers/MessageCleanup.php';
[$db,$repo,$api]=fixture();$path=sys_get_temp_dir().'/guard-expiry-'.bin2hex(random_bytes(8));$deletes=[];
$deleteApi=function($method,$args)use(&$deletes){$deletes[]=[$method,$args];return ['ok'=>true];};
$queue=new \kirde\KobametalBot\Helpers\MessageCleanup($path,$deleteApi);
$guard=new BotGuard($repo,$api,GUARD_SELF,null,fn($chat,$id,$due)=>$queue->schedule($chat,$id,$due));
try {
 $guard->handle(admission([105]),GUARD_TIME);
 check($queue->tick(GUARD_TIME+119)===0&&$deletes===[],'guard summary is not deleted before two minutes');
 $restarted=new \kirde\KobametalBot\Helpers\MessageCleanup($path,$deleteApi);
 check($restarted->tick(GUARD_TIME+120)===1&&$deletes===[['deleteMessage',['chat_id'=>GUARD_CHAT,'message_id'=>1]]],'durable queue deletes exactly the summary after restart at two minutes');
}finally{foreach(glob($path.'/*')?:[] as $file)unlink($file);if(is_file($path.'/.lock'))unlink($path.'/.lock');rmdir($path);}
echo 'bot_guard_checks='.$checks." passed\n";
