<?php

declare(strict_types=1);

use kirde\KobametalBot\BabymetalFeed;

require __DIR__ . '/../BabymetalFeed.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$officialId = 'UC' . str_repeat('Aa', 11);
$officialIds = [$officialId, 'UC' . str_repeat('Bb', 11)];
$feed = [
    'terms' => ['BABYMETAL', 'METALVERSE'],
    'excluded_channels' => ['viktormusic'],
    'excluded_video_terms' => ['reaction', '2025'],
    'priority_channel_ids' => $officialIds,
];

$assert(!BabymetalFeed::isRelevantVideo('Damage Crown (Remastered) / For Fans of BABYMETAL', 'ViktorMusic', $feed), 'ViktorMusic must be excluded');
$assert(BabymetalFeed::isRelevantVideo('BABYMETAL live at Summer Sonic 2026', 'Fan Channel', $feed), 'current relevant video must pass');
$assert(!BabymetalFeed::isRelevantVideo('BABYMETAL reaction', 'Fan Channel', $feed), 'reaction must be excluded');
$assert(!BabymetalFeed::isRelevantVideo('BABYMETAL live 2025', 'Fan Channel', $feed), 'old video must be excluded');

$item = ['source' => 'YouTube', 'author' => 'Author', 'title' => 'BABYMETAL Test'];
$assert(BabymetalFeed::stableItemKey($item) === sha1('youtube|author|babymetal test'), 'legacy fallback key compatibility failed');
$video = $item + ['id' => 'youtube:abc123'];
$assert(BabymetalFeed::stableItemKey($video) === sha1('youtube|youtube:abc123'), 'YouTube ID key failed');
$formatted = BabymetalFeed::formatItem($item + ['text' => 'Different text', 'url' => 'https://example.com/?a=1&b=2']);
$assert(str_contains($formatted, '<b>BABYMETAL Test</b>'), 'title formatting failed');
$assert(str_contains($formatted, 'a=1&amp;b=2'), 'URL escaping failed');

$article = 'https://example.test/a%2Bb?x=c%26d&token=a+b%3D';
$parameter = new ReflectionMethod(BabymetalFeed::class, 'queryParameter');
foreach (['url', 'uddg'] as $name) {
    $wrapper = 'https://example.test/redirect?src=feed&amp;' . $name . '=' . rawurlencode($article);
    $assert($parameter->invoke(null, $wrapper, $name) === $article, 'Redirect must preserve the encoded target URL');
    $assert($parameter->invoke(null, '?' . $name . '[]=bad', $name) === null, 'A list is not a redirect URL');
}

$entityFormatted = BabymetalFeed::formatItem([
    'source' => 'YouTube',
    'author' => 'Creator &amp; Guest',
    'title' => 'We&apos;re back &amp; watching &#34;&lt;BABYMETAL&gt;&#34;',
    'text' => 'We&apos;re back &amp; watching &#34;&lt;BABYMETAL&gt;&#34;',
    'url' => 'https://example.com/video',
]);
$assert(str_contains($entityFormatted, "We're back &amp; watching"), 'HTML entities must decode exactly once before Telegram text escaping.');
$assert(!str_contains($entityFormatted, '&apos;') && !str_contains($entityFormatted, '&amp;apos;'), 'Apostrophes must remain literal in Telegram text nodes.');
$assert(str_contains($entityFormatted, '"&lt;BABYMETAL&gt;"'), 'Decoded title HTML must remain escaped while quotes stay literal in text nodes.');
$assert(str_contains($entityFormatted, 'Creator &amp; Guest'), 'Author entities must normalize safely.');

