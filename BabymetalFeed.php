<?php

namespace kirde\KobametalBot;

use DOMDocument;
use DOMXPath;
use PDO;
use RuntimeException;
use kirde\KobametalBot\Helpers\PlatformDatabase;

final class BabymetalFeed
{
    private const YOUTUBE_API_INTERVAL_SECONDS = 1800;
    private const YOUTUBE_API_OVERLAP_SECONDS = 300;
    // The YouTube Data API currently grants search.list its own default bucket
    // of 100 calls/day. Keep 20 calls outside this collector's budget for
    // deployments, manual checks, and other consumers of the same project.
    private const YOUTUBE_API_DAILY_CALL_BUDGET = 80;
    private const TELEGRAM_SEND_INTERVAL_MICROSECONDS = 1100000;
    private const YOUTUBE_API_QUERY = 'BABYMETAL|METALVERSE';
    private const SEARCH_QUERIES = [
        'babymetal OR metalverse', 'babymetal live', 'babymetal 2026',
        'babymetal concert', 'babymetal fancam', 'babymetal festival', 'metalverse',
    ];
    private const SEARCH_FILTERS = [
        'last_24h' => 'CAISBAgCEAE%3D',
        'last_week' => 'CAISBAgDEAE%3D',
    ];
    // Verified channel identities, not copyable display names or handles.
    private const PRIORITY_YOUTUBE_CHANNEL_IDS = [
        'UC33_tIj4m1_XaqfFcomShvw', // @BABYMETAL
        'UCi_IEY4QfpmMktFk3IJVF1A', // @metalverseworld
        'UCAR30oDTNbJE-Zd2NDg1mTQ', // @ElectricCallboy
        'UCCNtZnq27w0vu9S81SZylFg', // @summersonic
        'UC8mnXeOlR9hC2w8aYqY9WNQ', // @LoudwireMusic
        'UCfWfdemygVrKmvlK50dvI1w', // @KERRANGofficial
        'UC0iEmhRCBESfvumW-LTzfpQ', // @rocksound
    ];
    private const RELEVANT_CHANNELS = ['babymetal', 'babymetal official', 'metalverse'];
    private const EXCLUDED_CHANNELS = ['viktormusic', 'jesse cochran aka el jesso'];
    private const BLOCKED_NEWS_AUTHORS = ['dork | down with boring', 'dork'];
    private const BLOCKED_WEB_DOMAINS = ['tiktok.com', 'www.tiktok.com', 'soundcloud.com'];
    private const VIDEO_TITLE_PATTERN = '/\b(babymetal|baby\s+metal|metalverse)\b|ベビーメタル/iu';
    private const EXCLUDED_VIDEO_PATTERN = '/(^|\s)🔴|live\s*\||reaction|reacts|reaktion|unboxing|live evolution|2013|2014|2018|2023|2024|2025/iu';
    private const BLOCKED_NEWS_TERMS = ['2024', '2025', 'dork'];
    private const BLOCKED_WEB_TERMS = ['dork', 'lyrics', 'chord', 'tab'];

    /** Export the running collector's search policy before switching to profile-driven feeds. */
    public static function legacyProfileSettings(): array
    {
        return [
            'terms' => explode('|', self::YOUTUBE_API_QUERY),
            'api_query' => self::YOUTUBE_API_QUERY,
            'query' => self::SEARCH_QUERIES[0],
            'search_queries' => self::SEARCH_QUERIES,
            'priority_channel_ids' => self::PRIORITY_YOUTUBE_CHANNEL_IDS,
            'relevant_channels' => self::RELEVANT_CHANNELS,
            'excluded_channels' => self::EXCLUDED_CHANNELS,
            'video_title_pattern' => self::VIDEO_TITLE_PATTERN,
            'excluded_video_pattern' => self::EXCLUDED_VIDEO_PATTERN,
            'excluded_news_authors' => self::BLOCKED_NEWS_AUTHORS,
            'excluded_news_terms' => self::BLOCKED_NEWS_TERMS,
            'excluded_web_domains' => self::BLOCKED_WEB_DOMAINS,
            'excluded_web_terms' => self::BLOCKED_WEB_TERMS,
        ];
    }

    private array $config;
    private string $legacyStatePath;
    private string $chatId;
    private string $telegramBase;
    private PDO $database;
    private string $seenTable;
    private string $storageBotName;
    private float $lastTelegramSendAt = 0.0;

