<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\{RuntimePolicy,RuntimePolicyRepository,BotProfile,ChatAiPolicy,ChatSettings,ChatSettingsRepository};
use kirde\KobametalBot\{Bot,IncomingMessage};
$n=0;
function checkRuntime(bool $ok,string $why):void{global $n;if(!$ok)throw new RuntimeException($why);$n++;}
function rejectRuntime(callable $f,string $why):void {try{$f();}catch(InvalidArgumentException|RuntimeException $e){checkRuntime(true,$why);return;}throw new RuntimeException('Accepted '.$why);}
$mysql=getenv('KOBA_RUNTIME_MYSQL_TEST_CONFIG');
if($mysql){$c=require $mysql;$pdo=new PDO('mysql:host=localhost;dbname=ingress_missions;charset=utf8mb4',$c['dbUser'],$c['dbPass']);
 $sql=str_replace(['{{prefix}}','CREATE TABLE IF NOT EXISTS'],['rp_','CREATE TEMPORARY TABLE IF NOT EXISTS'],file_get_contents(dirname(__DIR__).'/migrations/020_runtime_settings.sql'));$pdo->exec($sql);
 $sql=str_replace(['{{prefix}}','CREATE TABLE'],['rp_','CREATE TEMPORARY TABLE'],file_get_contents(dirname(__DIR__).'/migrations/015_chat_settings.sql'));$pdo->exec($sql);
}else{
 $pdo=new PDO('sqlite::memory:');
 $pdo->exec('CREATE TABLE rp_bot_runtime_settings (bot_name TEXT,chat_id INTEGER,config_json TEXT,revision INTEGER DEFAULT 0,updated_by INTEGER,updated_at INTEGER,PRIMARY KEY(bot_name,chat_id))');
 $pdo->exec('CREATE TABLE rp_bot_runtime_settings_audit (id INTEGER PRIMARY KEY AUTOINCREMENT,bot_name TEXT,chat_id INTEGER,revision INTEGER,old_json TEXT,new_json TEXT,actor_id INTEGER,changed_at INTEGER,UNIQUE(bot_name,chat_id,revision))');
 $sql=str_replace('{{prefix}}','rp_',file_get_contents(dirname(__DIR__).'/migrations/015_chat_settings.sql'));$sql=preg_replace('/ ENGINE=InnoDB[^;]*;/',';',$sql);$pdo->exec($sql);
}
$r=new RuntimePolicyRepository($pdo,'rp_','@A');$other=new RuntimePolicyRepository($pdo,'rp_','@B');
$base=['modules'=>['ai','chat','chat_settings','help','question','settings','spam','instagram','spotify','summary','translate'],
 'features'=>ChatSettings::defaults(0,[]),'ai'=>['enabled'=>true,'model'=>ChatAiPolicy::LUNA,'web_search'=>false,'images'=>false,'image_analysis'=>true],'activation_required'=>true];
rejectRuntime(fn()=>$r->all(),'uninitialized database fails closed');
checkRuntime($r->write(0,$base,7,0),'create instance policy');
checkRuntime(!$r->write(0,$base,7,0),'stale instance revision rejected');
checkRuntime($other->get(0)===null,'bot isolation');
checkRuntime($r->get(0)['revision']===1,'revision increments');
checkRuntime($pdo->query('SELECT COUNT(*) FROM rp_bot_runtime_settings_audit')->fetchColumn()==1,'stale write has no audit');
$config=['botProfile'=>'assistant','runtimePolicies'=>$r->all()];
$profile=BotProfile::resolve(RuntimePolicy::forChat($config,-100));
checkRuntime(in_array('summary',$profile['modules'],true)&&in_array('translate',$profile['modules'],true),'PMN exposes summary/translation from DB');
foreach(['spotify','instagram','youtube','tiktok','facebook','twitter','pinterest','threads'] as $site){checkRuntime($profile['features']['media_'.$site],'DB enables '.$site);}
$old=$base;
unset($old['features']['media_threads']);
checkRuntime(!RuntimePolicy::forChat(['runtimePolicies'=>[0=>$old]],-100)['runtimeSettings']['features']['media_threads'],
    'Legacy policies remain valid with Threads off before initialization');
