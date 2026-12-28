<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use PDO;

final class WalletLedger
{
    public function __construct(private PDO $pdo, private string $prefix, private string $botName)
    {
        if (!preg_match('/^[A-Za-z0-9_]*$/D', $prefix) || $botName === '') {
            throw new \InvalidArgumentException('Invalid wallet scope');
        }
    }

    /** The caller inserts the idempotent ledger entry in this same transaction. */
    public function add(int $chat, int $user, int $delta): int
    {
        if (!$this->pdo->inTransaction()) {
            throw new \LogicException('Wallet changes require a ledger transaction');
        }
        $conflict = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'ON CONFLICT (bot_name, chat_id, user_id) DO UPDATE SET'
            : 'ON DUPLICATE KEY UPDATE';
        $stmt = $this->pdo->prepare("INSERT INTO `{$this->prefix}bot_wallets`
            (bot_name, chat_id, user_id, balance_milli, reserved_milli) VALUES (?, ?, ?, ?, 0)
            $conflict balance_milli = balance_milli + ?");
        $owner = [$this->botName, $chat, $user];
        $stmt->execute([...$owner, $delta, $delta]);
        // The transaction holds the wallet lock and sees its own write. If a
        // legacy unique key matched an unrelated owner, roll back both writes.
        $stmt = $this->pdo->prepare("SELECT balance_milli FROM `{$this->prefix}bot_wallets`
            WHERE bot_name = ? AND chat_id = ? AND user_id = ?");
        $stmt->execute($owner);
        $balance = $stmt->fetchColumn();
        if ($balance === false) {
            throw new \RuntimeException('Wallet owner mismatch');
        }
        return (int)$balance;
    }

    /** Compare both sides of the ledger in one snapshot, including missing wallets. */
    public function mismatchCount(): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM (
            SELECT chat_id, user_id FROM (
                SELECT chat_id, user_id, balance_milli AS balance, NULL AS amount
                FROM `{$this->prefix}bot_wallets` WHERE bot_name = ?
                UNION ALL
                SELECT chat_id, user_id, NULL, SUM(amount_milli)
                FROM `{$this->prefix}bot_token_ledger` WHERE bot_name = ?
                GROUP BY chat_id, user_id
            ) entries GROUP BY chat_id, user_id
            HAVING COUNT(balance) <> 1 OR SUM(balance) <> COALESCE(SUM(amount), 0)
        ) mismatches");
        $stmt->execute([$this->botName, $this->botName]);
        return (int)$stmt->fetchColumn();
    }
}
