<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Reactive admission/guest-invocation policy; no historical bot scan. */
require_once __DIR__ . '/Localization.php';

final class BotGuard
{
    private \Closure $api;
    private ?\Closure $cleanup;

    public function __construct(private BotGuardRepository $repo, callable $api, private int $selfId,
        private ?ChatSettingsRepository $settings = null, ?callable $cleanup = null)
    {
        $this->api = \Closure::fromCallable($api);
        $this->cleanup = $cleanup===null ? null : \Closure::fromCallable($cleanup);
    }

    public static function supports(array $update): bool
    {
        return isset($update['my_chat_member']) || isset($update['chat_member'])
            || isset($update['message']['new_chat_members']) || self::guest($update['message'] ?? []);
    }

    private static function guest(array $message): bool
    {
        return !empty($message['from']['is_bot']) && (int)($message['message_id'] ?? 0)>0
            && (isset($message['guest_bot_caller_user']) || isset($message['guest_bot_caller_chat']));
    }

    private static function active(array $member): bool
    {
        return in_array($member['status'] ?? '', ['creator', 'administrator', 'member'], true)
            || (($member['status'] ?? '') === 'restricted' && !empty($member['is_member']));
    }

    private static function admin(?array $member): bool
    {
        return in_array($member['status'] ?? '', ['creator', 'administrator'], true);
    }

    private function call(string $method, array $params): array
    {
        try {
            $result = ($this->api)($method, $params);
            return is_array($result) ? $result : ['ok' => false, 'error_code' => 0];
        } catch (\Throwable) {
            // Never log transport exceptions: their URLs can contain the API token.
            return ['ok' => false, 'error_code' => 0];
        }
    }

    private function member(int $chatId, int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        $result = $this->call('getChatMember', ['chat_id' => $chatId, 'user_id' => $userId]);
        $member = $result['result'] ?? null;
        return !empty($result['ok']) && is_array($member)
            && in_array($member['status'] ?? '', ['creator', 'administrator', 'member', 'restricted', 'left', 'kicked'], true)
            ? $member : null;
    }

    /** Returns true for membership-only updates, false for service messages (human greeting continues). */
    public function handle(array $update, ?int $now = null): bool
    {
        $now ??= time();
        $event = $update['my_chat_member'] ?? $update['chat_member'] ?? $update['message'] ?? [];
        $chatId = (int)($event['chat']['id'] ?? 0);
        $terminal = !isset($update['message']);
        if ($chatId >= 0 || !in_array($event['chat']['type'] ?? '', ['group', 'supergroup'], true)) {
            return $terminal;
        }
        $guest = self::guest($event) && (int)($event['from']['id'] ?? 0)!==$this->selfId;
        $joins = [];
        if (isset($event['new_chat_members'])) {
            $joins = $event['new_chat_members'];
        } elseif (isset($update['chat_member']) && !self::active($event['old_chat_member'] ?? [])
            && self::active($event['new_chat_member'] ?? [])) {
            $joins = [$event['new_chat_member']['user'] ?? []];
        }
        if ($guest) { $joins=[$event['from']]; }
        // Telegram identifies an anonymous administrator by the group itself.
        // Only accept that identity on a service join, never a guest invocation,
        // linked channel post, or a bot-shaped "from" without sender_chat.
        $anonymousAdmin = !$guest && isset($update['message']['new_chat_members'])
            && !isset($update['chat_member']) && !isset($update['my_chat_member'])
            && ($event['sender_chat']['id'] ?? null) === $chatId
            && ($event['sender_chat']['type'] ?? $event['chat']['type']) === $event['chat']['type']
            && empty($event['is_automatic_forward']);
        $actor = $guest ? ($event['guest_bot_caller_user'] ?? []) : ($event['from'] ?? []);
        $actorId = !$anonymousAdmin && empty($actor['is_bot']) ? max(0,(int)($actor['id'] ?? 0)) : 0;
        $eventAt = (int)($event['date'] ?? 0);
        // Missing/implausible timestamps must not manufacture a one-minute offence.
        if ($eventAt <= 0 || $eventAt > $now + 30) {
            $actorId = 0;
            $eventAt = $now;
        }
        $bots = array_filter($joins, fn($user) => !empty($user['is_bot'])
            && (int)($user['id'] ?? 0) > 0 && (int)$user['id'] !== $this->selfId);
        if (!$bots && !isset($update['my_chat_member'])) {
            return $terminal;
        }
        $this->repo->locked($chatId, function () use ($chatId, $bots, $actorId, $eventAt, $now, $guest, $event, $anonymousAdmin): void {
            $this->repo->ensureChat($chatId);
            if ($guest) {
                $this->repo->guest($chatId,(int)$event['message_id'],(int)$event['from']['id'],$actorId,$eventAt);
            }
            foreach ($bots as $bot) {
                $this->repo->join($chatId, (int)$bot['id'], $actorId, $eventAt, $anonymousAdmin);
            }
            $this->processLocked($chatId, $now);
        });
        if ($guest) {
            $message=$this->repo->guestMessage($chatId,(int)$event['message_id']);
            return !in_array($message['state'] ?? '', ['approved','inactive','cancelled'],true);
        }
        return $terminal;
    }

