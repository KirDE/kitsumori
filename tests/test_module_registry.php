<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, IncomingMessage};
use kirde\KobametalBot\Helpers\{AntiSpam, BotProfile, ChatSettings, ModuleRegistry, RuntimePolicy};
use kirde\KobametalBot\Modules\{Module, SpamModule};
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';

function registryCheck(bool $ok, string $test): void
{
    if (!$ok) { throw new RuntimeException($test); }
}

function registryReject(callable $fn, string $test): void
{
    try { $fn(); }
    catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Unexpectedly accepted '.$test);
}

// One implementation and one code-owned definition are sufficient to add the capability.
final class SampleModule extends Module
{
    public function getDescription(): string { return 'Fixture help'; }
    public function handle(IncomingMessage $message, array $params): void
    {
        if ($this->bot->chatFeatureEnabled('fixture_enabled')) {
            $this->bot->sendMessage('Fixture command', ['reply_markup'=>json_encode([
                'inline_keyboard'=>[[['text'=>'Check', 'callback_data'=>'fixture|check']]],
            ])]);
        }
    }

    public function handleCallback(string $callbackData, array $callbackQuery): bool
    {
        // Even a handler accepting everything must never see another module's buttons.
        $this->bot->answerCallbackQuery($callbackQuery['id'], 'Fixture answer');
        return true;
    }
}

$sample = [
    'class'=>SampleModule::class, 'commands'=>['/fixture'], 'requires'=>['help'], 'callbacks'=>['fixture|'],
    'updates'=>['fixture_event'],
    'features'=>['fixture_enabled'=>['default'=>true, 'legacy'=>false]],
];
$oldFeatures = ChatSettings::defaults(0, []);
$definitions = ModuleRegistry::DEFINITIONS + ['sample'=>$sample];
foreach ([
    'missing prerequisite'=>['requires'=>['absent']], 'cycle'=>['requires'=>['sample']],
    'command collision'=>['commands'=>['/q']], 'feature collision'=>['features'=>['ai_chat'=>['default'=>true]]],
    'reserved control'=>['features'=>['locale'=>['default'=>true]]],
    'callback collision'=>['callbacks'=>['cs|']], 'narrow prefix'=>['callbacks'=>['sp|undo|']],
    'broad prefix'=>['callbacks'=>['retry_']], 'core prefix'=>['callbacks'=>['long_response|']],
    'unowned recovery route'=>['inactiveCallbacks'=>['sp|undo|']],
] as $label=>$change) {
    registryReject(fn()=>new ModuleRegistry(['sample'=>$change+$sample]+$definitions), $label);
}
$cycle = $definitions;
$cycle['help']['requires'] = ['sample'];
registryReject(fn()=>new ModuleRegistry($cycle), 'cross-module cycle');

$registry = new ModuleRegistry($definitions);
// Isolate the fixture in this test process. Runtime configuration has no installation hook.
(new ReflectionProperty(ModuleRegistry::class, 'installed'))->setValue(null, $registry);
foreach ([['sample'], ['help','help'], ['unregistered'], [SampleModule::class], ['../sample.php']] as $invalid) {
    registryReject(fn()=>RuntimePolicy::validate(['modules'=>$invalid]), 'invalid module selection');
}
registryCheck($registry->updates(['help','sample'])===['fixture_event'] && !$registry->updates(['help','wallet']),
    'Update ownership follows the selection');
$profile = BotProfile::resolve(['profiles'=>['default'=>['features'=>['media_spotify'=>false], 'modules'=>['help']]]]);
registryCheck($profile['modules']===['help','instagram','spotify'] && !$profile['features']['media_spotify'],
    'Implicit shared modules preserve explicit profile switches');
$base = [
    'modules'=>['help','chat_settings'], 'features'=>$oldFeatures, 'activation_required'=>false,
    'ai'=>['enabled'=>false, 'model'=>'gpt-6-luna', 'web_search'=>false, 'images'=>false, 'image_analysis'=>false],
];
registryCheck(RuntimePolicy::forChat(['runtimePolicies'=>[0=>$base]], -77)['runtimeSettings']['features']['fixture_enabled']===false,
    'Old complete policies can safely omit the new feature');

final class RegistryBot extends Bot
{
    public array $sent = [], $answers = [];
    public function register() {}
    public function getSettings($id) { return []; }
    public function processPendingDeletions(): void {}
    public function antiSpamService(): ?AntiSpam { return null; }
    public function log($text) {}
    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string { return $key; }
    public function chatSettingsCapabilities(int $chatId): array { return ['can_restrict'=>true, 'can_delete'=>true]; }
    public function sendMessage($text, $params = []) { $this->sent[] = [$text,$params]; }
    public function editMessageText($chatId, $messageId, string $text, array $params = []) {}
    public function answerCallbackQuery($id, $text = null, $alert = false) { $this->answers[] = [$id,$text]; }

