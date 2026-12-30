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

    /** @param callable(array, int, bool=): string $run Bounded process runner shared by the job. */
    public static function validate(string $path, callable $run, ?InstagramTranscode $instagram = null): array
    {
        clearstatcache(true, $path);
        if (!str_starts_with($path, '/') || is_link($path) || !is_file($path)
            || stat($path)['nlink'] !== 1 || filesize($path) < 1) {
            throw new RuntimeException('LibreGet returned an empty or invalid file');
        }
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg', 'png', 'webp', 'avif' => self::photo($path),
            'mp4', 'm4v', 'mov', 'mkv', 'webm' => self::video($path, $run, $instagram),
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

    private static function streams(string $path, callable $run, bool $measure = false): array
    {
        clearstatcache(true, $path);
        if (!is_file($path) || is_link($path) || filesize($path) < 1) {
            throw new RuntimeException('Missing or empty video file');
        }
        if (filesize($path) >= Instagram::TELEGRAM_VIDEO_LIMIT_BYTES) {
            throw new LengthException('Video exceeds Telegram safety limit');
        }
        $extra = $measure ? ',coded_width,coded_height,avg_frame_rate,r_frame_rate,nb_frames' : '';
        $json = $run(['ffprobe', '-v', 'error', ...self::INPUT, '-of', 'json', '-show_entries',
            'stream=codec_type,codec_name,width,height,sample_aspect_ratio,duration'.$extra.':stream_disposition=attached_pic'
            .':stream_tags=rotate:stream_side_data=rotation:format=duration,format_name', $path], 10);
        $probe = json_decode($json, true);
        $video = $audio = null;
        foreach ($probe['streams'] ?? [] as $stream) {
            if ($stream['codec_type'] === 'video' && empty($stream['disposition']['attached_pic'])) { $video ??= $stream; }
            if ($stream['codec_type'] === 'audio') { $audio ??= $stream; }
        }
        return [$video, $audio, $probe['format'] ?? []];
    }

    public static function prepareYoutube(string $path, LibreGetJob $job, ?string $audioPath = null): array
    {
        return self::video($path, $job->run(...), null, $job->directory, $audioPath);
    }

    private static function video(string $path, callable $run, ?InstagramTranscode $instagram,
        ?string $youtubeOutput = null, ?string $audioPath = null): array
    {
        [$original, $originalAudio, $sourceFormat] = self::streams($path, $run, $instagram !== null);
        $inputs = [...self::INPUT, '-i', $path];
        $frames = null;
        if ($youtubeOutput !== null) {
            if (!$original || min($original['width'] ?? 0, $original['height'] ?? 0) < 1
                || $original['height'] > 1080 || $original['width'] > 4096) {
                throw new RuntimeException('Invalid YouTube video');
            }
        } elseif (($original['codec_name'] ?? '') !== 'h264') {
            if (!$instagram) { throw new LengthException('Telegram requires H.264 video'); }
            $frames = $instagram->reserve($original ?? [], $sourceFormat);
            $inputs = ['-filter_threads', '1', '-threads:v', '2', '-max_pixels', '16777216', ...$inputs];
        }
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
        // Instagram's CPU limit counts time across decoder and encoder threads.
        $preset = $instagram !== null ? 'ultrafast' : 'veryfast';
        $videoCodec = $original['codec_name'] === 'h264' ? ['copy']
            : ['libx264', '-threads', '2', '-preset', $preset, '-pix_fmt', 'yuv420p'];
        $output = ($youtubeOutput ?? dirname($path)).'/'.bin2hex(random_bytes(12)).'.mp4';
        $audioCodec = $originalAudio && ($originalAudio['codec_name'] ?? '') !== 'aac' ? 'aac' : 'copy';
        // One sentinel frame detects understated metadata without delivering a truncated clip.
        $run(['ffmpeg', '-nostdin', '-n', '-v', 'error', '-xerror', ...$inputs,
            '-map', '0:V:0', '-map', $audioMap, '-c:v', ...$videoCodec, '-c:a', $audioCodec,
            ...($frames !== null ? ['-frames:v', (string)($frames + 1)] : []),
            '-map_metadata', '-1', '-map_chapters', '-1', '-movflags', '+faststart', $output],
            $frames !== null ? $instagram->remaining() : 120, $frames !== null);
        [$video, $audio, $format] = self::streams($output, $run, $frames !== null);
        if (($video['codec_name'] ?? '') !== 'h264') {
            throw new LengthException('Telegram requires H.264 video');
        }
        if ($frames !== null && (!ctype_digit((string)($video['nb_frames'] ?? ''))
            || (int)$video['nb_frames'] < 1 || (int)$video['nb_frames'] > $frames)) {
            throw new RuntimeException('Unexpected Instagram video frame count');
        }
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
