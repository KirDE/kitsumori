<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use kirde\KobametalBot\Helpers\AiUsageLedger;
use kirde\KobametalBot\Helpers\PlatformDatabase;

require_once dirname(__DIR__).'/Helpers/AiUsageLedger.php';
require_once dirname(__DIR__).'/Helpers/PlatformDatabase.php';

function ledgerCheck(bool $ok, string $test): void
{
    if (!$ok) { throw new RuntimeException($test); }
}

function ledgerConnection(string $file): PDO
{
    if (getenv('TEST_AI_USAGE_MYSQL') !== '1') { return new PDO('sqlite:'.$file); }
    ledgerCheck(getenv('TEST_MARIADB_HOST') && getenv('TEST_MARIADB_DATABASE') && getenv('TEST_MARIADB_USER'),
        'Use the isolated MariaDB test database');
    return PlatformDatabase::connect([
        'dbHost'=>getenv('TEST_MARIADB_HOST'), 'dbPort'=>getenv('TEST_MARIADB_PORT') ?: 3306,
        'dbName'=>getenv('TEST_MARIADB_DATABASE'), 'dbUser'=>getenv('TEST_MARIADB_USER'),
        'dbPass'=>(string)getenv('TEST_MARIADB_PASSWORD'),
    ]);
}

// Each worker has its own connection and waits for the parent at the admission boundary.
if (($argv[1] ?? '') === '--worker') {
    $ledger = new AiUsageLedger(ledgerConnection($argv[2]), $argv[3], 'race', ['bot'=>['requests'=>2]]);
    echo "ready\n";
    if (fgets(STDIN) !== "go\n") { exit(1); }
    echo $ledger->reserve($argv[4], -20, 'chat', 'fixture', 100)['reason']."\n";
    exit;
}

function lastSlotRace(PDO $db, string $file, string $prefix): void
{
    $ledger = new AiUsageLedger($db, $prefix, 'race', ['bot'=>['requests'=>2]]);
    $ledger->reserve('first', -10, 'chat', 'fixture', 100);
    $ledger->settle('first', true, null, null, null);
    $workers = [];
    for ($i = 0; $i < 4; ++$i) {
        $process = proc_open([PHP_BINARY, __FILE__, '--worker', $file, $prefix, 'try-'.$i],
            [0=>['pipe', 'r'], 1=>['pipe', 'w']], $pipes);
        $workers[] = [$process, ...$pipes];
    }
    foreach ($workers as [,,$output]) {
        ledgerCheck(fgets($output) === "ready\n", 'Worker did not reach admission barrier');
    }
    foreach ($workers as [,$input]) {
        fwrite($input, "go\n");
        fclose($input);
    }
    $results = [];
    foreach ($workers as [$process,,$output]) {
        $results[] = trim(stream_get_contents($output));
        fclose($output);
        ledgerCheck(proc_close($process) === 0, 'Concurrent worker error');
    }
    sort($results);
    ledgerCheck($results === ['bot_requests', 'bot_requests', 'bot_requests', 'ok']
        && $ledger->report(0, 101, -20)[0]['pending'] === 1, 'Only one worker may reserve the last bot slot');
}

