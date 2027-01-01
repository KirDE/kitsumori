<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

use Dom\HTMLDocument;
use RuntimeException;

/** Anonymous single-photo recovery when the video extractor cannot provide metadata. */
final class InstagramPhoto
{
    /** @return array{path:string,title:string} */
    public static function download(LibreGetJob $job, string $code, float $infoDeadline): array
    {
        $seconds = min($job->remaining(15), $infoDeadline - hrtime(true) / 1e9);
        if ($seconds <= 0 || !preg_match('/^[a-zA-Z0-9_-]+$/D', $code)) {
            throw new RuntimeException('Instagram photo lookup unavailable');
        }
        $html = self::fetch("https://www.instagram.com/p/$code/", $seconds, true);
        $photo = self::find($html, $code);
        unset($html);
        $url = self::imageUrl($photo);
        $bytes = self::fetch($url, $job->remaining(20), false);
        $path = $job->directory.'/photo.jpg';
        if (file_put_contents($path, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Could not save Instagram photo');
        }
        $caption = $photo['caption']['text'] ?? '';
        return ['path'=>$path, 'title'=>is_string($caption) ? mb_substr($caption, 0, 950) : ''];
    }

    // Relay envelopes can be nested in arrays. Never treat standalone codes,
    // recommendation nodes, link previews or Open Graph images as the post.
    private static function posts(array $node): \Generator
    {
        $post = $node['result']['data']['xig_polaris_media'] ?? null;
        if (is_array($post)) {
            yield $post;
            return;
        }
        foreach ($node as $child) {
            if (is_array($child)) { yield from self::posts($child); }
        }
    }

    private static function find(string $html, string $code): array
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        foreach ($document->getElementsByTagName('script') as $script) {
            if (strtolower(trim($script->getAttribute('type') ?? '')) !== 'application/json') { continue; }
            $json = $script->textContent;
            if (!str_contains($json, 'xig_polaris_media')) { continue; }
            $data = json_decode($json, true, 96);
            if (!is_array($data)) { continue; }
            foreach (self::posts($data) as $post) {
                if (($post['code'] ?? null) !== $code) { continue; }
                $photo = $post['if_not_gated_logged_out'] ?? null;
                if (($photo['code'] ?? null) !== $code || ($photo['media_type'] ?? null) !== 1) {
                    throw new RuntimeException('Instagram did not confirm a public single photo');
                }
                foreach ([$post, $photo] as $node) {
                    if (($node['media_type'] ?? 1) !== 1 || !empty($node['is_gated']) || !empty($node['is_private'])
                        || !empty($node['user']['is_private']) || !empty($node['owner']['is_private'])
                        || !empty($node['is_video']) || !empty($node['video_versions']) || !empty($node['video_url'])
                        || !empty($node['carousel_media']) || !empty($node['carousel_media_count'])
                        || !empty($node['edge_sidecar_to_children'])) {
                        throw new RuntimeException('Instagram did not confirm a public single photo');
                    }
                }
                return $photo;
            }
        }
        throw new RuntimeException('Instagram did not return the requested public photo');
    }

    private static function allowed(mixed $url): bool
    {
        return is_string($url) && strlen($url) <= 8192
            && preg_match('~^https://(?:[a-z0-9-]+\.)+(?:cdninstagram\.com|fbcdn\.net)/[^\x00-\x20\x7f\\\\#]+$~iD', $url) === 1;
    }

    private static function imageUrl(array $photo): string
    {
        $best = null;
        $area = -1;
        $candidates = $photo['image_versions2']['candidates'] ?? [];
        if (is_array($candidates)) {
            foreach ($candidates as $candidate) {
                if (!self::allowed($candidate['url'] ?? null)) { continue; }
                $width = $candidate['width'] ?? 0;
                $height = $candidate['height'] ?? 0;
                $pixels = is_int($width) && is_int($height) && min($width, $height) > 0 ? $width * $height : 0;
                if ($pixels > $area) {
                    $area = $pixels;
                    $best = $candidate['url'];
                }
            }
        }
        if ($best !== null) { return $best; }
        if (self::allowed($photo['display_uri'] ?? null)) { return $photo['display_uri']; }
        throw new RuntimeException('Instagram did not return a supported photo source');
    }

    private static function fetch(string $url, float $seconds, bool $page): string
    {
        $limit = $page ? 8 * 1024 * 1024 : LibreGetMedia::PHOTO_LIMIT;
        $bytes = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_USERAGENT=>'KitsuMori/1.0',
            CURLOPT_HTTPHEADER=>$page ? ['Accept: text/html', 'Accept-Language: en-GB,en;q=0.9'] : [],
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT_MS=>max(1, (int)($seconds * 1000)),
            CURLOPT_MAXFILESIZE=>$limit, CURLOPT_ENCODING=>'',
            CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$bytes, $limit): int {
                if (strlen($bytes) + strlen($chunk) > $limit) { return 0; }
                $bytes .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!curl_exec($ch) || $bytes === '' || curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200) {
            throw new RuntimeException($page ? 'Instagram photo lookup failed' : 'Instagram photo transfer failed');
        }
        return $bytes;
    }
}
