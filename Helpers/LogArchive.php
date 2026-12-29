<?php
declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** A log family can span several legacy files for the same month. */
final class LogArchive
{
    private array $files = [];
    private array $requests = [];
    private const HEADER = '/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d);/';

    public function __construct(string $directory)
    {
        foreach (scandir($directory) as $file) {
            if (!preg_match('/^([a-zA-Z0-9_-]+)_(\d{4}-(?:0[1-9]|1[0-2]))\.txt$/D', $file, $m)) {
                continue;
            }
            $path = $directory.'/'.$file;
            if (is_link($path) || !is_file($path)) {
                continue;
            }
            $type = preg_replace('/^(?:[a-f0-9]{8,64}[-_])+(?=.)/i', '', $m[1]);
            if (preg_match('/^[a-f0-9]{8,64}$/iD', $type)) {
                $type = 'archive';
            }
            $this->files[$type][$m[2]][substr(hash('sha256', $file), 0, 16)] = $path;
        }
    }

    public function catalogue(): array
    {
        $types = array_map('strval', array_keys($this->files));
        natcasesort($types);
        $months = [];
        foreach ($types as $type) {
            $months[$type] = array_keys($this->files[$type]);
            rsort($months[$type]);
        }
        if (isset($months['log'])) {
            $months = ['log'=>$months['log']] + $months;
        }
        return ['logTypes'=>array_map('strval', array_keys($months)), 'availableLogs'=>(object)$months];
    }

    public function sources(string $type, string $month): array
    {
        return $this->files[$type][$month] ?? [];
    }

    /** Index physical line starts without allocating a multi-megabyte line. */
    public function index(array $sources): \Generator
    {
        foreach ($sources as $source=>$path) {
            $handle = fopen($path, 'rb');
            if (!$handle) {
                throw new \RuntimeException('Cannot read archive');
            }
            try {
                $start = true;
                while (($line = fgets($handle, 65537)) !== false) {
                    if ($start && preg_match(self::HEADER, $line, $m)) {
                        $position = $source.'-'.(ftell($handle) - strlen($line));
                        if (preg_match('/\G\[request ([a-f0-9]{24})\] /', $line, $request, 0, 20)) {
                            $this->requests[$source][$request[1]] = $position;
                        }
                        yield $position => $m[1];
                    }
                    $start = str_ends_with($line, "\n");
                }
            } finally {
                fclose($handle);
            }
        }
    }

    /** A response may be interleaved with other chats. Match only a marked request in this source. */
    public function question(array $sources, array $response, string $trace): ?string
    {
        $source = explode('-', $response['id'], 2)[0];
        $position = $this->requests[$source][$trace] ?? null;
        if ($position === null) {
            return null;
        }
        $request = self::read($sources, $position);
        $prefix = '[request '.$trace.'] ';
        if (!$request || !str_starts_with($request['header'], $prefix)) {
            return null;
        }
        return substr($request['header'], strlen($prefix))."\n".$request['body'];
    }

    /** Recheck the boundary and record digest so rotation cannot open another entry. */
    public static function read(array $sources, string $position, ?string $digest = null): ?array
    {
        if (!preg_match('/^([a-f0-9]{16})-(\d{1,19})$/D', $position, $match) || !isset($sources[$match[1]])) {
            return null;
        }
        $offset = (int)$match[2];
        $handle = fopen($sources[$match[1]], 'rb');
        if (!$handle) {
            return null;
        }
        try {
            if ($offset && (fseek($handle, $offset - 1) !== 0 || fgetc($handle) !== "\n")) {
                return null;
            }
            $line = fgets($handle);
            if ($line === false || !preg_match(self::HEADER, $line, $header)) {
                return null;
            }
            $body = '';
            $atStart = true;
            while (($chunk = fgets($handle, 65537)) !== false) {
                if ($atStart && preg_match(self::HEADER, $chunk)) {
                    break;
                }
                $atStart = str_ends_with($chunk, "\n");
                $body .= $chunk;
            }
            $hash = hash_init('sha256');
            hash_update($hash, $line);
            hash_update($hash, $body);
            $actual = substr(hash_final($hash), 0, 24);
            if ($digest !== null && $digest !== $actual) {
                return null;
            }
            return [
                'id' => $position.'.'.$actual,
                'timestamp' => $header[1],
                'header' => rtrim(substr($line, 20), "\r\n"),
                'body' => rtrim($body, "\r\n"),
            ];
        } finally {
            fclose($handle);
        }
    }

    /** Align consecutive byte windows to the same UTF-8 character boundaries. */
    public static function part(string $content, int $number): ?array
    {
        $size = 32768;
        $length = strlen($content);
        $parts = max(1, (int)ceil($length / $size));
        if ($number < 0 || $number >= $parts) {
            return null;
        }
        $boundary = static function (int $offset) use ($content, $length): int {
            $i = min($offset, $length);
            while ($i < $length && $i < $offset + 3 && (ord($content[$i]) & 192) === 128) {
                $i++;
            }
            return $i;
        };
        $from = $boundary($number * $size);
        $to = $boundary(($number + 1) * $size);
        return ['part'=>$number, 'parts'=>$parts, 'content'=>substr($content, $from, $to - $from)];
    }
}