    /** Called by the minute worker as well as immediately on admission. */
    public function tick(int $chatId, ?int $now = null): array
    {
        $now ??= time();
        return $this->repo->locked($chatId, function () use ($chatId, $now): array {
            $this->repo->ensureChat($chatId);
            return $this->processLocked($chatId, $now);
        });
    }

    private function processLocked(int $chatId, int $now): array
    {
        $settings = $this->settings?->get($chatId);
        if ($settings !== null && !$settings['features']['bot_guard']) {
            $this->repo->disable($chatId);
            $this->repo->scope($chatId, 'disabled', false, $now);
            return ['chat_id' => $chatId, 'status' => 'disabled', 'can_restrict' => false];
        }
        $self = $this->member($chatId, $this->selfId);
        $canRestrict = self::admin($self) && !empty($self['can_restrict_members']);
        $status = $self['status'] ?? 'unknown';
        $scopeChanged = $this->repo->scope($chatId, $status, $canRestrict, $now);
        $joins = $this->repo->pendingJoins($chatId, $now);
        if (!$canRestrict) {
            if ($self !== null && !self::admin($self)) {
                foreach ($this->repo->guestMessages($chatId,$now) as $message) {
                    $this->repo->guestFinish($message,'inactive','not_admin');
                }
            }
            foreach ($joins as $join) {
                // Unknown rights are retried; confirmed non-admin chats are outside policy scope.
                $this->repo->decision($join, $self === null || self::admin($self) ? 'pending' : 'inactive', $now + 60);
            }
            if (self::admin($self) && ($scopeChanged || $joins || $this->repo->actions($chatId, $now))) {
                $this->repo->addNotice($chatId, 'error');
            }
            $this->notify($chatId, $now, $self !== null && self::admin($self) && !$canRestrict);
            return ['chat_id' => $chatId, 'status' => $status, 'can_restrict' => false];
        }

        $actors = [];
        foreach ($joins as $join) {
            if ((int)$join['event_at'] < (int)($settings['active_since']['bot_guard'] ?? 0)) {
                $this->repo->decision($join, 'disabled');
                continue;
            }
            $actorId = (int)$join['actor_id'];
            if (!array_key_exists($actorId, $actors)) {
                $actors[$actorId] = $this->member($chatId, $actorId);
            }
            $actor = $actors[$actorId];
            if (self::admin($actor)) {
                $this->repo->decision($join, 'approved');
                continue;
            }
            // Only an explicitly identified non-admin can accumulate a human-ban offence.
            $this->repo->decision($join, $actor === null ? ($actorId > 0 ? 'unknown' : 'unattributed') : 'denied', $now + 60);
            $this->repo->enqueue($join, 'bot');
        }
        // Evaluate after classifying the entire batch, including simultaneous joins.
        foreach ($joins as $join) {
            if ((int)$join['event_at'] < (int)($settings['active_since']['bot_guard'] ?? 0)) { continue; }
            $actor = $actors[(int)$join['actor_id']] ?? null;
            if ($actor !== null && !self::admin($actor) && (int)$join['actor_id'] !== $this->selfId
                && $this->repo->distinctBots($join) >= 2) {
                $this->repo->enqueue($join, 'user');
            }
        }
        foreach ($this->repo->actions($chatId, $now) as $action) {
            $targetId = (int)$action['target_id'];
            if ($targetId <= 0 || $targetId === $this->selfId || ($action['kind'] === 'bot' && $this->repo->newerApproval($action))) {
                $this->repo->finish($action, 'cancelled', 'self_or_approved');
                continue;
            }
            // Recheck real Telegram roles on every attempt, including retries after a restart.
            $target = $this->member($chatId, $targetId);
            if (self::admin($target)) {
                $this->repo->finish($action, 'cancelled', 'target_is_admin');
                if ($action['kind'] === 'bot') {
                    $this->repo->addNotice($chatId, 'error');
                }
                continue;
            }
            if ($action['kind'] === 'user' && $target === null) {
                $this->retry($action, ['error_code' => 0], $now);
                continue;
            }
            if (($target['status'] ?? '') === 'kicked' && (int)($target['until_date'] ?? 0) === 0) {
                $this->repo->finish($action, 'done', 'already_banned');
                continue;
            }
            // A newly promoted inviter must not have pending bot removals executed against them.
            if ($action['kind'] === 'bot' && self::admin($this->member($chatId, (int)$action['actor_id']))) {
                $this->repo->finish($action, 'cancelled', 'inviter_is_admin');
                continue;
            }
            $result = $this->call('banChatMember', ['chat_id' => $chatId, 'user_id' => $targetId,
                'until_date' => 0, 'revoke_messages' => true]);
            if (!empty($result['ok']) && ($result['result'] ?? false) === true) {
                $this->repo->finish($action, 'done', 'banned');
                $this->repo->addNotice($chatId, $action['kind']);
            } else {
                $this->retry($action, $result, $now);
            }
        }
        $this->deleteGuests($chatId,$now,$settings,$self);
        $this->notify($chatId, $now);
        return ['chat_id' => $chatId, 'status' => $status, 'can_restrict' => true];
    }

