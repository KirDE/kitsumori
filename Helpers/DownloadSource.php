<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** The sender of this message, not the origin of a human's manual forward. */
final class DownloadSource
{
    public static function isChannel(array $message): bool
    {
        return ($message['sender_chat']['type'] ?? '') === 'channel'
            || ($message['chat']['type'] ?? '') === 'channel'
            || !empty($message['is_automatic_forward']);
    }

    public static function allowed(array $config, array $message, int $chatId): bool
    {
        $config = RuntimePolicy::forChat($config, $chatId);
        if ($config['runtimeSettings']['downloads_from_channels'] ?? true) { return true; }
        // Old queued jobs without provenance must not bypass the restriction.
        return $message !== [] && !self::isChannel($message);
    }
}
