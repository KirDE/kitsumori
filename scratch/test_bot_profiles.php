<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\{Bot,IncomingMessage,ChatActions};
use kirde\KobametalBot\Helpers\{BotProfile,CommandRouter,PmnAccess,ChatSettingsRepository,ChatAiPolicy};
use kirde\KobametalBot\Modules\{Module,AiModule,QuestionModule,ChatModule,CodeModule,ChatSettingsModule};
$n=0;
function checkProfile(bool $ok,string $label):void { global $n; if (!$ok) throw new RuntimeException('FAIL: '.$label); $n++; }
$koba=BotProfile::resolve([]);$pmn=BotProfile::resolve(['botProfile'=>'ingress']);
checkProfile($koba['id']==='koba'&&$koba['legacy_reactions'],'legacy default preserved');
checkProfile(count(BotProfile::classes($koba))===24,'exact legacy module inventory');
checkProfile(!array_intersect(['song','image','eva','wallet','game'],array_keys(BotProfile::classes($pmn))),'Ingress excludes Koba domain/economy modules');
checkProfile(!str_contains(BotProfile::prompt($pmn,'question'),'BABYMETAL'),'Ingress has no Koba persona');
checkProfile(str_contains(BotProfile::prompt($pmn,'question'),'Visur'),'legacy PMN persona retained');
foreach ([['botProfile'=>'../config'],['botProfile'=>'koba','allowedProfiles'=>['ingress']]] as $bad) {
 try { BotProfile::resolve($bad);checkProfile(false,'invalid profile accepted'); }catch(InvalidArgumentException){checkProfile(true,'invalid profile rejected');}
}
try { BotProfile::resolve([], 'ingress');checkProfile(false,'uninstalled theme accepted'); }catch(InvalidArgumentException){checkProfile(true,'uninstalled theme rejected');}
checkProfile(CommandRouter::forBot('/q@OtherBot hello','PMN_I2_BOT')===null,'foreign command ignored');
checkProfile(CommandRouter::forBot('/q@pmn_i2_bot hello @PMN_I2_BOT','PMN_I2_BOT')==='/q hello @PMN_I2_BOT','only command target normalized');
checkProfile(CommandRouter::forBot('/бутылка@PMN_I2_BOT','PMN_I2_BOT')==='/бутылка','legacy Cyrillic command supported');
checkProfile(CommandRouter::forBot('/settings_allow_q','PMN_I2_BOT')==='/settings_allow_q','legacy underscore protocol preserved');
$redacted=CommandRouter::redact(json_encode(['message'=>['text'=>'/code@PMN_I2_BOT fixture-access']]));
checkProfile(!str_contains($redacted,'fixture-access'),'activation secret redacted in JSON');
checkProfile(!str_contains(CommandRouter::redact('/code_fixture-access'),'fixture-access'),'underscore activation secret redacted');
checkProfile(!str_contains(CommandRouter::redact('https://api.telegram.org/bot123:fixture_token/sendMessage'),'fixture_token'),'Bot API credentials redacted from transport logs');
$hashes=[hash('sha256','fixture-access')=>'Fixture agent'];
checkProfile(PmnAccess::verify('FIXTURE-ACCESS',$hashes)==='Fixture agent','hashed code validation');
checkProfile(PmnAccess::verify('invalid',$hashes)===null,'invalid code rejected');
checkProfile(!PmnAccess::allows($pmn,true,null),'private PMN requires activation');
checkProfile(PmnAccess::allows($pmn,false,null),'groups do not require activation');
checkProfile(PmnAccess::allows($pmn,true,'legacy-code'),'legacy activation retained');
checkProfile(PmnAccess::allows($koba,true,null),'Koba has no activation gate');
foreach (BotProfile::names() as $theme) {
 $shared=BotProfile::resolve(['botProfile'=>$theme]);
 checkProfile(isset(BotProfile::classes($shared)['instagram'],BotProfile::classes($shared)['spotify']),'all themes install shared downloaders: '.$theme);
 foreach (['spotify','instagram','youtube','tiktok','facebook','twitter','pinterest'] as $site) {
  checkProfile($shared['features']['media_'.$site]===true,'all downloader defaults enabled: '.$theme.'/'.$site);
 }
}
$policy=ChatAiPolicy::resolve(['botProfile'=>'ingress'],-55);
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
$multi=['botProfile'=>'koba','allowedProfiles'=>['koba','ingress']];
$r=new ChatSettingsRepository($pdo,'mb_','@Universal',[],$multi);
$other=new ChatSettingsRepository($pdo,'mb_','@Other',[],$multi);
checkProfile($r->get(-55)['theme']==='koba','group starts with instance default');
checkProfile($r->change(-55,'theme','ingress',10,0),'theme assignment revisioned');
checkProfile(!$r->change(-55,'theme','koba',10,0),'stale theme change rejected');
checkProfile($r->get(-55)['theme']==='ingress'&&$r->get(-56)['theme']==='koba','theme isolated by group');
checkProfile($other->get(-55)['theme']==='koba','theme isolated by bot');
checkProfile(!$r->get(-55)['features']['profanity_filter']&&!$r->get(-55)['features']['welcome_enabled'],'Ingress defaults do not inherit Koba behavior');
$row=$pdo->query('SELECT old_value,new_value FROM mb_bot_chat_settings_audit')->fetch(PDO::FETCH_ASSOC);
checkProfile($row['old_value']==='koba'&&$row['new_value']==='ingress','theme audit retains full values');
try {$r->change(-55,'theme','../../config',10,1);checkProfile(false,'invalid theme persisted');}catch(InvalidArgumentException){checkProfile(true,'invalid theme cannot be persisted');}

