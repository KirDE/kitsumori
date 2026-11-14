<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** One private platform configuration; bot IDs are chosen by trusted entrypoints. */
final class PlatformConfig
{
    public const DEFAULT_BOT_API_HOST = 'http://127.0.0.1:8081';

    public const SHARED_CREDENTIAL_FIELDS = [
        'dbUser', 'dbPass', 'dbPort', 'chatGptApiKey', 'geminiApiKey',
        'perplexApiKey', 'qwenApiKey', 'instaDownloaderRapidApiKeys',
        'instaDownloaderRapidApiKey', 'rapidApiSpotifyKey', 'logViewerPassword',
    ];

    public static function load(string $file, string $botId): array
    {
        if (!str_starts_with($file, '/') || !is_file($file)) {
            throw new \RuntimeException('Private platform configuration unavailable');
        }
        $platform = (static function (string $path) { return require $path; })($file);
        return self::forBot($platform, $botId);
    }

    public static function forBot(mixed $platform, string $botId): array
    {
        if (!is_array($platform) || ($platform['version'] ?? null) !== 1
            || !is_array($platform['shared'] ?? null) || !is_array($platform['bots'] ?? null)
            || !preg_match('/^[a-z0-9][a-z0-9_-]*$/D', $botId)
            || !is_array($platform['bots'][$botId] ?? null)) {
            throw new \RuntimeException('Invalid platform configuration or unknown bot');
        }
        $shared = $platform['shared']; $bot = $platform['bots'][$botId];
        if (array_key_exists('botApiHost', $bot)) {
            throw new \RuntimeException('Telegram transport must be platform-owned');
        }
        foreach (self::SHARED_CREDENTIAL_FIELDS as $field) {
            if (array_key_exists($field, $bot)) {
                throw new \RuntimeException('Service credentials must be platform-owned');
            }
        }
        foreach (['botApiToken', 'webhookSecret', 'botName', 'storageBotName', 'dbPrefix', 'runtimeRoot'] as $field) {
            if (array_key_exists($field, $shared)) {
                throw new \RuntimeException('Bot identity and private state must be bot-scoped');
            }
        }
        if (empty($bot['botApiToken']) || empty($bot['botName']) || !isset($bot['dbPrefix'])) {
            throw new \RuntimeException('Incomplete bot identity');
        }
        // Shallow merge: each bot's complete operational settings are preserved.
        // Explicit empty admin lists prevent the obsolete bootstrap migration from
        // inventing administrators when the platform intentionally has none.
        return array_replace(['superAdminIds' => [], 'botApiHost' => self::DEFAULT_BOT_API_HOST], $shared, $bot);
    }
}
