<?php

namespace kirde\KobametalBot;

use RuntimeException;

class Instagram
{
    // keys from https://github.com/EinfachAleks/instagramReel/blob/main/instagramReels.js
    const USED_API_KEYS = [
        'REMOVED_HISTORICAL_SECRET', // 07.06.2026 dead
        'b3a94ab247msh71c8623952b637fp18e988jsn1b6709488930', // API v3
        'REMOVED_HISTORICAL_SECRET', // 07.06.2026 OK, 14.06.26 dead
        'REMOVED_HISTORICAL_SECRET', // 01.06.2026 dead
        "824dddee65msh76dbe040b14bfe4p12ab6ajsnc6532155d4f8", // 16.04.2026 dead
        "REMOVED_HISTORICAL_SECRET", // 01.06.2026 - 07.06.2026 dead
        "REMOVED_HISTORICAL_SECRET", // 09.04.2026 dead
        "b3a94ab247msh71c8623952b637fp18e988jsn1b6709488930",
        "REMOVED_HISTORICAL_SECRET",
        "baa91a90a7msh8cfc338970835e8p130d70jsn7415d4471102",
        "REMOVED_HISTORICAL_SECRET",
        ];
    public $url = '';
    private $meta;

    private $apiKey = '';

    public function __construct($url = '')
    {
        $this->url = str_replace('ddinstagram', 'instagram', $url);
        $this->url = str_replace('kkinstagram', 'instagram', $this->url);
        $config = include __DIR__ . '/config.php';
        $this->apiKey = $config['instaDownloaderRapidApiKey'] ?? '';
    }