class ProfileDb {
 public function __construct(public PDO $pdo){}
 public function get(...$x){return null;} public function has(...$x){return false;}
 public function select(...$x){return [];} public function insert(...$x){} public function update(...$x){}
}
class ProfileAi extends AiModule {
 public array $calls=[];
 public function __construct(Bot $b){Module::__construct($b);}
 public function queryStructured($prompt,$fixedPrompt,array $schema,string $schemaName,?string $forcedProvider=null,?string $model=null,?\kirde\KobametalBot\Helpers\HistoryTools $historyTools=null):array {
  $this->calls[]=[$prompt,$fixedPrompt];return ['reply'=>'Fixture answer','memory_action'=>'none','memory'=>''];
 }
 public function queryWithHistory($prompt,$fixedPrompt,\kirde\KobametalBot\Helpers\HistoryTools $historyTools):string {$this->calls[]=[$prompt,$fixedPrompt];return 'Fixture answer';}
}
class ProfileBot extends Bot {
 public array $sent=[],$stored=[],$cleanups=[];public ProfileAi $fixtureAi;
 public function __construct(PDO $pdo,string $type='supergroup') {
  $this->botName='@LegacyPMN';$this->chatId=-77;$this->userId=10;$this->messageId=20;$this->adminIds=[];
  $cfg=['botProfile'=>'ingress','dbPrefix'=>'mb_','botUsername'=>'PMN_I2_BOT','pmnAccessCodeHashes'=>[hash('sha256','fixture-access')=>'Fixture agent']];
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
$b->input('PMN-I2, help with links');checkProfile($q->shouldHandle($b->incomingMessage),'group profile alias works without code');
$b->input('@PMN_I2_BOT help');checkProfile($q->shouldHandle($b->incomingMessage),'group Telegram mention works');
$b->input('koba answer');checkProfile(!$q->shouldHandle($b->incomingMessage),'Koba alias does not trigger PMN');
$b->input('/q@OtherBot help');checkProfile(!$q->shouldHandle($b->incomingMessage),'foreign command never passively triggers PMN');
$b->input('/q Hello');$q->handle($b->incomingMessage,['Hello']);
checkProfile(count($b->fixtureAi->calls)===1&&str_contains($b->fixtureAi->calls[0][1],'ordinary questions'),'group /q uses universal Ingress prompt without activation');
checkProfile(!str_contains($b->fixtureAi->calls[0][1],'BABYMETAL'),'group prompt has no Koba persona');
$b->input('/c Hello');$chat->handle($b->incomingMessage,['Hello']);
checkProfile(count($b->fixtureAi->calls)===2,'group /c works without activation');
checkProfile(!$b->featureAvailable('welcome_enabled')&&$b->featureAvailable('antispam')&&$b->featureAvailable('bot_guard'),'controls reflect installed packages');
$panel=new ChatSettingsModule($b);$b->input('/chatsettings');$panel->handle($b->incomingMessage,[]);
$last=end($b->sent);$keyboard=$last[1]['reply_markup']??'';
checkProfile(!str_contains($keyboard,'welcome_reset')&&!str_contains($keyboard,'|welcome|')&&str_contains($keyboard,'sp|'),'PMN panel includes antispam but no uninstalled welcome');
checkProfile(str_contains($keyboard,'|antispam|')&&str_contains($keyboard,'|spam_fuzzy|'),'PMN panel exposes antispam and optional fuzzy switches');
checkProfile($b->chatSettingsRepository()->get(-77)['features']['antispam'],'PMN antispam defaults enabled');
checkProfile(str_contains($keyboard,'media_instagram')&&str_contains($keyboard,'media_youtube'),'PMN panel exposes shared Instagram and YouTube controls');
checkProfile($b->telegramUsername()==='PMN_I2_BOT'&&$b->botName==='@LegacyPMN','Telegram username separated from legacy storage identity');
$b->input('/q Hello','private');$b->stored=['access_code'=>'legacy-activation'];$q->handle($b->incomingMessage,['Hello']);
checkProfile(str_contains(end($b->fixtureAi->calls)[1],'ATEX-N4'),'activated private /q retains device persona');
// Exercise the actual registry and shared dispatcher without a network transport.
$cfgFile=tempnam(sys_get_temp_dir(),'profile-config-');
file_put_contents($cfgFile,"<?php return ['botProfile'=>'ingress'];");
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
 $b->input('/q@OtherBot PMN-I2 help');$b->work();
 checkProfile(count($b->fixtureAi->calls)===$before&&count($b->sent)===$sent,'foreign command ignored by full dispatcher');
 $b->input('PMN-I2 help');$b->incomingMessage->data['message']['from']['is_bot']=true;$b->work();
 checkProfile(count($b->fixtureAi->calls)===$before,'bot messages cannot create reply loops');
 $b->input('/q@PMN_I2_BOT Hello');$b->work();
 checkProfile(count($b->fixtureAi->calls)===$before+1,'targeted PMN command handled exactly once');
} finally { putenv('BOT_CONFIG_FILE');unlink($cfgFile); }
class RoutingActions extends ChatActions {
 public int $combos=0;
 public function comboCheck() { $this->combos++; }
}
$kb=new ProfileBot($pdo);(new ReflectionProperty(Bot::class,'config'))->setValue($kb,['botProfile'=>'koba','dbPrefix'=>'mb_']);
$kb->botName='@KobaMetalBot';$kb->chatActions=new RoutingActions($kb);
$kb->input('/q@OtherBot Koba');$kb->work();
checkProfile($kb->chatActions->combos===0&&count($kb->sent)===0,'foreign commands are rejected before Koba reactions too');
checkProfile(CommandRouter::forBot('/q@OtherBot, PMN-I2','PMN_I2_BOT')===null,'punctuated foreign target cannot trigger passive listeners');
// A third theme is a community bot, not an Ingress activation or Koba persona.
$community=BotProfile::resolve(['botProfile'=>'prolosos']);
checkProfile(count(BotProfile::classes($community))===12,'community module package inventory');
checkProfile(!array_intersect(['code','bottle','wallet','song','game','eva','image'],array_keys(BotProfile::classes($community))),'community excludes device, economy and unrelated theme modules');
checkProfile(!$community['legacy_reactions']&&!$community['activation_required'],'community has no Koba reactions or activation ritual');
checkProfile(PmnAccess::allows($community,true,null)&&PmnAccess::allows($community,false,null),'community works without activation in private and groups');
checkProfile(BotProfile::mentioned($community,'Пролосос, привет','prolososbot'),'community Russian alias');
checkProfile(BotProfile::mentioned($community,'@prolososbot help','prolososbot'),'community exact username mention');
checkProfile(!BotProfile::mentioned($community,'Роман выпустил песню','prolososbot'),'artist discussion alone does not trigger bot');
checkProfile(!BotProfile::mentioned($community,'Коба PMN-I2','prolososbot'),'foreign thematic aliases do not trigger community bot');
checkProfile(str_contains(BotProfile::prompt($community,'question'),'never as Roman Ryabtsev'),'community does not impersonate the artist');
$communityConfig=['botProfile'=>'prolosos','dbPrefix'=>'mb_','botUsername'=>'prolososbot',
 'chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>[]]];
$cr=new ChatSettingsRepository($pdo,'mb_','@prolososbot',[],$communityConfig);
$settings=$cr->get(-77);
checkProfile($settings['features']['ai_chat']&&!$settings['features']['welcome_enabled']&&!$settings['features']['antispam']&&!$settings['features']['bot_guard'],'new community starts with AI and no unsolicited moderation');
checkProfile($settings['welcome_key']==='prolosos.welcome','community welcome selected by trusted profile');
$enabledWelcome=$settings;$enabledWelcome['features']['welcome_enabled']=true;
$welcome=\kirde\KobametalBot\Helpers\WelcomeMessage::render($enabledWelcome,['id'=>123,'first_name'=>'Fixture']);
checkProfile(str_contains($welcome,'Романа Рябцева')&&!str_contains($welcome,'BABYMETAL'),'default welcome uses community branding');
$legacyWelcome=$r->get(-56);$legacyWelcome['features']['welcome_enabled']=true;
checkProfile(str_contains(\kirde\KobametalBot\Helpers\WelcomeMessage::render($legacyWelcome,['id'=>123,'first_name'=>'Fixture']),'BABYMETAL'),'legacy Koba welcome preserved');
$bot=new ProfileBot($pdo);$bot->botName='@prolososbot';
(new ReflectionProperty(Bot::class,'config'))->setValue($bot,$communityConfig);
$bot->input('Просто разговор');$question=new QuestionModule($bot);
checkProfile(!$question->shouldHandle($bot->incomingMessage),'community ignores unrelated group conversation');
$bot->input('Пролосос, расскажи');checkProfile($question->shouldHandle($bot->incomingMessage),'community responds to its alias');
$bot->input('Hello','private');checkProfile($question->shouldHandle($bot->incomingMessage),'community private chat needs no code');
$bot->input('/q Hello');$question->handle($bot->incomingMessage,['Hello']);
checkProfile(count($bot->fixtureAi->calls)===1&&str_contains($bot->fixtureAi->calls[0][1],"Roman Ryabtsev's community"),'group /q uses community instructions');
$chat=new ChatModule($bot);$bot->input('/c Hello','private');$chat->handle($bot->incomingMessage,['Hello']);
checkProfile(count($bot->fixtureAi->calls)===2,'community private /c has no PMN activation gate');
checkProfile($bot->chatAiPolicy()['model']===ChatAiPolicy::LUNA&&!$bot->chatAiPolicy()['web_search']&&!$bot->chatAiPolicy()['images'],'community instance policy remains Luna with no search/generation');
checkProfile(str_contains($bot->t('help.title'),'Романа Рябцева')&&!str_contains($bot->t('help.title'),'Коба'),'community help branding');
checkProfile(!str_contains($bot->t('spam.help'),'Коба'),'community moderation help is bot-neutral');
checkProfile($cr->get(-77)['theme']==='prolosos'&&$other->get(-77)['theme']==='koba','new theme/settings stay bot-scoped');
$bot->registerModules();
checkProfile(count($bot->getModules())===12,'actual community registry constructs shared modules including both downloaders');
checkProfile($bot->getModule('code')===null&&$bot->getModule('bottle')===null&&$bot->getModule('song')===null,'actual community registry cannot invoke unrelated theme modules');
echo 'bot_profile_checks='.$n.' passed'.PHP_EOL;
