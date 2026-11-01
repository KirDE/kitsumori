<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use InvalidArgumentException;

final class ChatSettings
{
    public const FEATURES = [
        'ai_chat' => '🤖 ИИ-чат (/q, /c, Коба)',
        'profanity_filter' => '🤬 Фильтр мата',
        'welcome_enabled' => '👋 Приветствие новых участников',
        'delete_join_messages' => '🧹 Удалять сообщения о вступлении',
        'bot_guard' => '🛡 Блокировка ботов от неадминов',
        'antispam' => '🚫 Антиспам по правилам',
        'spam_fuzzy' => '🔎 Похожие спам-сообщения',
        'media_spotify' => '🎵 Spotify',
        'media_instagram' => '📷 Instagram',
        'media_youtube' => '📺 YouTube',
        'media_tiktok' => '🎬 TikTok',
        'media_facebook' => '📘 Facebook',
    ];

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

    public static function defaults(int $chatId, array $superAdmins): array
    {
        $flags = array_fill_keys(array_keys(self::FEATURES), true);
        $flags['delete_join_messages'] = false;
        // Preserve the legacy profanity-check scope; every chat can now opt in/out.
        $flags['profanity_filter'] = in_array($chatId, [-1009000000004, -1009000000003], true)
            || in_array($chatId, array_map('intval', $superAdmins), true);
        // Preserve the existing Spotify restriction until the chat explicitly changes it.
        $flags['media_spotify'] = in_array($chatId, [-1009000000004, -1009000000003], true)
            || in_array($chatId, array_map('intval', $superAdmins), true);
        return $flags;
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
