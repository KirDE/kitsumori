<?php

declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

use kirde\KobametalBot\Bot;
use Medoo\Medoo;
use PDO;

/** Reconcile individual reaction updates. Aggregate counts have no actor identity. */
final readonly class ReactionHandler
{
    public function __construct(private Bot $bot) {}

    /**
     * The optional consumer participates in the same transaction. It returns
     * the signed amount for this event, including zero for an unpaid reaction.
     * @param null|callable(array,int,int):int $consume
     */
    public function handle(array $update, ?callable $consume = null): void
    {
        $reaction = $update['message_reaction'] ?? null;
        $chat = $reaction['chat']['id'] ?? null;
        $message = $reaction['message_id'] ?? null;
        $updateId = $update['update_id'] ?? null;
        if (!is_int($chat) || !$chat || !is_int($message) || $message <= 0 || !is_int($updateId)
            || isset($reaction['user']) === isset($reaction['actor_chat'])) return;

        $actorType = isset($reaction['user']) ? 'user' : 'actor_chat';
        $actor = $reaction[$actorType]['id'] ?? null;
        if (!is_int($actor) || !$actor) return;
        $old = self::normalize($reaction['old_reaction'] ?? []);
        $new = self::normalize($reaction['new_reaction'] ?? []);
        if ($old === null || $new === null) return;
        $changes = ['remove'=>array_diff_key($old,$new), 'add'=>array_diff_key($new,$old)];
        if (!$changes['remove'] && !$changes['add']) return;

        $scope = ['bot_name'=>$this->bot->botName, 'chat_id'=>$chat, 'message_id'=>$message,
            'actor_type'=>$actorType, 'actor_id'=>$actor];
        $this->bot->db->action(function (Medoo $db) use ($scope,$changes,$updateId,$consume): void {
            // Serialize replacements and duplicate deliveries on the archived
            // message, including the first addition when no reaction row exists.
            $lock = $db->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $source = $db->query('SELECT id,user_id FROM <bot_messages>
                WHERE bot_name=:bot AND chat_id=:chat AND message_id=:message'.$lock, [
                    ':bot'=>$scope['bot_name'], ':chat'=>$scope['chat_id'], ':message'=>$scope['message_id'],
                ])->fetch(PDO::FETCH_ASSOC);
            if (!$source) return;
            foreach ($changes as $action => $items) {
                foreach ($items as $key => $item) {
                    $this->transition($db, $scope + ['reaction_key'=>$key], $source, $updateId,
                        $action, $item, $consume);
                }
            }
        });
    }

    private static function normalize(mixed $items): ?array
    {
        if (!is_array($items) || !array_is_list($items)) return null;
        $set = [];
        foreach ($items as $item) {
            $type = $item['type'] ?? null;
            $value = match ($type) {
                'emoji' => $item['emoji'] ?? null,
                'custom_emoji' => $item['custom_emoji_id'] ?? null,
                'paid' => 'paid',
                default => null,
            };
            if (!is_string($value) || $value === '' || mb_strlen($type.':'.$value) > 255) return null;
            $set[$type.':'.$value] = $item;
        }
        return $set;
    }

    private function transition(Medoo $db, array $key, array $source, int $updateId,
        string $action, array $item, ?callable $consume): void
    {
        // Keep the historical event and ledger idempotency keys byte-for-byte.
        $eventKey = hash('sha256', $key['bot_name'].":reaction:$action:$updateId:"
            .$key['chat_id'].':'.$key['message_id'].':'.$key['actor_type'].':'.$key['actor_id'].':'.$key['reaction_key']);
        if ($db->has('bot_reaction_events', ['event_key'=>$eventKey])) return;
        $active = $db->get('bot_message_reactions', ['message_user_id','awarded_milli'], $key);
        if (($action === 'add' && $active) || ($action === 'remove' && !$active)) return;
        $recipient = (int)($active['message_user_id'] ?? $source['user_id']);
        $event = $key + ['event_key'=>$eventKey, 'update_id'=>$updateId,
            'recipient_user_id'=>$recipient, 'action'=>$action];
        $amount = $consume === null ? 0 : $consume($event, (int)$source['id'], (int)($active['awarded_milli'] ?? 0));
        if ($action === 'add') {
            $db->insert('bot_message_reactions', $key + [
                'message_user_id'=>$recipient, 'awarded_milli'=>$amount,
                'reaction_json'=>json_encode($item, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
        } elseif ($db->delete('bot_message_reactions', $key)->rowCount() !== 1) {
            throw new \RuntimeException('Reaction disappeared during removal');
        }
        $db->insert('bot_reaction_events', $event + ['amount_milli'=>$amount]);
    }
}
