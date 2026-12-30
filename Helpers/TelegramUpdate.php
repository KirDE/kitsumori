<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Parsed before the compatibility message view is populated for edits. */
final readonly class TelegramUpdate
{
    /** Every profile uses these paths, including callbacks for prior moderation actions. */
    public const CORE = ['message', 'edited_message', 'my_chat_member', 'chat_member', 'callback_query', 'message_reaction'];

    private function __construct(
        public ?string $type,
        public ?int $chatId,
        public ?int $senderId,
        public array $payload,
        public ?int $updateId,
    ) {}

    public static function parse(array $update): self
    {
        $id = is_int($update['update_id'] ?? null) ? $update['update_id'] : null;
        unset($update['update_id']);
        $field = array_key_first($update);
        if (count($update) !== 1 || !is_string($field) || !is_array($update[$field])
            || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $field)) {
            return new self(null, null, null, [], $id);
        }
        $event = $update[$field];
        $chat = $field === 'callback_query' ? $event['message']['chat']['id'] ?? null : $event['chat']['id'] ?? null;
        $sender = match ($field) {
            'message_reaction' => $event['user']['id'] ?? null,
            'message', 'edited_message', 'callback_query', 'chat_member', 'my_chat_member', 'chat_join_request' => $event['from']['id'] ?? null,
            default => null,
        };
        return new self($field, is_int($chat) ? $chat : null, is_int($sender) ? $sender : null, $event, $id);
    }

    public function supported(): bool
    {
        return in_array($this->type, self::CORE, true) || $this->type === 'chat_join_request';
    }
}