    public function getMeta()
    {
        Helpers\ApiRateLimiter::throttle('instagram', 2.0);

        $headers = [
            "X-RapidAPI-Key: " . $this->apiKey,
            "X-RapidAPI-Host: social-media-video-downloader.p.rapidapi.com"
        ];
        $apiUrl = 'https://social-media-video-downloader.p.rapidapi.com/smvd/get/all?url=' . $this->url . '&filename=download';
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $apiUrl);
        curl_setopt($ch, CURLOPT_POST, 0);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_VERBOSE , true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $result = curl_exec($ch);
        curl_close($ch);
        $this->meta =  json_decode($result, true);
        $this->log($this->meta);
        return $this->meta;
    }

    /**
     * Get a single best URL (legacy compat).
     */
    public function getUrl()
    {
        $urls = $this->getAllVideoUrls();
        return $urls[0] ?? '';
    }

    /**
     * Get all video URLs sorted by quality (best first).
     */
    public function getAllVideoUrls(): array
    {
        $meta = empty($this->meta) ? $this->getMeta() : $this->meta;
        if (empty($meta['links'])) {
            return [];
        }

        $maxSize = 1.9 * 1024 * 1024 * 1024;
        $urls = [];

        // 1. Named priority links (exact quality match)
        $priorityQualities = [
            'video_hd_original_0',
            'video_hd_original',
            'video_hd_0',
            'video_sd_original'
        ];
        foreach ($priorityQualities as $q) {
            foreach ($meta['links'] as $link) {
                if (isset($link['quality']) && $link['quality'] === $q && !empty($link['link'])) {
                    $urls[] = $link['link'];
                }
            }
        }

        // 2. Direct video+audio links sorted by resolution desc
        $directLinks = [];
        foreach ($meta['links'] as $link) {
            if (isset($link['quality']) && strpos($link['quality'], '(video+audio)') !== false
                && strpos($link['quality'], 'video_render') === false) {
                if (isset($link['contentLength']) && $link['contentLength'] > $maxSize) {
                    continue;
                }
                $directLinks[] = ['url' => $link['link'], 'height' => (int)($link['height'] ?? 0)];
            }
        }
        usort($directLinks, fn($a, $b) => $b['height'] - $a['height']);
        foreach ($directLinks as $dl) {
            $urls[] = $dl['url'];
        }

        // 3. Render links (server-side merging)
        $renderLinks = [];
        foreach ($meta['links'] as $link) {
            if (isset($link['quality']) && preg_match('/video_render_(\d+)/', $link['quality'], $m)) {
                if (isset($link['contentLength']) && $link['contentLength'] > $maxSize) {
                    continue;
                }
                $renderLinks[] = ['url' => $link['link'], 'res' => (int)$m[1]];
            }
        }
        usort($renderLinks, fn($a, $b) => $b['res'] - $a['res']);
        foreach ($renderLinks as $rl) {
            $urls[] = $rl['url'];
        }

        return array_values(array_unique($urls));
    }

    /**
     * Download video, trying all quality levels from best to worst.
     */
    public function download()
    {
        $allUrls = $this->getAllVideoUrls();
        if (empty($allUrls)) {
            return ['error' => 'Нет доступных ссылок для скачивания.'];
        }

        $lastHttpCode = 0;
        foreach ($allUrls as $urlIdx => $videoUrl) {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                Helpers\ApiRateLimiter::throttle('proxy_download', 1.5);
                $video = @file_get_contents($videoUrl);

                $httpCode = 0;
                if (isset($http_response_header)) {
                    foreach ($http_response_header as $hdr) {
                        if (preg_match('|HTTP/\S+ (\d+)|', $hdr, $match)) {
                            $httpCode = (int)$match[1];
                            break;
                        }
                    }
                }
                $lastHttpCode = $httpCode;

                if ($video !== false && $httpCode > 0 && $httpCode < 400) {
                    if ($video !== '' && ($video[0] === '{' || $video[0] === '[')) {
                        $this->log("URL #$urlIdx: got JSON instead of video, next...");
                        break; // next URL
                    }
                    $localPath = 'images/' . ($this->meta['r_id'] ?? uniqid('ig_', true)) . '.mp4';
                    file_put_contents($localPath, $video);
                    $this->log("OK from URL #$urlIdx (HTTP $httpCode)");
                    return $localPath;
                }

                if (in_array($httpCode, [403, 408, 429, 500, 502, 503, 504], true)) {
                    $this->log("URL #$urlIdx attempt #" . ($attempt + 1) . ": HTTP $httpCode, retrying...");
                    sleep(3);
                } else {
                    $this->log("URL #$urlIdx: HTTP $httpCode, next quality...");
                    break; // next URL
                }
            }
        }

        $this->log('Failed after all ' . count($allUrls) . ' URLs.');
        return ['error' => "Не удалось скачать видео (попробовано " . count($allUrls) . " вариантов). HTTP $lastHttpCode."];
    }

    public function downloadImages()
    {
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
            Helpers\ApiRateLimiter::throttle('proxy_download', 1.5);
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

    /**
     * Get "visible" video dimensions for Telegram/iOS.
     * Takes into account rotate and sample_aspect_ratio (SAR).
     */
    public function getVideoDimensions(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException("Input not found: $path");
        }
        $cmd = 'ffprobe -v error -print_format json -show_streams -show_format ' . escapeshellarg($path);
        $out = shell_exec($cmd);
        if (!$out) {
            throw new RuntimeException("ffprobe failed");
        }
        $j = json_decode($out, true);
        $v = null;
        foreach (($j['streams'] ?? []) as $s) {
            if (($s['codec_type'] ?? '') === 'video') { $v = $s; break; }
        }
        if (!$v) {
            throw new RuntimeException("No video stream");
        }

        $w = (int)($v['width'] ?? 0);
        $h = (int)($v['height'] ?? 0);
        if ($w <= 0 || $h <= 0) {
            throw new RuntimeException("Invalid width/height from ffprobe");
        }

        $duration = null;
        if (!empty($v['duration'])) {
            $duration = (int)round((float)$v['duration']);
        } elseif (!empty($j['format']['duration'])) {
            $duration = (int)round((float)$j['format']['duration']);
        }

        $rotate = 0;
        if (!empty($v['tags']['rotate'])) {
            $rotate = ((int)$v['tags']['rotate']) % 360;
            if ($rotate < 0) $rotate += 360;
        }

        // SAR: 'a:b' -> float (defaults to 1.0)
        $sarStr = $v['sample_aspect_ratio'] ?? '1:1';
        $sar = 1.0;
        if (strpos($sarStr, ':') !== false) {
            [$a, $b] = array_map('floatval', explode(':', $sarStr, 2));
            if ($b > 0) {
                $sar = $a / $b;
            }
        }

        // Effective "visible" width taking SAR into account
        $dispW = $w * $sar;
        $dispH = $h;

        // On 90/270 rotation, swap places
        if ($rotate === 90 || $rotate === 270) {
            $tmp = $dispW;
            $dispW = $dispH;
            $dispH = $tmp;
        }

        // Round and set to even numbers
        $even = function (int $x): int {
            return $x - ($x % 2);
        };
        $width = $even((int)round($dispW));
        $height = $even((int)round($dispH));

        // Minimum 2x2 just in case
        $width = max(2, $width);
        $height = max(2, $height);

        return [
            'width'    => $width,
            'height'   => $height,
            'duration' => $duration,   // может быть null
        ];
    }

    /**
     * Download all media (photos and videos) from the post carousel.
     * Returns an array of items, each having 'path' and 'type' ('photo' or 'video').
     */
    public function downloadAllMedia(): array
    {
        $meta = empty($this->meta) ? $this->getMeta() : $this->meta;

        // Group video links by slide index and track their thumbnails
        $videoLinksBySlide = [];
        $videoThumbs = [];
        if (!empty($meta['links']) && is_array($meta['links'])) {
            foreach ($meta['links'] as $link) {
                if (empty($link['link'])) continue;
                $quality = $link['quality'] ?? '';

                if (stripos($quality, 'video') !== false) {
                    $slideIndex = 0;
                    if (preg_match('/_(\d+)$/', $quality, $m)) {
                        $slideIndex = (int)$m[1];
                    }
                    $videoLinksBySlide[$slideIndex][] = $link;

                    if (!empty($link['thumb'])) {
                        $videoThumbs[] = $link['thumb'];
                    }
                }
            }
        }

        $media = [];

        // 1. Download all videos sequentially
        $videoIndices = array_keys($videoLinksBySlide);
        sort($videoIndices);
        foreach ($videoIndices as $vIndex) {
            $videoBytes = $this->downloadVideoFromLinks($videoLinksBySlide[$vIndex]);
            if ($videoBytes !== false && $videoBytes !== '') {
                $path = 'images/' . ($meta['r_id'] ?? uniqid('ig_', true)) . '_v_' . $vIndex . '.mp4';
                file_put_contents($path, $videoBytes);

                $item = [
                    'path' => $path,
                    'type' => 'video'
                ];

                try {
                    $dimensions = $this->getVideoDimensions($path);
                    $item['width'] = $dimensions['width'];
                    $item['height'] = $dimensions['height'];
                    $item['duration'] = $dimensions['duration'];
                } catch (\Throwable $e) {
                    // ignore / skip dimensions if analysis fails
                }

                $media[] = $item;
            }
        }

        // 2. Download all photos sequentially
        $imageUrls = [];
        if (!empty($meta['images']) && is_array($meta['images'])) {
            $imageUrls = $meta['images'];
        } elseif (!empty($meta['picture'])) {
            // Only fall back to picture if there are no videos at all (single photo post)
            if (empty($videoLinksBySlide)) {
                $imageUrls = [$meta['picture']];
            }
        }

        foreach ($imageUrls as $imgIndex => $imgUrl) {
            // Deduplicate: skip downloading if the URL is a video thumbnail
            if (in_array($imgUrl, $videoThumbs, true)) {
                continue;
            }

            Helpers\ApiRateLimiter::throttle('proxy_download', 1.5);
            $imgBytes = @file_get_contents($imgUrl);
            if ($imgBytes !== false && $imgBytes !== '') {
                if ($imgBytes !== '' && ($imgBytes[0] === '{' || $imgBytes[0] === '[')) {
                    // Reached API rate limit or got JSON error instead of image
                    continue;
                }
                $path = 'images/' . ($meta['r_id'] ?? uniqid('ig_', true)) . '_p_' . $imgIndex . '.jpg';
                file_put_contents($path, $imgBytes);

                $media[] = [
                    'path' => $path,
                    'type' => 'photo'
                ];
            }
        }

        return $media;
    }

    /**
     * Download video robustly from a list of link options for a slide,
     * sorting by quality and handling retries, transient errors and JSON check.
     */
    public function downloadVideoFromLinks(array $links)
    {
        $allUrls = [];
        $priorityQualities = [
            'video_hd_original',
            'video_hd',
            'video_sd'
        ];
        foreach ($priorityQualities as $pq) {
            foreach ($links as $link) {
                $q = $link['quality'] ?? '';
                $qClean = preg_replace('/_\d+$/', '', $q);
                if ($qClean === $pq) {
                    $allUrls[] = $link['link'];
                }
            }
        }
        foreach ($links as $link) {
            if (!in_array($link['link'], $allUrls, true)) {
                $allUrls[] = $link['link'];
            }
        }

        $lastHttpCode = 0;
        foreach ($allUrls as $urlIdx => $videoUrl) {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                Helpers\ApiRateLimiter::throttle('proxy_download', 1.5);
                $video = @file_get_contents($videoUrl);

                $httpCode = 0;
                if (isset($http_response_header)) {
                    foreach ($http_response_header as $hdr) {
                        if (preg_match('|HTTP/\S+ (\d+)|', $hdr, $match)) {
                            $httpCode = (int)$match[1];
                            break;
                        }
                    }
                }
                $isHttp = stripos($videoUrl, 'http') === 0;
                if ($video !== false && (!$isHttp || ($httpCode > 0 && $httpCode < 400))) {
                    if ($video !== '' && ($video[0] === '{' || $video[0] === '[')) {
                        $this->log("URL #$urlIdx: got JSON instead of video, next...");
                        break; // next URL
                    }
                    return $video;
                }

                if (in_array($httpCode, [403, 408, 429, 500, 502, 503, 504], true)) {
                    $this->log("URL #$urlIdx attempt #" . ($attempt + 1) . ": HTTP $httpCode, retrying...");
                    sleep(3);
                } else {
                    $this->log("URL #$urlIdx: HTTP $httpCode, next quality...");
                    break; // next URL
                }
            }
        }

        return false;
    }



    public function log($text)
    {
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