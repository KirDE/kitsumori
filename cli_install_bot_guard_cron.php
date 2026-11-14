<?php

declare(strict_types=1);

// Run after deployment as the site's Unix user. Preserve every unrelated cron entry.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__.'/vendor/autoload.php';
$config=\kirde\KobametalBot\Helpers\RuntimeConfig::load();
$instance=(string)($config['instanceId']??$config['botName']);
if (!preg_match('/^[a-z0-9_-]+$/D',$instance)) { throw new RuntimeException('Invalid instance ID'); }
$marker='# '.$instance.'-bot-guard';
$command = '* * * * * cd ' . escapeshellarg(__DIR__) . ' && '
    . 'env -u BOT_ID BOT_CONFIG_FILE=' . escapeshellarg(\kirde\KobametalBot\Helpers\RuntimeConfig::configFile()) . ' ' . escapeshellarg(PHP_BINARY) . ' cli_bot_guard.php >> ' . escapeshellarg(\kirde\KobametalBot\Helpers\RuntimeConfig::path('logs',__DIR__.'/logs').'/bot-guard.log') . ' 2>&1 ' . $marker;
exec('crontab -l 2>/dev/null', $lines, $status);
if (!in_array($status, [0, 1], true)) {
    throw new RuntimeException('Cannot read crontab');
}
$entries = array_values(array_filter($lines, fn($line) => !str_ends_with(trim($line), $marker)));
$entries[] = $command;
$expected = implode(PHP_EOL, $entries) . PHP_EOL;
if (implode(PHP_EOL, $lines) . PHP_EOL !== $expected) {
    $backup = \kirde\KobametalBot\Helpers\RuntimeConfig::path('data',__DIR__.'/data') . '/bot-guard-crontab.before';
    if (!file_exists($backup)) {
        if (file_put_contents($backup, implode(PHP_EOL, $lines) . PHP_EOL) === false || !chmod($backup, 0600)) {
            throw new RuntimeException('Cannot back up crontab');
        }
    }
    $process = proc_open(['crontab', '-'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot install crontab');
    }
    fwrite($pipes[0], $expected);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Crontab installation failed');
    }
}
exec('crontab -l 2>/dev/null', $verified, $status);
if ($status !== 0 || implode(PHP_EOL, $verified) . PHP_EOL !== $expected) {
    throw new RuntimeException('Crontab verification failed');
}
echo "bot_guard_cron=verified\n";
