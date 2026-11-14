<?php

declare(strict_types=1);
require_once __DIR__.'/Helpers/RuntimeConfig.php';

use kirde\KobametalBot\Helpers\OriginalMediaLogBackfill;
use kirde\KobametalBot\Helpers\OriginalMediaRepository;

require __DIR__ . '/vendor/autoload.php';

$apply = in_array('--apply', $argv, true);
$force = in_array('--force', $argv, true);
$requireResults = in_array('--require-results', $argv, true);
$marker = \kirde\KobametalBot\Helpers\RuntimeConfig::path('data',__DIR__.'/data') . '/original-media-backfill.done.json';
$backfillSchema = 2;

if (($apply || $requireResults) && !$force && is_file($marker)) {
    $completed = json_decode((string)file_get_contents($marker), true);
    if (is_array($completed) && (int)($completed['backfill_schema'] ?? 0) >= $backfillSchema) {
        echo "backfill=already_completed\n";
        exit(0);
    }
}

$config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
$pdo = new PDO(
    'mysql:host=localhost;dbname=ingress_missions;charset=utf8mb4;port=' . (int)($config['dbPort'] ?? 3306),
    (string)$config['dbUser'],
    (string)$config['dbPass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$repository = new OriginalMediaRepository($pdo, (string)($config['dbPrefix'] ?? ''), __DIR__);
$botName = '@' . (string)($config['botName'] ?? '');
$basenameIndex = $repository->buildManagedImageBasenameIndex();

$files = glob(\kirde\KobametalBot\Helpers\RuntimeConfig::path('logs',__DIR__.'/logs') . '/log_*.txt') ?: [];
sort($files, SORT_STRING);
$seen = [];
$found = 0;
$direct = 0;
$relocated = 0;
$ambiguous = 0;
$missing = 0;
$stored = 0;

foreach ($files as $file) {
    foreach (OriginalMediaLogBackfill::extractFile($file) as $mapping) {
        $found++;
        $key = (string)$mapping['chat_id'] . ':' . $mapping['message_id'];
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $resolved = $repository->resolveBackfillPath($mapping['path'], $basenameIndex);
        if ($resolved['status'] === 'ambiguous') {
            $ambiguous++;
            continue;
        }
        if ($resolved['status'] === 'missing' || $resolved['path'] === null) {
            $missing++;
            continue;
        }
        if ($resolved['status'] === 'direct') {
            $direct++;
        } else {
            $relocated++;
        }
        if ($apply && $repository->remember(
            $botName,
            $mapping['chat_id'],
            $mapping['message_id'],
            $resolved['path'],
            OriginalMediaRepository::inferSourceKind($resolved['path'])
        )) {
            $stored++;
        }
    }
}

$summary = [
    'mode' => $apply ? 'apply' : 'dry-run',
    'backfill_schema' => $backfillSchema,
    'log_files' => count($files),
    'mappings_found' => $found,
    'unique_mappings' => count($seen),
    'source_files_direct' => $direct,
    'source_files_relocated' => $relocated,
    'source_files_ambiguous' => $ambiguous,
    'source_files_missing' => $missing,
    'source_files_available' => $direct + $relocated,
    'rows_stored' => $stored,
];
echo json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";

$safetyPassed = $files !== [] && $found > 0 && ($direct + $relocated) > 0 && (!$apply || $stored > 0);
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
