<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Local normalization shared by trigger detection, source claims and provider routing. */
final class MediaLink
{
    public static function normalize(string $url): ?string
    {
        $url = rtrim(trim($url), ".,!?;:)]}>\"'");
        $parts = parse_url($url);
        if (!$parts || empty($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http','https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        foreach (['ddinstagram.com' => 'instagram.com', 'kkinstagram.com' => 'instagram.com',
                     'youtube-nocookie.com' => 'youtube.com'] as $mirror => $original) {
            if ($host === $mirror || str_ends_with($host, '.'.$mirror)) {
                $host = substr($host, 0, -strlen($mirror)).$original;
                break;
            }
        }
        // Change just the authority. A shortcode or query may itself contain a mirror name.
        return strtolower($parts['scheme']).'://'.$host.substr($url, strlen($parts['scheme']) + 3 + strlen($parts['host']));
    }

    /** A single Story, never a profile or the author's entire reel. Keep the ID as a decimal string. */
    public static function instagramStoryId(string $url): ?string
    {
        $url = self::normalize($url);
        if ($url === null) { return null; }
        $host = (string)parse_url($url, PHP_URL_HOST);
        if ($host !== 'instagram.com' && !str_ends_with($host, '.instagram.com')) { return null; }
        if (!preg_match('~^/stories/[A-Za-z0-9_.]+/([0-9]{1,20})/?$~D', (string)parse_url($url, PHP_URL_PATH), $match)) {
            return null;
        }
        return ltrim($match[1], '0') ?: null;
    }

    private static function threadsPath(string $url): ?string
    {
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || !preg_match('~^https?://(?:www\.)?threads\.(?:com|net)(/[^?#]*)(?:[?#].*)?$~D', $url, $match)) {
            return null;
        }
        return $match[1];
    }

    /** Both domains identify the same post. Keep the case-sensitive shortcode intact. */
    public static function threadsPost(string $url): ?string
    {
        if (!preg_match('~^/@([A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)*)/post/([A-Za-z0-9_-]+)/?$~D', self::threadsPath($url) ?? '', $match)) {
            return null;
        }
        return 'https://www.threads.com/@'.strtolower($match[1]).'/post/'.$match[2];
    }

    /** Normalize the source claim locally. Only the selected downloader follows redirects. */
    public static function threadsShortLink(string $url): ?string
    {
        if (!preg_match('~^/((?:t|share)/[A-Za-z0-9_-]+)/?$~D', self::threadsPath($url) ?? '', $match)) {
            return null;
        }
        return 'https://www.threads.com/'.$match[1];
    }

    public static function spotify(string $url): ?string
    {
        $url = self::normalize($url);
        if ($url === null) { return null; }
        $host = parse_url($url, PHP_URL_HOST);
        $path = (string)parse_url($url, PHP_URL_PATH);
        if (in_array($host, ['open.spotify.com', 'play.spotify.com'], true)
            && preg_match('~^/(?:intl-[a-z]{2}/)?track/([A-Za-z0-9]+)/?$~i', $path, $match)) {
            return 'https://open.spotify.com/track/'.$match[1];
        }
        return self::isSpotifyShortLink($url) && trim($path, '/') !== '' ? $url : null;
    }

    public static function isSpotifyShortLink(string $url): bool
    {
        $host = (string)parse_url($url, PHP_URL_HOST);
        return $host === 'spoti.fi' || $host === 'spotify.link' || str_ends_with($host, '.spotify.link')
            || $host === 'spotify.app.link' || str_ends_with($host, '.spotify.app.link');
    }
}
