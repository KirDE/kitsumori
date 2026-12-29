<?php

declare(strict_types=1);

use kirde\KobametalBot\BabymetalFeed;

require_once dirname(__DIR__) . '/vendor/autoload.php';

function checkFeed(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

final class FixtureFeedDb extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $query), $options);
    }
}

$db = new FixtureFeedDb('sqlite::memory:');
$db->exec('CREATE TABLE bot_babymetal_feed_seen (bot_name TEXT, dedupe_key TEXT, PRIMARY KEY (bot_name, dedupe_key))');
$path = tempnam(sys_get_temp_dir(), 'fixture-feed-');
$previous = time() - 7200;
file_put_contents($path, json_encode(['last_success_at' => $previous]));
$state = static fn() => json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$config = [
    '_platformVersion' => 2, 'botName' => 'Fixture', 'botApiToken' => 'fixture',
    'babymetalFeedChatId' => -11, 'babymetalYouTubeApiState' => $path, 'youtubeApiKey' => 'fixture',
    'profiles' => ['default' => ['modules' => [], 'features' => [], 'feed' => [
        'terms' => ['Example'], 'search_queries' => ['Example live'], 'excluded_channels' => ['Blocked'],
    ]]],
];
$pages = 0;
$rejectSend = true;
$delivered = [];
$headlines = [];
$transport = static function (string $url, ?array $payload) use (
    &$pages, &$rejectSend, &$delivered, &$headlines, $previous, $state
): string {
    $host = parse_url($url, PHP_URL_HOST);
    if ($host === 'www.googleapis.com') {
        return json_encode(['items' => [[
            'id' => ['videoId' => 'fixture'],
            'snippet' => ['title' => 'Example API item', 'channelTitle' => 'Uploader'],
        ], [
            'id' => ['videoId' => 'discarded'],
            'snippet' => ['title' => 'Example skipped', 'channelTitle' => 'Blocked'],
        ]]]);
    }
    if ($host === 'www.youtube.com') {
        $pages++;
        if ($pages % 2) { throw new RuntimeException('HTTP 429'); }
        return 'var ytInitialData = ' . json_encode(['videoRenderer' => [
            'videoId' => 'other', 'title' => ['runs' => [['text' => 'Example page item']]],
        ]]);
    }
    if ($host === 'news.google.com') {
        $items = array_map(fn($title) => "<item><title>{$title}</title><link>https://example.test/</link></item>", $headlines);
        return '<rss><channel>' . implode('', $items) . '</channel></rss>';
    }
    if ($host === 'www.bing.com') { return '<rss/>'; }
    if ($host === 'duckduckgo.com') { return '<html></html>'; }
    checkFeed(($payload['chat_id'] ?? null) === '-11', 'Unexpected destination');
    checkFeed($state()['last_success_at'] === $previous, 'Cursor moved before delivery');
    if ($rejectSend) { return '{"ok":false}'; }
    $delivered[] = $payload['text'];
    return '{"ok":true}';
};

