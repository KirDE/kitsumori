<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use InvalidArgumentException;

require_once __DIR__.'/ModuleRegistry.php';

final class ChatSettings
{
    public static function features(): array
    {
        return ModuleRegistry::installed()->featureDefaults();
    }

    public static function superAdmins(array $config): array
    {
        $ids = $config['superAdminIds'] ?? [];
        if (!is_array($ids)) {
            throw new InvalidArgumentException('superAdminIds must be an array');
        }
        $result = [];
        foreach ($ids as $id) {
            if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]*$/', (string)$id)
                || (int)$id <= 0 || (string)(int)$id !== (string)$id) {
                throw new InvalidArgumentException('Invalid super administrator ID');
            }
            $result[] = (int)$id;
        }
        return array_values(array_unique($result));
    }

    public static function defaults(int $chatId, array $superAdmins, array $profanityChatIds=[]): array
    {
        $flags = self::features();
        // Preserve the legacy profanity-check scope; every chat can now opt in/out.
        $flags['profanity_filter'] = in_array($chatId, $profanityChatIds, true)
            || in_array($chatId, array_map('intval', $superAdmins), true);
        return $flags;
    }

    public static function validTimezone(mixed $value): bool
    {
        static $zones;
        $zones ??= array_flip(\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC));
        return is_string($value) && ($value === 'UTC' || str_contains($value, '/')) && isset($zones[$value]);
    }

    public static function mediaFeature(string $url): ?string
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        foreach ([
            'media_spotify' => ['spotify.com', 'spotify.link', 'spotify.app.link', 'spoti.fi'],
            'media_instagram' => ['instagram.com', 'ddinstagram.com', 'kkinstagram.com'],
            'media_youtube' => ['youtube.com', 'youtu.be', 'youtube-nocookie.com'],
            'media_tiktok' => ['tiktok.com'],
            'media_facebook' => ['facebook.com', 'fb.watch', 'fb.com'],
            'media_twitter' => ['x.com', 'twitter.com', 't.co'],
            'media_threads' => ['threads.com', 'threads.net'],
            'media_pinterest' => ['pinterest.com', 'pinterest.co.uk', 'pinterest.de', 'pinterest.fr', 'pinterest.es', 'pinterest.it', 'pinterest.pt', 'pinterest.ca', 'pinterest.com.au', 'pinterest.jp', 'pinterest.co.kr', 'pinterest.com.mx', 'pinterest.com.br', 'pinterest.at', 'pinterest.ch', 'pinterest.se', 'pinterest.dk', 'pinterest.no', 'pinterest.fi', 'pinterest.nl', 'pinterest.be', 'pinterest.co.in', 'pin.it'],
        ] as $feature => $domains) {
            foreach ($domains as $domain) {
                if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                    return $feature;
                }
            }
        }
        return null;
    }
}
