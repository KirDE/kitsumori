<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\RuntimeConfig;
$c=RuntimeConfig::load();if(($c['memory']['enabled']??true)===false)exit;
// Expensive extraction must not hold the platform queue or delay feeds/guards/statistics.
// The child inherits the selected BOT_ID and registry; its per-bot flock prevents overlap.
$log=RuntimeConfig::path('logs',__DIR__.'/logs').'/memory-worker-'.hash('sha256',RuntimeConfig::botName($c)).'.log';
$h=fopen($log,'a');if(!$h)throw new RuntimeException('Memory log unavailable');chmod($log,0600);fclose($h);
$command=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/cli_memory_worker.php').' >> '.escapeshellarg($log).' 2>&1 < /dev/null &';
exec($command,$out,$code);if($code!==0)throw new RuntimeException('Memory worker dispatch failed');echo "memory_dispatch=started\n";
