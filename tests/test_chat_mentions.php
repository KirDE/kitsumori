<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, ChatActions, IncomingMessage};
use kirde\KobametalBot\Modules\{AiModule, ChatSettingsModule, Module, QuestionModule};
use Medoo\Medoo;

require dirname(__DIR__) . '/vendor/autoload.php';

function verifyMention(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

final class MentionAi extends AiModule
{
    public function __construct(Bot $bot) { Module::__construct($bot); }
    public function queryStructured($prompt, ...$args): array
    {
        $this->bot->requests++;
        return ['reply' => 'Answer', 'memory_action' => 'none', 'memory' => ''];
    }
}

final class MentionBot extends Bot
{
    public int $requests = 0;
    public array $sent = [], $edits = [], $answers = [];

    public function __construct(string $file, string $name, bool $legacy)
    {
        parent::__construct([
            'storageBotName' => 'stored_' . $name, 'botName' => $name, 'botApiToken' => '510:fixture',
            'dbPrefix' => '', 'memory' => ['enabled' => false],
            'profiles' => ['default' => [
                'modules' => ['ai', 'question', 'chat_settings'], 'features' => ['ai_chat' => true],
                'legacy_reactions' => $legacy, 'passive_private' => false, 'activation_required' => true,
                'mention_pattern' => 'Starlight', 'alias_pattern' => 'Sun|FirstFixture', 'translations' => [],
            ]],
        ], new Medoo(['type' => 'sqlite', 'database' => $file, 'error' => PDO::ERRMODE_EXCEPTION]));
        $this->chatActions = new ChatActions($this);
        (new ReflectionProperty(Bot::class, 'modules'))->setValue($this, [
            new MentionAi($this), new QuestionModule($this), new ChatSettingsModule($this),
        ]);
    }

    public function input(int $chat, string $text, int $actor = 31, bool $caption = false): void
    {
        static $id = 0;
        $this->chatId = $chat;
        $this->userId = $actor;
        $this->messageId = ++$id;
        $this->sent = [];
        $this->requests = 0;
        $this->incomingMessage = new IncomingMessage($this->telegramUsername(), json_encode(['message' => [
            'chat' => ['id' => $chat, 'type' => $chat < 0 ? 'supergroup' : 'private'],
            'from' => ['id' => $actor, 'is_bot' => false], 'message_id' => $id,
            ($caption ? 'caption' : 'text') => $text,
        ]], JSON_THROW_ON_ERROR));
        $this->work();
    }

    public function press(string $data, int $actor = 31): void
    {
        $this->getModule('chat_settings')->handleCallback($data, [
            'id' => 'tap', 'from' => ['id' => $actor], 'message' => ['message_id' => 80, 'chat' => ['id' => $this->chatId]],
        ]);
    }

    public function expect(int $chat, string $text, int $count, bool $caption = false): void
    {
        $this->input($chat, $text, 31, $caption);
        verifyMention($this->requests === $count && array_column($this->sent, 0) === array_fill(0, $count, 'Answer'),
            "unexpected answer count for $text in $chat");
    }

    public function sendMessage($text, $params = [])
    {
        $this->sent[] = [$text, $params];
        return ['ok' => true, 'result' => ['message_id' => 0, 'ephemeral_message_id' => 100]];
    }
    public function editPanelText(int $chatId, array $target, string $text, string $keyboard): mixed
    {
        $this->edits[] = [$text, $keyboard];
        return ['ok' => true];
    }
    public function answerCallbackQuery($id, $text = null, $showAlert = false) { $this->answers[] = $text; }
    public function getSettings($id) { return ['q' => 1]; }
    public function getSetting($key) { return false; }
    public function checkMemberStatus($chatId, $userId, ?array &$user = null) { return $userId === 31 ? 'administrator' : 'member'; }
    public function chatSettingsCapabilities(int $chatId): array { return ['can_restrict' => false, 'can_delete' => false]; }
    public function log($text) {}
    protected function send($url, $postString, $retries = 0) { throw new RuntimeException('Unexpected Telegram call'); }
}

$file = tempnam(sys_get_temp_dir(), 'chat-mentions-');
try {
    $a = new MentionBot($file, 'FirstFixture', true);
    $a->db->pdo->exec('
        CREATE TABLE bot_chat_settings (bot_name, chat_id INTEGER, config_json, revision INTEGER DEFAULT 0,
            updated_by, updated_at, PRIMARY KEY(bot_name, chat_id));
        CREATE TABLE bot_chat_settings_audit (bot_name, chat_id INTEGER, revision, setting_key, old_value, new_value, actor_id, changed_at);
        CREATE TABLE bot_ai_conversations (bot_name, chat_id, conversation_id, summary);
        CREATE TABLE bot_ai_user_memory (bot_name, chat_id, user_id, memory);
        CREATE TABLE bot_ai_dialogs (bot_name, chat_id, conversation_id, user_id, message_id, reply_to_message_id, role, content);
    ');
    $a->expect(-71, 'Starlight', 1);
    $a->expect(-71, 'Sun and @FirstFixture', 1);
    $a->input(-71, '/chatsettings');
    verifyMention(str_contains($a->sent[0][1]['reply_markup'], 'cs|-71|0|mentions|0'), 'settings panel entry');
    $a->press('cs|-71|0|mentions|0');
    verifyMention(str_contains($a->edits[0][0], 'Starlight') && str_contains($a->edits[0][0], 'Sun')
        && str_contains($a->edits[0][1], '@FirstFixture'), 'effective profile and username visible');
    $a->press('cs|-71|0|mentions_username|0');
    $a->expect(-71, '@FirstFixture', 0);
    $a->expect(-71, 'FirstFixture', 1);
    $a->input(-71, '/chatsettings mentions names Луна, Nova Prime, A.B, луна');
    verifyMention(str_contains($a->sent[0][0], 'Луна, Nova Prime, A.B'), 'custom names shown');
    $a->input(-72, '/chatsettings mentions names off');
    unset($a);
    gc_collect_cycles();

    $a = new MentionBot($file, 'FirstFixture', true);
    $b = new MentionBot($file, 'SecondFixture', false);
    $a->expect(-71, 'ЛУНА, Nova Prime and A.B', 1);
    $a->expect(-71, 'Nova Prime', 1, true);
    $a->expect(-71, 'полулуна, Nova, AxB, @Луна, @FirstFixture, Sun, Starlight', 0);
    $a->expect(-72, 'Луна, Sun, Starlight, @FirstFixture_extra', 0);
    $a->expect(-72, '@FirstFixture', 1);
    $b->expect(-71, 'Луна, @FirstFixture_extra', 0);
    $b->expect(-71, 'Sun and @SecondFixture', 1);
    $b->input(-71, '/chatsettings mentions names Луна');
    $b->expect(-71, 'Луна', 1);

    $repo = $a->chatSettingsRepository();
    $revision = $repo->get(-71)['revision'];
    $a->input(-71, '/chatsettings mentions reset', 32);
    $a->press("cs|-71|$revision|mentions_reset|0", 32);
    $a->press('cs|-71|0|mentions_reset|0');
    $a->press("cs|-72|$revision|mentions_reset|0");
    foreach (['.*', '@FirstFixture', 'One,,Two', str_repeat('x', 49)] as $invalid) {
        $a->input(-71, '/chatsettings mentions names ' . $invalid);
    }
    verifyMention($repo->get(-71)['revision'] === $revision && $a->db->count('bot_chat_settings_audit') === 4,
        'denied, stale, forged and invalid changes are never applied');
    $a->press("cs|-71|$revision|mentions_enabled|0");
    $a->expect(-71, 'Луна and @FirstFixture', 0);
    $a->expect(-71, '/q Луна', 1);
    $a->expect(-71, '/question@FirstFixture Луна', 1);
    $a->expect(-71, '/q@OtherFixture Луна', 0);
    $a->press('cs|-71|' . $repo->get(-71)['revision'] . '|mentions_reset|0');
    verifyMention(!isset($repo->get(-71)['config']['mentions']), 'reset must return to inheriting profile defaults');
    $a->expect(-71, 'Луна', 0);
    $a->expect(-71, 'Sun', 1);
    $a->expect(-71, '@FirstFixture', 1);
    $a->expect(-72, 'Sun', 0);
    $b->expect(-71, 'Луна', 1);

    $repo->change(-71, 'ai_chat', false, 31, $repo->get(-71)['revision']);
    $a->input(-71, '/chatsettings mentions on');
    $a->input(-71, 'Sun @FirstFixture');
    verifyMention(!$a->requests && array_column($a->sent, 0) === [$a->t('common.ai_chat_disabled')], 'disabled AI chat');
    $a->input(31, 'Sun');
    verifyMention(!$a->requests && array_column($a->sent, 0) === [$a->t('activation.activation_required')], 'private activation');
} finally {
    unset($repo, $a, $b);
    gc_collect_cycles();
    unlink($file);
}
echo "Chat mention triggers passed.\n";
