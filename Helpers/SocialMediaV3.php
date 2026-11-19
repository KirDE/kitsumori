<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Adapter for the provider's v3 extraction envelope; credentials never enter URLs. */
final class SocialMediaV3
{
    public const HOST = 'social-media-video-downloader.p.rapidapi.com';

    public static function requestUrl(string $url): ?string
    {
        if (!in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http','https'], true)
            || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null || parse_url($url, PHP_URL_PORT) !== null) { return null; }
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        $path = (string)parse_url($url, PHP_URL_PATH);
        $query = [];
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        $is = static fn(string $domain): bool => $host === $domain || str_ends_with($host, '.'.$domain);
        if ($is('instagram.com') && preg_match('~^/(?:p|reel|reels|tv)/([A-Za-z0-9_-]+)/?$~', $path, $m)) {
            $endpoint = '/instagram/v3/media/post/details';
            $params = ['shortcode' => $m[1], 'renderableFormats' => 'highres'];
        } elseif ($is('instagram.com') && preg_match('~^/stories/[A-Za-z0-9_.]+/([0-9]{1,20})/?$~', $path, $m) && trim($m[1], '0') !== '') {
            // Instagram media IDs use the same base-64 shortcode for stories.
            // Resolve this single media, never the author's complete story reel.
            $endpoint = '/instagram/v3/media/post/details';
            $params = ['shortcode' => self::mediaShortcode($m[1]), 'renderableFormats' => 'highres'];
        } elseif ($is('youtube.com') || $is('youtu.be')) {
            $id = $is('youtu.be') ? trim($path, '/') : ($query['v'] ?? '');
            if (preg_match('~^/(?:shorts|embed|live)/([^/]+)/?$~', $path, $m)) { $id = $m[1]; }
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) { return null; }
            $endpoint = '/youtube/v3/video/details';
            $params = ['videoId' => $id, 'urlAccess' => 'proxied', 'renderableFormats' => 'highres'];
        } elseif ($is('facebook.com') || $is('fb.watch') || $is('fb.com')) {
            $endpoint = '/facebook/v3/post/details';
            $params = ['url' => $url, 'renderableFormats' => 'highres'];
        } elseif ($is('tiktok.com')) {
            $endpoint = '/tiktok/v3/post/details';
            $params = ['url' => $url];
        } elseif (ChatSettings::mediaFeature($url) === 'media_twitter') {
            $endpoint = '/twitter/v3/post/details';
            $params = ['url' => $url];
        } elseif (ChatSettings::mediaFeature($url) === 'media_pinterest') {
            $endpoint = '/pinterest/v3/pin/details';
            $params = ['url' => $url, 'renderableFormats' => 'highres'];
        } else {
            return null;
        }
        return 'https://'.self::HOST.$endpoint.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /** Decimal string division avoids floating-point loss and native integer overflow. */
    private static function mediaShortcode(string $decimal): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        $code = '';
        do {
            $quotient = ''; $remainder = 0;
            foreach (str_split($decimal) as $digit) {
                $value = $remainder * 10 + (int)$digit;
                $quotient .= (string)intdiv($value, 64);
                $remainder = $value % 64;
            }
            $code = $alphabet[$remainder].$code;
            $decimal = ltrim($quotient, '0');
        } while ($decimal !== '');
        return $code;
    }

    public static function normalize(?array $data, int $http, int $curlError = 0, string $sourceUrl = ''): array
    {
        $error = $data['error'] ?? null;
        if ($curlError || $http < 200 || $http >= 300 || $data === null || $error) {
            $code = is_array($error) ? (string)($error['code'] ?? '') : '';
            $message = $curlError ? 'cURL '.$curlError.': '.curl_strerror($curlError)
                : (is_array($error) ? (string)($error['message'] ?? '') : (string)($data['message'] ?? ''));
            // Only documented content codes are silent; route/auth/transport errors never are.
            $unsupported = in_array($code, ['not_found', 'unavailable', 'signin_required', 'age_restricted', 'invalid_url', 'invalid_platform_url'], true);
            return ['success' => false, 'message' => $message ?: 'Failed to fetch media data',
                'error_code' => $code, 'http_status' => $http, 'unsupported' => $unsupported];
        }
        if (!array_key_exists('contents', $data) || !is_array($data['contents'])) {
            return ['success' => false, 'message' => 'Invalid v3 response', 'http_status' => $http];
        }
        if (!empty($data['metadata']['post']['isTextOnly'])) {
            return ['success' => false, 'unsupported' => true, 'message' => 'No media found'];
        }
        if (preg_match('~^/stories/[^/]+/([0-9]+)/?$~', (string)parse_url($sourceUrl, PHP_URL_PATH), $story)) {
            $returnedId = $data['metadata']['additionalData']['pk'] ?? null;
            if (!is_string($returnedId) && !is_int($returnedId)) { $returnedId = ''; }
            if ((string)$returnedId !== ltrim($story[1], '0') || count($data['contents']) !== 1) {
                return ['success' => false, 'message' => 'Story response did not match the requested media ID'];
            }
        }
        $result = ['success' => true, 'title' => $data['metadata']['title'] ?? '',
            'r_id' => uniqid('v3_', true), 'links' => [], 'images' => [], 'image_slides' => []];
        foreach ($data['contents'] as $slide => $content) {
            if (!is_array($content)) { continue; }
            foreach (['videos', 'audios', 'renderableVideos'] as $kind) {
                foreach ($content[$kind] ?? [] as $item) {
                    if (!is_array($item) || !empty($item['error'])) { continue; }
                    $render = $kind === 'renderableVideos';
                    $url = $render ? ($item['renderConfig']['executionUrl'] ?? '') : ($item['url'] ?? '');
                    if (!is_string($url) || !str_starts_with($url, 'https://')) { continue; }
                    $metadata = is_array($item['metadata'] ?? null) ? $item['metadata'] : [];
                    // HLS is not an MP4; use a provider render or a ready stream.
                    if (!$render && (str_contains(strtolower((string)($metadata['mime_type'] ?? '')), 'mpegurl')
                        || str_ends_with(strtolower((string)parse_url($url, PHP_URL_PATH)), '.m3u8'))) { continue; }
                    $link = ['link' => $url, 'quality' => ($kind === 'audios' ? 'audio_' : 'video_').($item['label'] ?? ''),
                        'slide' => $slide, 'mimeType' => $metadata['mime_type'] ?? '',
                        'width' => $metadata['width'] ?? 0, 'height' => $metadata['height'] ?? 0,
                        'hasVideo' => $kind !== 'audios', 'hasAudio' => $kind === 'audios' || ($metadata['has_audio'] ?? $render)];
                    foreach (['content_length' => 'contentLength', 'bitrate' => 'bitrate', 'codecs' => 'codec'] as $from => $to) {
                        if (isset($metadata[$from])) { $link[$to] = $metadata[$from]; }
                    }
                    // Preserve track identity: bitrate is quality, not language preference.
                    foreach (['is_original', 'is_auto_dubbed', 'is_dubbed', 'is_descriptive', 'is_secondary', 'language', 'audio_track'] as $field) {
                        if (array_key_exists($field, $metadata)) { $link[$field] = $metadata[$field]; }
                    }
                    if ($render) { $link['renderConfig'] = $item['renderConfig']; }
                    $result['links'][] = $link;
                }
            }
            // Images accompanying videos are covers, not additional carousel slides.
            if (!empty($content['videos']) || array_filter($content['renderableVideos'] ?? [],
                static fn($item) => is_array($item) && !empty($item['renderConfig']['executionUrl']))) { continue; }
            $images = array_filter($content['images'] ?? [], static fn($i) => is_array($i) && !empty($i['url']));
            usort($images, static fn($a, $b) => (($b['metadata']['width'] ?? 0) * ($b['metadata']['height'] ?? 0)) <=> (($a['metadata']['width'] ?? 0) * ($a['metadata']['height'] ?? 0)));
            if (str_contains((string)parse_url($sourceUrl, PHP_URL_HOST), 'tiktok.com')) {
                // TikTok photo mode returns different photos, not size variants.
                foreach ($content['images'] ?? [] as $photoIndex => $image) {
                    if (!is_array($image) || empty($image['url'])) { continue; }
                    $result['images'][] = $image['url'];
                    $result['image_slides'][] = $slide + $photoIndex;
                }
            } elseif ($images) {
                $result['images'][] = $images[0]['url'];
                $result['image_slides'][] = $slide;
            }
        }
        return $result;
    }

    /** Read the bounded SSE status stream instead of polling a signed render URL. */
    public static function renderUrl(array $config, float $budgetSeconds=205.0): ?string
    {
        foreach (['executionUrl', 'sseStatusUrl'] as $field) {
            if (!is_string($config[$field] ?? null) || !str_starts_with($config[$field], 'https://')) { return null; }
        }
        if($budgetSeconds<=0){return null;}
        $deadline=microtime(true)+$budgetSeconds;
        $ch = curl_init($config['executionUrl']);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT_MS => (int)max(1,min(10000,ceil($budgetSeconds*1000))), CURLOPT_TIMEOUT_MS => (int)max(1,min(25000,ceil($budgetSeconds*1000)))]);
        $raw = curl_exec($ch); $http = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if (!in_array($http, [200, 202], true) || !is_string($raw)) { return null; }
        $start = json_decode($raw, true);
        if (!empty($start['output']['url'])) { return $start['output']['url']; }
        $remaining=$deadline-microtime(true);if($remaining<=0){return null;}
        $buffer = ''; $output = null; $finished = false;
        $ch = curl_init($config['sseStatusUrl']);
        curl_setopt_array($ch, [CURLOPT_CONNECTTIMEOUT_MS => (int)max(1,min(10000,ceil($remaining*1000))), CURLOPT_TIMEOUT_MS => (int)max(1,min(180000,ceil($remaining*1000))),
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$buffer, &$output, &$finished): int {
                $buffer .= $chunk;
                if (strlen($buffer) > 1_000_000) { return 0; }
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $pos)); $buffer = substr($buffer, $pos + 1);
                    if (!str_starts_with($line, 'data:')) { continue; }
                    $event = json_decode(trim(substr($line, 5)), true);
                    if (($event['status'] ?? '') === 'done') { $output = $event['output']['url'] ?? null; $finished = true; }
                    if (in_array($event['status'] ?? '', ['failed', 'not_found'], true)) { $finished = true; }
                }
                return $finished ? 0 : strlen($chunk);
            }]);
        curl_exec($ch); curl_close($ch);
        return is_string($output) && str_starts_with($output, 'https://') ? $output : null;
    }
}
