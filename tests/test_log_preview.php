<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\LogPreview;

require dirname(__DIR__) . '/Helpers/LogPreview.php';

function previewCheck(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

$json = static fn(array $record): string => json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$header = '2026-01-03 04:05:06;';
$question = "Вопрос о фото\nВторая строка";
$request = ['model' => 'example-model', 'messages' => [
    ['role' => 'system', 'content' => 'Internal instructions'],
    ['role' => 'user', 'content' => 'Previous question'],
    ['role' => 'assistant', 'content' => 'Earlier response'],
    ['role' => 'user', 'content' => [
        ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,abc123']],
        ['type' => 'text', 'text' => $question],
    ]],
]];
foreach ([$json($request), print_r($request, true), str_replace("\n", "\r\n", print_r($request, true))] as $entry) {
    $result = LogPreview::summarize('gptLog', $header . $entry);
    previewCheck($result['preview'] === ['Question' => $question] && $result['details']['Model'] === 'example-model'
        && str_contains($result['title'], 'Request') && !str_contains($json($result), 'abc123'),
        'Use the current user question, without earlier answers, system prompts or attachments');
}
$response = ['choices' => [['message' => ['role' => 'assistant', 'content' => 'A reply'], 'finish_reason' => 'stop']],
    'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 34]];
$result = LogPreview::summarize('gptLog', $header . $json($response));
previewCheck($result['preview'] === ['Answer' => 'A reply'] && str_contains($result['title'], 'Response')
    && $result['details']['Output tokens'] === '34', 'An independent reply cannot inherit the last question');
$result = LogPreview::summarize('gptLog', print_r([
    'input' => [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => "System: demo\nUser: $question"]]]],
    'output' => [
        ['type' => 'reasoning', 'text' => 'not part of answer'],
        ['type' => 'message', 'role' => 'assistant', 'content' => [
            ['type' => 'output_text', 'text' => 'Visible'], ['type' => 'output_text', 'text' => 'answer'],
        ]],
    ],
], true));
previewCheck($result['preview'] === ['Question' => $question, 'Answer' => "Visible\nanswer"],
    'Responses API uses typed input and output text from the same record');
$context = str_repeat("History before the request\n", 900);
foreach ([$context . "Current user [fixture] — current message:\n" . $question,
    "Current user metadata: {}\n\nContext:\n" . $context . "\n\nQuery:\n" . $question] as $input) {
    $requestBody = ['input' => [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $input]]]]];
    previewCheck(LogPreview::summarize('gptLog', print_r($requestBody, true))['preview'] === ['Question' => $question],
        'Extract the actual engine question before clipping long history');
}
$structured = $json(['reply' => str_repeat('Visible answer ', 900), 'memory_action' => 'none', 'memory' => 'internal']);
$result = LogPreview::summarize('gptLog', $json(['output_text' => $structured]));
previewCheck(str_starts_with($result['preview']['Answer'], 'Visible answer ') && !str_contains($json($result), 'memory_action'),
    'Only the assistant reply from an engine response with memory is visible');
previewCheck(LogPreview::summarize('gptLog', '{"error":{"code":"bad","message":"Retry"}}')['preview'] === ['Error' => 'Retry']
    && LogPreview::summarize('gptLog', 'CURL ERROR: timed out')['badge'] === 'error', 'Provider and transport failures');
$reply = LogPreview::summarize('gptLog', $json(['output_text' => str_repeat('пример ', 4000)]));
previewCheck(mb_strlen($reply['preview']['Answer']) === 2000 && str_ends_with($reply['preview']['Answer'], '…'),
    'Long Unicode text is previewed once with an explicit truncation mark');
$gemini = ['contents' => [['role' => 'user', 'parts' => [
    ['text' => 'Prompt'], ['inline_data' => ['data' => 'binary']],
]]]];
previewCheck(LogPreview::summarize('geminiLog', print_r($gemini, true))['preview'] === ['Question' => 'Prompt'],
    'Gemini ignores binary parts');
