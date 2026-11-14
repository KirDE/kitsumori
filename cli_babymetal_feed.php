<?php

declare(strict_types=1);
require_once __DIR__.'/Helpers/RuntimeConfig.php';

use kirde\KobametalBot\BabymetalFeed;

require __DIR__ . '/vendor/autoload.php';

$config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
if (!in_array('koba',$config['allowedProfiles']??[$config['botProfile']??'koba'],true)) { echo "profile_job=disabled\n"; exit; }
$dryRun = in_array('--dry-run', $argv, true);
$prime = in_array('--prime', $argv, true);
$lockPath = (string)($config['babymetalFeedLock'] ?? \kirde\KobametalBot\Helpers\RuntimeConfig::path('data',__DIR__.'/data') . '/babymetal-feed.lock');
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
