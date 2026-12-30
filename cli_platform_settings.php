<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\{PlatformConfig, PlatformDeployment, PlatformRegistry, PlatformSettingsEditor};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/vendor/autoload.php';

umask(0077);
ini_set('display_errors', '0');
ini_set('log_errors', '0');
set_error_handler(static function (int $severity): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new RuntimeException('Settings operation failed');
});

function publishPrivate(string $path, string $contents, ?string $previous = null): void
{
    $temporary = $path.'.'.bin2hex(random_bytes(12)).'.tmp';
    try {
        $fp = fopen($temporary, 'xb');
        if (!$fp || fwrite($fp, $contents) !== strlen($contents) || !fsync($fp)) {
            throw new RuntimeException();
        }
        fclose($fp);
        if (!chmod($temporary, 0600) || is_link($path)) throw new RuntimeException();
        if ($previous === null) {
            // Hard-link creation fails atomically if a previous backup already exists.
            if (!link($temporary, $path)) throw new RuntimeException();
        } else {
            if (fileowner($path) !== fileowner($temporary) || file_get_contents($path) !== $previous
                || !rename($temporary, $path)) throw new RuntimeException();
            if (function_exists('opcache_invalidate')) @opcache_invalidate($path, true);
        }
    } finally {
        if (is_file($temporary)) unlink($temporary);
    }
}

function reportRegistry(string $operation, array $platform, int $revision): void
{
    printf("settings=%s revision=%d bots=%d profiles=%d\n", $operation, $revision,
        count($platform['bots']), count($platform['profiles'] ?? []));
}

$stage = 'input';
try {
    $file = getenv('BOT_PLATFORM_CONFIG_FILE') ?: '';
    $mode = $argv[1] ?? '';
    if (!str_starts_with($file, '/') || !is_file($file) || is_link($file)
        || !in_array($mode, ['--migrate', '--rollback', '--dry-run', '--patch', '--status'], true)
        || ($mode === '--patch' ? ($argc !== 3 || !preg_match('/^--revision=([1-9][0-9]*)$/D', $argv[2], $revision)) : $argc !== 2)) {
        throw new RuntimeException();
    }

    // Atomic replacement creates a new 0600 file. A privileged shell would
    // otherwise silently lock the web server out, even on a rollback.
    $stage = 'owner';
    if (in_array($mode, ['--migrate', '--rollback', '--dry-run'], true)
        && function_exists('posix_geteuid') && fileowner($file) !== posix_geteuid()) {
        throw new RuntimeException();
    }
    $stage = 'validation';
    // Lock the enclosing directory rather than the file we will atomically replace.
    // Read-only checks create neither files nor database tables.
    $lock = fopen(dirname($file), 'r');
    if (!$lock || !flock($lock, in_array($mode, ['--dry-run','--status'], true) ? LOCK_SH : LOCK_EX)) {
        throw new RuntimeException();
    }
    $source = file_get_contents($file);
    $raw = PlatformConfig::bootstrap($file);
    $platform = PlatformDeployment::read($file);
    unset($platform['_registryFile'], $platform['_platformRevision']);
    PlatformSettingsEditor::validate($platform);
    $database = ($raw['version'] ?? null) === 3;
    $registry = $database ? new PlatformRegistry($raw) : null;
    $current = $registry?->read()['revision'] ?? 0;
    $backupRoot = $platform['deployment']['backupRoot'];
    $suffix = substr(hash('sha256', $file), 0, 20).'.php';
    $original = $backupRoot.'/platform-v2-'.$suffix;
    $recovery = $backupRoot.'/platform-v3-'.$suffix;

    if ($mode === '--patch') {
        $stage = 'edit';
        if (!$database || $current !== (int)$revision[1]) throw new RuntimeException();
        $edits = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $saved = $registry->update($current, $edits);
        reportRegistry('updated', $saved['platform'], $saved['revision']);
    } elseif ($mode === '--rollback') {
        $stage = 'rollback';
        if (!$database || !is_file($original) || is_link($original) || file_get_contents($recovery) !== $source) {
            throw new RuntimeException();
        }
        $old = file_get_contents($original);
        PlatformSettingsEditor::validate(PlatformConfig::bootstrap($original));
        publishPrivate($file, $old, $source);
        reportRegistry('restored', $platform, $current);
    } elseif ($database || $mode === '--status') {
        reportRegistry($database ? 'database' : 'file', $platform, $current);
    } else {
        $stage = 'preflight';
        $bootstrap = PlatformRegistry::bootstrap($platform);
        $json = json_encode($platform, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if (json_decode($json, true, 512, JSON_THROW_ON_ERROR) !== $platform) throw new RuntimeException();
        $engine = realpath(__DIR__).'/';
        if (!is_dir($backupRoot) || !is_writable($backupRoot) || !is_writable(dirname($file))
            || str_starts_with(realpath($backupRoot).'/', $engine) || str_starts_with(realpath($file), $engine)
            || is_link($original) || is_link($recovery)) throw new RuntimeException();

        $stage = 'backup';
        if (is_file($original) && file_get_contents($original) !== $source) throw new RuntimeException();
        if (is_file($recovery)) {
            // Reuse the key after rollback or interrupted import. Never replace a live database revision.
            $saved = PlatformConfig::bootstrap($recovery);
            if ($saved['database'] !== $bootstrap['database']) throw new RuntimeException();
            $bootstrap = $saved;
        }
        $registry = new PlatformRegistry($bootstrap);
        if ($mode === '--dry-run') {
            reportRegistry('validated', $platform, 0);
            exit(0);
        }

        if (!is_file($original)) publishPrivate($original, $source);
        if (!is_file($recovery)) publishPrivate($recovery, "<?php\nreturn ".var_export($bootstrap, true).";\n");
        $stage = 'import';
        $result = $registry->initialize($platform);
        PlatformSettingsEditor::validate($result['platform']);
        if (PlatformConfig::readFile($recovery) !== $result['platform']) throw new RuntimeException();
        $stage = 'activation';
        publishPrivate($file, file_get_contents($recovery), $source);
        reportRegistry('database', $result['platform'], $result['revision']);
    }
} catch (Throwable) {
    // Configuration, SQL errors, payloads and stack traces can all contain secrets.
    fwrite(STDERR, "settings=failed stage=$stage\n");
    exit(1);
}
