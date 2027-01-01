<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

use kirde\KobametalBot\Instagram;
use LengthException;
use RuntimeException;

require_once __DIR__.'/LibreGetSource.php';
require_once __DIR__.'/InstagramPhoto.php';
require_once __DIR__.'/InstagramTranscode.php';
require_once __DIR__.'/LibreGetJob.php';
require_once __DIR__.'/LibreGetMedia.php';
require_once __DIR__.'/MediaStorage.php';

/** Adapter for the standalone Linux CLI in LibreGet release v1.0.1. */
final class LibreGet
{
    /** @return array{title: string, media: list<array>} */
    public static function download(string $url, int $requesterId = 0, int $chatId = 0): array
    {
        $event = ['event'=>'libreget_download', 'service'=>ChatSettings::mediaFeature($url)];
        $start = hrtime(true);
        $instagram = null;
        try {
            $root = RuntimeConfig::path('temp', sys_get_temp_dir());
            if ($event['service'] === 'media_instagram') {
                $instagram = new InstagramTranscode($root, $requesterId, $chatId);
            }
            $result = self::prepare($url, $root, self::store(...), $instagram);
            $event['items'] = count($result['media']);
            return $result;
        } catch (RuntimeException|LengthException $error) {
            $event['error'] = $error->getMessage();
            throw $error;
        } finally {
            $instagram?->release();
            $event['elapsed_ms'] = (int)((hrtime(true) - $start) / 1e6);
            try {
                $log = RuntimeConfig::path('logs', dirname(__DIR__).'/logs').'/instaLog_'.date('Y-m').'.txt';
                file_put_contents($log, RuntimeConfig::logRecord(json_encode($event)), FILE_APPEND | LOCK_EX);
            } catch (\Throwable) {
                // A failed log write must never invalidate a successful download.
            }
        }
    }

    /** The smoke command uses the same acquisition and validation without retaining files. */
    public static function verify(string $url): array
    {
        return self::prepare($url, sys_get_temp_dir(), static function (array $info, array $items): array {
            return ['platform'=>$info['platform'], 'type'=>$info['media_type'],
                'items'=>array_column($items, 'type'), 'bytes'=>array_sum(array_map('filesize', array_column($items, 'path')))];
        }, new InstagramTranscode());
    }

