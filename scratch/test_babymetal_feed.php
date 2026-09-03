<?php

declare(strict_types=1);

use kirde\KobametalBot\BabymetalFeed;

require __DIR__ . '/../BabymetalFeed.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$assert(!BabymetalFeed::isRelevantVideo('Damage Crown (Remastered) / For Fans of BABYMETAL', 'ViktorMusic'), 'ViktorMusic must be excluded');
$assert(BabymetalFeed::isRelevantVideo('BABYMETAL live at Summer Sonic 2026', 'Fan Channel'), 'current relevant video must pass');
$assert(!BabymetalFeed::isRelevantVideo('BABYMETAL reaction', 'Fan Channel'), 'reaction must be excluded');
$assert(!BabymetalFeed::isRelevantVideo('BABYMETAL live 2025', 'Fan Channel'), 'old video must be excluded');

$item = ['source' => 'YouTube', 'author' => 'Author', 'title' => 'BABYMETAL Test'];
$assert(BabymetalFeed::stableItemKey($item) === sha1('youtube|author|babymetal test'), 'legacy fallback key compatibility failed');
$video = $item + ['id' => 'youtube:abc123'];
$assert(BabymetalFeed::stableItemKey($video) === sha1('youtube|youtube:abc123'), 'YouTube ID key failed');
$formatted = BabymetalFeed::formatItem($item + ['text' => 'Different text', 'url' => 'https://example.com/?a=1&b=2']);
$assert(str_contains($formatted, '<b>BABYMETAL Test</b>'), 'title formatting failed');
$assert(str_contains($formatted, 'a=1&amp;b=2'), 'URL escaping failed');

$apiItems = BabymetalFeed::parseYouTubeApiItems([
    'items' => [
        [
            'id' => ['videoId' => 'short123'],
            'snippet' => [
                'title' => 'BABYMETAL backstage short',
                'channelTitle' => 'Fan Channel',
                'publishedAt' => '2026-09-03T08:00:00Z',
                'thumbnails' => [
                    'default' => ['url' => 'https://img.example/default.jpg'],
                    'high' => ['url' => 'https://img.example/high.jpg'],
                ],
            ],
        ],
        [
            'id' => ['videoId' => 'reaction123'],
            'snippet' => [
                'title' => 'BABYMETAL reaction',
                'channelTitle' => 'Reaction Channel',
            ],
        ],
    ],
]);
$assert(count($apiItems) === 1, 'YouTube API relevance filtering failed');
$assert($apiItems[0]['id'] === 'youtube:short123', 'YouTube API ID normalization failed');
$assert($apiItems[0]['image'] === 'https://img.example/high.jpg', 'YouTube API thumbnail selection failed');
$assert($apiItems[0]['window'] === 'api_last_week', 'YouTube API source metadata failed');

$source = (string)file_get_contents(__DIR__ . '/../BabymetalFeed.php');
$assert(str_contains($source, "'videoDuration' => 'short'"), 'YouTube API search must include short videos');
$assert(str_contains($source, "'X-Goog-Api-Key: ' . \$key"), 'YouTube API key must be sent in a header');
$assert(!str_contains($source, "'key' => \$key"), 'YouTube API key must not be placed in the URL');
$assert(str_contains($source, 'YOUTUBE_API_INTERVAL_SECONDS = 1800'), 'YouTube API interval must be 30 minutes');
$assert(
    BabymetalFeed::youtubeApiPublishedAfterTimestamp(100000, 0) === 78400,
    'Initial YouTube API lookup must be limited to six hours'
);
$assert(
    BabymetalFeed::youtubeApiPublishedAfterTimestamp(100000, 99000) === 98700,
    'Incremental YouTube API lookup must overlap the last successful poll'
);
$assert(
    BabymetalFeed::youtubeApiPublishedAfterTimestamp(1000000, 1) === 395200,
    'YouTube API outage recovery must be bounded to one week'
);

fwrite(STDOUT, "babymetal_feed_tests=ok\n");