$file = tempnam(sys_get_temp_dir(), 'ai-quota-');
$prefix = 'quota_'.bin2hex(random_bytes(6)).'_';
$mysql = getenv('TEST_AI_USAGE_MYSQL') === '1';
try {
    $db = ledgerConnection($file);
    $migration = file_get_contents(dirname(__DIR__).'/migrations/031_ai_usage.sql');
    $sql = str_replace('{{prefix}}', $prefix, $migration);
    if (!$mysql) {
        $sql = preg_replace('/^\s*KEY [^\n]+\n/m', '', $sql);
        $sql = preg_replace('/,?\s*\) ENGINE=InnoDB[^;]+;/', ');', $sql);
    }
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) !== '') { $db->exec($statement); }
    }
    foreach ([
        ['bot'=>['requests'=>-1]], ['bot'=>['tokens'=>'10']], ['bot'=>['typo'=>1]], ['chats'=>[0=>[]]],
        ['chats'=>['wrong'=>['tokens'=>1]]], ['warnPercent'=>101], ['tokenReservation'=>0], ['unknown'=>true],
        ['moderation'=>null], ['moderation'=>['moderation'=>[]]], ['moderation'=>['bot'=>['tokens'=>-1]]],
    ] as $invalid) {
        try {
            AiUsageLedger::validate($invalid);
            throw new RuntimeException('Invalid cap policy accepted');
        } catch (InvalidArgumentException) {}
    }
    try {
        new AiUsageLedger($db, 'bad-prefix', 'first');
        throw new RuntimeException('Unsafe table prefix accepted');
    } catch (InvalidArgumentException) {}

    date_default_timezone_set('Pacific/Honolulu');
    $now = strtotime('2026-03-01 23:59:59 UTC');
    $policy = ['bot'=>['requests'=>3, 'tokens'=>30], 'chats'=>[-10=>['requests'=>1], -20=>['tokens'=>10]],
        'tokenReservation'=>5, 'warnPercent'=>80];
    $a = new AiUsageLedger($db, $prefix, 'first', $policy);
    $b = new AiUsageLedger($db, $prefix, 'second', $policy);
    $id = 'sensitive-fixture-id';
    ledgerCheck($a->reserve($id, -10, 'chat', 'model-a', $now) === ['allowed'=>true, 'warning'=>true, 'reason'=>'ok']
        && $a->reserve($id, -10, 'chat', 'model-a', $now)['reason'] === 'duplicate'
        && $a->reserve('other', -10, 'image', 'model-b', $now)['reason'] === 'chat_requests'
        && $b->reserve($id, -10, 'chat', 'model-a', $now)['allowed'], 'Bot, chat and duplicate scopes');
    $b->settle($id, true, 0, 0, 0);
    $a->settle($id, true, null, null, null);
    $one = $a->report($now, $now+1, -10)[0];
    $two = $b->report($now, $now+1)[0];
    ledgerCheck($one['period'] === '2026-03-01' && $one['bot_name'] === 'first' && $one['missing_usage'] === 1
        && $one['total_tokens'] === null && $two['bot_name'] === 'second' && $two['missing_usage'] === 0
        && $two['total_tokens'] === 0, 'Separate UTC reports distinguish zero usage from unavailable usage');
    $a->settle($id, true, 0, null, null);
    $a->settle($id, true, 12, 4, null);
    $a->settle($id, true, null, null, 6);
    $a->settle($id, true, null, 18, 30);
    $a->settle($id, false, null, null, null);
    $one = $a->report($now, $now+1, -10)[0];
    ledgerCheck($one['requests'] === 1 && $one['failures'] === 0 && $one['input_tokens'] === 0
        && $one['output_tokens'] === 4 && $one['total_tokens'] === 6 && $one['missing_usage'] === 0
        && $a->reserve($id, -10, 'chat', 'model-a', $now+1)['reason'] === 'duplicate',
        'Delayed counters fill gaps once and duplicate completion cannot change the first outcome');

    ledgerCheck(!$a->reserve('attempt', -20, 'summary', 'model-a', $now)['warning'], 'A different chat has its own allowance');
    $a->settle('attempt', false, null, null, null);
    $a->settle('attempt', false, null, null, null);
    ledgerCheck($a->reserve('retry', -20, 'summary', 'model-a', $now)['allowed'], 'Failure releases its slot');
    $a->settle('retry', true, 3, 4, null);
    ledgerCheck($a->reserve('third', -20, 'summary', 'model-a', $now)['reason'] === 'chat_tokens'
        && $a->reserve('third', -30, 'summary', 'model-a', $now)['allowed']
        && $a->reserve('extra', -40, 'summary', 'model-b', $now)['reason'] === 'bot_requests',
        'Chat token denial consumes no bot slot, unrelated chats can still reserve');
    $counts = $a->report($now, $now+1, -20);
    ledgerCheck(count($counts) === 1 && $counts[0]['attempts'] === 2 && $counts[0]['requests'] === 1
        && $counts[0]['failures'] === 1 && $counts[0]['total_tokens'] === 7, 'Failure, retry and component totals');
    ledgerCheck($a->reserve('new-day', -10, 'chat', 'model-a', $now+1)['allowed']
        && count($a->report($now, $now+2, -10)) === 2 && $a->report($now+1, $now+2)[0]['period'] === '2026-03-02',
        'UTC midnight resets both caps and separates adjacent report ranges');

    $tokens = new AiUsageLedger($db, $prefix, 'tokens', ['bot'=>['tokens'=>10], 'tokenReservation'=>5]);
    $tokens->reserve('x', 1, 'chat', 'm', 10);
    $tokens->settle('x', true, null, null, null);
    ledgerCheck($tokens->reserve('y', 2, 'chat', 'm', 10)['warning']
        && $tokens->reserve('z', 3, 'chat', 'm', 10)['reason'] === 'bot_tokens',
        'Missing usage retains its token hold');
    $tokens->settle('x', true, 0, 0, 0);
    ledgerCheck($tokens->reserve('z', 3, 'chat', 'm', 10)['allowed'], 'Delayed zero releases the hold');
    $tokens->settle('y', true, null, null, 20);
    $tokens->settle('z', false, null, null, null);
    ledgerCheck($tokens->reserve('over', 3, 'chat', 'm', 10)['reason'] === 'bot_tokens',
        'A measured overrun prevents the next call');

    foreach (['requests','tokens'] as $metric) {
        $caps = ['bot'=>[$metric=>1],'chats'=>[-1=>[$metric=>1]]];
        foreach (['question','moderation'] as $first) {
            $second = $first === 'moderation' ? 'question' : 'moderation';
            $isolated = new AiUsageLedger($db, $prefix, $metric.$first, $caps + ['moderation'=>$caps]);
            ledgerCheck($isolated->reserve('first', -1, $first, 'm', 10)['allowed']
                && !$isolated->reserve('blocked', -1, $first, 'm', 10)['allowed']
                && $isolated->reserve('second', -1, $second, 'm', 10)['allowed']
                && !$isolated->reserve('also-blocked', -1, $second, 'm', 10)['allowed'],
                'Separate bot and chat budgets for moderation and interactive traffic');
            $isolated->settle('second', true, null, null, 2);
            $isolated->settle('first', false, null, null, null);
            ledgerCheck($isolated->reserve('retry', -1, $first, 'm', 10)['allowed'],
                'Settlement and token overruns affect only the originating budget');
        }
    }

    $free = new AiUsageLedger($db, $prefix, 'reporting');
    foreach ([['chat','m'], ['chat','m'], ['chat','other'], ['image','m']] as $i=>[$feature, $model]) {
        ledgerCheck($free->reserve((string)$i, -1, $feature, $model, 10) === ['allowed'=>true, 'warning'=>false, 'reason'=>'ok'],
            'No restriction or warning by default');
        $free->settle((string)$i, true, null, null, 10);
    }
    $groups = $free->report(10, 11);
    ledgerCheck(count($groups) === 3 && $groups[0]['requests'] === 2 && $groups[0]['total_tokens'] === 20
        && !str_contains(json_encode($db->query("SELECT * FROM {$prefix}bot_ai_usage")->fetchAll()), $id),
        'Feature and model groups contain no raw request identifiers');
    lastSlotRace($db, $file, $prefix);
    echo 'ai_usage_ledger='.($mysql ? 'mysql' : 'sqlite')." passed\n";
} finally {
    if ($mysql && isset($db)) {
        $db->exec("DROP TABLE IF EXISTS {$prefix}bot_ai_usage, {$prefix}bot_ai_usage_locks");
    }
    unset($free, $tokens, $a, $b, $db);
    unlink($file);
}
