<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;
use GdImage;
use RuntimeException;

/** Four overview photos and up to six evidence-backed stories in one album. */
final class ChatWrappedCards
{
    private const FONT = __DIR__.'/../assets/Roboto-Bold.ttf';
    private const INK = 0x191632;
    private GdImage $image;
    private int $ink;
    private int $accent;
    private int $paper;
    private int $total;

    public function __construct(private LanguageCatalogue $languages, private string $locale) {}

    private function label(string $key, array $params = []): string
    {
        return trim(Localization::text('wrapped.'.$key, $params, $this->locale, $this->languages));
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
        $this->text("CHAT WRAPPED    /    $year", 68, 96, 25, 414);
        $this->text(sprintf('%02d', $index), 534, 96, 25, 70);
        for ($i = 1; $i <= $this->total; ++$i) {
            $x = 996 - ($this->total - $i) * 40;
            imagefilledellipse($this->image, $x, 84, 26, 26, $ink);
            if ($i !== $index) { imagefilledellipse($this->image, $x, 84, 18, 18, $paper); }
        }
        imagefilledrectangle($this->image, 68, 137, 1012, 139, $ink);
        $this->text($title, 64, 250, 58, 940);
    }

    private function pair(int $x, int $number, string $key, string $suffix = ''): void
    {
        $this->text(self::number($number), $x, 946, 62, 442);
        $this->text($this->label($key, ['count'=>$number]).$suffix, $x, 1010, 26, 442);
    }

    private function bars(array $counts, int $step, int $first = 0, int $last = 23): void
    {
        $max = max($counts);
        $width = intdiv(944, count($counts));
        foreach ($counts as $i => $count) {
            $x = 68 + ($i - array_key_first($counts)) * $width;
            if ($i < $first || $i > $last) {
                $this->text('–', $x, 802, 20, 58);
                continue;
            }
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
            $this->page($year, 1, 0xDBCBFF, self::INK, 0x5C24E8,
                $this->label(!empty($data['partial']) ? 'observed_messages' : 'messages'));
            $first = new DateTimeImmutable($data['first_day']);
            $last = new DateTimeImmutable($data['last_day']);
            $range = $this->label($data['span_days'] === 1 ? 'period_day' : 'period',
                ['first'=>$first->format('d.m'), 'last'=>$last->format('d.m')]);
            if (!empty($data['topics'])) {
                $this->text(self::number($data['messages']), 60, 386, 112, 950, $this->accent);
                $this->text($range, 68, 440, 24, 940);
                $this->calendar($data['topics']);
            } else {
                $this->text(self::number($data['messages']), 54, 490, 174, 950, $this->accent);
                $this->text($range, 68, 546, 24, 940);
                $this->bars($data['months'], 1, (int)$first->format('n'), (int)$last->format('n'));
            }
            $this->pair(68, $data['authors'], 'authors');
            $this->pair(558, $data['days'], 'days', ' '.$this->label('out_of', ['total'=>$data['span_days']]));
        } elseif ($page === 2 && !empty($data['lexicon'])) {
            $this->page($year, 2, self::INK, 0xF5F1FF, 0xD4FF61, $this->label('dna'));
            $step = intdiv(574, count($data['lexicon']));
            foreach ($data['lexicon'] as $i => [$term, $line]) {
                $y = 265 + $step * $i + intdiv($step, 2);
                $this->text($term, 68, $y, min(76, intdiv($step, 3)), 940, $this->accent);
                $this->text($line, 68, $y + 50, 25, 940);
            }
            imagefilledrectangle($this->image, 68, 844, 1012, 846, $this->ink);
            $this->text(sprintf('%02d:00', $data['peak_hour']), 68, 946, 62, 442);
            $this->text($this->label('hour_summary', ['zone'=>$data['timezone'], 'count'=>max($data['hours'])]),
                68, 1010, 25, 442);
            $this->pair(558, $data['night'], 'night');
        } elseif ($page === 2) {
            $this->page($year, 2, self::INK, 0xF5F1FF, 0xD4FF61, $this->label('hour'));
            $dna = $data['dna'];
            $summary = [];
            if ($dna['shared_words']) { $summary[] = $this->label('shared_words', ['count'=>$dna['shared_words']]); }
            if ($dna['profile']) { $summary[] = $this->label('profile_posts', ['count'=>$dna['profile_posts']]); }
            $this->text(sprintf('%02d:00', $data['peak_hour']), 56, $summary ? 434 : 466, 155, 660, $this->accent);
            $this->text($data['timezone'], 68, $summary ? 486 : 520, 23, 680);
            imagefilledellipse($this->image, 891, 416, 222, 222, $this->accent);
            imagefilledellipse($this->image, 942, 374, 194, 194, $this->paper);
            if ($summary) { $this->text(implode('  ·  ', $summary), 68, 537, 23, 944); }
            $this->bars($data['hours'], 3);
            $this->pair(68, max($data['hours']), 'hour_count');
            $this->pair(558, $data['night'], 'night');
        } elseif ($page === 3) {
            $gallery = $data['peak_minute_photos'] >= 10 && $data['peak_minute_photos'] * 2 > $data['peak_minute_count'];
            $this->page($year, 3, 0xFF886B, self::INK, 0xFFF7D6, $this->label($gallery ? 'photo_finish' : 'minute'));
            $points = [];
            for ($i = 0; $i < 36; ++$i) {
                $radius = $i % 2 ? 132 : 188;
                $angle = $i * M_PI / 18;
                $points[] = (int)(824 + cos($angle) * $radius);
                $points[] = (int)(476 + sin($angle) * $radius);
            }
            imagefilledpolygon($this->image, $points, $this->accent);
            $this->text((string)$data['peak_minute_authors'], 824, 484, 66, 196, center: true);
            $this->text($this->label('authors', ['count'=>$data['peak_minute_authors']]), 824, 536, 22, 185, center: true);
            $this->text(self::number($data['peak_minute_count']), 54, 540, 204, 554);
            $this->text($this->label('at', ['count'=>$data['peak_minute_count']]), 68, 636, 33, 555);
            if (isset($data['minute_names'])) {
                $this->text($data['minute_names'], 68, 688, 26, 944);
            }
            if ($data['peak_minute_photos']) {
                $this->text($this->label('photos', ['n'=>$data['peak_minute_photos']]), 624, 755, 30, 388);
            }
            $this->text($data['peak_minute'], 68, 767, 60, 530);
            imagefilledrectangle($this->image, 68, 816, 1012, 818, $this->ink);
            $day = (new DateTimeImmutable($data['peak_day']))->format('d.m');
            $this->pair(68, $data['peak_day_count'], 'day', '  /  '.$day);
            $this->pair(558, $data['streak'], 'streak');
        } else {
            $this->page($year, 4, 0xD4FF61, self::INK, 0x5C24E8, $this->label('formats'));
            $this->text(self::number($data['replies']), 60, 445, 134, 932, $this->accent);
            $this->text($this->label('replies', ['count'=>$data['replies']]), 68, 516, 33, 944);
            $counts = $data['formats'];
            arsort($counts);
            $y = 594;
            foreach ($counts as $key => $count) {
                $this->text($this->label($key), 68, $y, 28, 410);
                $this->text(self::number($count), 792, $y, 28, 220);
                if ($count > 0) {
                    $length = max(3, (int)round(240 * $count / max($counts)));
                    imagefilledrectangle($this->image, 505, $y - 28, 505 + $length, $y - 3, $this->ink);
                }
                if (isset($data['format_names'][$key])) {
                    $this->text($data['format_names'][$key], 68, $y + 40, 23, 944, $this->accent);
                }
                $y += 98;
            }
        }
    }

