<?php

namespace kirde\KobametalBot;
require_once __DIR__.'/Helpers/RuntimeConfig.php';
require_once __DIR__.'/Helpers/MediaLink.php';
require_once __DIR__.'/Helpers/RapidApiLog.php';

use RuntimeException;

class Instagram
{
    public const TELEGRAM_VIDEO_LIMIT_BYTES = 1_900_000_000;
    public const RETRY_DELAY_SECONDS = 30;

    public $url = '';
    private $meta;
    private string $lastError = '';
    private ?float $videoDeadline = null;
    private string $videoTrace = '';
    private ?float $videoAttemptDeadline = null;


    private $apiKey = '';
    private array $apiKeys = [];
    private array $attemptedApiKeys = [];
    private ?object $bot;
    private string $botName = '';

    public function __construct($url = '', ?object $bot = null)
    {
        $this->url = Helpers\MediaLink::normalize($url) ?? '';
        $this->bot = $bot;

        require_once __DIR__.'/Helpers/RuntimeConfig.php';
        $config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
        $this->botName = Helpers\RuntimeConfig::botName($config);
        $this->apiKeys = self::configuredApiKeys($config);
        $stateKey = $this->bot ? $this->bot->getState('instaDownloaderRapidApiKey') : null;
        $this->apiKey = self::selectApiKey($config, $stateKey);
    }

    public static function configuredApiKeys(array $config): array
    {
        $keys = $config['instaDownloaderRapidApiKeys'] ?? [];
        if (!is_array($keys)) { return []; }
        return array_values(array_unique(array_filter(array_map(
            static fn($key) => is_string($key) ? trim($key) : '', $keys
        ), static fn($key) => $key !== '')));
    }

