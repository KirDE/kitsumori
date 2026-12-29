<?php
declare(strict_types=1);

foreach (['Helpers/StringsHelper.php', 'Helpers/QuestionMedia.php', 'Helpers/SocialContextRetriever.php',
    'Helpers/HistoryTools.php', 'Helpers/ResponseToolRunner.php', 'Bot.php', 'IncomingMessage.php',
    'ChatGPT.php', 'Modules/Module.php', 'Modules/AiModule.php', 'Modules/ChatModule.php'] as $file) {
    require_once __DIR__ . '/../' . $file;
}

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\ChatGPT;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Modules\AiModule;
use kirde\KobametalBot\Modules\ChatModule;
use kirde\KobametalBot\Modules\Module;

function check(bool $ok, string $name): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $name); }
    echo 'PASS: ' . $name . "\n";
}

// Intercept the actual provider boundary; no network or Telegram calls.
class ChatHistoryTransport extends ChatGPT {
    public static array $requests = [];
    public static bool $count = false;
    public static bool $fail = false;
    public static bool $membership = false;
    public static function call($url, $data, int $timeoutSeconds = 0) {
        self::$requests[] = $data;
        if (self::$fail) { return ['error' => 'transport unavailable']; }
        if (self::$membership) {
            if (count(self::$requests) === 1) return ['output'=>[['type'=>'function_call','call_id'=>'resolve-member','name'=>'resolve_participant','arguments'=>json_encode(['query'=>'фаблеляндия'])]]];
            if (($data['tool_choice']['name'] ?? '') === 'count_membership_events') return ['output'=>[['type'=>'function_call','call_id'=>'member-count','name'=>'count_membership_events','arguments'=>json_encode(['participant_id'=>'7'])]]];
            if (count(self::$requests) > 2) {
                $outputs = array_values(array_filter($data['input'],static fn($i)=>($i['type']??'')==='function_call_output'));
                $result = json_decode(end($outputs)['output'],true);
                check($result['complete'] && $result['join_count']===3, 'actual /c pipeline counts three service events, not textual mentions');
            }
            return ['output'=>[['type'=>'message','role'=>'assistant','content'=>[['type'=>'output_text','text'=>'Verified membership count']]]]];
        }
        if (self::$count && count(self::$requests) === 1) {
            return ['output' => [
                ['type' => 'reasoning', 'encrypted_content' => 'opaque'],
                ['type' => 'function_call', 'call_id' => 'count1', 'name' => 'count_mentions', 'arguments' => json_encode([
                    'phrase' => 'джо джо', 'match_mode' => 'phrase', 'author_id' => '7',
                    'date_from' => 'today', 'date_to' => 'tomorrow'
                ])]
            ]];
        }
        if (self::$count) {
            $outputs = array_values(array_filter($data['input'], static fn(array $item): bool => ($item['type'] ?? '') === 'function_call_output'));
            $result = json_decode($outputs[0]['output'] ?? '{}', true);
            check(($outputs[0]['call_id'] ?? null) === 'count1' && ($result['message_count'] ?? null) === 2 &&
                ($result['occurrence_count'] ?? null) === 3 && $result['complete'], 'actual /c loop returns scoped exact archive count with matching call ID');
        }
        return ['output' => [['type' => 'message', 'role' => 'assistant', 'content' => [
            ['type' => 'output_text', 'text' => '**Verified** [source](https://t.me/c/1/2)']
        ]]]];
    }
}

class ChatHistoryAi extends AiModule {
    public function __construct(Bot $bot) { Module::__construct($bot); }
    public function getProviderClass(?string $forcedProvider = null): string {
        check($forcedProvider === self::CHATGPT, '/c selects the OpenAI history-capable provider');
        return ChatHistoryTransport::class;
    }
}

