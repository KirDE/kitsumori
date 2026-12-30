<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Isolated transport with bounded requests and no credential-bearing diagnostics. */
final class BotGuardApi
{
    public function __construct(private string $baseUrl) {}

    public function __invoke(string $method, array $params): array
    {
        // Telegram expects one JSON-encoded form field per array, including [].
        // http_build_query alone would emit indexed keys or omit an empty list.
        foreach ($params as $key => $value) {
            if (is_array($value)) $params[$key] = json_encode($value, JSON_THROW_ON_ERROR);
        }
        $handle = curl_init($this->baseUrl . '/' . $method);
        curl_setopt_array($handle, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 8]);
        $body = curl_exec($handle);
        curl_close($handle);
        $decoded = is_string($body) ? json_decode($body, true) : null;
        return is_array($decoded) ? $decoded : ['ok' => false, 'error_code' => 0];
    }
}
