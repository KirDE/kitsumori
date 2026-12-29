<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use kirde\KobametalBot\BabymetalFeed;
use PhpToken;
use RuntimeException;

/** One-time upgrade under the existing exclusive platform deployment lease. */
final class ThemeConfigUpgrade
{
    public static function apply(string $configFile): bool
    {
        $path = realpath($configFile);
        if (!$path || !is_file($path)) throw new RuntimeException('Registry unavailable');
        $lock = fopen($path, 'rb');
        if (!$lock) throw new RuntimeException('Registry unavailable');
        $mask = umask(0077);
        $stage = null;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Registry is busy');
            $stat = fstat($lock);
            $source = stream_get_contents($lock);
            if (!$stat || !$source) throw new RuntimeException('Registry unreadable');
            $before = PlatformConfig::readFile($path);
            $after = LegacyThemeSettings::migrate($before);
            if ($before === $after) return false;

            // Only a migrated feed can require the former file-backed provider setting.
            // Never replace an existing shared credential or change the legacy file.
            foreach ($after['profiles'] as $name => $profile) {
                if (($profile['feed'] ?? null) === ($before['profiles'][$name]['feed'] ?? null)) continue;
                if (trim((string)($before['shared']['youtubeApiKey'] ?? '')) === '') {
                    $key = BabymetalFeed::legacyYouTubeApiKey($before['shared']);
                    if ($key !== null) $after['shared']['youtubeApiKey'] = $key;
                }
                break;
            }

            $settings = $before['deployment'] ?? [];
            $engine = realpath($settings['engineRoot'] ?? '');
            $backup = realpath($settings['backupRoot'] ?? '');
            if (empty($settings['engineRoot']) || empty($settings['backupRoot'])
                || !$engine || !$backup || !is_dir($backup)
                || str_starts_with($backup.'/', $engine.'/') || str_starts_with($path, $engine.'/')) {
                throw new RuntimeException('Private registry and backup directory required');
            }

            $tag = bin2hex(random_bytes(12));
            $candidate = dirname($path).'/.theme-'.$tag.'.php';
            self::writePrivate($candidate, self::render($source, $before, $after));
            $stage = $candidate;
            if (PlatformConfig::readFile($stage) !== $after) throw new RuntimeException('Candidate validation failed');

            // Keep the existing service account's access. Never publish a world-readable registry.
            $mode = $stat['mode'] & 0640;
            if (($mode & 0400) === 0 || fileowner($stage) !== $stat['uid']
                || (filegroup($stage) !== $stat['gid'] && !chgrp($stage, $stat['gid']))
                || !chmod($stage, $mode)) {
                throw new RuntimeException('Cannot preserve registry access');
            }
            $copy = $backup.'/before-theme-'.gmdate('Ymd-His').'-'.$tag.'.php';
            self::writePrivate($copy, $source);

            clearstatcache(true);
            if (realpath($configFile) !== $path || fileinode($path) !== $stat['ino']
                || file_get_contents($path) !== $source) {
                throw new RuntimeException('Registry changed during upgrade');
            }
            if (!rename($stage, $path)) throw new RuntimeException('Registry replacement failed');
            $stage = null;
            if (function_exists('opcache_invalidate')) opcache_invalidate($path, true);
            return true;
        } finally {
            if ($stage !== null) @unlink($stage);
            fclose($lock);
            umask($mask);
        }
    }

    private static function writePrivate(string $path, #[\SensitiveParameter] string $bytes): void
    {
        $file = fopen($path, 'xb');
        if (!$file) throw new RuntimeException('Private file creation failed');
        $ok = false;
        try {
            $ok = chmod($path, 0600) && fwrite($file, $bytes) === strlen($bytes)
                && fflush($file) && fsync($file) && file_get_contents($path) === $bytes;
        } finally {
            fclose($file);
            if (!$ok) @unlink($path);
        }
        if (!$ok) throw new RuntimeException('Private file verification failed');
    }

    private static function render(
        #[\SensitiveParameter] string $source,
        #[\SensitiveParameter] array $before,
        #[\SensitiveParameter] array $after,
    ): string
    {
        // Preserve the plain array format of a generated registry.
        $literal = var_export($before, true);
        if (substr_count($source, $literal) === 1) {
            return str_replace($literal, var_export($after, true), $source);
        }

        // Preserve hand-written PHP, comments and dynamic settings. Add only the
        // new fields to its final return expression. Verify the resulting array before use.
        $changes = [];
        foreach ($after['profiles'] as $name => $profile) {
            foreach (['feed','shop'] as $section) {
                if (($profile[$section] ?? null) === ($before['profiles'][$name][$section] ?? null)) continue;
                foreach ($profile[$section] ?? [] as $field => $value) {
                    if (($before['profiles'][$name][$section][$field] ?? null) !== $value) {
                        $changes['profiles'][$name][$section][$field] = $value;
                    }
                }
            }
        }
        if ($before['shared'] !== $after['shared']) {
            $changes['shared']['youtubeApiKey'] = $after['shared']['youtubeApiKey'];
        }
        $tokens = PhpToken::tokenize($source, TOKEN_PARSE);
        $return = null;
        foreach ($tokens as $token) {
            if ($token->id === T_RETURN) $return = $token->pos + strlen($token->text);
            if (!$token->isIgnorable() && $token->id !== T_CLOSE_TAG) $last = $token;
        }
        if ($return === null || ($last->text ?? '') !== ';' || $last->pos <= $return) {
            throw new RuntimeException('Unsupported registry return expression');
        }
        return substr($source, 0, $return).' \array_replace_recursive('
            .substr($source, $return, $last->pos - $return).",\n"
            .var_export($changes, true).')'.substr($source, $last->pos);
    }
}
