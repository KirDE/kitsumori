<?php

namespace kirde\KobametalBot;

use DOMDocument;
use DOMXPath;
use RuntimeException;

final class BabymetalFeed
{
    private const SEARCH_QUERIES = [
        'babymetal OR metalverse', 'babymetal live', 'babymetal 2026',
        'babymetal concert', 'babymetal fancam', 'babymetal festival', 'metalverse',
    ];
    private const SEARCH_FILTERS = [
        'last_24h' => 'CAISBAgCEAE%3D',
        'last_week' => 'CAISBAgDEAE%3D',
    ];
    private const PRIORITY_CHANNELS = [
        'babymetal', 'babymetal official', 'babyklok', 'electric callboy',
        'summer sonic', 'loudwire', 'kerrang!', 'kerrang', 'rock sound',
    ];
    private const RELEVANT_CHANNELS = ['babymetal', 'babymetal official', 'metalverse'];
    private const EXCLUDED_CHANNELS = ['viktormusic'];
    private const BLOCKED_NEWS_AUTHORS = ['dork | down with boring', 'dork'];
    private const BLOCKED_WEB_DOMAINS = ['tiktok.com', 'www.tiktok.com', 'soundcloud.com'];

    private array $config;
    private string $statePath;
    private string $chatId;
    private string $telegramBase;

    public function __construct(array $config, ?string $statePath = null)
    {
        $this->config = $config;
        $this->statePath = $statePath
            ?? (string)($config['babymetalFeedState'] ?? __DIR__ . '/data/babymetal-feed-state.json');
        $this->chatId = (string)($config['babymetalFeedChatId'] ?? '@babymetalfeed');
        // botHost is the public webhook URL in the existing configuration.
        // Outgoing calls use the same local Telegram Bot API endpoint as Bot.php.
        $host = rtrim((string)($config['botApiHost'] ?? 'http://127.0.0.1:8081'), '/');
        $token = (string)($config['botApiToken'] ?? '');
        if ($token === '') {
            throw new RuntimeException('botApiToken is missing');
        }
        $this->telegramBase = $host . '/bot' . $token;
    }

    public function run(bool $dryRun = false, bool $prime = false): array
    {
        $this->log('run_start=1 dry_run=' . ($dryRun ? '1' : '0') . ' prime=' . ($prime ? '1' : '0'));
        $items = array_merge(
            $this->collect('youtube', fn() => $this->fetchYouTube()),
            $this->collect('news', fn() => $this->fetchNews()),
            $this->collect('web', fn() => $this->fetchWeb()),
        );
        usort($items, fn(array $a, array $b) => $this->sortKey($a) <=> $this->sortKey($b));

        $state = $this->loadState();
        $seen = array_fill_keys($state['seen'] ?? [], true);
        $posted = 0;
        $candidates = 0;
        foreach ($items as $item) {
            $key = self::stableItemKey($item);
            if (isset($seen[$key])) {
                continue;
            }
            $candidates++;
            if ($dryRun) {
                continue;
            }
            if (!$prime) {
                $caption = self::formatItem($item);
                if (!empty($item['image'])) {
                    $this->sendPhoto((string)$item['image'], $caption);
                } else {
                    $this->sendMessage($caption);
                }
                $posted++;
            }
            $seen[$key] = true;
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
            // Keep legacy title keys alongside immutable YouTube IDs during the migration.
            $state['seen'] = array_slice(array_keys($seen), -10000);
            $this->saveState($state);
        }
        $this->log("posted={$posted} candidates={$candidates}");
        return ['fetched' => count($items), 'candidates' => $candidates,
            'primed' => $prime ? $candidates : 0, 'posted' => $posted];
    }

