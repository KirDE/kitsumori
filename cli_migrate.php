<?php

declare(strict_types=1);
use kirde\KobametalBot\Helpers\MigrationChecksums;

require_once __DIR__.'/Helpers/MigrationChecksums.php';
require_once __DIR__.'/Helpers/RuntimeConfig.php';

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

$migrationTable = '`' . $prefix . 'bot_schema_migrations`';
$pdo->exec("CREATE TABLE IF NOT EXISTS {$migrationTable} (
    version VARCHAR(190) NOT NULL PRIMARY KEY,
    checksum CHAR(64) NOT NULL,
    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$files = glob(__DIR__ . '/migrations/*.sql') ?: [];
sort($files, SORT_STRING);

foreach ($files as $file) {
    $version = basename($file);
    $sql = file_get_contents($file);
    if ($sql === false) {
        throw new RuntimeException("Cannot read migration {$version}.");
    }

    $checksum = hash('sha256', $sql);
    $check = $pdo->prepare("SELECT version, checksum FROM {$migrationTable} WHERE version = ?");
    $check->execute([$version]);
    $existing = $check->fetch(PDO::FETCH_ASSOC);
    if ($existing !== false && $existing['version'] !== $version) {
        throw new RuntimeException("Migration version mismatch for {$version}.");
    }
    MigrationChecksums::verify($version, $checksum, $existing === false ? false : $existing['checksum']);

    if ($existing !== false) {
        echo "Already applied: {$version}\n";
        continue;
    }

    $expandedSql = str_replace('{{prefix}}', $prefix, $sql);
    $statements = preg_split('/;\s*(?:\r?\n|$)/', $expandedSql) ?: [];
    foreach ($statements as $statement) {
        $statement = trim($statement);
        if ($statement !== '' && !preg_match('/^--[^\n]*$/', $statement)) {
            $pdo->exec($statement);
        }
    }

    $record = $pdo->prepare("INSERT INTO {$migrationTable} (version, checksum) VALUES (?, ?)");
    $record->execute([$version, $checksum]);
    echo "Applied: {$version}\n";
}

echo "Migrations complete.\n";
