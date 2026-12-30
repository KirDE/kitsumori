<?php

namespace kirde\KobametalBot;
require_once __DIR__.'/Helpers/RuntimeConfig.php';

use kirde\KobametalBot\Helpers\AiUsage;

class QwenAI
{
    public const CURRENT_MODEL = 'qwen3.8-max';
    public const CURRENT_IMAGE_MODEL = 'qwen-image-3.0-pro';
    public const MAX_OUTPUT_TOKENS = 10000;
    public const CURRENT_IMAGE_EDIT_MODEL = 'qwen-image-3.0-pro';

    private static string $apiKey = '';
    private static string $apiBase = 'https://dashscope-intl.aliyuncs.com';

    public function __construct()
    {
        require_once __DIR__.'/Helpers/RuntimeConfig.php';
        $config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
        self::$apiKey = (string)($config['qwenApiKey'] ?? '');

        // The default is the legacy Singapore endpoint. It remains supported and
        // does not require a workspace ID. A regional/workspace host can be set
        // without changing the provider implementation.
        if (!empty($config['qwenApiBase'])) {
            self::$apiBase = rtrim((string)$config['qwenApiBase'], '/');
        }
    }

    public static function setApiKey(string $apiKey): void
    {
        self::$apiKey = $apiKey;
    }

    public static function query($prompt, $fixedPrompt = '', $model = self::CURRENT_MODEL): string
    {
        $messages = [];
        if ($fixedPrompt !== '') {
            $messages[] = ['role' => 'system', 'content' => (string)$fixedPrompt];
        }
        $messages[] = ['role' => 'user', 'content' => (string)$prompt];

        $response = self::callJson(
            self::$apiBase . '/compatible-mode/v1/chat/completions',
            [
                'model' => $model,
                'messages' => $messages,
                'max_tokens' => self::MAX_OUTPUT_TOKENS,
            ]
        );

        if (isset($response['error'])) {
            return 'API Error: ' . self::errorMessage($response);
        }

        $text = $response['choices'][0]['message']['content'] ?? '';
        if (!is_string($text) || $text === '') {
            return 'API Error: No text in response';
        }

        $keepMarkdown = stripos((string)$prompt, 'markdown') !== false
            || stripos((string)$fixedPrompt, 'markdown') !== false;

        return $keepMarkdown ? trim($text) : self::formatLinks(trim($text));
    }

    public static function uploadImage($image, $prompt = '', $fixedPrompt = '', $model = self::CURRENT_MODEL): string
    {
        return self::uploadMedia($image, 'image/jpeg', 'telegram-image.jpg', $prompt, $fixedPrompt, $model);
    }

