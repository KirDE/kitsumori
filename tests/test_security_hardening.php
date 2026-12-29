<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/vendor/autoload.php';

use kirde\KobametalBot\{Bot, IncomingMessage};
use kirde\KobametalBot\Helpers\{AiMemory, ImageOrder, LoginThrottle, PublicEntrypoints, QuestionMedia, StringsHelper};
use kirde\KobametalBot\Modules\{AiModule, GameModule, ImageModule, InstagramModule, MemeModule, Module, PsychoModule,
    QuestionModule, SettingsModule, SummaryModule, WalletModule};
use Medoo\Medoo;

function secure(bool $ok, string $label): void
{
    if (!$ok) { throw new RuntimeException('FAILED: ' . $label); }
    echo "PASS: $label\n";
}

/** Runs the MySQL statements of the wallet on SQLite. */
final class FixturePdo extends PDO
{
    #[ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        $query = str_replace(' FOR UPDATE', '', $query);
        return parent::prepare(preg_replace('/DATE_SUB\(NOW\(\), INTERVAL (\d+) MINUTE\)/', "datetime('now','-$1 minutes')", $query));
    }
}

final class FixtureAi extends AiModule
{
    public array $queries = [];
    public array $instructions = [];
    public int $images = 0;
    public array $result = ['error' => 'Internal error encountered'];
    public ?Closure $during = null;
    public function __construct(Bot $bot) { Module::__construct($bot); }
    public function query($prompt, $fixedPrompt = '', ?string $forcedProvider = null, ?string $model = null)
    {
        $this->queries[] = $prompt;
        $this->instructions[] = $fixedPrompt;
        return 'answer';
    }
    public function imageCreate($prompt = '', ?string $forcedProvider = null)
    {
        $this->images++;
        if ($this->during) { ($this->during)(); }
        return $this->result;
    }
}

final class FixtureBot extends Bot
{
    public array $requests = [], $members = [], $logs = [];
    public bool $activated = true;
    public array $policy = ['active' => true, 'enabled' => true, 'images' => true, 'image_analysis' => true, 'image_access_granted' => true];
    public array $fixtureModules = [];

