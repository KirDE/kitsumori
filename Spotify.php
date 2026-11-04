<?php

namespace kirde\KobametalBot;
require_once __DIR__.'/Helpers/RuntimeConfig.php';

use JamesHeinrich\GetID3\GetID3;

class Spotify
{
    public $url = '';
    private $meta;

    private $apiKey = '';
    private ?int $downloadedDuration = null;

    public function __construct($url = '')
    {
        require_once __DIR__.'/Helpers/RuntimeConfig.php';
        $config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
        $this->apiKey = $config['rapidApiSpotifyKey'] ?? '';

        if(stripos($url, 'link') !== false) {
            $this->url = 'https://open.spotify.com/track/' . $this->getSpotifyTrackId($url);
        } else {
            $this->url = $url;
        }
    }

    public function getMeta()
    {
        if ($this->apiKey === '') { return $this->meta = ['success' => false, 'message' => 'Spotify API key is not configured']; }
        Helpers\ApiRateLimiter::throttle('spotify', 2.0);
        $ch = curl_init('https://spotify-downloader9.p.rapidapi.com/downloadSong?songId='.urlencode($this->url));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['X-RapidAPI-Key: '.$this->apiKey, 'X-RapidAPI-Host: spotify-downloader9.p.rapidapi.com']]);
        $raw = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $error = curl_errno($ch); curl_close($ch);
        $meta = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($meta)) { $meta = ['success' => false, 'message' => $error ? 'cURL '.$error.': '.curl_strerror($error) : 'Invalid Spotify API response']; }
        if ($http < 200 || $http >= 300) { $meta['success'] = false; }
        $meta['http_status'] = $http;
        $this->log(['success' => !empty($meta['success']), 'http_status' => $http]);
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
        $trackUrl = $this->getUrl();
        if(!empty($trackUrl)) {
            $track = @file_get_contents($trackUrl);
            if ($track === false) {
                $message = 'Unknown error';
                if (isset($http_response_header) && isset($http_response_header[0])) {
                    $message = $http_response_header[0];
                } else {
                    $error = error_get_last();
                    $msg = $error['message'] ?? '';
                    if (preg_match('/HTTP\/\d\.\d \d{3} .*/', $msg, $matches)) {
                        $message = $matches[0];
                    } else {
                        $message = 'Connection failed'; 
                    }
                }
                throw new \Exception($message);
            }
            if ($track === '' || preg_match('/^\s*(?:[\[{]|<!doctype|<html)/i', $track)) {
                throw new \RuntimeException('Provider returned an error document instead of audio');
            }
            $name = ($this->meta['data']['artist'] ?? 'Spotify').' - '.($this->meta['data']['title'] ?? 'track');
            $name = preg_replace('~[\\\\/\x00-\x1f]~u', '_', $name);
            $directory = Helpers\RuntimeConfig::path('images', __DIR__.'/images');
            if (!is_dir($directory) && !mkdir($directory, 0700, true)) { throw new \RuntimeException('Audio storage is unavailable'); }
            $localPath = $directory.'/'.mb_substr($name, 0, 150).'.mp3';
            if (file_put_contents($localPath, $track) === false) { throw new \RuntimeException('Could not save the audio file'); }
            $this->downloadedDuration = self::getMp3Duration($localPath);
            $this->meta['data']['duration'] = $this->downloadedDuration;
            return $localPath;
        } else {
            return false;
        }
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

    public function getSpotifyTrackId($shortUrl)
    {
        $ch = curl_init($shortUrl);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_NOBODY, true);
        curl_exec($ch);
        $finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        // Check if the link contains a track ID
        if (preg_match('/open\.spotify\.com\/track\/([A-Za-z0-9]+)/', $finalUrl, $matches)) {
            return $matches[1];
        }
        return null;
    }

    public function log($text)
    {
        $filename = \kirde\KobametalBot\Helpers\RuntimeConfig::path('logs',__DIR__.'/logs') . '/spotifyLog_' . date("Y-m") . ".txt";
        $text = is_array($text) ? print_r($text, true) : $text;
        $log = date("Y-m-d H:i:s") . ';' . $text . "\n";
        file_put_contents($filename, $log, FILE_APPEND);
    }

}
if(!empty($_GET['url'])) {
    $inst = new Spotify($_GET['url']);
    $inst->download();
}