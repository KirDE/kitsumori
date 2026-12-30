<?php

declare(strict_types=1);
namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\{Bot, IncomingMessage};
use kirde\KobametalBot\Helpers\{CommandReply, JoinRequestInbox, TelegramUpdate};

/** Invitation-only moderator inbox. Applicant data never goes through ordinary message delivery. */
final class JoinRequestsModule extends Module
{
    public function getDescription(): string { return $this->bot->t('joins.help'); }

    private function inbox(): JoinRequestInbox
    {
        return new JoinRequestInbox($this->bot->db->pdo, $this->bot->getDbPrefix(), $this->bot->botName);
    }

    public static function hasInviteRights(array $member): bool
    {
        return ($member['status'] ?? '') === 'creator'
            || (($member['status'] ?? '') === 'administrator' && ($member['can_invite_users'] ?? false) === true);
    }

    public static function canReview(Bot $bot, int $chatId, int $userId): bool
    {
        $self = (int)explode(':', $bot->botApiToken, 2)[0];
        if ($chatId >= 0 || $userId <= 0 || $self <= 0 || $self === $userId) { return false; }
        foreach ([$userId, $self] as $id) {
            $reply = ($bot->telegram())('getChatMember', ['chat_id'=>$chatId, 'user_id'=>$id]);
            if (!$reply['ok'] || !is_array($reply['result']) || ($reply['result']['user']['id'] ?? $id) !== $id
                || !self::hasInviteRights($reply['result'])) { return false; }
        }
        return true;
    }

    public function receive(TelegramUpdate $update): void
    {
        if ($update->type === 'chat_member') {
            $member = $update->payload['new_chat_member'] ?? [];
            $id = $member['user']['id'] ?? null;
            if (is_int($id) && empty($member['user']['is_bot'])
                && (in_array($member['status'] ?? null, ['member','administrator','creator'], true)
                    || (($member['status'] ?? null) === 'restricted' && !empty($member['is_member'])))) {
                $this->inbox()->joined($update->chatId, $id, (int)($update->payload['date'] ?? 0), $update->updateId);
            }
            return;
        }
        if (!$this->inbox()->record($update, time())) { return; }
        $query = $update->payload['query_id'] ?? null;
        if (is_string($query) && $query !== '') {
            // Bots assigned to process join queries must leave the decision to administrators.
            ($this->bot->telegram())('answerChatJoinRequestQuery', ['chat_join_request_query_id'=>$query, 'result'=>'queue']);
        }
    }

    public function preProcess(IncomingMessage $message): void
    {
        if ($message->type !== 'new_chat_members') { return; }
        $event = $message->data['message'];
        $inbox = $this->inbox();
        foreach ($event['new_chat_members'] as $member) {
            if (is_int($member['id'] ?? null)) {
                $inbox->joined((int)$this->bot->chatId, $member['id'], (int)($event['date'] ?? 0), $message->envelope()->updateId);
            }
        }
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $command = $message->data['message'] ?? [];
        $chat = $command['chat']['id'] ?? null;
        $address = CommandReply::ephemeralParameters($command);
        if ($address === null || !is_int($chat) || $chat >= 0 || $chat !== $this->bot->chatId) { return; }
        $user = $command['from']['id'];
        $allowed = self::canReview($this->bot, $chat, $user);
        // Even a server that ignores ephemeral parameters receives no applicant data in sendMessage.
        $reply = ($this->bot->telegram())('sendMessage', $address + [
            'chat_id'=>$chat, 'text'=>$this->bot->t($allowed ? 'joins.loading' : 'joins.denied'),
        ]);
        if (!$allowed || !$reply['ok'] || !is_array($reply['result'])) { return; }
        $target = CommandReply::panelTarget(['message'=>$reply['result'], 'from'=>$command['from']]);
        if (isset($target['ephemeral_message_id']) && ($reply['result']['chat']['id'] ?? $chat) === $chat) {
            $this->render($chat, $target, 0);
        }
    }

    public function handleCallback(string $callbackData, array $callbackQuery): bool
    {
        if (!str_starts_with($callbackData, 'jr|')) { return false; }
        $id = $callbackQuery['id'];
        $chat = $callbackQuery['message']['chat']['id'] ?? null;
        $target = CommandReply::panelTarget($callbackQuery);
        if (!isset($target['ephemeral_message_id']) || !is_int($chat) || $chat !== $this->bot->chatId
            || !preg_match('/^jr\|(\d{1,8})\|(page|(?:approve|decline)\|([a-f0-9]{32}))$/D', $callbackData, $parts)
            || !self::canReview($this->bot, $chat, $target['receiver_user_id'])) {
            $this->bot->answerCallbackQuery($id, $this->bot->t('joins.denied'), true);
            return true;
        }
        $result = null;
        if ($parts[2] !== 'page') {
            try {
                $result = $this->inbox()->decide($chat, $parts[3], str_starts_with($parts[2], 'approve|'),
                    $this->bot->telegram(), time());
            } catch (\Throwable) {
                $result = 'uncertain';
            }
        }
        $this->bot->answerCallbackQuery($id, $result ? $this->bot->t('joins.'.$result) : null,
            in_array($result, ['uncertain','retry'], true));
        $this->render($chat, $target, (int)$parts[1]);
        return true;
    }

    private function render(int $chat, array $target, int $requestedPage): void
    {
        ['rows'=>$requests, 'page'=>$page, 'pages'=>$pages] = $this->inbox()->pending($chat, $requestedPage, time());
        $text = [$this->bot->t('joins.title', ['page'=>$page+1,'total'=>$pages])];
        $buttons = [];
        foreach ($requests as $index => $request) {
            $id = (int)$request['applicant_id'];
            $label = htmlspecialchars($request['display_name'], ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
            $number = $index+1;
            $text[] = "$number. <a href=\"tg://user?id=$id\">$label #$id</a>\n"
                .gmdate('Y-m-d H:i', (int)$request['requested_at']).' UTC';
            $actions = [];
            foreach (['approve', 'decline'] as $action) {
                $actions[] = ['text'=>$number.' · '.$this->bot->t('joins.'.$action),
                    'callback_data'=>"jr|$page|$action|{$request['request_token']}"];
            }
            $buttons[] = $actions;
        }
        if (!$requests) { $text[] = $this->bot->t('joins.empty'); }
        $nav = [];
        if ($page > 0) { $nav[] = ['text'=>'←','callback_data'=>'jr|'.($page-1).'|page']; }
        $nav[] = ['text'=>$this->bot->t('common.refresh'), 'callback_data'=>"jr|$page|page"];
        if ($page+1 < $pages) { $nav[] = ['text'=>'→','callback_data'=>'jr|'.($page+1).'|page']; }
        $buttons[] = $nav;
        ($this->bot->telegram())('editEphemeralMessageText', $target + [
            'chat_id'=>$chat, 'text'=>implode("\n\n", $text), 'parse_mode'=>'HTML',
            'reply_markup'=>['inline_keyboard'=>$buttons],
        ]);
    }
}
