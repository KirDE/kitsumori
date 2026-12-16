<?php

declare(strict_types=1);
use kirde\KobametalBot\Helpers\{SpamMatcher,SpamRepository,ChatSettingsRepository,AntiSpam};
use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Modules\SpamModule;

require dirname(__DIR__).'/vendor/autoload.php';
const SP_CHAT=-100001;
const SP_TIME=1793564300;
const SP_TEXT='Срочно набираем сотрудников для удалённой работы на удобных условиях без опыта и вложений. Ежедневные выплаты от 5000 рублей, свободный график, обучение бесплатно. Подробности и запись только у нашего менеджера https://t.me/job_scam_contact';
$checks=0;
function spCheck(bool $ok,string $label):void{global $checks;if(!$ok){throw new RuntimeException('FAILED: '.$label);}$checks++;}
function spDatabase(?string $file=null):PDO{
 $path=getenv('KOBA_CHAT_SETTINGS_MYSQL_TEST_CONFIG');$mysql=$file===null && is_string($path) && $path!=='';
 if($mysql){$c=require $path;$pdo=new PDO('mysql:host=localhost;port='.(int)($c['dbPort']??3306).';dbname=ingress_missions;charset=utf8mb4',$c['dbUser'],$c['dbPass']);}
 else{$pdo=new PDO('sqlite:'.($file??':memory:'));$pdo->exec('PRAGMA busy_timeout=3000');}
 $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
 foreach(['018_guest_bot_guard.sql','014_bot_guard.sql','015_chat_settings.sql','017_learned_antispam.sql'] as $fileName){
  $sql=str_replace('{{prefix}}','',file_get_contents(dirname(__DIR__).'/migrations/'.$fileName));
  if($mysql){$sql=str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',$sql);}
  else{$sql=preg_replace('/^\s*KEY `[^\n]+\n/m','',$sql);$sql=preg_replace('/UNIQUE KEY `[^`]+`/','UNIQUE',$sql);$sql=preg_replace('/,\s*\)/',')',$sql);$sql=preg_replace('/ ENGINE=InnoDB[^;]*;/',';',$sql);}
  $pdo->exec($sql);
 }
 if($mysql){$pdo->exec(str_replace('{{prefix}}','',file_get_contents(dirname(__DIR__).'/migrations/016_chat_locale.sql')));}
 $pdo->exec('CREATE '.($mysql?'TEMPORARY ':'').'TABLE IF NOT EXISTS bot_users (bot_name VARCHAR(64),user_id BIGINT,reg_date DATETIME)');
 $pdo->exec('CREATE '.($mysql?'TEMPORARY ':'').'TABLE IF NOT EXISTS bot_messages (bot_name VARCHAR(64),message_id BIGINT,user_id BIGINT,chat_id BIGINT,type VARCHAR(32),message TEXT,date DATETIME)');
 $pdo->exec('CREATE '.($mysql?'TEMPORARY ':'').'TABLE IF NOT EXISTS bot_message_edits (bot_name VARCHAR(64),message_id BIGINT,chat_id BIGINT,edited_message TEXT)');
 return $pdo;
}
function msg(int $id,string $text=SP_TEXT,int $user=20,int $chat=SP_CHAT,int $date=SP_TIME):array{
 return ['message_id'=>$id,'date'=>$date,'chat'=>['id'=>$chat,'type'=>'supergroup'],'from'=>['id'=>$user,'is_bot'=>false],'text'=>$text];
}
function command(int $id=100,int $actor=10,array $target=[]):array{
 $m=msg($id,'/spam',$actor);$m['reply_to_message']=$target?:msg(50);return $m;
}
final class SpamApi{
 public array $calls=[],$roles=[],$unknown=[],$fail=[],$responses=[];public ?Closure $onBan=null;public ?Closure $onDelete=null;
 public function __invoke(string $method,array $args):array{
  $this->calls[]=[$method,$args];$chat=$args['chat_id'];$user=$args['user_id']??0;
  $key=$method.':'.$user;
  if(!empty($this->responses[$key])){$r=array_shift($this->responses[$key]);if($r instanceof Throwable){throw $r;}return $r;}
  if($method==='getChatMember'){
   if(in_array($user,$this->unknown,true)){return ['ok'=>false,'error_code'=>500];}
   if(isset($this->roles[$chat.':'.$user])){return ['ok'=>true,'result'=>$this->roles[$chat.':'.$user]];}
   return ['ok'=>true,'result'=>$user===99?['status'=>'administrator','can_restrict_members'=>true,'can_delete_messages'=>true]:['status'=>$user===10?'administrator':'member']];
  }
  if(isset($this->fail[$method])){return $this->fail[$method];}
  if($method==='banChatMember'){
   if($this->onBan){($this->onBan)($args);}
   $this->roles[$chat.':'.$user]=['status'=>'kicked'];
  }
  if($method==='unbanChatMember' && ($this->roles[$chat.':'.$user]['status']??null)==='kicked'){
   $this->roles[$chat.':'.$user]=['status'=>'left'];
  }
  if($method==='deleteMessage' && $this->onDelete){($this->onDelete)($args);}
  return ['ok'=>true,'result'=>true];
 }
 public function calls(string $method):array{return array_values(array_filter($this->calls,fn($c)=>$c[0]===$method));}
}
function fixture(?PDO $pdo=null):array{
 $pdo??=spDatabase();$r=new SpamRepository($pdo,'','@SpamTest');$s=new ChatSettingsRepository($pdo,'','@SpamTest',[800]);$api=new SpamApi();
 foreach([20,90] as $knownUser){$r->observe($knownUser,SP_TIME);}
 return [$pdo,$r,$s,$api,new AntiSpam($r,$s,$api,99,[800],'@SpamTest')];
}
function flag(ChatSettingsRepository $s,string $feature,bool $value,int $at=SP_TIME+10):void{spCheck($s->change(SP_CHAT,$feature,$value,800,$s->get(SP_CHAT)['revision'],$at),'change '.$feature);}
function trained():array{$f=fixture();$f[4]->handle(command(),1000,false,SP_TIME);return $f;}
if(($argv[1]??'')==='--worker'){
 $pdo=new PDO('sqlite:'.$argv[2]);$pdo->exec('PRAGMA busy_timeout=3000');$f=fixture($pdo);$api=$f[3];
 $api->onBan=function()use($argv){file_put_contents($argv[3],"ban\n",FILE_APPEND|LOCK_EX);};
 $api->onDelete=function()use($argv){file_put_contents($argv[3],"delete\n",FILE_APPEND|LOCK_EX);};
 $f[4]->handle(msg(4000,SP_TEXT,90,SP_CHAT,SP_TIME+1),4000,false,SP_TIME+1);exit;
}
$sample=SpamMatcher::sample(msg(1));spCheck($sample['usable'] && $sample['fuzzy'],'specific long sample supports conservative fuzzy rules');
spCheck(SpamMatcher::match($sample,SpamMatcher::sample(msg(2)))['kind']==='exact','exact fingerprint');
$punct=str_replace('Срочно','СРОЧНО',str_replace('сотрудников','сотрудни'."\u{200B}".'ков',SP_TEXT)).'!!!';
spCheck(SpamMatcher::match($sample,SpamMatcher::sample(msg(2,$punct)))['kind']==='exact','case punctuation zero-width normalized');
$variant=str_replace('5000','6000',SP_TEXT);
spCheck(SpamMatcher::match($sample,SpamMatcher::sample(msg(2,$variant)))['kind']==='similar','changed amount retains concrete spam-template similarity');
spCheck(SpamMatcher::match($sample,SpamMatcher::sample(msg(2,$variant)),false)===null,'exact-only mode rejects fuzzy variation');
spCheck(SpamMatcher::match($sample,SpamMatcher::sample(msg(2,'Обсуждаем удалённую работу и выплаты. Кто был на концерте BABYMETAL?')))===null,'same subject is not same spam template');
spCheck(!SpamMatcher::sample(msg(2,'https://t.me'))['usable'],'common host alone cannot become a rule');
spCheck(SpamMatcher::sample(msg(2,'Привет'))['usable'],'explicit administrator sample may be one word');
spCheck(!SpamMatcher::sample(msg(2," \u{200B}!!!"))['usable'],'empty normalized text cannot train');
foreach(['Осторожно! Это мошенничество: ','Warning: this is a scam. ','Cuidado: esto es una estafa. '] as $prefix){spCheck(SpamMatcher::match($sample,SpamMatcher::sample(msg(2,$prefix.SP_TEXT)))===null,'warning quotation is not punished');}
$q=msg(2);$q['entities']=[['type'=>'blockquote','offset'=>0,'length'=>100]];
spCheck(SpamMatcher::match($sample,SpamMatcher::sample($q))===null,'Telegram blockquote protected');
$hidden=msg(2,'Работа без вложений, подробности у менеджера');$hidden['entities']=[['type'=>'text_link','url'=>'https://t.me/job_scam_contact','offset'=>0,'length'=>6]];
spCheck(in_array('t.me/job_scam_contact',SpamMatcher::sample($hidden)['anchors'],true),'hidden link fingerprint retained');
$photo=msg(2,'');$photo['photo']=[['file_id'=>'one','file_unique_id'=>'image-a']];$other=$photo;$other['photo'][0]['file_id']='different-transient-id';
spCheck(SpamMatcher::match(SpamMatcher::sample($photo),SpamMatcher::sample($other))['kind']==='exact','media uses stable unique fingerprint');
$other['photo'][0]['file_unique_id']='image-b';spCheck(SpamMatcher::match(SpamMatcher::sample($photo),SpamMatcher::sample($other))===null,'different image is not same media');

// Short templates, reordered phrases, amount changes and old persisted flags.
$similarPairs = [
 ['Предлагаем курьерам доставку посылок вечером, оплата ежедневно', 'Курьерам предлагаем доставку посылок утром, оплата ежедневно'],
 ['Поможем погасить задолженность, подробности в личном сообщении', 'Поможем погасить задолженность в личном сообщении'],
 ['Раздаю пробники товара первым 5 желающим', 'Первым 9 желающим раздаю пробники товара'],
 ['Приглашаем водителей доставлять посылки собственным транспортом', 'Приглашаем водителей доставлять посылки своим собственным транспортом'],
 ['Deliver parcels around town, earn 200 daily', 'Earn 350 daily, deliver parcels around town'],
 ['Ищем помощников для доставки заказов, ежедневная оплата', 'Ищем помощников для доставки заказов, хорошая ежедневная оплата'],
];
foreach ($similarPairs as [$original,$changed]) {
 $old = SpamMatcher::sample(msg(1,$original)); $old['fuzzy']=false;
 $candidate = SpamMatcher::sample(msg(2,$changed));
 spCheck((SpamMatcher::match($old,$candidate)['kind']??'')==='similar','existing short rule catches template variant');
 spCheck(SpamMatcher::match($old,$candidate,false)===null,'short similarity obeys exact-only switch');
 foreach (['Обсуждаем: ', 'Осторожно! Это мошенничество: '] as $prefix) {
  spCheck(SpamMatcher::match($old,SpamMatcher::sample(msg(3,$prefix.$changed)))===null,'discussion/warning about a short template is protected');
 }
}
foreach ([
 ['Привет всем', 'Привет всем друзьям'],
 ['Поможем погасить задолженность, подробности в личном сообщении', 'Как погасить задолженность? Поделитесь опытом'],
 ['Нужны водители межгород на своем авто', 'Водители обсуждают поездку на концерт на своем авто'],
 ['Предлагаем доставку заказов, оплата ежедневно', 'Обсуждаем доставку заказов: оплата ежедневно?'],
 ['Работа через https://t.me/example_contact', 'Концерт через https://t.me/example_contact'],
 ['Предлагаем доставлять посылки ежедневно', 'Не предлагаем доставлять посылки ежедневно'],
 ['Deliver parcels around town daily', 'Do not deliver parcels around town daily'],
 ['Предлагаем доставлять посылки ежедневно', 'Предлагаем доставлять посылки ежедневно '.str_repeat('слово ',301)],
] as [$original,$innocent]) {
 spCheck(SpamMatcher::match(SpamMatcher::sample(msg(1,$original)),SpamMatcher::sample(msg(2,$innocent)))===null,'shared topic, contact or tiny phrase is not sufficient: '.$original);
}

[$db,$r,$s,$api,$guard]=fixture();
$guard->handle(command(100,20),1000,false,SP_TIME);
spCheck(!$api->calls('banChatMember') && !$r->rules(SP_CHAT,true),'ordinary member cannot train');
$guard->handle(command(100,800),1000,false,SP_TIME);
spCheck(count($api->calls('banChatMember'))===1 && count($api->calls('deleteMessage'))===1,'configured superadmin can train and perform both effects');
$rule=$r->rules(SP_CHAT,true)[0];
spCheck($rule['created_by']==800 && $rule['source_message_id']==50,'rule provenance saved');
spCheck(count($api->calls('sendMessage'))===2,'one denial plus one training confirmation');
$guard->handle(command(100,800),1000,false,SP_TIME+1);
spCheck(count($api->calls('banChatMember'))===1 && count($api->calls('deleteMessage'))===1 && count($api->calls('sendMessage'))===2,'redelivered command does not repeat effects or confirmation');
spCheck((int)$db->query('SELECT COUNT(*) FROM bot_spam_rule_audit')->fetchColumn()===1,'duplicate command does not repeat learning audit');
spCheck(!$guard->handle(msg(201,SP_TEXT,30,SP_CHAT-1,SP_TIME+1),1001,false,SP_TIME+1),'rules scoped to current chat');
spCheck($guard->handle(msg(202,SP_TEXT,30,SP_CHAT,SP_TIME+1),1002,false,SP_TIME+1),'matching new message consumed early');
spCheck(count($api->calls('banChatMember'))===2 && count($api->calls('deleteMessage'))===2,'new author banned and matching message deleted');
$guard->handle(msg(202,SP_TEXT,30,SP_CHAT,SP_TIME+1),1002,false,SP_TIME+1);
spCheck(count($api->calls('deleteMessage'))===2,'duplicate ordinary update idempotent');
spCheck($guard->handle(msg(203,$variant,31,SP_CHAT,SP_TIME+2),1003,false,SP_TIME+2),'similar concrete template matched');
spCheck(count($api->calls('banChatMember'))===3,'similar-message author banned');
$guard->handle(msg(204,SP_TEXT,10,SP_CHAT,SP_TIME+3),1004,false,SP_TIME+3);
$guard->handle(msg(205,SP_TEXT,800,SP_CHAT,SP_TIME+3),1005,false,SP_TIME+3);
$guard->handle(msg(206,SP_TEXT,99,SP_CHAT,SP_TIME+3),1006,false,SP_TIME+3);
spCheck(count($api->calls('banChatMember'))===3,'chat admins, superadmins and self exempt');
foreach([10,800,99] as $protected){$guard->handle(command(300+$protected,10,msg(500,SP_TEXT,$protected)),3000+$protected,false,SP_TIME+4);}
spCheck(count($api->calls('banChatMember'))===3,'manual spam cannot punish protected users');
$anonymous=msg(207);$anonymous['sender_chat']=['id'=>-500];spCheck(!$guard->handle($anonymous,1100,false,SP_TIME+5),'channel sender not attributed to fake user');
$forward=msg(208);$forward['is_automatic_forward']=true;spCheck(!$guard->handle($forward,1101,false,SP_TIME+5),'automatic channel forwards excluded');
$guard->handle(command(600,10,msg(601,'')),1600,false,SP_TIME+5);
spCheck(count($api->calls('banChatMember'))===3,'already-banned original author is not banned twice');
spCheck(count($r->rules(SP_CHAT,true))===1 && $r->countRules(SP_CHAT)===2,'empty sample saved inactive without autoban');
$before=count($api->calls('banChatMember'));spCheck(!$guard->handle(msg(209,'Привет',40,SP_CHAT,SP_TIME+6),1200,false,SP_TIME+6),'generic future greeting remains unpunished');
$edit=msg(210,SP_TEXT,41,SP_CHAT,SP_TIME-100);$edit['edit_date']=SP_TIME+7;
spCheck($guard->handle($edit,1201,true,SP_TIME+7),'edited message checked');
$old=msg(211,SP_TEXT,42,SP_CHAT,SP_TIME-1);spCheck(!$guard->handle($old,1202,false,SP_TIME+7),'pre-rule history not replayed');
$editedCommand=command(700);spCheck($guard->handle($editedCommand,1700,true,SP_TIME+8),'editing moderation command consumed without execution');
spCheck($r->countRules(SP_CHAT)===2,'edited command does not learn');

[$db,$r,$s,$api,$guard]=trained();$rule=$r->rules(SP_CHAT,true)[0];
$api->fail['banChatMember']=['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>123]];
$guard->handle(msg(210,SP_TEXT,45,SP_CHAT,SP_TIME+1),1200,false,SP_TIME+1);
$pending=$r->pending(SP_CHAT,SP_TIME+500);spCheck(count($pending)===1 && $pending[0]['retry_at']==SP_TIME+124,'retry_after respected and durable event stored');
spCheck($pending[0]['ban_state']==='pending' && count($api->calls('deleteMessage'))===1,'delete waits for confirmed ban');
unset($api->fail['banChatMember']);$restarted=new AntiSpam(new SpamRepository($db,'','@SpamTest'),new ChatSettingsRepository($db,'','@SpamTest',[800]),$api,99,[800],'@SpamTest');
$restarted->tick(SP_CHAT,SP_TIME+123);spCheck(count($api->calls('banChatMember'))===2,'worker does not retry early');
$restarted->tick(SP_CHAT,SP_TIME+124);spCheck(count($api->calls('banChatMember'))===3 && count($api->calls('deleteMessage'))===2,'restart recovers pending ban and delete');
$api->fail['deleteMessage']=['ok'=>false,'error_code'=>500];$guard->handle(msg(211,SP_TEXT,46,SP_CHAT,SP_TIME+2),1201,false,SP_TIME+2);
$before=count($api->calls('banChatMember'));unset($api->fail['deleteMessage']);$guard->tick(SP_CHAT,SP_TIME+1000);
spCheck(count($api->calls('banChatMember'))===$before,'delete retry never repeats successful ban');

[$db,$r,$s,$api,$guard]=trained();$api->unknown=[50];$guard->handle(msg(250,SP_TEXT,50,SP_CHAT,SP_TIME+1),1250,false,SP_TIME+1);
spCheck(count($api->calls('banChatMember'))===1,'unknown author rights never justify ban');
$api->unknown=[];$api->roles[SP_CHAT.':50']=['status'=>'administrator'];$guard->tick(SP_CHAT,SP_TIME+100);
spCheck(count($api->calls('banChatMember'))===1 && !$r->pending(SP_CHAT,SP_TIME+500),'promotion before retry cancels punishment');
$api->roles[SP_CHAT.':99']=['status'=>'administrator','can_restrict_members'=>false,'can_delete_messages'=>true];
$guard->handle(msg(251,SP_TEXT,51,SP_CHAT,SP_TIME+2),1251,false,SP_TIME+2);
spCheck(count($api->calls('banChatMember'))===1 && count($r->pending(SP_CHAT,SP_TIME+500))===1,'lost bot rights keep action pending without effects');
flag($s,'antispam',false,SP_TIME+3);spCheck(!$r->pending(SP_CHAT,SP_TIME+500),'disable antispam cancels queued actions');
flag($s,'antispam',true,SP_TIME+4);$api->roles=[];$guard->tick(SP_CHAT,SP_TIME+1000);
spCheck(count($api->calls('banChatMember'))===1,'reenable never resurrects cancelled punishments');
spCheck(!$guard->handle(msg(252,SP_TEXT,52,SP_CHAT,SP_TIME+2),1252,false,SP_TIME+5),'old events excluded after reenable');

[$db,$r,$s,$api,$guard]=trained();$api->fail['banChatMember']=['ok'=>false,'error_code'=>500];
$guard->handle(msg(260,SP_TEXT,60,SP_CHAT,SP_TIME+1),1260,false,SP_TIME+1);
$corrected=msg(260,'Я исправил сообщение и теперь обсуждаю концерт.',60,SP_CHAT,SP_TIME+2);$corrected['edit_date']=SP_TIME+2;
$guard->handle($corrected,1261,true,SP_TIME+2);
unset($api->fail['banChatMember']);$guard->tick(SP_CHAT,SP_TIME+1000);
spCheck(count($api->calls('banChatMember'))===2,'corrected message cancels delayed punishment');
spCheck($guard->handle(msg(260,SP_TEXT,60,SP_CHAT,SP_TIME+1),1260,false,SP_TIME+1000),'out-of-order old event consumed');
spCheck(count($api->calls('banChatMember'))===2,'old delivery cannot undo corrected content');
$api->fail['banChatMember']=['ok'=>false,'error_code'=>500];$guard->handle(msg(261,SP_TEXT,61,SP_CHAT,SP_TIME+3),1262,false,SP_TIME+3);
$quoted=msg(261,SP_TEXT,61,SP_CHAT,SP_TIME+3);$quoted['edit_date']=SP_TIME+4;$quoted['entities']=[['type'=>'blockquote','offset'=>0,'length'=>100]];
$guard->handle($quoted,1263,true,SP_TIME+4);unset($api->fail['banChatMember']);$guard->tick(SP_CHAT,SP_TIME+1000);
spCheck(count($api->calls('banChatMember'))===3,'changing only quotation metadata cancels old pending action');

[$db,$r,$s,$api,$guard]=trained();$api->fail['banChatMember']=['ok'=>false,'error_code'=>500];$guard->handle(msg(270,$variant,70,SP_CHAT,SP_TIME+1),1270,false,SP_TIME+1);
flag($s,'spam_fuzzy',false,SP_TIME+2);unset($api->fail['banChatMember']);$guard->tick(SP_CHAT,SP_TIME+1000);
spCheck(count($api->calls('banChatMember'))===2,'disabling fuzzy cancels pending similar bans');
spCheck(!$guard->handle(msg(271,$variant,71,SP_CHAT,SP_TIME+3),1271,false,SP_TIME+3),'exact-only switch blocks no similar-only candidate');
spCheck($guard->handle(msg(272,SP_TEXT,72,SP_CHAT,SP_TIME+3),1272,false,SP_TIME+3),'exact matches still work with fuzzy disabled');

[$db,$r,$s,$api,$guard]=trained();$rule=$r->rules(SP_CHAT,true)[0];$api->fail['banChatMember']=['ok'=>false,'error_code'=>500];$guard->handle(msg(280,SP_TEXT,80,SP_CHAT,SP_TIME+1),1280,false,SP_TIME+1);
$unspam=msg(290,'/UNSPAM '.$rule['rule_id'],10,SP_CHAT,SP_TIME+2);$guard->handle($unspam,1290,false,SP_TIME+2);
spCheck(!$r->rules(SP_CHAT,true) && !$r->pending(SP_CHAT,SP_TIME+1000),'unspam disables same-chat rule and queued actions');
unset($api->fail['banChatMember']);$guard->tick(SP_CHAT,SP_TIME+1000);
spCheck(count($api->calls('banChatMember'))===2 && !$api->calls('unbanChatMember'),'rule reversal never unbans people or replays pending effects');
$after=$r->rule(SP_CHAT,$rule['rule_id']);spCheck(!$r->setRule(SP_CHAT,$rule['rule_id'],true,10,(int)$after['revision']-1,SP_TIME+3),'stale rule revisions rejected');
spCheck(!$r->setRule(SP_CHAT-1,$rule['rule_id'],true,10,(int)$after['revision'],SP_TIME+3),'rule IDs never cross chat scope');

// Confirmation is emitted only after the durable event is visible on the same DB connection.
[$db,$r,$s,$api,$guard]=fixture();$api->onBan=function()use($db){spCheck((int)$db->query('SELECT COUNT(*) FROM bot_moderation_events')->fetchColumn()===1,'decision recorded before ban transport');spCheck(!$db->inTransaction(),'decision committed before external ban');};
$guard->handle(command(),1000,false,SP_TIME);
// No process-global locale: immediate commands use destination setting.
$s->change(SP_CHAT,'locale','es',800,$s->get(SP_CHAT)['revision'],SP_TIME);
$guard->handle(command(999,20),1999,false,SP_TIME+1);
spCheck(str_contains(end($api->calls)[1]['text'],'administradores'),'Spanish command denial uses current chat locale');
// Missing delete target is idempotent success, old undeletable messages are terminal partial failures.
[$db,$r,$s,$api,$guard]=fixture();$api->fail['deleteMessage']=['ok'=>false,'error_code'=>400,'description'=>'Bad Request: message to delete not found'];$guard->handle(command(),1000,false,SP_TIME);
spCheck((int)$db->query("SELECT COUNT(*) FROM bot_moderation_events WHERE state='done'")->fetchColumn()===1,'already deleted message treated as completed');
[$db,$r,$s,$api,$guard]=fixture();$api->fail['deleteMessage']=['ok'=>false,'error_code'=>400,'description'=>"Bad Request: message can't be deleted"];$guard->handle(command(),1000,false,SP_TIME);
spCheck((int)$db->query("SELECT COUNT(*) FROM bot_moderation_events WHERE state='failed' AND ban_state='done'")->fetchColumn()===1,'undeletable old message records partial terminal result');

// Real settings-role checks and rule controls, with a fake Telegram surface.
class SpamPanelBot extends Bot{
 public array $roles=[],$answers=[],$edits=[],$markupEdits=[];
 public ?AntiSpam $fakeAntiSpam=null;
 public function __construct(PDO $pdo){$this->db=(object)['pdo'=>$pdo];$this->chatId=SP_CHAT;$this->botName='@SpamTest';$this->adminIds=[800];(new ReflectionProperty(Bot::class,'config'))->setValue($this,['superAdminIds'=>[800],'dbPrefix'=>'']);}
 public function checkMemberStatus($chatId,$userId,?array &$user=null){return $this->roles[$chatId.':'.$userId]??'member';}
 public function answerCallbackQuery($id,$text=null,$alert=false){$this->answers[]=[$id,$text,$alert];}
 public function editMessageText($chatId,$id,string $text,array $params=[]){$this->edits[]=[$chatId,$id,$text,$params];}
 public function editMessageReplyMarkup($chatId,$id,?string $replyMarkup=null){$this->markupEdits[]=[$chatId,$id,$replyMarkup];}
 public function antiSpamService(): ?AntiSpam{return $this->fakeAntiSpam??parent::antiSpamService();}
 public function log($text){}
}
function panelCallback(string $data,int $actor=10,int $chat=SP_CHAT):array{return ['id'=>'cb','from'=>['id'=>$actor],'message'=>['message_id'=>999,'chat'=>['id'=>$chat]]];}
[$db,$r,$s,$api,$guard]=trained();$rule=$r->rules(SP_CHAT,true)[0];$panelBot=new SpamPanelBot($db);$module=new SpamModule($panelBot);
$data='sp|'.SP_CHAT.'|list|0';$module->handleCallback($data,panelCallback($data));
spCheck(!$panelBot->edits,'non-admin cannot open rule list');
$panelBot->roles[SP_CHAT.':10']='administrator';$module->handleCallback($data,panelCallback($data));
spCheck(str_contains(end($panelBot->edits)[2],'Правила антиспама'),'current admin can open rule list');
$buttons=json_decode(end($panelBot->edits)[3]['reply_markup'],true)['inline_keyboard'];
foreach($buttons as $row){foreach($row as $button){spCheck(strlen($button['callback_data'])<=64,'rule callback fits Telegram limit');}}
$data='sp|'.SP_CHAT.'|view|'.$rule['rule_id'];$module->handleCallback($data,panelCallback($data));
spCheck(str_contains(end($panelBot->edits)[2],htmlspecialchars(SP_TEXT,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')),'rule details display escaped original sample');
$data='sp|'.SP_CHAT.'|off|'.$rule['rule_id'].'|1';$module->handleCallback($data,panelCallback($data));
spCheck(!$r->rule(SP_CHAT,$rule['rule_id'])['enabled'],'disable button persists desired rule state');
$module->handleCallback($data,panelCallback($data));spCheck($r->rule(SP_CHAT,$rule['rule_id'])['revision']==2,'stale rule button cannot toggle back');
$data='sp|'.SP_CHAT.'|on|'.$rule['rule_id'].'|2';$panelBot->roles[SP_CHAT.':10']='member';$module->handleCallback($data,panelCallback($data));
spCheck(!$r->rule(SP_CHAT,$rule['rule_id'])['enabled'],'role loss prevents rule edit');
$module->handleCallback($data,panelCallback($data,800));spCheck((bool)$r->rule(SP_CHAT,$rule['rule_id'])['enabled'],'configured superadmin can enable rule');
$data='sp|'.(SP_CHAT-1).'|off|'.$rule['rule_id'].'|3';$module->handleCallback($data,panelCallback($data,800));
spCheck((bool)$r->rule(SP_CHAT,$rule['rule_id'])['enabled'],'cross-chat rule button rejected');
$s->change(SP_CHAT,'locale','en',800,$s->get(SP_CHAT)['revision'],SP_TIME);
$data='sp|'.SP_CHAT.'|view|'.$rule['rule_id'];$module->handleCallback($data,panelCallback($data,800));
spCheck(str_contains(end($panelBot->edits)[2],'Completed:'),'rule panel follows English locale');
$unspam=msg(1005,'/unspam '.$rule['rule_id'],10);$guard->handle($unspam,1005,false,SP_TIME+2);$revision=$r->rule(SP_CHAT,$rule['rule_id'])['revision'];$sent=count($api->calls('sendMessage'));
$guard->handle($unspam,1005,false,SP_TIME+3);
spCheck($r->rule(SP_CHAT,$rule['rule_id'])['revision']===$revision && count($api->calls('sendMessage'))===$sent,'unspam redelivery does not repeat audit or confirmation');
// Changed emoji-only/punctuation decoration is normalized, but plain quoted warnings are not punished.
spCheck(SpamMatcher::match($sample,SpamMatcher::sample(msg(3000,'> '.SP_TEXT)))===null,'plain quote prefix protected');

$rich=msg(3001);$rich['rich_message']=['blocks'=>[['type'=>'blockquote','text'=>SP_TEXT]]];
spCheck(SpamMatcher::match($sample,SpamMatcher::sample($rich))===null,'rich-message quotation metadata protected');
[$db,$r,$s,$api,$guard]=fixture();$api->roles[SP_CHAT.':99']=['status'=>'administrator','can_restrict_members'=>true,'can_delete_messages'=>false];
$guard->handle(command(),1000,false,SP_TIME);spCheck(!$r->rules(SP_CHAT,true) && !$api->calls('banChatMember'),'missing delete permission prevents training and punishment');
[$db,$r,$s,$api,$guard]=fixture();flag($s,'antispam',false,SP_TIME);$guard->handle(command(),1000,false,SP_TIME);
spCheck(!$r->rules(SP_CHAT,true) && !$api->calls('banChatMember'),'disabled antispam rejects explicit training');
[$db,$r,$s,$api,$guard]=trained();
spCheck(!$guard->handle(msg(4100,SP_TEXT,91,SP_CHAT,SP_TIME-200000),4100,false,SP_TIME),'expired Telegram updates are not replayed');
spCheck((new SpamRepository($db,'','@DifferentBot'))->countRules(SP_CHAT)===0,'bot identity isolates learned rules');
// Compare two independent processes handling exactly the same incoming message.
$file=tempnam(sys_get_temp_dir(),'engine_spam_db_');$log=tempnam(sys_get_temp_dir(),'engine_spam_effects_');
try{
 $pdo=spDatabase($file);$f=fixture($pdo);$f[4]->handle(command(),1000,false,SP_TIME);
 $processes=[];
 for($i=0;$i<2;$i++){
  $pipes=[];$process=proc_open([PHP_BINARY,__FILE__,'--worker',$file,$log],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
  fclose($pipes[0]);$processes[]=[$process,$pipes];
 }
 foreach($processes as [$process,$pipes]){$output=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);spCheck(proc_close($process)===0,'independent worker exits cleanly: '.$errors);}
 $effects=file($log,FILE_IGNORE_NEW_LINES);
 spCheck($effects===['ban','delete'],'concurrent duplicate causes one ban and one delete');
 $count=(int)$pdo->query("SELECT COUNT(*) FROM bot_moderation_events WHERE kind='exact' AND state='done'")->fetchColumn();
 spCheck($count===1,'concurrent duplicate creates one durable completed event');
}finally{unset($pdo,$f);@unlink($file);@unlink($log);}
[$db,$r,$s,$api,$guard]=trained();
$guard->handle(msg(4200,'/spam '.SP_TEXT,92,SP_CHAT,SP_TIME+1),4200,false,SP_TIME+1);
spCheck(count($api->calls('banChatMember'))===2,'unauthorized command prefix cannot bypass spam matching');
$editedSpam=msg(4201,'/spam '.SP_TEXT,93,SP_CHAT,SP_TIME+2);$editedSpam['edit_date']=SP_TIME+2;
$guard->handle($editedSpam,4201,true,SP_TIME+2);
spCheck(count($api->calls('banChatMember'))===3,'edited moderation-command text is still scanned for spam without executing training');
[$db,$r,$s,$api,$guard]=trained();$api->fail['banChatMember']=['ok'=>false,'error_code'=>500];
$guard->handle(msg(4202,SP_TEXT,94,SP_CHAT,SP_TIME+1),4202,false,SP_TIME+1);
$corrected=msg(4202,'/spam',94,SP_CHAT,SP_TIME+2);$corrected['edit_date']=SP_TIME+2;
$guard->handle($corrected,4203,true,SP_TIME+2);unset($api->fail['banChatMember']);$guard->tick(SP_CHAT,SP_TIME+1000);
spCheck(count($api->calls('banChatMember'))===2,'correction to a command cancels pending automatic punishment');
$botSource=file_get_contents(dirname(__DIR__).'/Bot.php');
$unchangedEdit=strpos($botSource,'isUnchangedEdit($original, $latestEdit)');
$moderateEdit=strpos($botSource,"'antispam_edit_error='");
$storeEdit=strpos($botSource,'$editDate = isset(');
spCheck($unchangedEdit!==false && $moderateEdit>$unchangedEdit && $moderateEdit<$storeEdit,'unchanged reaction edits are excluded before moderation; real edits moderate before history insertion');
$reverted=new \kirde\KobametalBot\IncomingMessage('SpamTest',json_encode(['edited_message'=>msg(4300,SP_TEXT)]));
spCheck(!$reverted->isUnchangedEdit(SP_TEXT,'Исправленный безопасный текст'),'returning to the original spam after a safe edit is a real content change');
spCheck($reverted->isUnchangedEdit('Предыдущий текст',SP_TEXT),'reaction on the newest stored version is ignored');
spCheck($reverted->isUnchangedEdit(SP_TEXT,null),'reaction on an unedited original is ignored');
function spHistory(PDO $db,int $user,int $count,string $bot='@SpamTest',int $chat=SP_CHAT-1,string $type='text'):void{
 $insert=$db->prepare('INSERT INTO bot_messages (bot_name,message_id,user_id,chat_id,type,message) VALUES (?,?,?,?,?,?)');
 for($i=1;$i<=$count;$i++){$insert->execute([$bot,$i,$user,$chat,$type,'history']);}
}
// With enough messages to bypass the volume condition, test the exact age boundary.
foreach([86399=>true,86400=>false,86401=>false] as $age=>$ban){
 [$db,$r,$s,$api,$guard]=fixture();
 spHistory($db,20,19);
 $db->exec('UPDATE bot_spam_first_seen SET seen_at='.(SP_TIME-$age).' WHERE user_id=20');
 $guard->handle(command(),1000,false,SP_TIME);
 spCheck((count($api->calls('banChatMember'))===1)===$ban,'manual /spam strict 24-hour age boundary '.$age);
 spCheck(count($api->calls('deleteMessage'))===1 && $r->countRules(SP_CHAT)===1,'old member still deleted and learned '.$age);
 if(!$ban){spCheck(str_contains($api->calls('sendMessage')[0][1]['text'],'без нового бана'),'manual outcome does not falsely claim a ban');}
}
[$db,$r,$s,$api,$guard]=trained();$r->observe(31,SP_TIME-86400);
spHistory($db,31,19);
$guard->handle(msg(7000,SP_TEXT,31,SP_CHAT,SP_TIME+1),7000,false,SP_TIME+1);
spCheck(count($api->calls('banChatMember'))===1 && count($api->calls('deleteMessage'))===2,'automatic old-member spam deletes without ban');
[$db,$r,$s,$api,$guard]=fixture();
spHistory($db,20,19);
$db->prepare('INSERT INTO bot_users (bot_name,user_id,reg_date) VALUES (?,?,?)')->execute(['@SpamTest',20,gmdate('Y-m-d H:i:s',SP_TIME-90000)]);
$guard->handle(command(),1000,false,SP_TIME);
spCheck(!$api->calls('banChatMember') && count($api->calls('deleteMessage'))===1,'legacy registration in any chat protects known member despite newly observed row');
[$db,$r,$s,$api,$guard]=fixture();$target=msg(50,SP_TEXT,70);$guard->handle(command(100,10,$target),1000,false,SP_TIME);
spCheck(count($api->calls('banChatMember'))===1 && count($api->calls('deleteMessage'))===1,'unknown acquaintance with few messages qualifies through volume');
[$db,$r,$s,$api,$guard]=fixture();spHistory($db,70,19);
$guard->handle(command(100,10,$target),1000,false,SP_TIME);
spCheck(!$api->calls('banChatMember') && !$r->semanticEligible(70,SP_TIME,SP_CHAT,50),'unknown acquaintance with enough messages qualifies for neither AI nor a ban');
[$db,$r,$s,$api,$guard]=trained();$r->observe(32,SP_TIME-86390);$api->fail['banChatMember']=['ok'=>false,'error_code'=>500];
spHistory($db,32,19);
$guard->handle(msg(7001,SP_TEXT,32,SP_CHAT,SP_TIME+1),7001,false,SP_TIME+1);
unset($api->fail['banChatMember']);$guard->tick(SP_CHAT,SP_TIME+100);
spCheck(count($api->calls('banChatMember'))===2 && count($api->calls('deleteMessage'))===2,'retry crossing 24 hours skips deferred ban but completes deletion');
[$db,$r,$s,$api,$guard]=trained();$r->observe(33,SP_TIME+100);
spHistory($db,33,19);
$guard->handle(msg(7002,SP_TEXT,33,SP_CHAT,SP_TIME+1),7002,false,SP_TIME+1);
spCheck(count($api->calls('banChatMember'))===1 && count($api->calls('deleteMessage'))===2,'future acquaintance timestamp fails closed for bans');
[$db,$r,$s,$api,$guard]=trained();$r->observe(34,SP_TIME-90000);
$guard->handle(msg(7003,SP_TEXT,34,SP_CHAT,SP_TIME+1),7003,false,SP_TIME+1);
$again=new SpamRepository($db,'','@SpamTest');
spCheck($again->knownSince(34)===SP_TIME-90000,'global first observation persists across repository reconnection');
spCheck((new SpamRepository($db,'','@OtherBot'))->knownSince(34)===null,'acquaintance is isolated by bot identity');

// A transient read failure must not discard an otherwise valid moderation
// command. Unknown roles, throttling and malformed identities still fail closed.
foreach([['ok'=>false,'error_code'=>500],['ok'=>false,'error_code'=>0],new RuntimeException('private transport detail')] as $first){
 [$db,$r,$s,$api,$guard]=fixture();$events=[];
 $guard=new AntiSpam($r,$s,$api,99,[800],'@SpamTest',function($e)use(&$events){$events[]=$e;});
 $api->responses['getChatMember:20']=[$first];$guard->handle(command(),1000,false,SP_TIME);
 spCheck(count($api->calls('banChatMember'))===1 && count($api->calls('deleteMessage'))===1 && $r->countRules(SP_CHAT)===1,'transient target lookup recovers without losing command');
 spCheck(count($events)===1 && preg_match('/^antispam_member_lookup=recovered attempts=2 code=(0|500)$/D',$events[0])===1,'recovery diagnostic contains only controlled metadata');
 $guard->handle(command(),1000,false,SP_TIME+1);
 spCheck(count($api->calls('banChatMember'))===1 && count($api->calls('deleteMessage'))===1,'redelivery after recovery cannot repeat effects');
}
[$db,$r,$s,$api,$guard]=fixture();$api->responses['getChatMember:20']=[['ok'=>false,'error_code'=>500],['ok'=>true,'result'=>['status'=>'administrator']]];
$guard->handle(command(),1000,false,SP_TIME);
spCheck(!$api->calls('banChatMember') && !$api->calls('deleteMessage') && !$r->countRules(SP_CHAT),'retry discovering target administrator never learns or punishes');
[$db,$r,$s,$api,$guard]=fixture();$api->responses['getChatMember:99']=[['ok'=>false,'error_code'=>0]];
$guard->handle(command(),1000,false,SP_TIME);
spCheck(count($api->calls('deleteMessage'))===1,'bot capability lookup also recovers a single timeout');
foreach([['ok'=>false,'error_code'=>500],['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>60]],['ok'=>false,'error_code'=>403],
 ['ok'=>true,'result'=>['status'=>'member','user'=>['id'=>999]]],['ok'=>true,'result'=>['status'=>'unknown']]] as $failure){
 [$db,$r,$s,$api,$guard]=fixture();$api->responses['getChatMember:20']=[$failure,$failure];
 $guard->handle(command(),1000,false,SP_TIME);
 spCheck(!$api->calls('banChatMember') && !$api->calls('deleteMessage') && !$r->countRules(SP_CHAT),'failed or malformed target lookup never authorizes moderation');
 $lookups=array_filter($api->calls('getChatMember'),fn($c)=>$c[1]['user_id']===20);
 spCheck(count($lookups)===((int)($failure['error_code']??0)===500?2:1),'retry budget bounded and throttling/permanent failures not retried');
 spCheck(count($api->calls('sendMessage'))===1,'failed command produces exactly one refusal');
}
[$db,$r,$s,$api,$guard]=fixture();$api->responses['getChatMember:20']=[['ok'=>false,'error_code'=>500]];
$guard=new AntiSpam($r,$s,$api,99,[800],'@SpamTest',function(){throw new RuntimeException('diagnostic offline');});
$guard->handle(command(),1000,false,SP_TIME);
spCheck(count($api->calls('deleteMessage'))===1,'diagnostic failure cannot alter successful moderation decision');

[$db,$r,$s,$api,$guard]=fixture();$cleanups=[];
$api->responses['sendMessage:0']=[['ok'=>true,'result'=>['message_id'=>9001]]];
$guard=new AntiSpam($r,$s,$api,99,[800],'@SpamTest',null,function($chat,$id,$at)use(&$cleanups,$api){$cleanups[]=[$chat,$id,$at,count($api->calls('sendMessage'))];});
$guard->handle(command(),1000,false,SP_TIME);
spCheck($cleanups===[[SP_CHAT,9001,SP_TIME+30,1],[SP_CHAT,100,SP_TIME,1]],'successful ban schedules confirmation after30 seconds and command immediately, after replying');
$guard->handle(command(),1000,false,SP_TIME+1);
spCheck(count($cleanups)===2,'duplicate moderation update cannot schedule extra cleanup');
[$db,$r,$s,$api,$guard]=fixture();$cleanups=[];
spHistory($db,20,19);
$db->prepare('INSERT INTO bot_users (bot_name,user_id,reg_date) VALUES (?,?,?)')->execute(['@SpamTest',20,gmdate('Y-m-d H:i:s',SP_TIME-90000)]);
$api->responses['sendMessage:0']=[['ok'=>true,'result'=>['message_id'=>9002]]];
$guard=new AntiSpam($r,$s,$api,99,[800],'@SpamTest',null,function($chat,$id,$at)use(&$cleanups){$cleanups[]=[$chat,$id,$at];});
$guard->handle(command(),1000,false,SP_TIME);
spCheck(!$api->calls('banChatMember') && count($cleanups)===2,'successful delete-only moderation also cleans up');
foreach(['unknown','partial','protected'] as $case){
 [$db,$r,$s,$api,$guard]=fixture();$cleanups=[];
 if($case==='unknown')$api->unknown=[20];
 if($case==='partial')$api->fail['banChatMember']=['ok'=>false,'error_code'=>403];
 if($case==='protected')$api->roles[SP_CHAT.':20']=['status'=>'administrator'];
 $guard=new AntiSpam($r,$s,$api,99,[800],'@SpamTest',null,function(...$args)use(&$cleanups){$cleanups[]=$args;});
 $guard->handle(command(),1000,false,SP_TIME);
 spCheck(!$cleanups,'failed or incomplete moderation leaves its command/notice visible: '.$case);
}
// /spam also removes exact prior copies from this author, not other text/users/chats.
[$db,$r,$s,$api,$guard]=fixture();
$insert=$db->prepare('INSERT INTO bot_messages(bot_name,message_id,user_id,chat_id,type,message,date) VALUES (?,?,?,?,?,?,?)');
foreach([
 ['@SpamTest',40,20,SP_CHAT,SP_TEXT,SP_TIME-10],
 ['@SpamTest',41,21,SP_CHAT,SP_TEXT,SP_TIME-10],
 ['@SpamTest',42,20,SP_CHAT-1,SP_TEXT,SP_TIME-10],
 ['@Other',43,20,SP_CHAT,SP_TEXT,SP_TIME-10],
 ['@SpamTest',44,20,SP_CHAT,'Harmless unrelated text',SP_TIME-10],
 ['@SpamTest',45,20,SP_CHAT,SP_TEXT,SP_TIME-172801],
 ['@SpamTest',46,20,SP_CHAT,SP_TEXT,SP_TIME-10],
 ['@SpamTest',101,20,SP_CHAT,SP_TEXT,SP_TIME],
] as [$bot,$id,$user,$chat,$text,$at]){$insert->execute([$bot,$id,$user,$chat,'text',$text,gmdate('Y-m-d H:i:s',$at)]);}
$db->prepare('INSERT INTO bot_message_edits VALUES (?,?,?,?)')->execute(['@SpamTest',46,SP_CHAT,'Harmless corrected text']);
$guard->handle(command(),1000,false,SP_TIME);
$deleted=array_map(fn($c)=>$c[1]['message_id'],$api->calls('deleteMessage'));
spCheck($deleted===[50,40],'manual spam deletes reference and same-user exact duplicate only');
spCheck(count($api->calls('banChatMember'))===1,'duplicate sweep never repeats a ban');
$guard->handle(command(),1000,false,SP_TIME);spCheck(count($api->calls('deleteMessage'))===2,'duplicate moderation is idempotent');
[$db,$r,$s,$api,$guard]=fixture();
$insert=$db->prepare('INSERT INTO bot_messages(bot_name,message_id,user_id,chat_id,type,message,date) VALUES (?,?,?,?,?,?,?)');
$insert->execute(['@SpamTest',40,20,SP_CHAT,'text',SP_TEXT,gmdate('Y-m-d H:i:s',SP_TIME-5)]);
$api->onDelete=function($args)use($api){if($args['message_id']===50){$api->fail['deleteMessage']=['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>60]];}};
$guard->handle(command(),1000,false,SP_TIME);
spCheck(count($r->pending(SP_CHAT,SP_TIME+120))===1,'failed duplicate delete is persisted for worker recovery');
unset($api->fail['deleteMessage']);$guard->tick(SP_CHAT,SP_TIME+120);
spCheck($r->pending(SP_CHAT,SP_TIME+120)===[]&&count($api->calls('banChatMember'))===1,'worker retries duplicate deletion without reban');

// Short real-world reports train exact-only rules, not semantic or substring bans.
foreach([
 'Нужны водители межгород на своем авто, подробности в лс',
 'Ищем курьеров на подработку зп от 10-15 тыс в день',
 'Курьеры по городу, любой район на выбор от 10-15к в день',
 "Нужен человек для перевозки мебели за город\n6 800 ₽ на руки, ставьте «+» в лс",
 "Нужны курьеры для доставки пиццы по районам\nДо 500 ₽ за один заказ, пишите в лс",
 'Спам',
 '@scamcontact',
] as $shortText){
 [$db,$r,$s,$api,$guard]=fixture();
 $short=SpamMatcher::sample(msg(1,$shortText));
 spCheck($short['usable'],'short explicit sample is usable');
 $guard->handle(command(100,10,msg(50,$shortText)),1000,false,SP_TIME);
 spCheck(count($r->rules(SP_CHAT,true))===1,'manual short spam creates active rule');
 spCheck(!$guard->handle(msg(201,'Обсуждаем: '.$shortText,30,SP_CHAT,SP_TIME+1),1001,false,SP_TIME+1),'short rule never matches a substring in another message');
 $repeat=mb_strtoupper($shortText).'!!!';
 spCheck($guard->handle(msg(202,$repeat,31,SP_CHAT,SP_TIME+2),1002,false,SP_TIME+2),'normalized short copy is moderated');
 spCheck(count($api->calls('deleteMessage'))===2 && count($api->calls('banChatMember'))===2,'short repeat uses ordinary moderation pipeline');
 $quoted=msg(203,$shortText,32,SP_CHAT,SP_TIME+3);$quoted['entities']=[['type'=>'blockquote','offset'=>0,'length'=>1]];
 spCheck(!$guard->handle($quoted,1003,false,SP_TIME+3),'short quoted copies remain protected');
 spCheck(!$guard->handle(msg(204,$shortText,33,SP_CHAT-1,SP_TIME+3),1004,false,SP_TIME+3),'short rule stays in its own chat');
}
[$db,$r,$s,$api,$guard]=fixture();
$guard->handle(command(100,10,msg(50,$similarPairs[0][0])),1000,false,SP_TIME);
$guard->handle(msg(700,$similarPairs[0][1],90,SP_CHAT,SP_TIME+1),1700,false,SP_TIME+1);
spCheck(count($api->calls('banChatMember'))===2 && count($api->calls('deleteMessage'))===2,'short similar message uses ban/delete pipeline');
$events=$db->query("SELECT kind FROM bot_moderation_events WHERE message_id=700")->fetchAll(PDO::FETCH_COLUMN);
spCheck($events===['similar'],'short template records similarity evidence');

// An old inactive short sample is refreshed on explicit re-training, not globally enabled.
[$db,$r,$s,$api,$guard]=fixture();
$short=SpamMatcher::sample(msg(1,'Нужны водители межгород на своем авто, подробности в лс'));
$legacy=$short;$legacy['usable']=false;
$old=$r->learn(SP_CHAT,$legacy,10,50,SP_TIME);
spCheck(!$old['enabled'],'legacy fixture starts inactive');
$guard->handle(command(100,10,msg(50,$short['text'])),1000,false,SP_TIME+1);
$refreshed=$r->rule(SP_CHAT,$old['rule_id']);
spCheck($refreshed['enabled'] && json_decode($refreshed['sample_json'],true)['usable'],'retraining refreshes stored usability before enabling');
spCheck($r->countRules(SP_CHAT)===1 && (int)$refreshed['active_since']===SP_TIME+1,'refresh keeps rule identity and starts at new activation time');
spCheck(!$guard->handle(msg(201,$short['text'],30,SP_CHAT,SP_TIME),1001,false,SP_TIME+2),'refresh never replays pre-activation messages');
spCheck($guard->handle(msg(202,$short['text'],31,SP_CHAT,SP_TIME+2),1002,false,SP_TIME+2),'refreshed legacy rule matches future short spam');
$rule=$r->rule(SP_CHAT,$old['rule_id']);$r->setRule(SP_CHAT,$rule['rule_id'],false,10,(int)$rule['revision'],SP_TIME+3);
spCheck(!$guard->handle(msg(203,$short['text'],32,SP_CHAT,SP_TIME+4),1003,false,SP_TIME+4),'disabled short rule stops matching');

// The new length policy does not bypass quotation protection or the active-rule cap.
$shortQuote=msg(1,'Короткий спам');$shortQuote['entities']=[['type'=>'blockquote','offset'=>0,'length'=>13]];
spCheck(!SpamMatcher::sample($shortQuote)['usable'],'quoted short training sample stays inactive');
[$db,$r,$s,$api,$guard]=fixture();
for($i=0;$i<250;$i++){$r->learn(SP_CHAT,SpamMatcher::sample(msg(1,'Образец '.$i)),10,$i+1,SP_TIME);}
$capped=$r->learn(SP_CHAT,SpamMatcher::sample(msg(1,'Короткий спам')),10,300,SP_TIME+1);
spCheck(!$capped['enabled'] && count($r->rules(SP_CHAT,true))===250,'short samples respect 250 active-rule cap');
spCheck(!$r->setRule(SP_CHAT,$capped['rule_id'],true,10,(int)$capped['revision'],SP_TIME+2),'manual enabling also respects cap');

// Semantic fallback: lifecycle, eligibility, API validation and unchanged ban policy.
function semFixture(callable $classifier):array{
 $f=trained();$f[4]=new AntiSpam($f[1],$f[2],$f[3],99,[800],'@SpamTest',null,null,$classifier);return $f;
}
function semYes(string $text,array $rules):array{return ['available'=>true,'rule_id'=>$rules[0]['id'],'score'=>0.99,'reason'=>'same unsolicited recruitment','model'=>'fixture'];}
const SEM_TEXT='Кто свободен вечером? Есть лёгкое оплачиваемое дело, напишите лично.';
spCheck(SpamMatcher::match(SpamMatcher::sample(msg(1)),SpamMatcher::sample(msg(2,SEM_TEXT)))===null,'semantic acceptance is not a lexical near-copy');
// Decimal-only hexadecimal IDs become integer PHP array keys after JSON decoding.
foreach([true,false] as $matches){
 [$numericDb,$numericRepo,$numericSettings,$numericApi,$numericGuard]=semFixture($matches?'semYes':fn()=>['available'=>true,'rule_id'=>null,'score'=>1]);
 $numericDb->exec("UPDATE bot_spam_rules SET rule_id='1234567890123456'");
 $numericGuard->handle(msg(879,SEM_TEXT,90,SP_CHAT,SP_TIME+1),1879,false,SP_TIME+1);
 $numericEvent=$numericDb->query('SELECT * FROM bot_moderation_events WHERE message_id=879')->fetch(PDO::FETCH_ASSOC);
 spCheck($numericEvent['state']==='done' && ($matches ? ($numericEvent['kind']==='similar' && $numericEvent['rule_id']==='1234567890123456') : $numericEvent['result_code']==='semantic_clear'),'decimal-only rule IDs preserve semantic match/clear lifecycle');
}

[$db,$r,$s,$api,$guard]=semFixture('semYes');
spCheck($guard->handle(msg(880,SEM_TEXT,90,SP_CHAT,SP_TIME+1),1880,false,SP_TIME+1),'semantic match consumes message');
spCheck(count($api->calls('banChatMember'))===2 && count($api->calls('deleteMessage'))===2,'semantic match uses durable ban/delete path');
$e=$db->query('SELECT * FROM bot_moderation_events WHERE message_id=880')->fetch(PDO::FETCH_ASSOC);
spCheck($e['kind']==='similar' && json_decode($e['details_json'],true)['method']==='semantic','semantic evidence identifies concrete rule');
$guard->handle(msg(880,SEM_TEXT,90,SP_CHAT,SP_TIME+1),1880,false,SP_TIME+1);
spCheck(count($api->calls('deleteMessage'))===2,'duplicate semantic update is idempotent');

$calls=0;[$db,$r,$s,$api,$guard]=semFixture(function()use(&$calls){$calls++;return ['available'=>true,'rule_id'=>null,'score'=>1];});
spCheck(!$guard->handle(msg(881,SEM_TEXT,90,SP_CHAT,SP_TIME+1),1881,false,SP_TIME+1),'semantic clear permits ordinary processing');
spCheck($calls===1 && count($api->calls('banChatMember'))===1,'semantic clear has no moderation effects');
$guard->tick(SP_CHAT,SP_TIME+120);spCheck($calls===1,'negative decision is durable and never rescanned by worker');
flag($s,'spam_fuzzy',false,SP_TIME+2);$guard->handle(msg(882,SEM_TEXT,90,SP_CHAT,SP_TIME+3),1882,false,SP_TIME+3);
spCheck($calls===1,'exact-only switch prevents model calls');

[$db,$r,$s,$api,$guard]=semFixture(fn()=>['available'=>false,'error_code'=>503]);
spCheck(!$guard->handle(msg(883,SEM_TEXT,90,SP_CHAT,SP_TIME+1),1883,false,SP_TIME+1),'provider failure never bans');
spCheck(count($r->pending(SP_CHAT,SP_TIME+61))===1,'provider failure creates bounded durable retry');
$recovered=new AntiSpam($r,$s,$api,99,[800],'@SpamTest',null,null,'semYes');$recovered->tick(SP_CHAT,SP_TIME+61);
spCheck(count($api->calls('banChatMember'))===2,'worker recovers semantic failure');

[$db,$r,$s,$api,$guard]=semFixture('semYes');
$db->exec("INSERT INTO bot_users VALUES ('@SpamTest',90,'".gmdate('Y-m-d H:i:s',SP_TIME-90000)."')");
spCheck($r->semanticEligible(90,SP_TIME,SP_CHAT,900),'old author with fewer than twenty messages remains AI-eligible');
$guard->handle(msg(884,SEM_TEXT,90,SP_CHAT,SP_TIME+1),1884,false,SP_TIME+1);
spCheck(count($api->calls('banChatMember'))===2 && count($api->calls('deleteMessage'))===2,'old but low-volume author qualifies for a semantic ban');
for($i=1;$i<=19;$i++){$q=$db->prepare('INSERT INTO bot_messages (bot_name,message_id,user_id,chat_id,type,message) VALUES (?,?,?,?,?,?)');$q->execute(['@SpamTest',$i,90,SP_CHAT,'text','ordinary']);}
spCheck(!$r->semanticEligible(90,SP_TIME,SP_CHAT,900),'twentieth incoming message plus age24h stops AI');
spCheck($r->semanticEligible(90,SP_TIME,SP_CHAT,19),'already archived nineteenth message is not counted twice');
$q=$db->prepare('INSERT INTO bot_messages (bot_name,message_id,user_id,chat_id,type,message) VALUES (?,?,?,?,?,?)');$q->execute(['@SpamTest',20,90,SP_CHAT,'text','ordinary']);
spCheck(!$r->semanticEligible(90,SP_TIME,SP_CHAT,20),'twenty archived messages are sufficient');
for($i=1;$i<=20;$i++){$q=$db->prepare('INSERT INTO bot_messages (bot_name,message_id,user_id,chat_id,type,message) VALUES (?,?,?,?,?,?)');$q->execute(['@SpamTest',$i+100,20,SP_CHAT,'text','ordinary']);}
spCheck($r->semanticEligible(20,SP_TIME,SP_CHAT,900),'new acquaintance remains eligible regardless of message count');
$before=count($api->calls('deleteMessage'));$guard->handle(msg(885,SEM_TEXT,90,SP_CHAT,SP_TIME+2),1885,false,SP_TIME+2);
spCheck(count($api->calls('deleteMessage'))===$before,'established high-volume author is not AI-moderated');
$guard->handle(msg(886,SP_TEXT,90,SP_CHAT,SP_TIME+3),1886,false,SP_TIME+3);
spCheck(count($api->calls('deleteMessage'))===$before+1,'ordinary lexical check still applies to established author');

// Classification runs outside the chat lock and cannot act on stale evidence.
[$db,$r,$s,$api,$guard]=semFixture(function($text,$rules)use(&$r){$r->see(SP_CHAT,887,SP_TIME+2,1888,'corrected-hash',SP_TIME+2);return semYes($text,$rules);});
$guard->handle(msg(887,SEM_TEXT,90,SP_CHAT,SP_TIME+1),1887,false,SP_TIME+1);
spCheck(count($api->calls('banChatMember'))===1,'edit during model request cancels stale punishment');
[$db,$r,$s,$api,$guard]=semFixture(function($text,$rules)use(&$s){flag($s,'spam_fuzzy',false,SP_TIME+2);return semYes($text,$rules);});
$guard->handle(msg(888,SEM_TEXT,90,SP_CHAT,SP_TIME+1),1888,false,SP_TIME+1);
spCheck(count($api->calls('banChatMember'))===1,'disable during model request prevents effects');
[$db,$r,$s,$api,$guard]=semFixture(function($text,$rules)use(&$r){$rule=$r->rule(SP_CHAT,$rules[0]['id']);$r->setRule(SP_CHAT,$rule['rule_id'],false,800,(int)$rule['revision'],SP_TIME+2);return semYes($text,$rules);});
$guard->handle(msg(889,SEM_TEXT,90,SP_CHAT,SP_TIME+1),1889,false,SP_TIME+1);
spCheck(count($api->calls('banChatMember'))===1,'rule disable during model request invalidates decision');
[$db,$r,$s,$api,$guard]=semFixture('semYes');$api->roles[SP_CHAT.':90']=['status'=>'administrator'];
$guard->handle(msg(890,SEM_TEXT,90,SP_CHAT,SP_TIME+1),1890,false,SP_TIME+1);
spCheck(count($api->calls('banChatMember'))===1,'semantic decisions cannot punish admins');

$calls=0;[$db,$r,$s,$api,$guard]=semFixture(function($text,$rules)use(&$calls,&$guard){$calls++;$guard->tick(SP_CHAT,SP_TIME+2);return semYes($text,$rules);});
$guard->handle(msg(891,SEM_TEXT,90,SP_CHAT,SP_TIME+1),1891,false,SP_TIME+1);
spCheck($calls===1 && count($api->calls('deleteMessage'))===2,'durable inference lease suppresses overlapping worker calls');

// Later training rules must not be presented to the model for old arrivals.
$captured=[];[$db,$r,$s,$api,$guard]=semFixture(function($text,$rules)use(&$captured){$captured=$rules;return ['available'=>true,'rule_id'=>null,'score'=>1];});
$r->learn(SP_CHAT,SpamMatcher::sample(msg(2,'Fresh sample only learned later')),800,55,SP_TIME+5);
$guard->handle(msg(892,SEM_TEXT,90,SP_CHAT,SP_TIME+1),1892,false,SP_TIME+6);
spCheck(count($captured)===1,'later rules excluded from arrival-time evidence');

use kirde\KobametalBot\Helpers\SemanticSpamMatcher;
function semResponse(array $decision,string $status='completed'):array{return ['status'=>$status,'output'=>[['content'=>[['type'=>'output_text','text'=>json_encode($decision)]]]]];}
$decision=['rule_id'=>'one','same_abuse'=>true,'unsolicited_solicitation'=>true,'confidence'=>0.99,'reason'=>'clear solicitation'];
$adapter=new SemanticSpamMatcher('',function($request)use($decision){spCheck($request['model']==='gpt-6-luna' && $request['store']===false,'cheap Luna model and no response storage');return semResponse($decision);});
spCheck($adapter(SEM_TEXT,[['id'=>'one','text'=>SP_TEXT]])['rule_id']==='one','structured output selects supplied rule');
foreach([
 array_replace($decision,['confidence'=>0.89]),array_replace($decision,['same_abuse'=>false]),array_replace($decision,['unsolicited_solicitation'=>false]),
] as $negative){$adapter=new SemanticSpamMatcher('',fn()=>semResponse($negative));spCheck($adapter(SEM_TEXT,[['id'=>'one','text'=>SP_TEXT]])['rule_id']===null,'ambiguous or non-solicitation output cannot ban');}
$adapter=new SemanticSpamMatcher('',fn()=>semResponse(array_replace($decision,['rule_id'=>'invented'])));
spCheck(!$adapter(SEM_TEXT,[['id'=>'one','text'=>SP_TEXT]])['available'],'unknown rule is rejected');
$adapter=new SemanticSpamMatcher('',fn()=>semResponse($decision,'incomplete'));
spCheck(!$adapter(SEM_TEXT,[['id'=>'one','text'=>SP_TEXT]])['available'],'incomplete API result remains retryable');
$adapter=new SemanticSpamMatcher('',fn()=>['status'=>'completed','output'=>[['content'=>[['type'=>'refusal']]]]]);
spCheck(!$adapter(SEM_TEXT,[['id'=>'one','text'=>SP_TEXT]])['available'],'refusal never becomes a clean or a ban');

function semDebugEnable(PDO $pdo,int $recipient=800):void{
 $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$pdo->exec('CREATE '.($mysql?'TEMPORARY ':'').'TABLE bot_runtime_settings (bot_name VARCHAR(64),chat_id BIGINT,config_json TEXT)');
 $q=$pdo->prepare('INSERT INTO bot_runtime_settings VALUES (?,0,?)');$q->execute(['@SpamTest',json_encode(['spam_debug_recipient'=>$recipient])]);
}
[$db,$r,$s,$api,$guard]=semFixture('semYes');semDebugEnable($db);
$m=msg(893,SEM_TEXT,90,SP_CHAT,SP_TIME+1);$m['from']['username']='fixture_spammer';$guard->handle($m,1893,false,SP_TIME+1);
$private=array_values(array_filter($api->calls('sendMessage'),fn($c)=>$c[1]['chat_id']===800));
spCheck(count($private)===1 && str_contains($private[0][1]['text'],SEM_TEXT) && str_contains($private[0][1]['text'],'fixture_spammer') && str_contains($private[0][1]['text'],'90'),'private debug notice includes deleted text and author');
spCheck(str_contains($private[0][1]['text'],'меньше 24 часов'),'private notice explains the acquaintance condition');
$guard->tick(SP_CHAT,SP_TIME+120);spCheck(count($api->calls('banChatMember'))===2 && count($api->calls('sendMessage'))===2,'debug notice does not duplicate moderation or confirmed delivery');

[$db,$r,$s,$api,$guard]=trained();semDebugEnable($db,10);
$r->observe(91,SP_TIME-86400);
spHistory($db,91,18);
spHistory($db,91,20,'@OtherBot');
spHistory($db,91,1,'@SpamTest',SP_CHAT-1,'service');
$guard->handle(msg(897,SP_TEXT,91,SP_CHAT,SP_TIME+1),1897,false,SP_TIME+1);
$banNotice=$api->calls('sendMessage')[1][1];
spCheck($banNotice['chat_id']===10 && str_contains($banNotice['text'],'меньше 20 сообщений'),'nineteenth message qualifies by volume with unrelated history excluded');
$undo=json_decode($banNotice['reply_markup'],true)['inline_keyboard'][0][0]['callback_data'];
spCheck(strlen($undo)<=64,'undo callback fits Telegram limit');
$panelBot=new SpamPanelBot($db);$panelBot->chatId=10;$panelBot->fakeAntiSpam=$guard;
$module=new SpamModule($panelBot);
$query=panelCallback($undo,10,10);$query['message']['chat']['type']='private';
$otherActor=$query;$otherActor['from']['id']=800;
$module->handleCallback($undo,$otherActor);
$api->roles[SP_CHAT.':10']=['status'=>'member'];
$module->handleCallback($undo,$query);
$api->roles[SP_CHAT.':10']=['status'=>'administrator'];
$otherRepo=new SpamRepository($db,'','@OtherBot');
$panelBot->fakeAntiSpam=new AntiSpam($otherRepo,$s,$api,99,[800],'@OtherBot');
$module->handleCallback($undo,$query);
spCheck(!$api->calls('unbanChatMember') && !$panelBot->markupEdits,'undo rejects other actors, lost admin rights and cross-bot tokens');
$panelBot->fakeAntiSpam=$guard;
$api->fail['unbanChatMember']=['ok'=>false,'error_code'=>500];
$module->handleCallback($undo,$query);
spCheck(count($api->calls('unbanChatMember'))===1 && !$panelBot->markupEdits && end($panelBot->answers)[2],'failed undo remains retryable');
unset($api->fail['unbanChatMember']);
$query['data']=$undo;
$panelBot->incomingMessage=new \kirde\KobametalBot\IncomingMessage('SpamTest',json_encode(['callback_query'=>$query]));
$panelBot->processCallbackQuery();
$module->handleCallback($undo,$query);
$attempts=$api->calls('unbanChatMember');
spCheck(count($attempts)===2 && $attempts[1][1]===['chat_id'=>SP_CHAT,'user_id'=>91,'only_if_banned'=>true],'undo targets the original group and user and persists success across repeated callbacks');
spCheck($panelBot->markupEdits[0]===[10,999,null] && end($panelBot->answers)[1]==='Бан снят.','successful undo removes the button and confirms the result');
spCheck(count($r->rules(SP_CHAT,true))===1 && count($api->calls('deleteMessage'))===2,'undo leaves learned rule and completed deletions intact');

$r->observe(92,SP_TIME-86400);spHistory($db,92,19);
$guard->handle(msg(898,SP_TEXT,92,SP_CHAT,SP_TIME+2),1898,false,SP_TIME+2);
$deletedNotice=$api->calls('sendMessage')[2][1];
spCheck(count($api->calls('banChatMember'))===2 && count($api->calls('deleteMessage'))===3
 && str_contains($deletedNotice['text'],'не менее 20 сообщений') && !isset($deletedNotice['reply_markup']),'twentieth message from established user is deleted and reported with no undo button');
$api->roles[SP_CHAT.':93']=['status'=>'kicked'];
$guard->handle(msg(899,SP_TEXT,93,SP_CHAT,SP_TIME+3),1899,false,SP_TIME+3);
$existingBanNotice=$api->calls('sendMessage')[3][1];
spCheck(str_contains($existingBanNotice['text'],'уже был заблокирован') && !isset($existingBanNotice['reply_markup']),'an existing ban is reported without an undo button');

[$db,$r,$s,$api,$guard]=semFixture('semYes');semDebugEnable($db);$api->fail['sendMessage']=['ok'=>false,'error_code'=>403];
$guard->handle(msg(894,SEM_TEXT,90,SP_CHAT,SP_TIME+1),1894,false,SP_TIME+1);
$failedNotice=$db->query("SELECT * FROM bot_moderation_events WHERE kind='debug_notice'")->fetch(PDO::FETCH_ASSOC);
spCheck($failedNotice['state']==='pending' && $failedNotice['result_code']==='debug_403','debug transport failure is durable');
flag($s,'antispam',false,SP_TIME+2);unset($api->fail['sendMessage']);$guard->tick(SP_CHAT,SP_TIME+61);
spCheck(count($api->calls('banChatMember'))===2 && count($api->calls('deleteMessage'))===2,'debug recovery never replays ban/delete');
$sentNotice=$db->query("SELECT * FROM bot_moderation_events WHERE kind='debug_notice'")->fetch(PDO::FETCH_ASSOC);
spCheck($sentNotice['state']==='done','already-performed ban notification survives antispam disable');

[$db,$r,$s,$api,$guard]=semFixture('semYes');semDebugEnable($db);$api->fail['deleteMessage']=['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>60]];
$guard->handle(msg(895,SEM_TEXT,90,SP_CHAT,SP_TIME+1),1895,false,SP_TIME+1);
spCheck(count($api->calls('sendMessage'))===1,'debug waits for deletion confirmation, not merely a successful ban');
unset($api->fail['deleteMessage']);$guard->tick(SP_CHAT,SP_TIME+61);
spCheck(count($api->calls('banChatMember'))===2 && count($api->calls('sendMessage'))===2,'post-delete notification recovers independently from prior ban');
[$db,$r,$s,$api,$guard]=semFixture('semYes');semDebugEnable($db);
$longDebug=SEM_TEXT.str_repeat('☃️',1600);$api->responses['sendMessage:0']=[['ok'=>true,'result'=>['message_id'=>1]],['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>60]]];
$guard->handle(msg(896,$longDebug,90,SP_CHAT,SP_TIME+1),1896,false,SP_TIME+1);
$notice=$db->query("SELECT * FROM bot_moderation_events WHERE kind='debug_notice'")->fetch(PDO::FETCH_ASSOC);$payload=json_decode($notice['details_json'],true);
spCheck($payload['sent']===1 && count($payload['parts'])>1,'long debug text retains confirmed part progress');
$first=$payload['parts'][0];$guard->tick(SP_CHAT,SP_TIME+61);
$firstAttempts=array_filter($api->calls('sendMessage'),fn($call)=>$call[1]['text']===$first);
spCheck(count($firstAttempts)===1,'confirmed private part is not resent after a later-part failure');
spCheck(count($api->calls('banChatMember'))===2,'multipart notification retry never replays ban');
foreach($payload['parts'] as $part){spCheck(strlen(mb_convert_encoding($part,'UTF-16LE','UTF-8'))<=8192,'debug part respects Telegram UTF16 length');}
// Exercise actual bot-to-service wiring without network calls.
$factoryBot=new SpamPanelBot(spDatabase());$factoryBot->botApiToken='99:fixture';$factoryBot->urlBase='http://127.0.0.1:1';
(new ReflectionProperty(Bot::class,'config'))->setValue($factoryBot,['superAdminIds'=>[800],'dbPrefix'=>'','botName'=>'PublicFixtureBot']);
$factoryService=$factoryBot->antiSpamService();
spCheck((new ReflectionProperty(AntiSpam::class,'botUsername'))->getValue($factoryService)==='PublicFixtureBot','factory supplies protocol identity');
spCheck((new ReflectionProperty(AntiSpam::class,'botName'))->getValue($factoryService)==='@SpamTest','factory preserves storage identity');
// Telegram username and persisted bot identity are intentionally independent.
foreach (['/spam@PublicFixtureBot','/spam@publicfixturebot','/spam','/spam@SpamTest','/spam@OtherFixtureBot'] as $index=>$text) {
 [$pdo,$repo,$settings,$api]=fixture();
 $service=new AntiSpam($repo,$settings,$api,99,[800],'@SpamTest',null,null,null,'PublicFixtureBot');
 $input=command(900+$index);$input['text']=$text;
 $handled=$service->handle($input,9000+$index,false,SP_TIME);
 $expected=$index<3;
 spCheck($handled===$expected,'username routing '.$index);
 spCheck(count($api->calls('banChatMember'))===($expected?1:0),'username moderation '.$index);
 if($expected){
  $key=hash('sha256','@SpamTest:'.SP_CHAT.':manual:'.(900+$index));
  spCheck($repo->event($key)!==null,'persisted identity unchanged '.$index);
  $un=msg(1000+$index,'/unspam@PublicFixtureBot '.$repo->event($key)['rule_id'],10);
  spCheck($service->handle($un,10000+$index,false,SP_TIME+1),'unspam public username '.$index);
  spCheck(!$repo->rule(SP_CHAT,$repo->event($key)['rule_id'])['enabled'],'unspam persisted rule '.$index);
 }
}
echo 'antispam_checks='.$checks." status=passed\n";