try {
    $empty = $config;
    unset($empty['profiles']['default']['feed']);
    try {
        new BabymetalFeed($empty, $path, $db, $transport);
        throw new RuntimeException('Feed ran without a theme');
    } catch (InvalidArgumentException) {}

    $custom = [
        'terms' => ['Example'],
        'video_title_pattern' => '/\bEx\s*ample\b|例/iu',
        'excluded_video_pattern' => '/demo\s*\|/iu',
        'excluded_video_terms' => ['blocked'],
        'relevant_channels' => ['Trusted'],
    ];
    checkFeed(BabymetalFeed::isRelevantVideo('Ex ample', 'User', $custom)
        && BabymetalFeed::isRelevantVideo('新しい例', 'User', $custom)
        && !BabymetalFeed::isRelevantVideo('Examples', 'User', $custom), 'Imported title rules');
    checkFeed(BabymetalFeed::isRelevantVideo('Announcement', 'Trusted', $custom)
        && !BabymetalFeed::isRelevantVideo('Demo | Example', 'Trusted', $custom)
        && !BabymetalFeed::isRelevantVideo('Example Blocked', 'User', $custom), 'Imported exclusions and channel policy');
    $invalid = $config;
    $invalid['profiles']['default']['feed']['video_title_pattern'] = '/[/';
    try {
        new BabymetalFeed($invalid, $path, $db, $transport);
        throw new RuntimeException('Invalid expression accepted');
    } catch (InvalidArgumentException) {}
    checkFeed(!$pages && $state()['last_success_at'] === $previous, 'Invalid configuration must not fetch or advance');

    $job = new BabymetalFeed($config, $path, $db, $transport);
    checkFeed($job->run(true)['candidates'] === 2 && $pages === 2, 'A failed page must not lose API or later page results');
    checkFeed($state()['calls_used'] === 1 && $state()['last_success_at'] === $previous, 'Dry run must only charge quota');
    try {
        $job->run();
        throw new RuntimeException('Expected Telegram fixture failure');
    } catch (RuntimeException $error) {
        checkFeed(str_contains($error->getMessage(), 'sendMessage failed'), 'Unexpected transport failure');
    }
    checkFeed($state()['last_success_at'] === $previous && $state()['calls_used'] === 2, 'Failed delivery moved cursor');
    $db->exec("CREATE TRIGGER reject_insert BEFORE INSERT ON bot_babymetal_feed_seen BEGIN SELECT RAISE(FAIL,'fixture'); END");
    try {
        $job->run(false, true);
        throw new RuntimeException('Expected DB fixture failure');
    } catch (PDOException) {}
    checkFeed($state()['last_success_at'] === $previous && $state()['calls_used'] === 3, 'Failed prime moved cursor');
    $db->exec('DROP TRIGGER reject_insert');
    $rejectSend = false;
    checkFeed($job->run()['posted'] === 2 && count($delivered) === 2, 'Retry should deliver API and page items');
    checkFeed(str_contains(implode('', $delivered), 'Example API item'), 'Lost API result');
    $cursor = $state()['last_success_by_bot']['@Fixture'];
    checkFeed($cursor > $previous && $state()['calls_used'] === 4, 'Cursor must advance after persistence');
    $another = new BabymetalFeed(array_replace($config, ['botName' => 'Second']), $path, $db, $transport);
    checkFeed($another->run(false, true)['primed'] === 1, 'Another bot should prime its own seen keys');
    checkFeed($state()['last_success_by_bot']['@Fixture'] === $cursor && isset($state()['last_success_by_bot']['@Second']),
        'Cursors must be isolated under the shared quota');

    $key = static fn($title) => BabymetalFeed::stableItemKey(['source' => 'Google News', 'title' => $title]);
    $headlines = ['Example、新アルバムを発表', 'Example、東京ドーム公演決定'];
    checkFeed($key($headlines[0]) !== $key($headlines[1]), 'Distinct Japanese headlines collided');
    checkFeed($key('Привет １２') !== $key('Привет １３'), 'Unicode numbers dropped');
    checkFeed($key('Hello!  123') === sha1('google news|hello 123'), 'ASCII keys changed');
    $db->prepare('INSERT INTO bot_babymetal_feed_seen VALUES (?, ?)')->execute(['@Fixture', sha1('google news|example')]);
    checkFeed($job->run(false, true)['primed'] === 0, 'Legacy hash should cover existing headlines during migration');
    $headlines[] = 'Example、続報';
    checkFeed($job->run(false, true)['primed'] === 1, 'Old hash must not hide future headlines');
    checkFeed($job->run(true)['candidates'] === 0, 'Migrated headlines should stay deduplicated');
    $headlines = ['Next', 'Next、東京', 'Next、京都'];
    checkFeed($job->run(false, true)['primed'] === 3, 'Fresh Unicode headlines must remain distinct');
    $headlines[] = 'Next、長野';
    checkFeed($job->run(true)['candidates'] === 1, 'New ASCII key must not hide a later non-ASCII headline');
} finally {
    unlink($path);
}
echo "Feed delivery, quota and Unicode checks passed.\n";
