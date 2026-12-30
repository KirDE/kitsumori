<?php

namespace kirde\KobametalBot;
require_once __DIR__.'/Helpers/RuntimeConfig.php';

use kirde\KobametalBot\Helpers\AiUsage;

use kirde\KobametalBot\Helpers\StringsHelper;



class Gemini
{
    public const CURRENT_MODEL = 'gemini-4-carbon';
    public const IMAGE_MODEL = 'gemini-nano-banana-3';
    public const MAX_OUTPUT_TOKENS = 10000;
    private static $apiKey = '';
    private static $apiBase = 'https://generativelanguage.googleapis.com/v1beta/models';

    public function __construct()
    {
        require_once __DIR__.'/Helpers/RuntimeConfig.php';
        $config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
        if (isset($config['geminiApiKey'])) {
            self::$apiKey = $config['geminiApiKey'];
        }
    }

    public static function query($prompt, $fixedPrompt = '', $model = self::CURRENT_MODEL)
    {
        // Use streaming endpoint per provided scheme
        $url = self::modelUrl($model, 'streamGenerateContent');

        $data = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => (string)$prompt]
                    ]
                ]
            ],
        ];

        // Keep optional system instruction support for backward-compat
        if (!empty($fixedPrompt)) {
            $data['system_instruction'] = [
                'role' => 'system',
                'parts' => [ ['text' => (string)$fixedPrompt] ]
            ];
        }

        self::log(self::sanitizeForLog($data));

        // Call streaming API
        $responseText = static::callStream($url, $data, $model);
        if (is_array($responseText) && isset($responseText['error'])) {
            $error = is_string($responseText['error']) ? $responseText['error'] : json_encode($responseText['error'], JSON_UNESCAPED_SLASHES);
            return 'API Error: ' . $error;
        }

        // Try to parse SSE stream for text
        $text = self::extractTextFromStream($responseText);
        if ($text !== '') {
            return $text;
        }

        // Fallback: try to parse as non-stream JSON
        if (StringsHelper::isJson($responseText)) {
            $json = json_decode($responseText, true);
            if (!empty($json['error'])) {
                $error = !empty($json['error']['message']) ? $json['error']['message'] : (is_string($json['error']) ? $json['error'] : json_encode($json['error'], JSON_UNESCAPED_SLASHES));
                return 'API Error: ' . $error;
            }
            return self::extractText($json);
        }

        // If nothing extracted, return generic error
        return 'No response';
    }

    public static function uploadImage($image, $prompt = '', $fixedPrompt = '', $model = self::CURRENT_MODEL)
    {
        return self::uploadMedia($image, 'image/jpeg', 'telegram-image.jpg', $prompt, $fixedPrompt, $model);
    }

    public static function uploadMedia($image, string $mimeType, string $fileName, $prompt = '', $fixedPrompt = '', $model = self::CURRENT_MODEL)
    {
        $url = self::modelUrl($model, 'generateContent');

        $parts = [];
        if (!empty($fixedPrompt)) {
            $parts[] = ['text' => (string)$fixedPrompt];
        }
        if (!empty($prompt)) {
            $parts[] = ['text' => (string)$prompt];
        }
        $parts[] = [
            'inline_data' => [
                'mime_type' => $mimeType,
                'data' => base64_encode($image)
            ]
        ];

        $data = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => $parts
                ]
            ],
            'generationConfig' => [
                'maxOutputTokens' => self::MAX_OUTPUT_TOKENS
            ]
        ];

        self::log(self::sanitizeForLog($data));
        $response = static::call($url, $data, $model);

        if (isset($response['error'])) {
            $error = isset($response['error']['message']) ? $response['error']['message'] : (is_string($response['error']) ? $response['error'] : json_encode($response['error'], JSON_UNESCAPED_SLASHES));
            return 'API Error: ' . $error;
        }

        return self::extractText($response);
    }

    public static function imageEdit($images, $prompt = '')
    {
        $model = self::IMAGE_MODEL;
        $url = self::$apiBase . '/' . rawurlencode($model) . ':generateContent';

        $prompt = empty($prompt) ? 'Adjust the lighting and contrast in this image.' : $prompt;
        // Always force the model to output an image, even if the prompt seems like a text (e.g. translation) task.
        $prompt = "Strictly output an edited visual image. " . $prompt;

        $images = is_array($images) ? $images : [$images];
        $parts = [[ 'text' => $prompt ]];
        foreach ($images as $image) {
            $mimeType = substr((string)$image, 0, 4) === "\x89PNG" ? 'image/png' : 'image/jpeg';
            $parts[] = [ 'inline_data' => [
                'mime_type' => $mimeType,
                'data' => base64_encode((string)$image)
            ]];
        }

        $data = [
            'contents' => [
                [
                    'parts' => $parts
                ]
            ],
            'generationConfig' => [
                'responseModalities' => ['IMAGE']
            ]
        ];

        self::log(self::sanitizeForLog($data));

        $retryCount = 0;
        $maxRetries = 5;

        do {
            $response = static::callWithApiKeyHeader($url, $data, $model);

            if (isset($response['error'])) {
                $msg = isset($response['error']['message']) ? $response['error']['message'] : (is_string($response['error']) ? $response['error'] : json_encode($response['error'], JSON_UNESCAPED_SLASHES));
                if (stripos($msg, 'Internal error encountered') !== false || stripos($msg, 'Internal Error Encountered') !== false) {
                    $retryCount++;
                    if ($retryCount < $maxRetries) {
                        sleep(1);
                        continue;
                    }
                }
                return ['error' => self::removeUrlsFromText($msg)];
            }
            break; 
        } while ($retryCount < $maxRetries);

        if (isset($response['promptFeedback']['blockReason'])) {
            $reason = $response['promptFeedback']['blockReason'];
            return ['error' => "Запрос заблокирован фильтром безопасности (Причина: $reason)."];
        }

        if (isset($response['candidates']) && is_array($response['candidates'])) {
            foreach ($response['candidates'] as $cand) {
                if (!empty($cand['finishMessage']) && is_string($cand['finishMessage'])) {
                    return ['error' => self::removeUrlsFromText($cand['finishMessage'])];
                }
            }
        }
        if (isset($response[0]['candidates']) && is_array($response[0]['candidates'])) {
            foreach ($response[0]['candidates'] as $cand) {
                if (!empty($cand['finishMessage']) && is_string($cand['finishMessage'])) {
                    return ['error' => self::removeUrlsFromText($cand['finishMessage'])];
                }
            }
        }

        $base64 = self::extractImageBase64($response);
        if ($base64) {
            return ['data' => $base64];
        }

        if (isset($response['data']) && is_string($response['data'])) {
            return ['data' => $response['data']];
        }
        if (isset($response[0]['data']) && is_string($response[0]['data'])) {
            return ['data' => $response[0]['data']];
        }

        $textResponse = self::extractText($response);
        if ($textResponse !== '') {
            return ['error' => 'No image data, model replied: ' . mb_strimwidth($textResponse, 0, 500, "...")];
        }

        return ['error' => 'No image data in response'];
    }

    // Image generation using generateContent with x-goog-api-key header per Google's example
    public static function imageCreate($prompt = '')
    {
        $model = self::IMAGE_MODEL;
        // Per example, use full URL and send API key via header, not as query param
        $url = self::$apiBase . '/' . rawurlencode($model) . ':generateContent';

        $prompt = empty($prompt) ? 'Illustrate a peaceful landscape at sunrise.' : $prompt;

        // Minimal payload as in the example
        $data = [
            'contents' => [
                [
                    'parts' => [ [ 'text' => $prompt ] ]
                ]
            ],
            'generationConfig' => [
                'responseModalities' => ['IMAGE']
            ]
        ];

        self::log(self::sanitizeForLog($data));

        $retryCount = 0;
        $maxRetries = 5;
        $authError = false;

        do {
            $authError = false;
            $response = static::callWithApiKeyHeader($url, $data, $model);

            if (isset($response['error'])) {
                $msg = isset($response['error']['message']) ? $response['error']['message'] : (is_string($response['error']) ? $response['error'] : json_encode($response['error'], JSON_UNESCAPED_SLASHES));
                
                // Check if it's the specific "Internal error encountered." message
                if (stripos($msg, 'Internal error encountered') !== false || stripos($msg, 'Internal Error Encountered') !== false) {
                    $authError = true;
                    $retryCount++;
                    if ($retryCount < $maxRetries) {
                        sleep(1); // Wait a bit before retrying
                        continue;
                    }
                }

                $msg = self::removeUrlsFromText($msg);
                return ['error' => $msg];
            }
            break; 
        } while ($retryCount < $maxRetries);

        if (isset($response['promptFeedback']['blockReason'])) {
            $reason = $response['promptFeedback']['blockReason'];
            return ['error' => "Запрос заблокирован фильтром безопасности (Причина: $reason)."];
        }

        // If the model reports a finishMessage inside candidates (e.g., finishReason IMAGE_OTHER),
        // surface that to the user as an error message.
        if (isset($response['candidates']) && is_array($response['candidates'])) {
            foreach ($response['candidates'] as $cand) {
                if (!empty($cand['finishMessage']) && is_string($cand['finishMessage'])) {
                    return ['error' => self::removeUrlsFromText($cand['finishMessage'])];
                }
            }
        }
        // Also handle case where response may be wrapped in an array
        if (isset($response[0]['candidates']) && is_array($response[0]['candidates'])) {
            foreach ($response[0]['candidates'] as $cand) {
                if (!empty($cand['finishMessage']) && is_string($cand['finishMessage'])) {
                    return ['error' => self::removeUrlsFromText($cand['finishMessage'])];
                }
            }
        }

        // Preferred extraction via candidates parts
        $base64 = self::extractImageBase64($response);
        if ($base64) {
            return ['data' => $base64];
        }

        // Some responses may surface image as top-level data
        if (isset($response['data']) && is_string($response['data'])) {
            return ['data' => $response['data']];
        }
        if (isset($response[0]['data']) && is_string($response[0]['data'])) {
            return ['data' => $response[0]['data']];
        }

        $textResponse = self::extractText($response);
        if ($textResponse !== '') {
            return ['error' => 'No image data, model replied: ' . mb_strimwidth($textResponse, 0, 500, "...")];
        }

        return ['error' => 'No image data in response'];
    }

    // Remove any URLs from human-facing error messages (including markdown links)
    private static function removeUrlsFromText($text) {
        if (!is_string($text) || $text === '') return $text;
        // 1) Replace markdown links [title](http://...) -> title
        $text = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/i', '$1', $text);
        // 2) Remove bare URLs
        $text = preg_replace('/\bhttps?:\/\/\S+/i', '', $text);
        // 3) Collapse multiple spaces created by removals
        $text = preg_replace('/\s{2,}/', ' ', $text);
        return trim($text);
    }

    private static function modelUrl($model, $method)
    {
        // e.g., https://generativelanguage.googleapis.com/v1beta/models/gemini-1.5-flash:generateContent?key=API_KEY
        $model = trim($model);
        return self::$apiBase . '/' . rawurlencode($model) . ':' . $method . '?key=' . urlencode(self::$apiKey);
    }

    private static function call($url, $data, string $model = self::CURRENT_MODEL)
    {
        $headers = [
            'Content-Type: application/json'
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 90);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = AiUsage::request(
            trim($model), static fn() => curl_exec($ch), static fn() => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE)
        );

        if ($response === false) {
            $err = 'Error: ' . curl_error($ch);
            curl_close($ch);
            self::log(json_encode($err));
            return ['error' => $err];
        }

        curl_close($ch);

        if (StringsHelper::isJson($response)) {
            $decoded = json_decode($response, true);
            self::log(json_encode(self::sanitizeForLog($decoded)));
            return $decoded;
        } else {
            self::log($response);
            return ['error' => $response];
        }
    }

    // Non-stream call that authenticates using x-goog-api-key header (no ?key in URL)
    private static function callWithApiKeyHeader($url, $data, string $model = self::IMAGE_MODEL)
    {
        $headers = [
            'Content-Type: application/json',
            'x-goog-api-key: ' . self::$apiKey,
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 300);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = AiUsage::request(
            trim($model), static fn() => curl_exec($ch), static fn() => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE)
        );
        if ($response === false) {
            $err = 'Error: ' . curl_error($ch);
            curl_close($ch);
            self::log($err);
            return ['error' => $err];
        }
        curl_close($ch);

        if (StringsHelper::isJson($response)) {
            $decoded = json_decode($response, true);
            self::log(json_encode(self::sanitizeForLog($decoded)));
            return $decoded;
        }

        self::log($response);
        return ['error' => $response];
    }

    // Streaming call for image generation (SSE)
    private static function callStream($url, $data, string $model = self::CURRENT_MODEL)
    {
        $headers = [
            'Content-Type: application/json',
            'Accept: text/event-stream'
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);

        $response = AiUsage::request(
            trim($model), static fn() => curl_exec($ch), static fn() => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE)
        );
        if ($response === false) {
            $err = 'Error: ' . curl_error($ch);
            curl_close($ch);
            self::log($err);
            return ['error' => $err];
        }
        curl_close($ch);
        
        // Log trimmed response without large data
        // If it's a JSON array (sometimes happens with streamGenerateContent), sanitize it
        if (StringsHelper::isJson($response)) {
            $decoded = json_decode($response, true);
            self::log('[JSON Stream] ' . json_encode(self::sanitizeForLog($decoded)));
        } else {
            $preview = substr($response, 0, 5000);
            // If it looks like it contains base64/long data, maybe more aggressive truncation?
            // For now, keep the 5000 char preview but mention length.
            self::log('[SSE length=' . strlen($response) . '] ' . $preview);
        }
        
        return $response;
    }

    private static function extractText($response)
    {
        // Accepts either a single response object or an array of chunk objects
        // and concatenates all text parts in order.

        $accumulateFromCandidates = function ($candContainer) {
            $out = '';
            if (!isset($candContainer['candidates'])) {
                return $out;
            }
            // Iterate candidates in order (usually only index 0 is populated)
            foreach ($candContainer['candidates'] as $cand) {
                if (!isset($cand['content']['parts']) || !is_array($cand['content']['parts'])) continue;
                foreach ($cand['content']['parts'] as $p) {
                    if (isset($p['text'])) {
                        $out .= $p['text'];
                    }
                }
            }
            return $out;
        };

        $out = '';
        // Case 1: streaming returned an array of JSON objects
        if (is_array($response) && array_keys($response) === range(0, count($response) - 1)) {
            foreach ($response as $chunk) {
                if (!is_array($chunk)) continue;
                $out .= $accumulateFromCandidates($chunk);
            }
            return $out;
        }

        // Case 2: single JSON object with candidates
        if (is_array($response)) {
            return $accumulateFromCandidates($response);
        }

        return '';
    }

    // Extract image base64 out of JSON candidate structure
    private static function extractImageBase64($json)
    {
        if (empty($json)) {
            return '';
        }

        // Sometimes response is a wrapper with candidates
        $cands = [];
        if (isset($json['candidates'])) {
            $cands = $json['candidates'];
        } elseif (isset($json[0]['candidates'])) {
            $cands = $json[0]['candidates'];
        }
        foreach ($cands as $cand) {
            if (!isset($cand['content']['parts'])) continue;
            foreach ($cand['content']['parts'] as $part) {
                // camelCase inlineData format (as in the issue example)
                if (isset($part['inlineData']['data']) && isset($part['inlineData']['mimeType']) && strpos($part['inlineData']['mimeType'], 'image/') === 0) {
                    return $part['inlineData']['data'];
                }
                // inline_data format
                if (isset($part['inline_data']['data']) && isset($part['inline_data']['mime_type']) && strpos($part['inline_data']['mime_type'], 'image/') === 0) {
                    return $part['inline_data']['data'];
                }
                // possible modelMedia/media variant
                if (isset($part['modelMedia']['media']['data']) && isset($part['modelMedia']['media']['mimeType']) && strpos($part['modelMedia']['media']['mimeType'], 'image/') === 0) {
                    return $part['modelMedia']['media']['data'];
                }
                if (isset($part['media']['data']) && isset($part['media']['mimeType']) && strpos($part['media']['mimeType'], 'image/') === 0) {
                    return $part['media']['data'];
                }
            }
        }
        return '';
    }

    // Parse Server-Sent Events text and extract first image base64
    private static function extractImageFromStream($sseText)
    {
        if (!is_string($sseText) || $sseText === '') return '';
        $base64 = '';
        $lines = preg_split("/(\r?\n)/", $sseText);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || stripos($line, 'event:') === 0) {
                continue;
            }
            if (stripos($line, 'data:') === 0) {
                $payload = trim(substr($line, 5));
                if ($payload === '[DONE]') {
                    break;
                }
                if (StringsHelper::isJson($payload)) {
                    $json = json_decode($payload, true);
                    $maybe = self::extractImageBase64($json);
                    if ($maybe) {
                        $base64 = $maybe;
                        break;
                    }
                }
            }
        }
        return $base64;
    }

    // Parse Server-Sent Events text and concatenate textual outputs
    private static function extractTextFromStream($sseText)
    {
        if (!is_string($sseText) || $sseText === '') return '';

        // Some deployments of streamGenerateContent may return a single JSON array
        // instead of text/event-stream. Handle that here.
        if (StringsHelper::isJson($sseText)) {
            $json = json_decode($sseText, true);
            $txt = self::extractText($json);
            if ($txt !== '') return $txt;
        }

        $acc = '';
        $lines = preg_split("/(\r?\n)/", $sseText);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || stripos($line, 'event:') === 0) {
                continue;
            }
            if (stripos($line, 'data:') === 0) {
                $payload = trim(substr($line, 5));
                if ($payload === '[DONE]') {
                    break;
                }
                if (StringsHelper::isJson($payload)) {
                    $json = json_decode($payload, true);
                    // Reuse extractText over each JSON chunk; append
                    $chunk = self::extractText($json);
                    if (!empty($chunk)) {
                        $acc .= $chunk;
                    }
                }
            }
        }
        return $acc;
    }

    private static function sanitizeForLog($data)
    {
        if (!is_array($data)) {
            return $data;
        }

        foreach ($data as $key => &$value) {
            if (is_array($value)) {
                $value = self::sanitizeForLog($value);
            } elseif ($key === 'data' && is_string($value) && strlen($value) > 100) {
                // If it's a 'data' field and it's long, it's likely base64
                if (isset($data['mimeType']) || isset($data['mime_type']) || isset($data['mime-type'])) {
                    $value = '[base64 omitted]';
                }
            } elseif ($key === 'thoughtSignature' && is_string($value)) {
                $value = '[signature omitted]';
            }
        }
        return $data;
    }

    private static function log($array)
    {
        $filename = \kirde\KobametalBot\Helpers\RuntimeConfig::path('logs',__DIR__.'/logs') . '/geminiLog_' . date('Y-m') . '.txt';
        $text = is_array($array) ? print_r($array, true) : $array;
        $log = Helpers\RuntimeConfig::logRecord($text);
        file_put_contents($filename, $log, FILE_APPEND | LOCK_EX);
    }
}
