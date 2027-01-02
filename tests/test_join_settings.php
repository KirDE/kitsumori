<?php
declare(strict_types=1);
use kirde\KobametalBot\{Bot,IncomingMessage};
use kirde\KobametalBot\Helpers\{AntiSpam,ChatSettingsRepository,ChatSettings,JoinMessageCleaner,WelcomeMessage};
use kirde\KobametalBot\Modules\{WelcomeModule,ChatSettingsModule};
use Medoo\Medoo;
require dirname(__DIR__).'/vendor/autoload.php';
const J_CHAT=-1000001;const J_TIME=1793569000;
$checks=0;
function jcheck(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException('FAILED: '.$label);$checks++;}
function jdb():PDO{
 $path=getenv('KOBA_CHAT_SETTINGS_MYSQL_TEST_CONFIG');$mysql=is_string($path)&&$path!=='';
 if($mysql){$c=require $path;$d=new PDO('mysql:host=localhost;port='.(int)($c['dbPort']??3306).';dbname=ingress_missions;charset=utf8mb4',$c['dbUser'],$c['dbPass']);}
 else{$d=new PDO('sqlite::memory:');}$d->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
 foreach(['014_bot_guard.sql','015_chat_settings.sql','018_guest_bot_guard.sql','019_welcome_template_audit.sql'] as $file){
  if(!$mysql && str_starts_with($file,'019'))continue;
  $sql=str_replace('{{prefix}}','',file_get_contents(dirname(__DIR__).'/migrations/'.$file));
  if($mysql)$sql=str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',$sql);
  else{$sql=preg_replace('/^\s*KEY `[^\n]+\n/m','',$sql);$sql=preg_replace('/,\s*\)/',')',$sql);$sql=preg_replace('/ ENGINE=InnoDB[^;]*;/',';',$sql);}
  $d->exec($sql);
 }return $d;
}
function joinUpdate():array{return ['message'=>['message_id'=>12,'date'=>J_TIME,'chat'=>['id'=>J_CHAT,'type'=>'supergroup'],'from'=>['id'=>10,'is_bot'=>false],'new_chat_members'=>[['id'=>11,'is_bot'=>false,'first_name'=>'Alice']]]];}
function change(ChatSettingsRepository $r,string $f,bool|string $v,int $at=J_TIME-1):void{jcheck($r->change(J_CHAT,$f,$v,800,$r->get(J_CHAT)['revision'],$at),'save '.$f);}
final class JoinApi{
 public array $calls=[];public array $role=['status'=>'administrator','can_delete_messages'=>true];public array $delete=['ok'=>true,'result'=>true];public bool $unknown=false;
 public function __invoke(string $method,array $args):array{$this->calls[]=[$method,$args];return $method==='getChatMember'?($this->unknown?['ok'=>false,'error_code'=>500]:['ok'=>true,'result'=>$this->role]):$this->delete;}
}
$d=jdb();$r=new ChatSettingsRepository($d,'','@Join',[800]);$api=new JoinApi();$clean=new JoinMessageCleaner($r,$api,99);$u=joinUpdate();
jcheck(!$r->enabled(J_CHAT,'delete_join_messages'),'new feature defaults off');
jcheck($r->enabled(J_CHAT,'welcome_enabled') && $r->get(J_CHAT)['welcome_template']==='','existing default welcomes preserved');
jcheck(!$clean->handle($u,J_TIME) && !$api->calls,'off means no Telegram API calls');
change($r,'delete_join_messages',true);jcheck($clean->handle($u,J_TIME),'enabled join cleanup succeeds');
jcheck($api->calls[1]===['deleteMessage',['chat_id'=>J_CHAT,'message_id'=>12]],'only the join service message is deleted');
foreach(['text','pinned_message'] as $kind){$x=$u;unset($x['message']['new_chat_members']);$x['message'][$kind]='hello';$n=count($api->calls);jcheck(!$clean->handle($x,J_TIME)&&count($api->calls)===$n,'does not clean '.$kind);}
// Telegram emits the same left_chat_member service field for exits and removals.
foreach([false,true] as $kicked){
 $x=$u;unset($x['message']['new_chat_members']);$x['message']['left_chat_member']=['id'=>11,'is_bot'=>false];$x['message']['from']['id']=$kicked?10:11;
 $n=count($api->calls);jcheck($clean->handle($x,J_TIME),'cleans '.($kicked?'admin removal':'voluntary exit'));
 jcheck($api->calls[$n+1]===['deleteMessage',['chat_id'=>J_CHAT,'message_id'=>12]],'deletes only exit/removal service message');
 $leave=$x;$bad=$x;$bad['message']['date']=J_TIME-2;$n=count($api->calls);jcheck(!$clean->handle($bad,J_TIME)&&count($api->calls)===$n,'old leave is not replayed');
 $bad=$x;$bad['message']['chat']['id']=J_CHAT-1;jcheck(!$clean->handle($bad,J_TIME),'leave chat setting isolation');
 $bad=$x;$bad['edited_message']=$bad['message'];jcheck(!$clean->handle($bad,J_TIME),'edited leave excluded');
 $api->role['can_delete_messages']=false;$n=count($api->calls);jcheck(!$clean->handle($x,J_TIME)&&count($api->calls)===$n+1,'leave requires deletion permission');$api->role['can_delete_messages']=true;
 $api->delete=['ok'=>false,'error_code'=>400,'description'=>'Bad Request: message to delete not found'];jcheck($clean->handle($x,J_TIME),'already deleted leave is idempotent');
 $api->delete=['ok'=>false,'error_code'=>429];$thrown=false;try{$clean->handle($x,J_TIME);}catch(RuntimeException){$thrown=true;}jcheck($thrown,'leave rate limit requests redelivery');$api->delete=['ok'=>true,'result'=>true];
}
$x=$u;$x['edited_message']=$x['message'];jcheck(!$clean->handle($x,J_TIME),'edits are not cleaned');
$x=$u;$x['message']['chat']['type']='private';jcheck(!$clean->handle($x,J_TIME),'private messages excluded');
$x=$u;$x['message']['chat']['id']=J_CHAT-1;jcheck(!$clean->handle($x,J_TIME),'chat setting isolation');
$x=$u;$x['message']['date']=J_TIME-2;jcheck(!$clean->handle($x,J_TIME),'messages before enable are not replayed');
$api->role['can_delete_messages']=false;$n=count($api->calls);jcheck(!$clean->handle($u,J_TIME)&&count($api->calls)===$n+1,'missing deletion rights do not call delete');
$api->role=['status'=>'member','can_delete_messages'=>true];jcheck(!$clean->handle($u,J_TIME),'non-admin cannot clean');
$api->role=['status'=>'administrator','can_delete_messages'=>true];
$api->delete=['ok'=>false,'error_code'=>400,'description'=>'Bad Request: message to delete not found'];jcheck($clean->handle($u,J_TIME),'already deleted join is idempotent success');
$api->delete=['ok'=>false,'error_code'=>403];jcheck(!$clean->handle($u,J_TIME),'permanent API rejection does not break normal greeting flow');
foreach([429,500,0] as $code){$api->delete=['ok'=>false,'error_code'=>$code];$thrown=false;try{$clean->handle($u,J_TIME);}catch(RuntimeException){$thrown=true;}jcheck($thrown,'transient deletion failure requests webhook redelivery '.$code);}
$api->unknown=true;$thrown=false;try{$clean->handle($u,J_TIME);}catch(RuntimeException){$thrown=true;}jcheck($thrown,'unknown bot role is retryable');$api->unknown=false;
change($r,'delete_join_messages',false);jcheck(!$clean->handle($u,J_TIME),'disabled again stops cleanup');$n=count($api->calls);jcheck(!$clean->handle($leave,J_TIME)&&count($api->calls)===$n,'disabled leave cleanup makes no API calls');
$user=['id'=>11,'first_name'=>'Alice <script>','is_bot'=>false];$base=WelcomeMessage::render($r->get(J_CHAT),$user);
jcheck($base!==null && str_contains($base,'tg://user?id=11'),'standard welcome retained');
change($r,'welcome_template','Hello {name}! <b>literal HTML</b>');$text=WelcomeMessage::render($r->get(J_CHAT),$user);
jcheck(str_contains($text,'&lt;b&gt;literal HTML&lt;/b&gt;')&&str_contains($text,'Alice &lt;script&gt;'),'custom text and participant name are escaped');
jcheck(str_contains($text,'tg://user?id=11')&&!str_contains($text,'{name}'),'member placeholder inserts a safe mention');
$long=str_repeat('🌸',990).'{name}';change($r,'welcome_template',$long);
jcheck((new ChatSettingsRepository($d,'','@Join',[800]))->get(J_CHAT)['welcome_template']===$long,'long Unicode template survives reconnect');
$q=$d->query("SELECT new_value FROM bot_chat_settings_audit WHERE setting_key='welcome_template' ORDER BY revision DESC LIMIT 1");jcheck($q->fetchColumn()===$long,'audit preserves complete template, not truncated to boolean or locale length');
$bad=false;try{$r->change(J_CHAT,'welcome_template',str_repeat('x',1001),800,$r->get(J_CHAT)['revision']);}catch(InvalidArgumentException){$bad=true;}jcheck($bad,'oversized template rejected');
jcheck($r->get(J_CHAT-1)['welcome_template']==='','welcome templates isolated by chat');
change($r,'welcome_enabled',false);jcheck(WelcomeMessage::render($r->get(J_CHAT),$user)===null,'welcome can be disabled separately');
change($r,'welcome_enabled',true);change($r,'welcome_template','');jcheck(WelcomeMessage::render($r->get(J_CHAT),$user)===$base,'reset restores translated default');
jcheck(WelcomeMessage::render($r->get(J_CHAT),['id'=>12,'is_bot'=>true])===null,'bots do not receive welcomes');
final class JoinSettingsBot extends Bot{
 public array $sent=[],$edits=[],$answers=[];public bool $admin=true;
 public function __construct(PDO $d){$this->db=(object)['pdo'=>$d];$this->botName='@Join';$this->chatId=J_CHAT;$this->messageId=12;$this->adminIds=[800];(new ReflectionProperty(Bot::class,'config'))->setValue($this,['dbPrefix'=>'','superAdminIds'=>[800]]);}
 public function canManageChatSettings(int $c,int $u):bool{return $u===800 || ($c===J_CHAT&&$u===10&&$this->admin);}
 public function sendMessage($t,$p=[]){$this->sent[]=[$t,$p];}
 public function editMessageText($c,$i,string $t,array $p=[]){$this->edits[]=[$t,$p];}
 public function answerCallbackQuery($i,$t=null,$a=false){$this->answers[]=[$t,$a];}
 public function chatSettingsCapabilities(int $c):array{return ['can_restrict'=>true,'can_delete'=>true];}
 public function log($t){}
}
function jmessage(string $text,int $user=10):IncomingMessage{$u=joinUpdate();$u['message']['text']=$text;unset($u['message']['new_chat_members']);$u['message']['from']['id']=$user;return new IncomingMessage('Join',json_encode($u));}
$b=new JoinSettingsBot($d);$mod=new WelcomeModule($b);$mod->handle(jmessage('/setwelcome Привет, {name}!'),[]);
jcheck($r->get(J_CHAT)['welcome_template']==='Привет, {name}!','current chat admin sets custom welcome');
$mod->handle(jmessage('/setwelcome ATTACK',20),[]);jcheck($r->get(J_CHAT)['welcome_template']==='Привет, {name}!','ordinary member cannot change welcome');
$b->admin=false;$mod->handle(jmessage('/setwelcome LOST_RIGHTS'),[]);jcheck($r->get(J_CHAT)['welcome_template']==='Привет, {name}!','role loss blocks command');
$mod->handle(jmessage('/setwelcome default',800),[]);jcheck($r->get(J_CHAT)['welcome_template']==='','configured superadmin resets welcome');
$b->admin=true;$panel=new ChatSettingsModule($b);$panel->handle(jmessage('/chatsettings'),[]);$keyboard=json_decode(end($b->sent)[1]['reply_markup'],true)['inline_keyboard'];
jcheck(count(array_filter($keyboard,fn($v)=>str_contains($v[0]['callback_data'],'|welcome|')))==1,'welcome editor is discoverable from chat settings');
$revision=$r->get(J_CHAT)['revision'];$callback=['id'=>'cb','from'=>['id'=>10],'message'=>['message_id'=>12,'chat'=>['id'=>J_CHAT]]];
$panel->handleCallback('cs|'.J_CHAT.'|'.$revision.'|welcome|0',$callback);jcheck(str_contains(end($b->edits)[0],'/setwelcome'),'editor shows instructions');
change($r,'welcome_template','new');$panel->handleCallback('cs|'.J_CHAT.'|'.$revision.'|welcome_reset|0',$callback);
jcheck($r->get(J_CHAT)['welcome_template']==='new','stale reset cannot overwrite newer welcome');
$source=file_get_contents(dirname(__DIR__).'/Bot.php');
jcheck(strpos($source,'$this->passesAdmission(') < strpos($source,'$this->processMessage(')
    && strpos($source,'$this->passesNewMessageChecks(') < strpos($source,'$this->archiveMessage('),
    'cleanup runs after admission protection and before archive deduplication');

