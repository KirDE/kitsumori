<?php

namespace kirde\KobametalBot;

use JamesHeinrich\GetID3\GetID3;

class Spotify {
    const API_KEY = 'REMOVED_HISTORICAL_SECRET';
    public $url = '';
    private $meta;

    public function __construct($url = '') {
        $this->url = $url;
    }

    public function getMeta() {
        $headers = [
            "X-RapidAPI-Key: ". self::API_KEY,
            "X-RapidAPI-Host: spotify-downloader8.p.rapidapi.com"
        ];
        $api_url = 'https://spotify-downloader8.p.rapidapi.com/api/spotify?apikey=5eb5f408&search=' . $this->url;
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $api_url);
        curl_setopt($ch, CURLOPT_POST, 0);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_VERBOSE , true);
        $result = curl_exec($ch);
        curl_close($ch);
        $this->meta =  json_decode($result, true);
        $this->log($this->meta);
        return $this->meta;
    }

    public function getUrl() {
        $trackUrl = '';
        $meta = empty($this->meta) ? $this->getMeta() : $this->meta;
        if(!empty($meta['result']['download_link'])) {
            $trackUrl = $meta['result']['download_link'];
        }
        return $trackUrl;
    }

    public function download() {
        $trackUrl = $this->getUrl();
        if(!empty($trackUrl)) {
            $track = file_get_contents($trackUrl);
            $localPath = 'images/' . $this->meta['result']['artists'].' - '.$this->meta['result']['title']. '.mp3';
            file_put_contents($localPath, $track);
            $this->meta['result']['duration'] = self::getMp3Duration($localPath);
            return $localPath;
        } else {
            echo "<pre>";
            return false;
        }
    }

    public static function getId3($localPath) {
        // Убедитесь, что файл существует
        if (!file_exists($localPath)) {
            return null;
        }

        // Создаем экземпляр getID3
        $getID3 = new getID3();

        // Анализируем файл
        return $getID3->analyze($localPath);
    }

    public static function getMp3Duration($localPath) {
        $fileInfo = self::getId3($localPath);

        // Проверяем, удалось ли получить информацию о продолжительности
        if (isset($fileInfo['playtime_seconds'])) {
            return (int) $fileInfo['playtime_seconds'];
        }

        return null; // Возвращаем null, если продолжительность недоступна
    }

    public function log($text) {
        $filename = "logs/spotifyLog_" . date("Y-m") . ".txt";
        $text = is_array($text) ? print_r($text, true) : $text;
        $log = date("Y-m-d H:i:s") . ';' . $text . "\n";
        file_put_contents($filename, $log, FILE_APPEND);
    }

}
if(!empty($_GET['url'])) {
    $inst = new Instagram();
    $inst->download($_GET['url']);
}