class ChatHistoryBot extends Bot {
    public array $sent = [];
    public array $deleted = [];
    public bool $allowed = true;
    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string { return $key; }
    public ChatHistoryAi $ai;
    public function __construct(object $db) {
        $this->db = $db; $this->botName = '@default'; $this->chatId = -1001; $this->messageId = 20;
        (new ReflectionProperty(Bot::class,'config'))->setValue($this,['timezone'=>'UTC','memory'=>['enabled'=>false]]);
        $this->ai = new ChatHistoryAi($this);
    }
    public function getDbPrefix(): string { return 'test_'; }
    public function getModule(string $name): ?Module { return $name === 'ai' ? $this->ai : null; }
    public function getSettings($id) { return ['c' => (int)$this->allowed]; }
    public function checkPermissions($function, $userId = null) { return false; }
    public function sendChatAction($action = 'typing', $param = []) { return true; }
    public function sendMessage($text, $param = []) { $this->sent[] = [$text, $param]; return ['ok'=>true]; }
    public function deleteMessage($chatId, $messageId) { $this->deleted[] = [$chatId, $messageId]; }
    public function log($text) {}
}

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->sqliteCreateFunction('LOWER', static fn(?string $text): string => mb_strtolower($text ?? ''));
$pdo->exec('CREATE TABLE test_bot_messages (bot_name TEXT, chat_id TEXT, message_id INTEGER, user_id TEXT, type TEXT, message TEXT, date TEXT, reply_to_message_id INTEGER, raw TEXT)');
require_once __DIR__.'/fixtures/message_edits.php';
createMessageEditsFixture($pdo,'test_');
$pdo->exec('CREATE TABLE test_bot_users (bot_name TEXT, user_id TEXT, user_username TEXT, user_first_name TEXT, user_last_name TEXT)');
$pdo->exec('CREATE TABLE test_bot_chat_settings (bot_name TEXT, chat_id TEXT, config_json TEXT, revision INTEGER)');
$pdo->prepare('INSERT INTO test_bot_chat_settings VALUES (?,?,?,?)')->execute(['@default', '-1001', '{"timezone":"Asia/Tokyo"}', 1]);
$pdo->exec('CREATE TABLE test_bot_ai_dialogs (bot_name TEXT, chat_id TEXT, message_id INTEGER, user_id TEXT, role TEXT, content TEXT, created_at TEXT, reply_to_message_id INTEGER)');
$insert = $pdo->prepare('INSERT INTO test_bot_messages VALUES (?,?,?,?,?,?,?,?,?)');
foreach ([
    ['@default', '-1001', 1, '7', 'джо джо'],
    ['@default', '-1001', 2, '7', 'Джо Джо, джо джо!'],
    ['@default', '-1001', 3, '8', 'джо джо'],
    ['@default', '-1002', 4, '7', 'джо джо'],
    ['@other', '-1001', 5, '7', 'джо джо'],
    ['@default', '-1001', 20, '7', 'джо джо'],
    ['@default', '-1001', 21, '7', 'джо джо'],
] as [$botName, $chat, $id, $author, $text]) {
    $insert->execute([$botName, $chat, $id, $author, 'text', $text, '2026-10-23 22:00:00', null, null]);
}
$db = new class($pdo) {
    public int $archiveReads = 0;
    public function __construct(public PDO $pdo) {}
    public function query(string $sql, array $params): PDOStatement {
        check(str_starts_with($sql, 'SET STATEMENT max_statement_time=4 FOR SELECT '), 'archive executor is read-only');
        $this->archiveReads++;
        $statement = $this->pdo->prepare(substr($sql, strlen('SET STATEMENT max_statement_time=4 FOR ')));
        $statement->execute($params);
        return $statement;
    }
};

