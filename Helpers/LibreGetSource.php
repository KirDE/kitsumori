<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

use RuntimeException;

require_once __DIR__.'/MediaLink.php';
require_once __DIR__.'/ChatSettings.php';

/** Only single public posts. Never give the generic CLI an arbitrary URL or a playlist. */
final class LibreGetSource
{
    public static function resolve(string $url, ?callable $redirect = null): string
    {
        $feature = ChatSettings::mediaFeature($url);
        // Share one extra HEAD request across the whole Threads redirect chain.
        $mayRetry = $feature === 'media_threads';
        for ($hop = 0; $hop <= 3; $hop++) {
            $url = MediaLink::normalize($url);
            if (!$url || strlen($url) > 2048 || !$feature || ChatSettings::mediaFeature($url) !== $feature
                || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
                break;
            }
            $host = parse_url($url, PHP_URL_HOST);
            $path = (string)parse_url($url, PHP_URL_PATH);
            $short = match ($host) {
                't.co', 'pin.it', 'vm.tiktok.com', 'vt.tiktok.com', 'fb.watch' =>
                    preg_match('~^/[a-zA-Z0-9_-]+/?$~D', $path),
                'www.tiktok.com', 'tiktok.com' => preg_match('~^/t/[a-zA-Z0-9_-]+/?$~D', $path),
                'api.pinterest.com' => $hop > 0 && preg_match('~^/url_shortener/[\w-]+(?:/redirect)?/?$~D', $path),
                'www.facebook.com', 'facebook.com', 'm.facebook.com' => preg_match('~^/share/[vr]/[a-zA-Z0-9_-]+/?$~D', $path),
                default => $feature === 'media_threads' && MediaLink::threadsShortLink($url) !== null,
            };
            if ($short) {
                if ($hop === 3) { break; }
                $target = 'https://'.$host.$path;
                $url = $redirect ? $redirect($target) : self::redirect($target, $mayRetry);
                continue;
            }
            $base = 'https://'.$host;
            $id = null;
            if (in_array($path, ['/watch', '/watch/', '/video.php'], true)) {
                parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
                if (is_string($query['v'] ?? null)) { $id = $query['v']; }
            }
            switch ($feature) {
                case 'media_youtube':
                    if (in_array($host, ['youtu.be','www.youtu.be'], true)) {
                        $id = trim($path, '/');
                    } elseif (in_array($host, ['youtube.com','www.youtube.com','m.youtube.com','music.youtube.com'], true)) {
                        if (preg_match('~^/(?:shorts|embed|live)/([^/]+)/?$~D', $path, $match)) { $id = $match[1]; }
                        elseif (rtrim($path, '/') !== '/watch') { break; }
                    } else { break; }
                    if (preg_match('/^[a-zA-Z0-9_-]{11}$/D', $id ?? '')) {
                        return 'https://www.youtube.com/watch?v='.$id;
                    }
                    break;
                case 'media_instagram':
                    if (!in_array($host, ['instagram.com','www.instagram.com','m.instagram.com'], true)) { break; }
                    if (preg_match('~^/stories/[\w.]+/\d+/?$~D', $path)) {
                        throw new RuntimeException('LibreGet cannot verify individual Instagram Stories. Send a public post or reel.');
                    }
                    if (preg_match('~^/(?:p|reels?|tv)/[\w-]+/?$~D', $path)) { return $base.$path; }
                    break;
                case 'media_threads':
                    $post = MediaLink::threadsPost($url);
                    if ($post !== null) { return $post; }
                    break;
                case 'media_facebook':
                    if (!in_array($host, ['facebook.com','www.facebook.com','m.facebook.com','web.facebook.com'], true)) { break; }
                    if ($id && ctype_digit($id)) { return $base.'/watch/?v='.$id; }
                    if (preg_match('~^/(?:[\w.-]+/)*(?:videos|reel)/\d+/?$~D', $path)
                        && !preg_match('~/(?:\.|\.\.)/~', $path)) { return $base.$path; }
                    break;
                case 'media_tiktok':
                    if (in_array($host, ['www.tiktok.com','tiktok.com','m.tiktok.com'], true)
                        && preg_match('~^/(?:@[\w.]+/(?:video|photo)|embed/v2)/\d+/?$~D', $path)) { return $base.$path; }
                    break;
                case 'media_twitter':
                    if (preg_match('~^(?:(?:www|mobile|m)\.)?(?:x|twitter)\.com$~D', $host)
                        && preg_match('~^/(?:\w+|i/web)/status/\d+(?:/(?:photo|video)/\d+)?/?$~D', $path)) { return $base.$path; }
                    break;
                case 'media_pinterest':
                    // mediaFeature already checked the complete regional domain.
                    if (preg_match('~^(?:[a-z]{2,3}\.)?pinterest\.~D', $host)
                        && preg_match('~^/pin/(?:[\w-]+--)?(\d+)/?$~D', $path, $match)) {
                        return $base.'/pin/'.$match[1].'/';
                    }
                    break;
            }
            break;
        }
        throw new RuntimeException('Unsupported media link or redirect. Send the direct link to one public post.');
    }

    private static function redirect(string $url, bool &$mayRetry): string
    {
        $ch = curl_init($url);
        // Threads redirects anonymous HEAD requests without a User-Agent to an unsupported-browser page.
        $threads = MediaLink::threadsShortLink($url) !== null;
        if ($threads) {
            curl_setopt($ch, CURLOPT_USERAGENT, 'KitsuMori/1.0');
        }
        curl_setopt_array($ch, [
            CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        while (true) {
            $ok = curl_exec($ch) !== false;
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($ok && (!$threads || ($status >= 300 && $status < 400))
                && ($next = curl_getinfo($ch, CURLINFO_REDIRECT_URL))) {
                return $next;
            }
            $errno = curl_errno($ch);
            $transient = $ok
                ? ($status >= 200 && $status < 400) || in_array($status, [408, 429, 500, 502, 503, 504], true)
                : in_array($errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT,
                    CURLE_GOT_NOTHING, CURLE_SEND_ERROR, CURLE_RECV_ERROR], true);
            $delay = max(2, (int)curl_getinfo($ch, CURLINFO_RETRY_AFTER));
            if (!$mayRetry || !$transient || $delay > 5) {
                $detail = $threads ? ($ok ? " (HTTP $status)" : " (cURL $errno)") : '';
                throw new RuntimeException("Could not resolve short link$detail. Send the direct post link.");
            }
            $mayRetry = false;
            sleep($delay);
        }
    }
}
