<?php

declare(strict_types=1);

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Instagram;
use kirde\KobametalBot\Helpers\ChatSettings;
use kirde\KobametalBot\Helpers\ChatSettingsRepository;
use kirde\KobametalBot\Helpers\BotGuardRepository;
use kirde\KobametalBot\Helpers\BotGuard;
use kirde\KobametalBot\Helpers\SuperAdminConfig;
use kirde\KobametalBot\Modules\ChatSettingsModule;
use kirde\KobametalBot\Modules\InstagramModule;
use kirde\KobametalBot\Modules\SpotifyModule;

foreach (['Helpers/ChatSettings.php','Helpers/ChatSettingsRepository.php','Helpers/BotGuard.php','Helpers/SuperAdminConfig.php',
    'Helpers/StringsHelper.php','IncomingMessage.php','Bot.php','Instagram.php','Modules/Module.php',
    'Modules/ChatSettingsModule.php','Modules/InstagramModule.php','Modules/SpotifyModule.php'] as $source) {
    require_once dirname(__DIR__) . '/' . $source;
}
const CS_CHAT = -100123456;
const CS_TIME = 1793550000;
$checks=0;
function check(bool $pass,string $name):void { global $checks;if(!$pass){throw new RuntimeException('FAILED: '.$name);} $checks++; }
function database(?string $file=null): PDO {
    $path=getenv('KOBA_CHAT_SETTINGS_MYSQL_TEST_CONFIG');
    $mysql=$file===null && is_string($path) && $path!=='';
    if($mysql){$cfg=include $path;$db=new PDO('mysql:host=localhost;port='.(int)($cfg['dbPort']??3306).';dbname=ingress_missions;charset=utf8mb4',$cfg['dbUser'],$cfg['dbPass']);}
    else {$db=new PDO('sqlite:'.($file??':memory:'));$db->exec('PRAGMA busy_timeout=3000');}
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    foreach(['018_guest_bot_guard.sql','014_bot_guard.sql','015_chat_settings.sql'] as $fileName){
        $sql=str_replace('{{prefix}}','',file_get_contents(dirname(__DIR__).'/migrations/'.$fileName));
        if($mysql){$sql=str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',$sql);}
        else {$sql=preg_replace('/^\s*KEY `[^\n]+\n/m','',$sql);$sql=preg_replace('/,\s*\)/',')',$sql);$sql=preg_replace('/ ENGINE=InnoDB[^;]*;/',';',$sql);}
        $db->exec($sql);
    }
    if($mysql){$db->exec(str_replace('{{prefix}}','',file_get_contents(dirname(__DIR__).'/migrations/019_welcome_template_audit.sql')));}
    return $db;
}
final class SettingsBot extends Bot {
    public array $sent=[],$edits=[],$answers=[],$roles=[],$photos=[],$cleanups=[];
    public bool $rights=true,$cleanupFails=false;
    public ?array $sendResult=null;
    public array $cleanupErrors=[];
    public function __construct(PDO $pdo){
        $this->db=(object)['pdo'=>$pdo];$this->botName='@SettingsTest';$this->chatId=CS_CHAT;$this->messageId=2;
        $config=['dbPrefix'=>'','superAdminIds'=>[800],'timezone'=>'Europe/Berlin'];
        (new ReflectionProperty(Bot::class,'config'))->setValue($this,$config);$this->adminIds=ChatSettings::superAdmins($config);
    }
    public function checkMemberStatus($chatId,$userId,?array &$memberUser=null){return $this->roles[$chatId.':'.$userId]??'member';}
    public function chatSettingsCapabilities(int $chatId):array{return ['can_restrict'=>$this->rights];}
    public function sendMessage($text,$param=[]){$this->sent[]=[$text,$param];return $this->sendResult??['result'=>['message_id'=>40]];}
    public function editMessageText($chatId,$messageId,string $text,array $params=[]){$this->edits[]=[$chatId,$messageId,$text,$params];}
    public function answerCallbackQuery($id,$text=null,$showAlert=false){$this->answers[]=[$id,$text,$showAlert];}
    public function claimSourceMessageAction(string $actionType,string $payload):bool{return true;}
    public function releaseSourceMessageAction(string $actionType,string $payload):void{}
    public function sendChatAction($action='typing',$param=[]){}
    public function sendPhoto($path,$param=[]){$this->photos[]=[$path,$param];return ['ok'=>true];}
    public function log($text){$this->cleanupErrors[]=$text;}
    public function scheduleMessageCleanup(int $chat,int $message,int $due):void{if($this->cleanupFails)throw new RuntimeException('fixture queue failure');$this->cleanups[]=[$chat,$message,$due];}
}
function incoming(int $actor=10,int $chat=CS_CHAT,string $text='/chatsettings'):IncomingMessage {
    return new IncomingMessage('test',json_encode(['message'=>['message_id'=>2,'date'=>CS_TIME,'from'=>['id'=>$actor,'is_bot'=>false],
        'chat'=>['id'=>$chat,'type'=>'supergroup'],'text'=>$text]]));
}
function callback(string $data,int $actor=10,int $chat=CS_CHAT):array {
    return ['id'=>'callback','data'=>$data,'from'=>['id'=>$actor], 'message'=>['message_id'=>40,'chat'=>['id'=>$chat]]];
}
function repo(PDO $db):ChatSettingsRepository{return new ChatSettingsRepository($db,'','@SettingsTest',[800]);}
function setFlag(ChatSettingsRepository $r,int $chat,string $feature,bool $value,int $time=CS_TIME):void{
    check($r->change($chat,$feature,$value,800,$r->get($chat)['revision'],$time),'settings change '.$feature);
}
if(($argv[1]??'')==='--cas-worker'){
    $db=new PDO('sqlite:'.$argv[2]);$db->exec('PRAGMA busy_timeout=3000');$r=repo($db);
    echo $r->change(CS_CHAT,$argv[3],false,800,0,CS_TIME)?'changed':'stale';exit;
}

$db=database();$r=repo($db);
check($r->get(CS_CHAT)['revision']===0,'unconfigured chat has revision zero');
check($r->enabled(CS_CHAT,'bot_guard'),'admission protection default preserved');
check($r->enabled(CS_CHAT,'media_spotify'),'Spotify is enabled in any chat by default');
check($r->enabled(-1009000000004,'media_spotify') && $r->enabled(-1009000000003,'media_spotify'),'both original Spotify chats preserved');
check($r->enabled(800,'media_spotify'),'configured super administrator private chat retains Spotify');
foreach(['media_youtube','media_instagram','media_tiktok','media_facebook'] as $key){check($r->enabled(CS_CHAT,$key),'existing media default '.$key);}
setFlag($r,CS_CHAT,'media_youtube',false);
check(!$r->enabled(CS_CHAT,'media_youtube') && $r->enabled(CS_CHAT-1,'media_youtube'),'chat scope isolation');
check((new ChatSettingsRepository($db,'','@OtherBot',[800]))->enabled(CS_CHAT,'media_youtube'),'bot identity scope isolation');
check(!$r->change(CS_CHAT,'media_instagram',false,800,0,CS_TIME),'stale update rejected');
check($r->enabled(CS_CHAT,'media_instagram'),'stale update does not overwrite another flag');
$row=$db->query('SELECT * FROM bot_chat_settings_audit')->fetch(PDO::FETCH_ASSOC);
check($row['setting_key']==='media_youtube' && (int)$row['actor_id']===800 && (int)$row['old_value']===1 && (int)$row['new_value']===0,'audit contains actor and old/new values');
$bad=false;try{$r->change(CS_CHAT,'language',true,800,1);}catch(InvalidArgumentException){$bad=true;}check($bad,'translations/language not exposed as fake settings');
$bad=false;try{new ChatSettingsRepository($db,'bad;','x');}catch(InvalidArgumentException){$bad=true;}check($bad,'SQL prefix validated');
check(ChatSettings::superAdmins(['superAdminIds'=>['800',800,900]])===[800,900],'configured IDs validated and deduplicated');
check(ChatSettings::superAdmins([])===[],'no runtime fallback to hardcoded super admins');
foreach([['-1'],['x'],[true],['0008'],'800'] as $ids){$bad=false;try{ChatSettings::superAdmins(['superAdminIds'=>$ids]);}catch(InvalidArgumentException){$bad=true;}check($bad,'malformed administrator config rejected');}

$db=database();$bot=new SettingsBot($db);$module=new ChatSettingsModule($bot);
$module->handle(incoming(),[]);check(count($bot->sent)===1 && !isset($bot->sent[0][1]['reply_markup']),'ordinary user cannot open admin panel');
check(count($bot->cleanups)===1 && $bot->cleanups[0][0]===CS_CHAT && $bot->cleanups[0][1]===40 && abs($bot->cleanups[0][2]-time()-120)<=1,'access-denied reply expires after two minutes');
check(!$bot->canManageChatSettings(CS_CHAT,810000036),'legacy hardcoded administrator not configured has no special access');
$bot->settings=['admin'=>1];check(!$bot->canManageChatSettings(CS_CHAT,10),'legacy global permission is not chat-admin authority');
check($bot->canManageChatSettings(CS_CHAT,800),'configured super administrator may manage current chat');
check(!$bot->canManageChatSettings(500,10),'ordinary user cannot administer private chat');
$bot->roles[CS_CHAT.':10']='administrator';check($bot->canManageChatSettings(CS_CHAT,10),'actual Telegram chat admin accepted');
check(!$bot->canManageChatSettings(CS_CHAT-1,10),'admin of one chat cannot administer another');
$bot->roles[CS_CHAT.':11']='creator';check($bot->canManageChatSettings(CS_CHAT,11),'Telegram owner accepted');
// Rejection expiry uses the actual send destination, never a mismatched input chat.
$denied=new SettingsBot(database());$mod=new ChatSettingsModule($denied);$mod->handle(incoming(10,CS_CHAT-9),[]);
check(count($denied->cleanups)===1 && $denied->cleanups[0][0]===CS_CHAT,'mismatched command cannot target cleanup in another chat');
$denied=new SettingsBot(database());$denied->chatId=500;(new ChatSettingsModule($denied))->handle(incoming(10,500),[]);
check(count($denied->cleanups)===1 && $denied->cleanups[0][0]===500,'private access-denied reply also expires');
$denied=new SettingsBot(database());$denied->sendResult=['ok'=>false];(new ChatSettingsModule($denied))->handle(incoming(),[]);
check(!$denied->cleanups,'failed reply without returned message ID is never scheduled');
$denied=new SettingsBot(database());$denied->cleanupFails=true;(new ChatSettingsModule($denied))->handle(incoming(),[]);
check(count($denied->sent)===1 && count($denied->cleanupErrors)===1,'cleanup queue error is logged without duplicate denial reply');
// Actual module -> durable queue -> recreated worker, with no Telegram publication.
$dir=sys_get_temp_dir().'/settings-denial-'.bin2hex(random_bytes(6));$deleted=[];
try{
 $queue=new kirde\KobametalBot\Helpers\MessageCleanup($dir,static fn()=>['ok'=>true]);
 $denied=new SettingsBot(database());(new ChatSettingsModule($denied))->handle(incoming(),[]);
 [$destination,$replyId,$due]=$denied->cleanups[0];$queue->schedule($destination,$replyId,$due);
 $restarted=new kirde\KobametalBot\Helpers\MessageCleanup($dir,function($method,$args)use(&$deleted){$deleted[]=[$method,$args];return ['ok'=>true];});
 check($restarted->tick($due-1)===0 && !$deleted,'denial survives until its actual two-minute deadline');
 check($restarted->tick($due)===1 && count($deleted)===1 && $deleted[0][1]===['chat_id'=>CS_CHAT,'message_id'=>40],'recreated worker deletes only denial reply at deadline');
 check($restarted->tick($due+1)===0 && count($deleted)===1,'denial cleanup is idempotent after restart');
}finally{foreach(glob($dir.'/*')?:[] as $f)unlink($f);if(is_file($dir.'/.lock'))unlink($dir.'/.lock');rmdir($dir);}
$bot->sent=[];$bot->cleanups=[];$bot->rights=false;$opened=time();$module->handle(incoming(),['-999999']);
check(count($bot->sent)===1,'one settings panel message');
check(count($bot->cleanups)===1 && $bot->cleanups[0][0]===CS_CHAT && $bot->cleanups[0][1]===40
    && $bot->cleanups[0][2]>=$opened+120 && $bot->cleanups[0][2]<=time()+120,'only the settings reply is scheduled for cleanup after two minutes');
check(str_contains($bot->sent[0][0],'нет подтверждённого права'),'missing bot capability shown without changing desired setting');
$keyboard=json_decode($bot->sent[0][1]['reply_markup'],true)['inline_keyboard'];
check(count($keyboard)===count(ChatSettings::features())+6-(int)!$bot->featureAvailable('image_generation'),'available feature switches, mentions, language, time zone, spam rules and refresh');
check(count(array_filter($keyboard,fn($row)=>str_contains($row[0]['text'],'Europe/Berlin') && str_contains($row[0]['callback_data'],'|timezone|')))===1,'panel displays the effective time zone');
foreach($keyboard as $buttons){check(strlen($buttons[0]['callback_data'])<=64,'callback fits Telegram limit');check(str_contains($buttons[0]['callback_data'],'|'.CS_CHAT.'|'),'panel stays bound to current chat, ignores arbitrary target argument');}
$data='cs|'.CS_CHAT.'|0|media_youtube|0';
$cb=callback($data);$module->handleCallback($data,$cb);
check(!$bot->chatFeatureEnabled('media_youtube'),'authorized callback actually saves flag');
check(count($bot->edits)===1,'panel edited rather than sending extra messages');
check((int)$db->query('SELECT COUNT(*) FROM bot_chat_settings_audit')->fetchColumn()===1,'successful click audited once');
$module->handleCallback($data,$cb);
check((int)$db->query('SELECT COUNT(*) FROM bot_chat_settings_audit')->fetchColumn()===1,'duplicate/stale button does not toggle back or duplicate audit');
check(str_contains(end($bot->answers)[1],'устарела'),'stale panel gives actionable refresh notice');
$bot->roles[CS_CHAT.':10']='member';$data='cs|'.CS_CHAT.'|1|media_instagram|0';$module->handleCallback($data,callback($data));
check($bot->chatFeatureEnabled('media_instagram'),'role loss after panel opened prevents later edit');
$module->handleCallback($data,callback($data,800));check(!$bot->chatFeatureEnabled('media_instagram'),'configured super admin can use panel opened by someone else');
$before=$bot->chatSettingsRepository()->get(CS_CHAT)['revision'];
foreach(['cs|'.(CS_CHAT-1).'|2|media_tiktok|0','cs|'.CS_CHAT.'|2|media_tiktok|2','cs|'.CS_CHAT.'|2|unknown|0'] as $data){$module->handleCallback($data,callback($data,800));}
check($bot->chatSettingsRepository()->get(CS_CHAT)['revision']===$before,'forged chat/value/key cannot mutate settings');
$bot->chatId=CS_CHAT-1;$data='cs|'.CS_CHAT.'|2|media_tiktok|0';$module->handleCallback($data,callback($data,800));
check($bot->chatSettingsRepository()->get(CS_CHAT)['revision']===$before,'callback message context must also match active Bot context');

// Existing database policies without the new key remain valid, with generation on
// only where the operator policy and profile already permit it.
$imageDb=database();$imageBot=new SettingsBot($imageDb);$imageSettings=new ChatSettingsModule($imageBot);
$imageBot->roles[CS_CHAT.':10']='administrator';
$imageConfig=new ReflectionProperty(Bot::class,'config');
$policyFeatures=ChatSettings::defaults(0,[]);unset($policyFeatures['image_generation']);
$basePolicy=['modules'=>['ai','chat_settings','question','image','wallet'],'features'=>$policyFeatures,
    'ai'=>['enabled'=>true,'model'=>'gpt-6.3-astra','web_search'=>false,'images'=>true,'image_analysis'=>true],
    'activation_required'=>false];
$imageConfig->setValue($imageBot,['dbPrefix'=>'','runtimePolicies'=>[0=>$basePolicy]]);
$button=static function(string $markup):?array {
    foreach(json_decode($markup,true)['inline_keyboard'] as $row) {
        if(str_contains($row[0]['callback_data'],'|image_generation|'))return $row[0];
    }
    return null;
};
$imageSettings->handle(incoming(),[]);
$off=$button($imageBot->sent[0][1]['reply_markup']);
check($off!==null && str_contains($off['text'],'Работа с изображениями') && str_starts_with($off['text'],'✅ ') && str_ends_with($off['callback_data'],'|0'),
    'existing eligible chat has a localized enabled image generation switch');
$imageSettings->handleCallback($off['callback_data'],callback($off['callback_data']));
check(!$imageBot->chatFeatureEnabled('image_generation') && $imageBot->chatFeatureEnabled('image_generation',CS_CHAT-1),
    'turning image tools off persists only for the current chat');
$disabledPolicy=$imageBot->chatAiPolicy();
check(!$disabledPolicy['images'] && !$disabledPolicy['image_analysis'] && $disabledPolicy['enabled'],
    'switch disables generation, editing and analysis without disabling text AI');
check($imageBot->chatAiPolicy(CS_CHAT-1)['images'] && $imageBot->chatAiPolicy(CS_CHAT-1)['image_analysis'],
    'the complete image block remains enabled in another chat');
check((int)$imageDb->query("SELECT COUNT(*) FROM bot_chat_settings_audit WHERE setting_key='image_generation'")->fetchColumn()===1,
    'image generation toggle uses the settings audit trail');
$on=$button(end($imageBot->edits)[3]['reply_markup']);
check($on!==null && str_starts_with($on['text'],'⛔ ') && str_ends_with($on['callback_data'],'|1'),
    'updated keyboard offers to turn generation back on');
$imageSettings->handleCallback($on['callback_data'],callback($on['callback_data']));
$enabledPolicy=$imageBot->chatAiPolicy();
check($enabledPolicy['images'] && $enabledPolicy['image_analysis'] && $enabledPolicy['image_access_granted'],
    'chat admin can explicitly re-enable the complete image block');
$imageConfig->setValue($imageBot,['dbPrefix'=>'','runtimePolicies'=>[0=>$basePolicy,CS_CHAT=>['ai'=>['images'=>false]]]]);
$imageSettings->handle(incoming(),[]);
check($button(end($imageBot->sent)[1]['reply_markup'])!==null && !$imageBot->chatAiPolicy()['images']
    && $imageBot->chatAiPolicy()['image_analysis'],'analysis-only chat has a toggle but cannot gain generation or editing');
$imageConfig->setValue($imageBot,['dbPrefix'=>'','runtimePolicies'=>[0=>$basePolicy,
    CS_CHAT=>['ai'=>['images'=>false,'image_analysis'=>false]]]]);
$imageSettings->handle(incoming(),[]);
check($button(end($imageBot->sent)[1]['reply_markup'])===null && !$imageBot->chatAiPolicy()['image_analysis'],
    'a switch is hidden when no image capability is available by operator policy');
$forged='cs|'.CS_CHAT.'|2|image_generation|1';
$imageSettings->handleCallback($forged,callback($forged));
check($imageBot->chatSettingsRepository()->get(CS_CHAT)['revision']===2,'forged toggle cannot bypass operator denial');

final class SettingsSpotify extends SpotifyModule {public int $downloads=0;public function spotifyDownload($text,?IncomingMessage $incomingMessage=null){$this->downloads++;}}
$bot->chatId=CS_CHAT;$spotify=new SettingsSpotify($bot);$link='https://open.spotify.com/track/123ABC';
setFlag(repo($db),CS_CHAT,'media_spotify',false);
$spotify->handle(incoming(10,CS_CHAT,$link),[]);check($spotify->downloads===0,'Spotify initially silent outside legacy chats');
setFlag(repo($db),CS_CHAT,'media_spotify',true);$spotify->handle(incoming(10,CS_CHAT,$link),[]);
check($spotify->downloads===1,'chat admin opt-in enables actual Spotify route beyond old hardcoded chat restriction');
setFlag(repo($db),CS_CHAT,'media_spotify',false);$sent=count($bot->sent);$spotify->handle(incoming(10,CS_CHAT,$link),[]);
$spotify->handleCallback('retry_spotify',[]);check($spotify->downloads===1 && count($bot->sent)===$sent,'disabled Spotify normal/retry routes stay silent');

final class SettingsDownloader extends Instagram {
    public function __construct(private ?Closure $hook=null){}
    public function getMeta(){if($this->hook){($this->hook)();}return ['success'=>1,'links'=>['fake'],'title'=>''];}
    public function downloadAllMedia():array{return [['type'=>'photo','path'=>'fake-test-photo']];}
}
final class SettingsInstagram extends InstagramModule {
    protected function usesLibreGet(): bool { return false; }
    public array $requested=[];public ?Closure $hook=null;
    protected function createInstagram($url):Instagram{$this->requested[]=$url;return new SettingsDownloader($this->hook);}
}
$instagram=new SettingsInstagram($bot);$youtube='https://youtu.be/ABC123';$insta='https://www.instagram.com/p/ABC123/';
$bot->sent=[];$bot->photos=[];
$instagram->handle(incoming(10,CS_CHAT,$youtube),[]);
check($instagram->requested===[] && $bot->sent===[],'disabled provider does not start network or send warning');
$cb=['message'=>['reply_to_message'=>['text'=>$youtube]]];$instagram->handleCallback('retry_insta_99',$cb);
check($bot->sent===[] && $instagram->requested===[],'old retry button of disabled provider stays silent before retry-limit errors');
setFlag(repo($db),CS_CHAT,'media_instagram',true);$instagram->handle(incoming(10,CS_CHAT,$youtube.' '.$insta),[]);
check($instagram->requested===[$insta] && count($bot->photos)===1,'mixed-provider message downloads enabled provider only');
check(ChatSettings::mediaFeature('https://ddinstagram.com/p/ABC')==='media_instagram','existing Instagram aliases preserved');
check(ChatSettings::mediaFeature('https://youtube.com.evil.test/watch?v=ABC')===null,'provider host boundary validated');
setFlag(repo($db),CS_CHAT,'media_youtube',true);$photos=count($bot->photos);
$instagram->hook=function()use($db){setFlag(repo($db),CS_CHAT,'media_youtube',false);};
$instagram->handle(incoming(10,CS_CHAT,$youtube),[]);
check(count($bot->photos)===$photos,'disable during download prevents final publication');
$instagram->hook=null;$pending=new ReflectionMethod(InstagramModule::class,'retryPendingItem');$requests=count($instagram->requested);
$bot->chatId=CS_CHAT-1;
check($pending->invoke($instagram,['url'=>$youtube,'chat_id'=>CS_CHAT,'message_id'=>4,'time'=>CS_TIME-10]),'disabled pending item removed');
check(count($instagram->requested)===$requests,'pending decision uses target chat, not current triggering chat');
setFlag(repo($db),CS_CHAT,'media_youtube',true,CS_TIME+20);
check($pending->invoke($instagram,['url'=>$youtube,'chat_id'=>CS_CHAT,'message_id'=>4,'time'=>CS_TIME-10]),'old pending item expires after disable/re-enable');
check(count($instagram->requested)===$requests,'re-enable does not resurrect stale queued download');

$db=database();$r=repo($db);$ledger=new BotGuardRepository($db,'','@SettingsTest');$calls=[];
$api=function(string $method,array $params)use(&$calls):array{$calls[]=[$method,$params];if($method==='getChatMember'){return ['ok'=>true,'result'=>$params['user_id']===999?['status'=>'administrator','can_restrict_members'=>true]:['status'=>'member']];}if($method==='banChatMember'){return ['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>180]];}return ['ok'=>true,'result'=>true];};
$guard=new BotGuard($ledger,$api,999,$r);
$event=fn(int $botId,int $time)=>['message'=>['chat'=>['id'=>CS_CHAT,'type'=>'supergroup'],'from'=>['id'=>10,'is_bot'=>false],'date'=>$time,'new_chat_members'=>[['id'=>$botId,'is_bot'=>true]]]];
$guard->handle($event(101,CS_TIME),CS_TIME);check((int)$db->query("SELECT COUNT(*) FROM bot_guard_actions WHERE state='pending'")->fetchColumn()===1,'failed ban queued before toggle');
setFlag($r,CS_CHAT,'bot_guard',false,CS_TIME+1);
check((int)$db->query("SELECT COUNT(*) FROM bot_guard_actions WHERE state='pending'")->fetchColumn()===0,'disabling guard cancels pending bans in same settings transaction');
$before=count($calls);$guard->handle($event(102,CS_TIME+2),CS_TIME+2);$guard->tick(CS_CHAT,CS_TIME+200);
check(count($calls)===$before,'disabled guard performs no API calls, bans or notices');
setFlag($r,CS_CHAT,'bot_guard',true,CS_TIME+201);$guard->tick(CS_CHAT,CS_TIME+202);
check((int)$db->query("SELECT COUNT(*) FROM bot_guard_actions WHERE state='pending'")->fetchColumn()===0,'re-enabling does not revive cancelled bans');
$guard->handle($event(103,CS_TIME-1),CS_TIME+203);
check((int)$db->query("SELECT COUNT(*) FROM bot_guard_actions WHERE state='pending'")->fetchColumn()===0,'late old admission does not cause retrospective ban');
$guard->handle($event(104,CS_TIME+204),CS_TIME+204);
check((int)$db->query("SELECT COUNT(*) FROM bot_guard_actions WHERE state='pending'")->fetchColumn()===1,'new admission is protected after re-enable');
check((int)$db->query("SELECT COUNT(*) FROM bot_guard_actions WHERE kind='user'")->fetchColumn()===0,'old offence counter cannot ban inviter after re-enable');

$db=database();$r=repo($db);
$db->exec("INSERT INTO bot_chat_settings_audit VALUES ('@SettingsTest',".CS_CHAT.",1,'media_youtube',1,0,800,1)");
$failed=false;try{$r->change(CS_CHAT,'media_youtube',false,800,0,CS_TIME);}catch(Throwable){$failed=true;}
check($failed && $r->enabled(CS_CHAT,'media_youtube') && $r->get(CS_CHAT)['revision']===0,'audit failure rolls back entire settings change');

$file=tempnam(sys_get_temp_dir(),'settings-cas-');
try{
 $db=database($file);$processes=[];
 foreach(['media_youtube','media_tiktok'] as $feature){$p=proc_open([PHP_BINARY,__FILE__,'--cas-worker',$file,$feature],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$processes[]=[$p,$pipes];}
 $out=[];foreach($processes as [$p,$pipes]){$out[]=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);check(proc_close($p)===0,'parallel CAS worker: '.$err);}
 sort($out);check($out===['changed','stale'],'two simultaneous admins cannot overwrite each other');
 $db=new PDO('sqlite:'.$file);$r=repo($db);$pendingFeature=$r->enabled(CS_CHAT,'media_youtube')?'media_youtube':'media_tiktok';
 setFlag($r,CS_CHAT,$pendingFeature,false);
 check(!$r->enabled(CS_CHAT,'media_youtube')&&!$r->enabled(CS_CHAT,'media_tiktok'),'refresh/retry preserves both independent changes');
 check($r->get(CS_CHAT)['revision']===2,'settings survive connection/process restart');
}finally{@unlink($file);}

$db=database();$r=repo($db);$bot=new SettingsBot($db);
$bot->roles[CS_CHAT.':10']='administrator';$module=new ChatSettingsModule($bot);
check($r->enabled(CS_CHAT,'ai_chat')&&!$r->enabled(CS_CHAT,'profanity_filter'),'new chat starts with AI on and profanity filter off');
$scoped=new ChatSettingsRepository($db,'','@Fixture',[800],['profanityChatIds'=>[-70001]]);
check($scoped->enabled(-70001,'profanity_filter')&&$scoped->enabled(800,'profanity_filter')&&!$r->enabled(-70001,'profanity_filter'),'configured profanity scope, no built-in chat IDs');
$module->handle(incoming(),[]);$keyboard=json_decode(end($bot->sent)[1]['reply_markup'],true)['inline_keyboard'];
$keys=implode(' ',array_map(fn($row)=>$row[0]['callback_data'],$keyboard));
check(str_contains($keys,'|ai_chat|')&&str_contains($keys,'|profanity_filter|'),'both independent switches visible');
$off='cs|'.CS_CHAT.'|0|ai_chat|0';$module->handleCallback($off,callback($off));
check(!$r->enabled(CS_CHAT,'ai_chat')&&$r->enabled(CS_CHAT-1,'ai_chat'),'real chat admin can disable AI only in current chat');
$on='cs|'.CS_CHAT.'|1|profanity_filter|1';$module->handleCallback($on,callback($on));
check($r->enabled(CS_CHAT,'profanity_filter')&&!$r->enabled(CS_CHAT,'ai_chat'),'profanity switch independent from AI chat');
$fresh=repo($db);check(!$fresh->enabled(CS_CHAT,'ai_chat')&&$fresh->enabled(CS_CHAT,'profanity_filter'),'new connection/repository sees saved settings');
$module->handleCallback($off,callback($off));check($r->get(CS_CHAT)['revision']===2,'stale AI button cannot undo a newer change');
$bot->roles[CS_CHAT.':10']='member';$on='cs|'.CS_CHAT.'|2|ai_chat|1';$module->handleCallback($on,callback($on));
check(!$r->enabled(CS_CHAT,'ai_chat'),'former admin cannot re-enable AI after role loss');
check((int)$db->query('SELECT COUNT(*) FROM bot_chat_settings_audit')->fetchColumn()===2,'both toggles audited without stale/unauthorized mutations');

$db = database();
$bot = new SettingsBot($db);
$module = new ChatSettingsModule($bot);
$r = $bot->chatSettingsRepository();
$globalZone = date_default_timezone_get();
$instant = strtotime('2026-01-01 00:30:00 UTC');
$input = incoming(text:'/chatsettings timezone Asia/Tokyo');
$input->data['message']['message_thread_id'] = 7;
$module->handle($input, ['timezone', 'Asia/Tokyo']);
check($r->get(CS_CHAT)['revision'] === 0, 'only a settings administrator can set the time zone');
$bot->roles[CS_CHAT.':10'] = 'administrator';
$module->handle($input, ['timezone', 'Asia/Tokyo']);
check($r->get(CS_CHAT)['timezone'] === 'Asia/Tokyo' && $r->get(CS_CHAT-1)['timezone'] === 'Europe/Berlin', 'set one zone and inherit the bot default elsewhere');
check(str_contains(repo($db)->clock(CS_CHAT,$instant)->context(), 'historical storage timezone is unknown'), 'PHP process default does not establish a source zone for legacy history');
check((new ChatSettingsRepository($db,'','@OtherBot',[],['timezone'=>'UTC']))->get(CS_CHAT)['timezone'] === 'UTC', 'another bot in the same chat stays isolated');
check($r->change(CS_CHAT-1,'timezone','America/New_York',800,0), 'second chat can use a different calendar');
check(str_contains($r->clock(CS_CHAT,$instant)->context(), '2026-01-01 09:30:00 +09:00 (Asia/Tokyo)')
    && str_contains($r->clock(CS_CHAT-1,$instant)->context(), '2025-12-31 19:30:00 -05:00 (America/New_York)'), 'same instant, different local dates');
$input->data['message']['message_thread_id'] = 18;
$module->handle($input, ['timezone']);
check(str_contains(end($bot->sent)[0],'Asia/Tokyo'), 'another topic sees the saved time zone');
$reset = json_decode(end($bot->sent)[1]['reply_markup'],true)['inline_keyboard'][0][0]['callback_data'];
foreach (['+09:00','EST','Asia/Unknown','now','Asia/Tokyo extra'] as $badZone) {
    $module->handle($input, ['timezone', ...explode(' ', $badZone)]);
    check(str_contains(end($bot->sent)[0],$bot->t('settings.timezone_invalid')), 'time zone rejected in UI');
    try { $r->change(CS_CHAT,'timezone',$badZone,10,1); check(false, 'invalid time zone persisted'); }
    catch (InvalidArgumentException) {}
}
check($r->get(CS_CHAT)['revision'] === 1 && $r->get(CS_CHAT)['timezone'] === 'Asia/Tokyo', 'invalid values leave the setting unchanged');
$module->handleCallback($reset,callback($reset,11));
check($r->get(CS_CHAT)['revision'] === 1, 'reset rechecks permissions');
$module->handleCallback($reset,callback($reset));
check($r->get(CS_CHAT)['timezone'] === 'Europe/Berlin' && !isset($r->get(CS_CHAT)['config']['timezone']), 'time zone reset removes the override');
check((new ChatSettingsRepository($db,'','@SettingsTest',[],['timezone'=>'UTC']))->get(CS_CHAT)['timezone'] === 'UTC', 'reset follows a changed bot default');
$module->handle($input, ['timezone','UTC']);
$module->handleCallback($reset,callback($reset));
check($r->get(CS_CHAT)['timezone'] === 'UTC', 'stale reset cannot erase a new time zone');
$module->handle($input, ['timezone','reset']);
check($r->get(CS_CHAT)['timezone'] === 'Europe/Berlin' && $r->get(CS_CHAT-1)['timezone'] === 'America/New_York'
    && date_default_timezone_get() === $globalZone, 'command reset leaves the other chat and process clock intact');
$audit = $db->query('SELECT old_value,new_value FROM bot_chat_settings_audit WHERE chat_id='.CS_CHAT.' ORDER BY revision')->fetchAll(PDO::FETCH_NUM);
check($audit === [['','Asia/Tokyo'],['Asia/Tokyo',''],['','UTC'],['UTC','']], 'audit records only successful time zone changes');

$dir=sys_get_temp_dir().'/settings-config-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try{
 $file=$dir.'/config.php';file_put_contents($file,"<?php\nreturn [\n 'fixtureValue'=>'unchanged',\n];\n");
 check(SuperAdminConfig::ensure($file,[800,900],$dir.'/backup')==='migrated','one-time migration populates actual config');
 $cfg=include $file;check($cfg===['superAdminIds'=>[800,900],'fixtureValue'=>'unchanged'],'other config values preserved exactly');
 check((fileperms($file)&0777)===0600,'published config private');
 $backup=glob($dir.'/backup/*.php')[0];check((fileperms($backup)&0777)===0600 && (fileperms($dir.'/backup')&0777)===0700,'backup file and directory private');
 check(SuperAdminConfig::ensure($file,[111],$dir.'/backup')==='already_configured' && (include $file)['superAdminIds']===[800,900],'deployment does not overwrite explicitly configured superadmins');
 $file2=$dir.'/unsupported.php';file_put_contents($file2,"<?php\n\$value=['fixture'=>true];return \$value;");$before=file_get_contents($file2);
 $bad=false;try{SuperAdminConfig::ensure($file2,[800],$dir.'/backup');}catch(RuntimeException){$bad=true;}
 check($bad && file_get_contents($file2)===$before,'unsupported config fails without mutation');
}finally{foreach(glob($dir.'/backup/*')?:[] as $p){unlink($p);}if(is_dir($dir.'/backup'))rmdir($dir.'/backup');foreach(glob($dir.'/*')?:[] as $p){unlink($p);}rmdir($dir);}
echo 'chat_settings_checks='.$checks." passed\n";
