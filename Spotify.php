<?php

namespace kirde\KobametalBot;
require_once __DIR__.'/Helpers/RuntimeConfig.php';
require_once __DIR__.'/Helpers/MediaLink.php';
require_once __DIR__.'/Helpers/SpotifyLog.php';
require_once __DIR__.'/Helpers/RapidApiLog.php';
require_once __DIR__.'/Helpers/DownloadError.php';

use getID3;

class Spotify
{
    private const MAX_AUDIO_BYTES = 50_000_000;
    public $url = '';
    private $meta;

    private $apiKey = '';
    private string $botName = '';
    private ?int $downloadedDuration = null;
    private ?string $downloadedPath = null;

    public function __construct($url = '')
    {
        $config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
        $this->apiKey = $config['rapidApiSpotifyKey'] ?? '';
        $this->botName = Helpers\RuntimeConfig::botName($config);

        $id = $this->getSpotifyTrackId($url);
        $this->url = $id === null ? '' : 'https://open.spotify.com/track/'.$id;
    }

    public function getMeta()
    {
        if ($this->url === '') { return $this->recordLookup(['success' => false, 'message' => 'Invalid Spotify track link']); }
        if ($this->apiKey === '') { return $this->recordLookup(['success' => false, 'message' => 'Spotify API key is not configured']); }
        [$raw, $http, $error] = $this->requestMetadata();
        $meta = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($meta)) { $meta = ['success' => false, 'message' => $error ? 'cURL '.$error.': '.curl_strerror($error) : 'Invalid Spotify API response']; }
        if ($http < 200 || $http >= 300) { $meta['success'] = false; }
        $meta['http_status'] = $http;
        return $this->recordLookup($meta);
    }

    protected function requestMetadata(): array
    {
        Helpers\ApiRateLimiter::throttle('spotify', 2.0);
        $ch = curl_init('https://spotify-downloader9.p.rapidapi.com/downloadSong?songId='.urlencode($this->url));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['X-RapidAPI-Key: '.$this->apiKey, 'X-RapidAPI-Host: spotify-downloader9.p.rapidapi.com']]);
        $raw = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $error = curl_errno($ch); curl_close($ch);
        return [$raw, $http, $error];
    }

    private function recordLookup(array $meta): array
    {
        // Keep the original result for the downloader. Never log the signed download URL.
        $data = is_array($meta['data'] ?? null) ? $meta['data'] : [];
        $success = (int)($meta['success'] ?? 0) === 1;
        $event = [
            'event' => 'spotify_track_lookup',
            'bot_name' => $this->botName,
            'track_url' => $this->url,
            'success' => $success,
            'http_status' => $meta['http_status'] ?? null,
            'download_available' => !empty($data['downloadLink']),
            'data' => Helpers\SpotifyLog::track($data, $this->apiKey),
        ];
        if (!$success || !$event['download_available']) {
            $event['message'] = Helpers\DownloadError::metadata($meta,
                $success ? 'Download link unavailable' : 'Track lookup failed');
        }
        $this->log($event);
        return $this->meta = $meta;
    }

    public function getDownloadedDuration(): ?int
    {
        return $this->downloadedDuration;
    }

    public function getUrl()
    {
        $trackUrl = '';
        $meta = empty($this->meta) ? $this->getMeta() : $this->meta;
        if(!empty($meta['data']['downloadLink'])) {
            $trackUrl = $meta['data']['downloadLink'];
        }
        return $trackUrl;
    }

    public function download()
    {
        $this->deleteDownload();
        $this->downloadedDuration = null;
        $trackUrl = $this->getUrl();
        if (!$trackUrl) { return false; }
        $directory = Helpers\RuntimeConfig::path('temp', sys_get_temp_dir());
        $path = tempnam($directory, 'spotify_');
        if ($path === false) { throw new \RuntimeException('Audio storage is unavailable'); }
        $this->downloadedPath = $path;
        try {
            $output = fopen($path, 'w+b');
            if (!$output) { throw new \RuntimeException('Could not open the audio file'); }
            try {
                $this->streamTrack($trackUrl, $output);
                rewind($output);
                $prefix = fread($output, 4096);
                if (!$prefix || preg_match('/^\s*(?:[\[{]|<!doctype|<html)/i', $prefix)) {
                    throw new \RuntimeException('Provider returned an error document instead of audio');
                }
            } finally {
                fclose($output);
            }
            $this->downloadedDuration = self::getMp3Duration($path);
            $this->meta['data']['duration'] = $this->downloadedDuration;
            return $path;
        } catch (\Throwable $error) {
            $this->deleteDownload();
            throw $error;
        }
    }

    /** @param resource $output */
    protected function streamTrack(string $url, $output): void
    {
        $ch = curl_init($url);
        $bytes = 0;
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120,
            CURLOPT_MAXFILESIZE => self::MAX_AUDIO_BYTES,
            // Count actual bytes too, including responses without Content-Length.
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($output, &$bytes): int {
                $bytes += strlen($chunk);
                if ($bytes > self::MAX_AUDIO_BYTES) { return 0; }
                return (int)fwrite($output, $chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_errno($ch);
        curl_close($ch);
        if ($bytes > self::MAX_AUDIO_BYTES || $error === CURLE_FILESIZE_EXCEEDED) {
            throw new \RuntimeException('Audio exceeds the download size limit');
        }
        if (!$ok) { throw new \RuntimeException('cURL '.$error.': '.curl_strerror($error)); }
        if ($http < 200 || $http >= 300) { throw new \RuntimeException('HTTP '.$http.' while downloading audio'); }
    }

    public function deleteDownload(): void
    {
        if ($this->downloadedPath !== null && is_file($this->downloadedPath)) {
            unlink($this->downloadedPath);
        }
        $this->downloadedPath = null;
    }

    public function __destruct()
    {
        $this->deleteDownload();
    }

    public static function uploadFilename(string $performer, string $title): string
    {
        $name = ($performer ?: 'Spotify').' - '.($title ?: 'track');
        $name = preg_replace('~[\\\\/:"*?<>|\x00-\x1f\x7f]~u', '_', $name);
        return mb_strcut($name ?: 'track', 0, 200, 'UTF-8').'.mp3';
    }

    public static function getId3($localPath)
    {
        // Ensure the file exists
        if (!file_exists($localPath)) {
            return null;
        }

        // Create a getID3 instance
        $getID3 = new getID3();

        // Analyze the file
        return $getID3->analyze($localPath);
    }

    public static function getMp3Duration($localPath)
    {
        if (!is_file($localPath)) { return null; }
        $raw = shell_exec('ffprobe -v error -show_streams -show_format -of json '.escapeshellarg($localPath).' 2>/dev/null');
        $probe = is_string($raw) ? json_decode($raw, true) : null;
        $audio = array_filter($probe['streams'] ?? [], static fn($stream) => ($stream['codec_type'] ?? '') === 'audio');
        $seconds = $probe['format']['duration'] ?? null;
        if ($audio && is_numeric($seconds) && (float)$seconds > 0 && is_finite((float)$seconds)) {
            return max(1, (int)round((float)$seconds));
        }
        $fileInfo = self::getId3($localPath);
        $seconds = $fileInfo['playtime_seconds'] ?? null;
        return is_numeric($seconds) && (float)$seconds > 0 ? max(1, (int)round((float)$seconds)) : null; // Return null if duration is unavailable
    }

    public function getSpotifyTrackId($url)
    {
        $url = Helpers\MediaLink::spotify($url);
        if ($url !== null && Helpers\MediaLink::isSpotifyShortLink($url)) {
            $url = Helpers\MediaLink::spotify($this->resolveShortLink($url));
        }
        return $url !== null && !Helpers\MediaLink::isSpotifyShortLink($url) ? basename($url) : null;
    }

    protected function resolveShortLink(string $shortUrl): string
    {
        $ch = curl_init($shortUrl);
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10,
        ]);
        $finalUrl = curl_exec($ch) === false ? '' : curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);
        return (string)$finalUrl;
    }

    public function log($text)
    {
        $filename = \kirde\KobametalBot\Helpers\RuntimeConfig::path('logs',__DIR__.'/logs') . '/spotifyLog_' . date("Y-m") . ".txt";
        $lookup = is_array($text) && ($text['event'] ?? null) === 'spotify_track_lookup';
        $text = is_array($text) ? json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : $text;
        $text = Helpers\RapidApiLog::redact($text, [$this->apiKey]);
        $log = $lookup ? date("Y-m-d H:i:s").';'.$text."\n" : Helpers\RuntimeConfig::logRecord($text, $this->botName);
        file_put_contents($filename, $log, FILE_APPEND | LOCK_EX);
    }

}
