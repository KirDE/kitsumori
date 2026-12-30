<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\{MusicCatalogueSync, PlatformConfig, PlatformDeployment, PlatformGate, PlatformRegistry};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/vendor/autoload.php';

ini_set('display_errors', '0');
ini_set('log_errors', '0');
$botId = getenv('BOT_ID');
if ($botId === false || $botId === '' || !in_array($argc, [2,3], true)
    || ($argc === 3 && $argv[2] !== '--preview')) {
    fwrite(STDERR, "Usage: BOT_ID=... php cli_music_sync.php PROFILE [--preview]\n");
    exit(2);
}
$profile = $argv[1];
$preview = $argc === 3;
$stage = 'settings';
try {
    $platform = PlatformDeployment::read();
    // Pending jobs may have been disabled or retargeted since the tick that queued them.
    if (!MusicCatalogueSync::enabled($platform, $botId, $profile)) {
        echo "music_sync=inactive\n";
        exit;
    }
    PlatformGate::enter($platform['shared']);
    $revision = $platform['_platformRevision'] ?? null;
    if (!is_int($revision)) throw new RuntimeException('Database settings required');
    $songs = $platform['profiles'][$profile]['songs'] ?? [];
    $stage = 'scan';
    $add = MusicCatalogueSync::additions($platform['shared']['runtimeRoot'], $songs, time());
    if ($preview || !$add) {
        printf("music_sync=%s additions=%d revision=%d\n", $preview ? 'preview' : 'unchanged', count($add), $revision);
        exit;
    }

    // Coordinate with bootstrap replacement. An intervening settings update
    // causes a revision conflict and a retry using a fresh snapshot.
    $stage = 'publish';
    $file = $platform['_registryFile'];
    $lock = fopen(dirname($file), 'r');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Registry lock unavailable');
    try {
        $registry = new PlatformRegistry(PlatformConfig::bootstrap($file));
        $saved = $registry->update($revision, [
            ['path'=>['profiles',$profile,'songs'], 'value'=>array_merge($songs, $add)],
        ]);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    printf("music_sync=updated added=%d revision=%d\n", count($add), $saved['revision']);
} catch (Throwable) {
    fwrite(STDERR, "music_sync=failed stage=".$stage.PHP_EOL);
    exit(1);
}