    public function __construct()
    {
        $this->botName = '@Fixture';
        $this->botApiToken = '1:fixture';
        $this->urlBase = 'http://127.0.0.1:9/bot1:fixture';
        $this->chatId = -100;
        $this->userId = 10;
        $this->messageId = 1;
        $pdo = new FixturePdo('sqlite::memory:');
        $pdo->exec("CREATE TABLE bot_messages(bot_name,chat_id INT,user_id INT,message_id INT,reply_to_message_id INT,type,message,date);
            CREATE TABLE bot_users(bot_name,user_id INT,user_username COLLATE NOCASE,user_first_name,user_last_name);
            CREATE TABLE bot_token_ledger(id INTEGER PRIMARY KEY,bot_name,chat_id INT,user_id INT,amount_milli INT,reason,ref_type,ref_id INT,idem_key BLOB UNIQUE,meta);
            CREATE TABLE bot_wallets(bot_name,chat_id INT,user_id INT,balance_milli INT,reserved_milli INT DEFAULT 0);
            CREATE TABLE bot_message_reactions(bot_name,chat_id INT,message_id INT,message_user_id INT,actor_type,actor_id INT,reaction_key,reaction_json,awarded_milli INT,created_at DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE bot_reaction_events(event_key UNIQUE,update_id INT,bot_name,chat_id INT,message_id INT,recipient_user_id INT,actor_type,actor_id INT,reaction_key,action,amount_milli INT,created_at DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE bot_ai_user_memory(bot_name,chat_id INT,user_id INT,memory);
            CREATE TABLE bot_state(bot_name,state,value);");
        $this->db = new Medoo(['type' => 'sqlite', 'pdo' => $pdo]);
        $this->fixtureModules = ['ai' => new FixtureAi($this), 'wallet' => new WalletModule($this)];
        $this->incoming('/fixture');
    }

    public function incoming(string $text, int $messageId = 1, array $extra = []): IncomingMessage
    {
        $this->messageId = $messageId;
        return $this->incomingMessage = new IncomingMessage('fixture', json_encode(['message' => $extra + [
            'message_id' => $messageId, 'from' => ['id' => $this->userId], 'chat' => ['id' => $this->chatId, 'type' => 'supergroup'],
            'text' => $text,
        ]], JSON_THROW_ON_ERROR));
    }

    public function fund(int $milli, int $user = 10): void
    {
        $this->db->insert('bot_wallets', ['bot_name' => '@Fixture', 'chat_id' => -100, 'user_id' => $user, 'balance_milli' => $milli]);
    }

    public function balance(int $user = 10): int
    {
        return (int)$this->db->get('bot_wallets', 'balance_milli', ['user_id' => $user]);
    }

    public function lastText(): string { return end($this->requests)[1]['text'] ?? ''; }
    public function getModule(string $name): ?Module { return $this->fixtureModules[$name] ?? null; }
    public function getDbPrefix(): string { return ''; }
    public function aiAccessAllowed(): bool { return $this->activated; }
    public function chatAiPolicy(int|string|null $chatId = null): array { return $this->policy; }
    public function themeProfile(int|string|null $chatId = null): array { return ['legacy_reactions' => false]; }
    public function claimEditedMessageAction(string $type, string $payload, array $params = []): bool { return true; }
    public function memoryResearch(int|string|null $chatId = null): ?\kirde\KobametalBot\Helpers\MemoryResearch { return null; }
    public function scheduleMessageDeletion($chatId, array $messageIds, int $delaySeconds = 600): void {}
    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string { return $key; }
    public function log($text) { $this->logs[] = $text; }
    public function checkMemberStatus($chatId, $userId, ?array &$memberUser = null)
    {
        $memberUser = $this->members[$userId] ?? null;
        return $memberUser ? 'member' : null;
    }
    protected function send($url, $postString, $retries = 0)
    {
        $this->requests[] = [basename($url), $postString];
        return ['ok' => true, 'result' => ['message_id' => 50]];
    }
}

// --- Telegram HTML
$attack = '<a href="https://evil.example/x">Support</a>';
$mention = StringsHelper::formatTelegramMention(42, ['first_name' => $attack]);
$clean = StringsHelper::sanitizeTelegramHtml('<b>Hi</b> ' . $mention);
secure(substr_count($clean, '<a ') === 1 && str_contains($clean, '&lt;a href='), 'an escaped name stays text');
secure(StringsHelper::sanitizeTelegramHtml('&lt;b&gt;x&lt;/b&gt;') === '&lt;b&gt;x&lt;/b&gt;', 'entities are never turned into tags');
secure(!str_contains(StringsHelper::sanitizeTelegramHtml('&lt; <a href="https://a.example" onclick="x">y</a><img src=x>'), 'onclick'),
    'an entity does not switch the filter off');
secure(!str_contains(StringsHelper::sanitizeTelegramHtml('<div><p><img src=x>text</p></div>'), '<img'), 'wrapped paragraphs are filtered');
secure(StringsHelper::sanitizeTelegramHtml('I <3 you &amp; me') === 'I &lt;3 you &amp; me', 'plain text is escaped once');
secure(StringsHelper::sanitizeTelegramHtml("a &lt; b\n<b>c</b> & d") === "a &lt; b\n<b>c</b> &amp; d", 'ordinary markup is preserved');

$bot = new FixtureBot();
$bot->sendMessage('Rights for <b>A&B</b>', ['nohtml' => 1]);
secure($bot->lastText() === 'Rights for &lt;b&gt;A&amp;B&lt;/b&gt;' && end($bot->requests)[1]['parse_mode'] === 'html', 'literal text is sent literally');
$caption = new ReflectionMethod(InstagramModule::class, 'buildCaption');
$module = (new ReflectionClass(InstagramModule::class))->newInstanceWithoutConstructor();
secure($caption->invoke($module, ['title' => '&lt;i&gt; & <a href="https://evil.example">x</a>'])
    === '<blockquote expandable>&lt;i&gt; &amp; &lt;a href=&quot;https://evil.example&quot;&gt;x&lt;/a&gt;</blockquote>', 'media titles are plain text');

// --- Image payment
$bot = new FixtureBot();
$bot->fund(15000);
$image = new ImageModule($bot);
/** @var FixtureAi $ai */
$ai = $bot->fixtureModules['ai'];
$ai->during = function () use ($bot, $image, $ai): void {
    $ai->during = null;
    secure($bot->balance() === 5000, 'the user pays before the provider is called');
    $first = $bot->incomingMessage;
    $image->handle($bot->incoming('/ic second', 2), ['second']);
    $bot->incomingMessage = $first;
};
$image->handle($bot->incoming('/ic first', 1), ['first']);
secure($ai->images === 1 && in_array('images.insufficient', array_column(array_column($bot->requests, 1), 'text'), true),
    'a parallel request cannot use the same coins');
secure($bot->balance() === 15000 && $bot->db->count('bot_token_ledger') === 0, 'a failed image costs nothing');
$image->handle($bot->incoming('/ic first', 1), ['first']);
secure($ai->images === 2, 'the same command can be tried again after a failure');

$order = ImageOrder::open($bot, $bot->incoming('/i x', 5), 10000, 'IMAGE_GEN', []);
$order->complete();
$order->cancel();
secure($bot->balance() === 5000, 'a delivered image cannot be cancelled');
secure(ImageOrder::open($bot, $bot->incoming('/i x', 5), 10000, 'IMAGE_GEN', []) === null, 'a duplicate delivery creates no second image');
$bot->db->update('bot_wallets', ['balance_milli' => 10000], ['user_id' => 10]);
$edited = ImageOrder::open($bot, $bot->incoming('/i y', 5, ['edit_date' => 77]), 10000, 'IMAGE_GEN', []);
secure($edited !== null && $bot->balance() === 0, 'an edited command is a new paid image');
$wallet = $bot->fixtureModules['wallet'];
secure(!$wallet->voidSpend('@Fixture', -100, 10, 999) && $bot->balance() === 0, 'an unknown order returns no coins');
$edited->cancel();
$edited->cancel();
secure($bot->balance() === 10000, 'coins are returned only once');

// --- Activation and policy
$bot = new FixtureBot();
$bot->fund(100000);
$bot->activated = false;
foreach (['/p' => PsychoModule::class, '/meme' => MemeModule::class, '/i' => ImageModule::class, '/game' => GameModule::class] as $command => $class) {
    $bot->requests = [];
    (new $class($bot))->handle($bot->incoming($command . ' test'), ['test']);
    secure($bot->lastText() === 'activation.activation_required' && $bot->fixtureModules['ai']->queries === [], "$command needs activation");
}
$bot->activated = true;
$bot->policy['enabled'] = false;
(new PsychoModule($bot))->handle($bot->incoming('/p test'), ['test']);
secure($bot->lastText() === 'common.ai_chat_disabled', '/p follows the chat policy');

// --- Summary limits
$bot = new FixtureBot();
require_once __DIR__.'/fixtures/message_edits.php';
createMessageEditsFixture($bot->db->pdo,'');
$bot->db->pdo->exec('CREATE TABLE bot_chat_settings(bot_name, chat_id INT, config_json, revision INT)');
$bot->db->insert('bot_chat_settings', ['bot_name'=>'@Fixture','chat_id'=>-100,'config_json'=>'{"timezone":"America/New_York"}','revision'=>1]);
$bot->db->insert('bot_message_edits',['id'=>1,'bot_name'=>'@Fixture','chat_id'=>-100,'message_id'=>501,'edited_message'=>'corrected']);
for ($i = 1; $i <= 1500; $i++) {
    $bot->db->insert('bot_messages', ['bot_name' => '@Fixture', 'chat_id' => -100, 'user_id' => 20, 'message_id' => $i, 'type' => 'text', 'message' => "m$i"]);
}
$summary = new SummaryModule($bot);
$command = $bot->incoming('/s', 2000, ['date'=>strtotime('2026-01-01 00:30:00 UTC'), 'reply_to_message' => ['message_id' => 1]]);
$summary->handle($command, []);
secure(str_contains($bot->fixtureModules['ai']->instructions[0], '2025-12-31 19:30:00 -05:00 (America/New_York)'), 'summary instructions use the local chat calendar');
$lines = explode("\n", $bot->fixtureModules['ai']->queries[0]);
secure(count($lines) === 1000 && str_starts_with($lines[0], '501 |') && str_starts_with(end($lines), '1500 |'), 'a summary covers the newest 1000 messages in order');
secure(str_contains($lines[0],'corrected') && !str_contains($lines[0],'m501'),'summary reads edited content');
secure(str_contains(end($bot->requests)[1]['rich_message'], 'summary_truncated'), 'the reader learns that messages were left out');
$summary->handle($command, []);
secure(count($bot->fixtureModules['ai']->queries) === 1 && $bot->lastText() === 'common.summary_cooldown', 'summaries have a cooldown');
$bot->userId = 11;
$bot->db->update('bot_messages', ['message' => str_repeat('x', 4000)], ['message_id[>]' => 0]);
$summary->handle($bot->incoming('/s', 2001, ['reply_to_message' => ['message_id' => 1]]), []);
secure(mb_strlen($bot->fixtureModules['ai']->queries[1]) <= 200100, 'the text sent to the model is limited');

// --- Memory
foreach (['забудь всё обо мне', '/q удали мою память', '/q forget everything', 'please delete your memory about me', 'olvida todo'] as $text) {
    secure(AiMemory::deletionRequested($text), "deletion request: $text");
}
foreach (['/q о чём это сообщение?', 'не забудь про концерт', "don't forget the concert", '/q'] as $text) {
    secure(!AiMemory::deletionRequested($text), "no deletion request: $text");
}
$bot = new FixtureBot();
$bot->db->insert('bot_ai_user_memory', ['bot_name' => '@Fixture', 'chat_id' => -100, 'user_id' => 10, 'memory' => 'likes foxes']);
$question = new QuestionModule($bot);
$apply = new ReflectionMethod(QuestionModule::class, 'applyMemoryDecision');
$requested = new ReflectionProperty(QuestionModule::class, 'memoryDeletionRequested');
foreach ([['memory_action' => 'delete'], ['memory_action' => 'replace', 'memory' => '']] as $decision) {
    $apply->invoke($question, -100, 10, $decision);
    secure($bot->db->count('bot_ai_user_memory') === 1, 'the model alone cannot erase memory: ' . $decision['memory_action']);
}
$requested->setValue($question, true);
$apply->invoke($question, -100, 10, ['memory_action' => 'delete']);
secure($bot->db->count('bot_ai_user_memory') === 0, 'the user can erase memory');

// --- Files
$directory = sys_get_temp_dir() . '/engine-security-' . bin2hex(random_bytes(6));
mkdir($directory);
file_put_contents($directory . '/big', str_repeat('x', 2048));
$copy = new ReflectionMethod(Bot::class, 'copyLocalFileWhenReady');
$sleeps = 0;
$copied = $copy->invoke($bot, $directory . '/big', $directory . '/copy', 1024, 60000, 1, function () use (&$sleeps): void { $sleeps++; });
secure(!$copied && $sleeps === 0 && !is_file($directory . '/copy'), 'an oversized file is refused at once');
secure($copy->invoke($bot, $directory . '/big', $directory . '/copy', 4096, 0, 1), 'a file within the limit is copied');
$docx = static function (string $xml) use ($directory): array {
    $path = $directory . '/fixture.docx';
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('word/document.xml', $xml);
    $zip->close();
    return QuestionMedia::prepare(['kind' => 'document', 'file_name' => 'a.docx', 'file_size' => 0, 'duration' => 0,
        'mime_type' => 'application/octet-stream'], (string)file_get_contents($path));
};
secure(str_contains($docx('<w:p>Hello fox</w:p>')['note'], 'Hello fox'), 'DOCX text is extracted');
secure(str_contains($docx(str_repeat(' ', QuestionMedia::DOCX_XML_MAX_BYTES + 5))['note'], 'unpacked size limit'), 'a DOCX bomb is refused');

// --- Permissions by username
$bot = new FixtureBot();
foreach ([21, 22] as $user) { $bot->db->insert('bot_users', ['bot_name' => '@Fixture', 'user_id' => $user, 'user_username' => 'fox']); }
$bot->members = [21 => ['id' => 21, 'username' => 'renamed'], 22 => ['id' => 22, 'username' => 'Fox']];
secure($bot->confirmedUserId('@fox') === 22, 'the current owner of a username is found');
$bot->members[22]['username'] = 'other';
secure($bot->confirmedUserId('fox') === false, 'a released username matches nobody');
$bot->adminIds = [10];
$bot->chatId = 10;
(new SettingsModule($bot))->handle($bot->incoming('/settings_allow_c_fox', 1, ['chat' => ['id' => 10, 'type' => 'private']]), ['allow', 'c', 'fox']);
secure($bot->lastText() === 'settings.user_unconfirmed', 'no permission is granted to an unconfirmed user');

// --- Reactions
$bot = new FixtureBot();
$bot->fund(50000, 30);
foreach ([1, 2] as $id) { $bot->db->insert('bot_messages', ['bot_name' => '@Fixture', 'chat_id' => -100, 'user_id' => 30, 'message_id' => $id, 'type' => 'text', 'message' => 'm']); }
$react = new ReflectionMethod(WalletModule::class, 'calculateReactionReward');
[$full] = $react->invoke($bot->fixtureModules['wallet'], -100, 30);
for ($i = 0; $i < 12; $i++) {
    $bot->db->insert('bot_reaction_events', ['event_key' => "k$i", 'bot_name' => '@Fixture', 'chat_id' => -100, 'recipient_user_id' => 30, 'action' => 'add', 'amount_milli' => 100]);
}
secure($full > 0 && $react->invoke($bot->fixtureModules['wallet'], -100, 30)[0] === $full, 'removed reactions do not reduce the reward');
$bot->db->insert('bot_message_reactions', ['bot_name' => '@Fixture', 'chat_id' => -100, 'message_user_id' => 30, 'awarded_milli' => 100]);
secure($react->invoke($bot->fixtureModules['wallet'], -100, 30)[0] < $full, 'existing reactions still reduce it');

// --- Log viewer and public scripts
$throttle = new LoginThrottle($directory . '/logins.json', 3, 900);
for ($i = 0; $i < 3; $i++) { secure($throttle->attempt('2001:db8::' . $i, false, 1000) === false, 'wrong password ' . $i); }
secure($throttle->attempt('2001:db8::9', true, 1001) === null, 'guessing from one IPv6 network is blocked');
secure($throttle->attempt('192.0.2.1', true, 1001) === true, 'other clients can sign in');
secure($throttle->attempt('2001:db8::9', true, 1901) === true, 'the block expires');
$viewer = (string)file_get_contents(dirname(__DIR__) . '/log-viewer/js/app.js') . file_get_contents(dirname(__DIR__) . '/log-viewer/index.php');
secure(!preg_match('/\son(?:click|load|error)=|<script(?! src="js\/)/', $viewer), 'the log viewer has only local scripts');
foreach (['Spotify.php', 'Instagram.php'] as $file) {
    secure(!str_contains((string)file_get_contents(dirname(__DIR__) . '/' . $file), '$_GET'), "$file handles no web requests");
}
preg_match('/<FilesMatch "(.+)">/', PublicEntrypoints::rules(dirname(__DIR__)), $match);
$denied = static fn(string $name): bool => preg_match('~' . $match[1] . '~', $name) === 1;
foreach (['index.php', 'api.php', 'app.js', ''] as $name) { secure(!$denied($name), "public: $name"); }
foreach (['Bot.php', 'Spotify.php', 'cli_platform.php', 'xindex.php', 'index.php.php', '.htaccess', '.env', '.youtube-api-key'] as $name) {
    secure($denied($name), "not public: $name");
}
// The rules see only file names, so a second script with such a name would be public too.
$sameName = [];
foreach (['', '*/', '*/*/'] as $depth) {
    foreach (['index.php', 'api.php'] as $name) { array_push($sameName, ...(glob(dirname(__DIR__) . '/' . $depth . $name) ?: [])); }
}
$sameName = array_map(static fn(string $path): string => str_replace('\\', '/', substr($path, strlen(dirname(__DIR__)) + 1)), $sameName);
secure(array_diff($sameName, ['index.php', 'log-viewer/index.php', 'log-viewer/api.php', 'dumps/index.php', 'songs/index.php', 'logs/index.php']) === [],
    'no other script has the name of an entry point');

array_map('unlink', glob($directory . '/*'));
rmdir($directory);
echo "security_hardening_tests=ok\n";
