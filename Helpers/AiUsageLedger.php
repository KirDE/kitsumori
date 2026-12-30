<?php
declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use InvalidArgumentException;
use PDO;
use PDOStatement;
use Throwable;

/** One content-free record per provider attempt, charged to the UTC day it started. */
final readonly class AiUsageLedger
{
    private string $table;
    private string $lock;

    public function __construct(
        private PDO $db,
        string $prefix,
        private string $botName,
        private array $policy = [],
    ) {
        self::validate($policy);
        if (!preg_match('/^[A-Za-z0-9_]*$/D', $prefix) || strlen($prefix.'bot_ai_usage_locks') > 64
            || !preg_match('/^[^\x00-\x1f\x7f]{1,100}$/uD', $botName)) {
            throw new InvalidArgumentException('Invalid AI usage scope');
        }
        $this->table = '`'.$prefix.'bot_ai_usage`';
        // Take the write lock before reading counters, including when a bot has no usage yet.
        $this->lock = "INSERT INTO `{$prefix}bot_ai_usage_locks` (bot_name) VALUES (?) ".match ($db->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'mysql' => 'ON DUPLICATE KEY UPDATE bot_name=bot_name',
            'sqlite' => 'ON CONFLICT(bot_name) DO NOTHING',
            default => throw new InvalidArgumentException('Unsupported AI usage database'),
        };
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public static function validate(array $policy): void
    {
        if (array_key_exists('moderation', $policy)) {
            if (!is_array($policy['moderation'])) throw new InvalidArgumentException('Invalid moderation policy');
            self::validateBudget($policy['moderation']);
            unset($policy['moderation']);
        }
        self::validateBudget($policy);
    }

    /** Profile and semantic anti-spam checks use an independent allowance. */
    public static function budget(array $policy, string $feature): array
    {
        return $feature === 'moderation' ? ($policy['moderation'] ?? []) : $policy;
    }

    private static function validateBudget(array $policy): void
    {
        foreach ($policy as $field=>$value) {
            $valid = match ($field) {
                'tokenReservation' => is_int($value) && $value > 0,
                'warnPercent' => is_int($value) && $value >= 1 && $value <= 100,
                'bot' => self::validCaps($value),
                'chats' => is_array($value),
                default => false,
            };
            if (!$valid) {
                throw new InvalidArgumentException('Invalid AI usage policy');
            }
        }
        foreach ($policy['chats'] ?? [] as $chat=>$caps) {
            if (!is_int($chat) || $chat === 0 || !self::validCaps($caps)) {
                throw new InvalidArgumentException('Invalid AI chat usage policy');
            }
        }
    }

    private static function validCaps(mixed $caps): bool
    {
        if (!is_array($caps)) { return false; }
        foreach ($caps as $field=>$value) {
            if (!in_array($field, ['requests', 'tokens'], true) || !is_int($value) || $value < 0) {
                return false;
            }
        }
        return true;
    }

    /** @return array{allowed:bool,warning:bool,reason:string} */
    public function reserve(string $id, int $chatId, string $feature, string $model, int $now): array
    {
        if (trim($id) === '' || $now < 0 || !preg_match('#^[a-zA-Z0-9._+:/@-]{1,64}$#D', $feature)
            || !preg_match('#^[a-zA-Z0-9._+:/@-]{1,190}$#D', $model)) {
            throw new InvalidArgumentException('Invalid AI usage identifiers');
        }
        $key = hash('sha256', $id);
        $day = gmdate('Y-m-d', $now);
        return $this->locked(function () use ($day, $key, $chatId, $feature, $model, $now) {
            $existing = $this->query("SELECT 1 FROM {$this->table} WHERE bot_name=? AND request_key=?", [$this->botName, $key]);
            if ($existing->fetchColumn()) {
                return ['allowed'=>false, 'warning'=>false, 'reason'=>'duplicate'];
            }
            $budget = self::budget($this->policy, $feature);
            $hold = $budget['tokenReservation'] ?? 1;
            $warning = false;
            $scopes = ['bot'=>$budget['bot'] ?? [], 'chat'=>$budget['chats'][$chatId] ?? []];
            foreach ($scopes as $scope=>$caps) {
                if (!$caps) { continue; }
                $usage = $this->usage($day, $scope === 'chat' ? $chatId : null, $feature === 'moderation');
                foreach (['requests'=>1, 'tokens'=>$hold] as $metric=>$amount) {
                    if (!isset($caps[$metric])) { continue; }
                    $remaining = $caps[$metric] - (int)$usage[$metric];
                    if ($remaining < $amount) {
                        return ['allowed'=>false, 'warning'=>false, 'reason'=>$scope.'_'.$metric];
                    }
                    $threshold = $caps[$metric] * ($budget['warnPercent'] ?? 80) / 100;
                    if ($usage[$metric] + $amount >= $threshold) { $warning = true; }
                }
            }
            $this->query("INSERT INTO {$this->table}
                (bot_name, request_key, reserved_at, utc_day, chat_id, feature, model, state, accounted_tokens)
                VALUES (?,?,?,?,?,?,?,'pending',?)", [$this->botName, $key, $now, $day, $chatId, $feature, $model, $hold]);
            return ['allowed'=>true, 'warning'=>$warning, 'reason'=>'ok'];
        });
    }

    private function usage(string $day, ?int $chatId, bool $moderation): array
    {
        $sql = "SELECT COUNT(*) AS requests, COALESCE(SUM(accounted_tokens),0) AS tokens FROM {$this->table}
            WHERE bot_name=? AND utc_day=? AND state <> 'failed'";
        $sql .= $moderation ? " AND feature = 'moderation'" : " AND feature <> 'moderation'";
        $params = [$this->botName, $day];
        if ($chatId !== null) {
            $sql .= ' AND chat_id=?';
            $params[] = $chatId;
        }
        return $this->query($sql, $params)->fetch(PDO::FETCH_ASSOC);
    }

    /** First outcome wins. Later usage can fill missing metrics, never overwrite a measured zero. */
    public function settle(string $id, bool $success, ?int $inputTokens, ?int $outputTokens, ?int $totalTokens): void
    {
        foreach ([$inputTokens, $outputTokens, $totalTokens] as $count) {
            if ($count !== null && $count < 0) { throw new InvalidArgumentException('Negative AI usage'); }
        }
        $key = hash('sha256', $id);
        $this->locked(function () use ($key, $success, $inputTokens, $outputTokens, $totalTokens) {
            $params = [$this->botName, $key];
            $where = 'bot_name=? AND request_key=?';
            $row = $this->query("SELECT state, accounted_tokens, input_tokens, output_tokens, total_tokens
                FROM {$this->table} WHERE $where", $params)->fetch(PDO::FETCH_ASSOC);
            $state = $success ? 'success' : 'failed';
            if (!$row || ($row['state'] !== 'pending' && $row['state'] !== $state)) { return; }
            $input = $row['input_tokens'] ?? $inputTokens;
            $output = $row['output_tokens'] ?? $outputTokens;
            $total = $row['total_tokens'] ?? $totalTokens;
            // Until total usage is known, retain at least the reservation or observed partial count.
            $accounted = $total ?? (isset($input, $output)
                ? $input + $output : max($row['accounted_tokens'], $input ?? 0, $output ?? 0));
            $this->query("UPDATE {$this->table} SET state=?, accounted_tokens=?, input_tokens=?, output_tokens=?,
                total_tokens=? WHERE $where", [$state, $success ? $accounted : 0, $input, $output, $total, ...$params]);
        });
    }

    /** Daily groups within the half-open UTC timestamp range [from, to). */
    public function report(int $from, int $to, ?int $chatId = null): array
    {
        if ($from < 0 || $to <= $from) { throw new InvalidArgumentException('Invalid AI usage period'); }
        $where = 'bot_name=? AND reserved_at>=? AND reserved_at<?';
        $params = [$this->botName, $from, $to];
        if ($chatId !== null) {
            $where .= ' AND chat_id=?';
            $params[] = $chatId;
        }
        $total = 'COALESCE(total_tokens, input_tokens + output_tokens)';
        $rows = $this->query("SELECT utc_day AS `period`, bot_name, chat_id, feature, model,
            COUNT(*) AS attempts,
            COUNT(CASE WHEN state='success' THEN 1 END) AS requests,
            COUNT(CASE WHEN state='failed' THEN 1 END) AS failures,
            COUNT(CASE WHEN state='pending' THEN 1 END) AS pending,
            COUNT(CASE WHEN state='success' AND $total IS NULL THEN 1 END) AS missing_usage,
            SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens, SUM($total) AS total_tokens
            FROM {$this->table} WHERE $where
            GROUP BY utc_day, bot_name, chat_id, feature, model
            ORDER BY utc_day, chat_id, feature, model", $params)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            foreach (['chat_id', 'attempts', 'requests', 'failures', 'pending', 'missing_usage',
                'input_tokens', 'output_tokens', 'total_tokens'] as $field) {
                if ($row[$field] !== null) { $row[$field] = (int)$row[$field]; }
            }
        }
        return $rows;
    }

    private function query(string $sql, array $params): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    /** No external call runs under this transaction. Both admission and settlement take the same bot lock. */
    private function locked(callable $action): mixed
    {
        $this->db->beginTransaction();
        try {
            $this->query($this->lock, [$this->botName]);
            $result = $action();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
    }
}
