<?php

declare(strict_types=1);
require_once __DIR__.'/Helpers/RuntimeConfig.php';

use kirde\KobametalBot\Eva;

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

$config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
$prefix = (string)($config['dbPrefix'] ?? '');
if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
    throw new RuntimeException('Invalid database prefix.');
}

$pdo = new PDO(
    'mysql:host=localhost;dbname=ingress_missions;charset=utf8mb4',
    $config['dbUser'],
    $config['dbPass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$table = '`' . $prefix . 'bot_state`';
$state = Eva::nextDailyTitleStateKey($chatId);
$botName = '@' . (string)($config['botName'] ?? '');
$statement = $pdo->prepare(
    "INSERT INTO {$table} (bot_name, state, value) VALUES (?, ?, ?) " .
    'ON DUPLICATE KEY UPDATE value = VALUES(value)'
);
$statement->execute([$botName, $state, $title]);

echo "Next daily title set for chat {$chatId}.\n";
