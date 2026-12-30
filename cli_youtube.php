<?php
declare(strict_types=1);

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\{PlatformDeployment, PlatformGate, RuntimeConfig, YoutubeQueue};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/vendor/autoload.php';
umask(0077);
ini_set('display_errors', '0');
ini_set('log_errors', '0');

try {
    $platform = PlatformDeployment::read();
    $shared = $platform['shared'];
    if ($platform['version'] !== 2 || !isset($shared['youtubeNas'])) {
        throw new RuntimeException('NAS disabled');
    }
    $dir = YoutubeQueue::directory($shared);
    if ($argc === 2 && $argv[1] === '--serve') {
        // One dispatcher even during supervisor restarts. Pass the lock to the child too.
        $lock = fopen("$dir/dispatcher.lock", 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { throw new RuntimeException('Already running'); }
        $proc = proc_open(['node', __DIR__.'/scripts/libreget/broker.cjs'],
            [0=>['pipe','r'], 1=>STDOUT, 2=>STDERR, 3=>$lock], $pipes);
        if (!$proc) { throw new RuntimeException('Cannot start dispatcher'); }
        fwrite($pipes[0], json_encode(['dir'=>$dir, 'php'=>PHP_BINARY, 'cli'=>__FILE__] + $shared['youtubeNas'], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        exit(proc_close($proc));
    }

    $id = $argv[2] ?? '';
    if ($argc !== 3 || $argv[1] !== '--job' || !preg_match('/^\d{16}-[a-f0-9]{32}$/D', $id)) {
        throw new InvalidArgumentException('Invalid job');
    }
    PlatformGate::enter($shared);
    // A previous PHP child can outlive a dispatcher crash.
    $worker = fopen("$dir/worker.lock", 'c');
    if (!$worker || !flock($worker, LOCK_EX)) { throw new RuntimeException('Worker lease unavailable'); }
    $path = "$dir/$id.job";
    $job = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    RuntimeConfig::selectBot(YoutubeQueue::owner($platform, $job['bot_name']));
    $config = RuntimeConfig::load();
    if (!isset($config['youtubeNas']) || YoutubeQueue::directory($config) !== $dir) {
        throw new RuntimeException('Invalid job owner or source');
    }
    $bot = new Bot($config);
    $bot->db = $bot->initDatabase();
    echo json_encode(YoutubeQueue::process($dir, $id, $job, $bot), JSON_THROW_ON_ERROR);
} catch (Throwable) {
    fwrite(STDERR, "youtube_worker=failed\n");
    exit(1);
}
