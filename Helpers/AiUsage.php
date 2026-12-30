<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/**
 * Bound only for the duration of a trusted update or worker job. Legacy provider
 * adapters are static, so every binding restores the previous context in finally.
 */
final class AiUsage
{
    private static ?self $current = null;
    private ?AiUsageLedger $ledger = null;
    private ?string $denied = null;

    private function __construct(
        private \Closure $connect,
        private int $chatId,
        private \Closure $feature,
        private array $policy,
    ) {}

    public static function run(#[\SensitiveParameter] array $config, int $chat, \Closure $feature,
        \Closure $operation, ?AiUsageLedger $ledger = null): mixed
    {
        $previous = self::$current;
        $policy = $config['aiUsage'] ?? [];
        $connect = static fn() => $ledger ?? new AiUsageLedger(PlatformDatabase::connect($config),
            $config['dbPrefix'], RuntimeConfig::botName($config), $policy);
        self::$current = new self($connect, $chat, $feature, $policy);
        try {
            return $operation();
        } finally {
            self::$current = $previous;
        }
    }

    public static function denied(): ?string
    {
        return self::$current?->denied;
    }

    /** Attribute passive hooks without changing the command identity used by the bot. */
    public static function feature(string $feature, \Closure $operation): mixed
    {
        $context = self::$current;
        if ($context === null) return $operation();
        $original = $context->feature;
        $context->feature = static fn() => $feature;
        try {
            return $operation();
        } finally {
            $context->feature = $original;
        }
    }

    /** Count each provider attempt once. Return the original transport response untouched. */
    public static function request(string $model, \Closure $send, \Closure $status, ?string $feature = null): mixed
    {
        $context = self::$current;
        if ($context === null) return $send();
        $context->denied = null;
        $feature ??= ($context->feature)();
        $feature = preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $feature) ? $feature : 'other';
        $model = preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,127}$/D', $model) ? $model : 'unknown';
        $id = bin2hex(random_bytes(16));
        try {
            $context->ledger ??= ($context->connect)();
            $reservation = $context->ledger->reserve($id, $context->chatId, $feature, $model, time());
        } catch (\Throwable) {
            error_log('ai_usage=reservation_failed');
            // Telemetry alone must not disable AI. Configured budgets fail closed.
            $budget = AiUsageLedger::budget($context->policy, $feature);
            if (empty($budget['bot']) && empty($budget['chats'][$context->chatId])) return $send();
            $context->denied = 'unavailable';
            throw new AiUsageLimit('AI allowance unavailable');
        }
        if (!$reservation['allowed']) {
            $context->denied = $reservation['reason'];
            throw new AiUsageLimit('AI allowance exhausted');
        }
        if ($reservation['warning']) error_log('ai_usage=warning feature='.$feature);
        $success = false;
        $tokens = [null,null,null];
        try {
            $raw = $send();
            $http = $status();
            if (is_string($raw) && $http >= 200 && $http < 300) {
                $usage = self::responseTokens($raw);
                if ($usage !== null) {
                    $success = true;
                    $tokens = $usage;
                }
            }
            return $raw;
        } finally {
            try {
                $context->ledger->settle($id, $success, ...$tokens);
            } catch (\Throwable) {
                // A failed accounting write must never replay a provider call.
                error_log('ai_usage=settlement_failed id='.$id);
            }
        }
    }

    /** A null result is a failed response. A success may lack every token counter. */
    private static function responseTokens(string $raw): ?array
    {
        $body = json_decode($raw, true);
        if (is_array($body)) {
            $chunks = array_is_list($body) ? $body : [$body];
        } elseif (preg_match('/^\s*(?:event:|data:|:|id:)/i', $raw)) {
            $chunks = [];
            foreach (preg_split('/\r\n|\n|\r/', $raw) as $line) {
                $line = trim($line);
                if (preg_match('/^event:\s*error$/i', $line)) return null;
                if (strncasecmp($line, 'data:', 5) !== 0) continue;
                $data = trim(substr($line, 5));
                if ($data === '[DONE]') break;
                $chunks[] = json_decode($data, true);
            }
        } else {
            return null;
        }
        if (!$chunks) return null;
        $tokens = [null, null, null];
        foreach ($chunks as $chunk) {
            if (!is_array($chunk) || array_is_list($chunk) || isset($chunk['error'])
                || !empty($chunk['code']) || in_array($chunk['status'] ?? '', ['failed','error','cancelled'], true)) {
                return null;
            }
            // Gemini stream snapshots are cumulative. A final frame can omit usage.
            if (!empty($chunk['usage']) || !empty($chunk['usageMetadata'])) {
                $tokens = self::tokens($chunk);
            }
        }
        return $tokens;
    }

    public static function tokens(array $body): array
    {
        $usage = $body['usage'] ?? $body['usageMetadata'] ?? [];
        if (!is_array($usage)) return [null, null, null];
        $number = static fn($n) => is_int($n) && $n >= 0 ? $n : null;
        $in = $number($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? $usage['promptTokenCount'] ?? null);
        $out = $number($usage['output_tokens'] ?? $usage['completion_tokens'] ?? $usage['candidatesTokenCount'] ?? null);
        $total = $number($usage['total_tokens'] ?? $usage['totalTokenCount'] ?? null);
        if ($total === null && $in !== null && $out !== null) $total = $in + $out;
        return [$in, $out, $total];
    }
}
