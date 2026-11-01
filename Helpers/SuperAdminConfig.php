<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use RuntimeException;

final class SuperAdminConfig
{
    /** One-time migration only. Runtime authority is exclusively config.php. */
    public static function ensure(string $path, array $legacyIds, string $backupDirectory): string
    {
        $config = include $path;
        if (!is_array($config)) { throw new RuntimeException('Invalid site configuration'); }
        if (array_key_exists('superAdminIds', $config)) {
            ChatSettings::superAdmins($config);
            return 'already_configured';
        }
        $ids = ChatSettings::superAdmins(['superAdminIds' => $legacyIds]);
        $source = file_get_contents($path);
        if ($source === false) { throw new RuntimeException('Cannot read site configuration'); }
        $offset = 0;
        $afterReturn = false;
        $insertion = null;
        foreach (token_get_all($source) as $token) {
            $text = is_array($token) ? $token[1] : $token;
            if (is_array($token) && $token[0] === T_RETURN) {
                if ($afterReturn) { throw new RuntimeException('Unsupported site configuration'); }
                $afterReturn = true;
            } elseif ($afterReturn && !(is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))) {
                if ($token !== '[') { throw new RuntimeException('Expected literal configuration array'); }
                $insertion = $offset + 1;
                break;
            }
            $offset += strlen($text);
        }
        if ($insertion === null) { throw new RuntimeException('Configuration return not found'); }
        $updated = substr($source, 0, $insertion) . "\n    'superAdminIds' => " . var_export($ids, true) . ",\n"
            . substr($source, $insertion);
        if (!is_dir($backupDirectory) && !mkdir($backupDirectory, 0700, true)) {
            throw new RuntimeException('Cannot create private configuration backup directory');
        }
        chmod($backupDirectory, 0700);
        $backup = $backupDirectory . '/config-' . hash('sha256', $source) . '.php';
        $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.php';
        $oldMask = umask(0077);
        try {
            if (!file_exists($backup) && file_put_contents($backup, $source, LOCK_EX) === false) {
                throw new RuntimeException('Cannot back up configuration');
            }
            chmod($backup, 0600);
            if (file_put_contents($temporary, $updated, LOCK_EX) === false) {
                throw new RuntimeException('Cannot stage configuration');
            }
            chmod($temporary, 0600);
            $candidate = include $temporary;
            if ($candidate !== ['superAdminIds' => $ids] + $config) {
                throw new RuntimeException('Configuration migration verification failed');
            }
            if (!rename($temporary, $path)) { throw new RuntimeException('Cannot publish configuration'); }
        } finally {
            if (file_exists($temporary)) { unlink($temporary); }
            umask($oldMask);
        }
        return 'migrated';
    }
}