// Use the real archive gate, per-chat policy and module registration. The only bot
// in this join is the receiving bot itself, so admission never contacts Telegram.
final class JoinDelivery extends Bot
{
    public array $sent = [];

    public static function deliver(Medoo $db, array $update, bool $enabled): self
    {
        $base = [
            'modules' => ['welcome'], 'activation_required' => false,
            'features' => ChatSettings::defaults(J_CHAT, []),
            'ai' => ['enabled'=>false, 'model'=>'gpt-6-luna', 'web_search'=>false, 'images'=>false, 'image_analysis'=>false],
        ];
        $bot = new self([
            'botName'=>'Join', 'botApiToken'=>'99:fixture', 'dbPrefix'=>'',
            'profiles'=>['default'=>['modules'=>[], 'features'=>[], 'legacy_reactions'=>false]],
            'runtimePolicies'=>[0=>$base, J_CHAT=>['modules'=>$enabled ? ['welcome'] : []]],
        ], $db);
        $bot->processUpdate(new IncomingMessage($bot->telegramUsername(), json_encode($update, JSON_THROW_ON_ERROR)));
        return $bot;
    }

    public function antiSpamService(): ?AntiSpam { return null; }
    public function register() {}
    public function getSettings($id) { return []; }
    public function processPendingDeletions(): void {}
    public function log($text) {}
    public function sendMessage($text, $params=[]) { $this->sent[] = $text; }
}