    public static function stableItemKey(array $item): string
    {
        $source = mb_strtolower(trim((string)($item['source'] ?? '')));
        // YouTube result metadata can occasionally expose a different owner label
        // for the same video. The immutable video ID prevents repeat posts.
        if ($source === 'youtube' && !empty($item['id'])) {
            return sha1($source . '|' . (string)$item['id']);
        }
        $title = mb_strtolower(trim((string)($item['title'] ?? $item['text'] ?? '')));
        $title = preg_replace('/\s+/u', ' ', $title) ?? $title;
        // Match the legacy Python key exactly for ASCII titles and retain Unicode words.
        $title = preg_replace('/[^a-z0-9\s]+/u', '', $title) ?? $title;
        if (in_array($source, ['google news', 'bing news', 'web'], true)) {
            $base = $source . '|' . $title;
        } else {
            $author = mb_strtolower(trim((string)($item['author'] ?? '')));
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
        $relevant = preg_match('/\b(babymetal|baby\s+metal|metalverse)\b|ベビーメタル/iu', $title) === 1
            || in_array($channel, self::RELEVANT_CHANNELS, true);
        if (!$relevant) {
            return false;
        }
        return preg_match('/(^|\s)🔴|live\s*\||reaction|reacts|reaktion|unboxing|live evolution|2013|2014|2018|2023|2024|2025/iu', $title) !== 1;
    }

    public static function formatItem(array $item): string
    {
        $rawTitle = trim((string)($item['title'] ?? ''));
        $rawText = trim((string)($item['text'] ?? ''));
        $rawAuthor = trim((string)($item['author'] ?? ''));
        $rawSource = trim((string)($item['source'] ?? ''));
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
            $parts[] = '<b>' . self::escape($rawTitle) . '</b>';
        }
        if ($rawAuthor !== '' && !in_array($rawAuthor, [$rawSource, 'Web Search'], true)) {
            $parts[] = self::escape($rawAuthor);
        }
        if ($text !== '' && !$duplicate) {
            $parts[] = self::escape($text);
        }
        $parts[] = '<a href="' . self::escape((string)$item['url']) . '">' . self::escape($rawSource) . '</a>';
        return implode("\n\n", $parts);
    }

    private function fetchYouTube(int $limit = 100): array
    {
        $items = [];
        $seen = [];
        foreach (self::SEARCH_QUERIES as $query) {
            foreach (self::SEARCH_FILTERS as $window => $sp) {
                $url = 'https://www.youtube.com/results?search_query=' . rawurlencode($query) . '&hl=en&sp=' . $sp;
                $html = $this->get($url);
                $data = self::extractYouTubeData($html);
                if ($data === null) {
                    continue;
                }
                foreach (self::findVideoRenderers($data) as $video) {
                    $id = (string)($video['videoId'] ?? '');
                    if ($id === '' || isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                    $title = self::runsText($video['title']['runs'] ?? []);
                    $author = self::runsText($video['ownerText']['runs'] ?? []) ?: 'YouTube';
                    if (!self::isRelevantVideo($title, $author)) {
                        continue;
                    }
                    $thumbs = $video['thumbnail']['thumbnails'] ?? [];
                    $lastThumb = $thumbs ? end($thumbs) : [];
                    $channel = mb_strtolower(trim($author));
                    $items[] = [
                        'id' => 'youtube:' . $id,
                        'url' => 'https://www.youtube.com/watch?v=' . $id,
                        'text' => $title, 'title' => $title, 'source' => 'YouTube',
                        'author' => $author, 'image' => $lastThumb['url'] ?? null,
                        'published' => $video['publishedTimeText']['simpleText'] ?? '',
                        'priority' => in_array($channel, self::PRIORITY_CHANNELS, true) ? 'priority' : '',
                        'window' => $window, 'query' => $query,
                    ];
                    if (count($items) >= $limit) {
                        return $items;
                    }
                }
            }
        }
        return $items;
    }

    private function fetchNews(int $limit = 20): array
    {
        $query = rawurlencode('babymetal OR metalverse');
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
            if (str_contains($title, '2024') || str_contains($title, '2025')
                || in_array(mb_strtolower(trim($author)), self::BLOCKED_NEWS_AUTHORS, true)
                || str_contains($lowerTitle, 'dork')) {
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
        $html = $this->get('https://duckduckgo.com/html/?q=' . rawurlencode('babymetal OR metalverse'));
        $dom = new DOMDocument();
        if (!@$dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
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
                || preg_match('/dork|lyrics|chord|tab/u', $lower)) {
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
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; KobametalFeed/1.0)']);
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

    private function loadState(): array
    {
        if (!is_file($this->statePath)) {
            return ['seen' => []];
        }
        $state = json_decode((string)file_get_contents($this->statePath), true);
        return is_array($state) ? $state : ['seen' => []];
    }

    private function saveState(array $state): void
    {
        $dir = dirname($this->statePath);
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create state directory");
        }
        $temporary = $this->statePath . '.tmp.' . getmypid();
        file_put_contents($temporary, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
        rename($temporary, $this->statePath);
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

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private function log(string|false $message): void
    {
        fwrite(STDOUT, ($message === false ? '' : $message) . PHP_EOL);
    }
}
