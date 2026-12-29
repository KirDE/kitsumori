<?php
declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Called under the deployment gate, after extracting the tracked files and vendor tree. */
final class ReleaseFiles
{
    public static function reconcile(string $root, string $package, string $data): int
    {
        $root = realpath($root) ?: throw new \RuntimeException('Engine root unavailable');
        $file = $data.'/release-files.json';
        $previous = [];
        if (is_file($file)) {
            $saved = json_decode(file_get_contents($file), true, 4, JSON_THROW_ON_ERROR);
            if (($saved['root'] ?? null) === $root) {
                if (!is_array($saved['files'] ?? null)) {
                    throw new \RuntimeException('Invalid release manifest');
                }
                $previous = $saved['files'];
            }
        }

        exec('tar -tzf '.escapeshellarg($package), $entries, $status);
        if ($status !== 0 || !$entries) {
            throw new \RuntimeException('Release inventory unavailable');
        }
        $current = [];
        foreach ($entries as $name) {
            if (str_ends_with($name, '/') || !self::managed($name)) {
                continue;
            }
            $path = $root.'/'.$name;
            if (realpath($path) !== $path || !is_file($path)) {
                continue;
            }
            $current[$name] = hash_file('sha256', $path) ?: throw new \RuntimeException('Release file unreadable');
        }
        if (!isset($current['composer.json'])) {
            throw new \RuntimeException('Incomplete release inventory');
        }

        if (!is_dir($data) && !mkdir($data, 0700, true) && !is_dir($data)) {
            throw new \RuntimeException('Release storage unavailable');
        }
        $json = json_encode(['root'=>$root, 'files'=>$current], JSON_THROW_ON_ERROR);
        $temp = $file.'.'.bin2hex(random_bytes(8));
        $removed = 0;
        try {
            if (file_put_contents($temp, $json) !== strlen($json)) {
                throw new \RuntimeException('Cannot write release inventory');
            }
            foreach (array_diff_key($previous, $current) as $name=>$digest) {
                $path = $root.'/'.$name;
                // Also reject symlinks in any parent directory and files modified on site.
                if (!self::managed((string)$name) || realpath($path) !== $path || !is_file($path)) {
                    continue;
                }
                $actual = hash_file('sha256', $path);
                if ($actual === false || ($actual === $digest && !unlink($path))) {
                    throw new \RuntimeException('Release cleanup failed');
                }
                if ($actual === $digest) {
                    $removed++;
                }
            }
            if (!rename($temp, $file)) {
                throw new \RuntimeException('Cannot publish release inventory');
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
        return $removed;
    }

    private static function managed(string $name): bool
    {
        return !in_array(basename($name), ['config.php', '.htaccess'], true)
            && !preg_match('~^(?:logs|data|cache|temp)/~', $name)
            && !preg_match('~(?:^|/)\.{1,2}(?:/|$)|[\\\\\x00-\x1f]~', $name);
    }
}
