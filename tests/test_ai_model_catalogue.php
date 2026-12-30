<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, ChatGPT};
use kirde\KobametalBot\Helpers\{AiModelCatalogue, ChatAiPolicy, ChatSettings, PlatformConfig, RuntimePolicyRepository};
use kirde\KobametalBot\Modules\AiModule;

require dirname(__DIR__).'/vendor/autoload.php';

function modelCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

function modelReject(callable $fn): void
{
    try { $fn(); } catch (InvalidArgumentException|RuntimeException) { return; }
    throw new RuntimeException('Unexpected model permission');
}

$flags = ['text'=>true,'web_search'=>true,'images'=>true,'image_analysis'=>true];
$shared = [
    'dbPrefix'=>'m_', 'runtimeRoot'=>sys_get_temp_dir(),
    'aiModelCatalogue'=>[
        'default'=>'studio', 'standard'=>'brief',
        'models'=>[
            'studio'=>$flags,
            'brief'=>['images'=>false, 'image_analysis'=>false, 'web_search'=>false] + $flags,
            'archive'=>['enabled'=>false] + $flags,
            'image-only'=>['text'=>false] + $flags,
        ],
        'aliases'=>['old'=>'studio'],
    ],
];
$platform = ['version'=>2,'shared'=>$shared,'deployment'=>['webhookUrl'=>'https://example.invalid/fixture/'],
    'bots'=>[
        'a'=>['botName'=>'Alpha','botApiToken'=>'11:example','allowedAiModels'=>['studio','brief']],
        'b'=>['botName'=>'Beta','botApiToken'=>'22:example','allowedAiModels'=>['brief'],'aiDefaultModel'=>'brief'],
    ]];
$a = PlatformConfig::forBot($platform,'a');
$b = PlatformConfig::forBot($platform,'b');
modelCheck(array_keys((new AiModelCatalogue($b))->choices()) === ['brief'], 'bot-specific selector');
modelCheck((new AiModelCatalogue([]))->select('gpt-6.1-sol') === ChatAiPolicy::ASTRA, 'legacy compatibility alias');
modelCheck((new AiModelCatalogue($a))->select('old') === 'studio', 'operator alias');
foreach (['unknown','archive','image-only'] as $model) modelReject(fn() => (new AiModelCatalogue($shared))->select($model));
modelReject(fn() => (new AiModelCatalogue($b))->select('old'));
$restricted = $platform;
$restricted['shared']['allowedAiModels'] = ['brief'];
$restricted['bots']['b']['allowedAiModels'] = null;
modelReject(fn()=>PlatformConfig::forBot($restricted,'b'));
modelReject(fn()=>new AiModelCatalogue(['aiDefaultModel'=>'archive'] + $shared));
ChatGPT::setOperationalPolicy(ChatAiPolicy::resolve($b, -12));
$request = (new ReflectionMethod(ChatGPT::class, 'applyModelPolicy'))->invoke(null,
    ['model'=>'brief', 'tools'=>[['type'=>'web_search'],['type'=>'function']]]);
modelCheck($request['tools'] === [['type'=>'function']], 'catalogue limits search even without legacy tier policy');
ChatGPT::setOperationalPolicy(null);
$platform['bots']['a']['aiModelCatalogue'] = [];
modelReject(fn()=>PlatformConfig::forBot($platform, 'a'));
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE m_bot_runtime_settings(bot_name TEXT,chat_id INTEGER,config_json TEXT,revision INTEGER DEFAULT 0,updated_by INTEGER,updated_at INTEGER,PRIMARY KEY(bot_name,chat_id));
    CREATE TABLE m_bot_runtime_settings_audit(bot_name TEXT,chat_id INTEGER,revision INTEGER,old_json TEXT,new_json TEXT,actor_id INTEGER,changed_at INTEGER,UNIQUE(bot_name,chat_id,revision));');
$ra = new RuntimePolicyRepository($pdo, 'm_', '@Alpha', $a);
$rb = new RuntimePolicyRepository($pdo, 'm_', '@Beta', $b);
$base = ['modules'=>['ai','question'],'features'=>ChatSettings::defaults(0,[]),'activation_required'=>false,
    'ai'=>['enabled'=>true,'model'=>'studio','web_search'=>true,'images'=>true,'image_analysis'=>true]];
modelCheck($ra->write(0,$base,72,0),'new model accepted');
modelReject(fn()=>$rb->write(0,$base,72,0));
$base['ai']['model'] = 'brief';
modelCheck($rb->write(0,$base,72,0) && $ra->write(-53,['ai'=>['model'=>'brief']],72,0),'independent overrides');
$a['runtimePolicies']=$ra->all();
$b['runtimePolicies']=$rb->all();
$limited = ChatAiPolicy::resolve($a,-53);
modelCheck($limited['enabled'] && !$limited['images'] && !$limited['image_analysis'] && !$limited['web_search'],
    'model capabilities limit policy flags without disabling text');
modelCheck(ChatAiPolicy::resolve($a,-54)['images'] && !ChatAiPolicy::resolve($b,-54)['images'], 'no cross-bot leak');
$bot = new Bot($a);
$bot->chatId = -53;
$ai = new class($bot) extends AiModule {
    public function __construct(Bot $bot) { $this->bot = $bot; }
};
modelCheck(!$bot->allowsProviderFallback() && $ai->getProviderClass('gemini') === ChatGPT::class, 'managed model pins provider');
ChatGPT::setOperationalPolicy(null);
$pdo->exec("UPDATE m_bot_runtime_settings SET config_json='{\"ai\":{\"model\":\"archive\"}}' WHERE bot_name='@Alpha' AND chat_id=-53");
modelReject(fn()=>$ra->get(-53));
modelCheck(!$ra->setModel(-53, 'studio', 72, 0) && $ra->setModel(-53, 'old', 72, 1)
    && $ra->get(-53)['settings']['ai']['model'] === 'studio', 'Repair retired model with optimistic lock');
echo "ai_model_catalogue=passed\n";
