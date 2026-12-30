<?php
declare(strict_types=1);

use kirde\KobametalBot\Helpers\{PlatformConfig, PlatformDatabase, RuntimeConfig, RuntimePolicyRepository, SharedPlatform};

require dirname(__DIR__).'/vendor/autoload.php';

function check(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

$database = getenv('TEST_MARIADB_HOST');
if ($database) {
    $connection = [
        'dbHost'=>$database, 'dbPort'=>getenv('TEST_MARIADB_PORT') ?: 3306,
        'dbName'=>getenv('TEST_MARIADB_DATABASE'), 'dbUser'=>getenv('TEST_MARIADB_USER'),
        'dbPass'=>(string)getenv('TEST_MARIADB_PASSWORD'),
    ];
    $db = PlatformDatabase::connect($connection);
    foreach (['state','platform_jobs','runtime_settings','runtime_settings_audit'] as $table) {
        $db->exec("CREATE TEMPORARY TABLE sched_bot_$table LIKE ci_bot_$table");
    }
} else {
    $db = new PDO('sqlite::memory:');
    $db->exec("CREATE TABLE sched_bot_state(bot_name TEXT,state TEXT,value TEXT,PRIMARY KEY(bot_name,state));
        CREATE TABLE sched_bot_platform_jobs(bot_name TEXT,job_key TEXT,slot INTEGER,script TEXT,args_json TEXT,
          state TEXT DEFAULT 'pending',attempts INTEGER DEFAULT 0,retry_at INTEGER DEFAULT 0,finished_at INTEGER,
          PRIMARY KEY(bot_name,job_key,slot));
        CREATE TABLE sched_bot_runtime_settings(bot_name TEXT,chat_id INTEGER,config_json TEXT,revision INTEGER DEFAULT 0,
          updated_by INTEGER,updated_at INTEGER,PRIMARY KEY(bot_name,chat_id));
        CREATE TABLE sched_bot_runtime_settings_audit(bot_name TEXT,chat_id INTEGER,revision INTEGER,old_json TEXT,
          new_json TEXT,actor_id INTEGER,changed_at INTEGER,UNIQUE(bot_name,chat_id,revision));");
}

$platform = [
    'version'=>2,
    'shared'=>['dbPrefix'=>'sched_', 'runtimeRoot'=>sys_get_temp_dir(), 'runtimeSettingsSource'=>'database'],
    'deployment'=>['webhookUrl'=>'https://example.invalid/fixture/'],
];
foreach (['inspect','register','confirm','healthy'] as $id) {
    $platform['bots'][$id] = [
        'botName'=>'name_'.$id, 'storageBotName'=>'store_'.$id,
        'botApiToken'=>'token_'.$id, 'webhookSecret'=>'secret_'.$id,
    ];
}
$initial = SharedPlatform::initialPolicy(PlatformConfig::forBot($platform,'inspect'));
$initial['activation_required'] = true;
$platform['bots']['inspect']['initialRuntimePolicy'] = $initial;
$platform['bots']['inspect']['developerNoticeRecipient'] = 901;
$webhooks = $alerts = [];
$api = static function(array $config, string $method, array $params) use (&$webhooks,&$alerts): array {
    $name = $config['storageBotName'];
    if ($method==='sendMessage') {
        $alerts[] = [$name,$params];
        throw new RuntimeException('Mocked delivery failure');
    }
    if ($name==='store_inspect') throw new RuntimeException($config['botApiToken']);
    if ($method==='getWebhookInfo') return ['ok'=>true,'result'=>$webhooks[$name]??['url'=>'']];
    if ($name==='store_register') return ['ok'=>false];
    if ($name==='store_healthy') $webhooks[$name] = ['url'=>$params['url'],'allowed_updates'=>$params['allowed_updates']];
    return ['ok'=>true];
};
$service = new SharedPlatform($platform,$db,$api);
$result = $service->reconcile();
check(array_column($result,'error')===['webhook_inspection','webhook_registration','webhook_confirmation'], 'per-stage webhook errors');
check(!str_contains(json_encode($result),'token_') && $result['healthy']['changed'], 'no transport secrets or interruption');
check($service->reconcile()['healthy']['changed']===false, 'confirmed webhook reused');
check((int)$db->query('SELECT COUNT(*) FROM sched_bot_state')->fetchColumn()===1, 'only confirmed registration recorded');
check((int)$db->query('SELECT COUNT(*) FROM sched_bot_runtime_settings_audit WHERE revision=1 AND actor_id=0')->fetchColumn()===4,
    'both explicit and derived initial policies are audited exactly once');
$repo = new RuntimePolicyRepository($db,'sched_','store_inspect');
check($repo->get(0)['settings']===$initial, 'explicit activation preserved even on webhook failure');
check(!$repo->write(0,$initial,0,0), 'stale seed cannot overwrite an existing policy');
foreach ([[0,0,1],[-1,0,0],[0,-1,0]] as [$chat,$actor,$revision]) {
    try {
        $repo->write($chat,$initial,$actor,$revision);
        throw new RuntimeException('Invalid policy writer accepted');
    } catch (InvalidArgumentException) {}
}
$initial['activation_required'] = false;
check($repo->write(0,$initial,123,1), 'administrator can update default');
$service->reconcile();
check($repo->get(0)===['settings'=>$initial,'revision'=>2], 'onboarding never resets later changes');

$healthy = new RuntimePolicyRepository($db, 'sched_', 'store_healthy');
$base = $healthy->get(0);
$base['settings']['modules'] = ['help'];
check($healthy->write(0, $base['settings'], 123, $base['revision']), 'start with no join request consumers');
$service->reconcile();
check(!in_array('chat_join_request', $webhooks['store_healthy']['allowed_updates'], true), 'disabled join request handler');
check($healthy->write(-501, ['modules'=>['join_requests']], 123, 0), 'chat-only join request consumer');
check($service->reconcile()['healthy']['changed'] && in_array('chat_join_request', $webhooks['store_healthy']['allowed_updates'], true),
    'webhook follows a new chat policy without a registry edit');
check(!$service->reconcile()['healthy']['changed'], 'effective subscription remains stable');
$manual = $platform;
$manual['bots']['healthy']['allowedUpdates'] = [];
$report = (new SharedPlatform($manual, $db, $api))->reconcile()['healthy'];
check($report['excluded_handlers'] === ['chat_member','message_reaction'], 'explicit exclusions are visible to the scheduler');

if ($database) {
    // Exercise a first webhook/worker load before the scheduler has seen this bot.
    // RuntimeConfig opens its own connection, so use a unique test identity on ci_.
    $name = 'fixture_'.bin2hex(random_bytes(12));
    $registry = $platform;
    $registry['shared'] = array_replace($registry['shared'],$connection,['dbPrefix'=>'ci_']);
    $registry['bots']['healthy']['storageBotName'] = $name;
    $file = tempnam(sys_get_temp_dir(), 'scheduler-config-');
    try {
        file_put_contents($file, '<?php return $GLOBALS["registry"];');
        putenv('BOT_PLATFORM_CONFIG_FILE='.$file);
        RuntimeConfig::selectBot('healthy');
        $runtime = RuntimeConfig::load();
        check($runtime['runtimeSettings']===SharedPlatform::initialPolicy(PlatformConfig::forBot($registry,'healthy')),
            'runtime derives the same initial policy as the scheduler');
        check((new RuntimePolicyRepository($db,'ci_',$name))->get(0)['revision']===1, 'runtime persisted the first revision');
    } finally {
        unlink($file);
        foreach (['runtime_settings_audit','runtime_settings'] as $table) {
            $db->prepare("DELETE FROM ci_bot_$table WHERE bot_name=?")->execute([$name]);
        }
    }
}

$start = strtotime('2026-02-01 10:00:00 UTC');
ini_set('display_errors', 'stderr');
$log = tempnam(sys_get_temp_dir(), 'scheduler-log-');
$previousLog = ini_set('error_log', $log);
register_shutdown_function(static function () use ($previousLog,$log): void {
    ini_set('error_log', $previousLog);
    unlink($log);
});
$minute = ['script'=>'cli_bot_guard.php','schedule'=>'* * * * *','args'=>['--fixture=private']];
$report = ['script'=>'cli_alert.php','schedule'=>'2 11 * * *','timezone'=>'Europe/Berlin'];
$platform['bots']['inspect']['jobs'] = ['guard'=>$minute];
$platform['bots']['healthy']['jobs'] = ['guard'=>$minute,'report'=>$report];
$service = new SharedPlatform($platform,$db,$api);
$failedRuns = $healthyRuns = $reports = 0;
$execute = static function($id,$script) use (&$failedRuns,&$healthyRuns,&$reports): int {
    if ($id==='inspect') {
        ++$failedRuns;
        if ($failedRuns===1) throw new RuntimeException('synthetic');
        return 1;
    }
    if ($script==='cli_alert.php') ++$reports;
    else ++$healthyRuns;
    return 0;
};
check($service->enqueue($start)===2 && $service->enqueue($start+3)===0, 'first tick starts now and is idempotent');
$service->work($execute,$start);
check(!$service->work($execute,$start+59), 'first retry waits 60 seconds');
$service->enqueue($start+60);
$service->work($execute,$start+60);
check(!$service->work($execute,$start+179), 'second retry waits 120 seconds');
check($service->enqueue($start+180)===3, 'one missed report and only the latest minute per bot');
$service->work($execute,$start+180);
check($failedRuns===3 && $healthyRuns===3 && $reports===1, 'one failed bot and failed operator notice cannot starve others');
check(count($alerts)===1 && $alerts[0][0]==='store_inspect' && $alerts[0][1]['chat_id']===901
    && !str_contains($alerts[0][1]['text'],'private'), 'one scoped notification with no task arguments');
check((int)$db->query("SELECT COUNT(*) FROM sched_bot_platform_jobs WHERE state='failed' AND attempts=3")->fetchColumn()===1,
    'retry budget survives replacement by new minutes');
check(!$service->work($execute,$start+3600), 'terminal failures are never retried');
check((int)$db->query("SELECT slot FROM sched_bot_platform_jobs WHERE job_key='report'")->fetchColumn()===intdiv($start,60)+2,
    'the report retains its original timezone-adjusted slot');
check($service->enqueue($start+86400+7200)===2, 'jobs missed more than an hour ago are not replayed');

// Simulate a pre-upgrade backlog, an interrupted final attempt and an obsolete identity.
$now = $start+86400+7200;
$db->exec("DELETE FROM sched_bot_platform_jobs");
$db->exec("INSERT INTO sched_bot_platform_jobs (bot_name,job_key,slot,script,args_json,state,attempts,retry_at) VALUES
    ('store_healthy','guard',1,'cli_bot_guard.php','[]','pending',1,0),
    ('store_healthy','guard',2,'cli_bot_guard.php','[]','pending',0,0),
    ('store_inspect','guard',3,'cli_bot_guard.php','[]','running',3,0),
    ('store_removed','guard',4,'cli_bot_guard.php','[]','pending',0,0),
    ('store_healthy','later',5,'cli_bot_guard.php','[]','pending',0,2147483647),
    ('store_healthy','legacy',6,'cli_bot_guard.php','[]','cancelled',0,0)");
$service->work($execute,$now);
check($failedRuns===3 && $healthyRuns===4 && count($alerts)===2, 'interrupted final attempt fails without another execution');
check($db->query("SELECT state FROM sched_bot_platform_jobs ORDER BY slot")->fetchAll(PDO::FETCH_COLUMN)
    ===['cancelled','done','failed','cancelled','pending'], 'older slots and removed bots cancelled, legacy expired cancellation purged');
$service->work($execute,$now+8*86400);
check($db->query("SELECT state FROM sched_bot_platform_jobs")->fetchAll(PDO::FETCH_COLUMN)===['pending'],
    'retention purges only terminal states');

// A tick while a job runs must preserve both its retry budget and the new slot.
$now += 8*86400;
$service->enqueue($now);
$overlap = $service->work(static function ($id) use ($service,$now): int {
    if ($id==='inspect') {
        $service->enqueue($now+60);
        return 1;
    }
    return 0;
},$now);
check(array_column($overlap,'bot')===['healthy','inspect'], 'concurrent tick scheduled while one task was running');
$newSlot = $db->query("SELECT * FROM sched_bot_platform_jobs WHERE bot_name='store_inspect' AND state='pending'")->fetch();
check((int)$newSlot['slot']===intdiv($now,60)+1 && (int)$newSlot['attempts']===1 && (int)$newSlot['retry_at']===$now+60,
    'overlapping failure moves to the newest slot');
$result = $service->work(static fn($id)=>$id==='healthy'?SharedPlatform::EXIT_UNSAFE_TO_RETRY:0,$now+60);
check($result[0]['state']==='failed' && $result[0]['attempts']===1 && !$service->work($execute,$now+3600),
    'partial or ambiguous delivery cannot replay the same slot');
$logText = file_get_contents($log);
check(str_contains($logText,'notice undelivered') && !str_contains($logText,'private'), 'sanitized fallback in worker log');

// Exercise the original runaway scenario across a full hour of minute ticks.
$now += 3600;
$failedRuns = $healthyRuns = 0;
$alerts = [];
for ($i=0; $i<60; ++$i) {
    $service->enqueue($now);
    $service->work($execute,$now);
    check((int)$db->query("SELECT COUNT(*) FROM sched_bot_platform_jobs WHERE job_key='guard' AND state='pending'")->fetchColumn()<=1,
        'failed slots must not pile up');
    $now += 60;
}
check($failedRuns===45 && $healthyRuns===60 && count($alerts)===15, 'bounded retries without delaying healthy jobs');

echo 'shared_platform='.$db->getAttribute(PDO::ATTR_DRIVER_NAME)." passed\n";
