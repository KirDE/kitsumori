<?php
declare(strict_types=1);
require_once __DIR__ . '/../vendor/autoload.php';

foreach (['Helpers/StringsHelper.php', 'Bot.php', 'IncomingMessage.php', 'Modules/Module.php',
    'Modules/AiModule.php', 'Modules/UserModule.php'] as $file) {
    require_once __DIR__ . '/../' . $file;
}

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Modules\AiModule;
use kirde\KobametalBot\Modules\Module;
use kirde\KobametalBot\Modules\UserModule;

function check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    echo "PASS: $label\n";
}

final class UserArchiveFixture {
    public array $rows = [];
    public int $reads = 0;
    public function get($table, $columns, $where) {
        $this->reads++;
        return $where['AND'] === ['bot_name' => '@test', 'user_username' => 'target'] ? ['user_id' => 42] : null;
    }
    public function select($table, $columns, $where) {
        $this->reads++;
        $rows = array_values(array_filter($this->rows, static function ($row) use ($where): bool {
            foreach ($where['AND'] as $key => $value) {
                if (is_array($value) ? !in_array($row[$key], $value, true) : $row[$key] != $value) { return false; }
            }
            return true;
        }));
        usort($rows, static function ($a, $b) use ($where): int {
            foreach ($where['ORDER'] as $key => $direction) {
                $cmp = $a[$key] <=> $b[$key];
                if ($cmp) { return $direction === 'ASC' ? $cmp : -$cmp; }
            }
            return 0;
        });
        return isset($where['LIMIT']) ? array_slice($rows, 0, $where['LIMIT']) : $rows;
    }
}
final class UserArchiveAi extends AiModule {
    public array $prompts = [];
    public function __construct(Bot $bot) { Module::__construct($bot); }
    public function query($prompt, $fixedPrompt = '', ?string $forcedProvider = null, ?string $model = null) {
        $this->prompts[] = $prompt;
        return 'Verified profile';
    }
}
final class UserArchiveBot extends Bot {
    public array $sent = [];
    public UserArchiveAi $ai;
    public function __construct($db) {
        $this->db = $db; $this->botName = '@test'; $this->chatId = -100999;
        $this->adminIds=[70001]; $this->userId = 70001; $this->ai = new UserArchiveAi($this);
    }
    public function getModule(string $name): ?Module { return $name === 'ai' ? $this->ai : null; }
    public function sendMessage($text, $param = []) { $this->sent[] = $text; return []; }
}

$db = new UserArchiveFixture();
$row = static fn($text, $type, $chat = -1009000000001, $user = 42, $bot = '@test', $date = '2024-07-09', $id = 99999) =>
    ['message' => $text, 'type' => $type, 'chat_id' => $chat, 'user_id' => $user, 'bot_name' => $bot, 'date' => $date, 'message_id' => $id];
for ($i = 0; $i < 10001; $i++) { $db->rows[] = $row('legacy-' . $i, null); }
$db->rows[] = $row('modern-target', 'text', -1009000000004, date: '2026-10-24', id: 2);
$db->rows[] = $row('{"blocks":[{"text":"rich-target"}]}', 'rich_message', -100777, date: '2025-07-01', id: 1);
$db->rows[] = $row('empty-type-text', '', -100888, date: '2025-06-01');
$db->rows[] = $row('another-user-secret', 'text', user: 43);
$db->rows[] = $row('another-bot-secret', 'text', bot: '@other');
$db->rows[] = $row('media-file-id', 'photo');
$db->rows[] = $row('service-payload', 'new_chat_members');
$db->rows[] = $row('   ', null);
$bot = new UserArchiveBot($db);
$message = new IncomingMessage('test', json_encode(['message' => ['text' => '/u @target', 'message_id' => 10, 'chat' => ['id' => -100999], 'from' => ['id' => 70001]]]));
$module = new UserModule($bot);
$module->handle($message, [' @target ']);
$prompt = $bot->ai->prompts[0] ?? '';
check(str_contains($prompt, 'legacy-10000') && str_contains($prompt, 'modern-target') && str_contains($prompt, 'rich-target') && str_contains($prompt, 'empty-type-text'), 'all stored chats and legacy/rich text survive beyond 10000 old messages');
check(strpos($prompt, 'legacy-0') < strpos($prompt, 'empty-type-text') && strpos($prompt, 'empty-type-text') < strpos($prompt, 'rich-target') && strpos($prompt, 'rich-target') < strpos($prompt, 'modern-target'), 'cross-chat chronology uses dates rather than chat-local message IDs');
check(!str_contains($prompt, 'secret') && !str_contains($prompt, 'media-file-id') && !str_contains($prompt, 'service-payload'), 'other users, other bots, media IDs and service payloads are excluded');
check($bot->sent === ['Verified profile'], 'handler returns AI report');
$before = $db->reads;
$bot->userId = 123;
$module->handle($message, ['@target']);
check($db->reads === $before && count($bot->ai->prompts) === 1 && count($bot->sent) === 1, 'non-admin cannot read cross-chat history or invoke the model');
$bot->userId = '70001';
$module->handle($message, ['missing']);
check(end($bot->sent) === 'Пользователь не найден', 'unknown username has a distinct response');
$db->rows = [$row('media-only', 'photo'), $row(' ', null)];
$module->handle($message, ['target']);
check(end($bot->sent) === 'Сообщений от этого пользователя не найдено' && count($bot->ai->prompts) === 1, 'media-only and blank history does not call AI');
$db->rows = [];
$module->handle($message, ['target']);
check(end($bot->sent) === 'Сообщений от этого пользователя не найдено' && count($bot->ai->prompts) === 1, 'empty archive does not call AI');