    private static function prepare(string $url, string $root, callable $consume, ?InstagramTranscode $instagram): array
    {
        return LibreGetJob::withSlot($root, static function (LibreGetJob $job) use ($url, $consume, $instagram): array {
            $url = LibreGetSource::resolve($url);
            $platform = substr(ChatSettings::mediaFeature($url), strlen('media_'));
            $infoDeadline = hrtime(true) / 1e9 + LibreGetJob::INFO_SECONDS;
            try {
                $info = json_decode($job->info($url, $platform), true);
            } catch (RuntimeException $error) {
                if ($error->getCode() !== LibreGetJob::NO_VIDEO || $platform !== 'instagram'
                    || !preg_match('~^/p/([a-zA-Z0-9_-]+)/?$~D', parse_url($url, PHP_URL_PATH), $match)) {
                    throw $error;
                }
                $photo = InstagramPhoto::download($job, $match[1], $infoDeadline);
                $item = LibreGetMedia::validate($photo['path'], $job->run(...));
                return $consume(['url'=>$url, 'platform'=>$platform, 'media_type'=>'Photo', 'title'=>$photo['title']], [$item]);
            }
            $type = $info['media_type'] ?? '';
            if (($info['url'] ?? null) !== $url || !in_array($info['platform'] ?? '', [$platform,'generic'], true)
                || !in_array($type, ['Photo','Carousel','Video','Gif'], true)) {
                throw new RuntimeException('LibreGet info did not identify a supported post');
            }
            $photoPost = $platform === 'tiktok' && str_contains($url, '/photo/');
            if ($photoPost && !in_array($type, ['Photo','Carousel'], true)) {
                throw new RuntimeException('LibreGet did not find the TikTok photos');
            }
            if ($platform === 'instagram' && preg_match('~/reels?/~', $url) && $type !== 'Video') {
                throw new RuntimeException('LibreGet did not find the reel video');
            }
            $expected = $type === 'Carousel' ? ($info['format_count'] ?? null) : 1;
            if (!is_int($expected) || $expected < 1 || $expected > 40) {
                throw new RuntimeException('LibreGet returned an invalid album size');
            }

            // Retry only size/codec failures. Never combine slides from different attempts.
            foreach ([null, 720, 480] as $height) {
                $dir = $job->directory.'/output';
                if (!mkdir($dir, 0700)) { throw new RuntimeException('Cannot create LibreGet output directory'); }
                $args = ['libreget-cli','--json','download',$url,'-o',$dir];
                if ($height !== null) { array_push($args, '-q', (string)$height); }
                $limit = $height ? '[height<='.$height.']' : '';
                // LibreGet adds audio to a raw video selector. TikTok can offer
                // a larger HEVC MP4 alongside a compatible muxed AVC variant.
                $format = match (true) {
                    $platform === 'youtube' => 'bv*[vcodec^=avc1][ext=mp4]'.$limit,
                    $platform === 'tiktok' && $type === 'Video' =>
                        "b[ext=mp4][vcodec^=h264]$limit/b[ext=mp4][vcodec^=avc1]$limit/bv*[ext=mp4]$limit",
                    default => 'mp4',
                };
                array_push($args, '--format', $format);
                try {
                    // v1.0.1 uses the TikTok caption for the filename, then appends
                    // "_photo_N.jpg" AFTER truncating to the Linux 255-byte limit.
                    $suffix = ($expected > 1 ? '_photo_'.$expected : '').'.jpg.part';
                    if ($photoPost && $info['platform'] === 'tiktok' && $expected <= 15
                        && strlen($info['title'] ?? '') + strlen($suffix) > 255) {
                        $paths = self::longCaptionPhotos($job, $url, $dir, $info);
                    } else {
                        $output = $job->run($args, 140);
                        $paths = self::outputs($dir, $output, $info['platform'], $expected);
                    }
                    $media = [];
                    foreach ($paths as $path) {
                        $item = LibreGetMedia::validate($path, $job->run(...), $platform === 'instagram' ? $instagram : null);
                        if (($type === 'Photo' || $photoPost) && $item['type'] !== 'photo'
                            || in_array($type, ['Video','Gif'], true) && $item['type'] !== 'video') {
                            throw new RuntimeException('LibreGet output did not match the requested media type');
                        }
                        $media[] = $item;
                    }
                    break;
                } catch (LengthException $error) {
                    if ($height === 480 || $photoPost || $type === 'Photo') { throw $error; }
                    LibreGetJob::remove($dir);
                }
            }
            return $consume($info, $media);
        });
    }

