<?php

declare(strict_types=1);
use kirde\KobametalBot\{Bot, IncomingMessage, TelegramApiClient};
use kirde\KobametalBot\Helpers\{CommandMenuContext, LanguageCatalogue, Localization, PlatformConfig, PlatformSettingsEditor};
use kirde\KobametalBot\Modules\{ChatSettingsModule, QuestionModule};
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';
putenv('BOT_PLATFORM_CONFIG_FILE='.sys_get_temp_dir().'/missing-'.bin2hex(random_bytes(6)));
$missingLog = tempnam(sys_get_temp_dir(), 'language-');
ini_set('error_log', $missingLog);
register_shutdown_function(static fn() => unlink($missingLog));

function languageCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

function languageReject(callable $fn, string $test): void
{
    try { $fn(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException($test);
}

final class CatalogueFixture extends Bot
{
    public array $messages = [], $edits = [], $answers = [];

    public function __construct(array $config, Medoo $db)
    {
        parent::__construct($config,$db);
        $this->chatId = -10;
        $this->messageId = 1;
    }

    public function panel(string $action, string $value, int $revision = 0): void
    {
        (new ChatSettingsModule($this))->handleCallback("cs|-10|$revision|$action|$value", [
            'id'=>'cb','from'=>['id'=>7],'message'=>['message_id'=>41,'chat'=>['id'=>-10]],
        ]);
    }

    public function memoryCommand(string $command): string
    {
        $message = ['chat'=>['id'=>-10], 'from'=>['id'=>7], 'message_id'=>++$this->messageId, 'text'=>'/q '.$command];
        (new QuestionModule($this))->handle(new IncomingMessage($this->botName,json_encode(['message'=>$message])),explode(' ',$command));
        return end($this->messages);
    }

    public function sendMessage($text, $params = []) { $this->messages[] = $text; }
    public function editMessageText($chat,$id,string $text,array $params=[]) { $this->edits[] = $params; }
    public function answerCallbackQuery($id,$text=null,$alert=false) { $this->answers[] = $text; }
    public function chatSettingsCapabilities(int $chatId): array { return []; }
    public function aiAccessAllowed(): bool { return true; }
    public function getSettings($userId) { return []; }
    public function chatFeatureEnabled(string $feature, int|string|null $chatId = null): bool { return true; }
    public function chatAiPolicy(int|string|null $chatId = null): array { return ['active'=>true, 'enabled'=>true]; }
    public function log($text) {}
}

$platform = [
    'version'=>2, 'shared'=>['dbPrefix'=>'','runtimeRoot'=>sys_get_temp_dir(), 'superAdminIds'=>[7], 'memory'=>['enabled'=>false],
        'localization'=>['enabled'=>['en','de'],'default'=>'en','fallbacks'=>['es','en']]],
    'deployment'=>['webhookUrl'=>'https://example.invalid/fixture/'],
    'translations'=>[
        'de'=>[
            '_meta'=>['name'=>'Deutsch','english'=>'German'],
            'settings'=>['updated'=>'Gespeichert.'],
            'help'=>['help'=>'Hilfe anzeigen'],
            'memory'=>['saved'=>'Gespeichert: {memory}', 'empty'=>'Keine Einträge.', 'cleared'=>'Gelöscht.'],
        ],
        'en'=>['probe'=>['key'=>'English {name}']],
        'es'=>['probe'=>['key'=>'Español {name}']],
    ],
    'profiles'=>['default'=>['features'=>[], 'activation_required'=>false, 'modules'=>['help','chat_settings']]],
    'bots'=>[
        'a'=>['botName'=>'one','botApiToken'=>'token-a','webhookSecret'=>'hook-a'],
        'b'=>['botName'=>'two','botApiToken'=>'token-b','webhookSecret'=>'hook-b',
            'localization'=>['enabled'=>['es','de'],'default'=>'es','fallbacks'=>['en','ru']]],
    ],
];
PlatformSettingsEditor::validate($platform);
foreach ([
    ['translations','de','_meta','name','<b>Deutsch</b>'],
    ['translations','de','_meta','english',"German\ncommand"],
    ['bots','a','localization','default','xx'],
    ['bots','a','localization',null],
    ['bots','b','localization','enabled',['de','de']],
    ['shared','localization','fallbacks',['unknown']],
] as $edit) {
    $value = array_pop($edit);
    languageReject(fn() => PlatformSettingsEditor::patch($platform,[['path'=>$edit,'value'=>$value]]),
        'Invalid catalogue metadata or policy accepted');
}
languageReject(fn()=>new LanguageCatalogue(['translationCatalogues'=>['../de'=>$platform['translations']['de']]]),
    'Locale codes must not be paths');

$db = new Medoo(['type'=>'sqlite','database'=>':memory:', 'error'=>PDO::ERRMODE_EXCEPTION]);
$db->pdo->exec("CREATE TABLE bot_chat_settings (bot_name TEXT,chat_id INTEGER,config_json TEXT,revision INTEGER DEFAULT 0,
    updated_by INTEGER,updated_at INTEGER,PRIMARY KEY(bot_name,chat_id));
    CREATE TABLE bot_chat_settings_audit (bot_name TEXT,chat_id INTEGER,revision INTEGER,setting_key TEXT,
    old_value TEXT,new_value TEXT,actor_id INTEGER,changed_at INTEGER);
    CREATE TABLE bot_ai_user_memory (bot_name TEXT,chat_id INTEGER,user_id INTEGER,memory TEXT);");
$a = PlatformConfig::forBot($platform,'a');
$b = PlatformConfig::forBot($platform,'b');
$first = new CatalogueFixture($a,$db);
$other = new CatalogueFixture($b,$db);
languageCheck($first->chatLocale()==='en' && $other->chatLocale()==='es', 'Effective bot defaults are isolated');
$first->panel('language','0');
$keyboard = json_decode(end($first->edits)['reply_markup'],true)['inline_keyboard'];
languageCheck(count($keyboard)===3 && $keyboard[1][0]['text']==='Deutsch'
    && $keyboard[1][0]['callback_data']==='cs|-10|0|locale|de', 'Language picker follows enabled languages in order');
$first->panel('locale','es');
languageCheck(!$first->chatSettingsRepository()->get(-10)['revision'],'Disabled language cannot be forged via callback');
languageReject(fn()=>$other->chatSettingsRepository()->change(-10,'locale','en',7,0),'Disabled language persisted');
$first->panel('locale','de');
languageCheck(end($first->answers)==='Gespeichert.' && $other->chatLocale()==='es','Save acknowledgement uses the new catalogue');
$first = new CatalogueFixture($a,$db);
languageCheck($first->chatLocale()==='de' && $first->chatLocale(-11)==='en','Chat-level language survives a restart');
$other->panel('locale','de');
$param = ['name'=>'<i>&</i>'];
languageCheck($first->th('probe.key',$param)==='Español &lt;i&gt;&amp;&lt;/i&gt;'
    && $other->th('probe.key',$param)==='English &lt;i&gt;&amp;&lt;/i&gt;'
    && $first->t('probe.key',$param)==='Español <i>&</i>','Bot-specific missing-key order and safe HTML');
$diagnostics = file_get_contents($missingLog);
languageCheck(str_contains($diagnostics,'locale=de key=probe.key') && !str_contains($diagnostics, '<i>'),
    'Missing translations log the key without user input');
languageCheck(str_contains(Localization::responseInstruction('de',$first->languages()),'German'), 'Model language name');
$disabled = new CatalogueFixture(array_replace($a,['localization'=>['enabled'=>['en']]]),$db);
languageCheck($disabled->chatLocale()==='en' && $first->chatLocale()==='de','Disabling a saved language preserves its setting');
$menu = new CommandMenuContext($a,null,new TelegramApiClient($a),['type'=>'default'],'de');
languageCheck($menu->chatLocale()==='de' && $menu->t('settings.updated')==='Gespeichert.','Menu uses the same catalogue');
languageReject(fn()=>new CommandMenuContext($a,null,new TelegramApiClient($a),['type'=>'default'],'es'),
    'Disabled menu language accepted');

foreach ([['@one',-10,7], ['@two',-10,7], ['@one',-11,7], ['@one',-10,8]] as [$name,$chat,$user]) {
    $db->insert('bot_ai_user_memory',['bot_name'=>$name,'chat_id'=>$chat,'user_id'=>$user,'memory'=>'<tag> & {memory}']);
}
languageCheck($first->memoryCommand('memory')==='Gespeichert: &lt;tag&gt; &amp; {memory}', 'Memory is an escaped ICU parameter');
languageCheck(str_contains($first->memoryCommand('forget invalid'),'Para eliminar')
    && str_contains($other->memoryCommand('forget invalid'),'To delete'),'Invalid IDs use localized usage instructions');
languageCheck(str_contains($other->memoryCommand('forget '.str_repeat('f',64)),'no entry')
    && $db->count('bot_ai_user_memory')===4,'A missing ID cannot delete personal data');
languageCheck($first->memoryCommand('forget')==='Gelöscht.' && $db->count('bot_ai_user_memory')===3
    && $first->memoryCommand('memory')==='Keine Einträge.', 'Deletion remains scoped by bot, chat and owner');
echo "language_catalogue=passed\n";
