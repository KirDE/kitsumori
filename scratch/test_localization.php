<?php

declare(strict_types=1);

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\Localization;
use kirde\KobametalBot\Helpers\ChatSettingsRepository;
use kirde\KobametalBot\Helpers\BotGuardRepository;
use kirde\KobametalBot\Helpers\BotGuard;
use kirde\KobametalBot\Helpers\HistoryTools;
use kirde\KobametalBot\Modules\AiModule;
use kirde\KobametalBot\Modules\ChatSettingsModule;
use kirde\KobametalBot\Modules\TranslateModule;

require_once dirname(__DIR__) . '/vendor/autoload.php';
$count = 0;
function assertLocale(bool $ok, string $label): void {
    global $count;
    if (!$ok) { throw new RuntimeException('FAILED: ' . $label); }
    $count++;
}
function varsIn(string $pattern): array {
    preg_match_all('/\{([A-Za-z_][A-Za-z_0-9]*)\s*[,}]/', $pattern, $matches);
    $vars = array_values(array_unique($matches[1])); sort($vars); return $vars;
}
$base = dirname(__DIR__) . '/translations';
foreach (glob($base . '/ru/*.php') as $path) {
    $reference = require $path;
    foreach (Localization::LANGUAGES as $locale => $_name) {
        $catalogue = require $base . '/' . $locale . '/' . basename($path);
        assertLocale(array_keys($catalogue) === array_keys($reference), 'catalogue keys: ' . $locale . '/' . basename($path));
        foreach ($catalogue as $key => $pattern) {
            assertLocale(varsIn($pattern) === varsIn($reference[$key]), 'placeholder parity: ' . $locale . '/' . $key);
            assertLocale(MessageFormatter::create($locale, $pattern) !== null, 'valid ICU: ' . $locale . '/' . $key);
            $parameters = [];
            foreach (varsIn($pattern) as $var) {
                $parameters[$var] = in_array($var, ['count','bots','users','members','picks','hours','page','total','messages','cost'], true) ? 2 : '<sample>';
            }
            $keyName = basename($path, '.php') . '.' . $key;
            $rendered = Localization::text($keyName, $parameters, $locale);
            assertLocale(!str_contains($rendered, '{'), 'formatted ICU: ' . $locale . '/' . $key);
        }
    }
}
foreach ([1 => '1 бот', 2 => '2 бота', 5 => '5 ботов', 21 => '21 бот', 22 => '22 бота', 11 => '11 ботов'] as $n => $needle) {
    assertLocale(str_contains(Localization::text('moderation.count', ['count' => $n], 'ru'), $needle), 'Russian plural ' . $n);
}
assertLocale(Localization::text('moderation.count', ['count'=>1], 'en') === '1 bot banned', 'English singular');
assertLocale(Localization::text('moderation.count', ['count'=>2], 'es') === '2 bots bloqueados', 'Spanish plural');
assertLocale(Localization::text('settings.updated', [], 'en') === 'Settings updated.', 'English locale');
assertLocale(Localization::text('settings.updated', [], 'es') === 'Ajustes actualizados.', 'Spanish locale');
assertLocale(Localization::text('settings.updated', [], 'en') === 'Settings updated.', 'locale never leaks across requests');
assertLocale(Localization::text('settings.updated', [], '../es') === 'Настройки обновлены.', 'unknown locale falls back without path traversal');
assertLocale(Localization::html('game.secret', ['song'=>'<b>x & y</b>'], 'en') === 'Song selected: <b>&lt;b&gt;x &amp; y&lt;/b&gt;</b>', 'HTML parameters escaped once');
assertLocale(Localization::text('game.guessed', ['song'=>"BABYMETAL {song} O'Neil"], 'es') === "¡Correcto! BABYMETAL {song} O'Neil", 'parameter content is never translated or reinterpreted');