    public static function selectApiKey(array $config, mixed $state = null): string
    {
        $keys = self::configuredApiKeys($config);
        return is_string($state) && in_array($state, $keys, true) ? $state : ($keys[0] ?? '');
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    private string $rotationNotice = '';

    public function rotationNotice(): string
    {
        return $this->rotationNotice;
    }

    public function getMeta()
    {
        $this->rotationNotice = '';
        $requestUrl = Helpers\SocialMediaV3::requestUrl($this->url);
        if ($requestUrl === null) {
            return $this->meta = ['success' => false, 'unsupported' => true, 'message' => 'Unsupported media URL'];
        }
        $this->attemptedApiKeys = [];
        $contentRechecked = false;
        $steps = [];
        $exhausted = false;
        $attempt = ['lookup_id' => null, 'attempt_number' => 0, 'attempt_type' => 'initial'];
        $last = ['success' => false, 'message' => 'No downloader API keys configured'];
        while ($this->apiKey !== '') {
            $this->attemptedApiKeys[$this->apiKey] = true;
            $this->throttleMetadata();
            $attempt['lookup_id'] ??= bin2hex(random_bytes(16));
            $attempt['attempt_number']++;
            $slot = array_search($this->apiKey, $this->apiKeys, true) + 1;
            $attempt['key_slot'] = $slot;
            $startedAt = $this->metadataTime();
            [$raw, $http, $curlError] = $this->requestMetadata($requestUrl, $this->apiKey);
            $observedAt = $this->metadataTime();
            $response = is_string($raw)
                ? ['response_body' => Helpers\RapidApiLog::redact($raw, $this->apiKeys)]
                : ['transport_error' => 'cURL '.$curlError.': '.curl_strerror($curlError)];
            $result = [];
            try {
                $data = is_string($raw) ? json_decode($raw, true, flags: JSON_BIGINT_AS_STRING) : null;
                $result = Helpers\SocialMediaV3::normalize(is_array($data) ? $data : null, $http, $curlError, $this->url);
            } finally {
                // Log the attempt even if response normalization throws.
                $quota = stripos($result['message'] ?? '', 'MONTHLY quota') !== false;
                $this->logMetadataAttempt($startedAt, $observedAt, $http, $curlError, $quota, $result, $attempt + $response);
            }
            $last = $result;
            if (!empty($last['success'])) {
                if ($this->bot) { $this->bot->setState('instaDownloaderRapidApiKey', $this->apiKey); }
                break;
            }
            // The Instagram extractor can briefly report a public post missing
            // while its upstream/cache warms. Recheck once with the SAME key;
            // this is not credential rotation. Private/sign-in errors stay quiet.
            $host = strtolower((string)parse_url($this->url, PHP_URL_HOST));
            if (!$contentRechecked && $http === 200
                && ($host === 'instagram.com' || str_ends_with($host, '.instagram.com'))
                && in_array($last['error_code'] ?? '', ['not_found', 'unavailable'], true)) {
                // On contention keep the original failure and its Retry button.
                if (!self::tryRetryDelay($this->waitBeforeRetry(...))) { break; }
                $contentRechecked = true;
                $attempt['attempt_type'] = 'same_key_retry';
                continue;
            }
            // A 404 without an extraction error means this app is subscribed to
            // the retired API version. Never rotate for missing/private content.
            $keyFailure = ($last['error_code'] ?? '') === 'invalid_user_details'
                || (in_array($http, [401, 403, 404, 410], true) && empty($last['unsupported']) && empty($last['error_code']));
            if (!$keyFailure && !$quota) { break; }
            $steps[] = "#$slot (" . ($quota ? 'monthly quota' : "access error, HTTP $http") . ')';
            if (!$this->rotateApiKey()) {
                $exhausted = true;
                break;
            }
            $attempt['attempt_type'] = 'rotation';
        }
        if ($steps) {
            if (!$exhausted) {
                $steps[] = "#$slot (" . (!empty($last['success']) ? 'success' : 'metadata unavailable') . ')';
            }
            $this->rotationNotice = 'RapidAPI: ' . implode(' → ', $steps)
                . ($exhausted ? '. No usable keys left.' : '.');
        }
        return $this->meta = $last;
    }

    /** One sleeping worker across all bots, URLs and both retry paths. */
    public static function tryRetryDelay(callable $wait): bool
    {
        try {
            $dir = Helpers\RuntimeConfig::path('data', sys_get_temp_dir());
            $lock = @fopen($dir . '/instagram-retry.lock', 'c');
        } catch (\RuntimeException $error) {
            return false;
        }
        if (!$lock) { return false; }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) { return false; }
            $wait(self::RETRY_DELAY_SECONDS);
            return true;
        } finally {
            fclose($lock);
        }
    }

    protected function waitBeforeRetry(int $seconds): void
    {
        sleep($seconds);
    }

    protected function metadataTime(): int
    {
        return time();
    }

    private function logMetadataAttempt(
        int $startedAt,
        int $observedAt,
        int $http,
        int $curlError,
        bool $quota,
        array $result,
        array $attempt,
    ): void {
        $success = !empty($result['success']);
        $code = $result['error_code'] ?? '';
        $knownCodes = ['not_found', 'unavailable', 'signin_required', 'age_restricted',
            'invalid_url', 'invalid_platform_url', 'invalid_user_details'];
        $limit = match (true) {
            $quota => 'monthly_quota',
            $http === 429 => 'rate_limit',
            default => null,
        };
        $this->log([
            'event' => 'rapidapi_metadata_attempt',
            'api_version' => 3,
            'bot_name' => $this->botName,
            ...$attempt,
            'key_id' => hash('sha256', "rapidapi-metadata\0".$this->apiKey),
            'started_at' => gmdate('Y-m-d\TH:i:s\Z', $startedAt),
            'observed_at' => gmdate('Y-m-d\TH:i:s\Z', $observedAt),
            'success' => $success,
            'http_status' => $http,
            'curl_error' => $curlError,
            'limit' => $limit,
            'error_code' => $success ? '' : (in_array($code, $knownCodes, true) ? $code : 'other'),
            'media_links' => count($result['links'] ?? []),
            'image_count' => count($result['images'] ?? []),
        ]);
    }

    protected function throttleMetadata(): void
    {
        Helpers\ApiRateLimiter::throttle('instagram', 2.0);
    }

    /** @return array{string|false, int, int} Original response, HTTP status and cURL error. */
    protected function requestMetadata(string $url, string $key): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['X-RapidAPI-Key: '.$key, 'X-RapidAPI-Host: '.Helpers\SocialMediaV3::HOST]]);
        $raw = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $error = curl_errno($ch); curl_close($ch);
        return [$raw, $http, $error];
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
        return $this->filterAndSortLinks($meta['links']);
    }

    /**
     * Filter out only_video and only_audio links, and sort the remaining links
     * by priority (Instagram named priorities first, then by resolution descending).
     */
    private function filterAndSortLinks(array $links): array
    {
        $maxSize = 1.9 * 1024 * 1024 * 1024;
        $filteredLinks = [];
        foreach ($links as $link) {
            if (empty($link['link'])) {
                continue;
            }
            $q = $link['quality'] ?? '';
            // Filter out only_video and only_audio links (DASH streams without merged tracks)
            if (stripos($q, 'only_video') !== false || stripos($q, 'only_audio') !== false) {
                continue;
            }
            // Skip files exceeding max size limits
            if (isset($link['contentLength']) && $link['contentLength'] > $maxSize) {
                continue;
            }
            $filteredLinks[] = $link;
        }

        $getResolution = function($link) {
            if (!empty($link['height'])) {
                return (int)$link['height'];
            }
            $q = $link['quality'] ?? '';
            if (preg_match('/(\d+)p/', $q, $m)) {
                return (int)$m[1];
            }
            if (preg_match('/video_render_(\d+)/', $q, $m)) {
                return (int)$m[1];
            }
            return 0;
        };

        $getPriorityScore = function($link) {
            $q = $link['quality'] ?? '';
            $qClean = preg_replace('/_\d+$/', '', $q);

            // Exact quality matching for priority Instagram named keys
            if ($qClean === 'video_hd_original' || $qClean === 'video_hd_original_0') {
                return 10000;
            }
            if ($qClean === 'video_hd' || $qClean === 'video_hd_0') {
                return 9000;
            }
            if ($qClean === 'video_sd' || $qClean === 'video_sd_original') {
                return 8000;
            }
            return 0;
        };

        // Sort by priority score first, then by resolution score, desc
        usort($filteredLinks, function($a, $b) use ($getResolution, $getPriorityScore) {
            $scoreA = $getPriorityScore($a);
            $scoreB = $getPriorityScore($b);
            if ($scoreA !== $scoreB) {
                return $scoreB - $scoreA;
            }

            $resA = $getResolution($a);
            $resB = $getResolution($b);
            return $resB - $resA;
        });

        $urls = [];
        foreach ($filteredLinks as $link) {
            $urls[] = $link['link'];
        }

        return array_values(array_unique($urls));
    }

    public static function buildVideoDownloadPlans(array $links): array
    {
        $ready = [];
        $videoOnly = [];
        $audioOnly = [];

        foreach ($links as $link) {
            if (!is_array($link) || empty($link['link'])) {
                continue;
            }

            $size = self::linkSize($link);
            if ($size !== null && $size >= self::TELEGRAM_VIDEO_LIMIT_BYTES) {
                continue;
            }

            $knownVideoCodec = self::linkKnownVideoCodec($link);
            if ($knownVideoCodec !== null && $knownVideoCodec !== 'h264') {
                continue;
            }

            $kind = self::linkStreamKind($link);
            if ($kind === 'audio') {
                $audioOnly[] = $link;
            } elseif ($kind === 'video') {
                $videoOnly[] = $link;
            } else {
                $ready[] = $link;
            }
        }

        // Never silently replace an available original with an automatic dub,
        // even when its bitrate is a few bits higher or a transfer fails.
        $originalAudio = array_values(array_filter($audioOnly, static fn($link) => self::isOriginalAudio($link)));
        $originalReady = array_values(array_filter($ready, static fn($link) => self::isOriginalAudio($link)));
        $hasOriginalTrack = $originalAudio !== [] || $originalReady !== [];
        if ($hasOriginalTrack) {
            $audioOnly = $originalAudio;
            // Unknown/default ready tracks can be dubbed. They remain video
            // inputs for explicit remuxing, but not standalone fallbacks.
        } else { $originalReady = $ready; }

        usort($audioOnly, static function (array $a, array $b): int {
            return self::linkAudioScore($b) <=> self::linkAudioScore($a);
        });

        $plans = [];
        // Some providers label adaptive video streams only by resolution. Add
        // ready-looking video links as assembly fallbacks too: the ready plan
        // is tried first at equal quality, then ffprobe decides whether it
        // actually contains audio.
        $potentialVideoStreams = array_filter(array_merge($videoOnly, $ready), static fn($link) => !isset($link['renderConfig']));
        foreach ($potentialVideoStreams as $video) {
            foreach ($audioOnly as $audio) {
                $videoSize = self::linkSize($video);
                $audioSize = self::linkSize($audio);
                if ($videoSize !== null && $audioSize !== null &&
                    ($videoSize + $audioSize) >= self::TELEGRAM_VIDEO_LIMIT_BYTES) {
                    continue;
                }
                $plans[] = [
                    'kind' => 'assemble',
                    'height' => self::linkResolution($video),
                    'audio_score' => self::linkAudioScore($audio),
                    'video' => $video,
                    'audio' => $audio,
                ];
            }
        }

        // With no separate audio anywhere in this slide, video-only may be an
        // originally silent clip. Keep the existing ffprobe final validation.
        $standalone = $hasOriginalTrack ? $originalReady : ($audioOnly === [] ? array_merge($ready, $videoOnly) : $ready);
        foreach ($standalone as $link) {
            $plans[] = [
                'kind' => 'ready',
                'height' => self::linkResolution($link),
                'link' => $link,
            ];
        }

        usort($plans, static function (array $a, array $b): int {
            $resolution = ($b['height'] ?? 0) <=> ($a['height'] ?? 0);
            if ($resolution !== 0) {
                return $resolution;
            }
            // At equal resolution a ready file avoids needless downloading and
            // encoding. A higher-resolution assembled stream still wins.
            $kind = (($a['kind'] ?? '') === 'ready' ? 0 : 1)
                <=> (($b['kind'] ?? '') === 'ready' ? 0 : 1);
            if ($kind !== 0) {
                return $kind;
            }
            return ($b['audio_score'] ?? 0) <=> ($a['audio_score'] ?? 0);
        });

        return $plans;
    }

    private static function isOriginalAudio(array $link): bool
    {
        return ($link['is_original'] ?? false) === true
            && empty($link['is_auto_dubbed']) && empty($link['is_dubbed'])
            && empty($link['is_descriptive']) && empty($link['is_secondary']);
    }

    private static function linkStreamKind(array $link): string
    {
        if (array_key_exists('hasVideo', $link) && !$link['hasVideo']) {
            return 'audio';
        }
        if (array_key_exists('hasAudio', $link) && !$link['hasAudio']) {
            return 'video';
        }

        $quality = strtolower((string)($link['quality'] ?? ''));
        $mime = strtolower((string)($link['mimeType'] ?? $link['mime_type'] ?? $link['type'] ?? ''));
        if (preg_match('/(?:audio[_ -]?only|only[_ -]?audio|without[_ -]?video|no[_ -]?video)/', $quality) ||
            str_starts_with($mime, 'audio/')) {
            return 'audio';
        }
        if (preg_match('/(?:video[_ -]?only|only[_ -]?video|without[_ -]?audio|no[_ -]?audio)/', $quality)) {
            return 'video';
        }
        if (str_contains($quality, 'audio') && !str_contains($quality, 'video')) {
            return 'audio';
        }
        return 'ready';
    }

    private static function linkSize(array $link): ?int
    {
        foreach (['contentLength', 'content_length', 'filesize', 'fileSize', 'size'] as $key) {
            if (isset($link[$key]) && is_numeric($link[$key])) {
                return max(0, (int)$link[$key]);
            }
        }
        return null;
    }

    private static function linkResolution(array $link): int
    {
        if (!empty($link['height']) && is_numeric($link['height'])) {
            return (int)$link['height'];
        }
        $quality = (string)($link['quality'] ?? '');
        if (preg_match('/(\d{3,4})p/i', $quality, $matches)) {
            return (int)$matches[1];
        }
        if (preg_match('/video_render_(\d+)/i', $quality, $matches)) {
            return (int)$matches[1];
        }
        return 0;
    }

    private static function linkAudioScore(array $link): int
    {
        foreach (['bitrate', 'audioBitrate', 'abr'] as $key) {
            if (isset($link[$key]) && is_numeric($link[$key])) {
                return (int)$link[$key];
            }
        }
        return self::linkSize($link) ?? 0;
    }

    private static function linkKnownVideoCodec(array $link): ?string
    {
        $haystack = strtolower(implode(' ', array_filter([
            (string)($link['codec'] ?? ''),
            (string)($link['vcodec'] ?? ''),
            (string)($link['videoCodec'] ?? ''),
            (string)($link['mimeType'] ?? $link['mime_type'] ?? ''),
            // Render URLs contain opaque source configs, not output codec evidence.
            isset($link['renderConfig']) ? '' : (string)($link['link'] ?? ''),
        ])));
        if (preg_match('/(?:h264|avc1)/', $haystack)) {
            return 'h264';
        }
        if (preg_match('/(?:av01|\bav1\b)/', $haystack)) {
            return 'av1';
        }
        if (preg_match('/(?:vp09|\bvp9\b)/', $haystack)) {
            return 'vp9';
        }
        if (preg_match('/(?:h265|hevc|hev1|hvc1)/', $haystack)) {
            return 'hevc';
        }
        return null;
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
                    $localPath = Helpers\MediaStorage::storeDownloadedVideo(
                        ($this->meta['r_id'] ?? uniqid('ig_', true)) . '.mp4',
                        $video
                    );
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
                $path = Helpers\MediaStorage::storeDownloadedImage(
                    ($meta['r_id'] ?? uniqid('ig_', true)) . '_' . $idx . '.jpg',
                    $img
                );
                $saved[] = $path;
                $idx++;
            } else {
                $this->log('Failed to download image: ' . Helpers\RapidApiLog::redact($imgUrl, $this->apiKeys));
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
        $cmd = 'timeout -s KILL 10 ffprobe -v error -print_format json -show_streams -show_format ' . escapeshellarg($path);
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

        // Group video and separate audio links by slide index, and track video
        // thumbnails so carousel covers are not emitted as duplicate photos.
        $videoLinksBySlide = [];
        $audioLinksBySlide = [];
        $unindexedAudio = [];
        $videoThumbs = [];
        if (!empty($meta['links']) && is_array($meta['links'])) {
            foreach ($meta['links'] as $link) {
                if (empty($link['link'])) continue;
                $quality = (string)($link['quality'] ?? '');
                $streamKind = self::linkStreamKind($link);
                $slideIndex = self::linkSlideIndex($link);

                if ($streamKind === 'audio') {
                    if ($slideIndex === null) {
                        $unindexedAudio[] = $link;
                    } else {
                        $audioLinksBySlide[$slideIndex][] = $link;
                    }
                    continue;
                }

                $mime = strtolower((string)($link['mimeType'] ?? $link['mime_type'] ?? $link['type'] ?? ''));
                $looksLikeVideo = $streamKind === 'video'
                    || stripos($quality, 'video') !== false
                    || str_starts_with($mime, 'video/')
                    || preg_match('/\d{3,4}p/i', $quality) === 1;
                if ($looksLikeVideo) {
                    $videoLinksBySlide[$slideIndex ?? 0][] = $link;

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
            $candidateLinks = array_merge(
                $videoLinksBySlide[$vIndex],
                $audioLinksBySlide[$vIndex] ?? ($vIndex === 0 ? $unindexedAudio : [])
            );
            $filename = ($meta['r_id'] ?? uniqid('ig_', true)) . '_v_' . $vIndex . '.mp4';
            $path = $this->downloadBestVideoFile($candidateLinks, $filename);
            if ($path !== false) {

                $item = [
                    'path' => $path,
                    'type' => 'video',
                    '_slide' => $vIndex
                ];

                $dimensions = $this->getVideoDimensions($path);
                $item['width'] = $dimensions['width'];
                $item['height'] = $dimensions['height'];
                $item['duration'] = $dimensions['duration'];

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
            unset($http_response_header);
            $imgBytes = @file_get_contents($imgUrl);
            if ($imgBytes === false) {
                $this->lastError = 'Image download connection failed';
                foreach ($http_response_header ?? [] as $header) { if (preg_match('~HTTP/\S+ ([0-9]{3})~', $header, $status)) { $this->lastError = 'HTTP '.$status[1].' while downloading image'; break; } }
            }
            if ($imgBytes !== false && $imgBytes !== '') {
                if ($imgBytes !== '' && ($imgBytes[0] === '{' || $imgBytes[0] === '[')) {
                    // Reached API rate limit or got JSON error instead of image
                    continue;
                }
                $path = Helpers\MediaStorage::storeDownloadedImage(
                    ($meta['r_id'] ?? uniqid('ig_', true)) . '_p_' . $imgIndex . '.jpg',
                    $imgBytes
                );

                $media[] = [
                    'path' => $path,
                    'type' => 'photo',
                    'source_kind' => 'instagram',
                    '_slide' => $meta['image_slides'][$imgIndex] ?? $imgIndex
                ];
            }
        }

        if (isset($meta['image_slides'])) {
            usort($media, static fn($a, $b) => ($a['_slide'] ?? 0) <=> ($b['_slide'] ?? 0));
        }
        foreach ($media as &$item) { unset($item['_slide']); }
        return $media;
    }

    private static function linkSlideIndex(array $link): ?int
    {
        foreach (['slide', 'slideIndex', 'index'] as $key) {
            if (isset($link[$key]) && is_numeric($link[$key])) {
                return max(0, (int)$link[$key]);
            }
        }

        $quality = (string)($link['quality'] ?? '');
        if (preg_match('/_(\d{1,2})$/', $quality, $matches)) {
            return (int)$matches[1];
        }
        return null;
    }

    /**
     * Prefer a higher-resolution self-assembled video+audio pair over a lower
     * quality ready file. Every returned file is H.264, has AAC when an audio
     * stream is present, and stays below Telegram's upload limit.
     */
    protected function videoDownloadLimits():array
    {
        return ['total'=>180.0,'first_byte'=>12.0,'ready_after'=>45.0,'low_speed'=>16384,'low_seconds'=>15];
    }

    private function downloadBestVideoFile(array $links, string $filename)
    {
        $plans=self::buildVideoDownloadPlans($links);$start=microtime(true);$limits=$this->videoDownloadLimits();
        $this->videoDeadline=$start+$limits['total'];$this->videoTrace=bin2hex(random_bytes(6));
        $this->log(['event'=>'video_start','trace'=>$this->videoTrace,'source'=>substr(hash('sha256',$this->url),0,12),'plans'=>count($plans),'budget'=>$limits['total']]);
        $sources=[];$sourceFiles=[];$sourceErrors=[];$validated=[];$remaining=array_keys($plans);
        $fetch=function(string $url)use(&$sources,&$sourceFiles,&$sourceErrors){
            $key=hash('sha256',$url);
            if(array_key_exists($key,$sources)){$this->lastError=$sourceErrors[$key]??'';return $sources[$key];}
            $path=$this->downloadLinkToTemporaryFile($url);$sources[$key]=$path;$sourceErrors[$key]=$path===false?$this->lastError:'';
            if($path!==false){$sourceFiles[]=$path;}
            return $path;
        };
        if(!$plans){$this->lastError='No compatible H.264 video format below the upload limit';}
        try {
            while($remaining){
                if(microtime(true)>=$this->videoDeadline){$this->lastError='Video preparation time budget exhausted';break;}
                // Preserve resolution priority initially; after slow failed attempts,
                // give a ready fallback its own chance before spending all the budget.
                $position=0;
                if(microtime(true)-$start>=$limits['ready_after']){
                    foreach($remaining as $pos=>$index){if($plans[$index]['kind']==='ready'){$position=$pos;break;}}
                }
                $planIndex=$remaining[$position];array_splice($remaining,$position,1);$plan=$plans[$planIndex];
                $readyPending=false;foreach($remaining as $index){if($plans[$index]['kind']==='ready'){$readyPending=true;break;}}
                // A progressing but very slow adaptive transfer must not starve
                // the final ready fallback of its entire remaining budget.
                $reserve=$plan['kind']==='assemble' && $readyPending?min(45.0,$limits['total']/4):0.0;
                $this->videoAttemptDeadline=$this->videoDeadline-$reserve;
                $attempt=microtime(true);$output=null;$stage='video';$selected=false;$this->lastError='';
                try {
                    $output=$this->temporaryMediaPath('.mp4');
                    if($plan['kind']==='assemble'){
                        $video=$fetch($plan['video']['link']);
                        if($video===false){$stage='video_transfer';continue;}
                        $key=hash('sha256',$plan['video']['link']);
                        if(!isset($validated['video'][$key])){$probe=$this->probeMedia($video);$validated['video'][$key]=$this->hasStream($probe,'video') && $this->streamCodec($probe,'video')==='h264';}
                        if(!$validated['video'][$key]){$sources[$key]=false;$stage='video_validation';$this->lastError='Source has no compatible H.264 video';$sourceErrors[$key]=$this->lastError;continue;}
                        // Do not fetch any audio for a video that failed. Reuse both
                        // successes and failures for alternative stream combinations.
                        $stage='audio_transfer';$audio=$fetch($plan['audio']['link']);
                        if($audio===false){continue;}
                        $key=hash('sha256',$plan['audio']['link']);
                        if(!isset($validated['audio'][$key])){$validated['audio'][$key]=$this->hasStream($this->probeMedia($audio),'audio');}
                        if(!$validated['audio'][$key]){$sources[$key]=false;$stage='audio_validation';$this->lastError='Source has no audio stream';$sourceErrors[$key]=$this->lastError;continue;}
                        $stage='assemble';if(!$this->assembleTelegramVideo($video,$audio,$output)){continue;}
                    } else {
                        $url=$plan['link']['link'];
                        if(isset($plan['link']['renderConfig'])){
                            $renderStart=microtime(true);$url=Helpers\SocialMediaV3::renderUrl($plan['link']['renderConfig'],max(0,min(45,$this->videoDeadline-microtime(true))));
                            $this->log(['event'=>'video_render','trace'=>$this->videoTrace,'plan'=>$planIndex,'elapsed'=>round(microtime(true)-$renderStart,3),'ready'=>$url!==null]);
                            if($url===null){$this->lastError='Renderer did not produce a URL within its time budget';}
                        }
                        $input=$url?$fetch($url):false;
                        if($input===false){$stage='ready_transfer';continue;}
                        $stage='normalize';if(!$this->normalizeReadyTelegramVideo($input,$output)){continue;}
                    }
                    $stage='validate';if(!$this->isTelegramCompatibleVideo($output)){$this->lastError='Final video validation failed';continue;}
                    $path=Helpers\MediaStorage::storeDownloadedVideoFile($filename,$output);$output=null;$selected=true;
                    $this->log(['event'=>'video_selected','trace'=>$this->videoTrace,'plan'=>$planIndex,'kind'=>$plan['kind'],'height'=>$plan['height']??0,'bytes'=>filesize($path),'elapsed'=>round(microtime(true)-$start,3)]);
                    return $path;
                } catch(\Throwable $e){$this->lastError=$e->getMessage();$stage='exception';}
                finally {
                    if(!$selected){
                        require_once __DIR__.'/Helpers/DownloadError.php';
                        $this->log(['event'=>'video_plan_failed','trace'=>$this->videoTrace,'plan'=>$planIndex,'stage'=>$stage,'elapsed'=>round(microtime(true)-$attempt,3),'reason'=>Helpers\DownloadError::text($this->lastError,'Source failed earlier in this request')]);
                    }
                    if($output!==null && is_file($output)){@unlink($output);}
                }
            }
            return false;
        } finally {
            foreach($sourceFiles as $path){if(is_file($path)){@unlink($path);}}
            $this->log(['event'=>'video_finished','trace'=>$this->videoTrace,'elapsed'=>round(microtime(true)-$start,3),'unique_sources'=>count($sources)]);
            $this->videoDeadline=null;$this->videoAttemptDeadline=null;
        }
    }

    protected function throttleVideoDownload(float $remaining):bool
    {
        return Helpers\ApiRateLimiter::tryThrottle('proxy_download',1.5,$remaining);
    }

    protected function downloadLinkToTemporaryFile(string $url)
    {
        $limits=$this->videoDownloadLimits();$deadline=$this->videoAttemptDeadline??$this->videoDeadline??(microtime(true)+$limits['total']);
        if(!$this->throttleVideoDownload(max(0,$deadline-microtime(true)))){
            $this->lastError='Download rate-limit wait exceeds remaining time budget';return false;
        }
        $remaining=$deadline-microtime(true);if($remaining<=0){$this->lastError='Video preparation time budget exhausted';return false;}
        $path=$this->temporaryMediaPath('.part');$handle=fopen($path,'wb');if($handle===false){return false;}
        $start=microtime(true);$abort='';$bodyTime=null;$curl=curl_init($url);
        curl_setopt_array($curl,[CURLOPT_FILE=>$handle,CURLOPT_FOLLOWLOCATION=>true,
            CURLOPT_CONNECTTIMEOUT_MS=>(int)max(1,min(5000,ceil($remaining*1000))),CURLOPT_TIMEOUT_MS=>(int)max(1,ceil($remaining*1000)),
            CURLOPT_LOW_SPEED_LIMIT=>$limits['low_speed'],CURLOPT_LOW_SPEED_TIME=>$limits['low_seconds'],
            CURLOPT_MAXREDIRS=>5,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,
            CURLOPT_FAILONERROR=>false,CURLOPT_NOPROGRESS=>false,
            CURLOPT_XFERINFOFUNCTION=>static function($resource,$total,$downloaded)use($start,$deadline,$limits,&$abort,&$bodyTime):int{
                if($downloaded>0 && $bodyTime===null){$bodyTime=microtime(true)-$start;}
                if($downloaded>=self::TELEGRAM_VIDEO_LIMIT_BYTES){$abort='size_limit';return 1;}
                if(microtime(true)>=$deadline){$abort='total_budget';return 1;}
                if($downloaded<=0 && microtime(true)-$start>=$limits['first_byte']){$abort='first_byte_timeout';return 1;}
                return 0;
            }]);
        $success=curl_exec($curl);$error=curl_errno($curl);$http=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE);
        $first=(float)curl_getinfo($curl,CURLINFO_STARTTRANSFER_TIME);curl_close($curl);fclose($handle);
        clearstatcache(true,$path);$bytes=is_file($path)?filesize($path):0;
        $ok=$success && $http<400 && $bytes>0 && $bytes<self::TELEGRAM_VIDEO_LIMIT_BYTES;
        $reason=$ok?'ok':($abort!==''?$abort:($http>=400?'http_'.$http:($error?'curl_'.$error:'empty_media')));
        if(!$ok && $abort==='' && $error===CURLE_OPERATION_TIMEDOUT){$reason=microtime(true)>=$deadline-0.05?'time_budget':($bytes>0?'low_speed_timeout':'connect_timeout');}
        $this->log(['event'=>'video_transfer','trace'=>$this->videoTrace,'source'=>substr(hash('sha256',$url),0,12),
            'elapsed'=>round(microtime(true)-$start,3),'headers_time'=>round($first,3),'first_body'=>$bodyTime===null?null:round($bodyTime,3),'bytes'=>$bytes,'http'=>$http,'curl'=>$error,'result'=>$reason]);
        if(!$ok){$this->lastError='Media transfer failed: '.$reason;@unlink($path);return false;}
        return $path;
    }

    private function processingSeconds(int $maximum):int
    {
        $deadline=$this->videoAttemptDeadline??$this->videoDeadline;
        return $deadline===null?$maximum:max(0,min($maximum,(int)floor($deadline-microtime(true))));
    }

    private function assembleTelegramVideo(string $videoInput, string $audioInput, string $output): bool
    {
        $videoProbe = $this->probeMedia($videoInput);
        $audioProbe = $this->probeMedia($audioInput);
        if (!$this->hasStream($videoProbe, 'video') || !$this->hasStream($audioProbe, 'audio')) {
            $this->lastError = 'Required video or audio stream is missing';
            return false;
        }

        if ($this->streamCodec($videoProbe, 'video') !== 'h264') {
            $this->lastError = 'Video codec is not H.264';
            return false;
        }

        $audioCompatible = $this->streamCodec($audioProbe, 'audio') === 'aac';
        $arguments = $audioCompatible
            ? ['-c', 'copy']
            : ['-c:v', 'copy', '-c:a', 'aac', '-b:a', '160k'];

        if (!$this->runFfmpeg([$videoInput, $audioInput], $output, $arguments)) {
            return false;
        }
        return $this->fitsTelegramVideoLimit($output);
    }

    private function normalizeReadyTelegramVideo(string $input, string $output): bool
    {
        $probe = $this->probeMedia($input);
        if (!$this->hasStream($probe, 'video')) {
            $this->lastError = 'Downloaded file has no video stream';
            return false;
        }

        if ($this->streamCodec($probe, 'video') !== 'h264') {
            $this->lastError = 'Video codec '.$this->streamCodec($probe, 'video').' is not supported (H.264 required)';
            return false;
        }

        $hasAudio = $this->hasStream($probe, 'audio');
        $audioCompatible = !$hasAudio || $this->streamCodec($probe, 'audio') === 'aac';
        $arguments = $audioCompatible
            ? ['-c', 'copy']
            : ['-c:v', 'copy', '-c:a', 'aac', '-b:a', '160k'];
        if (!$this->runFfmpeg([$input], $output, $arguments, $hasAudio)) {
            return false;
        }
        return $this->fitsTelegramVideoLimit($output);
    }

    private function fitsTelegramVideoLimit(string $output): bool
    {
        clearstatcache(true, $output);
        return is_file($output)
            && filesize($output) > 0
            && filesize($output) < self::TELEGRAM_VIDEO_LIMIT_BYTES;
    }

    private function runFfmpeg(
        array $inputs,
        string $output,
        array $codecArguments,
        bool $includeAudio = true
    ): bool
    {
        $seconds=$this->processingSeconds(120);if($seconds<=0){$this->lastError='Video preparation time budget exhausted';return false;}
        $parts = ['timeout','-s','KILL',(string)$seconds,'ffmpeg', '-y', '-loglevel', 'error'];
        foreach ($inputs as $input) {
            $parts[] = '-i';
            $parts[] = $input;
        }
        $parts = array_merge($parts, ['-map', '0:v:0']);
        if ($includeAudio) {
            if (count($inputs) > 1) {
                $parts = array_merge($parts, ['-map', '1:a:0']);
            } else {
                $parts = array_merge($parts, ['-map', '0:a:0']);
            }
        }
        $parts = array_merge($parts, $codecArguments, ['-movflags', '+faststart', '-shortest', $output]);
        $command = implode(' ', array_map('escapeshellarg', $parts)) . ' 2>&1';
        exec($command, $lines, $exitCode);
        if ($exitCode !== 0) {
            $this->lastError = 'ffmpeg failed: '.implode(' ', array_slice($lines, -4));
            $this->log('ffmpeg failed.');
            return false;
        }
        return is_file($output) && filesize($output) > 0;
    }

    private function probeMedia(string $path): ?array
    {
        $seconds=$this->processingSeconds(10);if($seconds<=0){return null;}
        $command = 'timeout -s KILL '.(string)$seconds.' ffprobe -v error -print_format json -show_streams -show_format ' .
            escapeshellarg($path) . ' 2>/dev/null';
        $output = shell_exec($command);
        $data = is_string($output) ? json_decode($output, true) : null;
        return is_array($data) ? $data : null;
    }

    private function hasStream(?array $probe, string $type): bool
    {
        foreach (($probe['streams'] ?? []) as $stream) {
            if (($stream['codec_type'] ?? '') === $type) {
                return true;
            }
        }
        return false;
    }

    private function streamCodec(?array $probe, string $type): string
    {
        foreach (($probe['streams'] ?? []) as $stream) {
            if (($stream['codec_type'] ?? '') === $type) {
                return strtolower((string)($stream['codec_name'] ?? ''));
            }
        }
        return '';
    }

    private function isTelegramCompatibleVideo(string $path): bool
    {
        if (!is_file($path) || filesize($path) >= self::TELEGRAM_VIDEO_LIMIT_BYTES) {
            return false;
        }
        $probe = $this->probeMedia($path);
        return $this->hasStream($probe, 'video')
            && $this->streamCodec($probe, 'video') === 'h264'
            && (!$this->hasStream($probe, 'audio')
                || $this->streamCodec($probe, 'audio') === 'aac');
    }

    private function temporaryMediaPath(string $suffix): string
    {
        $base = tempnam(\kirde\KobametalBot\Helpers\RuntimeConfig::path('temp',sys_get_temp_dir()), 'koba-media-');
        if ($base === false) {
            throw new RuntimeException('Unable to allocate a temporary media file.');
        }
        @unlink($base);
        return $base . $suffix;
    }

    /**
     * Download video robustly from a list of link options for a slide,
     * sorting by quality and handling retries, transient errors and JSON check.
     */
    public function downloadVideoFromLinks(array $links)
    {
        $allUrls = $this->filterAndSortLinks($links);
        if (empty($allUrls)) {
            return false;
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



    public function rotateApiKey(): bool
    {
        $this->attemptedApiKeys[$this->apiKey] = true;
        foreach ($this->apiKeys as $key) {
            if (!isset($this->attemptedApiKeys[$key])) {
                $this->apiKey = $key;
                return true;
            }
        }
        return false;
    }

    public function log($text)
    {
        $directory = Helpers\RuntimeConfig::path('logs', __DIR__.'/logs');
        $timestamp = date('Y-m-d H:i:s');
        if (is_array($text) && ($text['event'] ?? null) === 'rapidapi_metadata_attempt') {
            $timestamp = str_replace('T', ' ', substr($text['started_at'], 0, 19));
            // The monthly report reads this bot-tagged JSON envelope directly.
            $record = $timestamp.';'.json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
        } else {
            $record = Helpers\RuntimeConfig::logRecord(is_array($text) ? print_r($text, true) : $text, $this->botName);
        }
        $filename = $directory.'/instaLog_'.substr($timestamp, 0, 7).'.txt';
        file_put_contents($filename, $record, FILE_APPEND | LOCK_EX);
    }

}

