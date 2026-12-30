<?php

declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** One current request per applicant. Closed rows fence redelivery until the same expiry as pending rows. */
final class JoinRequestInbox
{
    private const RETENTION = 7 * 86400;
    private const PAGE_SIZE = 5;
    private BotGuardRepository $ledger;
    private string $table;

    public function __construct(\PDO $db, string $prefix, private string $bot)
    {
        $this->ledger = new BotGuardRepository($db, $prefix, $bot);
        $this->table = '`'.$prefix.'bot_join_requests`';
    }

    public function expire(int $now): void
    {
        $this->ledger->query("DELETE FROM {$this->table} WHERE bot_name=? AND requested_at<=?", [$this->bot, $now-self::RETENTION]);
    }

    public function record(TelegramUpdate $update, int $now): bool
    {
        $chat = $update->chatId;
        $applicant = $update->senderId;
        $date = $update->payload['date'] ?? null;
        $user = $update->payload['from'] ?? [];
        if ($update->type !== 'chat_join_request' || !is_int($chat) || $chat >= 0 || !$applicant || $applicant < 0
            || !in_array($update->payload['chat']['type'] ?? null, ['group','supergroup'], true)
            || !empty($user['is_bot']) || $update->updateId === null || !is_int($date)
            || $date <= $now-self::RETENTION || $date > $now+60) { return false; }

        $name = preg_replace('/[\p{C}\s]+/u', ' ', (string)($user['first_name'] ?? ''));
        $label = mb_substr(trim($name), 0, 80);
        $id = $update->updateId;
        return $this->ledger->locked("join:$chat:$applicant", function () use ($chat,$applicant,$date,$id,$label) {
            $scope = [$this->bot, $chat, $applicant];
            $where = 'bot_name=? AND chat_id=? AND applicant_id=?';
            $previous = $this->ledger->query("SELECT requested_at,update_id FROM {$this->table} WHERE $where",
                $scope)->fetch(\PDO::FETCH_ASSOC);
            $row = [$date,$id,bin2hex(random_bytes(16)),$label,'pending',...$scope];
            if ($previous) {
                if ([(int)$previous['requested_at'], (int)$previous['update_id']] >= [$date,$id]) { return false; }
                $this->ledger->query("UPDATE {$this->table} SET requested_at=?,update_id=?,request_token=?,display_name=?,state=?
                    WHERE $where", $row);
            } else {
                $this->ledger->query("INSERT INTO {$this->table}
                    (requested_at,update_id,request_token,display_name,state,bot_name,chat_id,applicant_id)
                    VALUES (?,?,?,?,?,?,?,?)", $row);
            }
            return true;
        });
    }

    public function pending(int $chat, int $page, int $now): array
    {
        $scope = [$this->bot, $chat, $now-self::RETENTION];
        $where = "bot_name=? AND chat_id=? AND requested_at>? AND state='pending'";
        $count = (int)$this->ledger->query("SELECT COUNT(*) FROM {$this->table} WHERE $where", $scope)->fetchColumn();
        $pages = max(1, (int)ceil($count/self::PAGE_SIZE));
        $page = max(0, min($pages-1, $page));
        $rows = $this->ledger->query("SELECT applicant_id,display_name,requested_at,request_token FROM {$this->table}
            WHERE $where ORDER BY requested_at,applicant_id LIMIT ".self::PAGE_SIZE.' OFFSET '.($page*self::PAGE_SIZE),
            $scope)->fetchAll(\PDO::FETCH_ASSOC);
        return compact('rows', 'page', 'pages');
    }

    /** A successful membership event may have originated from another administrator. */
    public function joined(int $chat, int $applicant, int $date, ?int $updateId): void
    {
        $this->ledger->query("UPDATE {$this->table} SET state='resolved',display_name=''
            WHERE bot_name=? AND chat_id=? AND applicant_id=? AND state='pending'
            AND (requested_at<? OR (requested_at=? AND update_id<=?))",
            [$this->bot,$chat,$applicant,$date,$date,$updateId ?? PHP_INT_MAX]);
    }

    public function decide(int $chat, string $token, bool $approve, callable $api, int $now): string
    {
        $scope = [$this->bot,$chat,$token];
        $where = 'bot_name=? AND chat_id=? AND request_token=?';
        // Commit the claim before calling Telegram. A crash or uncertain reply must never replay a decision.
        $claimed = $this->ledger->query("UPDATE {$this->table} SET state='processing'
            WHERE $where AND state='pending' AND requested_at>?", [...$scope,$now-self::RETENTION]);
        if (!$claimed->rowCount()) { return 'resolved'; }
        $id = $this->ledger->query("SELECT applicant_id FROM {$this->table} WHERE $where", $scope)->fetchColumn();
        if (!$id) { return 'resolved'; }
        $reply = $api($approve ? 'approveChatJoinRequest' : 'declineChatJoinRequest',
            ['chat_id'=>$chat,'user_id'=>(int)$id]);
        if (($reply['ok'] ?? false) === true && ($reply['result'] ?? null) === true) {
            $result = $approve ? 'approved' : 'declined';
        } elseif (!empty($reply['delivery_uncertain']) || ($reply['error_code'] ?? 0) >= 500) {
            $result = 'uncertain';
        } elseif (($reply['error_code'] ?? 0) === 400 &&
            preg_match('/HIDE_REQUESTER_MISSING|USER_ALREADY_PARTICIPANT|JOIN_REQUEST_NOT_FOUND|request.*(not found|expired|withdrawn)|already (a )?(member|participant)/i',
                $reply['description'] ?? '')) {
            $result = 'resolved';
        } else {
            $result = 'retry';
        }
        // A later application has a different token, so a late reply cannot close it.
        $state = $result === 'retry' ? 'pending' : $result;
        $this->ledger->query("UPDATE {$this->table} SET state=?,display_name=CASE WHEN ?='pending' THEN display_name ELSE '' END
            WHERE $where AND state='processing'", [$state,$state,...$scope]);
        return $result;
    }
}
