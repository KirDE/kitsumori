<?php
declare(strict_types=1);

use kirde\KobametalBot\{Bot, IncomingMessage};
use kirde\KobametalBot\Helpers\MemoryResearch;
use kirde\KobametalBot\Modules\QuestionModule;
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';

$bot = new class extends Bot {
    public array $sent = [];
    public int $memoryCalls = 0;
    public function __construct()
    {
        $this->botName = '@Fixture';
        $this->botApiToken = '999:fixture';
        $this->adminIds = [7];
        $this->db = new Medoo(['type'=>'sqlite','database'=>':memory:', 'error'=>PDO::ERRMODE_EXCEPTION]);
        $this->db->query('CREATE TABLE bot_ai_user_memory (bot_name TEXT, chat_id INTEGER, user_id INTEGER, memory TEXT)');
        $this->db->query('CREATE TABLE bot_ai_dialogs (bot_name TEXT, chat_id INTEGER, conversation_id INTEGER,
            user_id INTEGER, message_id INTEGER, reply_to_message_id INTEGER, role TEXT, content TEXT)');
        $this->db->query('CREATE TABLE bot_ai_conversations (bot_name TEXT, chat_id INTEGER, conversation_id INTEGER)');
        $this->db->insert('bot_ai_user_memory', ['bot_name'=>$this->botName, 'chat_id'=>-10, 'user_id'=>7, 'memory'=>'remembered']);
    }
    public function aiAccessAllowed(): bool { return true; }
    public function getSettings($userId) { return []; }
    public function chatFeatureEnabled(string $feature, int|string|null $chatId = null): bool { return true; }
    public function chatAiPolicy(int|string|null $chatId = null): array { return ['active'=>true, 'enabled'=>true]; }
    public function memoryResearch(int|string $chatId): ?MemoryResearch { $this->memoryCalls++; return null; }
    public function sendMessage($text, $param = []) {
        $this->sent[] = $text;
        return ['ok'=>true, 'result'=>['message_id'=>$param['reply_to_message_id']+1]];
    }
};
$module = new QuestionModule($bot);
foreach (['memory', 'forget everything', 'forget a b', 'forget'] as $index => $command) {
    $id = 10 + $index * 2;
    $message = ['chat'=>['id'=>-10], 'from'=>['id'=>7], 'message_id'=>$id, 'text'=>'/q '.$command];
    if ($index) $message['reply_to_message'] = ['message_id'=>$id-1, 'from'=>['id'=>999]];
    $module->handle(new IncomingMessage($bot->botName, json_encode(['message'=>$message])), explode(' ', $command));
    $remaining = $bot->db->count('bot_ai_user_memory');
    if ($remaining !== ($command === 'forget' ? 0 : 1)) throw new RuntimeException('Incorrect forget scope');
}
if ($bot->memoryCalls !== 2 || !str_contains($bot->sent[0], 'remembered')
    || !str_contains($bot->sent[1], '/q forget') || $bot->sent[1] !== $bot->sent[2]) {
    throw new RuntimeException('Invalid arguments must show syntax without touching layered memory');
}
$rows = $bot->db->select('bot_ai_dialogs', '*', ['ORDER'=>['message_id'=>'ASC']]);
if (count($rows)!==8 || $bot->db->count('bot_ai_conversations')!==1) throw new RuntimeException('Broken reply chain');
foreach ($rows as $i=>$row) {
    if ((int)$row['conversation_id'] !== 10 || (int)$row['message_id'] !== 10+$i
        || $row['role'] !== ($i%2 ? 'assistant' : 'user')) throw new RuntimeException('Wrong service anchor');
}
echo "Memory service reply chain passed.\n";
