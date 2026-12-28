<?php

declare(strict_types=1);

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Modules\AiModule;
use kirde\KobametalBot\Modules\Module;
use kirde\KobametalBot\Modules\TranslateModule;
use Medoo\Medoo;

require_once dirname(__DIR__) . '/vendor/autoload.php';

class AlbumTranslateAi extends AiModule
{
    public array $queries = [];
    public mixed $result = 'Rendered translation';

    public function __construct() {}

    public function query($prompt, $fixedPrompt = '', ?string $forcedProvider = null, ?string $model = null)
    {
        $this->queries[] = [$prompt, $fixedPrompt];
        if ($this->result instanceof Throwable) throw $this->result;
        return $this->result;
    }
}

class AlbumTranslateBot extends Bot
{
    public array $sent = [], $deleted = [];
    public AlbumTranslateAi $ai;
    public array $response = [];
    protected function send($url, $postString, $retries = 0) { return $this->response; }
    public function log($text) {}

    public function __construct()
    {
        $this->botName = '@Fixture';
        $this->chatId = -100001;
        $this->messageId = 40;
        $this->ai = new AlbumTranslateAi();
        $this->db = new Medoo(['type' => 'sqlite', 'database' => ':memory:', 'error' => PDO::ERRMODE_EXCEPTION]);
        $this->db->query('CREATE TABLE bot_state (bot_name TEXT, state TEXT, value TEXT)');
        $this->db->query('CREATE TABLE bot_messages (bot_name TEXT, chat_id INTEGER, message_id INTEGER, media_group_id TEXT, type TEXT, message TEXT)');
        $this->db->query('CREATE TABLE bot_message_edits (id INTEGER PRIMARY KEY, bot_name TEXT, chat_id INTEGER, message_id INTEGER, edited_message TEXT)');
    }

    public function aiAccessAllowed(): bool { return true; }
    public function chatAiPolicy(int|string|null $chatId = null): array { return ['active' => false]; }
    public function chatLocale(int|string|null $chatId = null): string { return 'en'; }
    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string { return $key; }
    public function getModule(string $name): ?Module { return $name === 'ai' ? $this->ai : null; }
    public bool $delivered = true;
    public function sendMessage($text, $param = []) { $this->sent[] = [$text, $param]; return ['ok'=>$this->delivered]; }
    public function deleteMessage($chatId, $messageId) { $this->deleted[] = [$chatId, $messageId]; }
}

function albumPhoto(int $id, array $extra = []): array
{
    return $extra + ['message_id' => $id, 'photo' => [['file_id' => 'file_' . $id]]];
}

function archiveAlbumPhoto(AlbumTranslateBot $bot, int $id, array $photo, array $extra = []): void
{
    $incoming = new IncomingMessage($bot->botName, json_encode(['message' => $photo], JSON_THROW_ON_ERROR));
    $bot->db->insert('bot_messages', $extra + [
        'bot_name' => $bot->botName, 'chat_id' => $bot->chatId, 'message_id' => $id,
        'type' => $incoming->type, 'media_group_id' => 'album', 'message' => $incoming->dbMessage,
    ]);
}

function checkAlbumTranslation(AlbumTranslateBot $bot, array $reply, ?string $expected, string $label): void
{
    $bot->ai->queries = $bot->sent = $bot->deleted = [];
    $update = new IncomingMessage($bot->botName, json_encode(['message' => [
        'message_id' => $bot->messageId, 'text' => '/t', 'reply_to_message' => $reply,
    ]], JSON_THROW_ON_ERROR));
    (new TranslateModule($bot))->handle($update, ['German']);
    if ($expected === null) {
        $ok = !$bot->ai->queries && !$bot->deleted
            && $bot->sent === [['translate.empty', ['reply' => true, 'nohtml' => 1]]];
    } else {
        $ok = count($bot->ai->queries) === 1 && $bot->ai->queries[0][0] === $expected
            && str_contains($bot->ai->queries[0][1], 'into German')
            && $bot->sent === [['Rendered translation', ['reply_to_message_id' => $reply['message_id'], 'parse_mode' => 'markdown']]]
            && $bot->deleted === [[$bot->chatId, $bot->messageId]];
    }
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $label);
    }
}

