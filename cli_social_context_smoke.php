<?php

declare(strict_types=1);

$config = include __DIR__ . '/config.php';
$prefix = (string)($config['dbPrefix'] ?? '');
if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
    throw new RuntimeException('Invalid database prefix.');
}

$pdo = new PDO(
    'mysql:host=localhost;dbname=ingress_missions;charset=utf8mb4;port=' . (int)($config['dbPort'] ?? 3306),
    (string)$config['dbUser'],
    (string)$config['dbPass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$table = $prefix . 'bot_messages';
$statement = $pdo->query("SHOW INDEX FROM `{$table}` WHERE `Key_name` = 'ft_bot_messages_message'");
$index = $statement?->fetch(PDO::FETCH_ASSOC);
if (!is_array($index) || strtoupper((string)($index['Index_type'] ?? '')) !== 'FULLTEXT') {
    throw new RuntimeException('Social-context FULLTEXT index is not ready.');
}

echo "social_context_fulltext=ready\n";