    public function __construct(
        array $config,
        ?string $statePath = null,
        ?PDO $database = null,
        private readonly ?\Closure $transport = null,
    ) {
        $this->config = $config;
        $this->storageBotName=Helpers\RuntimeConfig::botName($config);
        $this->legacyStatePath = $statePath
            ?? (string)($config['babymetalFeedState'] ?? Helpers\RuntimeConfig::path('data',__DIR__.'/data') . '/babymetal-feed-state.json');
        $this->chatId = (string)($config['babymetalFeedChatId'] ?? '');
        if ($this->chatId==='') { throw new \InvalidArgumentException('Feed destination must be configured externally'); }
        // botHost is the public webhook URL in the existing configuration.
        // Outgoing calls use the same local Telegram Bot API endpoint as Bot.php.
        $host = rtrim((string)($config['botApiHost'] ?? 'http://127.0.0.1:8081'), '/');
        $token = (string)($config['botApiToken'] ?? '');
        if ($token === '') {
            throw new RuntimeException('botApiToken is missing');
        }
        $this->telegramBase = $host . '/bot' . $token;

        $prefix = (string)($config['dbPrefix'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
            throw new RuntimeException('Invalid database prefix');
        }
        $this->seenTable = '`' . $prefix . 'bot_babymetal_feed_seen`';
        $this->database = $database ?? PlatformDatabase::connect($config);
        $this->importLegacyState();
    }

    public function run(bool $dryRun = false, bool $prime = false): array
    {
        $this->log('run_start=1 dry_run=' . ($dryRun ? '1' : '0') . ' prime=' . ($prime ? '1' : '0'));
        $pendingApiProgress = null;
        $items = array_merge(
            $this->fetchYouTube(100, $pendingApiProgress),
            $this->collect('news', fn() => $this->fetchNews()),
            $this->collect('web', fn() => $this->fetchWeb()),
        );
        usort($items, fn(array $a, array $b) => $this->sortKey($a) <=> $this->sortKey($b));

        $previous = array_fill_keys($this->loadSeenKeys(), true);
        $seen = $previous;
        $posted = 0;
        $candidates = 0;
        $newKeys = [];
        foreach ($items as $item) {
            $key = self::stableItemKey($item);
            if (isset($seen[$key])) {
                continue;
            }
            $legacy = self::itemKey($item, true);
            // Old ASCII-only keys can describe multiple different titles. Migrate
            // the current batch once per collision, then compare Unicode keys only.
            $marker = 'unicode:' . $legacy;
            if ($legacy !== $key && isset($previous[$legacy]) && !isset($previous[$marker])) {
                $seen[$key] = true;
                $newKeys[] = $key;
                $newKeys[] = $marker;
                continue;
            }
            $seen[$key] = true;
            $candidates++;
            if ($dryRun) {
                continue;
            }
            // New ASCII news keys must never be treated as pre-upgrade keys.
            $keys = [$key];
            if ($legacy === $key && ($item['source'] !== 'YouTube' || empty($item['id']))) {
                $keys[] = $marker;
            }
            if (!$prime) {
                $this->waitForTelegramSendSlot();
                $caption = self::formatItem($item);
                if (!empty($item['image'])) {
                    $this->sendPhoto((string)$item['image'], $caption);
                } else {
                    $this->sendMessage($caption);
                }
                $this->lastTelegramSendAt = microtime(true);
                $posted++;
                // Persist each successful delivery immediately. If Telegram
                // rate-limits a later item, the next run will not duplicate the
                // items that were already accepted.
                $this->saveSeenKeys($keys);
            } else {
                array_push($newKeys, ...$keys);
            }
            if (!$prime) {
                $this->log(json_encode([
                    'event' => 'posted_item', 'source' => $item['source'] ?? '',
                    'author' => $item['author'] ?? '', 'title' => $item['title'] ?? '',
                    'url' => $item['url'] ?? '', 'image' => !empty($item['image']),
                    'priority' => $item['priority'] ?? '',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }
        if (!$dryRun) {
            $this->saveSeenKeys(array_unique($newKeys));
            if ($pendingApiProgress !== null) {
                [$path, $state] = $pendingApiProgress;
                $this->saveYouTubeApiState($path, $state);
            }
        }
        $this->log("posted={$posted} candidates={$candidates}");
        return ['fetched' => count($items), 'candidates' => $candidates,
            'primed' => $prime ? $candidates : 0, 'posted' => $posted];
    }

    public static function stableItemKey(array $item): string
    {
        return self::itemKey($item, false);
    }

    private static function itemKey(array $item, bool $legacy): string
    {
        $source = mb_strtolower(self::decodeDisplayText($item['source'] ?? ''));
        // YouTube result metadata can occasionally expose a different owner label
        // for the same video. The immutable video ID prevents repeat posts.
        if ($source === 'youtube' && !empty($item['id'])) {
            return sha1($source . '|' . (string)$item['id']);
        }
        $title = mb_strtolower(self::decodeDisplayText($item['title'] ?? $item['text'] ?? ''));
        $title = preg_replace('/\s+/u', ' ', $title) ?? $title;
        // Match the legacy Python key exactly for ASCII titles and retain Unicode words.
        $title = preg_replace($legacy ? '/[^a-z0-9\s]+/u' : '/[^\p{L}\p{N}\p{M}\s]+/u', '', $title) ?? $title;
        if (in_array($source, ['google news', 'bing news', 'web'], true)) {
            $base = $source . '|' . $title;
        } else {
            $author = mb_strtolower(self::decodeDisplayText($item['author'] ?? ''));
            $base = $source . '|' . $author . '|' . $title;
        }
        return sha1($base);
    }

    public static function isRelevantVideo(string $title, string $author): bool
    {
        $channel = mb_strtolower(trim($author));
        if (in_array($channel, self::EXCLUDED_CHANNELS, true)) {
            return false;
        }
        $relevant = preg_match(self::VIDEO_TITLE_PATTERN, $title) === 1
            || in_array($channel, self::RELEVANT_CHANNELS, true);
        if (!$relevant) {
            return false;
        }
        return preg_match(self::EXCLUDED_VIDEO_PATTERN, $title) !== 1;
    }

    public static function formatItem(array $item): string
    {
        $rawTitle = self::decodeDisplayText($item['title'] ?? '');
        $rawText = self::decodeDisplayText($item['text'] ?? '');
        $rawAuthor = self::decodeDisplayText($item['author'] ?? '');
        $rawSource = self::decodeDisplayText($item['source'] ?? '');
        $text = mb_strlen($rawText) > 280 ? mb_substr($rawText, 0, 277) . '...' : $rawText;
        $duplicate = $rawTitle !== '' && $text !== '' && (
            mb_strtolower($rawTitle) === mb_strtolower($text)
            || str_contains(mb_strtolower($text), mb_strtolower($rawTitle))
            || str_contains(mb_strtolower($rawTitle), mb_strtolower($text))
        );
        $parts = [];
        if (($item['priority'] ?? '') === 'priority') {
            $parts[] = '📌 <b>Priority mention</b>';
        }
        if ($rawTitle !== '') {
            $parts[] = '<b>' . self::escapeText($rawTitle) . '</b>';
        }
        if ($rawAuthor !== '' && !in_array($rawAuthor, [$rawSource, 'Web Search'], true)) {
            $parts[] = self::escapeText($rawAuthor);
        }
        if ($text !== '' && !$duplicate) {
            $parts[] = self::escapeText($text);
        }
        $parts[] = '<a href="' . self::escapeAttribute((string)$item['url']) . '">' . self::escapeText($rawSource) . '</a>';
        return implode("\n\n", $parts);
    }

    private static function decodeDisplayText($value): string
    {
        return trim(html_entity_decode(
            (string)$value,
            ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
            'UTF-8'
        ));
    }

    private function fetchYouTube(int $limit, ?array &$pendingApiProgress): array
    {
        $items = [];
        try {
            $items = $this->fetchYouTubeApi(min(50, $limit), $pendingApiProgress);
        } catch (\Throwable $error) {
            // Unavailable API, quota or persistence must not disable page search.
            $this->log('youtube_api=error type=' . $error::class);
        }
        foreach (self::SEARCH_QUERIES as $query) {
            foreach (self::SEARCH_FILTERS as $window => $sp) {
                $page = $this->collect("youtube_{$window}", function () use ($query, $window, $sp): array {
                    $url = 'https://www.youtube.com/results?search_query=' . rawurlencode($query) . '&hl=en&sp=' . $sp;
                    $data = self::extractYouTubeData($this->get($url));
                    $parsed = [];
                    foreach (self::findVideoRenderers($data) as $video) {
                        $item = self::parseYouTubeSearchVideo($video, $window, $query);
                        if ($item !== null) {
                            $parsed[] = $item;
                        }
                    }
                    return $parsed;
                });
                $items = self::mergeYouTubeApiItems($items, $page);
                if (count($items) >= $limit) {
                    return array_slice($items, 0, $limit);
                }
            }
        }
        return $items;
    }

    public static function isPriorityYouTubeChannel(string $channelId): bool
    {
        return in_array(trim($channelId), self::PRIORITY_YOUTUBE_CHANNEL_IDS, true);
    }

    public static function parseYouTubeSearchVideo(
        array $video,
        string $window,
        string $query
    ): ?array
    {
        $id = trim((string)($video['videoId'] ?? ''));
        $title = self::runsText($video['title']['runs'] ?? []);
        $author = self::runsText($video['ownerText']['runs'] ?? []) ?: 'YouTube';
        if ($id === '' || !self::isRelevantVideo($title, $author)) {
            return null;
        }
        $channelId = '';
        // Only the author navigation endpoint identifies the uploading channel.
        // Video endpoints, badges and other nested browse IDs are not evidence.
        foreach (['ownerText', 'longBylineText', 'shortBylineText'] as $field) {
            foreach ($video[$field]['runs'] ?? [] as $run) {
                $candidate = trim((string)($run['navigationEndpoint']['browseEndpoint']['browseId'] ?? ''));
                if (preg_match('/^UC[A-Za-z0-9_-]{22}$/D', $candidate)) {
                    $channelId = $candidate;
                    break 2;
                }
            }
        }
        $thumbs = $video['thumbnail']['thumbnails'] ?? [];
        $lastThumb = $thumbs ? end($thumbs) : [];
        $youtubePath = (string)($video['navigationEndpoint']['commandMetadata']
            ['webCommandMetadata']['url'] ?? '');
        return [
            'id' => 'youtube:' . $id,
            'url' => str_starts_with($youtubePath, '/shorts/')
                ? 'https://youtu.be/' . rawurlencode($id)
                : 'https://www.youtube.com/watch?v=' . rawurlencode($id),
            'text' => $title, 'title' => $title, 'source' => 'YouTube',
            'author' => $author, 'channel_id' => $channelId,
            'image' => $lastThumb['url'] ?? null,
            'published' => $video['publishedTimeText']['simpleText'] ?? '',
            'priority' => self::isPriorityYouTubeChannel($channelId) ? 'priority' : '',
            'window' => $window, 'query' => $query,
        ];
    }

    /**
     * Supplement the web search with quota-controlled Data API searches.
     * The current search.list quota is 100 calls/day. Poll every 30 minutes for
     * newly published short videos; relevance filtering is applied locally.
     */
    private function fetchYouTubeApi(int $limit, ?array &$pendingApiProgress): array
    {
        $key = self::legacyYouTubeApiKey($this->config);
        if ($key === null) {
            $this->log('youtube_api=disabled reason=missing_key');
            return [];
        }

        $statePath = (string)($this->config['babymetalYouTubeApiState']
            ?? Helpers\RuntimeConfig::path('data',__DIR__.'/data') . '/youtube-api-fetch.json');
        $now = time();
        $state = $this->loadYouTubeApiState($statePath, $now);
        // Quota is shared, but a successful poll must not move any other
        // bot's cursor. The first existing job inherits the historical cursor.
        $inherited = !isset($state['last_success_by_bot']) && isset($state['last_success_at']);
        if ($inherited) {
            $state['last_success_by_bot'] = [$this->storageBotName => $state['last_success_at']];
        }
        if (self::discardYouTubeApiBackfillState($state) || $inherited) {
            $pendingApiProgress = [$statePath, $state];
        }
        $lastFetch = (int)($state['last_success_by_bot'][$this->storageBotName] ?? 0);
        if ($lastFetch <= 0) {
            $state['last_success_by_bot'][$this->storageBotName] = $now;
            $state['last_success_at'] = $now;
            $pendingApiProgress = [$statePath, $state];
            $this->log('youtube_api=primed reason=incremental_only');
            return [];
        }
        if ($lastFetch > 0 && $now - $lastFetch < self::YOUTUBE_API_INTERVAL_SECONDS) {
            $this->log('youtube_api=skipped reason=interval');
        } elseif (!$this->youtubeApiCallAvailable($state)) {
            $this->log('youtube_api=skipped reason=daily_budget');
        } else {
            $search = [
                'part' => 'snippet',
                'q' => self::YOUTUBE_API_QUERY,
                'type' => 'video',
                'order' => 'date',
                'videoDuration' => 'short',
                'maxResults' => max(1, min(50, $limit)),
            ];
            $publishedAfter = self::youtubeApiPublishedAfterTimestamp($lastFetch);
            if ($publishedAfter > 0) {
                $search['publishedAfter'] = gmdate('Y-m-d\TH:i:s\Z', $publishedAfter);
            }
            // Quota reservations are durable immediately, including failures.
            // Never overwrite one with an earlier pending cleanup.
            $pendingApiProgress = null;
            $decoded = $this->requestYouTubeApiSearch($search, $key, $state, $statePath);
            $currentItems = self::parseYouTubeApiItems($decoded, $limit, 'api_incremental');
            $state['last_success_by_bot'][$this->storageBotName] = $now;
            $state['last_success_at'] = $now;
            $pendingApiProgress = [$statePath, $state];
            $this->log('youtube_api=success items=' . count($currentItems) . ' calls=1');
            return $currentItems;
        }
        return [];
    }

    public static function youtubeApiPublishedAfterTimestamp(int $lastSuccessfulFetch): int
    {
        if ($lastSuccessfulFetch <= 0) {
            return 0;
        }
        return max(0, $lastSuccessfulFetch - self::YOUTUBE_API_OVERLAP_SECONDS);
    }

    public static function legacyYouTubeApiKey(#[\SensitiveParameter] array $config): ?string
    {
        $key = trim((string)($config['youtubeApiKey'] ?? ''));
        $keyPath = (string)($config['youtubeApiKeyFile'] ?? __DIR__ . '/.youtube-api-key');
        if ($key === '' && is_readable($keyPath)) {
            $key = trim((string)file_get_contents($keyPath));
        }
        return $key !== '' ? $key : null;
    }

    private function loadYouTubeApiState(string $statePath, int $now): array
    {
        $decoded = is_file($statePath)
            ? json_decode((string)file_get_contents($statePath), true)
            : [];
        $state = is_array($decoded) ? $decoded : [];
        $quotaDate = self::youtubeApiQuotaDate($now);
        if (($state['quota_date'] ?? '') !== $quotaDate) {
            $state['quota_date'] = $quotaDate;
            $state['calls_used'] = 0;
        }
        return $state;
    }

    private function requestYouTubeApiSearch(
        array $search,
        string $key,
        array &$state,
        string $statePath
    ): array {
        // Count and persist the attempt before sending it; rejected and failed
        // API calls can still consume the provider-side daily allowance.
        $state['calls_used'] = (int)($state['calls_used'] ?? 0) + 1;
        $this->saveYouTubeApiState($statePath, $state);
        $response = $this->request(
            'https://www.googleapis.com/youtube/v3/search?' . http_build_query($search),
            null,
            ['X-Goog-Api-Key: ' . $key, 'Accept: application/json']
        );
        $decoded = json_decode($response, true);
        if (!is_array($decoded['items'] ?? null) || isset($decoded['error'])) {
            throw new RuntimeException('YouTube Data API returned invalid search results');
        }
        return $decoded;
    }

    private function youtubeApiCallAvailable(array $state): bool
    {
        return (int)($state['calls_used'] ?? 0) < self::YOUTUBE_API_DAILY_CALL_BUDGET;
    }

    public static function youtubeApiQuotaDate(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone('America/Los_Angeles'))
            ->format('Y-m-d');
    }

    public static function discardYouTubeApiBackfillState(array &$state): bool
    {
        $keys = [
            'backfill_started_at',
            'backfill_pending',
            'backfill_next_page_token',
            'backfill_complete_at',
        ];
        $changed = false;
        foreach ($keys as $key) {
            if (array_key_exists($key, $state)) {
                unset($state[$key]);
                $changed = true;
            }
        }
        return $changed;
    }

    private function saveYouTubeApiState(string $statePath, array $state): void
    {
        $directory = dirname($statePath);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create YouTube API state directory');
        }
        $temporary = $statePath . '.tmp.' . bin2hex(random_bytes(6));
        $payload = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (file_put_contents($temporary, $payload, LOCK_EX) === false || !rename($temporary, $statePath)) {
            @unlink($temporary);
            throw new RuntimeException('Could not persist YouTube API state');
        }
    }

    public static function parseYouTubeApiItems(
        array $response,
        int $limit = 50,
        string $window = 'api_incremental'
    ): array
    {
        $items = [];
        foreach ($response['items'] ?? [] as $entry) {
            $id = trim((string)($entry['id']['videoId'] ?? ''));
            $snippet = is_array($entry['snippet'] ?? null) ? $entry['snippet'] : [];
            $title = html_entity_decode(trim((string)($snippet['title'] ?? '')), ENT_QUOTES | ENT_HTML5);
            $author = html_entity_decode(trim((string)($snippet['channelTitle'] ?? '')), ENT_QUOTES | ENT_HTML5);
            if ($id === '' || $title === '' || !self::isRelevantVideo($title, $author)) {
                continue;
            }
            $thumbnails = is_array($snippet['thumbnails'] ?? null) ? $snippet['thumbnails'] : [];
            $image = null;
            foreach (['maxres', 'standard', 'high', 'medium', 'default'] as $size) {
                if (!empty($thumbnails[$size]['url'])) {
                    $image = (string)$thumbnails[$size]['url'];
                    break;
                }
            }
            $channelId = trim((string)($snippet['channelId'] ?? ''));
            $items[] = [
                'id' => 'youtube:' . $id,
                // youtu.be is a verified Android app-link domain and avoids the
                // www.youtube.com -> m.youtube.com WebView redirect observed in
                // Telegram for Shorts URLs.
                'url' => 'https://youtu.be/' . rawurlencode($id),
                'text' => $title,
                'title' => $title,
                'source' => 'YouTube',
                'author' => $author !== '' ? $author : 'YouTube',
                'channel_id' => $channelId,
                'image' => $image,
                'published' => (string)($snippet['publishedAt'] ?? ''),
                'priority' => self::isPriorityYouTubeChannel($channelId) ? 'priority' : '',
                'window' => $window,
                'query' => self::YOUTUBE_API_QUERY,
            ];
            if (count($items) >= $limit) {
                break;
            }
        }
        return $items;
    }

    private static function mergeYouTubeApiItems(array ...$groups): array
    {
        $merged = [];
        $seen = [];
        foreach ($groups as $items) {
            foreach ($items as $item) {
                $id = (string)($item['id'] ?? '');
                if ($id !== '' && isset($seen[$id])) {
                    continue;
                }
                if ($id !== '') {
                    $seen[$id] = true;
                }
                $merged[] = $item;
            }
        }
        return $merged;
    }

    public static function normalizeYouTubeApiItemUrls(array $items): array
    {
        foreach ($items as &$item) {
            $id = preg_replace('/^youtube:/', '', (string)($item['id'] ?? ''));
            if ($id !== '') {
                $item['url'] = 'https://youtu.be/' . rawurlencode($id);
            }
        }
        unset($item);
        return array_values($items);
    }

    private function fetchNews(int $limit = 20): array
    {
        $query = rawurlencode(self::SEARCH_QUERIES[0]);
        return array_merge(
            $this->readRss("https://news.google.com/rss/search?q={$query}", 'Google News', $limit),
            $this->readRss("https://www.bing.com/news/search?q={$query}&format=rss", 'Bing News', $limit),
        );
    }

    private function readRss(string $url, string $source, int $limit): array
    {
        $xml = $this->get($url);
        $dom = new DOMDocument();
        if (!@$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA)) {
            return [];
        }
        $items = [];
        foreach (array_slice(iterator_to_array($dom->getElementsByTagName('item')), 0, $limit) as $entry) {
            $value = static function (string $tag) use ($entry): string {
                return trim((string)($entry->getElementsByTagName($tag)->item(0)?->textContent ?? ''));
            };
            $rawTitle = $value('title');
            $title = self::cleanText($rawTitle);
            $description = $value('description');
            $link = $value('link');
            $author = $source;
            if ($source === 'Google News' && str_contains($title, ' - ')) {
                [$title, $author] = array_map('trim', explode(' - ', $title, 2));
                $last = strrpos(self::cleanText($rawTitle), ' - ');
                if ($last !== false) {
                    $title = trim(substr(self::cleanText($rawTitle), 0, $last));
                    $author = trim(substr(self::cleanText($rawTitle), $last + 3));
                }
            }
            $lowerTitle = mb_strtolower($title);
            if (array_any(self::BLOCKED_NEWS_TERMS, static fn($term) => str_contains($lowerTitle, $term))
                || in_array(mb_strtolower(trim($author)), self::BLOCKED_NEWS_AUTHORS, true)) {
                continue;
            }
            if ($source === 'Google News' && preg_match('/href=["\'](https?:\/\/[^"\']+)/i', $description, $match)) {
                $link = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
            } elseif ($source === 'Bing News') {
                $link = self::queryParameter($link, 'url') ?: $link;
            }
            $items[] = [
                'id' => $source . ':' . ($value('guid') ?: $link), 'url' => $link,
                'text' => self::cleanText($description), 'title' => $title,
                'source' => $source, 'author' => $author, 'image' => null,
            ];
        }
        return $items;
    }

    private function fetchWeb(int $limit = 20): array
    {
        $html = $this->get('https://duckduckgo.com/html/?q=' . rawurlencode(self::SEARCH_QUERIES[0]));
        $dom = new DOMDocument();
        if (!@$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }
        $items = [];
        foreach ((new DOMXPath($dom))->query("//a[contains(concat(' ', normalize-space(@class), ' '), ' result__a ')]") ?: [] as $anchor) {
            $url = (string)$anchor->getAttribute('href');
            $url = self::queryParameter($url, 'uddg') ?: $url;
            $title = trim(preg_replace('/\s+/u', ' ', $anchor->textContent) ?? '');
            $host = mb_strtolower((string)parse_url($url, PHP_URL_HOST));
            $lower = mb_strtolower($title);
            if ($url === '' || in_array($host, self::BLOCKED_WEB_DOMAINS, true)
                || array_any(self::BLOCKED_WEB_TERMS, static fn($term) => str_contains($lower, $term))) {
                continue;
            }
            $items[] = ['id' => 'web:' . $url, 'url' => $url, 'text' => $title,
                'title' => $title, 'source' => 'Web', 'author' => 'Web Search', 'image' => null];
            if (count($items) >= $limit) {
                break;
            }
        }
        return $items;
    }

    private function sendMessage(string $text): void
    {
        $this->telegram('sendMessage', ['chat_id' => $this->chatId, 'text' => $text,
            'disable_web_page_preview' => false, 'parse_mode' => 'HTML']);
    }

    private function waitForTelegramSendSlot(): void
    {
        if ($this->lastTelegramSendAt <= 0) {
            return;
        }
        $elapsed = (int)round((microtime(true) - $this->lastTelegramSendAt) * 1000000);
        $remaining = self::TELEGRAM_SEND_INTERVAL_MICROSECONDS - $elapsed;
        if ($remaining > 0) {
            usleep($remaining);
        }
    }

    private function sendPhoto(string $photo, string $caption): void
    {
        try {
            $this->telegram('sendPhoto', ['chat_id' => $this->chatId, 'photo' => $photo,
                'caption' => $caption, 'parse_mode' => 'HTML']);
        } catch (RuntimeException) {
            $this->sendMessage($caption);
        }
    }

    private function telegram(string $method, array $payload): void
    {
        $response = $this->request($this->telegramBase . '/' . $method, $payload);
        $decoded = json_decode($response, true);
        if (!is_array($decoded) || !($decoded['ok'] ?? false)) {
            throw new RuntimeException("Telegram {$method} failed");
        }
    }

    private function collect(string $name, callable $fetcher): array
    {
        $this->log("source_start={$name}");
        try {
            $items = $fetcher();
            $this->log("source_done={$name} items=" . count($items));
            return $items;
        } catch (\Throwable $error) {
            $this->log("source_error={$name} stage=collect error=" . $error::class);
            return [];
        }
    }

    private function get(string $url): string
    {
        return $this->request($url, null, ['Accept-Language: en-US,en;q=0.9']);
    }

    private function request(string $url, ?array $payload = null, array $headers = []): string
    {
        if ($this->transport !== null) {
            return ($this->transport)($url, $payload, $headers);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; BotEngineFeed/1.0)']);
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if (!is_string($body) || $status < 200 || $status >= 400) {
            throw new RuntimeException("HTTP {$status}: {$error}");
        }
        return $body;
    }

    private function loadSeenKeys(): array
    {
        $statement = $this->database->prepare("SELECT `dedupe_key` FROM {$this->seenTable} WHERE bot_name=?");$statement->execute([$this->storageBotName]);
        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    private function saveSeenKeys(array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $insert = $this->database->prepare(
            "INSERT IGNORE INTO {$this->seenTable} (`bot_name`,`dedupe_key`) VALUES (?,?)"
        );
        $this->database->beginTransaction();
        try {
            foreach ($keys as $key) {
                $insert->execute([$this->storageBotName,(string)$key]);
            }
            $this->database->commit();
        } catch (\Throwable $error) {
            $this->database->rollBack();
            throw $error;
        }
    }

    private function importLegacyState(): void
    {
        if(($this->config['_platformVersion']??1)===2)return;
        if (!is_file($this->legacyStatePath)) {
            return;
        }
        $check=$this->database->prepare("SELECT COUNT(*) FROM {$this->seenTable} WHERE bot_name=?");$check->execute([$this->storageBotName]);
        if ((int)$check->fetchColumn() > 0) {
            return;
        }
        $state = json_decode((string)file_get_contents($this->legacyStatePath), true);
        if(!is_array($state)||($state['bot_name']??null)!==$this->storageBotName)return;
        $keys = is_array($state['seen'] ?? null) ? $state['seen'] : [];
        $this->saveSeenKeys($keys);
    }

    private function sortKey(array $item): array
    {
        $source = (string)($item['source'] ?? '');
        $published = mb_strtolower((string)($item['published'] ?? ''));
        if ($source === 'YouTube' && preg_match('/minute|hour|day/', $published)) {
            return [0, $source];
        }
        return [$source === 'YouTube' ? 1 : (in_array($source, ['Google News', 'Bing News'], true) ? 2 : 3), $source];
    }

    private static function extractYouTubeData(string $html): ?array
    {
        $marker = 'var ytInitialData = ';
        $start = strpos($html, $marker);
        if ($start === false) {
            return null;
        }
        $start = strpos($html, '{', $start + strlen($marker));
        if ($start === false) {
            return null;
        }
        $depth = 0; $quoted = false; $escaped = false;
        for ($i = $start, $length = strlen($html); $i < $length; $i++) {
            $char = $html[$i];
            if ($quoted) {
                if ($escaped) { $escaped = false; continue; }
                if ($char === '\\') { $escaped = true; continue; }
                if ($char === '"') { $quoted = false; }
                continue;
            }
            if ($char === '"') { $quoted = true; continue; }
            if ($char === '{') { $depth++; }
            if ($char === '}' && --$depth === 0) {
                $data = json_decode(substr($html, $start, $i - $start + 1), true);
                return is_array($data) ? $data : null;
            }
        }
        return null;
    }

    private static function findVideoRenderers(mixed $value): array
    {
        $found = [];
        if (!is_array($value)) { return $found; }
        if (isset($value['videoRenderer']) && is_array($value['videoRenderer'])) {
            $found[] = $value['videoRenderer'];
        }
        foreach ($value as $child) {
            if (is_array($child)) { array_push($found, ...self::findVideoRenderers($child)); }
        }
        return $found;
    }

    private static function runsText(array $runs): string
    {
        return trim(implode('', array_map(fn($run) => (string)($run['text'] ?? ''), $runs)));
    }

    private static function cleanText(string $value): string
    {
        $value = preg_replace('/<br\s*\/?>/iu', "\n", html_entity_decode($value, ENT_QUOTES | ENT_HTML5)) ?? $value;
        return trim(preg_replace('/\s+/u', ' ', strip_tags($value)) ?? '');
    }

    private static function queryParameter(string $url, string $name): ?string
    {
        parse_str((string)parse_url(html_entity_decode($url), PHP_URL_QUERY), $query);
        return isset($query[$name]) ? urldecode((string)$query[$name]) : null;
    }

    private static function escapeText(string $value): string
    {
        return htmlspecialchars($value, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private static function escapeAttribute(string $value): string
    {
        return htmlspecialchars($value, ENT_COMPAT | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private function log(string|false $message): void
    {
        fwrite(STDOUT, ($message === false ? '' : $message) . PHP_EOL);
    }
}
