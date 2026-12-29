<?php
declare(strict_types=1);

use kirde\KobametalBot\{Bot, IncomingMessage};
use kirde\KobametalBot\Modules\{AiModule, EvaModule, InstagramModule, MemeModule, SpotifyModule};
use Medoo\Medoo;

require dirname(__DIR__) . '/vendor/autoload.php';

function callbackCheck(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

final class CallbackAi extends AiModule
{
    public array $prompts = [];
    public function __construct() {}
    public function query($prompt, $fixedPrompt = '', ?string $forcedProvider = null, ?string $model = null)
    {
        $this->prompts[] = $prompt;
        return json_encode(['panel1' => $prompt, 'panel2' => 'second', 'panel4' => 'last']);
    }
}

final class CallbackMeme extends MemeModule
{
    public array $drawings = [];
    protected function renderAndSendMeme(string $p1, string $p2, string $p3, string $p4): void
    {
        $this->drawings[] = [$this->bot->chatId, $this->bot->messageId, $p1, $p2, $p3, $p4];
    }
}

final class CallbackBot extends Bot
{
    public const OWNER = 4000000000000000;
    public CallbackAi $ai;
    public CallbackMeme $meme;
    public array $buttons = [], $edits = [], $answers = [];

    public function __construct(Medoo $db, string $name)
    {
        $this->db = $db;
        $this->botName = $name;
        $this->chatId = -101;
        $this->messageId = 11;
        $this->ai = new CallbackAi();
        $this->meme = new CallbackMeme($this);
        (new ReflectionProperty(Bot::class, 'modules'))->setValue($this, [
            $this->ai, $this->meme, new EvaModule($this), new InstagramModule($this), new SpotifyModule($this),
        ]);
    }

    public function preview(string $prompt, int $chat = -101, array $topic = []): array
    {
        $this->chatId = $chat;
        $this->messageId = 11;
        $this->incomingMessage = new IncomingMessage('fixture', json_encode(['message' => $topic + [
            'message_id' => 11, 'from' => ['id' => self::OWNER], 'chat' => ['id' => $chat], 'text' => '/meme ' . $prompt,
        ]]));
        $this->meme->handle($this->incomingMessage, [$prompt]);
        return $this->buttons;
    }

    public function click(string $data, ?string $notice = null, bool $alert = false, int $chat = -101,
        int $user = self::OWNER, array $message = []): void
    {
        $this->answers = [];
        $this->chatId = $chat;
        $this->messageId = 99;
        $query = ['id' => 'tap', 'data' => $data, 'from' => ['id' => $user], 'message' => $message + [
            'message_id' => 99, 'chat' => ['id' => $chat], 'reply_to_message' => ['message_id' => 11],
        ]];
        $this->incomingMessage = new IncomingMessage('fixture', json_encode(['callback_query' => $query]));
        $this->processCallbackQuery();
        callbackCheck($this->answers === [['tap', $notice, $alert]], "Expected exactly one answer for $data");
    }

    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string { return $key; }
    public function aiAccessAllowed(): bool { return true; }
    public function themeProfile(int|string|null $chatId = null): array { return []; }
    public function chatAiPolicy(int|string|null $chatId = null): array { return ['images' => true]; }
    public function downloadSourceAllowed(?array $message = null, int|string|null $chatId = null): bool
    {
        callbackCheck(count($this->answers) === 1, 'Acknowledge retries before starting downloads');
        return false;
    }
    protected function send($url, $postString, $retries = 0)
    {
        callbackCheck($url === '/answerCallbackQuery', 'Unexpected Telegram method');
        $this->answers[] = [$postString['callback_query_id'], $postString['text'] ?? null, $postString['show_alert']];
    }
    public function sendMessage($text, $params = [])
    {
        $keyboard = json_decode($params['reply_markup'], true)['inline_keyboard'];
        $this->buttons = array_column(array_merge(...$keyboard), 'callback_data');
        callbackCheck(count($this->buttons) === 3 && max(array_map('strlen', $this->buttons)) <= 64,
            'Each preview has three buttons within Telegram limits');
    }
    public function editMessageText($chatId, $messageId, string $text, array $params = []) { $this->edits[] = $text; }
    public function deleteMessage($chatId, $messageId) {}
}

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE bot_state (bot_name TEXT, state TEXT, value TEXT, PRIMARY KEY (bot_name, state));
    CREATE TABLE bot_users (bot_name TEXT, user_id INTEGER, user_first_name TEXT, user_last_name TEXT, user_username TEXT);
    CREATE TABLE bot_edited_message_actions (action_hash TEXT PRIMARY KEY, bot_name TEXT, chat_id INTEGER,
        message_id INTEGER, action_type TEXT, payload TEXT)');
$db = new Medoo(['type' => 'sqlite', 'pdo' => $pdo]);
$bot = new CallbackBot($db, 'first');
$other = new CallbackBot($db, 'second');

$claim = new ReflectionMethod(Bot::class, 'claimEditedMessageAction');
$legacy = hash('sha256', json_encode(['action' => 'message', 'target_chat_id' => '-101',
    'source_message_id' => '11', 'reply_to_message_id' => '', 'payload' => 'legacy']));
$db->insert('bot_edited_message_actions', ['bot_name' => 'first', 'action_hash' => $legacy]);
foreach ([$bot, $other] as $instance) {
    (new ReflectionProperty(Bot::class, 'processingEditedMessage'))->setValue($instance, true);
    callbackCheck($claim->invoke($instance, 'message', 'same') && !$claim->invoke($instance, 'message', 'same'),
        'Each bot can answer the same edit once');
    callbackCheck($claim->invoke($instance, 'message', 'legacy') === ($instance === $other),
        'Old reservations still belong only to their original bot');
    (new ReflectionProperty(Bot::class, 'processingEditedMessage'))->setValue($instance, false);
}

$bot->click('unrecognized');
$bot->click('cs|unknown');
$bot->click('retry_insta');
$bot->click('retry_spotify');
$bot->click('eva_top_noop');
$bot->click('eva_top|1', 'eva.page_failed', true, message: ['message_id' => 0]);
$bot->click('eva_top|1', 'eva.unavailable', true);
$bot->setState('eva_picks_-101', json_encode([42 => ['2026-01-01']]));
$bot->click('eva_top|0', 'common.page');

$old = 'meme_pending_v2_1000000000-0123456789abcdef_' . CallbackBot::OWNER . '_-101_0';
$bot->setState($old, 'stale');
$other->setState($old, 'untouched');
$first = $bot->preview('first');
callbackCheck(!$bot->getState($old) && $other->getState($old) === 'untouched', 'Prune only this bot’s stale drafts');
$second = $bot->preview('second');
$third = $bot->preview('third', -102);
$topic = ['is_topic_message' => true, 'message_thread_id' => 17];
$fourth = $bot->preview('fourth', -101, $topic);
callbackCheck($first !== $second, 'Each preview has independent buttons');

$bot->click($first[0], 'meme.owner_only', true, user: 88);
$bot->click($first[0], 'meme.expired', true, chat: -102);
$bot->click($fourth[0], 'meme.expired', true);
$other->click($first[0], 'meme.expired', true);
$bot->click('meme_ai_gen|' . CallbackBot::OWNER, 'meme.expired', true);
$bot->click('meme_ai_gen|' . CallbackBot::OWNER . '|1000000000-0123456789abcdef', 'meme.too_old', true);
$bot->click($first[0]);
$bot->click($first[0], 'meme.expired', true);
callbackCheck($bot->meme->drawings === [[-101, 11, 'first', 'second', '', 'last']],
    'Only the chosen draft was drawn, once, in its original chat');
$bot->click($second[2]);
callbackCheck(end($bot->edits) === 'meme.cancelled', 'Cancel the chosen draft');
$bot->click($second[0], 'meme.expired', true);
$bot->click($fourth[1], message: $topic);
$replacement = $bot->buttons;
callbackCheck(end($bot->ai->prompts) === 'fourth' && $replacement !== $fourth, 'Regenerate only the selected prompt');
$bot->click($fourth[0], 'meme.expired', true, message: $topic);
$bot->click($replacement[0], message: $topic);
$bot->click($third[0], chat: -102);
callbackCheck(array_column($bot->meme->drawings, 2) === ['first', 'fourth', 'third'],
    'Regeneration and cancellation preserve other previews');
callbackCheck($db->count('bot_state', ['bot_name' => 'first']) === 1, 'Consumed drafts leave only the Eva record');
echo "PASS callback routing, draft isolation and edited-message deduplication\n";