$chunk = static fn(string $text) => ['candidates' => [['content' => ['parts' => [
    ['thought' => true, 'text' => 'internal'], ['text' => $text],
]]]], 'modelVersion' => 'test-model'];
$stream = '[JSON Stream] ' . $json([$chunk('First '), $chunk('second')]);
$sse = '[SSE length=300] data: ' . $json($chunk('First ')) . "\n\ndata: " . $json($chunk('second')) . "\n\ndata: {";
foreach ([$stream, $sse] as $record) {
    $result = LogPreview::summarize('geminiLog', $record);
    previewCheck($result['preview'] === ['Answer' => 'First second'] && $result['details']['Model'] === 'test-model',
        'Join visible chunks within one stream and tolerate a final cut-off frame');
}
previewCheck(LogPreview::summarize('qwenLog', print_r(['input' => $request], true))['preview'] === ['Question' => $question]
    && LogPreview::summarize('qwenLog', print_r(['output' => $response], true))['preview'] === ['Answer' => 'A reply'],
    'Qwen supports nested requests and replies');
$track = LogPreview::summarize('spotifyLog', print_r(['data' => ['artist' => 'Group', 'title' => 'Song']], true));
$failure = LogPreview::summarize('spotifyLog', print_r(['success' => false, 'http_status' => 429], true));
previewCheck($track['details']['Song'] === 'Song' && $track['details']['Artist'] === 'Group'
    && $failure['badge'] === 'error' && $failure['details']['HTTP'] === '429', 'Spotify track and status-only logs');
$old = LogPreview::summarize('spotifyLog', print_r(['success'=>true, 'http_status'=>200], true));
previewCheck(isset($old['preview']['Archive']) && str_contains($old['title'], 'Lookup succeeded')
    && !isset($old['details']['Song']) && str_contains($failure['preview']['Error'], 'rate limit'),
    'Old Spotify records show the lookup outcome without inventing track or upload details');
$pending = LogPreview::summarize('spotifyLog', $json(['event'=>'spotify_track_lookup', 'success'=>true,
    'download_available'=>false, 'http_status'=>200, 'data'=>['title'=>'Pending', 'artists'=>['A', ['name'=>'B']]]]));
previewCheck($pending['badge'] === 'warning' && $pending['details']['Artist'] === 'A, B'
    && $pending['preview']['Result'] === 'Download link unavailable', 'A successful lookup can lack a download link');
$rejected = LogPreview::summarize('spotifyLog', $json(['success'=>false, 'http_status'=>200,
    'error'=>['message'=>'Not available here']]));
previewCheck($rejected['badge'] === 'error' && $rejected['preview']['Error'] === 'Not available here',
    'Show a Spotify provider failure even after a successful HTTP request');

$base = 'https://media.example.test/';
$render = ['executionUrl' => $base . 'start?sig=[redacted]&q=hd', 'sseStatusUrl' => $base . 'stream?fmt=a%2Bb'];
$body = [
    'metadata' => ['title' => 'Caption', 'author' => ['username' => 'fixture'], 'additionalData' => ['pk' => '18446744073709551615']],
    'contents' => [
        ['images' => [['url' => $base . 'small'], ['url' => $base . 'large', 'metadata' => ['width' => 900, 'height' => 1200]]]],
        ['videos' => [
            ['url' => $base . 'main', 'label' => '1080p', 'metadata' => [
                'width' => 1920, 'height' => 1080, 'has_audio' => false, 'codecs' => ['avc1'], 'content_length' => 2097152,
            ]],
            ['url' => 'http://example.test/stream.m3u8', 'metadata' => ['mime_type' => 'application/x-mpegURL']],
        ],
        'images' => [['url' => $base . 'cover']],
        'audios' => [['url' => $base . 'track', 'metadata' => ['bitrate' => 128000, 'language' => 'ja', 'is_original' => true]]],
        'renderableVideos' => [['label' => '720p', 'renderConfig' => $render]],
        'unknownVariant' => ['url' => $base . 'other', 'invalid' => ['javascript:void(0)', 'data:text/plain;base64,YQ==', '//bad']],
        ],
    ],
];
$post = LogPreview::summarize('instaLog', $json($body));
previewCheck($post['preview']['Caption'] === 'Caption' && $post['details']['Items'] === '2'
    && $post['details']['Author'] === 'fixture' && $post['details']['Post ID'] === '18446744073709551615',
    'Post and author metadata including exact IDs');
