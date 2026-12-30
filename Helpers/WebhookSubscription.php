<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Shared contract for registration, post-registration verification and CI health. */
final class WebhookSubscription
{
    public const ENGINE_UPDATES = [
        'message', 'edited_message', 'channel_post', 'edited_channel_post', 'inline_query',
        'chosen_inline_result', 'callback_query', 'my_chat_member', 'chat_member',
        'chat_join_request', 'message_reaction',
    ];

    // https://core.telegram.org/bots/api#webhookinfo
    // An omitted WebhookInfo list and an explicit [] both represent the Telegram
    // default. Only chat_member, message_reaction and message_reaction_count opt in.
    private const TELEGRAM_DEFAULT = [
        'message', 'edited_message', 'channel_post', 'edited_channel_post',
        'business_connection', 'business_message', 'edited_business_message',
        'deleted_business_messages', 'guest_message', 'inline_query', 'chosen_inline_result',
        'callback_query', 'widget_query', 'shared_widget_query', 'shipping_query',
        'pre_checkout_query', 'purchased_paid_media', 'poll', 'poll_answer', 'my_chat_member',
        'chat_join_request', 'chat_boost', 'removed_chat_boost', 'managed_bot', 'subscription',
        'stopped_message_generation',
    ];

    private static function normalized(mixed $types): array
    {
        if (!is_array($types) || !array_is_list($types)) {
            throw new \UnexpectedValueException('Invalid Telegram update list');
        }
        foreach ($types as $type) {
            if (!is_string($type) || !preg_match('/^[a-z][a-z0-9_]*$/D', $type)) {
                throw new \UnexpectedValueException('Invalid Telegram update type');
            }
        }
        $types = array_unique($types);
        sort($types, SORT_STRING);
        return $types;
    }

    public static function desired(array $config): array
    {
        // Keep [] on the wire. Omitting setWebhook.allowed_updates reuses the previous list.
        return self::normalized($config['allowedUpdates'] ?? self::ENGINE_UPDATES);
    }

    public static function mismatch(array $reply, string $url, array $desired): ?string
    {
        $info = $reply['result'] ?? null;
        if (($reply['ok'] ?? false) !== true || !is_array($info) || !is_string($info['url'] ?? null)) {
            throw new \UnexpectedValueException('Webhook inspection unavailable');
        }
        if ($info['url'] !== $url) return 'url';
        $reported = array_key_exists('allowed_updates', $info) ? self::normalized($info['allowed_updates']) : [];
        $default = self::normalized(self::TELEGRAM_DEFAULT);
        return ($reported ?: $default) === ($desired ?: $default) ? null : 'allowed_updates';
    }

    /** Return safe failure categories only. Inspect the remaining bots even after a failure. */
    public static function health(array $platform, callable $inspect, callable $probe): array
    {
        $failures = [];
        foreach (array_keys($platform['bots']) as $id) {
            $stage = 'inspection';
            try {
                $config = PlatformConfig::forBot($platform, (string)$id);
                $error = self::mismatch($inspect($config), $config['botHost'], self::desired($config));
                if ($error !== null) {
                    $failures[$id] = $error;
                    continue;
                }
                $stage = 'authentication';
                if (!$probe($config)) $failures[$id] = $stage;
            } catch (\Throwable) {
                $failures[$id] = $stage;
            }
        }
        return $failures;
    }
}
