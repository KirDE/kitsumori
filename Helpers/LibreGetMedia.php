<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

use kirde\KobametalBot\Instagram;
use LengthException;
use RuntimeException;

require_once dirname(__DIR__).'/Instagram.php';

/** Validate a single CLI output inside its private job, before publishing any slide. */
final class LibreGetMedia
{
    private const PHOTO_LIMIT = 10_000_000;
    // Neither playlists nor network protocols are valid inputs to local processing.
    private const INPUT = ['-protocol_whitelist', 'file', '-format_whitelist', 'mov,matroska,webm'];

    /** @param callable(array, int): string $run Bounded process runner shared by the job. */
    public static function validate(string $path, callable $run, bool $instagram = false): array
    {
        clearstatcache(true, $path);
        if (!str_starts_with($path, '/') || is_link($path) || !is_file($path)
            || stat($path)['nlink'] !== 1 || filesize($path) < 1) {
            throw new RuntimeException('LibreGet returned an empty or invalid file');
        }
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg', 'png', 'webp', 'avif' => self::photo($path),
            'mp4', 'm4v', 'mov', 'mkv', 'webm' => self::video($path, $run, $instagram ? 'instagram' : null),
            default => throw new RuntimeException('Unsupported LibreGet file type'),
        };
    }

    private static function photo(string $path): array
    {
        $info = filesize($path) <= self::PHOTO_LIMIT ? @getimagesize($path) : false;
        if (!$info || min($info[0], $info[1]) < 1
            || $info[0] + $info[1] > 10000 || max($info[0], $info[1]) > 20 * min($info[0], $info[1])
            || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_AVIF], true)) {
            throw new RuntimeException('Invalid photo or Telegram photo limit exceeded');
        }
        $bytes = file_get_contents($path);
        if (!$bytes || ($info[2] === IMAGETYPE_JPEG && !str_contains($bytes, "\xff\xd9"))
            || !($image = @imagecreatefromstring($bytes))) {
            throw new RuntimeException('Incomplete or unreadable photo');
        }
        if (in_array($info[2], [IMAGETYPE_WEBP, IMAGETYPE_AVIF], true)) {
            $path = dirname($path).'/'.bin2hex(random_bytes(12)).'.jpg';
            if (!imagejpeg($image, $path, 93) || !filesize($path) || filesize($path) > self::PHOTO_LIMIT) {
                throw new RuntimeException('Could not prepare photo for Telegram');
            }
        }
        return ['type' => 'photo', 'path' => $path, 'extension' => $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg'];
    }

    private static function streams(string $path, callable $run): array
    {
        clearstatcache(true, $path);
        if (!is_file($path) || is_link($path) || filesize($path) < 1) {
            throw new RuntimeException('Missing or empty video file');
        }
        if (filesize($path) >= Instagram::TELEGRAM_VIDEO_LIMIT_BYTES) {
            throw new LengthException('Video exceeds Telegram safety limit');
        }
        $json = $run(['ffprobe', '-v', 'error', ...self::INPUT, '-of', 'json', '-show_entries',
            'stream=codec_type,codec_name,width,height,sample_aspect_ratio,duration:stream_disposition=attached_pic'
            .':stream_tags=rotate:stream_side_data=rotation:format=duration,format_name', $path], 10);
        $probe = json_decode($json, true);
        $video = $audio = null;
        foreach ($probe['streams'] ?? [] as $stream) {
            if ($stream['codec_type'] === 'video' && empty($stream['disposition']['attached_pic'])) { $video ??= $stream; }
            if ($stream['codec_type'] === 'audio') { $audio ??= $stream; }
        }
        return [$video, $audio, $probe['format'] ?? []];
    }

    private static function probe(string $path, callable $run, ?string $inputPlatform = null): array
    {
        [$video, $audio, $format] = self::streams($path, $run);
        if ($inputPlatform === 'youtube') {
            if (!$video || min($video['width'] ?? 0, $video['height'] ?? 0) < 1
                || $video['height'] > 1080 || $video['width'] > 4096) {
                throw new RuntimeException('Invalid YouTube video');
            }
        } elseif (($video['codec_name'] ?? '') !== 'h264') {
            if ($inputPlatform !== 'instagram') { throw new LengthException('Telegram requires H.264 video'); }
            // Bound decoded frames on both axes while allowing full-height portrait reels.
            if (empty($video['codec_name']) || min($video['width'] ?? 0, $video['height'] ?? 0) < 1
                || max($video['width'], $video['height']) > 4096) {
                throw new RuntimeException('Invalid Instagram video');
            }
        }
        return [$video, $audio, $format];
    }

    public static function prepareYoutube(string $path, LibreGetJob $job, ?string $audioPath = null): array
    {
        return self::video($path, $job->run(...), 'youtube', $job->directory, $audioPath);
    }

    private static function video(string $path, callable $run, ?string $inputPlatform,
        ?string $outputDirectory = null, ?string $audioPath = null): array
    {
        [$original, $originalAudio] = self::probe($path, $run, $inputPlatform);
        $inputs = [...self::INPUT, '-i', $path];
        $audioMap = '0:a:0?';
        if ($audioPath !== null) {
            [$extraVideo, $audio] = self::streams($audioPath, $run);
            if ($originalAudio || $extraVideo || !$audio) {
                throw new RuntimeException('Expected separate YouTube video and audio tracks');
            }
            if (filesize($path) + filesize($audioPath) >= Instagram::TELEGRAM_VIDEO_LIMIT_BYTES) {
                throw new LengthException('YouTube tracks exceed Telegram safety limit');
            }
            $originalAudio = $audio;
            $inputs = [...$inputs, ...self::INPUT, '-i', $audioPath];
            $audioMap = '1:a:0';
        }
        $videoCodec = $original['codec_name'] === 'h264' ? ['copy']
            : ['libx264', '-threads', '2', '-preset', 'veryfast', '-pix_fmt', 'yuv420p'];
        $output = ($outputDirectory ?? dirname($path)).'/'.bin2hex(random_bytes(12)).'.mp4';
        $audioCodec = $originalAudio && ($originalAudio['codec_name'] ?? '') !== 'aac' ? 'aac' : 'copy';
        $run(['ffmpeg', '-nostdin', '-n', '-v', 'error', '-xerror', ...$inputs,
            '-map', '0:V:0', '-map', $audioMap, '-c:v', ...$videoCodec, '-c:a', $audioCodec,
            '-map_metadata', '-1', '-map_chapters', '-1', '-movflags', '+faststart', $output], 120);
        [$video, $audio, $format] = self::probe($output, $run);
        if (!in_array('mp4', explode(',', $format['format_name'] ?? ''), true)
            || ($audio === null) !== ($originalAudio === null) || ($audio && ($audio['codec_name'] ?? '') !== 'aac')) {
            throw new LengthException('Could not prepare MP4 with original audio in AAC');
        }

        $width = (int)($video['width'] ?? 0);
        $height = (int)($video['height'] ?? 0);
        $duration = (float)($video['duration'] ?? $format['duration'] ?? 0);
        if ($width <= 0 || $height <= 0 || $duration <= 0) {
            throw new RuntimeException('Invalid video dimensions or duration');
        }
        if (preg_match('/^([1-9]\d*):([1-9]\d*)$/D', $video['sample_aspect_ratio'] ?? '', $sar)) {
            $width = max(1, (int)round($width * $sar[1] / $sar[2]));
        }
        $rotation = $video['tags']['rotate'] ?? 0;
        foreach ($video['side_data_list'] ?? [] as $data) { $rotation = $data['rotation'] ?? $rotation; }
        if (abs((int)$rotation) % 180 === 90) { [$width, $height] = [$height, $width]; }
        return ['type' => 'video', 'path' => $output, 'extension' => 'mp4',
            'width' => $width, 'height' => $height, 'duration' => max(1, (int)round($duration))];
    }
}