$bot = new AlbumTranslateBot();
archiveAlbumPhoto($bot, 20, albumPhoto(20, ['caption' => 'Second photo']));
archiveAlbumPhoto($bot, 10, albumPhoto(10, ['caption' => '最初の写真']));
archiveAlbumPhoto($bot, 1, albumPhoto(1, ['caption' => 'Wrong chat']), ['chat_id' => -100002]);
archiveAlbumPhoto($bot, 2, albumPhoto(2, ['caption' => 'Wrong bot']), ['bot_name' => '@Other']);
archiveAlbumPhoto($bot, 3, albumPhoto(3, ['caption' => 'Wrong album']), ['media_group_id' => 'other']);
archiveAlbumPhoto($bot, 4, ['video' => ['file_id' => 'video_4'], 'caption' => 'Not a photo']);
$later = albumPhoto(30, ['media_group_id' => 'album']);
checkAlbumTranslation($bot, $later, '最初の写真', 'use the first photo by ID, scoped to this bot, chat and album');
checkAlbumTranslation($bot, $later + ['caption' => '   '], '最初の写真', 'whitespace triggers fallback');
checkAlbumTranslation($bot, $later + ['caption' => 'Own caption'], 'Own caption', 'prefer the addressed caption');
checkAlbumTranslation($bot, ['message_id' => 31, 'text' => 'Plain text'], 'Plain text', 'translate plain text as before');
checkAlbumTranslation($bot, albumPhoto(30), null, 'do not search a standalone photo');
checkAlbumTranslation($bot, albumPhoto(5, ['media_group_id' => 'album']), null, 'do not substitute a later photo if the first is not stored');
checkAlbumTranslation($bot, albumPhoto(10, ['media_group_id' => 'album']), null, 'trust an explicitly empty current first photo');

foreach (['Edited caption', ''] as $caption) {
    $incoming = new IncomingMessage($bot->botName, json_encode([
        'edited_message' => albumPhoto(10, ['caption' => $caption]),
    ], JSON_THROW_ON_ERROR));
    $bot->db->insert('bot_message_edits', [
        'bot_name' => $bot->botName, 'chat_id' => $bot->chatId, 'message_id' => 10,
        'edited_message' => $incoming->dbMessage,
    ]);
    checkAlbumTranslation($bot, $later, $caption === '' ? null : $caption, 'honor the latest stored edit, including removal');
}
$bot->db->delete('bot_message_edits', ['message_id' => 10]);
$bot->db->update('bot_messages', ['message' => 'legacy_file_id'], ['message_id' => 10]);
checkAlbumTranslation($bot, $later, null, 'never translate a legacy file ID or use the second caption instead');
checkAlbumTranslation($bot, albumPhoto(30, ['media_group_id' => 'unknown']), null, 'unknown album retains empty-source behavior');
// A sent album has no corresponding bot_messages rows. Exercise the real
// sendMediaGroup response path, not a pre-populated caption fixture.
$group = ['media_group_id' => 'sent', 'chat' => ['id' => $bot->chatId]];
$bot->response = ['ok' => true, 'result' => [
    albumPhoto(50, $group + ['caption' => '送信済み']),
    albumPhoto(51, $group), albumPhoto(53, $group),
]];
$bot->sendMediaGroup([__FILE__, __FILE__, __FILE__], ['caption' => '<b>送信済み</b>']);
$third = albumPhoto(53, $group);
checkAlbumTranslation($bot, $third, '送信済み', 'translate confirmed caption from outgoing album');
checkAlbumTranslation($bot, albumPhoto(51, $group), '送信済み', 'second outgoing photo');
checkAlbumTranslation($bot, $third + ['caption' => 'Direct'], 'Direct', 'direct caption wins');
checkAlbumTranslation($bot, albumPhoto(50, $group), null, 'do not restore empty first caption');
checkAlbumTranslation($bot, albumPhoto(52, $group), null, 'do not guess sibling IDs');
$bot->chatId--;
checkAlbumTranslation($bot, $third, null, 'sent caption isolated by chat');
$bot->chatId++;
$bot->botName = '@Other';
checkAlbumTranslation($bot, $third, null, 'sent caption isolated by bot');
$update = new IncomingMessage($bot->botName, json_encode(['message'=>[
    'message_id'=>40, 'text'=>'/t', 'reply_to_message'=>['message_id'=>39, 'text'=>'Translate me'],
]]));
foreach (['API Error: private details', 'Error: internal', 'No response.', '', null, [], new RuntimeException('transport')] as $error) {
    $bot->sent = $bot->deleted = [];
    $bot->ai->result = $error;
    (new TranslateModule($bot))->handle($update, []);
    if ($bot->deleted || $bot->sent !== [['common.model_failed', ['reply'=>true]]]) {
        throw new RuntimeException('Failed translation must keep its command and hide provider errors');
    }
}
$bot->ai->result = 'Valid translation';
$bot->delivered = false;
(new TranslateModule($bot))->handle($update, []);
if ($bot->deleted) throw new RuntimeException('Failed Telegram delivery deleted the command');
echo "Translation album, provider failure and delivery checks passed.\n";