$bot = new ChatHistoryBot($db);
$module = new ChatModule($bot);
$message = new IncomingMessage('default', json_encode(['message' => [
    'message_id' => 20, 'date' => 1792785600, 'chat' => ['id' => -1001],
    'from' => ['id' => 7, 'username' => 'tester', 'first_name' => 'Test'], 'text' => '/c Count history'
]]));
$oldDir = getcwd();
$runDir = sys_get_temp_dir() . '/koba-c-test-' . bin2hex(random_bytes(5));
mkdir($runDir); mkdir($runDir . '/logs'); chdir($runDir);
try {
    ChatHistoryTransport::$count = true;
    $module->handle($message, ['Сколько раз я написал джо джо сегодня?']);
    $first = ChatHistoryTransport::$requests[0];
    check(count(ChatHistoryTransport::$requests) === 2 && $db->archiveReads > 0, '/c can request evidence and receive a final plain-text answer');
    check($first['model'] === 'gpt-6.3-astra' && !isset($first['text']['format']), '/c preserves its text model without /q memory schema');
    check(count($first['tools']) === count(\kirde\KobametalBot\Helpers\HistoryTools::definitions()) + 1 && $first['tools'][0]['type'] === 'web_search' && !$first['parallel_tool_calls'], 'all archive/media/research tools and web search share the bounded loop');
    $prompt = $first['input'][0]['content'][0]['text'];
    check(str_contains($prompt, '"id":7') && str_contains($prompt, '2026-10-24 05:00:00 +09:00 (Asia/Tokyo)'), 'first-person identity and chat-local question time reach the model');
    check(!str_contains($first['instructions'], 'Ты одна из участниц') && str_contains($bot->sent[0][0], '**Verified**'), '/c keeps its non-Koba persona and Markdown output');

    ChatHistoryTransport::$requests = []; ChatHistoryTransport::$count = false;
    $reads = $db->archiveReads;
    $module->handle($message, ['2 + 2?']);
    check(count(ChatHistoryTransport::$requests) === 1 && $db->archiveReads === $reads, 'ordinary /c uses one model call and no eager archive retrieval');

    $message->data['message']['reply_to_message'] = ['message_id' => 9, 'text' => 'Quoted prompt'];
    ChatHistoryTransport::$requests = [];
    $module->handle($message, []);
    check(str_contains(ChatHistoryTransport::$requests[0]['input'][0]['content'][0]['text'], 'Quoted prompt') &&
        end($bot->sent)[1]['reply_to_message_id'] === 9 && $bot->deleted === [[-1001, 20]], 'reply-only /c preserves original reply target and command deletion');
    ChatHistoryTransport::$requests = [];
    $module->handle($message, ['Explain']);
    check(str_contains(ChatHistoryTransport::$requests[0]['input'][0]['content'][0]['text'], "Context:\nQuoted prompt\n\nQuery:\nExplain"), 'explicit /c prompt retains direct reply context');

    $pdo->exec("INSERT INTO test_bot_users VALUES('@default','7','fablelyandia','別名','')");
    foreach ([10,11,12] as $eventId) $insert->execute(['@default','-1001',$eventId,'8','new_chat_members',json_encode([['id'=>7,'first_name'=>'Historical name']]),'2026-10-23 22:00:00',null,null]);
    ChatHistoryTransport::$requests=[]; ChatHistoryTransport::$membership=true;
    $module->handle($message,['Сколько раз фаблеляндия входила в чат?']);
    check(count(ChatHistoryTransport::$requests)===4 && ChatHistoryTransport::$requests[2]['tool_choice']['name']==='count_membership_events','actual /c configures shared membership intent and rejects premature final before event count');
    ChatHistoryTransport::$membership=false;

    ChatHistoryTransport::$requests = []; $bot->allowed = false;
    $module->handle($message, ['Blocked']);
    check(ChatHistoryTransport::$requests === [], '/c access controls remain enforced');
    $bot->allowed = true; ChatHistoryTransport::$fail = true;
    $module->handle($message, ['Search history']);
    check(end($bot->sent)[0] === 'common.model_failed' && $bot->deleted === [[-1001, 20]],
        'provider failure keeps the command and hides raw details');
    check($module->getCommands() === ['/chat', '/c'], '/chat alias uses the same handler');
} finally {
    chdir($oldDir);
    foreach (glob($runDir . '/logs/*') as $file) { unlink($file); }
    rmdir($runDir . '/logs'); rmdir($runDir);
}
