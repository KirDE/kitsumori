<?php

declare(strict_types=1);
namespace kirde\KobametalBot;

use kirde\KobametalBot\Helpers\PlatformConfig;
use kirde\KobametalBot\Helpers\RuntimeConfig;

/** Immutable per-bot client. All routing and retry state belongs to one request. */
final readonly class TelegramApiClient
{
    private const CLOUD = 'https://api.telegram.org';
    private const SHORT_METHODS = [
        'getChatMember', 'banChatMember', 'unbanChatMember', 'restrictChatMember', 'deleteMessage',
        'approveChatJoinRequest', 'declineChatJoinRequest', 'getWebhookInfo', 'setWebhook', 'deleteWebhook',
    ];
    private string $endpoint;
    private string $token;
    private string $identity;
    private ?\Closure $http;
    private \Closure $pause;

    /** $http accepts a URL and cURL options and returns [body or transfer result, HTTP status, cURL errno]. */
    public function __construct(#[\SensitiveParameter] array $config, ?callable $http = null, ?callable $pause = null)
    {
        $this->endpoint = rtrim($config['botApiHost'] ?? PlatformConfig::DEFAULT_BOT_API_HOST, '/');
        $this->token = $config['botApiToken'] ?? '';
        $this->identity = RuntimeConfig::botName($config);
        $parts = parse_url($this->endpoint);
        if (!in_array($parts['scheme'] ?? '', ['https','http'], true) || empty($parts['host'])
            || array_intersect(['user','pass','query','fragment'], array_keys($parts))
            || !preg_match('/^[a-zA-Z0-9:_-]+$/D', $this->token)) {
            throw new \InvalidArgumentException('Invalid Telegram client configuration');
        }
        $this->http = $http === null ? null : \Closure::fromCallable($http);
        $this->pause = $pause === null ? static fn(int $seconds) => sleep($seconds) : \Closure::fromCallable($pause);
    }

    public function __debugInfo(): array { return []; }

    public function matches(#[\SensitiveParameter] array $config): bool
    {
        return $this->identity === RuntimeConfig::botName($config)
            && $this->endpoint === rtrim($config['botApiHost'] ?? PlatformConfig::DEFAULT_BOT_API_HOST, '/')
            && $this->token === ($config['botApiToken'] ?? null);
    }

    /** Guard, cleanup and webhook callers own their own retry schedules. */
    public function __invoke(string $method, array $params = []): array
    {
        return $this->post($method, $params, true, 0);
    }

    public function request(string $method, array $params = [], int $attempt = 0): array
    {
        return $this->post($method, $params, in_array($method, self::SHORT_METHODS, true), max(0, $attempt));
    }

    private function post(string $method, #[\SensitiveParameter] array $params, bool $short, int $attempt): array
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9]*$/D', $method)) throw new \InvalidArgumentException('Invalid Telegram method');
        $upload = false;
        foreach ($params as $key => $value) {
            // Nested values must be individual JSON fields, including an explicit [].
            if (is_array($value)) $params[$key] = json_encode($value, JSON_THROW_ON_ERROR);
            if ($value instanceof \CURLFile || $value instanceof \CURLStringFile) $upload = true;
        }
        $options = [
            CURLOPT_CONNECTTIMEOUT => $short ? 2 : 5,
            CURLOPT_TIMEOUT => $upload ? 180 : ($short ? 8 : 30),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $short && !$upload ? http_build_query($params, '', '&') : $params,
        ];
        $endpoint = $this->endpoint;
        $wait = 10;
        while (true) {
            [$body, $status, $errno] = $this->transfer($endpoint.'/bot'.$this->token.'/'.$method, $options);
            $reply = $this->normalize($body, $status, $errno, $params['secret_token'] ?? '');
            if ($reply['ok'] || $short || $attempt >= 2 || !empty($reply['delivery_uncertain'])) return $reply;
            ++$attempt;
            $code = $reply['error_code'];
            // DNS/connection failure proves no submission. A timeout does not.
            if (isset($reply['curl_errno'])) {
                $delay = $attempt;
            } elseif ($code === 429) {
                $delay = $reply['parameters']['retry_after'] ?? 0;
            } elseif ($code === 404 && !$this->cloud($endpoint) && preg_match('/^(send|edit|answer)/', $method)) {
                $endpoint = self::CLOUD;
                continue;
            } else {
                return $reply;
            }
            if ($delay < 1 || $delay > $wait) return $reply;
            $wait -= $delay;
            ($this->pause)($delay);
        }
    }

    private function normalize(#[\SensitiveParameter] mixed $body, int $status, int $errno, #[\SensitiveParameter] string $secret = ''): array
    {
        $reply = is_string($body) ? json_decode($body, true) : null;
        $success = $status >= 200 && $status < 300;
        if (!$errno && $success && ($reply['ok'] ?? null) === true && ($reply['result'] ?? false) !== false) {
            return ['ok'=>true, 'result'=>$reply['result']];
        }
        if (!$errno && ($reply['ok'] ?? null) === false && is_int($reply['error_code'] ?? null)
            && ($success || $status === $reply['error_code'])) {
            $failure = ['ok'=>false, 'error_code'=>$reply['error_code']];
            if ($reply['error_code'] >= 500) $failure['delivery_uncertain'] = true;
            if (is_string($reply['description'] ?? null)) {
                $redact = [$this->token, rawurlencode($this->token)];
                if ($secret !== '') array_push($redact, $secret, rawurlencode($secret));
                $failure['description'] = str_replace($redact, '[redacted]', $reply['description']);
            }
            foreach (['retry_after','migrate_to_chat_id'] as $name) {
                $value = $reply['parameters'][$name] ?? null;
                if (is_int($value) && ($name !== 'retry_after' || $value > 0)) $failure['parameters'][$name] = $value;
            }
            return $failure;
        }
        $unconnected = $status === 0 && $body === false
            && in_array($errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_RESOLVE_PROXY, CURLE_COULDNT_CONNECT], true);
        return ['ok'=>false, 'error_code'=>$status, 'curl_errno'=>$errno,
            'description'=>'Telegram returned no valid confirmation', 'delivery_uncertain'=>!$unconnected];
    }

    private function transfer(#[\SensitiveParameter] string $url, #[\SensitiveParameter] array $options): array
    {
        $options += [CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_FOLLOWLOCATION=>false];
        try {
            if ($this->http !== null) return ($this->http)($url, $options);
            $ch = curl_init($url);
            try {
                if (!curl_setopt_array($ch, $options)) return [false,0,CURLE_FAILED_INIT];
                return [curl_exec($ch), (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), curl_errno($ch)];
            } finally {
                curl_close($ch);
            }
        } catch (\Throwable) {
            // Neither exceptions nor error strings may propagate the token-bearing URL.
            return [false,0,CURLE_RECV_ERROR];
        }
    }

    private function cloud(string $endpoint): bool
    {
        return strtolower((string)parse_url($endpoint, PHP_URL_HOST)) === 'api.telegram.org';
    }

    /** File lookups are read-only. Only a local endpoint may supply a filesystem path. */
    public function download(string $fileId, string $destination, int $limit, callable $copyLocal): bool
    {
        $endpoints = $this->cloud($this->endpoint) ? [$this->endpoint] : [$this->endpoint, self::CLOUD];
        foreach ($endpoints as $endpoint) {
            $url = $endpoint.'/bot'.$this->token.'/getFile?file_id='.rawurlencode($fileId);
            $reply = $this->normalize(...$this->transfer($url, [
                CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>20,
            ]));
            if (($reply['error_code'] ?? null) === 429) break;
            $path = $reply['result']['file_path'] ?? null;
            if (!is_string($path) || $path === '' || str_contains($path, "\0") || in_array('..', explode('/', $path), true)) continue;
            if ($limit > 0 && ($reply['result']['file_size'] ?? 0) > $limit) break;
            if (!$this->cloud($endpoint) && str_starts_with($path, '/') && $copyLocal($path)) return true;
            $path = implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
            if ($this->stream($endpoint.'/file/bot'.$this->token.'/'.$path, $destination, $limit)) return true;
        }
        @unlink($destination);
        return false;
    }

    private function stream(#[\SensitiveParameter] string $url, string $destination, int $limit): bool
    {
        $file = @fopen($destination, 'wb');
        if (!$file) return false;
        $options = [CURLOPT_FILE=>$file, CURLOPT_CONNECTTIMEOUT=>20, CURLOPT_TIMEOUT=>180];
        if ($limit > 0) {
            $options[CURLOPT_NOPROGRESS] = false;
            $options[CURLOPT_XFERINFOFUNCTION] = static fn($ch, float $size, float $bytes): int =>
                ($size > $limit || $bytes > $limit) ? 1 : 0;
        }
        try {
            [$ok, $status, $errno] = $this->transfer($url, $options);
        } finally {
            fclose($file);
        }
        clearstatcache(true, $destination);
        $bytes = is_file($destination) ? filesize($destination) : false;
        if ($ok === true && !$errno && $status === 200 && $bytes > 0 && ($limit <= 0 || $bytes <= $limit)) return true;
        @unlink($destination);
        return false;
    }
}
