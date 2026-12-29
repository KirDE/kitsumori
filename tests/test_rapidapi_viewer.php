<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Each request runs the actual endpoint, which exits after sending its response.
if (($argv[1] ?? '') === '--request') {
    putenv('BOT_PLATFORM_CONFIG_FILE='.$argv[2].'/config.php');
    session_start(['save_path' => $argv[2]]);
    $_SESSION['log_viewer_auth'] = true;
    parse_str($argv[3], $_GET);
    require dirname(__DIR__).'/log-viewer/api.php';
}

function viewerEntries(string $root, string $filter = ''): array
{
    $query = 'action=get_entries&type=instaLog&month=2026-01&'.$filter;
    $process = proc_open([PHP_BINARY, __FILE__, '--request', $root, $query], [1 => ['pipe', 'w']], $pipes);
    $json = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0) { throw new RuntimeException('Log viewer failed'); }
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

function viewerCheck(bool $ok, string $why): void
{
    if (!$ok) { throw new RuntimeException($why); }
}

$root = preg_replace('/^[A-Za-z]:/', '', str_replace('\\', '/', sys_get_temp_dir())).'/viewer-'.bin2hex(random_bytes(6));
mkdir($root.'/logs', 0700, true);
$path = $root.'/logs/instaLog_2026-01.txt';
try {
    $config = ['runtimeRoot' => $root, 'logViewerPassword' => 'fixture',
        'instaDownloaderRapidApiKeys' => ['fixture-hidden-echo']];
    file_put_contents($root.'/config.php', '<?php return '.var_export($config, true).';');
    $success = '{"id":18446744073709551615,"caption":"'.str_repeat('x', 65536).'",'
        .'"contents":[{"videos":[{"label":"360p"},{"label":"1080p"}],"metadata":{},'
        .'"renderableVideos":[{"renderConfig":{"executionUrl":"https://render.example/start/42?quality=hd",'
        .'"sseStatusUrl":"https://render.example/events/42"}}]}]}';
    $failure = '{"error":{"code":"not_found","message":"Retry later","api_key":"fixture-hidden-header","echo":"fixture-hidden-echo"}}';
    $plain = "Bad gateway\n2026-01-03 01:02:03;still part of the same body";
    $base = ['event' => 'rapidapi_metadata_attempt', 'attempt_type' => 'initial', 'attempt_number' => 1,
        'key_slot' => 1, 'http_status' => 200, 'curl_error' => 0, 'success' => false];
    $attempts = [
        ['success' => true], // Historical summary without a response.
        ['http_status' => 0, 'curl_error' => 28, 'transport_error' => 'Connection timed out'],
        ['http_status' => 502, 'response_body' => $plain],
        ['error_code' => 'not_found', 'response_body' => $failure],
        ['success' => true, 'attempt_number' => 2, 'attempt_type' => 'same_key_retry', 'response_body' => $success],
    ];
    foreach ($attempts as $i => $attempt) {
        file_put_contents($path, "2026-01-01 10:00:0$i;".json_encode($attempt + $base, JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
    }
    file_put_contents($path, "2026-01-01 09:00:00;Download\r\nline one\r\nline two\r\n", FILE_APPEND);

    $page = viewerEntries($root);
    viewerCheck($page['total'] === 6 && !str_contains(json_encode($page), 'fixture-hidden'),
        'one entry per attempt, no credentials in raw or display fields');
    [$retry, $error, $text, $transport, $legacy, $progress] = $page['entries'];
    viewerCheck($retry['timestamp'] === '2026-01-01 10:00:04' && $retry['badge'] === 'success'
        && str_contains($retry['title'], 'HTTP 200') && str_contains($retry['subtitle'], 'Attempt #2')
        && $retry['content'] === $success,
        'successful retry retains both render URLs, all variants, empty objects and exact numeric IDs');
    viewerCheck($error['badge'] === 'error' && str_contains($error['title'], 'HTTP 200')
        && json_decode($error['content'], true)['error']['message'] === 'Retry later',
        'provider error with HTTP 200 remains separately readable');
    viewerCheck($text['content'] === $plain && str_contains($text['title'], '502'), 'plain text survives verbatim');
    viewerCheck($transport['content'] === 'Connection timed out' && $transport['badge'] === 'error', 'transport error');
    viewerCheck($legacy['response_label'] === 'Attempt summary', 'older summaries remain readable');
    viewerCheck($progress['content'] === "line one\r\nline two", 'out-of-order multiline logs remain intact');
    $filtered = viewerEntries($root, 'level=error&limit=1&page=2');
    viewerCheck($filtered['total'] === 3 && $filtered['entries'] === [$text], 'pagination after filtering by outcome');
    viewerCheck(viewerEntries($root, 'search=1080p')['entries'] === [$retry], 'search finds the final variant');
} finally {
    foreach (glob($root.'/sess_*') as $session) { unlink($session); }
    unlink($path);
    unlink($root.'/config.php');
    rmdir($root.'/logs');
    rmdir($root);
}
echo "rapidapi_viewer_checks=passed\n";
