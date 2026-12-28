<?php

declare(strict_types=1);
require_once __DIR__.'/Helpers/RuntimeConfig.php';

$config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
$prefix = (string)($config['dbPrefix'] ?? '');
if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
    throw new RuntimeException('Invalid database prefix.');
}

require_once __DIR__.'/Helpers/PlatformDatabase.php';
$pdo = \kirde\KobametalBot\Helpers\PlatformDatabase::connect($config);
$table = $prefix . 'bot_messages';
$statement = $pdo->query("SHOW INDEX FROM `{$table}` WHERE `Key_name` = 'ft_bot_messages_message'");
$index = $statement?->fetch(PDO::FETCH_ASSOC);
if (!is_array($index) || strtoupper((string)($index['Index_type'] ?? '')) !== 'FULLTEXT') {
    throw new RuntimeException('Social-context FULLTEXT index is not ready.');
}

echo "social_context_fulltext=ready\n";
