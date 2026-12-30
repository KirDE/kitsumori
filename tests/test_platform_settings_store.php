<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\PlatformSettingsStore;

require_once dirname(__DIR__) . '/Helpers/PlatformSettingsStore.php';

function assertStorage(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

function rejectedStorage(callable $run, string $test): void
{
    try {
        $run();
    } catch (RuntimeException | InvalidArgumentException $error) {
        assertStorage(in_array($error->getMessage(), [
            'Invalid platform settings store parameters', 'Platform settings unavailable',
        ], true) && $error->getPrevious() === null, 'Store exceptions must be sanitized');
        return;
    }
    throw new RuntimeException($test);
}

$mysql = getenv('TEST_SETTINGS_MYSQL') === '1';
$file = null;
if ($mysql) {
    $host = getenv('TEST_MARIADB_HOST');
    $database = getenv('TEST_MARIADB_DATABASE');
    $port = (int)getenv('TEST_MARIADB_PORT');
    assertStorage($host && $database && $port, 'An isolated MariaDB fixture is required');
    $connect = static fn() => new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",
        getenv('TEST_MARIADB_USER'), (string)getenv('TEST_MARIADB_PASSWORD'),
        [PDO::ATTR_EMULATE_PREPARES => false, PDO::MYSQL_ATTR_FOUND_ROWS => true]);
} else {
    $file = tempnam(sys_get_temp_dir(), 'platform-settings-');
    assertStorage($file !== false, 'Temporary SQLite file required');
    $connect = static fn() => new PDO('sqlite:' . $file);
}

$prefix = 'fixture_' . bin2hex(random_bytes(8)) . '_';
$table = $prefix . 'bot_platform_config';
$otherTable = $prefix . 'alt_bot_platform_config';
$key = random_bytes(32);
$settings = [
    'version' => 2,
    'shared' => ['temperature' => 1.0, 'ratio' => 0.1234567890123456, 'limits' => [0, -1, 200], 'enabled' => false],
    'bots' => [
        'test' => ['botApiToken' => 'sensitive-fixture-text', 'aliases' => ['零', 'Привет 🎵']],
        '001' => ['jobs' => [-501 => PHP_INT_MAX, 42 => '0042', 70 => null]],
    ],
    'profiles' => ['demo' => ['prompt' => str_repeat("Example\n", 12000)]],
    'translations' => [],
];

try {
    $db = $connect();
    $second = $connect();
    foreach (['bad`', "prefix\n", str_repeat('x', 64)] as $invalid) {
        rejectedStorage(fn() => new PlatformSettingsStore($db, $invalid, $key), 'unsafe prefix accepted');
    }
    foreach ([0, 31, 33] as $length) {
        rejectedStorage(fn() => new PlatformSettingsStore($db, $prefix, str_repeat('x', $length)), 'invalid key length');
    }
    $store = new PlatformSettingsStore($db, $prefix, $key);
    rejectedStorage($store->read(...), 'read without schema');
    $tables = $mysql ? 'information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME' : 'sqlite_master WHERE name';
    assertStorage((int)$db->query("SELECT COUNT(*) FROM $tables = '$table'")->fetchColumn() === 0, 'read ran DDL');
    $store->install();
    rejectedStorage($store->read(...), 'uninitialized read');
    assertStorage(!$store->replace(1, $settings), 'replace cannot implicitly initialize');
    assertStorage($store->initialize($settings), 'first install');
    $store->install();
    $worker = new PlatformSettingsStore($second, $prefix, $key);
    $first = ['revision' => 1, 'settings' => $settings];
    assertStorage($worker->read() === $first, 'fresh connection must preserve data and types');
    assertStorage(!$worker->initialize([]) && $worker->read() === $first, 'duplicate seed');
    $payload = static fn() => $db->query("SELECT payload FROM $table WHERE id = 1")->fetchColumn();
    $put = static fn(string $value) => $db->prepare("UPDATE $table SET payload = ? WHERE id = 1")->execute([$value]);
    $initial = $payload();
    $raw = base64_decode(substr($initial, 3), true);
    assertStorage(str_starts_with($initial, 'v1.') && $raw !== false && !str_contains($raw, 'sensitive-fixture-text')
        && !str_contains($raw, 'Example') && !str_contains($raw, $key), 'plaintext in snapshot');

    $wrong = new PlatformSettingsStore($db, $prefix, random_bytes(32));
    rejectedStorage($wrong->read(...), 'wrong key accepted');
    rejectedStorage(fn() => $wrong->replace(1, []), 'wrong key replaced data');
    $other = new PlatformSettingsStore($db, $prefix . 'alt_', $key);
    $other->install();
    $db->exec("INSERT INTO $otherTable SELECT * FROM $table");
    rejectedStorage($other->read(...), 'snapshot reused under another table prefix');
    $db->exec("UPDATE $table SET revision = 2");
    rejectedStorage($store->read(...), 'modified revision accepted');
    $db->exec("UPDATE $table SET revision = 1");
    foreach ([0, 12, strlen($raw) - 1] as $offset) {
        $changed = $raw;
        $changed[$offset] = chr(ord($changed[$offset]) ^ 1);
        $put('v1.' . base64_encode($changed));
        rejectedStorage($store->read(...), 'invalid authentication accepted');
    }
    foreach (['', 'v1.AA==', 'v2.' . substr($initial, 3), $initial . "\n", substr($initial, 0, -4)] as $invalid) {
        $put($invalid);
        rejectedStorage($store->read(...), 'malformed envelope accepted');
    }
    $put($initial);
    foreach ([NAN, new stdClass(), "\xFF"] as $invalid) {
        rejectedStorage(fn() => $store->replace(1, [$invalid]), 'lossy settings accepted');
    }
    assertStorage($store->read() === $first, 'failed writes must preserve data');
    assertStorage($store->replace(1, $settings), 'replace same settings');
    assertStorage(substr(base64_decode(substr($payload(), 3)), 0, 12) !== substr($raw, 0, 12), 'reuse of IV');
    $settings['bots']['test']['aliases'][] = 'New';
    assertStorage(!$worker->replace(1, []) && $worker->replace(2, $settings), 'optimistic concurrency');
    assertStorage(!$store->initialize([]) && !$store->replace(2, $first['settings']), 'subsequent rerun or stale writer');
    assertStorage($store->read() === ['revision' => 3, 'settings' => $settings], 'update retained unrelated settings');
    assertStorage((int)$db->query("SELECT COUNT(*) FROM $table")->fetchColumn() === 1, 'multiple snapshot rows');
} finally {
    if ($mysql && isset($db)) {
        $db->exec("DROP TABLE IF EXISTS $table, $otherTable");
    }
    unset($put, $payload, $wrong, $other, $worker, $store, $second, $db);
    if ($file !== null) {
        unlink($file);
    }
}
echo "Platform settings store tests passed.\n";
