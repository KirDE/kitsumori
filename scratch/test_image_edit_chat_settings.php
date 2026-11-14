<?php

declare(strict_types=1);

require_once __DIR__ . '/../Helpers/StringsHelper.php';
require_once __DIR__ . '/../Bot.php';
require_once __DIR__ . '/../IncomingMessage.php';
require_once __DIR__ . '/../Modules/Module.php';
require_once __DIR__ . '/../Modules/SettingsModule.php';
require_once __DIR__ . '/../Modules/ImageEditModule.php';

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Modules\Module;
use kirde\KobametalBot\Modules\SettingsModule;
use kirde\KobametalBot\Modules\ImageEditModule;

class ChatSettingsTestBot extends Bot
{
    public array $storedSettings = [];
    public array $sent = [];

    public function __construct() {$this->adminIds=[70001];(new ReflectionProperty(Bot::class,'config'))->setValue($this,['unrestrictedChatIds'=>[-70002]]);}
    public function getSettings($id) { return $this->storedSettings[$id] ?? []; }
    public function updateSettings($id, $settings) {
        $this->storedSettings[$id] = $settings;
        return $settings;
    }
    public function checkPermissions($function, $userId = null) { return false; }
    public function getModule(string $name): ?Module { return null; }
    public function sendMessage($text, $param = []) {
        $this->sent[] = $text;
        return ['result' => ['message_id' => 99]];
    }
    public function scheduleMessageDeletion($chatId, array $messageIds, int $delaySeconds = 600): void {}
    public function log($text, $filename = null): void {}
}

function check(bool $condition, string $label): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
}

$bot = new ChatSettingsTestBot();
$bot->botName = '@test_bot';
$settings = new SettingsModule($bot);
$edit = new ImageEditModule($bot);
$reflect = new ReflectionProperty(Bot::class, 'modules');
$reflect->setValue($bot, [$settings, $edit]);
$dispatch = new ReflectionMethod(Bot::class, 'dispatchToModules');

function runCommand(ChatSettingsTestBot $bot, ReflectionMethod $dispatch, string $text, int $chatId, int $userId): string {
    $bot->chatId = $chatId;
    $bot->userId = $userId;
    $bot->sent = [];
    $bot->incomingMessage = new IncomingMessage('test_bot', json_encode([
        'message' => [
            'message_id' => 10,
            'chat' => ['id' => $chatId, 'title' => 'Test chat'],
            'from' => ['id' => $userId],
            'text' => $text,
        ],
    ]));
    $dispatch->invoke($bot, $text);
    return implode("\n", $bot->sent);
}

$chat = -100777888;
$member = 12345;
$admin = 70001;
$denied = runCommand($bot, $dispatch, '/iec', $chat, $member);
check(str_contains($denied, '/settings_allow_image_edit'), 'unconfigured chat is denied with setup hint');
$help = runCommand($bot, $dispatch, '/settings', $chat, $admin);
check(str_contains($help, '/settings_allow_c') && str_contains($help, '/settings_allow_image_edit'), '/settings links both controls');
runCommand($bot, $dispatch, '/settings_allow_image_edit', $chat, $admin);
check(($bot->storedSettings[$chat]['image_edit'] ?? null) === 1, 'allow sets chat image_edit key');
$allowed = runCommand($bot, $dispatch, '/iec', $chat, $member);
check(str_contains($allowed, 'Пожалуйста, ответьте на сообщение'), 'enabled chat passes access gate');
runCommand($bot, $dispatch, '/settings_deny_image_edit', $chat, $admin);
check(($bot->storedSettings[$chat]['image_edit'] ?? null) === 0, 'deny clears chat image_edit key');
check(str_contains(runCommand($bot, $dispatch, '/iec', $chat, $member), 'выключено'), 'denied chat is blocked again');
check(str_contains(runCommand($bot, $dispatch, '/iec', -70002, $member), 'Пожалуйста, ответьте'), 'configured unrestricted chat remains enabled');
check(str_contains(runCommand($bot, $dispatch, '/iec', $chat, $admin), 'Пожалуйста, ответьте'), 'bot administrator can access like /c');
echo "Image edit chat settings passed.\n";