    /** Only the CLI's native photo list. Signed links stay in memory and redirects are forbidden. */
    private static function longCaptionPhotos(LibreGetJob $job, string $url, string $dir, array $info): array
    {
        $count = $info['format_count'];
        $text = $job->run(['libreget-cli', 'info', $url], 35);
        $lines = explode("\n", rtrim($text));
        $formats = array_slice($lines, -$count);
        if (!str_starts_with($text, "Platform: tiktok\n")
            || array_slice($lines, -$count - 2, 2) !== ['Type: '.$info['media_type'], 'Formats: '.$count]) {
            throw new RuntimeException('LibreGet could not confirm the TikTok photo list');
        }
        $paths = [];
        foreach ($formats as $index => $line) {
            $number = $index + 1;
            if (!preg_match('~^  photo_'.$number.'\s+jpg\s+\?\s+(https://[a-z0-9-]+\.tiktokcdn(?:-eu|-us)?\.com/[^\s\\\\]+)$~D', $line, $match)) {
                throw new RuntimeException('Unrecognized LibreGet photo source');
            }
            $ch = curl_init($match[1]);
            $bytes = '';
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT_MS=>max(1, (int)($job->remaining(20) * 1000)),
                CURLOPT_MAXFILESIZE=>10_000_000,
                CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$bytes): int {
                    if (strlen($bytes) + strlen($chunk) > 10_000_000) { return 0; }
                    $bytes .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $path = $dir.'/'.$number.'.jpg';
            if (!curl_exec($ch) || !$bytes || curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200
                || file_put_contents($path, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('LibreGet TikTok photo transfer failed');
            }
            $paths[] = $path;
        }
        return $paths;
    }

    /** v1.0.1 reports only the last slide in its terminal NDJSON event. */
    private static function outputs(string $dir, string $output, string $platform, int $expected): array
    {
        $lines = explode("\n", trim($output));
        $done = json_decode(end($lines), true);
        if (($done['type'] ?? '') !== 'complete' || ($done['success'] ?? false) !== true
            || ($done['platform'] ?? null) !== $platform || !is_string($done['file_path'] ?? null)
            || !is_dir($dir) || is_link($dir)) {
            throw new RuntimeException('LibreGet did not confirm the download');
        }
        $paths = [];
        foreach (new \FilesystemIterator($dir) as $entry) {
            if ($entry->isLink() || !$entry->isFile() || $entry->getRealPath() !== $entry->getPathname()) {
                throw new RuntimeException('Unsafe LibreGet output');
            }
            $index = 1;
            if ($expected > 1) {
                if (!preg_match('/_([1-9]\d*)\.[a-z0-9]+$/iD', $entry->getFilename(), $match)) {
                    throw new RuntimeException('LibreGet did not identify album order');
                }
                $index = (int)$match[1];
            }
            if ($index > $expected || isset($paths[$index])) {
                throw new RuntimeException('Unexpected LibreGet album item');
            }
            $paths[$index] = $entry->getPathname();
        }
        if (count($paths) !== $expected || $done['file_path'] !== $paths[$expected]) {
            throw new RuntimeException('LibreGet returned an incomplete or mismatched download');
        }
        ksort($paths, SORT_NUMERIC);
        return $paths;
    }

    /** Validate every NAS slide before publishing any of them. Leave .ready intact for crash recovery. */
    public static function prepareThreadsAlbum(string $ready, array $job): array
    {
        $album = json_decode(file_get_contents("$ready/album.json"), true, 8, JSON_THROW_ON_ERROR);
        $url = 'https://www.threads.com'.($album['post'] ?? '');
        $items = $album['items'] ?? null;
        if (MediaLink::threadsPost($url) !== $url
            || (MediaLink::threadsPost($job['canonical']) !== null && $job['canonical'] !== $url)
            || !is_array($items) || !array_is_list($items) || !$items || count($items) > 40
            || !is_string($album['title'] ?? null) || strlen($album['title']) > 4096) {
            throw new RuntimeException('Invalid Threads album');
        }
        $paths = [];
        $bytes = 0;
        foreach ($items as $index=>$item) {
            $ext = match ($item['type'] ?? null) {
                'video'=>'mp4', 'photo'=>'jpg', default=>throw new RuntimeException('Invalid Threads slide'),
            };
            $path = "$ready/item-$index.$ext";
            if (!is_file($path) || is_link($path) || stat($path)['nlink'] !== 1
                || !is_int($item['size'] ?? null) || $item['size'] < 1 || filesize($path) !== $item['size']
                || ($bytes += $item['size']) >= Instagram::TELEGRAM_VIDEO_LIMIT_BYTES) {
                throw new RuntimeException('Incomplete or oversized Threads album');
            }
            $paths[] = $path;
        }
        $root = RuntimeConfig::sharedPath('temp', RuntimeConfig::load());
        $budget = new InstagramTranscode($root, $job['requester'], $job['chat_id']);
        try {
            return LibreGetJob::withSlot($root, static function (LibreGetJob $slot) use ($album, $paths, $url, $budget): array {
                $bytes = 0;
                $media = [];
                foreach ($paths as $path) {
                    $local = $slot->directory.'/'.basename($path);
                    if (!copy($path, $local)) { throw new RuntimeException('Cannot stage Threads media'); }
                    $slide = LibreGetMedia::validate($local, $slot->run(...), $budget);
                    if (($bytes += filesize($slide['path'])) >= Instagram::TELEGRAM_VIDEO_LIMIT_BYTES) {
                        throw new LengthException('Prepared Threads album too large');
                    }
                    $media[] = $slide;
                    $slot->remaining(180);
                }
                return self::store(['url'=>$url, 'title'=>$album['title']], $media);
            });
        } finally {
            $budget->release();
        }
    }

    private static function store(array $info, array $items): array
    {
        $stored = [];
        try {
            foreach ($items as $item) {
                $name = bin2hex(random_bytes(16)).'.'.$item['extension'];
                if ($item['type'] === 'photo') {
                    $item['path'] = MediaStorage::storeDownloadedImage($name, file_get_contents($item['path']));
                    $item['source_kind'] = 'instagram';
                } else {
                    $item['path'] = MediaStorage::storeDownloadedVideoFile($name, $item['path']);
                }
                unset($item['extension']);
                $stored[] = $item;
            }
        } catch (\Throwable) {
            foreach ($stored as $item) { @unlink($item['path']); }
            throw new RuntimeException('Could not save LibreGet media. Check runtime storage.');
        }
        return ['title'=>is_string($info['title'] ?? null) ? $info['title'] : '',
            'resolved_url'=>$info['url'], 'media'=>$stored];
    }
}
