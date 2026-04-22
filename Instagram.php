<?php

namespace kirde\KobametalBot;

use RuntimeException;

class Instagram
{
    // keys from https://github.com/EinfachAleks/instagramReel/blob/main/instagramReels.js
    const USED_API_KEYS = [
        'REMOVED_HISTORICAL_SECRET', // 21.04.2026 OK
        'b3a94ab247msh71c8623952b637fp18e988jsn1b6709488930', // API v3
        'REMOVED_HISTORICAL_SECRET', // 09.04.2026 dead
        'REMOVED_HISTORICAL_SECRET', // 09.04.2026 dead
        "824dddee65msh76dbe040b14bfe4p12ab6ajsnc6532155d4f8", // 16.04.2026 dead
        "REMOVED_HISTORICAL_SECRET", // 21.04.2026 dead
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
        $result = curl_exec($ch);
        curl_close($ch);
        $this->meta =  json_decode($result, true);
        $this->log($this->meta);
        return $this->meta;
    }

    public function getUrl()
    {
        $videoUrl = '';
        $meta = empty($this->meta) ? $this->getMeta() : $this->meta;

        if (!empty($meta['links'])) {
            // Set size limit (1.9 GB)
            $maxSize = 1.9 * 1024 * 1024 * 1024;

            // 1. First priority: High quality direct links (video+audio)
            $priorityQualities = [
                'video_hd_original_0',
                'video_hd_original',
                'video_hd_0',
                'video_sd_original'
            ];

            foreach ($priorityQualities as $q) {
                foreach ($meta['links'] as $link) {
                    if (isset($link['quality']) && $link['quality'] === $q) {
                        return $link['link'];
                    }
                }
            }

            // 2. Second priority: Any direct link that has video+audio and fits size
            // This captures "video_sd_360p (video+audio)" etc.
            foreach ($meta['links'] as $link) {
                if (isset($link['quality']) && strpos($link['quality'], '(video+audio)') !== false 
                    && strpos($link['quality'], 'video_render') === false) {
                    if (isset($link['contentLength']) && $link['contentLength'] <= $maxSize) {
                        return $link['link'];
                    }
                    // If no contentLength, assume it fits for now or let download loop handle it
                    if (!isset($link['contentLength'])) {
                        return $link['link'];
                    }
                }
            }

            // 3. Third priority: Rendered links (server-side merging)
            // First, keep only links with quality video_render_*
            $filteredLinks = array_filter($meta['links'], function ($link) {
                return isset($link['quality']) && preg_match('/video_render_(\d+)/', $link['quality']);
            });

            // Then keep only those that do not exceed 1.9 GB
            $filteredLinks = array_filter($filteredLinks, function ($link) use ($maxSize) {
                return isset($link['contentLength']) && $link['contentLength'] <= $maxSize;
            });


            // If there are available links after filtering, sort by quality
            if (!empty($filteredLinks)) {
                usort($filteredLinks, function ($a, $b) {
                    $qualityA = isset($a['quality']) && preg_match('/video_render_(\d+)/', $a['quality'], $matchA) ? (int)$matchA[1] : 0;
                    $qualityB = isset($b['quality']) && preg_match('/video_render_(\d+)/', $b['quality'], $matchB) ? (int)$matchB[1] : 0;
                    return $qualityB - $qualityA; // Sort by descending quality
                });

                // Take the first (highest quality) link
                $bestLink = $filteredLinks[0];
                $videoUrl = $bestLink['link'];
            }
        }

        // If no suitable links, return empty string
        return $videoUrl;
    }

    public function download()
    {
        $videoUrl = $this->getUrl();
        if (!empty($videoUrl)) {
            $maxAttempts = 5;
            $waitSeconds = 5;
            $attempt = 0;
            $lastHttpCode = 0;

            while ($attempt < $maxAttempts) {
                $video = @file_get_contents($videoUrl);

                // Check server response code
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
                    // Check if an error in JSON/text came instead of video
                    if ($video !== '' && ($video[0] === '{' || $video[0] === '[')) {
                        $this->log($video);
                        $decoded = json_decode($video, true);
                        if (is_array($decoded) && !empty($decoded['message'])) {
                            return ['error' => $decoded['message']];
                        }
                        return ['error' => 'Instagram returned an error instead of video.'];
                    }
                    $localPath = 'images/' . ($this->meta['r_id'] ?? uniqid('ig_', true)) . '.mp4';
                    file_put_contents($localPath, $video);
                    return $localPath;
                } elseif (in_array($httpCode, [403, 408, 429, 500, 502, 503, 504], true)) {
                    $this->log("Attempt #" . ($attempt + 1) . ": Received HTTP $httpCode. Retrying in $waitSeconds seconds...");
                    sleep($waitSeconds);
                    $waitSeconds += 5;
                } else {
                    // For other errors, don't try further, log and exit loop
                    $this->log("Download failed with HTTP code $httpCode after attempt #" . ($attempt + 1));
                    break;
                }
                $attempt++;
            }
            $this->log('Download failed after all attempts.');
            return ['error' => "Failed to download video after $maxAttempts attempts. Server returned HTTP $lastHttpCode."];
        }
        return ['error' => 'Failed to download video. No links within specs available.'];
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