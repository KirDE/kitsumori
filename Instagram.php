<?php

namespace kirde\KobametalBot;

class Instagram {
    // keys from https://github.com/EinfachAleks/instagramReel/blob/main/instagramReels.js
    const API_KEY = 'REMOVED_HISTORICAL_SECRET';
    public $url = '';
    private $meta;

    public function __construct($url = '') {
        $this->url = str_replace('ddinstagram', 'instagram', $url);
    }

    public function getMeta() {
        $headers = [
            "X-RapidAPI-Key: ". self::API_KEY,
            "X-RapidAPI-Host: social-media-video-downloader.p.rapidapi.com"
        ];
        $api_url = 'https://social-media-video-downloader.p.rapidapi.com/smvd/get/all?url=' . $this->url . '&filename=download';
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

    /*public function getUrl() {
        $videoUrl = '';
        $meta = empty($this->meta) ? $this->getMeta() : $this->meta;
        if(!empty($meta['links'])) {
            foreach($meta['links'] as $link) {
                if($link['quality'] == 'video_hd_original_0') {
                    $videoUrl = $link['link'];
                    break;
                }
                if($link['quality'] == 'video_render_1080p') {
                    $videoUrl = $link['link'];
                    break;
                }
                if($link['quality'] == 'video_render_1080p60') {
                    $videoUrl = $link['link'];
                    break;
                }
            }
            if(!empty($meta['links'])){
                foreach($meta['links'] as $link) {
                    if(isset($link['quality'])) {
                        $qualitiesDebug[] = $link['quality'] ." - ". $link['contentLength'] / (1024 * 1024) ;
                    }
                }
            }
        }
        return $videoUrl;
    }*/

    public function getUrl() {
        $videoUrl = '';
        $meta = empty($this->meta) ? $this->getMeta() : $this->meta;

        if (!empty($meta['links'])) {
            // Установка лимита по размеру (50 МБ)
            $maxSize = 2 * 50 * 1024 * 1024;

            foreach ($meta['links'] as $link) {
                if (isset($link['quality']) && $link['quality'] === 'video_hd_original_0') {
                    return $link['link'];
                }
                if (isset($link['quality']) && $link['quality'] === 'video_hd_original') {
                    return $link['link'];
                }
                if (isset($link['quality']) && $link['quality'] === 'video_hd_0') {
                    return $link['link'];
                }
            }

            // Сначала оставляем только ссылки с quality video_render_*
            $filteredLinks = array_filter($meta['links'], function ($link) {
                return isset($link['quality']) && preg_match('/video_render_(\d+)/', $link['quality']);
            });

            // Затем оставляем только те, которые не превышают 50 МБ
            $filteredLinks = array_filter($filteredLinks, function ($link) use ($maxSize) {
                return isset($link['contentLength']) && $link['contentLength'] <= $maxSize;
            });


            // Если после фильтрации есть доступные ссылки, сортируем по качеству
            if (!empty($filteredLinks)) {
                usort($filteredLinks, function ($a, $b) {
                    $qualityA = isset($a['quality']) && preg_match('/video_render_(\d+)/', $a['quality'], $matchA) ? (int)$matchA[1] : 0;
                    $qualityB = isset($b['quality']) && preg_match('/video_render_(\d+)/', $b['quality'], $matchB) ? (int)$matchB[1] : 0;
                    return $qualityB - $qualityA; // Сортировка по убыванию качества
                });

                // Берем первую (самую качественную) ссылку
                $bestLink = $filteredLinks[0];
                $videoUrl = $bestLink['link'];
            }
        }

        // Если нет подходящих ссылок, возвращаем пустую строку
        return $videoUrl;
    }

    public function download() {
        $videoUrl = $this->getUrl();
        if (!empty($videoUrl)) {
            $maxAttempts = 5;
            $waitSeconds = 5;
            $attempt = 0;

            while ($attempt < $maxAttempts) {
                $video = file_get_contents($videoUrl);

                // Проверяем код ответа сервера
                $httpCode = 200;
                if (isset($http_response_header)) {
                    foreach ($http_response_header as $hdr) {
                        if (preg_match('|HTTP/\S+ (\d+)|', $hdr, $match)) {
                            $httpCode = (int)$match[1];
                            break;
                        }
                    }
                }
                if ($video !== false && $httpCode < 400) {
                    // Проверим, не пришла ли вместо видео ошибка в json/text
                    if ($video !== '' && ($video[0] === '{' || $video[0] === '[')) {
                        $this->log($video);
                        return false;
                    }
                    $localPath = 'images/' . $this->meta['r_id'] . '.mp4';
                    file_put_contents($localPath, $video);
                    return $localPath;
                } elseif ($httpCode === 403 || $httpCode === 500) {
                    $this->log("Attempt #" . ($attempt + 1) . ": Received HTTP $httpCode. Retrying in $waitSeconds seconds...");
                    sleep($waitSeconds);
                    $waitSeconds += 5;
                } else {
                    // Для других ошибок не пробуем дальше, логируем и выходим из цикла
                    $this->log("Download failed with HTTP code $httpCode after attempt #" . ($attempt + 1));
                    break;
                }
                $attempt++;
            }
            $this->log('Download failed after all attempts.');
        }
        return false;
    }

    public function downloadImages() {
        $meta = empty($this->meta) ? $this->getMeta() : $this->meta;
        $imageUrls = [];
        if (!empty($meta['images']) && is_array($meta['images'])) {
            $imageUrls = $meta['images'];
        } elseif (!empty($meta['picture'])) {
            $imageUrls = [$meta['picture']];
        }
        if (empty($imageUrls)) {
            return false;
        }
        $saved = [];
        $idx = 0;
        foreach ($imageUrls as $imgUrl) {
            $img = @file_get_contents($imgUrl);
            if ($img !== false) {
                $path = 'images/' . ($meta['r_id'] ?? uniqid('ig_', true)) . '_' . $idx . '.jpg';
                file_put_contents($path, $img);
                $saved[] = $path;
                $idx++;
            } else {
                $this->log('Failed to download image: ' . $imgUrl);
            }
        }
        return count($saved) ? $saved : false;
    }

    public function log($text) {
        $filename = "logs/instaLog_" . date("Y-m") . ".txt";
        $text = is_array($text) ? print_r($text, true) : $text;
        $log = date("Y-m-d H:i:s") . ';' . $text . "\n";
        file_put_contents($filename, $log, FILE_APPEND);
    }

}
if(!empty($_GET['url'])) {
    echo '<pre>';
    $inst = new Instagram($_GET['url']);
    $inst->download();
}