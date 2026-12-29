<?php

declare(strict_types=1);
require_once __DIR__.'/Helpers/RuntimeConfig.php';

use kirde\KobametalBot\Eva;
use kirde\KobametalBot\Helpers\RuntimeConfig;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/vendor/autoload.php';

$options = getopt('', ['chat-id:', 'title:']);
$chatId = trim((string)($options['chat-id'] ?? ''));
$title = trim((string)($options['title'] ?? ''));

if ($chatId === '' || !preg_match('/^-?\d+$/', $chatId) || $title === '') {
    fwrite(STDERR, "Usage: php cli_set_eva_title.php --chat-id=CHAT_ID --title=TITLE\n");
    exit(1);
}

$config = RuntimeConfig::load();
$prefix = (string)($config['dbPrefix'] ?? '');
if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
    throw new RuntimeException('Invalid database prefix.');
}

$pdo = \kirde\KobametalBot\Helpers\PlatformDatabase::connect($config);

$table = '`' . $prefix . 'bot_state`';
$state = Eva::nextDailyTitleStateKey($chatId);
$botName = RuntimeConfig::botName($config);
$statement = $pdo->prepare(
    "INSERT INTO {$table} (bot_name, state, value) VALUES (?, ?, ?) " .
    'ON DUPLICATE KEY UPDATE value = VALUES(value)'
);
$statement->execute([$botName, $state, $title]);

echo "Next daily title set for chat {$chatId}.\n";
