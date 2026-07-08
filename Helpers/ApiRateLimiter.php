<?php

namespace kirde\KobametalBot\Helpers;

class ApiRateLimiter
{
    /**
     * Throttle concurrent requests to ensure a minimum interval between calls.
     *
     * @param string $apiName The name of the API / lock identifier.
     * @param float $minIntervalSeconds Minimum interval in seconds between calls (default: 2.0).
     */
    public static function throttle(string $apiName, float $minIntervalSeconds = 2.0): void
    {
        $lockFile = sys_get_temp_dir() . '/koba_api_limit_' . md5($apiName) . '.lock';
        $fp = @fopen($lockFile, 'c+');
        if (!$fp) {
            // If we can't open/create lock file, bypass rate limiting to prevent crashes
            return;
        }

        // Acquire exclusive lock
        if (flock($fp, LOCK_EX)) {
            // Read next allowed time from file
            rewind($fp);
            $content = stream_get_contents($fp);
            $allowedTime = floatval($content);

            $now = microtime(true);
            $sleepTime = 0.0;

            if ($now < $allowedTime) {
                $sleepTime = $allowedTime - $now;
                $newAllowedTime = $allowedTime + $minIntervalSeconds;
            } else {
                $newAllowedTime = $now + $minIntervalSeconds;
            }

            // Write the updated allowed time
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, strval($newAllowedTime));
            fflush($fp);

            // Release lock and close file immediately
            flock($fp, LOCK_UN);
            fclose($fp);

            // Sleep outside the lock, allowing subsequent processes to calculate their slots
            if ($sleepTime > 0.0) {
                usleep((int)($sleepTime * 1000000));
            }
        } else {
            fclose($fp);
        }
    }
}
