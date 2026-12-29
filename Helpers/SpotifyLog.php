<?php
declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Safe track fields shared by the writer and the viewer of older provider dumps. */
final class SpotifyLog
{
    public static function track(array $data, string $key = ''): array
    {
        $artists = $data['artists'] ?? $data['artist'] ?? '';
        if (!is_array($artists) || isset($artists['name'])) {
            $artists = [$artists];
        }
        $names = [];
        foreach (array_slice($artists, 0, 20) as $artist) {
            $name = self::name($artist, $key);
            if ($name !== '') { $names[] = $name; }
        }
        return array_filter([
            'title' => self::name($data['title'] ?? $data['name'] ?? '', $key),
            'artists' => mb_substr(implode(', ', $names), 0, 500),
            'album' => self::name($data['album'] ?? '', $key),
        ], static fn(string $text) => $text !== '');
    }

    private static function name(mixed $value, string $key): string
    {
        if (is_array($value)) { $value = $value['name'] ?? $value['title'] ?? ''; }
        if (!is_string($value)) { return ''; }
        if ($key !== '') { $value = str_replace($key, '[redacted]', $value); }
        $value = preg_replace('~https?://\S+~i', '[URL]', $value);
        return mb_substr(trim($value), 0, 500);
    }
}