$groups = LogPreview::media($json($body));
previewCheck(array_column($groups, 'label') === ['Item 1', 'Item 2']
    && array_column($groups[0]['links'], 'url') === [$base . 'small', $base . 'large']
    && array_column($groups[1]['links'], 'url') === [$base . 'main', 'http://example.test/stream.m3u8', $base . 'cover',
        $base . 'track', ...array_values($render), $base . 'other'],
    'Every HTTP(S) variant, including covers, masked render and status URLs, stays on its own slide');
$labels = implode(' ', array_column($groups[1]['links'], 'label'));
foreach (['Video', '1080p', '1920×1080', 'silent', 'avc1', '2 MiB', '128 kbps', 'ja', 'original', 'Render', 'SSE status', '720p'] as $label) {
    previewCheck(str_contains($labels, $label), "Missing format metadata $label");
}
$legacy = LogPreview::media(print_r(['links' => [['slide' => 0, 'link' => $base . 'video', 'quality' => '720p']],
    'images' => [$base . 'photo'], 'image_slides' => [1]], true));
previewCheck(array_column($legacy, 'label') === ['Item 1', 'Item 2'], 'Preserve older flattened media groups');
$failure = LogPreview::summarize('instaLog', '{"error":{"code":"not_found","message":"Missing"}}');
previewCheck($failure['badge'] === 'error' && $failure['preview']['Error'] === 'Missing'
    && $failure['details']['Error code'] === 'not_found', 'Provider error details survive');
$body['metadata']['title'] = str_repeat('a', 1_500_000);
previewCheck(LogPreview::media($json($body)) === $groups, 'Large scalar values cannot hide later variants');
$nested = ['name'=>'fixture', 'items'=>[['url'=>$base.'profile']]];
for ($i=0; $i<70; $i++) { $nested = ['node'=>$nested]; }
$deep = [
    'error'=>null,
    'metadata'=>['title'=>'Deep media', 'author'=>$nested, 'additionalData'=>[
        'id'=>'example-video', 'author'=>'Sample author', 'duration'=>93,
    ]],
    'contents'=>[[
        'videos'=>[['url'=>$base.'stream', 'metadata'=>['quality_label'=>'720p','fps'=>60]]],
        'audios'=>[['url'=>$base.'music', 'metadata'=>['audio_channels'=>2, 'language'=>'ja']]],
        'renderableVideos'=>[['renderConfig'=>$render]],
    ]],
];
$details = LogPreview::summarize('instaLog', $json($deep))['details'] ?? [];
$deepGroups = LogPreview::media($json($deep));
previewCheck(array_column($deepGroups, 'label') === ['Item 1','Post']
    && $deepGroups[1]['links'][0]['url'] === $base.'profile', 'Author items are separate from media slides');
$variants = $deepGroups[0]['links'] ?? [];
previewCheck(count($variants) === 4 && array_column($variants, 'url') === [$base.'stream', $base.'music', ...array_values($render)],
    'Deep auxiliary metadata must not hide video, audio, render or SSE links');
previewCheck($details['Author'] === 'Sample author' && $details['Duration'] === '93' && $details['Post ID'] === 'example-video'
    && str_contains($variants[0]['label'], '720p') && str_contains($variants[0]['label'], '60 fps')
    && str_contains($variants[1]['label'], '2 ch'), 'Show downloader-specific metadata and distinct format labels');
$dense = '{"contents":[' . str_repeat('{},', 500_000) . '{}]}';
previewCheck(LogPreview::media($dense) === [] && LogPreview::summarize('instaLog', $dense) === [],
    'Avoid inflating a very large number of tiny objects');
previewCheck(LogPreview::summarize('gptLog', '{broken') === [] && LogPreview::summarize('other', $json($request)) === [],
    'Leave malformed and unknown entries alone');
echo "Log preview checks passed.\n";
