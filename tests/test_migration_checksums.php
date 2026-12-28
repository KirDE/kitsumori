<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\MigrationChecksums;
use kirde\KobametalBot\Helpers\SharedTableMerger;

require_once dirname(__DIR__).'/Helpers/MigrationChecksums.php';
require_once dirname(__DIR__).'/Helpers/SharedTableMerger.php';

function expectMismatch(callable $run): void
{
    try {
        $run();
    } catch (RuntimeException $error) {
        if (str_starts_with($error->getMessage(), 'Checksum mismatch') ||
            $error->getMessage() === 'Migration history mismatch') {
            return;
        }
        throw $error;
    }
    throw new RuntimeException('Unexpectedly accepted a migration mismatch.');
}

// Independent fixtures for checksums already recorded before history sanitization.
$legacy = [
    '009_arm_one_off_eva_title.sql' => 'e9a34920eb9707d1f291a20114eaeaa53ae121ab2a758e5285c5681a8d452e89',
    '010_backfill_community_chat_joined.sql' => '9c3ffc2a3f8878aa3cffbbcf532e31fa8d0fdf8af50219935294db0524b239e4',
];
$db = new PDO('sqlite::memory:');
foreach (['src_', 'dst_'] as $prefix) {
    $db->exec("CREATE TABLE {$prefix}bot_schema_migrations (version TEXT PRIMARY KEY, checksum TEXT)");
}
$merger = new SharedTableMerger($db);
$merge = static function (string $version, string $source, string $target) use ($db, $merger): void {
    foreach (['src_' => $source, 'dst_' => $target] as $prefix => $digest) {
        $db->exec("DELETE FROM {$prefix}bot_schema_migrations");
        $db->prepare("INSERT INTO {$prefix}bot_schema_migrations VALUES (?, ?)")->execute([$version, $digest]);
    }
    $merger->merge('dst_', [['prefix' => 'src_', 'bot_name' => 'fixture']], ['bot_schema_migrations']);
    if ($db->query('SELECT checksum FROM dst_bot_schema_migrations')->fetchColumn() !== $target) {
        throw new RuntimeException('The importer changed the destination checksum.');
    }
};

$regular = '011_outgoing_original_media.sql';
$digest = hash_file('sha256', dirname(__DIR__).'/migrations/'.$regular);
MigrationChecksums::verify($regular, $digest, false);
MigrationChecksums::verify($regular, $digest, $digest);
$merge($regular, $digest, $digest);

foreach ($legacy as $version => $old) {
    $sql = file_get_contents(dirname(__DIR__).'/migrations/'.$version);
    if (!preg_match('/\A-- [^\r\n;]+\n\z/', $sql)) {
        throw new RuntimeException("Expected a single inert comment in {$version}.");
    }
    $current = hash('sha256', $sql);
    $edited = hash('sha256', $sql."SELECT 1;\n");
    $otherVersion = array_key_first(array_diff_key($legacy, [$version => true]));
    $other = $legacy[$otherVersion];

    foreach ([false, $old, $current] as $stored) {
        MigrationChecksums::verify($version, $current, $stored);
        expectMismatch(fn() => MigrationChecksums::verify($version, $edited, $stored));
        expectMismatch(fn() => MigrationChecksums::verify($version, $old, $stored));
    }
    expectMismatch(fn() => MigrationChecksums::verify($version, $current, $other));
    expectMismatch(fn() => MigrationChecksums::verify($version, $current, $edited));
    expectMismatch(fn() => MigrationChecksums::verify($version, $edited, $edited));
    expectMismatch(fn() => MigrationChecksums::verify($version.'.copy', $current, $old));
    expectMismatch(fn() => MigrationChecksums::verify($otherVersion, $current, false));
    expectMismatch(fn() => MigrationChecksums::verify($regular, $digest, $old));

    $merge($version, $old, $current);
    $merge($version, $current, $old);
    $merge($version, $old, $old);
    $merge($version, $current, $current);
    expectMismatch(fn() => $merge($version, $other, $current));
    expectMismatch(fn() => $merge($version, $old, $edited));
    expectMismatch(fn() => $merge($version, $edited, $edited));
    expectMismatch(fn() => $merge($regular, $old, $current));
}

echo "Migration checksum checks passed.\n";
