<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Limits password guesses per client address, also for parallel requests. */
final class LoginThrottle
{
    private const MAX_CLIENTS = 10000;

    public function __construct(private string $file, private int $limit = 10, private int $window = 900) {}

    /**
     * Records one attempt.
     *
     * @return bool|null whether the password was accepted, or null while the client is blocked
     */
    public function attempt(string $address, bool $correct, ?int $now = null): ?bool
    {
        $now ??= time();
        $handle = fopen($this->file, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) { throw new \RuntimeException('Login throttle unavailable'); }
        try {
            $clients = json_decode((string)stream_get_contents($handle), true);
            $clients = array_filter(is_array($clients) ? $clients : [],
                fn($entry) => is_array($entry) && ($entry['since'] ?? 0) > $now - $this->window);
            $key = self::clientKey($address);
            $failures = $clients[$key]['failures'] ?? 0;
            if ($failures >= $this->limit) { return null; }
            if ($correct) {
                unset($clients[$key]);
            } else {
                $clients[$key] = ['since' => $clients[$key]['since'] ?? $now, 'failures' => $failures + 1];
            }
            $json = json_encode(array_slice($clients, -self::MAX_CLIENTS, null, true), JSON_THROW_ON_ERROR);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $json);
            fflush($handle);
            return $correct;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** One IPv6 subscriber usually controls a whole /64 network. */
    private static function clientKey(string $address): string
    {
        $binary = @inet_pton($address);
        if ($binary !== false && strlen($binary) === 16 && !str_starts_with($binary, str_repeat("\0", 10)."\xff\xff")) {
            $binary = substr($binary, 0, 8);
        }
        return hash('sha256', $binary === false ? $address : $binary);
    }
}
