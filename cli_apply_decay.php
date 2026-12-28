<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\{PlatformDatabase, PlatformGate, RuntimeConfig, WalletLedger};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Keep this path so that in-place deployments overwrite the unsafe legacy script.
if (array_slice($argv, 1) !== ['--check']) {
    fwrite(STDERR, "Historical decay is retired. Use --check for a read-only wallet audit.\n");
    exit(2);
}

require_once __DIR__.'/vendor/autoload.php';
$config = RuntimeConfig::raw();
PlatformGate::enter($config);
$ledger = new WalletLedger(PlatformDatabase::connect($config), $config['dbPrefix'], RuntimeConfig::botName($config));
$mismatches = $ledger->mismatchCount();
echo 'wallet_mismatches='.$mismatches.PHP_EOL;
exit($mismatches === 0 ? 0 : 1);
