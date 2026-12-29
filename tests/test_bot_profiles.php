<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\{Bot,IncomingMessage,ChatActions};
use kirde\KobametalBot\Helpers\{BotProfile,CommandRouter,ActivationAccess,ChatSettingsRepository,ChatAiPolicy};
use kirde\KobametalBot\Modules\{Module,AiModule,QuestionModule,ChatModule,CodeModule,ChatSettingsModule};
$n=0;
function checkProfile(bool $ok,string $label):void { global $n; if (!$ok) throw new RuntimeException('FAIL: '.$label); $n++; }
$koba=BotProfile::resolve([]);$pmn=BotProfile::resolve(['botProfile'=>'assistant','chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>[]]]);
checkProfile($koba['id']==='default'&&$koba['legacy_reactions'],'legacy default preserved');
checkProfile(count(BotProfile::classes($koba))===24,'exact legacy module inventory');
checkProfile(!array_intersect(['song','image','eva','wallet','game'],array_keys(BotProfile::classes($pmn))),'Ingress excludes Koba domain/economy modules');
checkProfile(!str_contains(BotProfile::prompt($pmn,'question'),'BABYMETAL'),'Ingress has no Koba persona');
checkProfile(str_contains(BotProfile::prompt($pmn,'question'),'Example lore'),'legacy PMN persona retained');
foreach ([['botProfile'=>'../config'],['botProfile'=>'default','allowedProfiles'=>['assistant']]] as $bad) {
 try { BotProfile::resolve($bad);checkProfile(false,'invalid profile accepted'); }catch(InvalidArgumentException){checkProfile(true,'invalid profile rejected');}
}
try { BotProfile::resolve([], 'assistant');checkProfile(false,'uninstalled theme accepted'); }catch(InvalidArgumentException){checkProfile(true,'uninstalled theme rejected');}
checkProfile(CommandRouter::forBot('/q@OtherBot hello','Example_Assistant_Bot')===null,'foreign command ignored');
checkProfile(CommandRouter::forBot('/q@example_assistant_bot hello @Example_Assistant_Bot','Example_Assistant_Bot')==='/q hello @Example_Assistant_Bot','only command target normalized');
checkProfile(CommandRouter::forBot('/бутылка@Example_Assistant_Bot','Example_Assistant_Bot')==='/бутылка','legacy Cyrillic command supported');
checkProfile(CommandRouter::forBot('/settings_allow_q','Example_Assistant_Bot')==='/settings_allow_q','legacy underscore protocol preserved');
$redacted=CommandRouter::redact(json_encode(['message'=>['text'=>'/code@Example_Assistant_Bot fixture-access']]));
checkProfile(!str_contains($redacted,'fixture-access'),'activation secret redacted in JSON');
checkProfile(!str_contains(CommandRouter::redact('/code_fixture-access'),'fixture-access'),'underscore activation secret redacted');
checkProfile(!str_contains(CommandRouter::redact('https://api.telegram.org/bot123:fixture_token/sendMessage'),'fixture_token'),'Bot API credentials redacted from transport logs');
$hashes=[hash('sha256','fixture-access')=>'Fixture agent'];
checkProfile(ActivationAccess::verify('FIXTURE-ACCESS',$hashes)==='Fixture agent','hashed code validation');
checkProfile(ActivationAccess::verify('invalid',$hashes)===null,'invalid code rejected');
checkProfile(!ActivationAccess::allows($pmn,true,null),'private PMN requires activation');
checkProfile(ActivationAccess::allows($pmn,false,null),'groups do not require activation');
checkProfile(ActivationAccess::allows($pmn,true,'legacy-code'),'legacy activation retained');
checkProfile(ActivationAccess::allows($koba,true,null),'Koba has no activation gate');
foreach (BotProfile::names() as $theme) {
 $shared=BotProfile::resolve(['botProfile'=>$theme]);
 checkProfile(isset(BotProfile::classes($shared)['instagram'],BotProfile::classes($shared)['spotify']),'all themes install shared downloaders: '.$theme);
 foreach (['spotify','instagram','youtube','tiktok','facebook','twitter','pinterest'] as $site) {
  checkProfile($shared['features']['media_'.$site]===true,'all downloader defaults enabled: '.$theme.'/'.$site);
 }
}
$policy=ChatAiPolicy::resolve(['botProfile'=>'assistant','chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>[]]],-55);
checkProfile($policy['enabled']&&$policy['model']===ChatAiPolicy::LUNA&&!$policy['web_search']&&!$policy['images']&&$policy['image_analysis'],'PMN defaults to Luna analysis only');

$mysql=getenv('KOBA_MULTIBOT_MYSQL_TEST_CONFIG');
if ($mysql) {$c=require $mysql;$pdo=new PDO('mysql:host=localhost;dbname=ingress_missions;charset=utf8mb4',$c['dbUser'],$c['dbPass']);}
else {$pdo=new PDO('sqlite::memory:');}
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$sql=str_replace('{{prefix}}','mb_',file_get_contents(dirname(__DIR__).'/migrations/015_chat_settings.sql'));
if ($mysql) {$sql=str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',$sql);}
else {$sql=preg_replace('/ ENGINE=InnoDB[^;]*;/',';',$sql);}
$pdo->exec($sql);
if($mysql) {$pdo->exec(str_replace('{{prefix}}','mb_',file_get_contents(dirname(__DIR__).'/migrations/019_welcome_template_audit.sql')));}
$multi=['botProfile'=>'default','allowedProfiles'=>['default','assistant']];
$r=new ChatSettingsRepository($pdo,'mb_','@Universal',[],$multi);
$other=new ChatSettingsRepository($pdo,'mb_','@Other',[],$multi);
checkProfile($r->get(-55)['theme']==='default','group starts with instance default');
checkProfile($r->change(-55,'theme','assistant',10,0),'theme assignment revisioned');
checkProfile(!$r->change(-55,'theme','default',10,0),'stale theme change rejected');
checkProfile($r->get(-55)['theme']==='assistant'&&$r->get(-56)['theme']==='default','theme isolated by group');
checkProfile($other->get(-55)['theme']==='default','theme isolated by bot');
checkProfile(!$r->get(-55)['features']['profanity_filter']&&!$r->get(-55)['features']['welcome_enabled'],'Ingress defaults do not inherit Koba behavior');
$row=$pdo->query('SELECT old_value,new_value FROM mb_bot_chat_settings_audit')->fetch(PDO::FETCH_ASSOC);
checkProfile($row['old_value']==='default'&&$row['new_value']==='assistant','theme audit retains full values');
try {$r->change(-55,'theme','../../config',10,1);checkProfile(false,'invalid theme persisted');}catch(InvalidArgumentException){checkProfile(true,'invalid theme cannot be persisted');}

class ProfileDb {
 public array $writes=[];
 public function __construct(public PDO $pdo){}
 public function get(...$x){return null;} public function has(...$x){return false;}
 public function select(...$x){return [];} public function insert(...$x){$this->writes[]=['insert',$x];} public function update(...$x){$this->writes[]=['update',$x];}
}
class ProfileAi extends AiModule {
 public array $calls=[]; public string $reply='Fixture answer'; public string $memoryAction='none';
 public function __construct(Bot $b){Module::__construct($b);}
 public function queryStructured($prompt,$fixedPrompt,array $schema,string $schemaName,?string $forcedProvider=null,?string $model=null,?\kirde\KobametalBot\Helpers\HistoryTools $historyTools=null):array {
  $this->calls[]=[$prompt,$fixedPrompt];return ['reply'=>$this->reply,'memory_action'=>$this->memoryAction,'memory'=>'Unexpected memory'];
 }
 public function queryWithHistory($prompt,$fixedPrompt,\kirde\KobametalBot\Helpers\HistoryTools $historyTools):string {$this->calls[]=[$prompt,$fixedPrompt];return 'Fixture answer';}
}
class ProfileBot extends Bot {
 public array $sent=[],$stored=[],$cleanups=[];public ProfileAi $fixtureAi;
 public function __construct(PDO $pdo,string $type='supergroup') {
  $this->botName='@LegacyPMN';$this->chatId=-77;$this->userId=10;$this->messageId=20;$this->adminIds=[];
  $cfg=['chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>[]],'botProfile'=>'assistant','dbPrefix'=>'mb_','botUsername'=>'Example_Assistant_Bot','activationCodeHashes'=>[hash('sha256','fixture-access')=>'Fixture agent']];
  (new ReflectionProperty(Bot::class,'config'))->setValue($this,$cfg);
  $this->db=new ProfileDb($pdo);$this->fixtureAi=new ProfileAi($this);$this->input('/q Hello',$type);
 }
 public function input(string $text,string $type='supergroup'):void {$this->incomingMessage=new IncomingMessage('fixture',json_encode(['message'=>['message_id'=>20,'date'=>1793621000,'from'=>['id'=>10,'is_bot'=>false],'chat'=>['id'=>-77,'type'=>$type],'text'=>$text]]));}
 public function getModule(string $name):?Module {return $name==='ai'?$this->fixtureAi:parent::getModule($name);}
 public function getSetting($key){return $this->stored[$key]??false;}
 public function setSetting($key,$value){$this->stored[$key]=$value;}
 public function getSettings($id){return [];}
 public function checkPermissions($feature,$userId=null){return false;}
 public function sendMessage($text,$params=[]){$this->sent[]=[$text,$params];return ['result'=>['message_id'=>21]];}
 public function sendChatAction($action='typing',$param=[]){}
 public function log($text){}
 public function scheduleMessageCleanup(int $chat,int $message,int $due):void{$this->cleanups[]=[$chat,$message,$due];}
 public function canManageChatSettings(int $chatId,int $userId):bool{return true;}
 public function chatSettingsCapabilities(int $chatId):array{return ['can_restrict'=>true,'can_delete'=>true];}
}
$b=new ProfileBot($pdo,'private');$q=new QuestionModule($b);$chat=new ChatModule($b);$code=new CodeModule($b);
$q->handle($b->incomingMessage,['Hello']);$chat->handle($b->incomingMessage,['Hello']);
checkProfile(count($b->fixtureAi->calls)===0&&count($b->sent)===2,'private /q and /c cannot bypass activation');
$b->input('/code fixture-access');$code->handle($b->incomingMessage,['fixture-access']);
checkProfile(!$b->stored,'group /code cannot activate a device');
$b->input('/code fixture-access','private');$code->handle($b->incomingMessage,['fixture-access']);
checkProfile(str_starts_with($b->stored['access_code']??'','sha256:')&&!str_contains($b->stored['access_code'],'fixture-access'),'private activation stores only hash');
$b->input('Help with the device','private');
checkProfile($q->shouldHandle($b->incomingMessage),'activated private text is conversational');
$b->stored=[];$b->input('Just group conversation');
checkProfile(!$q->shouldHandle($b->incomingMessage),'group conversation does not trigger every message');
$b->input('Example assistant, help with links');checkProfile($q->shouldHandle($b->incomingMessage),'group profile alias works without code');
$b->input('@Example_Assistant_Bot help');checkProfile($q->shouldHandle($b->incomingMessage),'group Telegram mention works');
$b->input('koba answer');checkProfile(!$q->shouldHandle($b->incomingMessage),'Koba alias does not trigger PMN');
$b->input('/q@OtherBot help');checkProfile(!$q->shouldHandle($b->incomingMessage),'foreign command never passively triggers PMN');
$b->chatSettingsRepository()->change(-77,'timezone','Asia/Tokyo',10,0);
$b->input('/q Hello');$q->handle($b->incomingMessage,['Hello']);
checkProfile(count($b->fixtureAi->calls)===1&&str_contains($b->fixtureAi->calls[0][1],'ordinary questions'),'group /q uses universal Ingress prompt without activation');
checkProfile(!str_contains($b->fixtureAi->calls[0][1],'BABYMETAL'),'group prompt has no Koba persona');
$b->input('/c Hello');$chat->handle($b->incomingMessage,['Hello']);
checkProfile(count($b->fixtureAi->calls)===2,'group /c works without activation');
$b->input('@Example_Assistant_Bot what time is it?');
checkProfile($q->shouldHandle($b->incomingMessage),'mention routes to question module');
$q->handle($b->incomingMessage,[]);
foreach (['/q','/c','mention'] as $i=>$route) {
    checkProfile(str_contains($b->fixtureAi->calls[$i][0], '2026-11-02 21:03:20 +09:00 (Asia/Tokyo)'), "$route uses the configured local clock");
}
checkProfile(!$b->featureAvailable('welcome_enabled')&&$b->featureAvailable('antispam')&&$b->featureAvailable('bot_guard'),'controls reflect installed packages');
$panel=new ChatSettingsModule($b);$b->input('/chatsettings');$panel->handle($b->incomingMessage,[]);
$last=end($b->sent);$keyboard=$last[1]['reply_markup']??'';
checkProfile(!str_contains($keyboard,'welcome_reset')&&!str_contains($keyboard,'|welcome|')&&str_contains($keyboard,'sp|'),'PMN panel includes antispam but no uninstalled welcome');
checkProfile(str_contains($keyboard,'|antispam|')&&str_contains($keyboard,'|spam_fuzzy|'),'PMN panel exposes antispam and optional fuzzy switches');
checkProfile($b->chatSettingsRepository()->get(-77)['features']['antispam'],'PMN antispam defaults enabled');
checkProfile(str_contains($keyboard,'media_instagram')&&str_contains($keyboard,'media_youtube'),'PMN panel exposes shared Instagram and YouTube controls');
checkProfile($b->telegramUsername()==='Example_Assistant_Bot'&&$b->botName==='@LegacyPMN','Telegram username separated from legacy storage identity');
$b->input('/q Hello','private');$b->stored=['access_code'=>'legacy-activation'];$q->handle($b->incomingMessage,['Hello']);
checkProfile(str_contains(end($b->fixtureAi->calls)[1],'FixtureDevice'),'activated private /q retains device persona');
// Exercise the actual registry and shared dispatcher without a network transport.
$cfgFile=tempnam(sys_get_temp_dir(),'profile-config-');
file_put_contents($cfgFile,"<?php return ['botProfile'=>'assistant','chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>[]]];");
putenv('BOT_CONFIG_FILE='.$cfgFile);
try {
 $b->registerModules();
 checkProfile(count($b->getModules())===11,'actual Ingress registry includes shared spam and downloader modules');
 checkProfile($b->getModule('spam')?->getCommands()===['/spam','/unspam'],'PMN registers moderation commands');
 $downloader=$b->getModule('instagram');
 checkProfile($downloader instanceof \kirde\KobametalBot\Modules\InstagramModule,'PMN registers the shared downloader');
 foreach (['https://www.instagram.com/reel/fixture/','https://www.youtube.com/watch?v=fixture','https://youtu.be/fixture','https://www.tiktok.com/@uploader/video/123','https://www.facebook.com/watch?v=123'] as $link) {
  $b->input($link);
  checkProfile($downloader->shouldHandle($b->incomingMessage),'PMN accepts supported media link without activation: '.$link);
 }
 foreach (['https://example.com/watch?v=fixture'] as $link) {
  $b->input($link);
  checkProfile(!$downloader->shouldHandle($b->incomingMessage),'unrequested or unsupported downloader stays disabled');
 }
 $mediaRepo=$b->chatSettingsRepository();$mediaState=$mediaRepo->get(-77);
 checkProfile($mediaRepo->change(-77,'media_youtube',false,10,$mediaState['revision']),'admin can disable YouTube');
 $b->input('https://youtu.be/fixture');
 checkProfile(!$downloader->shouldHandle($b->incomingMessage),'explicit chat disable overrides profile defaults');
 checkProfile($b->chatMediaEnabled('https://www.instagram.com/reel/fixture/'),'YouTube disable does not disable Instagram');
 checkProfile($mediaRepo->change(-77,'media_youtube',true,10,$mediaRepo->get(-77)['revision']),'admin can reenable YouTube');

 checkProfile($b->getModule('wallet')===null&&$b->getModule('song')===null,'uninstalled modules cannot be directly invoked');
 $b->chatActions=new ChatActions($b);$before=count($b->fixtureAi->calls);$sent=count($b->sent);
 $b->input('/q@OtherBot Example assistant help');$b->work();
 checkProfile(count($b->fixtureAi->calls)===$before&&count($b->sent)===$sent,'foreign command ignored by full dispatcher');
 $b->input('Example assistant help');$b->incomingMessage->data['message']['from']['is_bot']=true;$b->work();
 checkProfile(count($b->fixtureAi->calls)===$before,'bot messages cannot create reply loops');
 $b->input('/q@Example_Assistant_Bot Hello');$b->work();
 checkProfile(count($b->fixtureAi->calls)===$before+1,'targeted PMN command handled exactly once');
} finally { putenv('BOT_CONFIG_FILE');unlink($cfgFile); }
class RoutingActions extends ChatActions {
 public int $combos=0;
 public function comboCheck() { $this->combos++; }
}
$kb=new ProfileBot($pdo);(new ReflectionProperty(Bot::class,'config'))->setValue($kb,['botProfile'=>'default','dbPrefix'=>'mb_']);
$kb->botName='@FixtureBot';$kb->chatActions=new RoutingActions($kb);
$kb->input('/q@OtherBot Koba');$kb->work();
checkProfile($kb->chatActions->combos===0&&count($kb->sent)===0,'foreign commands are rejected before Koba reactions too');
checkProfile(CommandRouter::forBot('/q@OtherBot, Example assistant','Example_Assistant_Bot')===null,'punctuated foreign target cannot trigger passive listeners');
// A third theme is a community bot, not an Ingress activation or Koba persona.
$community=BotProfile::resolve(['botProfile'=>'community']);
checkProfile(count(BotProfile::classes($community))===12,'community module package inventory');
checkProfile(!array_intersect(['code','bottle','wallet','song','game','eva','image'],array_keys(BotProfile::classes($community))),'community excludes device, economy and unrelated theme modules');
checkProfile(!$community['legacy_reactions']&&!$community['activation_required'],'community has no Koba reactions or activation ritual');
checkProfile(ActivationAccess::allows($community,true,null)&&ActivationAccess::allows($community,false,null),'community works without activation in private and groups');
checkProfile(BotProfile::mentioned($community,'Сообщество, привет','examplecommunitybot'),'community Russian alias');
checkProfile(BotProfile::mentioned($community,'@examplecommunitybot help','examplecommunitybot'),'community exact username mention');
checkProfile(!BotProfile::mentioned($community,'Артист выпустил песню','examplecommunitybot'),'artist discussion alone does not trigger bot');
checkProfile(!BotProfile::mentioned($community,'Другой Example assistant','examplecommunitybot'),'foreign thematic aliases do not trigger community bot');
checkProfile(str_contains(BotProfile::prompt($community,'question'),'never as Example Artist'),'community does not impersonate the artist');
$communityConfig=['botProfile'=>'community','dbPrefix'=>'mb_','botUsername'=>'examplecommunitybot',
 'chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>[]]];
$cr=new ChatSettingsRepository($pdo,'mb_','@examplecommunitybot',[],$communityConfig);
$settings=$cr->get(-77);
checkProfile($settings['features']['ai_chat']&&!$settings['features']['welcome_enabled']&&!$settings['features']['antispam']&&!$settings['features']['bot_guard'],'new community starts with AI and no unsolicited moderation');
checkProfile($settings['welcome_key']==='community.welcome','community welcome selected by trusted profile');
$enabledWelcome=$settings;$enabledWelcome['features']['welcome_enabled']=true;
$welcome=\kirde\KobametalBot\Helpers\WelcomeMessage::render($enabledWelcome,['id'=>123,'first_name'=>'Fixture']);
checkProfile(str_contains($welcome,'Example Artist')&&!str_contains($welcome,'BABYMETAL'),'default welcome uses community branding');
$legacyWelcome=$r->get(-56);$legacyWelcome['features']['welcome_enabled']=true;
checkProfile(!str_contains(\kirde\KobametalBot\Helpers\WelcomeMessage::render($legacyWelcome,['id'=>123,'first_name'=>'Fixture']),'BABYMETAL'),'default welcome stays neutral without a themed translation');
$bot=new ProfileBot($pdo);$bot->botName='@examplecommunitybot';
(new ReflectionProperty(Bot::class,'config'))->setValue($bot,$communityConfig);
$bot->input('Просто разговор');$question=new QuestionModule($bot);
checkProfile(!$question->shouldHandle($bot->incomingMessage),'community ignores unrelated group conversation');
$bot->input('Сообщество, расскажи');checkProfile($question->shouldHandle($bot->incomingMessage),'community responds to its alias');
$bot->input('Hello','private');checkProfile($question->shouldHandle($bot->incomingMessage),'community private chat needs no code');
$bot->input('/q Hello');$question->handle($bot->incomingMessage,['Hello']);
checkProfile(count($bot->fixtureAi->calls)===1&&str_contains($bot->fixtureAi->calls[0][1],"Example Artist's community"),'group /q uses community instructions');
$chat=new ChatModule($bot);$bot->input('/c Hello','private');$chat->handle($bot->incomingMessage,['Hello']);
checkProfile(count($bot->fixtureAi->calls)===2,'community private /c has no PMN activation gate');
checkProfile($bot->chatAiPolicy()['model']===ChatAiPolicy::LUNA&&!$bot->chatAiPolicy()['web_search']&&!$bot->chatAiPolicy()['images'],'community instance policy remains Luna with no search/generation');
checkProfile(str_contains($bot->t('help.title'),'Example Artist')&&!str_contains($bot->t('help.title'),'Другой'),'community help branding');
checkProfile(!str_contains($bot->t('spam.help'),'Другой'),'community moderation help is bot-neutral');
checkProfile($cr->get(-77)['theme']==='community'&&$other->get(-77)['theme']==='default','new theme/settings stay bot-scoped');
$bot->registerModules();
checkProfile(count($bot->getModules())===12,'actual community registry constructs shared modules including both downloaders');
checkProfile($bot->getModule('code')===null&&$bot->getModule('bottle')===null&&$bot->getModule('song')===null,'actual community registry cannot invoke unrelated theme modules');
echo 'bot_profile_checks='.$n.' passed'.PHP_EOL;

// Explicit names/mentions share /q semantics, not optional-comment / passive-reply SKIP.
foreach (['@EXAMPLECOMMUNITYBOT explain', 'Сообщество, объясни'] as $mention) {
 $bot->input($mention); $before=count($bot->fixtureAi->calls);
 checkProfile($question->shouldHandle($bot->incomingMessage), 'explicit mention routes to question');
 $question->handleChatComment($bot->incomingMessage);
 checkProfile(count($bot->fixtureAi->calls)===$before+1, 'mention uses same structured question pipeline');
 $prompt=end($bot->fixtureAi->calls)[1];
 checkProfile(!str_contains($prompt,'при желании присоединиться')&&!str_contains($prompt,'reply сам по себе ещё не гарантирует'), 'mention cannot be downgraded to optional comment or passive reply');
}
foreach (['@examplecommunitybot_extra help', '@OtherBot help', '/c @examplecommunitybot help', 'random conversation'] as $unrelated) {
 $bot->input($unrelated);checkProfile(!$question->explicitlyMentioned($bot->incomingMessage), 'no foreign/substr/command mention hijacking');
}
$bot->input('');unset($bot->incomingMessage->data['message']['text']);$bot->incomingMessage->data['message']['caption']='@examplecommunitybot explain';
checkProfile($question->explicitlyMentioned($bot->incomingMessage), 'caption mention recognized');
// Exact username remains addressable even with no configured natural-language aliases.
$cfg=$communityConfig;$cfg['profiles']['community']=$community;$cfg['profiles']['community']['mention_pattern']=null;
(new ReflectionProperty(Bot::class,'config'))->setValue($bot,$cfg);
$bot->input('@examplecommunitybot help');checkProfile($question->shouldHandle($bot->incomingMessage), 'username works without alias pattern');
echo "explicit_mention_checks passed\n";

// All own-output replies share one rule, independent of persona/private-chat defaults.
$replyCheckStart=$n;
$replyCases=['text'=>['text'=>'An earlier answer'], 'video'=>['video'=>['duration'=>1]],
 'photo'=>['photo'=>[['width'=>1,'height'=>1]]], 'animation'=>['animation'=>['duration'=>1]],
 'document'=>['document'=>['mime_type'=>'application/pdf']], 'audio'=>['audio'=>['duration'=>1]],
 'voice'=>['voice'=>['duration'=>1]], 'video_note'=>['video_note'=>['duration'=>1]],
 'sticker'=>['sticker'=>[]], 'dice'=>['dice'=>['emoji'=>'🎲','value'=>3]],
 'poll'=>['poll'=>['question'=>'Earlier poll']], 'location'=>['location'=>['latitude'=>0,'longitude'=>0]]];
foreach(BotProfile::names() as $theme){
 $replyBot=new ProfileBot($pdo);$replyBot->botName='@ReplyFixture_'.$theme;$replyBot->botApiToken='123456:fixture';
 $cfg=['botProfile'=>$theme,'dbPrefix'=>'mb_','botUsername'=>'ReplyFixture_'.$theme,
  'chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>[]]];
 (new ReflectionProperty(Bot::class,'config'))->setValue($replyBot,$cfg);
 $replyQuestion=new QuestionModule($replyBot);
 foreach($replyCases as $kind=>$body){
  foreach(['Explain this','👍'] as $text){
   $replyBot->input($text);$replyBot->incomingMessage->data['message']['reply_to_message']=array_merge(['message_id'=>19,'from'=>['id'=>123456,'is_bot'=>true,'username'=>'OLD_USERNAME']],$body);
   $before=count($replyBot->fixtureAi->calls);
   checkProfile($replyQuestion->shouldHandle($replyBot->incomingMessage),'all own reply types route: '.$theme.'/'.$kind.'/'.$text);
   $replyQuestion->handle($replyBot->incomingMessage,[]);
   checkProfile(count($replyBot->fixtureAi->calls)===$before+1,'all own replies use structured dialogue: '.$theme.'/'.$kind);
   $fixed=end($replyBot->fixtureAi->calls)[1];
   checkProfile(str_contains($fixed,'reply сам по себе ещё не гарантирует')&&str_contains($fixed,'[SKIP]')&&!str_contains($fixed,'Always give an appropriate response'),'semantic assessment for own replies: '.$theme.'/'.$kind);
   $sent=count($replyBot->sent);$stored=$replyBot->stored;$writes=$replyBot->db->writes;
   $replyBot->fixtureAi->reply='[SKIP]';$replyBot->fixtureAi->memoryAction='replace';
   $replyQuestion->handle($replyBot->incomingMessage,[]);
   checkProfile(count($replyBot->sent)===$sent && $replyBot->stored===$stored && $replyBot->db->writes===$writes,'non-addressed reply skips send and memory: '.$theme.'/'.$kind);
   $replyBot->fixtureAi->reply='Fixture answer';$replyBot->fixtureAi->memoryAction='none';

  }
 }

 foreach(['/q Explain','@ReplyFixture_'.$theme.' explain'] as $explicit){
  $replyBot->input($explicit);$replyBot->incomingMessage->data['message']['reply_to_message']=['message_id'=>19,'from'=>['id'=>123456],'video'=>[]];
  $replyQuestion->handle($replyBot->incomingMessage,[]);$fixed=end($replyBot->fixtureAi->calls)[1];
  checkProfile(!str_contains($fixed,'reply сам по себе ещё не гарантирует'),'explicit request overrides passive own reply: '.$theme);
 }
 $replyBot->input('Explain');$replyBot->incomingMessage->data['message']['reply_to_message']=['message_id'=>19,'from'=>['id'=>999999,'username'=>$replyBot->telegramUsername()],'video'=>[]];
 checkProfile(!$replyQuestion->shouldHandle($replyBot->incomingMessage),'author ID overrides matching stale username: '.$theme);
 $replyBot->input('/c@OtherBot hello');$replyBot->incomingMessage->data['message']['reply_to_message']=['message_id'=>19,'from'=>['id'=>123456]];
 checkProfile(!$replyQuestion->shouldHandle($replyBot->incomingMessage),'commands retain dispatcher ownership: '.$theme);
 $replyBot->input('Everyday conversation');checkProfile(!$replyQuestion->shouldHandle($replyBot->incomingMessage),'no unsolicited other-user conversation: '.$theme);
 // Captionless attachments replying to the bot must also reach the same pipeline.
 $replyBot->input('');unset($replyBot->incomingMessage->data['message']['text']);
 $replyBot->incomingMessage->data['message']['sticker']=['file_id'=>''];
 $replyBot->incomingMessage->data['message']['reply_to_message']=['message_id'=>19,'from'=>['id'=>123456],'text'=>'Earlier answer'];
 $before=count($replyBot->fixtureAi->calls);checkProfile($replyQuestion->shouldHandle($replyBot->incomingMessage),'media-only own reply routes: '.$theme);
 $replyQuestion->handle($replyBot->incomingMessage,[]);checkProfile(count($replyBot->fixtureAi->calls)===$before+1,'media-only own reply answers: '.$theme);
}
echo "all_profile_own_reply_checks=".($n-$replyCheckStart)." passed\n";
