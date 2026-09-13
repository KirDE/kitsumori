<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\OriginalMediaLogBackfill;
use kirde\KobametalBot\Helpers\OriginalMediaRepository;

require __DIR__ . '/vendor/autoload.php';

$apply = in_array('--apply', $argv, true);
$force = in_array('--force', $argv, true);
$requireResults = in_array('--require-results', $argv, true);
$marker = __DIR__ . '/data/original-media-backfill-v1.done.json';

if (($apply || $requireResults) && !$force && is_file($marker)) {
    echo "backfill=already_completed\n";
    exit(0);
}

$config = include __DIR__ . '/config.php';
$pdo = new PDO(
    'mysql:host=localhost;dbname=ingress_missions;charset=utf8mb4;port=' . (int)($config['dbPort'] ?? 3306),
    (string)$config['dbUser'],
    (string)$config['dbPass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$repository = new OriginalMediaRepository($pdo, (string)($config['dbPrefix'] ?? ''), __DIR__);
$botName = '@' . (string)($config['botName'] ?? '');

$files = glob(__DIR__ . '/logs/log_*.txt') ?: [];
sort($files, SORT_STRING);
$seen = [];
$found = 0;
$available = 0;
$stored = 0;

foreach ($files as $file) {
    foreach (OriginalMediaLogBackfill::extractFile($file) as $mapping) {
        $found++;
        $key = (string)$mapping['chat_id'] . ':' . $mapping['message_id'];
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        if ($repository->metadata($mapping['path']) === null) {
            continue;
        }
        $available++;
        if ($apply && $repository->remember(
            $botName,
            $mapping['chat_id'],
            $mapping['message_id'],
            $mapping['path'],
            OriginalMediaRepository::inferSourceKind($mapping['path'])
        )) {
            $stored++;
        }
    }
}

$summary = [
    'mode' => $apply ? 'apply' : 'dry-run',
    'log_files' => count($files),
    'mappings_found' => $found,
    'unique_mappings' => count($seen),
    'source_files_available' => $available,
    'rows_stored' => $stored,
];
echo json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";

$safetyPassed = $files !== [] && $found > 0 && $available > 0 && (!$apply || $stored > 0);
if (($apply || $requireResults) && !$safetyPassed) {
    throw new RuntimeException('Backfill safety check failed; completion marker was not written.');
}

if ($apply) {
    $directory = dirname($marker);
    if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create backfill marker directory.');
    }
    if (file_put_contents($marker, json_encode($summary, JSON_PRETTY_PRINT) . "\n", LOCK_EX) === false) {
        throw new RuntimeException('Unable to write backfill completion marker.');
    }
}