    public static function uploadMedia($image, string $mimeType, string $fileName, $prompt = '', $fixedPrompt = '', $model = self::CURRENT_MODEL): string
    {
        if (!str_starts_with($mimeType, 'image/')) {
            return 'API Error: This Qwen fallback does not support the attached file type';
        }
        $text = trim(($fixedPrompt !== '' ? "System: {$fixedPrompt}\n" : '') . (string)$prompt);
        if ($text === '') {
            $text = 'Describe this image.';
        }

        $response = self::callJson(
            self::$apiBase . '/compatible-mode/v1/chat/completions',
            [
                'model' => $model,
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'image_url',
                            'image_url' => [
                                'url' => 'data:' . $mimeType . ';base64,' . base64_encode((string)$image),
                            ],
                        ],
                        ['type' => 'text', 'text' => $text],
                    ],
                ]],
                'max_tokens' => self::MAX_OUTPUT_TOKENS,
            ]
        );

        if (isset($response['error'])) {
            return 'API Error: ' . self::errorMessage($response);
        }

        $content = $response['choices'][0]['message']['content'] ?? '';
        return is_string($content) && $content !== '' ? trim($content) : 'API Error: No text in response';
    }

    public static function imageCreate($prompt = ''): array
    {
        $prompt = $prompt !== '' ? (string)$prompt : 'Illustrate a peaceful landscape at sunrise.';
        return self::generateImage([['text' => $prompt]], self::CURRENT_IMAGE_MODEL);
    }

    public static function imageEdit($images, $prompt = ''): array
    {
        $prompt = $prompt !== '' ? (string)$prompt : 'Adjust the lighting and contrast in this image.';
        $images = is_array($images) ? $images : [$images];
        $content = [];
        foreach ($images as $image) {
            $content[] = ['image' => self::dataUrl((string)$image)];
        }
        $content[] = ['text' => $prompt];
        return self::generateImage($content, self::CURRENT_IMAGE_EDIT_MODEL);
    }

    private static function generateImage(array $content, string $model): array
    {
        $response = self::callJson(
            self::$apiBase . '/api/v1/services/aigc/multimodal-generation/generation',
            [
                'model' => $model,
                'input' => [
                    'messages' => [[
                        'role' => 'user',
                        'content' => $content,
                    ]],
                ],
                'parameters' => [
                    'prompt_extend' => true,
                    'watermark' => false,
                ],
            ],
            600
        );

        if (isset($response['error']) || isset($response['code'])) {
            return ['error' => self::errorMessage($response)];
        }

        $url = $response['output']['choices'][0]['message']['content'][0]['image'] ?? null;
        if (!is_string($url) || $url === '') {
            return ['error' => 'No image data in response'];
        }

        $image = self::downloadImage($url);
        if ($image === null) {
            return ['error' => 'Unable to download the generated image'];
        }

        return ['data' => base64_encode($image)];
    }

    private static function callJson(string $url, array $data, int $timeoutSeconds = 90): array
    {
        self::log(self::sanitizeForLog($data));

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . self::$apiKey,
            ],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeoutSeconds,
        ]);

        $raw = AiUsage::request(
            (string)($data['model'] ?? 'unknown'), static fn() => curl_exec($ch), static fn() => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE)
        );
        $curlError = $raw === false ? curl_error($ch) : '';
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            self::log('CURL ERROR: ' . $curlError);
            return ['error' => $curlError];
        }

        $response = json_decode($raw, true);
        if (!is_array($response)) {
            self::log('RAW/UNEXPECTED RESPONSE: ' . $raw);
            return ['error' => 'Invalid JSON response (HTTP ' . $httpCode . ')'];
        }

        self::log(self::sanitizeForLog($response));
        if ($httpCode >= 400 && !isset($response['error'])) {
            $response['error'] = $response['message'] ?? ('HTTP ' . $httpCode);
        }

        return $response;
    }

    private static function downloadImage(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https') {
            return null;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 120,
        ]);
        $data = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return is_string($data) && $data !== '' && $httpCode >= 200 && $httpCode < 300 ? $data : null;
    }

    private static function dataUrl(string $image): string
    {
        $mime = str_starts_with($image, "\x89PNG") ? 'image/png' : 'image/jpeg';
        if (str_starts_with($image, 'RIFF') && substr($image, 8, 4) === 'WEBP') {
            $mime = 'image/webp';
        }

        return 'data:' . $mime . ';base64,' . base64_encode($image);
    }

    private static function errorMessage(array $response): string
    {
        $error = $response['error'] ?? null;
        $code = $response['code'] ?? null;

        if (is_array($error)) {
            $code = $code ?? ($error['code'] ?? ($error['type'] ?? null));
            $message = $error['message'] ?? null;
        } else {
            $message = $error ?? ($response['message'] ?? null);
        }

        $code = is_scalar($code) ? trim((string)$code) : '';
        $message = is_scalar($message) ? trim((string)$message) : '';

        // Qwen often appends a documentation URL to otherwise useful errors.
        // Keep the full response in the log, but only expose the reason and code
        // to Telegram users.
        $message = preg_replace(
            '~\s*(?:For\s+(?:more\s+)?details(?:,?\s*(?:please\s*)?see)?|See\s+(?:details|documentation)(?:\s+at)?)\s*:?\s*https?://\S+.*$~iu',
            '',
            $message
        );
        $message = preg_replace('~https?://\S+~iu', '', $message);
        $message = preg_replace(
            '~\s*(?:For\s+(?:more\s+)?details(?:,?\s*(?:please\s*)?see)?|See\s+(?:details|documentation)(?:\s+at)?)\s*:?\s*$~iu',
            '',
            $message
        );
        $message = trim(preg_replace('/\s{2,}/u', ' ', $message), " \t\n\r\0\x0B:-");

        if ($code !== '' && $message !== '') {
            return $code . ': ' . $message;
        }

        return $code !== '' ? $code : ($message !== '' ? $message : 'Unknown API error');
    }

    private static function sanitizeForLog(array $data): array
    {
        array_walk_recursive($data, static function (&$value): void {
            if (is_string($value) && str_starts_with($value, 'data:image/')) {
                $value = '[Base64 image removed]';
            }
        });
        return $data;
    }

    private static function formatLinks(string $text): string
    {
        return preg_replace('/\[([^\]]+)\]\((https?:\/\/[^\s\)]+)\)/', '<a href="$2">$1</a>', $text);
    }

    private static function log($data): void
    {
        $filename = \kirde\KobametalBot\Helpers\RuntimeConfig::path('logs',__DIR__.'/logs') . '/qwenLog_' . date('Y-m') . '.txt';
        $text = is_array($data) ? print_r($data, true) : (string)$data;
        file_put_contents($filename, Helpers\RuntimeConfig::logRecord($text), FILE_APPEND | LOCK_EX);
    }
}
