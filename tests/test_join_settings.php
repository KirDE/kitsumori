<?php
declare(strict_types=1);
use kirde\KobametalBot\{Bot,IncomingMessage};
use kirde\KobametalBot\Helpers\{ChatSettingsRepository,ChatSettings,JoinMessageCleaner,WelcomeMessage};
use kirde\KobametalBot\Modules\{WelcomeModule,ChatSettingsModule};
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
jcheck(strpos($source,'$cleaner->handle')>strpos($source,'$guard->handle') && strpos($source,'$cleaner->handle')<strpos($source,'// check if a message exists'),'cleanup runs after admission protection and before archive deduplication');
jcheck(str_contains($source,'WelcomeMessage::render')&&str_contains($source,'$this->work(); // Let the baby dance!'),'cleanup does not consume the existing welcome pipeline');
echo 'join_settings_checks='.$checks." passed\n";
