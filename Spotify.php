<?php

namespace kirde\KobametalBot;
require_once __DIR__.'/Helpers/RuntimeConfig.php';

use JamesHeinrich\GetID3\GetID3;

class Spotify
{
    const API_KEY = 'REMOVED_HISTORICAL_SECRET';
    public $url = '';
    private $meta;

    private $apiKey = '';

    public function __construct($url = '')
    {
        require_once __DIR__.'/Helpers/RuntimeConfig.php';
        $config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
        $this->apiKey = $config['rapidApiSpotifyKey'] ?? 'REMOVED_HISTORICAL_SECRET';

        if(stripos($url, 'link') !== false) {
            $this->url = 'https://open.spotify.com/track/' . $this->getSpotifyTrackId($url);
        } else {
            $this->url = $url;
        }
    }

    public function getMeta()
    {
        Helpers\ApiRateLimiter::throttle('spotify', 2.0);

        $headers = [
            "X-RapidAPI-Key: " . $this->apiKey,
            "X-RapidAPI-Host: spotify-downloader9.p.rapidapi.com"
        ];
        $apiUrl = 'https://spotify-downloader9.p.rapidapi.com/downloadSong?songId=' . $this->url;
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $apiUrl);
        curl_setopt($ch, CURLOPT_POST, 0);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_VERBOSE , true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $result = curl_exec($ch);
        curl_close($ch);
        $this->meta = json_decode($result, true);
        $this->log($this->meta);
        return $this->meta;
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
            $localPath = 'images/' . $this->meta['data']['artist'].' - '.$this->meta['data']['title']. '.mp3';
            file_put_contents($localPath, $track);
            $this->meta['data']['duration'] = self::getMp3Duration($localPath);
            return $localPath;
        } else {
            echo "<pre>";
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
        $fileInfo = self::getId3($localPath);

        // Check if duration info was successfully retrieved
        if (isset($fileInfo['playtime_seconds'])) {
            return (int) $fileInfo['playtime_seconds'];
        }

        return null; // Return null if duration is unavailable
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