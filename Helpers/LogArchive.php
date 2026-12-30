<?php
declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** A log family can span several legacy files for the same month. */
final class LogArchive
{
    private array $files = [];
    private array $requests = [];
    private array $owners = [];
    private const HEADER = '/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d);/';
    private const PREFIX_BYTES = 20;
    private const WINDOW = 65536;

    public function __construct(
        string $directory,
        private readonly string $type = '',
        private readonly string $bot = '',
    ) {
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

    public function sources(string $month): array
    {
        return $this->files[$this->type][$month] ?? [];
    }

    /** Include retired bot identities discovered while indexing this month. */
    public function owners(): array
    {
        return array_values($this->owners);
    }

    /**
     * Frame text logs without changing ordinary content or existing core fields.
     * Quote continuation lines that could otherwise start a forged record. Only
     * records with a framing tag are unquoted, so legacy bodies stay untouched.
     */
    public static function record(string $content, string $owner): string
    {
        $content = preg_replace('/\n(?=!*+\d{4}-\d\d-\d\d \d\d:\d\d:\d\d;)/', "\n!", $content);
        return date('Y-m-d H:i:s').';[bot '.rawurlencode($owner).'] '.$content."\n";
    }

    /** Read ownership only from a log header or a recognized provider envelope. */
    private function identity(string $line): array
    {
        $header = rtrim(substr($line, self::PREFIX_BYTES), "\r\n");
        $owner = null;
        $offset = self::PREFIX_BYTES;
        if (preg_match('/^\[bot ([a-zA-Z0-9._%~-]{0,1200})\] /', $header, $match)) {
            $offset += strlen($match[0]);
            $name = rawurldecode($match[1]);
            if (rawurlencode($name) === $match[1]) {
                $owner = $name;
            }
        } elseif ($this->type === 'log' && preg_match('/^-?\d*;[^;]*;[^;]*;bot_name=(.+);$/D', $header, $match)) {
            $owner = $match[1];
        } elseif (str_starts_with($header, '{')) {
            $event = match ($this->type) {
                'instaLog' => 'rapidapi_metadata_attempt',
                'spotifyLog' => 'spotify_track_lookup',
                default => null,
            };
            if ($event !== null) {
                // Both writers put these fields before the potentially huge response.
                // Keep indexing bounded even when the response is several MiB long.
                if (preg_match('~^(\{"event":"[a-z_]+",(?:"api_version":\d+,)?"bot_name":"(?:[^"\\\\]++|\\\\.)*+")[,}]~',
                    substr($header, 0, 2048), $match)) {
                    $header = $match[1].'}';
                }
                $data = json_decode($header, true, 32);
                if (($data['event'] ?? null) === $event) {
                    $owner = $data['bot_name'] ?? null;
                }
            }
        }
        if (!is_string($owner) || $owner === '@' || !preg_match('/^[^\x00-\x1f\x7f]{1,100}$/uD', $owner)) {
            $owner = null;
        }
        return [$owner, $offset];
    }

    private function accepts(?string $owner): bool
    {
        return $this->bot === '' || $owner === $this->bot;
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
                while (($line = fgets($handle, self::WINDOW + 1)) !== false) {
                    if ($start && preg_match(self::HEADER, $line, $m)) {
                        [$owner, $offset] = $this->identity($line);
                        if ($this->accepts($owner)) {
                            if ($owner !== null) {
                                $this->owners[$owner] = $owner;
                            }
                            $position = $source.'-'.(ftell($handle) - strlen($line));
                            if ($this->type === 'gptLog' && preg_match('/\G\[request ([a-f0-9]{24})\] /', $line, $request, 0, $offset)) {
                                $this->requests[$source][$owner ?? ''][$request[1]] = $position;
                            }
                            yield $position => $m[1];
                        }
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
        $position = $this->requests[$source][$response['bot'] ?? ''][$trace] ?? null;
        if ($position === null) {
            return null;
        }
        $request = $this->read($sources, $position);
        $prefix = '[request '.$trace.'] ';
        if (!$request || $request['bot'] !== $response['bot'] || !str_starts_with($request['header'], $prefix)) {
            return null;
        }
        return substr($request['header'], strlen($prefix))."\n".$request['body'];
    }

    /** Recheck the boundary and record digest so rotation cannot open another entry. */
    public function read(array $sources, string $position, ?string $digest = null): ?array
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
            $line = fgets($handle, self::WINDOW + 1);
            if ($line === false || !preg_match(self::HEADER, $line, $header)) {
                return null;
            }
            [$owner, $offset] = $this->identity($line);
            if (!$this->accepts($owner)) {
                return null;
            }
            if (!str_ends_with($line, "\n")) {
                $line .= fgets($handle);
            }
            $body = '';
            $atStart = true;
            while (($chunk = fgets($handle, self::WINDOW + 1)) !== false) {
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
            if ($offset > self::PREFIX_BYTES) {
                $body = preg_replace('/^!(?=!*+\d{4}-\d\d-\d\d \d\d:\d\d:\d\d;)/m', '', $body);
            }
            return [
                'id' => $position.'.'.$actual,
                'bot' => $owner,
                'timestamp' => $header[1],
                'header' => rtrim(substr($line, $offset), "\r\n"),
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