    private function deleteGuests(int $chatId,int $now,?array $settings,?array $self): void
    {
        foreach ($this->repo->guestMessages($chatId,$now) as $message) {
            if ((int)$message['event_at'] < (int)($settings['active_since']['bot_guard'] ?? 0)) {
                $this->repo->guestFinish($message,'cancelled','before_enabled');continue;
            }
            if (self::admin($this->member($chatId,(int)$message['actor_id']))
                || self::admin($this->member($chatId,(int)$message['bot_id']))) {
                $this->repo->guestFinish($message,'approved','admin');continue;
            }
            $result=!empty($self['can_delete_messages'])
                ? $this->call('deleteMessage',['chat_id'=>$chatId,'message_id'=>(int)$message['message_id']])
                : ['ok'=>false,'error_code'=>403];
            $missing=(int)($result['error_code']??0)===400
                && stripos($result['description']??'','message to delete not found')!==false;
            if ((!empty($result['ok']) && ($result['result']??false)===true) || $missing) {
                $this->repo->guestFinish($message,'done','deleted');continue;
            }
            $delay=max(60,min(900,60*2**min(4,(int)$message['attempts'])),min(86400,(int)($result['parameters']['retry_after']??0)));
            $this->repo->guestFinish($message,(int)$message['attempts']>=11?'failed':'pending',
                'telegram_'.(int)($result['error_code']??0),$now+$delay);
            if ((int)$message['attempts']===0) { $this->repo->addNotice($chatId,'error'); }
        }
    }

    private function retry(array $action, array $result, int $now): void
    {
        $delay = max(60, min(900, 60 * (2 ** min(4, (int)$action['attempts']))),
            min(86400, (int)($result['parameters']['retry_after'] ?? 0)));
        $this->repo->finish($action, 'pending', 'telegram_' . (int)($result['error_code'] ?? 0), $now + $delay);
        if ((int)$action['attempts'] === 0) {
            $this->repo->addNotice((int)$action['chat_id'], 'error');
        }
    }

    private function notify(int $chatId, int $now, bool $missingRights = false): void
    {
        $notice = $this->repo->notice($chatId, $now);
        if ($notice === null) {
            return;
        }
        $locale = $this->settings?->get($chatId)['locale'] ?? null;
        $languages = $this->settings?->languages();
        $text = Localization::text('moderation.summary', ['bots' => (int)$notice['notice_bots'],
            'users' => (int)$notice['notice_users']], $locale, $languages);
        if ($missingRights) {
            $text .= Localization::text('moderation.missing_rights', [], $locale, $languages);
        } elseif ((int)$notice['notice_errors'] > 0) {
            $text .= Localization::text('moderation.pending', [], $locale, $languages);
        }
        $result = $this->call('sendMessage', ['chat_id' => $chatId, 'text' => $text, 'disable_notification' => true]);
        if (!empty($result['ok'])) {
            $this->repo->notified($chatId, $now);
            $id=(int)($result['result']['message_id']??0);
            if($id>0 && $this->cleanup!==null){
                $sentAt=(int)($result['result']['date']??$now);
                ($this->cleanup)($chatId,$id,($sentAt>0?$sentAt:$now)+120);
            }
        }
    }
}
