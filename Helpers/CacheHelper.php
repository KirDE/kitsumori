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
        file_put_contents($filename, serialize($data));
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
