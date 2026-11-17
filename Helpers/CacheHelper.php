<?php

namespace kirde\KobametalBot\Helpers;

class CacheHelper
{
    private $cacheDir;
    private string $scope='';

    public function __construct()
    {
        // Use system temp dir or a specific cache dir
        require_once __DIR__.'/RuntimeConfig.php';
        if(is_file(RuntimeConfig::configFile())){$c=RuntimeConfig::load();$this->scope=RuntimeConfig::botName($c);}
        $this->cacheDir = RuntimeConfig::path('cache',sys_get_temp_dir() . '/kobametal_cache');
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0700, true);
        }
    }

    /**
     * Set a value in the cache with a TTL (Time To Live).
     *
     * @param string $key The cache key.
     * @param mixed $value The value to store.
     * @param int $ttlSeconds Time in seconds before the cache expires.
     */
    public function set(string $key, $value, int $ttlSeconds): void
    {
        $filename = $this->getFilename($key);
        $data = [
            'expires_at' => time() + $ttlSeconds,
            'value' => $value
        ];
        $temporary = tempnam($this->cacheDir, '.cache-write-');
        if ($temporary === false) { throw new \RuntimeException('Cache staging failed'); }
        try {
            chmod($temporary, 0600);
            if (file_put_contents($temporary, serialize($data)) === false || !rename($temporary, $filename)) {
                throw new \RuntimeException('Cache publish failed');
            }
        } finally {
            if (is_file($temporary)) { unlink($temporary); }
        }
    }

    /** Serialize cooperating consumers within this bot scope; never unlink a live lock inode. */
    public function withLock(string $key, callable $callback, bool $blocking = true): mixed
    {
        $handle = fopen($this->getFilename($key) . '.lock', 'c');
        if (!$handle) { throw new \RuntimeException('Cache lock unavailable'); }
        try {
            if (!flock($handle, LOCK_EX | ($blocking ? 0 : LOCK_NB))) { return null; }
            try { return $callback(); }
            finally { flock($handle, LOCK_UN); }
        } finally { fclose($handle); }
    }

    /**
     * Get a value from the cache.
     *
     * @param string $key The cache key.
     * @return mixed|null The cached value or null if expired/not found.
     */
    public function get(string $key)
    {
        $filename = $this->getFilename($key);

        if (!file_exists($filename)) {
            return null;
        }

        $content = file_get_contents($filename);
        $data = unserialize($content);

        if (!$data || !isset($data['expires_at'])) {
            // Invalid cache file
            $this->delete($key);
            return null;
        }

        if (time() > $data['expires_at']) {
            // Expired
            $this->delete($key);
            return null;
        }

        return $data['value'];
    }

    /**
     * Delete a value from the cache.
     *
     * @param string $key The cache key.
     */
    public function delete(string $key): void
    {
        $filename = $this->getFilename($key);
        if (file_exists($filename)) {
            unlink($filename);
        }
    }

    /**
     * Clear all expired cache files (Garbage Collection).
     * Can be called periodically.
     */
    public function gc(): void
    {
        $files = glob($this->cacheDir . '/*.cache');
        foreach ($files as $file) {
            $content = file_get_contents($file);
            $data = unserialize($content);
            if ($data && isset($data['expires_at']) && time() > $data['expires_at']) {
                unlink($file);
            }
        }
    }

    private function getFilename(string $key): string
    {
        return $this->cacheDir . '/' . hash('sha256',$this->scope).'-'.md5($key) . '.cache';
    }
}