    private function calendar(array $topics): void
    {
        $this->text($this->label('topics_by_month'), 68, 504, 27, 940);
        $columns = count($topics) > 6 ? 2 : 1;
        $rows = (int)ceil(count($topics) / $columns);
        $step = intdiv(288, $rows);
        $i = 0;
        foreach ($topics as $month => [$term, $count]) {
            $x = 68 + intdiv($i, $rows) * 484;
            $y = 522 + ($i % $rows) * $step + intdiv($step, 2) + 10;
            $size = min(36, intdiv($step, 2));
            $this->text(ChatWrappedStories::month($this->locale, $month), $x, $y, $size, 68, $this->accent);
            $this->text($term.'  ·  '.self::number($count), $x + 80, $y, $size, $columns === 2 ? 378 : 850);
            ++$i;
        }
    }

    /** Keep a punchline together when possible. Measure the actual translated text. */
    private static function storyLines(string $text): array
    {
        $width = static function (string $line): int {
            $box = imagettfbbox(26, 0, self::FONT, $line);
            return $box[2] - $box[0];
        };
        if ($width($text) <= 850) { return [$text]; }
        $best = [$text];
        $cost = PHP_INT_MAX;
        foreach (explode(' ', $text) as $i => $word) {
            if (!$i) { $left = $word; continue; }
            $right = substr($text, strlen($left) + 1);
            $longest = max($width($left), $width($right));
            if ($longest <= 850 && preg_match('/[.!?]$/u', $left)) { return [$left, $right]; }
            if ($longest < $cost) {
                $best = [$left, $right];
                $cost = $longest;
            }
            $left .= ' '.$word;
        }
        return $best;
    }

    private function story(int $year, int $index, array $page): void
    {
        [$paper, $ink, $accent] = match ($page['section']) {
            'gif' => [0x5C24E8, 0xFFFFFF, 0xD4FF61],
            'sticker' => [0xFFC9DF, self::INK, 0xA12552],
            'meme' => [0xFFE28B, self::INK, 0x913521],
            'awards' => [self::INK, 0xFFFFFF, 0xFFBA89],
            'talk' => [0xA3EDE6, self::INK, 0x2141B4],
            'events' => [0xDBCBFF, self::INK, 0x5C24E8],
        };
        $this->page($year, $index, $paper, $ink, $accent, $page['title']);
        $step = intdiv(642, count($page['rows']));
        foreach ($page['rows'] as $i => [$value, $label]) {
            $y = 290 + $step * $i;
            $lines = self::storyLines($label);
            $baseline = $y + intdiv($step, 2) - (count($lines) === 2 ? 18 : 0);
            imagefilledellipse($this->image, 94, $baseline - 35, 40, 40, $accent);
            $this->text(is_int($value) ? self::number($value) : $value, 146, $baseline,
                min(136, intdiv($step, 3)), 854, $accent);
            foreach ($lines as $j => $line) {
                $this->text($line, 150, $baseline + 53 + $j * 40, 26, 850);
            }
            if ($i > 0) { imagefilledrectangle($this->image, 68, $y - 16, 1012, $y - 14, $ink); }
        }
        imagefilledrectangle($this->image, 68, 942, 1012, 944, $ink);
        $this->text($page['note'], 68, 1010, 24, 944);
    }

    /** Caller owns the finished files. Roll back even a partially rendered album. */
    public function render(array $data, string $directory, array $stories = []): array
    {
        $this->total = 4 + count($stories);
        if ($this->total > 10) { throw new RuntimeException('Too many album items'); }
        $paths = [];
        try {
            for ($page = 1; $page <= $this->total; ++$page) {
                if ($page <= 4) { $this->draw($page, $data); }
                else { $this->story($data['year'], $page, $stories[$page - 5]); }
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
