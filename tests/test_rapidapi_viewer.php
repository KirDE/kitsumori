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

function viewerRequest(string $root, string $action, array $params = []): string
{
    if ($action !== 'init') { $params += ['type' => 'instaLog', 'month' => '2026-01']; }
    $query = http_build_query(['action' => $action] + $params, '', '&', PHP_QUERY_RFC3986);
    $process = proc_open([PHP_BINARY, __FILE__, '--request', $root, $query], [1 => ['pipe', 'w']], $pipes);
    $body = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0) { throw new RuntimeException('Log viewer failed'); }
    viewerCheck(!str_contains($body, 'fixture-hidden'), "Credentials exposed by $action");
    return $body;
}

function viewerEntries(string $root, array $filter = []): array
{
    $json = viewerRequest($root, 'get_entries', $filter);
    viewerCheck(strlen($json) < 65536, 'The fixture page should contain only compact summaries');
    $page = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    viewerCheck(isset($page['entries'], $page['total']), 'Entries and total required');
    foreach ($page['entries'] as $entry) {
        viewerCheck(is_string($entry['id'] ?? null) && $entry['id'] !== '' && is_int($entry['bytes'] ?? null)
            && !array_key_exists('content', $entry) && !array_key_exists('raw_meta', $entry),
            'Each summary must have a stable ID and size without raw headers or response bodies');
    }
    return $page;
}

function viewerPart(string $root, array $entry, int $part = 0): array
{
    $json = viewerRequest($root, 'entry', ['id' => $entry['id'], 'part' => $part]);
    $result = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    viewerCheck(($result['part'] ?? null) === $part && is_int($result['parts'] ?? null) && $result['parts'] > $part
        && is_string($result['content'] ?? null) && mb_check_encoding($result['content'], 'UTF-8')
        && strlen($result['content']) <= 32768 + 3, 'Expected one bounded UTF-8 part');
    return $result;
}

function viewerCheck(bool $ok, string $why): void
{
    if (!$ok) { throw new RuntimeException($why); }
}