$scoped=$base['modules'];$scoped=array_values(array_diff($scoped,['summary','instagram','spotify']));
checkRuntime($r->write(-100,['modules'=>$scoped,'ai'=>['model'=>ChatAiPolicy::ASTRA,'web_search'=>false]],7,0),'write destination override');
$config['runtimePolicies']=$r->all();$scopeProfile=BotProfile::resolve(RuntimePolicy::forChat($config,-100));
checkRuntime(!in_array('summary',$scopeProfile['modules'],true)&&!in_array('instagram',$scopeProfile['modules'],true),'DB disables summary and downloader modules without code');
checkRuntime(in_array('summary',BotProfile::resolve(RuntimePolicy::forChat($config,-101))['modules'],true),'scope does not leak');
$ai=ChatAiPolicy::resolve($config,-100);checkRuntime($ai['model']===ChatAiPolicy::ASTRA&&!$ai['web_search'],'DB selects Astra without implicit web');
$legacy=$config;
$legacy['runtimePolicies'][-100]['ai']['model']='gpt-6.1-sol';
checkRuntime(ChatAiPolicy::resolve($legacy,-100)===$ai,'legacy Sol overrides route to Astra with unchanged capabilities');
checkRuntime(ChatAiPolicy::ASTRA===\kirde\KobametalBot\ChatGPT::CURRENT_MODEL,'chat policy matches default text model');
checkRuntime(ChatAiPolicy::resolve($config,-101)['model']===ChatAiPolicy::LUNA,'default model preserved in other chat');
checkRuntime($r->write(-100,['ai'=>['web_search'=>true]],7,1),'update destination in DB');
$config['runtimePolicies']=$r->all();checkRuntime(ChatAiPolicy::resolve($config,-100)['web_search'],'fresh request sees DB web toggle');
$repo=new ChatSettingsRepository($pdo,'rp_','@A',[],$config);
checkRuntime($repo->enabled(-100,'media_youtube'),'DB default features reach chat repository');
checkRuntime($repo->change(-100,'media_youtube',false,7,0),'existing chat override can disable media');
checkRuntime(!$repo->enabled(-100,'media_youtube'),'chat override wins over DB instance default');
checkRuntime($repo->change(-100,'media_threads',false,7,1) && !$repo->enabled(-100,'media_threads')
    && $repo->enabled(-101,'media_threads') && $repo->enabled(-100,'media_instagram'),
    'Threads opt-out is independent of Instagram and other chats');