$d->exec('CREATE TEMPORARY TABLE bot_messages (bot_name VARCHAR(100), chat_id BIGINT, message_id BIGINT,
    user_id BIGINT, type TEXT, message TEXT, sender_tag TEXT, media_group_id TEXT, reply_to_message_id BIGINT,
    PRIMARY KEY(bot_name,chat_id,message_id))');
$db = new Medoo(['type'=>$d->getAttribute(PDO::ATTR_DRIVER_NAME), 'pdo'=>$d]);
$join = joinUpdate();
$join['message']['new_chat_members'] = [$user, ['id'=>99,'is_bot'=>true], ['id'=>12,'first_name'=>'Bob','is_bot'=>false]];
change($r,'welcome_template','<hello> {name}');
$sent = (JoinDelivery::deliver($db,$join,true))->sent;
jcheck(count($sent)===2 && str_contains($sent[0],'&lt;hello&gt;') && str_contains($sent[0],'Alice &lt;script&gt;')
    && str_contains($sent[0],'tg://user?id=11')
    && str_contains($sent[1],'tg://user?id=12'),'enabled module greets each human with escaped template, skipping bots');
$ordinaryWelcome = $sent[0];
jcheck(!(JoinDelivery::deliver($db,$join,true))->sent, 'redelivery does not repeat greetings');
$join['message']['message_id']++;
jcheck(!(JoinDelivery::deliver($db,$join,false))->sent, 'removing the module stops greetings despite the saved flag');
jcheck($r->get(J_CHAT)['welcome_template']==='<hello> {name}', 'disabled module preserves template');
$other = $join;
$other['message']['chat']['id'] = J_CHAT-1;
jcheck($r->change(J_CHAT-1,'locale','en',800,0), 'second chat selects English');
$sent = (JoinDelivery::deliver($db,$other,false))->sent;
jcheck(count($sent)===2 && str_starts_with($sent[0],'Welcome, '), 'second chat retains its module and locale');
$englishWelcome = $sent[0];
change($r,'welcome_enabled',false);
foreach ([true,false] as $enabled) {
    $join['message']['message_id']++;
    jcheck(!(JoinDelivery::deliver($db,$join,$enabled))->sent, 'disabled chat flag always suppresses greetings');
}
jcheck($db->count('bot_messages')===5,'independent service messages archived once even without greetings');

