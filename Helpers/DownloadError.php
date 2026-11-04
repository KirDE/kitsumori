<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Actionable bounded error text; never expose credentials or signed URLs. */
final class DownloadError
{
    public static function text(mixed $error, string $fallback = 'Unknown download error'): string
    {
        if ($error instanceof \Throwable) { $error = $error->getMessage(); }
        if (!is_scalar($error)) { $error = ''; }
        $text = trim((string)$error);
        $text = preg_replace('~https?://[^\s<>"\']+~iu', '[URL]', $text);
        $text = preg_replace('~\bBearer\s+[^\s,;]+~iu', 'Bearer [redacted]', $text);
        $text = preg_replace('~\b(x-rapidapi-key|api[-_ ]?key|token|authorization|password|secret)\s*[:=]\s*[^\s,;]+~iu', '$1=[redacted]', $text);
        $text = preg_replace('~\b[0-9]+:[A-Za-z0-9_-]{20,}\b|\b[A-Za-z0-9_-]{32,}\b~u', '[redacted]', $text);
        $text = preg_replace('~/(?:var|home|tmp|opt)/[^\s<>"\']+~u', '[path]', $text);
        $text = trim(preg_replace('/[\x00-\x20\x7f]+/u', ' ', $text));
        return $text === '' ? $fallback : mb_substr($text, 0, 700);
    }

    public static function metadata(mixed $meta, string $fallback): string
    {
        if (!is_array($meta)) { return $fallback; }
        $message = '';
        foreach ([$meta['message'] ?? null, $meta['error_message'] ?? null, $meta['error'] ?? null, $meta['data']['message'] ?? null] as $candidate) {
            if (is_array($candidate)) { $candidate = $candidate['message'] ?? ''; }
            if (is_bool($candidate)) { continue; }
            $message = self::text($candidate, '');
            if ($message !== '') { break; }
        }
        if ($message === '') { $message = $fallback; }
        $http = (int)($meta['http_status'] ?? 0);
        if ($http >= 300 && !str_contains($message, (string)$http)) { $message = 'HTTP '.$http.': '.$message; }
        return $message;
    }

    public static function notice(object $bot, string $heading, mixed $error, int|string|null $chatId = null): string
    {
        $error = self::text($error, $bot->t('downloads.unknown_error', [], $chatId));
        return $heading."\n".$bot->t('downloads.error', ['error' => htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')], $chatId);
    }

    public static function previous(string $notice): string
    {
        $notice = html_entity_decode(strip_tags($notice), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return preg_match('/(?:^|\n)(?:Ошибка|Error):\s*(.+)$/u', $notice, $m) ? self::text($m[1]) : '';
    }
}
