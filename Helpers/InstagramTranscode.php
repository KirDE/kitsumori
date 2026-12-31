<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

use RuntimeException;

/** One budget for all incompatible video slides and quality attempts in a post. */
final class InstagramTranscode
{
    private const WINDOW = 600;
    private const PER_REQUESTER = 2;
    private const PER_CHAT = 6;
    private const MAX_SECONDS = 180;
    private const MAX_FPS = 60;
    private const MAX_FRAMES = 7200;
    private const MAX_PIXELS = 6000 * 1080 * 1920;
    private const WALL_SECONDS = 75;

    private $lock = null;
    private float $deadline = 0;
    private float $seconds = 0;
    private int $frames = 0;
    private int $pixels = 0;

    // The standalone smoke command has no Telegram identity or runtime registry.
    public function __construct(private readonly ?string $root = null,
        private readonly int|string $requester = 0, private readonly int $chat = 0) {}

    /** Leave one shared LibreGet slot available for other work. Charge even failed encodes. */
    private function admit(): void
    {
        if ($this->root === null) { return; }
        $path = $this->root.'/instagram-transcode';
        $this->lock = @fopen($path.'.lock', 'c');
        if (!$this->lock || !flock($this->lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Instagram video processing is busy. Retry later.');
        }
        $now = time();
        $user = hash('sha256', 'requester:'.($this->requester ?: $this->chat));
        $chat = hash('sha256', 'chat:'.$this->chat);
        $history = is_file($path) ? json_decode((string)file_get_contents($path), true) : [];
        if (!is_array($history)) { throw new RuntimeException('Instagram video admission unavailable'); }
        $recent = [];
        $byUser = $byChat = 0;
        foreach ($history as [$time, $sender, $destination]) {
            if ($time <= $now - self::WINDOW) { continue; }
            if ($sender === $user) { ++$byUser; }
            if ($destination === $chat) { ++$byChat; }
            $recent[] = [$time, $sender, $destination];
        }
        if ($byUser >= self::PER_REQUESTER || $byChat >= self::PER_CHAT || count($recent) >= 1024) {
            throw new RuntimeException('Instagram video processing limit reached. Retry later.');
        }
        $recent[] = [$now, $user, $chat];
        $data = json_encode($recent, JSON_THROW_ON_ERROR);
        if (file_put_contents($path.'.tmp', $data) !== strlen($data) || !rename($path.'.tmp', $path)) {
            throw new RuntimeException('Instagram video admission unavailable');
        }
    }

    public function release(): void
    {
        if (is_resource($this->lock)) { fclose($this->lock); }
    }

    /** Reject unbounded work before starting FFmpeg. Never retry a resource rejection at another quality. */
    public function reserve(array $video, array $format): int
    {
        $invalid = 'Invalid or excessive Instagram video workload';
        if (empty($video['codec_name']) || !is_int($video['width'] ?? null) || !is_int($video['height'] ?? null)
            || min($video['width'], $video['height']) < 1) {
            throw new RuntimeException($invalid);
        }
        $duration = 0.0;
        foreach ([$video['duration'] ?? null, $format['duration'] ?? null] as $value) {
            if ($value === null || $value === 'N/A') { continue; }
            if (!is_numeric($value) || (float)$value <= 0 || !is_finite((float)$value)) {
                throw new RuntimeException($invalid);
            }
            $duration = max($duration, (float)$value);
        }
        $fps = 0.0;
        foreach ([$video['avg_frame_rate'] ?? null, $video['r_frame_rate'] ?? null] as $rate) {
            if ($rate === null || $rate === '0/0') { continue; }
            if (!is_string($rate) || !preg_match('~^([1-9]\d{0,9})/([1-9]\d{0,9})$~D', $rate, $parts)) {
                throw new RuntimeException($invalid);
            }
            $fps = max($fps, $parts[1] / $parts[2]);
        }
        $reported = $video['nb_frames'] ?? null;
        if ($reported !== null && $reported !== 'N/A' && !preg_match('/^[1-9]\d{0,9}$/D', (string)$reported)) {
            throw new RuntimeException($invalid);
        }
        if ($duration <= 0 || $this->seconds + $duration > self::MAX_SECONDS || $fps <= 0 || $fps > self::MAX_FPS
            || (int)$reported > ceil($duration * self::MAX_FPS)) {
            throw new RuntimeException($invalid);
        }
        $frames = max((int)$reported, (int)ceil($duration * $fps));
        $width = max($video['width'], (int)($video['coded_width'] ?? 0));
        $height = max($video['height'], (int)($video['coded_height'] ?? 0));
        if (max($width, $height) > 4096 || $this->frames + $frames > self::MAX_FRAMES
            || $this->pixels + $width * $height * $frames > self::MAX_PIXELS) {
            throw new RuntimeException($invalid);
        }
        if (!$this->deadline) {
            $this->admit();
            $this->deadline = hrtime(true) / 1e9 + self::WALL_SECONDS;
        }
        $this->seconds += $duration;
        $this->frames += $frames;
        $this->pixels += $width * $height * $frames;
        return $frames;
    }

    public function remaining(): int
    {
        $seconds = (int)ceil($this->deadline - hrtime(true) / 1e9);
        if ($seconds < 1) { throw new RuntimeException('Instagram video time budget exhausted'); }
        return $seconds;
    }
}
