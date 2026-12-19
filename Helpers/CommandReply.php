<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Telegram addressing for initiator-only group replies and their inline panels. */
final class CommandReply
{
    /** Address only the sender, without carrying over any message or topic references. */
    public static function recipientParameters(array $command): ?array
    {
        $actor = $command['from']['id'] ?? null;
        if (!is_int($actor) || $actor <= 0 || !empty($command['from']['is_bot']) || isset($command['sender_chat'])) {
            return null;
        }
        return ['ephemeral_message_parameters' => json_encode(['receiver_user_id' => $actor], JSON_THROW_ON_ERROR)];
    }

    public static function ephemeralParameters(array $command, bool $reply = false): ?array
    {
        $type = $command['chat']['type'] ?? '';
        $untypedGroup = $type === '' && (int)($command['chat']['id'] ?? 0) < 0;
        if (!$untypedGroup && !in_array($type, ['group', 'supergroup'], true)) {
            return null;
        }
        $params = self::recipientParameters($command);
        if ($params === null) { return null; }
        // A regular reply can also carry a thread ID, even in a non-forum group.
        if (!empty($command['is_topic_message']) && ($command['message_thread_id'] ?? 0) > 0) {
            $params['message_thread_id'] = $command['message_thread_id'];
        }
        if (($command['ephemeral_message_id'] ?? 0) > 0) {
            $params['reply_parameters'] = json_encode(['ephemeral_message_id' => $command['ephemeral_message_id']], JSON_THROW_ON_ERROR);
        } elseif ($reply && ($command['message_id'] ?? 0) > 0) {
            $params['reply_parameters'] = json_encode(['message_id' => $command['message_id']], JSON_THROW_ON_ERROR);
        }
        return $params;
    }

    /** Validate the address before a button can change settings or rules. */
    public static function panelTarget(array $query): ?array
    {
        $message = $query['message'] ?? [];
        $id = $message['message_id'] ?? null;
        if (!isset($message['ephemeral_message_id']) && !isset($message['receiver_user'])) {
            return is_int($id) && $id > 0 ? ['message_id' => $id] : null;
        }

        $ephemeralId = $message['ephemeral_message_id'] ?? null;
        // Telegram may omit receiver_user. The callback sender is the button user.
        $actor = $query['from']['id'] ?? null;
        if ($id !== 0 || !is_int($ephemeralId) || $ephemeralId <= 0
            || !is_int($actor) || $actor <= 0 || !empty($query['from']['is_bot'])
            || (isset($message['receiver_user']) && ($message['receiver_user']['id'] ?? null) !== $actor)) {
            return null;
        }
        return ['receiver_user_id' => $actor, 'ephemeral_message_id' => $ephemeralId];
    }
}