    public function deliver(int $id, string $text, bool $button = false): void
    {
        $this->sent = $this->answers = [];
        $message = ['message_id'=>$id,'chat'=>['id'=>-77,'type'=>'supergroup'],'from'=>['id'=>72]];
        $input = $button
            ? ['callback_query'=>['id'=>'tap','from'=>['id'=>72],'message'=>$message,'data'=>$text]]
            : ['message'=>$message+['text'=>$text]];
        $this->processUpdate(new IncomingMessage($this->telegramUsername(), json_encode($input, JSON_THROW_ON_ERROR)));
        if ($button) { registryCheck(count($this->answers)===1, 'Expected one callback answer'); }
    }
}

$db = new Medoo(['type'=>'sqlite','database'=>':memory:']);
$db->pdo->exec('CREATE TABLE bot_messages (bot_name TEXT, chat_id INTEGER, message_id INTEGER, user_id INTEGER,
    type TEXT, message TEXT, sender_tag TEXT, media_group_id TEXT, reply_to_message_id INTEGER,
    PRIMARY KEY(bot_name,chat_id,message_id));
    CREATE TABLE bot_chat_settings (bot_name TEXT, chat_id INTEGER, config_json TEXT, revision INTEGER DEFAULT 0,
    updated_by INTEGER, updated_at INTEGER, PRIMARY KEY(bot_name,chat_id));
    CREATE TABLE bot_chat_settings_audit (bot_name TEXT, chat_id INTEGER, revision INTEGER, setting_key TEXT,
    old_value TEXT, new_value TEXT, actor_id INTEGER, changed_at INTEGER)');
$config = ['botApiToken'=>'fixture', 'dbPrefix'=>'', 'superAdminIds'=>[72],
    'profiles'=>['default'=>['modules'=>[], 'features'=>[], 'legacy_reactions'=>false]]];
$enabled = $base;
$enabled['features'] = ChatSettings::defaults(0, []);
$enabled['modules'][] = 'sample';
$first = new RegistryBot($config + ['botName'=>'FixtureA', 'runtimePolicies'=>[0=>$enabled]], $db);
$second = new RegistryBot($config + ['botName'=>'FixtureB', 'runtimePolicies'=>[0=>$base]], $db);
foreach ([$first, $second] as $bot) {
    $active = $bot === $first;
    $bot->deliver(1, '/help');
    registryCheck(str_contains($bot->sent[0][0], '/fixture')===$active
        && str_contains($bot->sent[0][0], 'Fixture help')===$active, 'Help uses active commands only');
    registryCheck(!$bot->getModule('instagram') && !$bot->getModule('spotify'), 'Explicit policy overrides shared defaults');
    $bot->deliver(2, '/chatsettings');
    $switch = 'cs|-77|0|fixture_enabled|0';
    registryCheck(str_contains($bot->sent[0][1]['reply_markup'], $switch)===$active, 'Settings show active features');
    $bot->deliver(3, '/fixture');
    registryCheck(($bot->sent[0][0] ?? '')===($active ? 'Fixture command' : ''), 'Command routing follows activation');
    if ($active) {
        $data = json_decode($bot->sent[0][1]['reply_markup'],true)['inline_keyboard'][0][0]['callback_data'];
    }
    $bot->deliver(4, $data, true);
    registryCheck($bot->answers===[['tap',$active ? 'Fixture answer' : null]], 'Single owner or stale button acknowledgement');
    $bot->deliver(5, $switch, true);
    registryCheck($bot->answers===[['tap',$active ? 'settings.updated' : 'settings.unknown']], 'Only installed features can change');
    $bot->deliver(6, '/fixture');
    registryCheck(!$bot->sent, 'Chat opt-out governs active module');
    $bot->deliver(7, 'unowned', true);
    registryCheck($bot->answers===[['tap',null]], 'Unknown buttons stay out of handlers');
    $bot->deliver(8, 'long_response|invalid', true);
    registryCheck($bot->answers===[['tap','common.invalid_page']], 'Core pagination handler retained');
    registryCheck(!$registry->inactiveCallback($bot,'spam','sp|-77|list|0')
        && $registry->inactiveCallback($bot,'spam','sp|undo|fixture') instanceof SpamModule, 'Only undo can recover without Spam');
}
registryCheck($db->count('bot_chat_settings_audit')===1 && $db->get('bot_chat_settings_audit','bot_name')==='@FixtureA',
    'The other bot cannot alter the saved switch');
echo "module_registry=passed\n";