$community = ['message' => [
    'message_id' => 20, 'date' => J_TIME, 'chat' => ['id'=>J_CHAT, 'type'=>'supergroup'],
    'from' => $user,
    'community_chat_joined' => ['community' => ['id'=>901, 'name'=>'Example Community']],
]];
change($r,'welcome_enabled',true);
jcheck(JoinDelivery::deliver($db,$community,true)->sent === [$ordinaryWelcome],
    'community join greets only the sender using the saved template and escaped mention');
jcheck(!JoinDelivery::deliver($db,$community,true)->sent, 'community join redelivery is silent');
$archived = $db->get('bot_messages', ['type','user_id','message'], ['chat_id'=>J_CHAT,'message_id'=>20]);
jcheck($archived['type']==='community_chat_joined' && (int)$archived['user_id']===$user['id']
    && json_decode($archived['message'],true)===$community['message']['community_chat_joined'],
    'community join keeps its original type, sender and community metadata');

$other = $community;
$other['message']['chat']['id'] = J_CHAT-1;
jcheck(JoinDelivery::deliver($db,$other,true)->sent === [$englishWelcome],
    'same message ID in another chat uses its localized default greeting');
$community['message']['message_id']++;
$mixed = $community;
$mixed['message']['new_chat_members'] = [['id'=>12,'first_name'=>'Bob','is_bot'=>false]];
$greetings = JoinDelivery::deliver($db,$mixed,true)->sent;
jcheck(count($greetings)===1 && str_contains($greetings[0],'tg://user?id=12'),
    'explicit member list takes precedence over the community sender');

foreach ([
    'bot' => ['from'=>['id'=>99,'is_bot'=>true]],
    'missing sender' => ['from'=>null],
    'invalid sender' => ['from'=>['id'=>-1,'is_bot'=>false]],
    'anonymous sender' => ['sender_chat'=>['id'=>J_CHAT]],
    'private chat' => ['chat'=>['id'=>11,'type'=>'private']],
    'missing community' => ['community_chat_joined'=>[]],
] as $case => $override) {
    $community['message']['message_id']++;
    $invalid = ['message'=>$override + $community['message']];
    jcheck(!JoinDelivery::deliver($db,$invalid,true)->sent, 'no community welcome for '.$case);
}
$community['message']['message_id']++;
jcheck(!JoinDelivery::deliver($db,$community,false)->sent, 'community join respects disabled module');
change($r,'welcome_enabled',false);
$community['message']['message_id']++;
jcheck(!JoinDelivery::deliver($db,$community,true)->sent, 'community join respects disabled chat flag');
echo 'join_settings_checks='.$checks." passed\n";