function localeDatabase(): PDO {
    $configPath = getenv('KOBA_CHAT_SETTINGS_MYSQL_TEST_CONFIG');
    $mysql = is_string($configPath) && $configPath !== '';
    if ($mysql) {
        $config = require $configPath;
        $pdo = new PDO('mysql:host=localhost;port=' . (int)($config['dbPort'] ?? 3306) . ';dbname=ingress_missions;charset=utf8mb4', $config['dbUser'], $config['dbPass']);
    } else { $pdo = new PDO('sqlite::memory:'); }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    foreach (['018_guest_bot_guard.sql','014_bot_guard.sql', '015_chat_settings.sql', '016_chat_locale.sql'] as $file) {
        $sql = str_replace('{{prefix}}', '', file_get_contents(dirname(__DIR__) . '/migrations/' . $file));
        if ($mysql) { $sql = str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $sql); }
        else {
            if ($file === '016_chat_locale.sql') { continue; }
            $sql = preg_replace('/^\s*KEY `[^\n]+\n/m', '', $sql);
            $sql = preg_replace('/,\s*\)/', ')', $sql);
            $sql = preg_replace('/ ENGINE=InnoDB[^;]*;/', ';', $sql);
        }
        $pdo->exec($sql);
    }
    return $pdo;
}
class LocaleBot extends Bot {
    public array $sent=[], $edits=[], $answers=[], $roles=[];
    public mixed $ai = null;
    public function __construct(PDO $pdo) {
        $this->db=(object)['pdo'=>$pdo]; $this->botName='@LocaleTest'; $this->chatId=-100001; $this->messageId=3;
        $config=['dbPrefix'=>'','superAdminIds'=>[800]];
        (new ReflectionProperty(Bot::class,'config'))->setValue($this,$config); $this->adminIds=[800];
    }
    public function checkMemberStatus($chatId,$userId,?array &$user=null) { return $this->roles[$chatId.':'.$userId] ?? 'member'; }
    public function chatSettingsCapabilities(int $chatId):array { return ['can_restrict'=>true]; }
    public function sendMessage($text,$params=[]) { $this->sent[]=[$text,$params]; }
    public function editMessageText($chat,$id,string $text,array $params=[]) { $this->edits[]=[$chat,$id,$text,$params]; }
    public function answerCallbackQuery($id,$text=null,$alert=false) { $this->answers[]=[$id,$text,$alert]; }
    public function sendChatAction($action='typing',$param=[]) {}
    public function log($text) {}
    public function getModule(string $name): ?\kirde\KobametalBot\Modules\Module { return $name==='ai' ? $this->ai : null; }
    public function deleteMessage($chatId,$messageId) {}
}
$pdo=localeDatabase(); $repository=new ChatSettingsRepository($pdo,'','@LocaleTest',[800]); $bot=new LocaleBot($pdo);
assertLocale($repository->get(-100001)['locale']==='ru', 'existing chat defaults to Russian');
assertLocale($repository->change(-100001,'media_youtube',false,800,0,100), 'existing switch still works');
assertLocale($repository->change(-100001,'locale','es',800,1,200), 'locale persisted');
$saved=$repository->get(-100001);
assertLocale($saved['locale']==='es' && !$saved['features']['media_youtube'] && $saved['active_since']['media_youtube']===100, 'language preserves flags and activation timestamps');
assertLocale((new ChatSettingsRepository($pdo,'','@LocaleTest',[800]))->get(-100001)['locale']==='es', 'language survives repository restart');
assertLocale($repository->get(-100002)['locale']==='ru', 'chat language isolation');
assertLocale((new ChatSettingsRepository($pdo,'','@OtherBot'))->get(-100001)['locale']==='ru', 'bot language isolation');
$audit=$pdo->query("SELECT old_value,new_value FROM bot_chat_settings_audit WHERE setting_key='locale'")->fetch(PDO::FETCH_ASSOC);
assertLocale($audit['old_value']==='ru' && $audit['new_value']==='es', 'string audit values survive database storage');
assertLocale(!$repository->change(-100001,'locale','en',800,1), 'stale locale update rejected');
foreach (['fr', '../en', true, ''] as $value) {
    try { $repository->change(-100001,'locale',$value,800,2); assertLocale(false,'unsupported locale rejected'); }
    catch (InvalidArgumentException) { assertLocale(true,'unsupported locale rejected'); }
}
try { $repository->change(-100001,'bot_guard','es',800,2); assertLocale(false,'string cannot become enabled feature'); }
catch (InvalidArgumentException) { assertLocale(true,'feature stays boolean'); }
$module=new ChatSettingsModule($bot);
function localeCallback(string $value,int $revision=2,int $actor=10,int $bound=-100001): array {
    $data="cs|{$bound}|{$revision}|locale|{$value}";
    return [$data,['id'=>'cb','from'=>['id'=>$actor], 'message'=>['message_id'=>40,'chat'=>['id'=>-100001]]]];
}
$module->handleCallback(...localeCallback('en'));
assertLocale($repository->get(-100001)['locale']==='es', 'non-admin cannot change locale');
$bot->roles['-100001:10']='administrator'; $module->handleCallback(...localeCallback('en'));
assertLocale($bot->chatLocale()==='en' && str_contains(end($bot->edits)[2], 'Current chat settings'), 'admin change immediately redraws panel in selected language');
assertLocale(end($bot->answers)[1]==='Settings updated.', 'save acknowledgement uses new language');
$module->handleCallback(...localeCallback('es'));
assertLocale($bot->chatLocale()==='en' && str_contains(end($bot->answers)[1], 'outdated'), 'old buttons cannot overwrite locale');
$bot->roles['-100001:10']='member'; $module->handleCallback(...localeCallback('es',3));
assertLocale($bot->chatLocale()==='en', 'role loss after panel opening takes effect');
$module->handleCallback(...localeCallback('es',3,800));
assertLocale($bot->chatLocale()==='es', 'configured superadmin can change language');
foreach (['de','../../en','en|0'] as $value) { $module->handleCallback(...localeCallback($value,4,800)); }
$module->handleCallback(...localeCallback('en',4,800,-100002));
assertLocale($repository->get(-100001)['revision']===4, 'forged locales and cross-chat callbacks do not change state');
$data='cs|-100001|4|language|0'; $module->handleCallback($data,['id'=>'cb','from'=>['id'=>800], 'message'=>['message_id'=>40,'chat'=>['id'=>-100001]]]);
$buttons=json_decode(end($bot->edits)[3]['reply_markup'],true)['inline_keyboard'];
assertLocale(count($buttons)===4 && str_contains($buttons[2][0]['text'],'Español'), 'language picker lists native names and back');
foreach ($buttons as $row) { assertLocale(strlen($row[0]['callback_data'])<=64,'language callbacks fit Telegram size limit'); }
$wallet=(new ReflectionClass(\kirde\KobametalBot\Modules\WalletModule::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(\kirde\KobametalBot\Modules\Module::class,'bot'))->setValue($wallet,$bot);
$displayType=new ReflectionMethod($wallet,'getDisplayType');
assertLocale($displayType->invoke($wallet,'text','')==='Mensajes','wallet transaction labels use chat language');
assertLocale($displayType->invoke($wallet,'unknown','REACTION_ROUNDING_ADJUSTMENT')==='Reacciones recibidas','rounding adjustment stays grouped with received reactions');
assertLocale($displayType->invoke($wallet,'unrecognized','')==='unrecognized','unknown machine transaction types preserved');
// Test missing-key fallback independently without weakening catalogue completeness checks.
$translatorProperty=new ReflectionProperty(Localization::class,'translator'); $savedTranslator=$translatorProperty->getValue();
$fallback=new \Symfony\Component\Translation\Translator('ru'); $fallback->setFallbackLocales(['ru']);
$fallback->addLoader('array',new \Symfony\Component\Translation\Loader\ArrayLoader());
$fallback->addResource('array',['only_ru'=>'Запасной текст'],'ru','test+intl-icu');
$translatorProperty->setValue(null,$fallback);
$errorLog=ini_get('error_log'); $fallbackLog=tempnam(sys_get_temp_dir(),'engine_locale_log_');ini_set('error_log',$fallbackLog);
try {
    assertLocale(Localization::text('test.only_ru',[],'es')==='Запасной текст','missing Spanish message uses Russian fallback');
    assertLocale(str_contains(file_get_contents($fallbackLog),'locale=es key=test.only_ru'),'missing-key diagnostic contains locale/key only');
} finally { $translatorProperty->setValue(null,$savedTranslator); ini_set('error_log',$errorLog);unlink($fallbackLog); }
// A background worker obtains the destination locale from persistent storage.
$ledger=new BotGuardRepository($pdo,'','@LocaleTest'); $ledger->ensureChat(-100001); $ledger->addNotice(-100001,'bot');
$notifications=[]; $guard=new BotGuard($ledger,function($method,$args)use(&$notifications){$notifications[]=[$method,$args];return ['ok'=>true];},99,$repository);
(new ReflectionMethod(BotGuard::class,'notify'))->invoke($guard,-100001,time());
assertLocale(str_contains($notifications[0][1]['text'],'Protección contra bots'), 'background notice uses destination chat Spanish');
assertLocale($notifications[0][1]['chat_id']===-100001, 'localized notification stays in destination chat');

// All conversational provider entry points share the policy without rewriting inputs.
class LocaleProvider {
    public static array $last=[];
    public static function query(...$args):string { self::$last=$args;return 'ok'; }
    public static function queryStructured(...$args):array { self::$last=$args;return ['reply'=>'ok']; }
    public static function uploadMedia(...$args):string { self::$last=$args;return 'ok'; }
    public static function uploadMediaStructured(...$args):array { self::$last=$args;return ['reply'=>'ok']; }
    public static function imageCreate(...$args):array { self::$last=$args;return []; }
    public static function imageEdit(...$args):array { self::$last=$args;return []; }
}
class LocaleAi extends AiModule {
    public function __construct(Bot $bot) { \kirde\KobametalBot\Modules\Module::__construct($bot); }
    public function getProviderClass(?string $forcedProvider=null):string { return LocaleProvider::class; }
}
$ai=new LocaleAi($bot);$bot->ai=$ai;
$user="Translate to English: Hola {name} <b>Другой</b>"; $fixed='Task-specific translation target: English. Keep protocol false unchanged.';
$ai->query($user,$fixed);
assertLocale(LocaleProvider::$last[0]===$user, 'plain user prompt remains unchanged');
assertLocale(str_starts_with(LocaleProvider::$last[1],$fixed) && str_contains(LocaleProvider::$last[1],'default response language is Spanish'), 'one task prompt plus destination language instruction');
assertLocale(str_contains(LocaleProvider::$last[1],'honor an explicit user request') && str_contains(LocaleProvider::$last[1],'machine-readable protocol markers unchanged'), 'explicit target and protocol exceptions documented to model');
$history=(new ReflectionClass(HistoryTools::class))->newInstanceWithoutConstructor();
$ai->queryWithHistory($user,$fixed,$history);
assertLocale(str_contains(LocaleProvider::$last[1],'Spanish') && LocaleProvider::$last[3]===$history, 'history tools path receives locale without changing tools');
$schema=['type'=>'object'];$ai->queryStructured($user,$fixed,$schema,'schema',null,null,$history);
assertLocale(str_contains(LocaleProvider::$last[1],'Spanish') && LocaleProvider::$last[2]===$schema, 'structured schema stays unchanged');
$ai->uploadMedia('bytes','image/jpeg','photo.jpg',$user,$fixed);
assertLocale(LocaleProvider::$last[3]===$user && str_contains(LocaleProvider::$last[4],'Spanish'),'media analysis has language policy and unchanged bytes/input');
$ai->uploadMediaStructured('bytes','image/jpeg','photo.jpg',$user,$fixed,$schema,'schema',null,$history);
assertLocale(LocaleProvider::$last[3]===$user && str_contains(LocaleProvider::$last[4],'Spanish') && LocaleProvider::$last[5]===$schema,'structured media analysis preserves protocol');
$bot->chatId=-100002;$ai->query($user,$fixed);
assertLocale(str_contains(LocaleProvider::$last[1],'default response language is Russian'),'next destination does not inherit previous language');
$ai->imageCreate('A Japanese concert poster');assertLocale(LocaleProvider::$last===['A Japanese concert poster'],'image generation prompt untouched');
$ai->imageEdit(['image'],'Keep Japanese lettering');assertLocale(LocaleProvider::$last===[['image'],'Keep Japanese lettering'],'image editing prompt untouched');
$bot->chatId=-100001;
$translation=new TranslateModule($bot);
$incoming=new IncomingMessage('test',json_encode(['message'=>['message_id'=>3,'from'=>['id'=>800],'chat'=>['id'=>-100001],'text'=>'/t','reply_to_message'=>['message_id'=>2,'text'=>'Source remains unchanged']]]));
$translation->handle($incoming,[]);
assertLocale(str_contains(LocaleProvider::$last[1],'into Spanish') && LocaleProvider::$last[0]==='Source remains unchanged','translation default follows chat without modifying source');
$translation->handle($incoming,['English']);
assertLocale(str_contains(LocaleProvider::$last[1],'into English'),'explicit translation target preserved');
echo 'localization_checks=' . $count . " status=passed\n";
