<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

use LengthException;
use RuntimeException;

require_once __DIR__.'/ChatSettings.php';

/** A non-waiting slot shared across PHP workers, with private data, cache and outputs. */
final class LibreGetJob
{
    public const INFO_SECONDS = 40;
    public const NO_VIDEO = 1001;
    public const AUDIENCE_RESTRICTED = 1002;
    private const MAX_BYTES = 4_000_000_000;
    private const MAX_OUTPUT = 262144;
    private float $deadline;

    private function __construct(public readonly string $directory)
    {
        $this->deadline = hrtime(true) / 1e9 + 180;
    }

    public static function withSlot(string $root, callable $work): mixed
    {
        $root = realpath($root);
        if ($root === false) { throw new RuntimeException('LibreGet temporary storage unavailable'); }
        for ($i = 0; $i < 2; $i++) {
            $lock = @fopen($root.'/libreget-'.$i.'.lock', 'c');
            if (!$lock) { throw new RuntimeException('LibreGet temporary storage unavailable'); }
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);
                continue;
            }
            try {
                $dir = $root.'/libreget-'.bin2hex(random_bytes(16));
                if (!@mkdir($dir, 0700)) { throw new RuntimeException('Cannot create LibreGet workspace'); }
                try {
                    return $work(new self($dir));
                } finally {
                    self::remove($dir);
                }
            } finally {
                fclose($lock);
            }
        }
        throw new RuntimeException('LibreGet is busy. Retry shortly.');
    }

    public static function remove(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            unlink($path);
            return;
        }
        foreach (new \FilesystemIterator($path) as $entry) {
            self::remove($entry->getPathname());
        }
        rmdir($path);
    }

    private function checkDisk(): void
    {
        clearstatcache();
        $bytes = $files = 0;
        $iterator = new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($iterator, \RecursiveIteratorIterator::SELF_FIRST,
            \RecursiveIteratorIterator::CATCH_GET_CHILD) as $entry) {
            // yt-dlp extracts its executable bundle in TMPDIR and removes it on exit.
            $stat = @lstat($entry->getPathname());
            $bytes += $stat['size'] ?? 0;
            if (++$files > 4096 || $bytes > self::MAX_BYTES) {
                throw new LengthException('LibreGet job exceeded temporary storage limit');
            }
        }
    }

    public function remaining(int $seconds): float
    {
        $remaining = min($this->deadline - hrtime(true) / 1e9, $seconds);
        if ($remaining <= 0) { throw new RuntimeException('LibreGet time budget exhausted'); }
        return $remaining;
    }

    public function info(string $url, string $platform): string
    {
        $args = ['libreget-cli','--json','info',$url];
        $deadline = hrtime(true) / 1e9 + self::INFO_SECONDS;
        try {
            return $this->run($args, self::INFO_SECONDS);
        } catch (RuntimeException $error) {
            // Both attempts and the pause share the original metadata budget.
            if ($platform !== 'threads' || $error->getCode() !== 429 || $deadline - hrtime(true) / 1e9 < 4) {
                throw $error;
            }
            sleep(3);
            $remaining = (int)($deadline - hrtime(true) / 1e9);
            if ($remaining < 1) { throw $error; }
            return $this->run($args, $remaining);
        }
    }

    /** No inherited tokens, user cookies or shell. GNU timeout supervises the whole process group. */
    public function run(array $argv, int $seconds, bool $limitTranscode = false): string
    {
        $remaining = $this->remaining($seconds);
        if (!function_exists('posix_kill') || !function_exists('proc_open')) {
            throw new RuntimeException('LibreGet requires PHP process controls');
        }
        $tool = $argv[0] === 'libreget-cli' ? 'LibreGet '.($argv[1] === '--json' ? $argv[2] : $argv[1]) : $argv[0];
        $env = [
            'PATH' => (getenv('LIBREGET_BIN_DIR', true) ?: '/opt/libreget/bin').':'.(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
            'LANG' => 'C.UTF-8',
            'HOME' => $this->directory, 'TMPDIR' => $this->directory,
            'LIBREGET_DATA_DIR' => $this->directory.'/data', 'FLATPAK_ID' => 'org.libreget.cli',
        ];
        $cmd = ['timeout', '-s', 'KILL', sprintf('%.3F', max(.001, $remaining)),
            'prlimit', '--fsize=1900000000', ...($limitTranscode ? ['--cpu=90', '--as=2147483648'] : []),
            '--', ...$argv];
        $proc = @proc_open($cmd, [['pipe','r'], ['pipe','w'], ['pipe','w']], $pipes, $this->directory, $env);
        if (!is_resource($proc)) { throw new RuntimeException("Cannot start $tool"); }
        fclose($pipes[0]);
        $out = $err = '';
        $check = 0;
        try {
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            do {
                $status = proc_get_status($proc);
                $out .= stream_get_contents($pipes[1], self::MAX_OUTPUT);
                $err .= stream_get_contents($pipes[2], 16384);
                if (strlen($out) + strlen($err) > self::MAX_OUTPUT) {
                    throw new RuntimeException("$tool output exceeded limit");
                }
                if (!$status['running']) { break; }
                if (hrtime(true) >= $check) {
                    $this->checkDisk();
                    $check = hrtime(true) + 200_000_000;
                }
                usleep(20000);
            } while (true);
        } finally {
            if ($status['running'] ?? true) {
                // Stop the children before removing their workspace on a size/output failure.
                @posix_kill(-$status['pid'], 9);
                proc_terminate($proc);
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }
        $this->checkDisk();
        if ($status['exitcode'] === 0) { return $out; }
        $diagnostic = $err."\n".$out;
        // Never forward upstream text: even a parser error can contain signed URLs or local paths.
        $reason = match (true) {
            $status['termsig'] === 9, in_array($status['exitcode'], [124,137], true) => 'timed out',
            in_array($status['exitcode'], [126,127], true) => 'executable unavailable',
            stripos($diagnostic, 'file name too long') !== false => 'could not save the post because its filename is too long',
            $status['termsig'] === 25, preg_match('/file too large|file size limit/i', $diagnostic) === 1 =>
                throw new LengthException("$tool file size exceeded"),
            $argv[0] === 'libreget-cli' && $argv[1] === '--json'
                && ChatSettings::mediaFeature($argv[3] ?? '') === 'media_instagram'
                && preg_match("~this content (?:isn't|is not) available to everyone|(?:can't|cannot) be seen by certain audiences~i",
                    str_replace('’', "'", $diagnostic)) === 1 =>
                throw new RuntimeException('Instagram restricts the audience for this post. It is unavailable for public download.',
                    self::AUDIENCE_RESTRICTED),
            preg_match('/\b429\b|rate.limit|too many requests/i', $diagnostic) === 1 =>
                throw new RuntimeException("$tool rate limited. Retry later", 429),
            preg_match('/\b403\b|forbidden/i', $diagnostic) === 1 => 'access denied (HTTP 403)',
            preg_match('/login|sign.?in|private|cookies|age.restricted/i', $diagnostic) === 1 => 'requires access to a restricted post',
            preg_match('/not available|unavailable|not found|404|deleted/i', $diagnostic) === 1 => 'could not find a public post',
            preg_match('/unsupported|not supported|DRM/i', $diagnostic) === 1 => 'does not support this media',
            stripos($diagnostic, 'no video in this post') !== false =>
                throw new RuntimeException("$tool could not extract images from this post", self::NO_VIDEO),
            preg_match('/timed out|timeout|connect|network|dns/i', $diagnostic) === 1 => 'network error. Retry later',
            default => 'failed (exit '.$status['exitcode'].')',
        };
        throw new RuntimeException("$tool $reason");
    }
}
