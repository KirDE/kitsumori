<?php
declare(strict_types=1);

use kirde\KobametalBot\{Bot, ChatActions, IncomingMessage};
use kirde\KobametalBot\Modules\{AiModule, Module, QuestionModule};
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';

$bot = new class extends Bot {
    public array $sent = [];

    public function __construct()
    {
        $this->botName = '@QuestionFixture';
        $this->userId = 42;
        $this->chatActions = new ChatActions($this);
        $this->db = new Medoo(['type'=>'sqlite', 'database'=>':memory:', 'error'=>PDO::ERRMODE_EXCEPTION]);
        $this->db->pdo->exec('
            CREATE TABLE bot_chat_settings (bot_name TEXT, chat_id INTEGER, config_json TEXT, revision INTEGER);
            CREATE TABLE bot_ai_conversations (bot_name TEXT, chat_id INTEGER, conversation_id INTEGER, summary TEXT);
            CREATE TABLE bot_ai_user_memory (bot_name TEXT, chat_id INTEGER, user_id INTEGER, memory TEXT);
            CREATE TABLE bot_ai_dialogs (bot_name TEXT, chat_id INTEGER, conversation_id INTEGER, user_id INTEGER,
                message_id INTEGER, reply_to_message_id INTEGER, role TEXT, content TEXT);
        ');
        (new ReflectionProperty(Bot::class, 'config'))->setValue($this, [
            'memory'=>['enabled'=>false],
            'profiles'=>['default'=>[
                'modules'=>['ai', 'question'], 'features'=>[], 'activation_required'=>false,
                'legacy_reactions'=>true, 'passive_private'=>false,
                'mention_pattern'=>'Искорка', 'alias_pattern'=>'Светлячок',
            ]],
        ]);
    }

    public function getSettings($userId) { return []; }
    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string { return $key; }
    public function sendMessage($text, $param = []) { $this->sent[] = $text; return []; }
    public function log($text) {}
};

$ai = new class($bot) extends AiModule {
    public array $prompts = [];
    public function __construct(Bot $bot) { Module::__construct($bot); }
    public function queryStructured($prompt, ...$args): array
    {
        $this->prompts[] = $prompt;
        return ['reply'=>'Fixture answer', 'memory_action'=>'none', 'memory'=>''];
    }
};
(new ReflectionProperty(Bot::class, 'modules'))->setValue($bot, [new QuestionModule($bot), $ai]);

// Route both configured names through Bot::work without a reply anchor.
$questions = ['Искорка, объясни', 'Светлячок, объясни', '@QuestionFixture explain', '/q explain', '/question explain'];
$id = 0;
foreach ([-10=>null, -11=>true, -12=>false] as $chatId=>$setting) {
    $bot->chatId = $chatId;
    if ($setting !== null) {
        $bot->db->insert('bot_chat_settings', [
            'bot_name'=>$bot->botName, 'chat_id'=>$chatId, 'revision'=>1,
            'config_json'=>json_encode(['features'=>['ai_chat'=>$setting]], JSON_THROW_ON_ERROR),
        ]);
    }
    foreach ([...$questions, 'Обычная реплика'] as $text) {
        $bot->incomingMessage = new IncomingMessage($bot->botName, json_encode(['message'=>[
            'message_id'=>++$id, 'chat'=>['id'=>$chatId, 'type'=>'supergroup'],
            'from'=>['id'=>$bot->userId, 'is_bot'=>false], 'text'=>$text,
        ]], JSON_THROW_ON_ERROR));
        $bot->sent = $ai->prompts = [];
        $before = $bot->db->count('bot_ai_dialogs');
        $bot->work();

        $addressed = in_array($text, $questions, true);
        $allowed = $addressed && $setting !== false;
        $expected = $addressed ? [$allowed ? 'Fixture answer' : 'common.ai_chat_disabled'] : [];
        if ($bot->sent !== $expected || count($ai->prompts) !== (int)$allowed
            || (!$allowed && $bot->db->count('bot_ai_dialogs') !== $before)
            || ($allowed && !str_starts_with($text, '/') && !str_contains($ai->prompts[0], $text))) {
            throw new RuntimeException("Unexpected access in chat $chatId for $text: ".json_encode($bot->sent));
        }
    }
}
echo "Question access passed for default, enabled and disabled AI chat.\n";