foreach([
 ['modules'=>['unknown']],['modules'=>['summary']],['modules'=>['psycho']],['modules'=>['music']],['modules'=>['user']],['modules'=>['ai','ai']],
 ['ai'=>['model'=>'not-a-model']],['ai'=>['web_search'=>'yes']],['features'=>['unknown'=>true]],
 ['features'=>['media_youtube'=>1]],['botApiToken'=>'must-not-be-stored'],['activation_required'=>null],
] as $bad){rejectRuntime(fn()=>$r->write(-100,$bad,7,2),'invalid runtime settings');}
$dependent=$base;$dependent['modules']=array_values(array_diff($base['modules'],['ai','chat','question','summary','translate']));
checkRuntime($r->write(-200,['modules'=>['ai','summary']],7,0),'dependent scoped module setup');
// A complete scoped module list can independently retain AI while the base removes it.
checkRuntime($r->write(0,$dependent,7,1),'complete scoped list remains independent of base modules');
checkRuntime($r->get(-200)['settings']['modules']===['ai','summary'],'destination module independence');
checkRuntime($r->write(0,$base,7,2),'restore bot default');
$base['activation_required']=false;checkRuntime($r->write(0,$base,7,3),'private activation configurable in DB');
$config['runtimePolicies']=$r->all();checkRuntime(!BotProfile::resolve(RuntimePolicy::forChat($config,-100))['activation_required'],'DB activation switch effective');
rejectRuntime(fn()=>RuntimePolicy::forChat(['runtimePolicies'=>[-5=>[]]],-5),'missing default rejected');
rejectRuntime(fn()=>$r->write(0,['features'=>[]],7,4),'incomplete default rejected');
// Verify actual registry and live database snapshots; constructors use a harmless fixture config.
class RuntimeFixtureBot extends Bot {
 public function __construct(PDO $pdo,array $config){$this->chatId=-101;$this->botName='@A';$this->adminIds=[];$this->db=(object)['pdo'=>$pdo];(new ReflectionProperty(Bot::class,'config'))->setValue($this,$config+['dbPrefix'=>'rp_']);}
 public function log($message){}
}
$file=tempnam(sys_get_temp_dir(),'runtime-policy-fixture');file_put_contents($file,"<?php return ['botProfile'=>'assistant','chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>[]]];");putenv('BOT_CONFIG_FILE='.$file);
try {
 $bot=new RuntimeFixtureBot($pdo,$config);$bot->registerModules();
 checkRuntime($bot->getModule('summary')?->getCommands()===['/summary','/s'],'real registry exposes summary commands');
 checkRuntime($bot->getModule('translate')?->getCommands()===['/translate','/t'],'real registry exposes translation commands');
 $state=$r->get(0);$settings=$state['settings'];$settings['modules']=array_values(array_diff($settings['modules'],['translate']));
 checkRuntime($r->write(0,$settings,7,$state['revision']),'disable translation by DB write');
 $config['runtimePolicies']=$r->all();$newBot=new RuntimeFixtureBot($pdo,$config);$newBot->registerModules();
 checkRuntime($newBot->getModule('translate')===null&&$newBot->getModule('summary')!==null,'new request registry changes without source edits');
}finally{putenv('BOT_CONFIG_FILE');unlink($file);}

// Verify actual provider request filtering, not only computed policy values.
$filter=new ReflectionMethod(\kirde\KobametalBot\ChatGPT::class,'applyModelPolicy');
$payload=['model'=>ChatAiPolicy::ASTRA,'tools'=>[['type'=>'web_search'],['type'=>'function','name'=>'archive']]];
\kirde\KobametalBot\ChatGPT::setOperationalPolicy(['active'=>true,'enabled'=>true,'web_search'=>false]);
$filtered=$filter->invoke(null,$payload);
checkRuntime(count($filtered['tools'])===1&&$filtered['tools'][0]['type']==='function','Sol web OFF removes real provider web tool and retains archive tools');
\kirde\KobametalBot\ChatGPT::setOperationalPolicy(['active'=>true,'enabled'=>true,'web_search'=>true]);
$payload['model']=ChatAiPolicy::LUNA;
checkRuntime(count($filter->invoke(null,$payload)['tools'])===2,'explicit DB web permission independent of model');
\kirde\KobametalBot\ChatGPT::setOperationalPolicy(['active'=>true,'enabled'=>false,'web_search'=>true]);
rejectRuntime(fn()=>$filter->invoke(null,$payload),'master AI OFF blocks transport');
\kirde\KobametalBot\ChatGPT::setOperationalPolicy(null);
$disabled=$base;$disabled['ai']['enabled']=false;$disabled['ai']['images']=true;
$disabledPolicy=ChatAiPolicy::resolve(['runtimePolicies'=>[0=>$disabled]],-10);
checkRuntime(!$disabledPolicy['enabled']&&!$disabledPolicy['images']&&!$disabledPolicy['image_analysis'],'master AI OFF disables image paths too');
RuntimePolicy::validate(['spam_debug_recipient'=>800]);checkRuntime(true,'positive debug recipient accepted');
RuntimePolicy::validate(['spam_debug_recipient'=>0]);checkRuntime(true,'debug notifications can be disabled');
rejectRuntime(fn()=>RuntimePolicy::validate(['spam_debug_recipient'=>-1]),'debug destination must be private positive id');
rejectRuntime(fn()=>RuntimePolicy::validate(['spam_debug_recipient'=>'800']),'debug destination rejects string type');
echo 'runtime_policy_checks='.$n.' passed'.PHP_EOL;
