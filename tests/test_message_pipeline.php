<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, IncomingMessage, TelegramApiClient};
use kirde\KobametalBot\Modules\{AiModule, ChatSettingsModule, CodeModule, Module, QuestionModule};
use Medoo\Medoo;

require dirname(__DIR__) . '/vendor/autoload.php';

function expectPipeline(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

final class PipelineAi extends AiModule
{
    public function __construct(Bot $bot) { Module::__construct($bot); }
    public function preProcess(IncomingMessage $message): void { $this->bot->events[] = 'preprocess'; }
    public function shouldHandle(IncomingMessage $message): bool
    {
        $this->bot->events[] = 'passive';
        return false;
    }

    public function queryStructured($prompt, ...$args): array
    {
        $this->bot->events[] = 'model';
        return $this->bot->skip
            ? ['reply' => '[SKIP]', 'memory_action' => 'replace', 'memory' => 'must not be saved']
            : ['reply' => 'Synthetic answer', 'memory_action' => 'none', 'memory' => ''];
    }
}

final class PipelineBot extends Bot
{
    public array $events = [], $sent = [], $logs = [];
    public bool $skip = false;

    public function deliver(array $update): void
    {
        $this->events = $this->sent = $this->logs = [];
        $this->processUpdate(new IncomingMessage($this->telegramUsername(), json_encode($update, JSON_THROW_ON_ERROR)));
    }

    public function log($text) { $this->logs[] = $text; }
    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string { return $key; }
    public function getSettings($id) { return ['q' => 1]; }
    public function getSetting($key) { return false; }
    public function processPendingDeletions(): void { $this->events[] = 'cleanup'; }
    public function scheduleMessageCleanup(int $chat, int $message, int $due): void { $this->events[] = 'schedule'; }
    public function chatRestriction($reply = true): bool { $this->events[] = 'combo'; return true; }
    public function chatSettingsCapabilities(int $chatId): array { return ['can_restrict' => false, 'can_delete' => false]; }
    public function sendMessage($text, $param = [])
    {
        $this->events[] = 'send';
        $this->sent[] = [$text, $param];
        if (isset($param['ephemeral_message_parameters'])) {
            return ['ok' => true, 'result' => ['message_id' => 0, 'ephemeral_message_id' => 101]];
        }
        return ['ok' => true, 'result' => ['message_id' => 1000 + (int)$this->messageId]];
    }

    protected function blockedBySpam(array $message, bool $edited): bool
    {
        $this->events[] = $edited ? 'moderate-edit' : 'moderate';
        return ($message['text'] ?? null) === 'blocked';
    }

    public function register()
    {
        $this->events[] = 'register';
        if ($this->incomingMessage->type !== 'callback_query') {
            $table = $this->incomingMessage->type === 'edited_message' ? 'bot_message_edits' : 'bot_messages';
            expectPipeline($this->db->has($table, [
                'bot_name' => $this->botName, 'chat_id' => $this->chatId, 'message_id' => $this->messageId,
            ]), 'registration ran before persistence');
        }
    }

    public function registerModules()
    {
        $this->events[] = 'modules';
        (new ReflectionProperty(Bot::class, 'modules'))->setValue($this, [
            new PipelineAi($this), new QuestionModule($this), new CodeModule($this), new ChatSettingsModule($this),
        ]);
    }
}

$db = new Medoo(['type' => 'sqlite', 'database' => ':memory:', 'error' => PDO::ERRMODE_EXCEPTION]);
$db->pdo->exec('
    CREATE TABLE bot_messages (bot_name, chat_id INTEGER, message_id INTEGER, user_id, type, message, sender_tag,
        media_group_id, reply_to_message_id, PRIMARY KEY(bot_name, chat_id, message_id));
    CREATE TABLE bot_message_edits (id INTEGER PRIMARY KEY, bot_name, chat_id INTEGER, message_id INTEGER, user_id,
        original_message, edited_message, edit_date);
    CREATE TABLE bot_state (bot_name, state, value, PRIMARY KEY(bot_name, state));
    CREATE TABLE bot_users (bot_name, user_id, user_first_name, user_last_name, user_username);
    CREATE TABLE bot_chat_settings (bot_name, chat_id, config_json, revision);
    CREATE TABLE bot_ai_conversations (bot_name, chat_id, conversation_id, summary);
    CREATE TABLE bot_ai_user_memory (bot_name, chat_id, user_id, memory);
    CREATE TABLE bot_ai_dialogs (bot_name, chat_id INTEGER, conversation_id, user_id, message_id INTEGER, reply_to_message_id, role, content);
');
$httpCalls = 0;
$factory = static function (string $name, int $id) use ($db, &$httpCalls): PipelineBot {
    $config = [
        'storageBotName' => 'stored_' . $name, 'botName' => $name, 'botApiToken' => $id . ':fixture',
        'dbPrefix' => '', 'superAdminIds' => [41], 'memory' => ['enabled' => false],
        'profiles' => ['default' => [
            'modules' => ['ai', 'question', 'code', 'chat_settings'], 'features' => ['ai_chat' => true],
            'activation_required' => true, 'passive_private' => false, 'legacy_reactions' => true,
            'alias_pattern' => 'Orbit', 'mention_pattern' => 'Orbit', 'translations' => [],
        ]],
    ];
    $telegram = new TelegramApiClient($config, static function () use (&$httpCalls): never {
        $httpCalls++;
        throw new RuntimeException('Unexpected network request');
    });
    return new PipelineBot($config, $db, $telegram);
};
$a = $factory('FirstFixture', 710);
$b = $factory('SecondFixture', 720);
expectPipeline(!$a->events && !$b->logs && !isset($a->incomingMessage) && !$a->sent
    && $db->pdo->query('SELECT total_changes()')->fetchColumn() === 0, 'construction produced side effects');
$b->sendOutbound(-62, 'scheduled');
expectPipeline($b->sent === [['scheduled', ['chatId' => -62]]] && !isset($b->incomingMessage), 'outbound needs no update');

$message = static fn(int $id, string $text) => [
    'message_id' => $id, 'text' => $text, 'from' => ['id' => 41, 'is_bot' => false],
    'entities' => str_starts_with($text, '/')
        ? [['type' => 'bot_command', 'offset' => 0, 'length' => strlen(explode(' ', $text)[0])]] : [],
    'chat' => ['id' => -61, 'type' => 'supergroup'],
];
$a->deliver(['message' => $message(1, 'blocked')]);
expectPipeline($a->events === ['moderate'] && !$db->count('bot_messages'), 'blocked update reached downstream hooks');

$command = ['message' => $message(2, '/q Orbit explain')];
foreach ([$a, $b] as $bot) {
    $bot->deliver($command);
    expectPipeline($bot->events === ['moderate','register','modules','cleanup','combo','preprocess','model','send','passive']
        && count($bot->sent) === 1, 'one command, no second alias reply or passive answer');
    $bot->deliver($command);
    expectPipeline($bot->events === ['moderate'] && !$bot->sent, 'duplicate repeated module side effects');
}
expectPipeline($db->count('bot_messages') === 2, 'one archive row per bot');

$a->deliver(['message' => [
    'message_id' => 7, 'chat' => ['id'=>-61, 'type'=>'supergroup'], 'from' => ['id'=>41, 'is_bot'=>false],
    'community_chat_joined' => ['community'=>['id'=>901, 'name'=>'Example Community']],
]]);
expectPipeline(in_array('preprocess', $a->events, true) && !in_array('passive', $a->events, true),
    'community join should stop after preprocessing like an ordinary join');

$a->deliver(['message' => $message(3, '/q@SecondFixture Orbit explain')]);
expectPipeline($a->events === ['moderate','register','modules','cleanup'], 'foreign command reached hooks');
$a->deliver(['edited_message' => $message(3, 'changed')]);
expectPipeline($a->events === ['moderate-edit','register','modules','cleanup','preprocess','passive'], 'real edit stage order');
$a->deliver(['edited_message' => $message(3, 'changed')]);
expectPipeline(!$a->events && $db->count('bot_message_edits') === 1, 'unchanged edit repeated moderation or history');
$a->deliver(['edited_message' => $message(3, 'blocked')]);
expectPipeline($a->events === ['moderate-edit'] && $db->count('bot_message_edits') === 1, 'blocked edit persisted');
$a->deliver(['edited_message' => $message(3, '/q Orbit changed')]);
expectPipeline($a->events === ['moderate-edit'] && $db->count('bot_message_edits') === 2, 'edited command executed');

$dialogCount = $db->count('bot_ai_dialogs');
$a->skip = true;
$a->deliver(['message' => $message(4, 'Hi everyone') + ['reply_to_message' => [
    'message_id' => 1002, 'from' => ['id' => 710, 'is_bot' => true], 'text' => 'Synthetic answer',
]]]);
expectPipeline(in_array('model', $a->events, true) && !$a->sent && $db->count('bot_ai_dialogs') === $dialogCount
    && !$db->count('bot_ai_user_memory'), 'unaddressed reply published or changed memory');
$a->skip = false;

$private = ['chat' => ['id' => 41, 'type' => 'private']];
$a->deliver(['message' => $private + $message(5, '/q Hi')]);
expectPipeline(array_column($a->sent, 0) === ['activation.activation_required'] && !in_array('model', $a->events, true),
    'private question bypassed activation');
$a->deliver(['message' => $private + $message(6, '/code demo-activation-value')]);
expectPipeline($db->get('bot_messages', 'message', ['message_id' => 6]) === '[activation command redacted]'
    && !str_contains(json_encode($a->logs), 'demo-activation-value'), 'activation text leaked into history or logs');
$panel = ['update_id' => 900, 'message' => $message(0, '/chatsettings') + ['ephemeral_message_id' => 79]];
foreach ([$a, $b] as $bot) {
    $bot->deliver($panel);
    expectPipeline($bot->events === ['moderate','modules','send'] && isset($bot->sent[0][1]['ephemeral_message_parameters'])
        && !$db->has('bot_messages', ['message_id' => 0]), 'admin command escaped private route');
    $bot->deliver($panel);
    expectPipeline($bot->events === ['moderate'], 'duplicate admin command sent again');
}
$a->deliver(['future_event' => ['text' => 'untrusted payload']]);
expectPipeline(!$a->events && !$a->sent && $a->logs === ['telegram_update=unsupported type=future_event']
    && $a->chatId === null && $a->userId === null && $httpCalls === 0, 'unsupported event leaked payload or stale identity');
echo "Message pipeline tests passed.\n";