$root = preg_replace('/^[A-Za-z]:/', '', str_replace('\\', '/', sys_get_temp_dir())).'/viewer-'.bin2hex(random_bytes(6));
mkdir($root.'/logs', 0700, true);
$path = $root.'/logs/instaLog_2026-01.txt';
try {
    $config = ['runtimeRoot' => $root, 'logViewerPassword' => 'fixture', 'rapidApiSpotifyKey'=>'fixture-hidden-spotify',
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
    viewerCheck($page['total'] === 6, 'one entry per attempt');
    [$retry, $error, $text, $transport, $legacy, $progress] = $page['entries'];
    $retryPart = viewerPart($root, $retry);
    viewerCheck($retry['timestamp'] === '2026-01-01 10:00:04' && $retry['badge'] === 'success'
        && str_contains($retry['title'], 'HTTP 200') && str_contains($retry['subtitle'], 'Attempt #2')
        && is_array($retryPart['media'] ?? null) && $retryPart['content'] === substr($success, 0, 32768)
        && $retry['bytes'] === strlen($success) && viewerRequest($root, 'download', ['id' => $retry['id']]) === $success,
        'successful retry retains both render URLs, all variants, empty objects and exact numeric IDs');
    viewerCheck($error['badge'] === 'error' && str_contains($error['title'], 'HTTP 200')
        && json_decode(viewerPart($root, $error)['content'], true)['error']['message'] === 'Retry later',
        'provider error with HTTP 200 remains separately readable');
    viewerCheck(viewerPart($root, $text)['content'] === $plain && str_contains($text['title'], '502'), 'plain text survives verbatim');
    viewerCheck(viewerPart($root, $transport)['content'] === 'Connection timed out' && $transport['badge'] === 'error', 'transport error');
    viewerCheck($legacy['response_label'] === 'Attempt summary', 'older summaries remain readable');
    viewerCheck(viewerPart($root, $progress)['content'] === "line one\r\nline two", 'out-of-order multiline logs remain intact');
    $filtered = viewerEntries($root, ['level' => 'error', 'limit' => 1, 'page' => 2]);
    viewerCheck($filtered['total'] === 3 && $filtered['entries'] === [$text], 'pagination after filtering by outcome');
    viewerCheck(viewerEntries($root, ['search' => '1080p'])['entries'] === [$retry], 'search finds the final variant');

    // Both prefixed files start at offset zero. The same month also has an unprefixed log.
    $firstPath = $root.'/logs/aB18cDEF-instaLog_2026-01.txt';
    $secondPath = $root.'/logs/'.str_repeat('cafe', 16).'-instaLog_2026-01.txt';
    $archived = static fn(string $at, string $body): string => "2026-01-01 $at;".json_encode(
        ['response_body' => $body] + $base, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
    )."\n";
    file_put_contents($firstPath, $archived('09:30:00', 'archived source A'));
    file_put_contents($secondPath, $archived('10:30:00', 'archived source B'));
    file_put_contents($root.'/logs/aB18cDEF-instaLog_2025-12.txt', "2025-12-01 12:00:00;Download\nprevious month\n");
    $init = json_decode(viewerRequest($root, 'init'), true, flags: JSON_THROW_ON_ERROR);
    viewerCheck($init['logTypes'] === ['instaLog'] && $init['availableLogs'] === ['instaLog' => ['2026-01', '2025-12']],
        'Prefixed sources appear as one type with distinct, descending months');
    $merged = viewerEntries($root);
    $entries = $merged['entries'];
    viewerCheck($merged['total'] === 8 && count(array_unique(array_column($entries, 'id'))) === 8
        && array_column($entries, 'timestamp') === [
            '2026-01-01 10:30:00', '2026-01-01 10:00:04', '2026-01-01 10:00:03', '2026-01-01 10:00:02',
            '2026-01-01 10:00:01', '2026-01-01 10:00:00', '2026-01-01 09:30:00', '2026-01-01 09:00:00',
        ], 'Sort all files together and distinguish identical offsets');
    $archivedPage = viewerEntries($root, ['search' => 'archived source', 'level' => 'error', 'limit' => 1, 'page' => 2]);
    viewerCheck($archivedPage['total'] === 2 && $archivedPage['entries'] === [$entries[6]]
        && viewerPart($root, $entries[6])['content'] === 'archived source A'
        && viewerPart($root, $entries[0])['content'] === 'archived source B',
        'Search, filter and paginate across files, then resolve the selected source');

    // Keep the path, length, offset and timestamp identical across a replacement.
    file_put_contents($firstPath, $archived('09:30:00', 'archived source C'));
    foreach (['entry', 'download'] as $action) {
        $stale = json_decode(viewerRequest($root, $action, ['id' => $entries[6]['id'], 'part' => 0]), true, flags: JSON_THROW_ON_ERROR);
        viewerCheck(!empty($stale['error']) && !isset($stale['content']), "A stale ID cannot resolve to a replacement record via $action");
    }
    $current = viewerEntries($root, ['search' => 'archived source C']);
    viewerCheck($current['total'] === 1 && viewerPart($root, $current['entries'][0])['content'] === 'archived source C',
        'A fresh selection can read the replacement');

    // Start the two-byte letters on an odd offset to split a code point at 32 KiB.
    $prefix = '{"id":18446744073709551615,"caption":"';
    if (strlen($prefix) % 2 === 0) { $prefix .= 'x'; }
    $big = $prefix.str_repeat('Ж', 17300).'граница'.str_repeat('я', 1080000)
        .'","api_key":"fixture-hidden-large","echo":"fixture-hidden-echo","label":"large-tail"}';
    $masked = str_replace(['fixture-hidden-large', 'fixture-hidden-echo'], '[redacted]', $big);
    file_put_contents($secondPath, $archived('11:00:00', $big), FILE_APPEND);
    $page = viewerEntries($root);
    $large = $page['entries'][0];
    viewerCheck($page['total'] === 9 && $large['bytes'] === strlen($masked)
        && viewerEntries($root, ['search' => 'large-tail'])['entries'] === [$large],
        'Multi-megabyte responses stay searchable and report the masked byte count');
    $start = viewerPart($root, $large);
    $next = viewerPart($root, $large, 1);
    viewerCheck($start['parts'] > 64 && $start['parts'] === $next['parts']
        && strlen($start['content']) >= 32765 && strlen($next['content']) >= 32765
        && str_starts_with($masked, $start['content'].$next['content']),
        'Adjacent UTF-8 parts have no gaps, duplication or replacement characters');
    $last = viewerPart($root, $large, $start['parts'] - 1);
    viewerCheck($last['content'] !== '' && str_ends_with($masked, $last['content'])
        && viewerRequest($root, 'download', ['id' => $large['id']]) === $masked,
        'The last part and the complete redacted download preserve Cyrillic text and exact numeric IDs');

    $question = ['model'=>'fixture', 'messages'=>[['role'=>'user', 'content'=>'Exact question?']]];
    $reply = '{"choices":[{"message":{"content":"An answer."}}]}';
    file_put_contents($root.'/logs/gptLog_2026-01.txt', "2026-01-02 01:00:00;".print_r($question, true)
        ."\n2026-01-02 01:00:03;".$reply."\n");
    $ai = viewerEntries($root, ['type'=>'gptLog']);
    viewerCheck(array_column($ai['entries'], 'preview') === [['Answer'=>'An answer.'], ['Question'=>'Exact question?']]
        && viewerRequest($root, 'download', ['type'=>'gptLog', 'id'=>$ai['entries'][0]['id']]) === $reply,
        'Same-line JSON and multiline dumps retain their own previews and full bodies');

    $trace = str_repeat('a', 24);
    $other = str_repeat('b', 24);
    file_put_contents($root.'/logs/gptLog_2026-01.txt', "2026-01-02 02:00:00;[request $trace] ".print_r($question, true)
        ."\n2026-01-02 02:00:01;[request $other] ".'{"input":"Different chat"}'
        ."\n2026-01-02 02:00:02;[response $trace] ".$reply."\n", FILE_APPEND);
    $paired = viewerEntries($root, ['type'=>'gptLog', 'limit'=>1, 'search'=>'Exact question?'])['entries'][0];
    viewerCheck($paired['preview'] === ['Question'=>'Exact question?', 'Answer'=>'An answer.']
        && viewerRequest($root, 'download', ['type'=>'gptLog', 'id'=>$paired['id']]) === $reply,
        'Interleaved conversations pair by trace even across page boundaries, preserving the original response');
    file_put_contents($root.'/logs/0123456789abcdef-gptLog_2026-01.txt', "2026-01-02 02:00:03;[response $trace] ".$reply."\n");
    viewerCheck(viewerEntries($root, ['type'=>'gptLog', 'limit'=>1])['entries'][0]['preview'] === ['Answer'=>'An answer.'],
        'Correlation cannot cross archived sources');

    $update = ['message'=>['from'=>['username'=>'fixture'], 'text'=>'Sample text', 'chat'=>['title'=>'Sample chat']]];
    file_put_contents($root.'/logs/log_2026-01.txt', "2026-01-02 01:00:04;123;fixture;receive;bot_name=test;\n".json_encode($update)."\n");
    $telegram = viewerEntries($root, ['type'=>'log'])['entries'][0];
    viewerCheck($telegram['details']['Bot']==='test' && $telegram['preview']['Message']==='Sample text'
        && str_contains($telegram['title'], 'Sample chat'), 'Telegram messages keep identity and chat context');

    $spotify = ['event'=>'spotify_track_lookup', 'bot_name'=>'@fixture', 'success'=>true, 'http_status'=>200,
        'track_url'=>'https://open.spotify.com/track/EXAMPLE', 'download_available'=>true,
        'data'=>['artists'=>'First, Second', 'title'=>'Example', 'album'=>'Collection']];
    $old = ['success'=>true, 'data'=>['artist'=>'Group', 'title'=>'Older track', 'id'=>'0123456789ABCDEFGHIJKL',
        'downloadLink'=>'https://example.test/stream?signature=fixture-hidden-sign',
        'note'=>'fixture-hidden-spotify']];
    file_put_contents($root.'/logs/spotifyLog_2026-01.txt', "2026-01-03 01:00:00;".print_r($old, true)
        ."\n2026-01-03 01:00:01;".json_encode($spotify)."\n");
    $songs = viewerEntries($root, ['type'=>'spotifyLog'])['entries'];
    viewerCheck(count($songs)===2 && $songs[0]['details']['Bot']==='@fixture'
        && str_contains($songs[0]['title'], 'First, Second — Example') && $songs[0]['details']['Album']==='Collection'
        && $songs[1]['details']['Song']==='Older track', 'Spotify lookup events and legacy track dumps share a preview');
    foreach ($songs as $index=>$song) {
        $ref = ['type'=>'spotifyLog', 'id'=>$song['id']];
        $detail = json_decode(viewerRequest($root, 'entry', $ref), true, flags: JSON_THROW_ON_ERROR);
        $links = $detail['media'][0]['links'] ?? [];
        viewerCheck(count($links)===1 && $links[0]['url']==='https://open.spotify.com/track/'.($index ? '0123456789ABCDEFGHIJKL' : 'EXAMPLE')
            && viewerRequest($root, 'download', $ref)===$detail['content'], 'Only the public Spotify track is linked');
    }
    viewerCheck(viewerEntries($root, ['type'=>'spotifyLog', 'search'=>'Collection'])['entries']===[$songs[0]],
        'Spotify album search');
} finally {
    foreach (glob($root.'/sess_*') as $session) { unlink($session); }
    foreach (glob($root.'/logs/*.txt') as $fixture) { unlink($fixture); }
    unlink($root.'/config.php');
    rmdir($root.'/logs');
    rmdir($root);
}
echo "rapidapi_viewer_checks=passed\n";
