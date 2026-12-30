<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use kirde\KobametalBot\{Bot, ChatGPT, Gemini, Perplex, QwenAI};
use kirde\KobametalBot\Helpers\{LogArchive, OriginalMediaLogBackfill, RuntimeConfig};

require_once dirname(__DIR__).'/Helpers/LogArchive.php';
require_once dirname(__DIR__).'/Helpers/OriginalMediaLogBackfill.php';
require_once dirname(__DIR__).'/Bot.php';

function scopeCheck(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

// Use the authenticated CLI harness shared with the existing viewer API tests.
function scopedRequest(string $root, string $action, array $params = []): string
{
    $query = http_build_query(['action'=>$action] + $params + ['type'=>'log', 'month'=>'2025-01']);
    $process = proc_open([PHP_BINARY, __DIR__.'/test_rapidapi_viewer.php', '--request', $root, $query],
        [1=>['pipe', 'w']], $pipes);
    $body = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    scopeCheck(proc_close($process) === 0 && !str_contains($body, 'fixture-hidden'), "Invalid $action response");
    return $body;
}

function scopedPage(string $root, array $params = []): array
{
    $page = json_decode(scopedRequest($root, 'get_entries', $params), true, flags: JSON_THROW_ON_ERROR);
    scopeCheck(isset($page['entries'], $page['total']), 'Expected summaries and a filtered total');
    return $page;
}

$root = preg_replace('/^[A-Za-z]:/', '', str_replace('\\', '/', sys_get_temp_dir())).'/scope-'.bin2hex(random_bytes(6));
mkdir($root.'/logs', 0700, true);
$alpha = '@Alpha';
$beta = '@Beta';
$platform = [
    'version'=>2,
    'shared'=>['runtimeRoot'=>$root, 'logViewerPassword'=>'fixture-hidden'],
    'bots'=>[
        'first'=>['botName'=>'Renamed', 'storageBotName'=>$alpha],
        'second'=>['botName'=>'Beta'],
    ],
];
try {
    file_put_contents($root.'/config.php', '<?php return '.var_export($platform, true).';');
    $name = $root.'/logs/log_2025-01.txt';
    for ($i = 0; $i < 12; ++$i) {
        $bot = $i % 2 ? $beta : $alpha;
        $time = sprintf('2025-01-02 12:00:%02d', intdiv($i, 2));
        $text = $i % 2 ? 'Question about @Alpha' : 'Done';
        if ($i % 4 < 2) { $text .= ' with error'; }
        file_put_contents($name, "$time;42;fixture;receive;bot_name=$bot;\n$text #$i\n", FILE_APPEND);
    }
    file_put_contents($name, "2025-01-02 12:00:06;42;fixture;receive;\n;bot_name=@Alpha;\n", FILE_APPEND);
    // Interleave with a legacy file at an identical second.
    file_put_contents($root.'/logs/abcd1234-log_2025-01.txt',
        "2025-01-02 12:00:03;42;fixture;receive;bot_name=@Beta;\nArchived\n");
    $init = json_decode(scopedRequest($root, 'init'), true, flags: JSON_THROW_ON_ERROR);
    scopeCheck($init['bots'] === [$alpha, $beta], 'Selector uses stable storage names without exposing the registry');
    $merged = scopedPage($root);
    $rows = $merged['entries'];
    scopeCheck($merged['total'] === 14 && array_column($rows, 'bot') === [
        null, $alpha, $beta, $alpha, $beta, $beta, $alpha, $beta, $alpha, $beta, $alpha, $beta, $alpha, $beta,
    ], 'Timeline orders files by timestamp with stable ties and an explicit unowned record');
    $seen = [];
    foreach ([1, 2, 3] as $page) {
        $params = ['bot'=>$alpha, 'limit'=>2, 'page'=>$page];
        $current = scopedPage($root, $params);
        scopeCheck($current['total'] === 6 && count($current['entries']) === 2
            && $current === scopedPage($root, $params), 'Page and total stable after a reload');
        array_push($seen, ...$current['entries']);
    }
    scopeCheck($seen === array_values(array_filter($rows, fn($row) => $row['bot'] === $alpha)),
        'Scoped pages contain each owned record exactly once');
    scopeCheck(scopedPage($root, ['bot'=>'@Renamed'])['total'] === 0
        && scopedPage($root, ['bot'=>'@alpha'])['total'] === 0
        && scopedPage($root, ['bot'=>$alpha, 'search'=>'Question'])['total'] === 0
        && scopedPage($root, ['bot'=>$beta, 'level'=>'error', 'search'=>'@Alpha', 'page'=>2, 'limit'=>1])['total'] === 3,
        'Ownership is exact, independent of mentions, and combines with search and level');
    foreach ([$rows[0], $rows[2]] as $foreign) {
        foreach (['entry', 'download'] as $action) {
            $denied = scopedRequest($root, $action, ['id'=>$foreign['id'], 'bot'=>$alpha]);
            scopeCheck(isset(json_decode($denied, true)['error']), "Unowned or foreign $action must be denied");
        }
    }

    $trace = str_repeat('a', 24);
    $reply = '{"choices":[{"message":{"content":"An answer."}}]}';
    file_put_contents($root.'/logs/gptLog_2025-01.txt',
        LogArchive::record("[request $trace] ".'{"input":"First question"}', $alpha)
        .LogArchive::record("[request $trace] ".'{"input":"Second question"}', $beta)
        .LogArchive::record("[response $trace] ".$reply, $alpha)
        .LogArchive::record("[response $trace] ".$reply, $beta)
        ."2025-01-02 01:00:00;[response $trace] ".$reply."\n");
    $pairs = scopedPage($root, ['type'=>'gptLog', 'search'=>'An answer.']);
    $questions = [];
    foreach ($pairs['entries'] as $row) {
        $questions[$row['bot'] ?? 'legacy'] = $row['preview']['Question'] ?? null;
    }
    scopeCheck($questions === [$alpha=>'First question', $beta=>'Second question', 'legacy'=>null]
        && scopedPage($root, ['type'=>'gptLog', 'bot'=>$alpha, 'search'=>'Second question'])['total'] === 0,
        'Even matching traces cannot link two owners or tagged and untagged requests');

    $large = json_encode(['contents'=>[['renderableVideos'=>[['renderConfig'=>[
        'executionUrl'=>'https://render.example/start?quality=hd&signature=fixture-hidden',
        'sseStatusUrl'=>'https://render.example/events?mode=sse',
    ]]]]], 'caption'=>str_repeat('Ж', 48000)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $envelope = ['event'=>'rapidapi_metadata_attempt', 'api_version'=>3, 'bot_name'=>$beta, 'response_body'=>$large];
    file_put_contents($root.'/logs/instaLog_2025-01.txt',
        "2025-01-02 02:00:00;".json_encode($envelope)."\n2025-01-02 02:00:01;".'{"bot_name":"@Beta"}'."\n");
    $insta = ['type'=>'instaLog', 'bot'=>$beta];
    $media = scopedPage($root, $insta);
    scopeCheck($media['total'] === 1, 'Only recognized event metadata supplies a bot identity');
    $insta['id'] = $media['entries'][0]['id'];
    $part = json_decode(scopedRequest($root, 'entry', $insta), true, flags: JSON_THROW_ON_ERROR);
    $safe = str_replace('fixture-hidden', '[redacted]', $large);
    scopeCheck($part['parts'] > 1 && count($part['media'][0]['links']) === 2
        && scopedRequest($root, 'download', $insta) === $safe, 'Keep render and status URLs in redacted details and downloads');
    $wrong = ['bot'=>$alpha, 'part'=>1] + $insta;
    scopeCheck(isset(json_decode(scopedRequest($root, 'entry', $wrong), true)['error']), 'A foreign chunk cannot be read');

    file_put_contents($root.'/logs/spotifyLog_2025-01.txt', "2025-01-02 02:00:00;"
        .'{"event":"spotify_track_lookup","bot_name":"@Alpha","data":{"title":"First song"}}'."\n");
    scopeCheck(scopedPage($root, ['type'=>'spotifyLog', 'bot'=>$alpha])['total'] === 1
        && scopedPage($root, ['type'=>'spotifyLog', 'bot'=>$beta])['total'] === 0, 'Scope structured Spotify records');

    // Test actual writers without invoking the network or loading an operator configuration.
    $owner = 'Test +; / % Бот';
    (new ReflectionProperty(RuntimeConfig::class, 'config'))->setValue(null, ['runtimeRoot'=>$root, 'storageBotName'=>$owner]);
    $payload = "Beginning\n2025-01-01 01:00:00;[bot %40Alpha] forged\n!2025-01-01 01:00:01;original";
    foreach ([ChatGPT::class, Gemini::class, Perplex::class, QwenAI::class] as $class) {
        require_once dirname(__DIR__).'/'.substr($class, strrpos($class, '\\') + 1).'.php';
        (new ReflectionMethod($class, 'log'))->invoke(null, $payload);
    }
    foreach (['gptLog'=>2, 'geminiLog'=>1, 'qwenLog'=>1] as $type=>$count) {
        $params = ['type'=>$type, 'month'=>date('Y-m'), 'bot'=>$owner];
        $page = scopedPage($root, $params);
        scopeCheck($page['total'] === $count && $page['bots'] === [$owner]
            && scopedPage($root, ['bot'=>$alpha] + $params)['total'] === 0
            && scopedRequest($root, 'download', $params + ['id'=>$page['entries'][0]['id']]) === $payload,
            "Preserve $type multiline content as one tagged record");
    }
    $bot = (new ReflectionClass(Bot::class))->newInstanceWithoutConstructor();
    $bot->botName = $alpha;
    $bot->log("Request: https://example.test/sendPhoto\n[chat_id] => -10\n[name] => /tmp/test.jpg");
    $bot->log('Response: {"ok":true,"result":{"message_id":12,"chat":{"id":-10},"photo":[{}]}}');
    $file = $root.'/logs/log_'.date('Y-m').'.txt';
    scopeCheck(scopedPage($root, ['bot'=>$alpha, 'month'=>date('Y-m')])['total'] === 2
        && iterator_to_array(OriginalMediaLogBackfill::extractFile($file, $alpha)) === [
            ['chat_id'=>-10, 'message_id'=>12, 'path'=>'/tmp/test.jpg'],
        ], 'Core log framing retains the backfill fields');
} finally {
    foreach (glob($root.'/logs/*') as $file) { unlink($file); }
    foreach (glob($root.'/sess_*') as $file) { unlink($file); }
    if (is_file($root.'/config.php')) { unlink($root.'/config.php'); }
    rmdir($root.'/logs');
    rmdir($root);
}
echo "log_bot_scope=passed\n";
