<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Read one already redacted entry. A preview never consults other events or follows URLs. */
final class LogPreview
{
    private const MAX_BYTES = 8 * 1024 * 1024;
    private const MAX_FIELDS = 32_000;
    private const TEXT_LIMIT = 2_000;
    private const PROVIDERS = ['gptLog' => 'ChatGPT', 'geminiLog' => 'Gemini', 'qwenLog' => 'Qwen',
        'spotifyLog' => 'Spotify', 'instaLog' => 'Media'];

    public static function summarize(string $type, string $content): array
    {
        $provider = self::PROVIDERS[$type] ?? null;
        if ($provider === null || strlen($content) > self::MAX_BYTES) {
            return [];
        }
        $data = self::read($content);
        if (!$data) {
            $line = self::text($content, self::TEXT_LIMIT);
            if (!preg_match('~^(?:curl\b|(?:API )?error\b|raw/unexpected response|bad gateway|connection timed out)~i', $line)) {
                return [];
            }
            $data = ['error' => $line];
        }
        return match ($type) {
            'instaLog' => self::post($data),
            'spotifyLog' => self::spotify($data),
            default => self::conversation($provider, $data),
        };
    }

    private static function read(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            return [];
        }
        $content = trim($content);
        if (preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d;/', $content)) {
            $content = ltrim(substr($content, 20));
        }
        if (str_starts_with($content, 'Array')) {
            if (substr_count($content, "\n") > self::MAX_FIELDS) {
                return [];
            }
            $lines = explode("\n", str_replace("\r\n", "\n", $content));
            $index = 2;
            return trim($lines[1] ?? '') === '(' ? self::printed($lines, $index, 0) : [];
        }
        // A short JSON document full of tiny objects can allocate much more than
        // its on-disk size. Check its shape before allocating any PHP arrays.
        $markers = 0;
        foreach (['{', '[', ':', ','] as $marker) {
            $markers += substr_count($content, $marker);
            if ($markers > self::MAX_FIELDS) {
                return [];
            }
        }
        if (str_starts_with($content, '[JSON Stream]')) {
            $content = ltrim(substr($content, strlen('[JSON Stream]')));
        }
        if (str_starts_with($content, '[SSE length=') || str_starts_with($content, 'data:')) {
            // Gemini records only the start of an SSE stream. Keep complete frames.
            $chunks = [];
            foreach (explode("\n", substr($content, 0, 65_536)) as $line) {
                if (preg_match('/^(?:\[SSE length=\d+\]\s*)?data:\s*(\{.*})\s*$/', $line, $match)) {
                    $chunk = json_decode($match[1], true, 40, JSON_BIGINT_AS_STRING);
                    if (is_array($chunk)) { $chunks[] = $chunk; }
                }
            }
            return $chunks;
        }
        // The provider can nest auxiliary author data much deeper than the
        // media list. Match the JSON depth accepted by the log redactor.
        $value = json_decode($content, true, 512, JSON_BIGINT_AS_STRING);
        return is_array($value) ? $value : [];
    }

    /** print_r indents nested arrays by eight spaces. Preserve multiline scalar values. */
    private static function printed(array $lines, int &$index, int $depth): array
    {
        $pad = str_repeat(' ', $depth * 8);
        $prefix = $pad . '    [';
        $fields = [];
        $key = null;
        while (isset($lines[$index])) {
            $line = $lines[$index++];
            if ($line === $pad . ')') { break; }
            if (str_starts_with($line, $prefix) && ($pos = strpos($line, '] => ')) !== false) {
                $key = substr($line, strlen($prefix), $pos - strlen($prefix));
                $value = substr($line, $pos + 5);
                if ($value === 'Array' && ($lines[$index] ?? '') === $pad . '        (') {
                    if ($depth >= 40) { $index = count($lines); break; }
                    $index++;
                    $fields[$key] = self::printed($lines, $index, $depth + 1);
                    $key = null;
                } else {
                    $fields[$key] = $value;
                }
            } elseif ($key !== null) {
                $fields[$key] .= "\n" . $line;
            }
        }
        return $fields;
    }

    private static function text(mixed $value, int $limit = 140): string
    {
        if (!is_scalar($value)) { return ''; }
        $text = trim(mb_scrub(substr((string)$value, 0, 4 * ($limit + 1)), 'UTF-8'));
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text)) { return ''; }
        $text = preg_replace('~data:[^,\s]{0,128};base64,[a-z0-9+/_=-]*~i', '[attachment]', $text) ?? '';
        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit - 1) . '…' : $text;
    }

    private static function fields(array $fields, int $limit = 140): array
    {
        return array_filter(array_map(static fn($v) => self::text($v, $limit), $fields),
            static fn($v) => $v !== '');
    }

    private static function error(array $data): string
    {
        $error = $data['error'] ?? $data['transport_error'] ?? null;
        if (is_array($error)) { $error = $error['message'] ?? $error['code'] ?? ''; }
        $failed = (array_key_exists('success', $data) && !$data['success'])
            || ($data['status'] ?? '') === 'failed' || ($data['http_status'] ?? 200) >= 400;
        if (!$error && ($failed || isset($data['code'], $data['message']))) {
            $error = $data['message'] ?? $data['error_code'] ?? 'Request failed';
        }
        return self::text($error, self::TEXT_LIMIT);
    }

    private static function spotify(array $data): array
    {
        require_once __DIR__.'/SpotifyLog.php';
        $track = is_array($data['data'] ?? null) ? $data['data'] : $data;
        $fields = SpotifyLog::track($track);
        $http = is_numeric($data['http_status'] ?? null) ? (int)$data['http_status'] : null;
        $hasResult = array_key_exists('success', $data);
        $failed = ($hasResult && !(int)$data['success']) || ($http !== null && ($http < 200 || $http >= 300))
            || in_array($data['status'] ?? null, ['failed', 'error'], true);
        $available = $data['download_available'] ?? (isset($track['downloadLink']) ? !empty($track['downloadLink']) : null);
        $message = self::text($data['message'] ?? $data['error_message'] ?? $track['message'] ?? '');
        $error = $data['error'] ?? null;
        if (is_array($error)) { $error = $error['message'] ?? $error['code'] ?? null; }
        if ($error) {
            $failed = true;
            $message = self::text($error) ?: $message;
        }

        // Old logs may only contain success and HTTP status. They cannot prove an upload.
        $outcome = match (true) {
            $failed => 'Lookup failed',
            $available === false => 'Download link unavailable',
            $available === true => 'Download link available',
            $hasResult || $fields => 'Lookup succeeded',
            default => 'Lookup status',
        };
        $badge = $failed ? 'error' : ($available === false ? 'warning' : ($hasResult || $fields ? 'success' : 'info'));
        $id = $track['id'] ?? '';
        if (is_string($data['track_url'] ?? null) &&
            preg_match('~^https://open\.spotify\.com/track/([a-zA-Z0-9]+)$~D', $data['track_url'], $match)) {
            $id = $match[1];
        } elseif (!is_string($id) || !preg_match('/^[a-zA-Z0-9]{22}$/D', $id)) {
            $id = '';
        }
        $details = self::fields([
            'Bot'=>$data['bot_name'] ?? null, 'Artist'=>$fields['artists'] ?? null,
            'Song'=>$fields['title'] ?? null, 'Album'=>$fields['album'] ?? null,
            'Track ID'=>$id, 'HTTP'=>$http, 'Status'=>$data['status'] ?? null,
        ]);
        $label = implode(' — ', array_intersect_key($details, array_flip(['Artist', 'Song'])));
        $summary = array_filter([$details['Album'] ?? '', $label ? $outcome : '',
            $http === null ? '' : ($http ? 'HTTP '.$http : 'No HTTP response')]);
        if ($failed && $message === '') {
            $message = match ($http) {
                0 => 'No response from provider',
                401, 403 => 'Provider denied access',
                404 => 'Track not found',
                429 => 'Provider rate limit reached',
                default => $http >= 500 ? 'Provider service error' : 'No error details were recorded.',
            };
        }
        if (!$message && !$fields && !$id) {
            $preview = ['Archive'=>'Track details were not recorded for this lookup.'];
        } else {
            $preview = [$failed ? 'Error' : 'Result'=>$message ?: $outcome];
        }
        return [
            'title'=>'Spotify · '.($label ?: $outcome),
            'subtitle'=>implode(' · ', $summary),
            'badge'=>$badge, 'details'=>$details, 'preview'=>$preview,
        ];
    }

    /** Read only visible text parts. Do not copy inline files, tool arguments or reasoning. */
    private static function parts(mixed $parts): string
    {
        if (is_string($parts)) { return $parts; }
        if (!is_array($parts)) { return ''; }
        $text = '';
        foreach (array_is_list($parts) ? $parts : [$parts] as $part) {
            if (is_array($part)) {
                if (!empty($part['thought']) || !in_array($part['type'] ?? 'text',
                    ['text', 'input_text', 'output_text', 'refusal'], true)) { continue; }
                $part = $part['text'] ?? $part['refusal'] ?? null;
            }
            if (!is_string($part)) { continue; }
            $text .= ($text !== '' ? "\n" : '') . $part;
        }
        return $text;
    }

    /** The engine appends the /q or /c question after potentially lengthy history. */
    private static function question(string $prompt): string
    {
        $marker = '] — current message:';
        if (($pos = strrpos($prompt, $marker)) !== false && str_contains($prompt, 'Current user [')) {
            return substr($prompt, $pos + strlen($marker));
        }
        if (($pos = strpos($prompt, 'Current user metadata: ')) !== false && ($end = strpos($prompt, "\n", $pos)) !== false) {
            $prompt = ltrim(substr($prompt, $end + 1));
            if (str_starts_with($prompt, 'Context:') && ($query = strrpos($prompt, "\nQuery:")) !== false) {
                return substr($prompt, $query + 7);
            }
        }
        if (str_starts_with($prompt, 'System: ') && ($pos = strpos($prompt, "\nUser: ")) !== false) {
            return substr($prompt, $pos + 7);
        }
        return $prompt;
    }

    private static function conversation(string $provider, array $data): array
    {
        $question = $answer = $tool = '';
        if (array_is_list($data)) {
            // Only join fragments from one recorded stream, never consecutive log entries.
            foreach ($data as $chunk) {
                if (!is_array($chunk)) { continue; }
                if (isset($chunk['error'])) { $data = $chunk; break; }
                $parts = $chunk['candidates'][0]['content']['parts'] ?? $chunk['choices'][0]['delta']['content'] ?? null;
                if ($parts === null) { continue; }
                $answer .= self::parts($parts);
                $data = $chunk;
                if (strlen($answer) > self::TEXT_LIMIT * 4) { break; }
            }
        }
        $input = $data['messages'] ?? $data['input']['messages'] ?? $data['input'] ?? $data['contents'] ?? null;
        if (is_array($input)) {
            foreach (array_is_list($input) ? $input : [$input] as $message) {
                if (!is_array($message)) { continue; }
                $role = $message['role'] ?? (isset($message['parts']) ? 'user' : '');
                $parts = $message['content'] ?? $message['parts'] ?? $message;
                if ($role === 'user' || ($message['type'] ?? '') === 'input_text') {
                    // A previous assistant turn is history, not the answer to this question.
                    $question = self::parts($parts);
                    $answer = '';
                } elseif ($role === 'assistant' || $role === 'model') {
                    $answer = self::parts($parts);
                }
            }
        } else {
            $question = self::parts($input ?? $data['prompt'] ?? null);
        }
        $question = self::question($question);
        $output = $data['output'] ?? [];
        $choice = $data['choices'][0] ?? $output['choices'][0] ?? [];
        $candidate = $data['candidates'][0] ?? [];
        $reply = $data['output_text'] ?? $choice['message']['content'] ?? $choice['text']
            ?? $candidate['content']['parts'] ?? $output['text'] ?? null;
        if ($answer === '' && $reply !== null) { $answer = self::parts($reply); }
        if (is_array($output) && array_is_list($output)) {
            foreach ($output as $item) {
                if (!is_array($item)) { continue; }
                $kind = $item['type'] ?? '';
                if (in_array($kind, ['function_call', 'web_search_call'], true)) {
                    $tool = $item['name'] ?? $kind;
                } elseif ($kind === 'message' || ($item['role'] ?? '') === 'assistant' || $kind === 'output_text') {
                    $answer = self::parts($item['content'] ?? $item) ?: $answer;
                }
            }
        }
        // Structured /q replies contain memory bookkeeping alongside the visible answer.
        if (str_contains($answer, '"reply"') && str_starts_with(ltrim($answer), '{')) {
            $structured = self::read($answer);
            if (is_string($structured['reply'] ?? null)) { $answer = $structured['reply']; }
        }
        $error = self::error($data) ?: self::text($data['promptFeedback']['blockReason'] ?? '');
        $image = isset($data['data'][0]['b64_json']) || isset($data['data'][0]['url'])
            || isset($choice['message']['content'][0]['image']) || isset($candidate['content']['parts'][0]['inlineData']);
        $response = $answer !== '' || $image || isset($data['output']) || !empty($candidate) || !empty($choice);
        $metrics = $data['history_tools'] ?? [];
        if (!$error && !$response && !$metrics && $question === '' && $input === null) { return []; }
        $phase = $error ? 'Error' : ($metrics ? 'History tools' : ($response ? ($image ? 'Image response' : 'Response') : 'Request'));
        $usage = $data['usage'] ?? $data['usageMetadata'] ?? $metrics['usage'] ?? [];
        $details = self::fields([
            'Model' => $data['model'] ?? $data['modelVersion'] ?? null,
            'Status' => $data['status'] ?? $choice['finish_reason'] ?? $candidate['finishReason'] ?? $metrics['stop_reason'] ?? null,
            'Error code' => $data['error']['code'] ?? $data['code'] ?? null,
            'Input tokens' => $usage['input_tokens'] ?? $usage['prompt_tokens'] ?? $usage['promptTokenCount'] ?? null,
            'Output tokens' => $usage['output_tokens'] ?? $usage['completion_tokens'] ?? $usage['candidatesTokenCount'] ?? null,
            'Total tokens' => $usage['total_tokens'] ?? $usage['totalTokenCount'] ?? null,
            'Tool' => $tool, 'Tool calls' => $metrics['tool_calls'] ?? null, 'Rounds' => $metrics['rounds'] ?? null,
        ]);
        $preview = self::fields(['Question' => $question, 'Answer' => $answer, 'Error' => $error], self::TEXT_LIMIT);
        return [
            'title' => $provider . ' · ' . $phase . (isset($details['Model']) ? ' · ' . $details['Model'] : ''),
            'subtitle' => self::text($preview['Error'] ?? $preview['Answer'] ?? $preview['Question'] ?? $details['Status'] ?? $tool),
            'badge' => $error ? 'error' : (($data['status'] ?? '') === 'incomplete' ? 'warning' : ($response ? 'success' : 'info')),
            'details' => $details, 'preview' => $preview,
        ];
    }

    private static function post(array $data): array
    {
        $post = is_array($data['data'] ?? null) ? $data['data'] + $data : $data;
        $meta = $post['metadata'] ?? [];
        $author = $meta['author'] ?? $meta['owner'] ?? $meta['channel'] ?? $post['author'] ?? $post['user'] ?? null;
        if (is_array($author)) { $author = $author['username'] ?? $author['name'] ?? $author['title'] ?? null; }
        $extra = $meta['additionalData'] ?? [];
        $author = self::text($author ?? $post['username'] ?? $meta['username'] ?? $extra['username'] ?? $extra['author'] ?? '');
        $caption = $meta['title'] ?? $meta['caption'] ?? $post['caption']['text'] ?? $post['caption'] ?? $post['title'] ?? '';
        $items = $post['contents'] ?? $post['items'] ?? null;
        $counts = [];
        foreach (is_array($items) ? $items : [$post] as $item) {
            foreach (['images' => 'Photos', 'videos' => 'Videos', 'audios' => 'Audio tracks',
                'renderableVideos' => 'Renders', 'links' => 'Links'] as $field => $label) {
                if (!empty($item[$field]) && is_array($item[$field])) {
                    $counts[$label] = ($counts[$label] ?? 0) + count($item[$field]);
                }
            }
        }
        $error = self::error($data);
        if ($error === '' && !$counts && !$items && !empty($data['message'])) {
            $error = self::text($data['message'], self::TEXT_LIMIT);
        }
        $details = self::fields([
            'Author' => $author, 'Platform' => $meta['platform'] ?? $post['platform'] ?? null,
            'Post ID' => $extra['pk'] ?? $extra['id'] ?? $meta['id'] ?? $post['id'] ?? $post['shortcode'] ?? null,
            'Type' => $meta['post']['type'] ?? $meta['type'] ?? $post['type'] ?? null,
            'Duration' => $meta['duration'] ?? $extra['duration'] ?? $post['duration'] ?? null,
            'Items' => is_array($items) ? count($items) : null,
            'Error code' => $data['error']['code'] ?? $data['error_code'] ?? null,
        ] + $counts);
        $preview = self::fields(['Caption' => $caption, 'Error' => $error], self::TEXT_LIMIT);
        if (!$details && !$preview && !isset($data['success'])) { return []; }
        $summary = array_map(static fn($field, $n) => "$field $n", array_keys($counts), $counts);
        return [
            'title' => 'Media' . ($error ? ' error' : '') . ($author ? ' · ' . $author : ''),
            'subtitle' => self::text($error ?: (implode(' · ', $summary) ?: $caption)),
            'badge' => $error ? 'error' : ($counts || !empty($data['success']) ? 'success' : 'info'),
            'details' => $details, 'preview' => $preview,
        ];
    }

    /** @return list<array{label:string,links:list<array{label:string,url:string}>}> */
    public static function media(string $content): array
    {
        $data = self::read($content);
        $groups = [];
        self::links($data, $groups, 'Post', 'Link', '', true);
        // Keep auxiliary links after the formats, regardless of provider field order.
        $post = $groups['Post'] ?? [];
        unset($groups['Post']);
        $result = [];
        foreach ($groups as $label => $links) {
            $result[] = ['label' => $label, 'links' => $links];
        }
        if ($post) {
            $result[] = ['label' => 'Post', 'links' => $post];
        }
        return $result;
    }

    /** Keep every provider variant, including covers, HLS and unsupported codecs. */
    private static function links(array $node, array &$groups, string $group, string $kind, string $format,
        bool $postRoot = false): void
    {
        if (!array_is_list($node)) {
            $format = self::format($node) ?: $format;
        }
        foreach ($node as $key => $value) {
            $field = strtolower((string)$key);
            $label = match ($field) {
                'image', 'images', 'photo', 'photos', 'image_url', 'imageurl' => 'Photo',
                'thumbnail', 'thumbnails', 'thumbnailurl', 'cover', 'coverurl' => 'Cover',
                'video', 'videos', 'video_url', 'videourl' => 'Video',
                'audio', 'audios', 'audio_url', 'audiourl' => 'Audio',
                'renderablevideos', 'renderconfig', 'executionurl', 'execution_url' => 'Render',
                'ssestatusurl', 'sse_status_url', 'statusurl' => 'SSE status',
                'src_url', 'sourceurl', 'posturl', 'originalurl' => 'Source',
                'hls', 'hlsurl' => 'HLS',
                'dash', 'dashurl' => 'DASH',
                default => $kind,
            };
            if (is_array($value)) {
                // Nested author and player objects may have their own "items" or "images".
                if ($postRoot && in_array($field, ['contents', 'items', 'slides', 'carousel_media'], true)) {
                    foreach (array_values($value) as $position => $item) {
                        self::links(is_array($item) ? $item : [$item], $groups, 'Item ' . ($position + 1), $label, '');
                    }
                } elseif ($postRoot && in_array($field, ['links', 'images'], true)) {
                    // Legacy downloader dumps flatten the carousel into separate lists.
                    foreach ($value as $position => $variant) {
                        $slide = $variant['slide'] ?? ($field === 'images' ? ($node['image_slides'][$position] ?? $position) : 0);
                        $number = is_numeric($slide) ? (int)$slide + 1 : 1;
                        self::links(is_array($variant) ? $variant : [$variant], $groups, 'Item ' . $number, $label, '');
                    }
                } else {
                    self::links($value, $groups, $group, $label, $format, $postRoot && $field === 'data');
                }
            } elseif (is_string($value) && preg_match('~^https?://[^\s\x00-\x1f\x7f<>"\\\\]+$~iD', $value)
                && parse_url($value, PHP_URL_HOST)) {
                if ($label === 'Link') { $label .= ' · '.parse_url($value, PHP_URL_HOST); }
                $groups[$group][] = ['label' => $label . ($format !== '' ? ' · ' . $format : ''), 'url' => $value];
            }
        }
    }

    private static function format(array $item): string
    {
        $meta = is_array($item['metadata'] ?? null) ? $item['metadata'] + $item : $item;
        $width = self::text($meta['width'] ?? '', 8);
        $height = self::text($meta['height'] ?? '', 8);
        $size = $meta['content_length'] ?? $meta['contentLength'] ?? $meta['filesize'] ?? $meta['fileSize'] ?? $meta['size'] ?? null;
        if (is_numeric($size)) {
            $size = $size < 1024 ? $size . ' B' : ($size < 1048576 ? round($size / 1024, 1) . ' KiB' : round($size / 1048576, 1) . ' MiB');
        }
        $codecs = $meta['codecs'] ?? $meta['codec'] ?? null;
        if (is_array($codecs)) { $codecs = implode(', ', self::fields(array_slice($codecs, 0, 4), 30)); }
        $audio = $meta['has_audio'] ?? $meta['hasAudio'] ?? null;
        $fields = self::fields([
            $item['label'] ?? $meta['quality_label'] ?? $meta['quality'] ?? null,
            $width && $height ? $width . '×' . $height : ($height ? $height . 'p' : ($meta['resolution'] ?? null)),
            is_numeric($meta['fps'] ?? null) && $meta['fps'] > 0 ? $meta['fps'].' fps' : null,
            $meta['mime_type'] ?? $meta['mimeType'] ?? $meta['format'] ?? $meta['extension'] ?? null,
            $codecs, $size,
            isset($meta['bitrate']) && is_numeric($meta['bitrate']) ? round($meta['bitrate'] / 1000, 1) . ' kbps' : null,
            $audio === null ? null : ($audio ? 'with audio' : 'silent'),
            is_numeric($meta['audio_channels'] ?? null) && $meta['audio_channels'] > 0 ? $meta['audio_channels'].' ch' : null,
            $meta['language'] ?? null, $meta['audio_track']['name'] ?? $meta['audio_track']['id'] ?? null,
            !empty($meta['is_original']) ? 'original' : null,
            !empty($meta['is_auto_dubbed']) ? 'auto-dubbed' : (!empty($meta['is_dubbed']) ? 'dubbed' : null),
            !empty($meta['is_descriptive']) ? 'descriptive' : null,
        ], 64);
        return implode(' · ', array_unique($fields));
    }
}
