<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Runs the real deployment helper against a temporary directory and a local web server.
$checks = 0;
function runtimeCheck(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) { throw new RuntimeException('FAILED: ' . $label); }
    $checks++;
}

$work = str_replace('\\', '/', sys_get_temp_dir()) . '/engine-runtime-' . bin2hex(random_bytes(6));
$work = preg_replace('/^[A-Za-z]:/', '', $work);
$root = $work . '/root';
mkdir($root, 0755, true);
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket, false);
fclose($socket);
file_put_contents($work . '/config.php', '<?php return ' . var_export(['version' => 2,
    'shared' => ['migrationMarker' => $work . '/marker', 'migrationGate' => $work . '/gate', 'runtimeRoot' => $work,
        'mediaDownloader' => 'rapidapi'],
    'deployment' => ['engineRoot' => $root, 'webhookUrl' => "http://$address/"]], true) . ';');
// With fixture.json present the server answers like a website on another PHP version.
file_put_contents($work . '/router.php', '<?php if (is_file(__DIR__ . "/fixture.json")) { readfile(__DIR__ . "/fixture.json"); return; }
    if (!is_file($_SERVER["DOCUMENT_ROOT"] . $_SERVER["SCRIPT_NAME"])) { http_response_code(404); return; } return false;');
$server = proc_open([PHP_BINARY, '-S', $address, '-t', $root, $work . '/router.php'],
    [['pipe', 'r'], ['file', $work . '/server.log', 'w'], ['file', $work . '/server.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !($up = @stream_socket_client('tcp://' . $address)); $i++) { usleep(100000); }

$deploy = static function (array $require, array $files = []) use ($work, $root): string {
    file_put_contents($work . '/composer.json', json_encode(['require' => $require]));
    exec('tar -czf ' . escapeshellarg($work . '/package.tar.gz') . ' -C ' . escapeshellarg($work) . ' composer.json ' .
        implode(' ', array_map('escapeshellarg', $files)), $ignored, $status);
    runtimeCheck($status === 0, 'package created');
    $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/cli_deploy_package.php', '--package=' . $work . '/package.tar.gz', '--root=' . $root],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $work, ['BOT_PLATFORM_CONFIG_FILE' => $work . '/config.php'] + getenv());
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    runtimeCheck((proc_close($process) === 0) === (bool)$files, 'only a complete fixture is deployed: '.$output);
    return $output;
};
$refused = static function (string $output, string $reason) use ($work, $root): void {
    runtimeCheck(str_contains($output, $reason), $reason);
    runtimeCheck(scandir($root) === ['.', '..'] && !is_file($work . '/marker'), 'nothing changed: ' . $reason);
};
try {
    $legacy = require $work.'/config.php';
    $local = $legacy;
    unset($local['shared']['mediaDownloader']);
    $path = getenv('PATH');
    mkdir($work.'/bin');
    symlink('/usr/bin/tar', $work.'/bin/tar');
    symlink('/usr/bin/gzip', $work.'/bin/gzip');
    file_put_contents($work.'/config.php', '<?php return '.var_export($local,true).';');
    putenv('PATH='.$work.'/bin');
    $refused($deploy(['php'=>'>=8.4.1']), 'Command line LibreGet dependencies unavailable');
    foreach (['libreget-cli','yt-dlp','node','ffmpeg','ffprobe'] as $name) {
        symlink('/usr/bin/true', $work.'/bin/'.$name);
    }
    putenv('PATH='.$work.'/bin:'.$path);
    file_put_contents($work.'/fixture.json', '{"php":"8.4.30","missing":[],"libreget":false}');
    $refused($deploy(['php'=>'>=8.4.1']), 'Website LibreGet dependencies unavailable');
    unlink($work.'/fixture.json');
    putenv('PATH='.$path);
    file_put_contents($work.'/config.php', '<?php return '.var_export($legacy,true).';');
    $refused($deploy(['php' => '>=99.0']), 'Command line uses PHP ' . PHP_VERSION);
    $refused($deploy(['php' => '>=8.1', 'ext-fixture' => '*']), 'Command line PHP lacks extensions: fixture');
    $refused($deploy(['php' => '^8.1']), 'Package PHP requirement unavailable');
    file_put_contents($work . '/fixture.json', '{"php":"8.3.30","missing":[]}');
    $refused($deploy(['php' => '>=8.4.1']), 'Website uses PHP 8.3.30, but 8.4.1 is required');
    file_put_contents($work . '/fixture.json', '{"php":"8.4.30","missing":["intl"]}');
    $refused($deploy(['php' => '>=8.4.1']), 'Website PHP lacks extensions: intl');
    file_put_contents($work . '/fixture.json', 'Not found');
    $refused($deploy(['php' => '>=8.4.1']), 'Website PHP version could not be checked');
    unlink($work . '/fixture.json');
    // The real probe answers now, so the helper goes on and unpacks the package.
    $deploy(['php' => '>=8.4.1']);
    runtimeCheck(is_file($root . '/composer.json') && glob($root . '/runtime-check-*') === [], 'a suitable server passes and keeps no probe');

    $files = ['Helpers', 'public-entrypoints.json', 'index.php', 'cli_platform.php', 'cli_install_bot_guard_cron.php'];
    mkdir($work.'/Helpers');
    foreach (['PublicEntrypoints', 'ReleaseFiles'] as $name) {
        copy(dirname(__DIR__).'/Helpers/'.$name.'.php', $work.'/Helpers/'.$name.'.php');
    }
    file_put_contents($work.'/public-entrypoints.json', '["index.php"]');
    foreach (array_slice($files, 2) as $script) { file_put_contents($work.'/'.$script, '<?php exit(0);'); }
    mkdir($work.'/vendor');
    mkdir($work.'/old');
    foreach (['vendor/obsolete.php', 'old/keep.php', 'deleted.php', 'edited.php'] as $path) {
        file_put_contents($work.'/'.$path, '<?php // fixture');
    }
    file_put_contents($root.'/operator.txt', 'preserve');
    $deploy(['php'=>'>=8.4.1'], [...$files, 'vendor', 'old', 'deleted.php', 'edited.php']);
    runtimeCheck(is_file($root.'/vendor/obsolete.php') && is_file($root.'/deleted.php'), 'initial inventory');
    file_put_contents($root.'/edited.php', 'operator edit');
    rename($root.'/old', $work.'/external');
    symlink($work.'/external', $root.'/old');
    $report = $deploy(['php'=>'>=8.4.1'], $files);
    runtimeCheck(str_contains($report, 'obsolete_release_files_removed=2') && !file_exists($root.'/deleted.php')
        && !file_exists($root.'/vendor/obsolete.php'), 'retired code and vendor removed');
    runtimeCheck(is_file($work.'/external/keep.php') && file_get_contents($root.'/operator.txt')==='preserve'
        && file_get_contents($root.'/edited.php')==='operator edit' && is_file($root.'/.htaccess'), 'local files and links preserved');
} finally {
    if ($up) { fclose($up); }
    proc_terminate($server);
    proc_close($server);
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        if ($item->isLink() || !$item->isDir()) { unlink($item->getPathname()); }
        else { rmdir($item->getPathname()); }
    }
    rmdir($work);
}
echo "deploy_runtime_checks=$checks passed\n";
