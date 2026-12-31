<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\PlatformDatabase;

require dirname(__DIR__) . '/vendor/autoload.php';

if (!getenv('TEST_MARIADB_HOST') || !getenv('TEST_MARIADB_DATABASE')) {
    throw new RuntimeException('An isolated test database is required');
}
$root = dirname(__DIR__);
$shared = [
    'dbHost' => getenv('TEST_MARIADB_HOST'),
    'dbPort' => getenv('TEST_MARIADB_PORT') ?: 3306,
    'dbName' => getenv('TEST_MARIADB_DATABASE'),
    'dbUser' => getenv('TEST_MARIADB_USER'),
    'dbPass' => (string)getenv('TEST_MARIADB_PASSWORD'),
    'dbPrefix' => 'ci_',
    'runtimeRoot' => sys_get_temp_dir(),
];
$platform = [
    'version' => 2,
    'shared' => $shared,
    'deployment' => ['engineRoot' => $root, 'backupRoot' => sys_get_temp_dir(), 'webhookUrl' => 'https://example.invalid'],
    'bots' => ['fixture' => [
        'botName' => 'fixture', 'storageBotName' => 'fixture-store', 'botApiToken' => 'fixture', 'webhookSecret' => 'fixture',
        'runtimeSettingsSource' => 'database',
    ]],
];
foreach (['dbName'=>'', 'dbPort'=>65536, 'dbHost'=>'db;dbname=other'] as $setting=>$invalid) {
    try {
        PlatformDatabase::connect([$setting=>$invalid]+$shared);
        throw new RuntimeException("Invalid $setting accepted");
    } catch (InvalidArgumentException) {}
}
$missing = $shared;
unset($missing['dbName']);
try {
    PlatformDatabase::connect($missing);
    throw new RuntimeException('Missing dbName accepted on new installation');
} catch (InvalidArgumentException) {}
$webhook = (new ReflectionClass(\kirde\KobametalBot\Bot::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($webhook, 'config'))->setValue($webhook, ['timezone'=>'Asia/Kathmandu']+$shared);
$medoo = $webhook->initDatabase();
if ($medoo->pdo->query('SELECT DATABASE()')->fetchColumn() !== $shared['dbName']
    || (int)$medoo->pdo->query('SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW())')->fetchColumn() !== 345) {
    throw new RuntimeException('Webhook connection ignored database settings or configured zone');
}
$db = PlatformDatabase::connect($shared);
if ($db->query('SHOW TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('Clean install test requires an empty database');
}
$file = tempnam(sys_get_temp_dir(), 'schema-');
try {
    file_put_contents($file, '<?php return ' . var_export($platform, true) . ';');
    $migrate = static function () use ($root, $file, $db): void {
        $process = proc_open([PHP_BINARY, $root . '/cli_platform.php', '--schema'],
            [STDIN, STDOUT, STDERR], $pipes, $root, ['BOT_PLATFORM_CONFIG_FILE' => $file]);
        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new RuntimeException('Schema command failed');
        }
        $versions = $db->query('SELECT version FROM ci_bot_schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
        if ($versions !== array_map('basename', glob($root . '/migrations/*.sql'))) {
            throw new RuntimeException('Migration history incomplete');
        }
    };
    $migrate();
    // Upgrade existing bot defaults without overwriting explicit choices or chat overrides.
    foreach (['bot_runtime_settings','bot_runtime_settings_audit'] as $table) {
        $db->exec("CREATE TEMPORARY TABLE th_$table LIKE ci_$table");
    }
    $seed = $db->prepare('INSERT INTO th_bot_runtime_settings (bot_name,chat_id,config_json,revision) VALUES (?,?,?,4)');
    $before = ['features'=>['media_instagram'=>false]];
    $disabled = ['features'=>['media_threads'=>false]];
    $seed->execute(['threads-a', 0, json_encode($before)]);
    $seed->execute(['threads-a', -10, json_encode($disabled)]);
    $seed->execute(['threads-b', 0, json_encode($disabled)]);
    $migration = str_replace('{{prefix}}', 'th_', file_get_contents($root.'/migrations/032_threads_downloads.sql'));
    $db->exec($migration);
    $db->exec($migration);
    $after = $before;
    $after['features']['media_threads'] = true;
    foreach ($db->query("SELECT * FROM th_bot_runtime_settings") as $row) {
        $changed = $row['bot_name'] === 'threads-a' && (int)$row['chat_id'] === 0;
        if ((int)$row['revision'] !== ($changed ? 5 : 4)
            || json_decode($row['config_json'], true) !== ($changed ? $after : $disabled)) {
            throw new RuntimeException('Unexpected Threads migration change');
        }
    }
    $audit = $db->query("SELECT * FROM th_bot_runtime_settings_audit")->fetchAll();
    if (count($audit) !== 1 || (int)$audit[0]['revision'] !== 5 || json_decode($audit[0]['old_json'], true) !== $before
        || json_decode($audit[0]['new_json'], true) !== $after) {
        throw new RuntimeException('Threads migration must audit the missing default once');
    }
    $process = proc_open([PHP_BINARY, $root . '/cli_set_eva_title.php', '--chat-id=-42', '--title=Fixture title'],
        [STDIN, STDOUT, STDERR], $pipes, $root, ['BOT_PLATFORM_CONFIG_FILE' => $file, 'BOT_ID' => 'fixture']);
    if (!is_resource($process) || proc_close($process) !== 0) {
        throw new RuntimeException('Eva title command failed');
    }
    $titles = $db->query("SELECT bot_name, value FROM ci_bot_state WHERE state='eva_next_title_-42'")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    if ($titles !== ['fixture-store' => 'Fixture title']) {
        throw new RuntimeException('Eva title command did not use the configured storage identity');
    }
    $insert = $db->prepare('INSERT INTO ci_bot_messages
        (bot_name,chat_id,user_id,message_id,type,message,sender_tag,media_group_id) VALUES (?,-5000000000,6000000000,1,?,?,?,?)');
    foreach (['fixture-a', 'fixture-b'] as $name) {
        $insert->execute([$name, 'text', 'saved 📎', null, null]);
        $db->prepare('INSERT INTO ci_bot_users (bot_name,user_id) VALUES (?,6000000000)')->execute([$name]);
        $db->prepare("INSERT INTO ci_bot_settings (bot_name,user_id,setting,value) VALUES (?,6000000000,'settings','1')")->execute([$name]);
        $db->prepare("INSERT INTO ci_bot_state (bot_name,state,value) VALUES (?,'test','saved')")->execute([$name]);
        $db->prepare("INSERT INTO ci_bot_ai_dialogs (bot_name,chat_id,conversation_id,user_id,message_id,role,content)
            VALUES (?,-5000000000,1,6000000000,1,'user','saved')")->execute([$name]);
        $db->prepare("INSERT INTO ci_bot_message_edits (bot_name,chat_id,message_id,user_id,edited_message)
            VALUES (?,-5000000000,1,6000000000,'edited')")->execute([$name]);
    }
    $db->exec("INSERT INTO ci_bot_messages (bot_name,chat_id,user_id,message_id,type,raw)
        VALUES ('fixture-a',-5000000000,6000000000,2,NULL,'{}')");
    // Simulate the upgrade with a non-empty legacy live backlog and reapply the migration.
    $db->exec("INSERT INTO ci_bot_memory_cursors (bot_name,chat_id,lane,cursor_id,updated_at)
        VALUES ('fixture-a',-5000000000,'live',1,NOW())");
    $db->exec("DELETE FROM ci_bot_schema_migrations WHERE version='028_memory_ingestion.sql'");
    $migrate();
    $memory = new \kirde\KobametalBot\Helpers\MemoryRepository($db, 'ci_', 'fixture-a', -5000000000);
    $pending = $memory->batch('live');
    if ($pending['fresh_ids'] !== ['2']) throw new RuntimeException('Legacy pending message skipped');
    $memory->commitBatch('live', $pending, [], []);
    if ($memory->batch('live')['fresh_ids']) throw new RuntimeException('Legacy pending message replayed');
    // A site that already has these tables but no baseline record must retain all rows.
    $db->exec("DELETE FROM ci_bot_schema_migrations WHERE version='000_baseline.sql'");
    $migrate();
    $migrate();
    if ((int)$db->query("SELECT COUNT(*) FROM ci_bot_messages WHERE message='saved 📎'")->fetchColumn() !== 2) {
        throw new RuntimeException('Schema rerun changed the archive');
    }
    try {
        $insert->execute(['fixture-a', 'text', 'duplicate', null, null]);
        throw new RuntimeException('Duplicate message accepted');
    } catch (PDOException $error) {
        if (($error->errorInfo[1] ?? null) !== 1062) { throw $error; }
    }
    echo "Shared schema installed and reapplied successfully.\n";
} finally {
    unlink($file);
}
