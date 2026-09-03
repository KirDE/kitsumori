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
$assert(
    $apiItems[0]['url'] === 'https://youtu.be/short123',
    'YouTube API items must use the verified youtu.be app-link domain'
);
$assert($apiItems[0]['image'] === 'https://img.example/high.jpg', 'YouTube API thumbnail selection failed');
$assert($apiItems[0]['window'] === 'api_incremental', 'YouTube API source metadata failed');
$priorityItems = BabymetalFeed::parseYouTubeApiItems([
    'items' => [[
        'id' => ['videoId' => 'priority123'],
        'snippet' => [
            'title' => 'METALVERSE new performance',
            // The channel handle is @metalverseworld, but YouTube returns the
            // display title METALVERSE in search results and feeds.
            'channelTitle' => 'METALVERSE',
        ],
    ]],
]);
$assert(
    ($priorityItems[0]['priority'] ?? '') === 'priority',
    '@metalverseworld (channelTitle METALVERSE) must be a priority mention'
);
$legacyPendingItems = BabymetalFeed::normalizeYouTubeApiItemUrls([[
    'id' => 'youtube:legacy123',
    'url' => 'https://www.youtube.com/watch?v=legacy123',
]]);
$assert(
    $legacyPendingItems[0]['url'] === 'https://youtu.be/legacy123',
    'Persisted API queue URLs must migrate to the youtu.be app-link domain'
);

$source = (string)file_get_contents(__DIR__ . '/../BabymetalFeed.php');
$assert(str_contains($source, "'videoDuration' => 'short'"), 'YouTube API search must include short videos');
$assert(str_contains($source, "'X-Goog-Api-Key: ' . \$key"), 'YouTube API key must be sent in a header');
$assert(!str_contains($source, "'key' => \$key"), 'YouTube API key must not be placed in the URL');
$assert(str_contains($source, 'YOUTUBE_API_INTERVAL_SECONDS = 1800'), 'YouTube API interval must be 30 minutes');
$assert(
    BabymetalFeed::youtubeApiPublishedAfterTimestamp(0) === 0,
    'Initial YouTube API lookup must not impose a time boundary'
);
$assert(
    BabymetalFeed::youtubeApiPublishedAfterTimestamp(99000) === 98700,
    'Incremental YouTube API lookup must overlap the last successful poll'
);
$assert(
    BabymetalFeed::youtubeApiBackfillFitsBudget(30, 49),
    'Historical paging must use quota that is not needed by regular polls'
);
$assert(
    !BabymetalFeed::youtubeApiBackfillFitsBudget(31, 49),
    'Historical paging must preserve the regular-poll quota reserve'
);
$assert(
    BabymetalFeed::youtubeApiQuotaDate(strtotime('2026-09-03T06:00:00Z')) === '2026-09-02',
    'YouTube quota date must reset at Pacific midnight'
);
$assert(
    BabymetalFeed::youtubeApiRemainingRegularCalls(strtotime('2026-09-03T19:00:00Z')) === 24,
    'Quota planning must reserve all half-hour polls until Pacific midnight'
);

$assert(str_contains($source, "'pageToken'"), 'Historical YouTube API lookup must support pagination');
$assert(str_contains($source, 'backfill_pending'), 'Historical pages must survive posting failures');
$assert(str_contains($source, 'YOUTUBE_API_DAILY_CALL_BUDGET = 80'), 'YouTube API must retain a daily safety margin');
$assert(str_contains($source, 'YOUTUBE_API_BACKFILL_ITEMS_PER_RUN = 5'), 'Historical delivery must be rate-limited per run');
$assert(str_contains($source, 'TELEGRAM_SEND_INTERVAL_MICROSECONDS = 1100000'), 'Telegram sends must be paced');

$reflection = new ReflectionClass(BabymetalFeed::class);
$feed = $reflection->newInstanceWithoutConstructor();
$statePath = sys_get_temp_dir() . '/kobametal-youtube-state-' . bin2hex(random_bytes(6)) . '.json';
$reflection->getProperty('config')->setValue($feed, ['babymetalYouTubeApiState' => $statePath]);
$state = ['quota_date' => '2026-09-03', 'calls_used' => 2];
$stage = $reflection->getMethod('stageYouTubeApiBackfillPage');
$secondApiItem = $apiItems[0];
$secondApiItem['id'] = 'youtube:short456';
$arguments = [&$state, ['nextPageToken' => 'next-page'], [$apiItems[0], $secondApiItem], 123456];
$stage->invokeArgs($feed, $arguments);
$save = $reflection->getMethod('saveYouTubeApiState');
$save->invoke($feed, $statePath, $state);
$persisted = json_decode((string)file_get_contents($statePath), true);
$assert(
    ($persisted['backfill_pending']['next_page_token'] ?? '') === 'next-page',
    'Fetched historical page must remain pending before delivery acknowledgement'
);
$reflection->getProperty('youtubeBackfillPendingReadyToAck')->setValue($feed, true);
$reflection->getProperty('youtubeBackfillPendingBatchSize')->setValue($feed, 1);
$reflection->getMethod('ackYouTubeApiBackfill')->invoke($feed);
$persisted = json_decode((string)file_get_contents($statePath), true);
$assert(
    count($persisted['backfill_pending']['items'] ?? []) === 1,
    'Partial historical delivery must retain the unprocessed page remainder'
);
$assert(
    !isset($persisted['backfill_next_page_token']),
    'Continuation token must not advance while a page still has pending items'
);
$reflection->getProperty('youtubeBackfillPendingReadyToAck')->setValue($feed, true);
$reflection->getProperty('youtubeBackfillPendingBatchSize')->setValue($feed, 1);
$reflection->getMethod('ackYouTubeApiBackfill')->invoke($feed);
$persisted = json_decode((string)file_get_contents($statePath), true);
$assert(!isset($persisted['backfill_pending']), 'Acknowledged historical page must clear pending data');
$assert(
    ($persisted['backfill_next_page_token'] ?? '') === 'next-page',
    'Acknowledged historical page must persist the continuation token'
);
@unlink($statePath);

fwrite(STDOUT, "babymetal_feed_tests=ok\n");
