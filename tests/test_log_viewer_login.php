<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use kirde\KobametalBot\Helpers\PublicEntrypoints;
require dirname(__DIR__).'/Helpers/PublicEntrypoints.php';

// PHP's built-in server ignores Apache SetEnv, as can a nested FastCGI endpoint.
$work = preg_replace('/^[A-Za-z]:/', '', str_replace('\\', '/', sys_get_temp_dir())).'/viewer-login-'.bin2hex(random_bytes(6));
$root = $work.'/engine';
$file = $work.'/platform.php';
$server = null;
try {
    foreach (['engine/Helpers', 'engine/log-viewer', 'runtime/logs'] as $dir) { mkdir($work.'/'.$dir, 0700, true); }
    foreach (['public-entrypoints.json', 'log-viewer/api.php', 'Helpers/RuntimeConfig.php', 'Helpers/PublicEntrypoints.php',
        'Helpers/BotProfile.php', 'Helpers/ModuleRegistry.php', 'Helpers/PlatformConfig.php', 'Helpers/LoginThrottle.php', 'Helpers/RapidApiLog.php',
        'Helpers/LogArchive.php', 'Helpers/LogPreview.php', 'Helpers/SpotifyLog.php'] as $path) {
        copy(dirname(__DIR__).'/'.$path, $root.'/'.$path);
    }
    touch($root.'/index.php');
    touch($root.'/log-viewer/index.php');
    touch($work.'/runtime/logs/instaLog_2026-01.txt');
    file_put_contents($root.'/config.php', "<?php return ['logViewerPassword'=>'obsolete'];");
    $registry = ['version'=>2, 'bots'=>[], 'deployment'=>['engineRoot'=>$root],
        'shared'=>['logViewerPassword'=>'fixture', 'runtimeRoot'=>$work.'/runtime']];
    file_put_contents($file, '<?php return '.var_export($registry, true).';');
    PublicEntrypoints::install($root, $file);

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $env = getenv();
    unset($env['BOT_CONFIG_FILE'], $env['BOT_PLATFORM_CONFIG_FILE'], $env['REDIRECT_BOT_PLATFORM_CONFIG_FILE'], $env['BOT_ID']);
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path='.$work, '-d', 'opcache.enable_cli=0', '-S', $address, '-t', $root],
        [['pipe', 'r'], ['file', $work.'/server.log', 'w'], ['file', $work.'/server.log', 'a']], $pipes, $work, $env);
    for ($i = 0; $i < 50 && !($up = @stream_socket_client('tcp://'.$address)); $i++) { usleep(100000); }
    if (!$up) { throw new RuntimeException('Local viewer server did not start'); }
    fclose($up);

    $client = curl_init();
    curl_setopt_array($client, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_COOKIEFILE=>'', CURLOPT_PROXY=>'', CURLOPT_TIMEOUT=>5,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json']]);
    $request = static function (string $action, int $status, ?string $password = null) use ($client, $address, $work): array {
        curl_setopt($client, CURLOPT_URL, "http://$address/log-viewer/api.php?action=$action");
        if ($password === null) { curl_setopt($client, CURLOPT_HTTPGET, true); }
        else { curl_setopt($client, CURLOPT_POSTFIELDS, json_encode(['password'=>$password])); }
        $body = curl_exec($client);
        $actual = curl_getinfo($client, CURLINFO_HTTP_CODE);
        if ($actual !== $status || !is_string($body) || str_contains($body, basename($work))) {
            throw new RuntimeException("Unexpected viewer response for $action (HTTP $actual, expected $status)");
        }
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    };
    $request('login', 401, 'obsolete');
    $request('init', 401);
    $request('entry', 401);
    $request('download', 401);
    $request('login', 200, 'fixture');
    if (($request('status', 200)['authenticated'] ?? false) !== true
        || ($request('init', 200)['availableLogs']['instaLog'] ?? []) !== ['2026-01']
        || !is_file($work.'/runtime/data/log-viewer-logins.json')) {
        throw new RuntimeException('Viewer must use the shared registry, session and runtime');
    }
    $request('logout', 200);
    unset($registry['shared']['runtimeRoot']);
    file_put_contents($file, '<?php return '.var_export($registry, true).';');
    if (empty($request('login', 503, 'fixture')['error'])) { throw new RuntimeException('Missing runtime error'); }
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    if (is_dir($work)) {
        $files = new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($work);
    }
}
echo "log_viewer_login=passed\n";
