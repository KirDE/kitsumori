<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;
use GdImage;
use RuntimeException;

/** Four square photos, also readable as a two-by-two album. */
final class ChatWrappedCards
{
    private const FONT = __DIR__.'/../assets/Roboto-Bold.ttf';
    private const INK = 0x191632;
    private GdImage $image;
    private int $ink;
    private int $accent;
    private int $paper;

    public function __construct(private LanguageCatalogue $languages, private string $locale) {}

    private function label(string $key): string
    {
        return Localization::text('wrapped.'.$key, [], $this->locale, $this->languages);
    }

    private function text(string $value, int $x, int $y, int $size, int $width, ?int $color = null, bool $center = false): void
    {
        do {
            $box = imagettfbbox($size, 0, self::FONT, $value);
            if (!$box) { throw new RuntimeException('Font unavailable'); }
            if ($box[2] - $box[0] <= $width) { break; }
            $size -= 2;
        } while ($size >= 12);
        if ($center) { $x -= intdiv($box[2] + $box[0], 2); }
        if ($size < 12 || !imagettftext($this->image, $size, 0, $x, $y, $color ?? $this->ink, self::FONT, $value)) {
            throw new RuntimeException('Card text does not fit');
        }
    }

    private static function number(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }

    private function page(int $year, int $index, int $paper, int $ink, int $accent, string $title): void
    {
        $this->paper = $paper;
        $this->ink = $ink;
        $this->accent = $accent;
        $this->image = imagecreatetruecolor(1080, 1080);
        imagefill($this->image, 0, 0, $paper);
        imageantialias($this->image, true);
        $this->text("CHAT WRAPPED    /    $year", 68, 96, 25, 680);
        for ($i = 1; $i <= 4; ++$i) {
            $x = 864 + ($i - 1) * 44;
            imagefilledellipse($this->image, $x, 84, 26, 26, $ink);
            if ($i !== $index) { imagefilledellipse($this->image, $x, 84, 18, 18, $paper); }
        }
        imagefilledrectangle($this->image, 68, 137, 1012, 139, $ink);
        $this->text($this->label($title), 64, 250, 58, 940);
    }

    private function pair(int $x, string $number, string $key, string $suffix = ''): void
    {
        $this->text($number, $x, 946, 62, 442);
        $this->text($this->label($key).$suffix, $x, 1010, 26, 442);
    }

    private function bars(array $counts, int $step): void
    {
        $max = max($counts);
        $width = intdiv(944, count($counts));
        foreach ($counts as $i => $count) {
            $x = 68 + ($i - array_key_first($counts)) * $width;
            $height = max(4, (int)round(196 * $count / $max));
            imagefilledrectangle($this->image, $x, 758 - $height, $x + $width - 8, 758,
                $count === $max ? $this->accent : $this->ink);
            if ($i % $step === 0) { $this->text(sprintf('%02d', $i), $x, 802, 20, 58); }
        }
    }

    private function draw(int $page, array $data): void
    {
        $year = $data['year'];
        if ($page === 1) {
            $this->page($year, 1, 0xDBCBFF, self::INK, 0x5C24E8, 'messages');
            $this->text(self::number($data['messages']), 54, 490, 174, 950, $this->accent);
            $this->bars($data['months'], 1);
            $this->pair(68, self::number($data['authors']), 'authors');
            $this->pair(558, (string)$data['days'], 'days');
        } elseif ($page === 2) {
            $this->page($year, 2, self::INK, 0xF5F1FF, 0xD4FF61, 'hour');
            $this->text(sprintf('%02d:00', $data['peak_hour']), 56, 466, 155, 660, $this->accent);
            $this->text($data['timezone'], 68, 520, 23, 680);
            imagefilledellipse($this->image, 891, 416, 222, 222, $this->accent);
            imagefilledellipse($this->image, 942, 374, 194, 194, $this->paper);
            $this->bars($data['hours'], 3);
            $this->pair(68, self::number(max($data['hours'])), 'hour_count');
            $this->pair(558, self::number($data['night']), 'night');
        } elseif ($page === 3) {
            $this->page($year, 3, 0xFF886B, self::INK, 0xFFF7D6, 'minute');
            $points = [];
            for ($i = 0; $i < 36; ++$i) {
                $radius = $i % 2 ? 132 : 188;
                $angle = $i * M_PI / 18;
                $points[] = (int)(824 + cos($angle) * $radius);
                $points[] = (int)(476 + sin($angle) * $radius);
            }
            imagefilledpolygon($this->image, $points, $this->accent);
            $this->text((string)$data['peak_minute_authors'], 824, 484, 66, 196, center: true);
            $this->text($this->label('authors'), 824, 536, 22, 185, center: true);
            $this->text(self::number($data['peak_minute_count']), 54, 540, 204, 554);
            $this->text($this->label('at'), 68, 636, 33, 555);
            $this->text($data['peak_minute'], 68, 756, 60, 928);
            imagefilledrectangle($this->image, 68, 816, 1012, 818, $this->ink);
            $day = (new DateTimeImmutable($data['peak_day']))->format('d.m');
            $this->pair(68, self::number($data['peak_day_count']), 'day', '  /  '.$day);
            $this->pair(558, (string)$data['streak'], 'streak');
        } else {
            $this->page($year, 4, 0xD4FF61, self::INK, 0x5C24E8, 'formats');
            $this->text(self::number($data['replies']), 60, 445, 134, 932, $this->accent);
            $this->text($this->label('replies'), 68, 516, 33, 944);
            $counts = $data['formats'];
            arsort($counts);
            $y = 626;
            foreach ($counts as $key => $count) {
                $this->text($this->label($key), 68, $y, 28, 410);
                $this->text(self::number($count), 792, $y, 28, 220);
                if ($count > 0) {
                    $length = max(3, (int)round(240 * $count / max($counts)));
                    imagefilledrectangle($this->image, 505, $y - 28, 505 + $length, $y - 3, $this->ink);
                }
                $y += 94;
            }
        }
    }

    /** Caller owns the finished files. Roll back even a partially rendered album. */
    public function render(array $data, string $directory): array
    {
        $paths = [];
        try {
            for ($page = 1; $page <= 4; ++$page) {
                $this->draw($page, $data);
                $path = $directory.'/wrapped-'.bin2hex(random_bytes(12))."-$page.jpg";
                $file = fopen($path, 'xb');
                if (!$file) { throw new RuntimeException('Cannot create card'); }
                $paths[] = $path;
                try {
                    if (!chmod($path, 0600) || !imagejpeg($this->image, $file, 92) || !fflush($file) || !ftell($file)) {
                        throw new RuntimeException('Cannot encode card');
                    }
                } finally {
                    fclose($file);
                    unset($this->image);
                }
            }
            return $paths;
        } catch (\Throwable $error) {
            foreach ($paths as $path) { unlink($path); }
            throw $error;
        }
    }
}
