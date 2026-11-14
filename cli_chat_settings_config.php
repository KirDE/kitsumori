<?php

declare(strict_types=1);
if (getenv('BOT_ID') || getenv('BOT_CONFIG_FILE')) { throw new \RuntimeException('Legacy flat-config mutation is disabled for selected bots; use cli_runtime_settings.php'); }

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/vendor/autoload.php';
try {
    // Preserve the two pre-existing code-defined administrators on first migration.
    $result = \kirde\KobametalBot\Helpers\SuperAdminConfig::ensure(__DIR__ . '/config.php',
        [810000015, 810000036], __DIR__ . '/data/private-config-backups');
    echo 'super_admin_config=' . $result . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'super_admin_config_error=' . $error::class . PHP_EOL);
    exit(1);
}