$authorFormatted = BabymetalFeed::formatItem([
    'source' => 'YouTube',
    'author' => 'Andy&apos;s music room',
    'title' => 'Babymetal 2026',
    'text' => '',
    'url' => 'https://example.com/?q="x"&a=1',
]);
$assert(str_contains($authorFormatted, "Andy's music room"), 'Author apostrophe entities must render as literal apostrophes.');
$assert(!str_contains($authorFormatted, '&apos;'), 'Author must not contain Telegram-unsupported &apos;.');
$assert(str_contains($authorFormatted, 'href="https://example.com/?q=&quot;x&quot;&amp;a=1"'), 'Link attributes must escape quotes and ampersands independently.');
$assert(
    BabymetalFeed::stableItemKey([
        'source' => 'Web', 'title' => 'We&apos;re BABYMETAL', 'author' => 'A',
    ]) === BabymetalFeed::stableItemKey([
        'source' => 'Web', 'title' => "We're BABYMETAL", 'author' => 'A',
    ]),
    'Entity and decoded titles must share a stable key.'
);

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
], $feed);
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
            'channelId' => $officialId,
        ],
    ]],
], $feed);
$assert(
    ($priorityItems[0]['priority'] ?? '') === 'priority',
    '@metalverseworld (channelTitle METALVERSE) must be a priority mention'
);
$unofficialId = 'UC' . str_repeat('Cc', 11);
$assert($priorityItems[0]['channel_id'] === $officialId, 'API must preserve channel identity');
foreach (['METALVERSE', 'BABYMETAL', 'BABYMETAL Official', 'BABYKLOK', 'Electric Callboy', 'summer sonic', 'Loudwire', 'Kerrang!', 'Rock Sound'] as $copiedName) {
    foreach ([$unofficialId, ''] as $channelId) {
        $parsed = BabymetalFeed::parseYouTubeApiItems(['items' => [[
            'id' => ['videoId' => 'aGkqS6t1G7Y'],
            'snippet' => [
                'title' => 'METALVERSE - ELEMENTO 1 (MEIMETAL)',
                'channelTitle' => $copiedName,
                'channelId' => $channelId,
            ],
        ]]], $feed);
        $assert(count($parsed) === 1, 'Relevant unofficial videos must remain in the feed');
        $assert($parsed[0]['priority'] === '', 'Copied names or missing IDs must not grant API priority');
        $assert(!str_contains(BabymetalFeed::formatItem($parsed[0]), 'Priority mention'), 'False priority must not reach Telegram formatting');
    }
}
foreach ($officialIds as $channelId) {
    $parsed = BabymetalFeed::parseYouTubeApiItems(['items' => [[
        'id' => ['videoId' => 'official123'],
        'snippet' => ['title' => 'BABYMETAL live 2026', 'channelTitle' => 'Renamed official channel', 'channelId' => $channelId],
    ]]], $feed);
    $assert($parsed[0]['priority'] === 'priority', 'Official API channel must retain priority after renaming');
    $assert(str_contains(BabymetalFeed::formatItem($parsed[0]), 'Priority mention'), 'Official priority must be rendered');
}
$renderer = [
    'videoId' => 'aGkqS6t1G7Y',
    'title' => ['runs' => [['text' => 'METALVERSE - ELEMENTO 1 (MEIMETAL)']]],
    'ownerText' => ['runs' => [[
        'text' => 'METALVERSE',
        'navigationEndpoint' => ['browseEndpoint' => ['browseId' => $unofficialId]],
    ]]],
];
$parsed = BabymetalFeed::parseYouTubeSearchVideo($renderer, 'last_24h', 'metalverse', $feed);
$assert($parsed['priority'] === '' && $parsed['channel_id'] === $unofficialId, 'Copied search author must not grant priority');
foreach (['ownerText', 'longBylineText', 'shortBylineText'] as $field) {
    foreach ($officialIds as $channelId) {
        $officialRenderer = $renderer;
        unset($officialRenderer['ownerText']['runs'][0]['navigationEndpoint']);
        $officialRenderer[$field]['runs'][0]['navigationEndpoint']['browseEndpoint']['browseId'] = $channelId;
        $parsed = BabymetalFeed::parseYouTubeSearchVideo($officialRenderer, 'last_24h', 'metalverse', $feed);
        $assert($parsed['priority'] === 'priority' && $parsed['channel_id'] === $channelId, 'Search must read identity from all author bylines');
    }
}
unset($renderer['ownerText']['runs'][0]['navigationEndpoint']);
$renderer['navigationEndpoint']['browseEndpoint']['browseId'] = $officialId;
$renderer['ownerText']['runs'][0]['navigationEndpoint']['browseEndpoint']['canonicalBaseUrl'] = '/@metalverseworld';
$parsed = BabymetalFeed::parseYouTubeSearchVideo($renderer, 'last_24h', 'metalverse', $feed);
$assert($parsed['priority'] === '', 'Video endpoints and handles must not replace missing author IDs');
$renderer['ownerText']['runs'][0]['navigationEndpoint']['browseEndpoint']['browseId'] = strtolower($officialId);
$parsed = BabymetalFeed::parseYouTubeSearchVideo($renderer, 'last_24h', 'metalverse', $feed);
$assert($parsed['priority'] === '', 'Channel IDs are case-sensitive');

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
$assert(BabymetalFeed::youtubeApiPublishedAfterTimestamp(0) === 0, 'Timestamp helper compatibility failed');
$assert(
    BabymetalFeed::youtubeApiPublishedAfterTimestamp(99000) === 98700,
    'Incremental YouTube API lookup must overlap the last successful poll'
);
$assert(
    BabymetalFeed::youtubeApiQuotaDate(strtotime('2026-09-03T06:00:00Z')) === '2026-09-02',
    'YouTube quota date must reset at Pacific midnight'
);
$assert(!str_contains($source, "'pageToken'"), 'Historical YouTube API pagination must stay disabled');
$assert(str_contains($source, 'YOUTUBE_API_DAILY_CALL_BUDGET = 80'), 'YouTube API must retain a daily safety margin');
$assert(str_contains($source, 'TELEGRAM_SEND_INTERVAL_MICROSECONDS = 1100000'), 'Telegram sends must be paced');

$state = [
    'quota_date' => '2026-09-03',
    'calls_used' => 2,
    'last_success_at' => 123456,
    'backfill_started_at' => 123000,
    'backfill_pending' => ['items' => [$apiItems[0]], 'next_page_token' => 'next-page'],
    'backfill_next_page_token' => 'old-page',
    'backfill_complete_at' => 123400,
];
$assert(BabymetalFeed::discardYouTubeApiBackfillState($state), 'Legacy backfill state must be discarded');
$assert($state === [
    'quota_date' => '2026-09-03',
    'calls_used' => 2,
    'last_success_at' => 123456,
], 'Discarding backfill state must preserve incremental and quota state');
$assert(!BabymetalFeed::discardYouTubeApiBackfillState($state), 'Backfill cleanup must be idempotent');

fwrite(STDOUT, "babymetal_feed_tests=ok\n");
