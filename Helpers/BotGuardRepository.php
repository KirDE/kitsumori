<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use PDO;
use RuntimeException;

/** Small durable moderation ledger. Every per-chat read/decision/write is serialized. */
final class BotGuardRepository
{
    private string $prefix;

    public function __construct(private PDO $pdo, string $prefix, private string $botName)
    {
        if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
            throw new RuntimeException('Invalid database prefix');
        }
        $this->prefix = $prefix;
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    private function table(string $name): string
    {
        return '`' . $this->prefix . 'bot_guard_' . $name . '`';
    }

    public function query(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /** A named scope keeps per-user operations independent of the chat-wide moderation lock. */
    public function locked(int|string $chatId, callable $fn, bool $transactionalSqlite = true): mixed
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $database = $this->pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'] ?? '';
            $key = hash('sha256', $database . ':' . $this->botName . ':' . $chatId);
            $lock = fopen(sys_get_temp_dir() . '/koba-chat-' . $key . '.lock', 'c');
            if (!$lock || !flock($lock, LOCK_EX)) { throw new RuntimeException('Moderation lock unavailable'); }
            try {
                if (!$transactionalSqlite) { return $fn(); }
                $this->pdo->exec('BEGIN IMMEDIATE');
                try { $result=$fn();$this->pdo->exec('COMMIT');return $result; }
                catch (\Throwable $e) { $this->pdo->exec('ROLLBACK');throw $e; }
            } finally { flock($lock, LOCK_UN);fclose($lock); }
        }
        $key = 'koba-guard:' . substr(hash('sha256', $this->botName . ':' . $chatId), 0, 48);
        if ((int)$this->query('SELECT GET_LOCK(?, 2)', [$key])->fetchColumn() !== 1) {
            throw new RuntimeException('Moderation lock unavailable');
        }
        try {
            return $fn();
        } finally {
            $this->query('SELECT RELEASE_LOCK(?)', [$key]);
        }
    }

    private function insert(string $table, array $values): void
    {
        $columns = array_keys($values);
        $suffix = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? ' ON CONFLICT DO NOTHING' : ' ON DUPLICATE KEY UPDATE `bot_name` = `bot_name`';
        $this->query('INSERT INTO ' . $this->table($table) . ' (`' . implode('`,`', $columns)
            . '`) VALUES (' . implode(',', array_fill(0, count($values), '?')) . ')' . $suffix,
            array_values($values));
    }

    public function ensureChat(int $chatId): void
    {
        $this->insert('chats', ['bot_name' => $this->botName, 'chat_id' => $chatId]);
    }

    public function scope(int $chatId, string $status, bool $canRestrict, int $now): bool
    {
        $this->ensureChat($chatId);
        $previous = $this->query('SELECT status, can_restrict FROM ' . $this->table('chats')
            . ' WHERE bot_name=? AND chat_id=?', [$this->botName, $chatId])->fetch(PDO::FETCH_ASSOC);
        $this->query('UPDATE ' . $this->table('chats')
            . ' SET status=?, can_restrict=?, checked_at=? WHERE bot_name=? AND chat_id=?',
            [$status, (int)$canRestrict, $now, $this->botName, $chatId]);
        return $previous['status'] !== $status || (bool)$previous['can_restrict'] !== $canRestrict;
    }

    public function join(int $chatId, int $botId, int $actorId, int $eventAt, bool $anonymousAdmin = false): void
    {
        $this->ensureChat($chatId);
        $this->insert('joins', ['bot_name' => $this->botName, 'chat_id' => $chatId,
            'bot_id' => $botId, 'actor_id' => $actorId, 'event_at' => $eventAt,
            'decision' => $anonymousAdmin ? 'approved' : 'pending']);
        if ($anonymousAdmin) {
            // A companion membership event may already have queued a removal.
            $this->decision(['chat_id'=>$chatId, 'bot_id'=>$botId, 'event_at'=>$eventAt], 'approved');
        } elseif ($actorId > 0) {
            // A companion chat_member event can supply identity absent from the service message.
            $this->query('UPDATE ' . $this->table('joins')
                . " SET actor_id=?, decision='pending', retry_at=0 WHERE bot_name=? AND chat_id=? AND bot_id=? AND event_at=? AND actor_id=0 AND decision<>'approved'",
                [$actorId, $this->botName, $chatId, $botId, $eventAt]);
        }
    }

    public function pendingJoins(int $chatId, int $now): array
    {
        return $this->query('SELECT * FROM ' . $this->table('joins')
            . " WHERE bot_name=? AND chat_id=? AND decision IN ('pending','unknown') AND retry_at<=?"
            . " ORDER BY CASE decision WHEN 'pending' THEN 0 ELSE 1 END, event_at, bot_id LIMIT 100",
            [$this->botName, $chatId, $now])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function decision(array $join, string $decision, int $retryAt = 0): void
    {
        $this->query('UPDATE ' . $this->table('joins')
            . ' SET decision=?, retry_at=? WHERE bot_name=? AND chat_id=? AND bot_id=? AND event_at=?',
            [$decision, $retryAt, $this->botName, $join['chat_id'], $join['bot_id'], $join['event_at']]);
    }

    public function distinctBots(array $join): int
    {
        // Symmetric window also handles out-of-order delivery. The current join is included:
        // a second distinct bot within <60s of it is sufficient to establish a violation.
        return (int)$this->query('SELECT COUNT(DISTINCT bot_id) FROM ' . $this->table('joins')
            . " WHERE bot_name=? AND chat_id=? AND actor_id=? AND decision='denied' AND event_at>? AND event_at<?",
            [$this->botName, $join['chat_id'], $join['actor_id'], $join['event_at'] - 60, $join['event_at'] + 60])->fetchColumn();
    }

    public function enqueue(array $join, string $kind): void
    {
        $targetId = $kind === 'bot' ? $join['bot_id'] : $join['actor_id'];
        // Idempotent for a delivered join; a previously banned target is checked before any later action.
        $key = hash('sha256', implode(':', [$this->botName, $join['chat_id'], $kind, $targetId, $join['event_at']]));
        $this->insert('actions', ['action_key' => $key, 'bot_name' => $this->botName,
            'chat_id' => $join['chat_id'], 'target_id' => $targetId, 'actor_id' => $join['actor_id'],
            'event_at' => $join['event_at'], 'kind' => $kind]);
    }

    public function actions(int $chatId, int $now): array
    {
        return $this->query('SELECT * FROM ' . $this->table('actions')
            . " WHERE bot_name=? AND chat_id=? AND state='pending' AND retry_at<=?"
            . " ORDER BY CASE kind WHEN 'bot' THEN 0 ELSE 1 END, event_at LIMIT 100",
            [$this->botName, $chatId, $now])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function finish(array $action, string $state, string $code, int $retryAt = 0): void
    {
        $this->query('UPDATE ' . $this->table('actions')
            . ' SET state=?, result_code=?, attempts=attempts+1, retry_at=? WHERE action_key=?',
            [$state, $code, $retryAt, $action['action_key']]);
    }

    public function newerApproval(array $action): bool
    {
        return (bool)$this->query('SELECT 1 FROM ' . $this->table('joins')
            . " WHERE bot_name=? AND chat_id=? AND bot_id=? AND event_at>=? AND decision='approved' LIMIT 1",
            [$this->botName, $action['chat_id'], $action['target_id'], $action['event_at']])->fetchColumn();
    }

    public function addNotice(int $chatId, string $kind): void
    {
        $column = ['bot' => 'notice_bots', 'user' => 'notice_users', 'error' => 'notice_errors'][$kind];
        $this->query('UPDATE ' . $this->table('chats') . " SET {$column}={$column}+1 WHERE bot_name=? AND chat_id=?",
            [$this->botName, $chatId]);
    }

    public function notice(int $chatId, int $now): ?array
    {
        $row = $this->query('SELECT * FROM ' . $this->table('chats') . ' WHERE bot_name=? AND chat_id=?',
            [$this->botName, $chatId])->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['notified_at'] > $now - 60
            || (int)$row['notice_bots'] + (int)$row['notice_users'] + (int)$row['notice_errors'] === 0) {
            return null;
        }
        return $row;
    }

    public function notified(int $chatId, int $now): void
    {
        $this->query('UPDATE ' . $this->table('chats')
            . ' SET notified_at=?, notice_bots=0, notice_users=0, notice_errors=0 WHERE bot_name=? AND chat_id=?',
            [$now, $this->botName, $chatId]);
    }

    public function chats(): array
    {
        return array_map('intval', $this->query('SELECT chat_id FROM ' . $this->table('chats')
            . ' WHERE bot_name=?', [$this->botName])->fetchAll(PDO::FETCH_COLUMN));
    }

    public function guest(int $chatId, int $messageId, int $botId, int $actorId, int $eventAt): void
    {
        $this->insert('messages', ['bot_name'=>$this->botName, 'chat_id'=>$chatId,
            'message_id'=>$messageId, 'bot_id'=>$botId, 'actor_id'=>$actorId, 'event_at'=>$eventAt]);
    }

    public function guestMessage(int $chatId, int $messageId): ?array
    {
        return $this->query('SELECT * FROM '.$this->table('messages').' WHERE bot_name=? AND chat_id=? AND message_id=?',
            [$this->botName,$chatId,$messageId])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function guestMessages(int $chatId, int $now): array
    {
        return $this->query('SELECT * FROM '.$this->table('messages')." WHERE bot_name=? AND chat_id=? AND state='pending' AND retry_at<=? ORDER BY event_at,message_id LIMIT 100",
            [$this->botName,$chatId,$now])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function guestFinish(array $message, string $state, string $code, int $retryAt=0): void
    {
        $this->query('UPDATE '.$this->table('messages').' SET state=?,result_code=?,retry_at=?,attempts=attempts+1 WHERE bot_name=? AND chat_id=? AND message_id=?',
            [$state,$code,$retryAt,$this->botName,$message['chat_id'],$message['message_id']]);
    }

    public function disable(int $chatId): void
    {
        $this->query('UPDATE '.$this->table('messages')." SET state='cancelled',result_code='chat_disabled' WHERE bot_name=? AND chat_id=? AND state='pending'", [$this->botName,$chatId]);
        $this->query('UPDATE ' . $this->table('joins') . " SET decision='disabled' WHERE bot_name=? AND chat_id=? AND decision<>'approved'",
            [$this->botName, $chatId]);
        $this->query('UPDATE ' . $this->table('actions') . " SET state='cancelled',result_code='chat_disabled' WHERE bot_name=? AND chat_id=? AND state='pending'",
            [$this->botName, $chatId]);
        $this->query('UPDATE ' . $this->table('chats') . ' SET notice_bots=0,notice_users=0,notice_errors=0 WHERE bot_name=? AND chat_id=?',
            [$this->botName, $chatId]);
    }
}
