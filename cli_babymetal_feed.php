<?php

declare(strict_types=1);

use kirde\KobametalBot\BabymetalFeed;

require __DIR__ . '/vendor/autoload.php';

$config = include __DIR__ . '/config.php';
$dryRun = in_array('--dry-run', $argv, true);
$prime = in_array('--prime', $argv, true);
$lockPath = (string)($config['babymetalFeedLock'] ?? sys_get_temp_dir() . '/kobametal-babymetal-feed.lock');
$lock = fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, "already_running=1\n");
    exit(0);
}

try {
    $result = (new BabymetalFeed($config))->run($dryRun, $prime);
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_UNICODE) . PHP_EOL);
} catch (Throwable $error) {
    fwrite(STDERR, 'feed_error=' . $error::class . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
