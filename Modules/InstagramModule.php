<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Instagram;
use kirde\KobametalBot\Helpers\StringsHelper;
use kirde\KobametalBot\Helpers\CacheHelper;
use kirde\KobametalBot\Helpers\DownloadError;
use kirde\KobametalBot\Helpers\LibreGet;
use kirde\KobametalBot\Helpers\LibreGetJob;
use kirde\KobametalBot\Helpers\MediaDownloader;
use kirde\KobametalBot\Helpers\MediaLink;
use kirde\KobametalBot\Helpers\YoutubeQueue;
require_once __DIR__.'/../Helpers/MediaLink.php';

class InstagramModule extends Module
{
    private const RETRY_LIMIT = 5;
    private string $lastDownloadError = '';
    private ?string $lastRestriction = null;
    private array $pendingReplyParams = [];
    private const PENDING_DOWNLOADS_CACHE_KEY = 'pending_quota_downloads';
    private const PENDING_DOWNLOADS_TTL = 86400 * 30;
    private const MAX_PENDING_PER_CHAT = 10;
    private const MAX_PENDING_PER_BOT = 100;
    private const STORY_LOOKUPS_PER_CHAT_HOUR = 12;

    public function getDescription(): string
    {
        return $this->bot->t('help.instagram');
    }

    public function shouldHandle(IncomingMessage $message): bool
    {
        if (!$this->bot->downloadSourceAllowed($message->data['message'] ?? [])) { return false; }
        $text = $message->data['message']['text'] ?? $message->data['message']['caption'] ?? '';
        return !empty($this->extractUrls($text, $message));
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $text = $message->data['message']['text'] ?? $message->data['message']['caption'] ?? '';
        $this->instaDownload($text, $message);
    }

    /**
     * Handle callback queries (retry button).
     */
    public function handleCallback(string $callbackData, array $callbackQuery): bool
    {
        if (strpos($callbackData, 'retry_insta') !== 0) {
            return false;
        }
        if (isset($callbackQuery['id'])) { $this->bot->answerCallbackQuery($callbackQuery['id']); }
        if (!$this->bot->downloadSourceAllowed($callbackQuery['message']['reply_to_message'] ?? [], $callbackQuery['message']['chat']['id'] ?? null)) { return true; }
        // A second tap must not mistake the first worker's reservations for
        // completed deliveries and remove the error while work is in flight.
        $message = $callbackQuery['message'] ?? [];
        $key = 'retry_insta_'.$this->bot->chatId.'_'.($message['reply_to_message']['message_id'] ?? '');
        (new CacheHelper())->withLock($key, fn() => $this->retryCallback($callbackData, $callbackQuery), false);
        return true;
    }

    private function retryCallback(string $callbackData, array $callbackQuery): bool
    {
        $this->lastDownloadError = '';
        $original = $callbackQuery['message']['reply_to_message'] ?? [];
        $candidateText = ($original['text'] ?? $original['caption'] ?? '') . ' '
            . implode(' ', $this->extractTextLinkUrls($original));
        if ($this->extractUrls($candidateText) === []) { return true; }

        $message = $callbackQuery['message'] ?? [];
        $errorMsgId = $message['message_id'] ?? null;
        $errorChatId = $message['chat']['id'] ?? $this->bot->chatId;

        // Parse retry attempt from callback_data: retry_insta or retry_insta_N
        $retryCount = 1;
        if (preg_match('/retry_insta_(\d+)/', $callbackData, $rm)) {
            $retryCount = max(1, (int)$rm[1]);
        }

        if ($retryCount > self::RETRY_LIMIT) {
            $this->bot->editMessageText($errorChatId, $errorMsgId, DownloadError::notice($this->bot, $this->bot->t('downloads.attempts_exhausted', [], $errorChatId), $this->lastDownloadError ?: DownloadError::previous($message['text'] ?? ''), $errorChatId));
            return true;
        }

        if (empty($message['reply_to_message'])) {
            $this->bot->editMessageText($errorChatId, $errorMsgId, $this->bot->t('downloads.original_missing', [], $errorChatId));
            return true;
        }

        if (isset($message['reply_to_message']['message_id'])) {
            $this->bot->messageId = $message['reply_to_message']['message_id'];
        }

        // Extract text + entity URLs from the original message
        $originalText = $message['reply_to_message']['text'] ?? $message['reply_to_message']['caption'] ?? '';
        foreach ($this->extractTextLinkUrls($message['reply_to_message']) as $url) {
            $originalText .= ' ' . $url;
        }

        if (empty(trim($originalText))) {
            $this->bot->editMessageText($errorChatId, $errorMsgId, $this->bot->t('downloads.link_missing', [], $errorChatId));
            return true;
        }

        if ($this->extractUrls($originalText) === []) { return true; }

        // Only remove the button once admitted. A busy invoker leaves the same attempt available.
        $success = $this->retryDownload($originalText, function () use ($errorChatId, $errorMsgId, $retryCount): void {
            $this->bot->editMessageText($errorChatId, $errorMsgId, $this->bot->t('downloads.retrying', ['count' => $retryCount], $errorChatId));
        }, $retryCount, $original);
        if ($success === null) { return true; }
        if ($this->extractUrls($originalText) === []) { return true; }

        if ($success) {
            $this->bot->deleteMessage($errorChatId, $errorMsgId);
        } elseif ($this->lastRestriction !== null) {
            $this->bot->editMessageText($errorChatId, $errorMsgId,
                $this->bot->t('downloads.error', ['error'=>$this->lastRestriction], $errorChatId));
        } else {
            $nextRetry = $retryCount + 1;
            if ($nextRetry > self::RETRY_LIMIT) {
                $this->bot->editMessageText($errorChatId, $errorMsgId, DownloadError::notice($this->bot, $this->bot->t('downloads.attempts_exhausted', [], $errorChatId), $this->lastDownloadError ?: DownloadError::previous($message['text'] ?? ''), $errorChatId));
            } else {
                $keyboard = json_encode(['inline_keyboard' => [[['text' => $this->bot->t('common.retry_count', ['count' => $retryCount], $errorChatId), 'callback_data' => "retry_insta_$nextRetry"]]]]);
                $this->bot->editMessageText($errorChatId, $errorMsgId, DownloadError::notice($this->bot, $this->bot->t('downloads.attempt_failed', ['count' => $retryCount], $errorChatId), $this->lastDownloadError, $errorChatId), ['reply_markup' => $keyboard]);
            }
        }

        return true;
    }

    // Logic from Bot::instaDownload
    public function instaDownload($message, ?IncomingMessage $incomingMessage = null)
    {
        $failure = null;
        $restriction = null;
        foreach ($this->extractUrls($message, $incomingMessage) as $url) {
            if (!$this->bot->chatMediaEnabled($url)) { continue; }
            if (!$this->bot->claimSourceMessageAction('media_download', $url)) {
                $this->bot->log('Duplicate media download suppressed for message ' . $this->bot->messageId);
                continue;
            }

            $keep = false;
            try {
                $download = $this->downloadMediaForUrl($url, source: $incomingMessage?->data['message'] ?? null);
                if ($download['status'] === 'queued') { $keep = true; continue; }
                if (!$this->bot->chatMediaEnabled($url) || $download['status'] === 'unsupported') { continue; }
                if ($download['status'] === 'quota') {
                    $this->rememberQuotaRejection(new CacheHelper());
                    $keep = $this->queuePendingDownload($url);
                    if (!$keep) { $failure = [$url, 'The download queue is full. Retry later.']; }
                } elseif ($download['status'] === 'restricted') {
                    $restriction = [$url, $download['message']];
                } elseif ($download['status'] !== 'success') {
                    $failure = [$url, $download['message']];
                } else {
                    $sent = $this->sendDownloadedMedia($download, $url);
                    $keep = $sent === true;
                    if ($sent === false) { $failure = [$url, $this->lastDownloadError]; }
                }
            } finally {
                if (!$keep) { $this->bot->releaseSourceMessageAction('media_download', $url); }
            }
        }
        // The retry button operates on the whole source. Publish it only once,
        // after all foreground deliveries have settled.
        if ($failure !== null && $this->bot->chatMediaEnabled($failure[0])) {
            $this->sendRetryMessage($failure[1]);
        } elseif ($restriction !== null && $this->bot->chatMediaEnabled($restriction[0])) {
            $this->sendRestrictionMessage($restriction[1]);
        }
    }

    protected function waitBeforeRetry(int $seconds): void
    {
        sleep($seconds);
    }

    /**
     * Returns true on success, false on failure, null when no retry was admitted.
     * Does not send error messages — caller handles that.
     */
    public function retryDownload(string $text, ?callable $onStart = null, int $retry = 1, ?array $source = null): ?bool
    {
        $this->lastDownloadError = '';
        $this->lastRestriction = null;
        $urls = $this->extractUrls($text);
        if (!$urls) { return null; }
        $reserved = [];
        try {
            foreach ($urls as $url) {
                if ($this->bot->claimSourceMessageAction('media_download', $url)) {
                    $reserved[$url] = $url;
                }
            }
            if (!$reserved) { return true; }
            if (array_filter($reserved, fn(string $url) =>
                $this->isInstagramMediaUrl($url) && $this->downloaderFor($url) === 'rapidapi')) {
                $admitted = Instagram::tryRetryDelay(function (int $seconds) use ($onStart): void {
                    if ($onStart) { $onStart(); }
                    $this->waitBeforeRetry($seconds);
                });
                if (!$admitted) { return null; }
            } elseif ($onStart) {
                $onStart();
            }
            $failed = false;
            foreach ($reserved as $url) {
                if (!$this->bot->chatMediaEnabled($url)) { continue; }
                $download = $this->downloadMediaForUrl($url, source: $source, retry: $retry);
                if ($download['status'] === 'queued') { unset($reserved[$url]); continue; }
                if ($download['status'] === 'unsupported' || !$this->bot->chatMediaEnabled($url)) { continue; }
                if ($download['status'] === 'restricted') {
                    $this->lastRestriction = $download['message'];
                } elseif ($download['status'] !== 'success') {
                    $this->lastDownloadError = DownloadError::text($download['message'], $this->bot->t('downloads.unknown_error'));
                    $failed = true;
                } elseif ($this->sendDownloadedMedia($download, $url)) {
                    unset($reserved[$url]);
                } else {
                    $failed = true;
                }
            }
            // A restriction must not hide a retryable failure on another link.
            if ($failed) { $this->lastRestriction = null; }
            return !$failed && $this->lastRestriction === null;
        } finally {
            foreach ($reserved as $url) {
                $this->bot->releaseSourceMessageAction('media_download', $url);
            }
        }
    }

    /**
     * Extract URLs from plain text and from text_link entities.
     */
    private function extractUrls($text, ?IncomingMessage $incomingMessage = null): array
    {
        if (!$this->bot->downloadSourceAllowed($incomingMessage?->data['message'] ?? null)) { return []; }
        $urls = [];
        $pattern = '/\bhttps?:\/\/[^\s]+/i';

        if (preg_match_all($pattern, $text, $matches)) {
            $urls = $matches[0];
        }

        if ($incomingMessage) {
            $entityUrlStr = $this->getEntityUrls($incomingMessage);
            if ($entityUrlStr !== '' && preg_match_all($pattern, $entityUrlStr, $matches)) {
                $urls = array_merge($urls, $matches[0]);
            }
        }

        $downloadableUrls = [];
        foreach (array_unique($urls) as $url) {
            $normalizedUrl = $this->normalizeDownloadableUrl($url);
            if ($normalizedUrl !== null && $this->bot->chatMediaEnabled($normalizedUrl)) {
                $downloadableUrls[] = $normalizedUrl;
            }
        }

        return array_values(array_unique($downloadableUrls));
    }

    /**
     * Check if the URL is downloadable by this module.
     */
    private function normalizeDownloadableUrl(string $url): ?string
    {
        $url = MediaLink::normalize($url);
        if ($url === null) { return null; }
        $threads = MediaLink::threadsPost($url) ?? MediaLink::threadsShortLink($url);
        if ($threads !== null) { return $this->bot->usesYoutubeNas() || $this->usesLibreGet() ? $threads : null; }
        if (!$this->hasSupportedHost($url)) { return null; }

        if ($this->useNasFor($url)) {
            try { return YoutubeQueue::canonical($url); }
            catch (\RuntimeException) { return null; }
        }
        return $this->isSupportedMediaUrl($url) ? $url : null;
    }

    private function isSupportedMediaUrl(string $url): bool
    {
        return $this->isInstagramMediaUrl($url)
            || $this->isYoutubeMediaUrl($url)
            || $this->isFacebookMediaUrl($url)
            || $this->isTikTokMediaUrl($url)
            || $this->isTwitterMediaUrl($url)
            || $this->isPinterestMediaUrl($url);
    }

    private function isInstagramMediaUrl(string $url): bool
    {
        $host = $this->getUrlHost($url);
        if ($host === null || !$this->isInstagramHost($host)) {
            return false;
        }

        $path = $this->getUrlPath($url);
        return preg_match('~^/(?:p|reel|reels|tv)/[^/?#]+/?$~i', $path) === 1
            || MediaLink::instagramStoryId($url) !== null;
    }

    private function useNasFor(string $url): bool
    {
        return $this->bot->usesYoutubeNas()
            && in_array(\kirde\KobametalBot\Helpers\ChatSettings::mediaFeature($url), ['media_youtube','media_threads'], true);
    }

    private function downloaderFor(string $url): string
    {
        if ($this->useNasFor($url)) {
            return 'nas';
        }
        if (MediaLink::instagramStoryId($url) !== null) {
            return MediaDownloader::usesInstagramStoriesRapidApi() ? 'rapidapi' : 'disabled';
        }
        return $this->usesLibreGet() ? 'libreget' : 'rapidapi';
    }

    private function isYoutubeMediaUrl(string $url): bool
    {
        $host = $this->getUrlHost($url);
        if ($host === null || !$this->isYoutubeHost($host)) {
            return false;
        }

        $path = $this->getUrlPath($url);
        if ($host === 'youtu.be' || str_ends_with($host, '.youtu.be')) {
            return preg_match('~^/[^/?#]+/?$~', $path) === 1;
        }

        if ($path === '/watch' || $path === '/watch/') {
            parse_str((string)(parse_url($url, PHP_URL_QUERY) ?? ''), $query);
            return !empty($query['v']);
        }

        return preg_match('~^/(?:shorts|embed|live)/[^/?#]+/?$~i', $path) === 1;
    }

    private function isFacebookMediaUrl(string $url): bool
    {
        $host = $this->getUrlHost($url);
        if ($host === null || !$this->isFacebookHost($host)) {
            return false;
        }

        if ($host === 'fb.watch' || str_ends_with($host, '.fb.watch')) {
            return preg_match('~^/[^/?#]+/?$~', $this->getUrlPath($url)) === 1;
        }

        $path = $this->getUrlPath($url);
        if (rtrim($path, '/') === '/watch' || $path === '/video.php') {
            parse_str((string)(parse_url($url, PHP_URL_QUERY) ?? ''), $query);
            return !empty($query['v']);
        }

        return preg_match('~/(?:videos|reel)/[^/?#]+/?$~i', $path) === 1
            || preg_match('~^/share/(?:v|r)/[^/?#]+/?$~i', $path) === 1;
    }

    private function isTikTokMediaUrl(string $url): bool
    {
        $host = $this->getUrlHost($url);
        if ($host === null || !$this->isTikTokHost($host)) {
            return false;
        }

        if (in_array($host, ['vm.tiktok.com', 'vt.tiktok.com'], true)) {
            return preg_match('~^/[^/?#]+/?$~', $this->getUrlPath($url)) === 1;
        }

        $path = $this->getUrlPath($url);
        return preg_match('~^/@[^/]+/(?:video|photo)/\d+/?$~i', $path) === 1
            || preg_match('~^/t/[^/?#]+/?$~i', $path) === 1
            || preg_match('~^/embed/v2/\d+/?$~i', $path) === 1;
    }

    private function isTwitterMediaUrl(string $url): bool
    {
        if (\kirde\KobametalBot\Helpers\ChatSettings::mediaFeature($url) !== 'media_twitter') { return false; }
        $path = $this->getUrlPath($url);
        return $this->getUrlHost($url) === 't.co'
            ? preg_match('~^/[A-Za-z0-9]+/?$~', $path) === 1
            : preg_match('~^/(?:[^/]+/status|i/status|i/web/status)/[0-9]+(?:/(?:photo|video)/[0-9]+)?/?$~', $path) === 1;
    }

    private function isPinterestMediaUrl(string $url): bool
    {
        if (\kirde\KobametalBot\Helpers\ChatSettings::mediaFeature($url) !== 'media_pinterest') { return false; }
        $path = $this->getUrlPath($url);
        return $this->getUrlHost($url) === 'pin.it'
            ? preg_match('~^/[A-Za-z0-9_-]+/?$~', $path) === 1
            : preg_match('~^/pin/[0-9]+/?$~', $path) === 1;
    }

    private function hasSupportedHost(string $url): bool
    {
        $host = $this->getUrlHost($url);
        if ($host === null) {
            return false;
        }

        return $this->isInstagramHost($host)
            || $this->isYoutubeHost($host)
            || $this->isFacebookHost($host)
            || $this->isTikTokHost($host)
            || in_array(\kirde\KobametalBot\Helpers\ChatSettings::mediaFeature($url), ['media_twitter','media_pinterest'], true);
    }

    private function isInstagramHost(string $host): bool
    {
        return $host === 'instagram.com'
            || str_ends_with($host, '.instagram.com');
    }

    private function isYoutubeHost(string $host): bool
    {
        return $host === 'youtube.com'
            || str_ends_with($host, '.youtube.com')
            || $host === 'youtu.be'
            || str_ends_with($host, '.youtu.be');
    }

    private function isFacebookHost(string $host): bool
    {
        return $host === 'facebook.com'
            || str_ends_with($host, '.facebook.com')
            || $host === 'fb.watch'
            || str_ends_with($host, '.fb.watch');
    }

    private function isTikTokHost(string $host): bool
    {
        return $host === 'tiktok.com'
            || str_ends_with($host, '.tiktok.com');
    }

    private function getUrlHost(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        return strtolower($host);
    }

    private function getUrlPath(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        return is_string($path) ? $path : '';
    }

    /**
     * Get all URLs from text_link entities (inline links) as a space-separated string.
     */
    private function getEntityUrls(IncomingMessage $message): string
    {
        return implode(' ', $this->extractTextLinkUrls($message->data['message'] ?? []));
    }

    private function extractTextLinkUrls(array $message): array
    {
        $urls = [];
        $entitySources = [
            $message['entities'] ?? [],
            $message['caption_entities'] ?? [],
        ];
        foreach ($entitySources as $entities) {
            foreach ($entities as $entity) {
                if (isset($entity['type']) && $entity['type'] === 'text_link' && !empty($entity['url'])) {
                    $urls[] = $entity['url'];
                }
            }
        }
        return $urls;
    }

    /**
     * Retry at most one queued source after the foreground message is handled.
     */
    public function processPendingDownloads(): void
    {
        $cache = new CacheHelper();
        // The cooldown is not a lease: rotating a key or concurrent webhooks can
        // both enter it. Hold a bot-scoped worker lease through download + upload.
        $cache->withLock(self::PENDING_DOWNLOADS_CACHE_KEY . '_worker', function () use ($cache): void {
            $this->processPendingDownloadsLocked($cache);
        }, false);
    }

    private function processPendingDownloadsLocked(CacheHelper $cache): void
    {
        $pending = $cache->get(self::PENDING_DOWNLOADS_CACHE_KEY);
        if (empty($pending)) {
            return;
        }

        // Normalize under the short queue-mutation lock. New arrivals remain
        // writable while a worker is downloading or uploading a large file.
        $pending = $cache->withLock(self::PENDING_DOWNLOADS_CACHE_KEY, function () use ($cache): array {
            $unique = [];
            $queued = $cache->get(self::PENDING_DOWNLOADS_CACHE_KEY) ?? [];
            foreach ($queued as $item) {
                $unique[$item['chat_id'] . '_' . $item['message_id'] . '_' . md5($item['url'])] = $item;
            }
            $items = array_values($unique);
            if ($items !== $queued) { $this->updatePendingCache($cache, $items); }
            return $items;
        });

        // A Story waiting for RapidAPI quota must not stall older LibreGet work.
        // Check the shared key pool at most once and still process just one item.
        $quotaReady = null;
        foreach ($pending as $item) {
            $rapidApi = $this->downloaderFor($item['url']) === 'rapidapi';
            if ($rapidApi && !($quotaReady ??= $this->quotaRetryReady($cache))) { continue; }
            $done = $this->retryPendingItem($item);
            if ($done === null) { continue; }
            if ($done) { $this->acknowledgePendingDownload($cache, $item); }
            else { $this->rememberQuotaRejection($cache); }
            return;
        }
    }

    private function acknowledgePendingDownload(CacheHelper $cache, array $item): void
    {
        // Acknowledge only this source against the latest queue, never
        // overwrite new arrivals with the worker's stale snapshot.
        $cache->withLock(self::PENDING_DOWNLOADS_CACHE_KEY, function () use ($cache, $item): void {
            $latest = $cache->get(self::PENDING_DOWNLOADS_CACHE_KEY) ?? [];
            $latest = array_filter($latest, static fn(array $queued): bool =>
                (string)$queued['chat_id'] !== (string)$item['chat_id']
                || (string)$queued['message_id'] !== (string)$item['message_id']
                || $queued['url'] !== $item['url']);
            $this->updatePendingCache($cache, array_values($latest));
        });
    }

    private function quotaKeyHash(): string
    {
        $config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
        return hash('sha256', json_encode(Instagram::configuredApiKeys($config))
            . Instagram::selectApiKey($config, $this->bot->getState('instaDownloaderRapidApiKey')));
    }

    private function quotaRetryReady(CacheHelper $cache): bool
    {
        return time() - (int)$cache->get('last_quota_retry_time') >= 300
            || $this->quotaKeyHash() !== $cache->get('last_tried_api_key');
    }

    private function rememberQuotaRejection(CacheHelper $cache): void
    {
        $cache->set('last_tried_api_key', $this->quotaKeyHash(), self::PENDING_DOWNLOADS_TTL);
        $cache->set('last_quota_retry_time', time(), self::PENDING_DOWNLOADS_TTL);
    }

    /**
     * Helper to update the pending downloads cache.
     */
    private function updatePendingCache(CacheHelper $cache, array $pending): void
    {
        if (!empty($pending)) {
            $cache->set(self::PENDING_DOWNLOADS_CACHE_KEY, $pending, self::PENDING_DOWNLOADS_TTL);
        } else {
            $cache->delete(self::PENDING_DOWNLOADS_CACHE_KEY);
        }
    }

    /** Remove completed items, stop on provider quota, skip locally limited chats. */
    private function retryPendingItem(array $item): ?bool
    {
        if (!$this->bot->downloadSourceAllowed($item['download_source'] ?? [], $item['chat_id'])) { return true; }
        $url = $item['url'];
        if (!$this->bot->chatMediaEnabled($url, $item['chat_id'], (int)($item['time'] ?? 1))) { return true; }
        $download = $this->downloadMediaForUrl($url, true, $item['chat_id'], pending: $item);
        if ($download['status'] === 'queued') { return true; }
        if (!$this->bot->chatMediaEnabled($url, $item['chat_id'], (int)($item['time'] ?? 1))) { return true; }

        if ($download['status'] === 'limited') { return null; }
        if ($download['status'] === 'quota') {
            return false;
        }
        if ($download['status'] === 'unsupported') {
            $this->withBotContext($item['chat_id'], $item['message_id'], function () use ($url): void {
                $this->bot->releaseSourceMessageAction('media_download', $url);
            });
            return true;
        }

        $this->withBotContext($item['chat_id'], $item['message_id'], function () use ($download, $url): void {
            if ($download['status'] !== 'success') {
                $this->bot->releaseSourceMessageAction('media_download', $url);
                if ($download['status'] === 'restricted') {
                    $this->sendRestrictionMessage($download['message']);
                } else {
                    $this->sendRetryMessage($download['message']);
                }
                return;
            }

            $sent = $this->sendDownloadedMedia($download, $url);
            if (!$sent) {
                $this->bot->releaseSourceMessageAction('media_download', $url);
                if ($sent === false && $this->bot->chatMediaEnabled($url)) { $this->sendRetryMessage($this->lastDownloadError); }
            }
        }, $item['message_thread_id'] ?? null);

        return true;
    }

    /** Reserve before contacting RapidAPI, including failed attempts, edits and retries. */
    private function admitStoryLookup(int|string $chatId): bool
    {
        $cache = new CacheHelper();
        $key = 'instagram_story_lookups_'.$chatId;
        return $cache->withLock('instagram_story_admission', static function () use ($cache, $key): bool {
            $now = time();
            $recent = array_values(array_filter($cache->get($key) ?? [], static fn(int $at) => $at > $now - 3600));
            if (count($recent) >= self::STORY_LOOKUPS_PER_CHAT_HOUR) { return false; }
            $recent[] = $now;
            $cache->set($key, $recent, 3600);
            return true;
        });
    }

    private function downloadMediaForUrl(string $url, bool $background = false, int|string|null $sourceChat = null,
        ?array $source = null, int $retry = 0, ?array $pending = null): array
    {
        try {
            // Revalidate old queue entries too. Never switch providers on failure.
            $downloader = $this->downloaderFor($url);
            if ($downloader === 'nas') {
                $source ??= $this->bot->incomingMessage->data['message'] ?? [];
                $item = $pending ?? [
                    'url'=>$url, 'chat_id'=>$this->bot->chatId, 'message_id'=>$this->bot->messageId,
                    // A retry is requested by the person pressing the button. Never
                    // charge an unrelated incoming update for older quota work.
                    'requester_id'=>$retry ? $this->bot->userId
                        : ($source['sender_chat']['id'] ?? $source['from']['id'] ?? $this->bot->userId),
                    'message_thread_id'=>!empty($source['is_topic_message']) ? ($source['message_thread_id'] ?? null) : null,
                    'time'=>time(), 'download_source'=>$source,
                ];
                if (!$this->bot->downloadSourceAllowed($item['download_source'] ?? [], $item['chat_id'])) {
                    return ['status'=>'unsupported'];
                }
                return YoutubeQueue::enqueue($item, $retry, $this->bot->botName) ? ['status'=>'queued']
                    : ['status'=>'error', 'message'=>'The download queue is full. Retry later.'];
            }
            if ($downloader === 'disabled') {
                return ['status' => 'error', 'message' => 'Instagram Stories downloads are disabled. Ask the bot operator to enable them, then retry.'];
            }
            if ($downloader === 'libreget') {
                $normalized = $this->normalizeDownloadableUrl($url);
                if ($normalized === null) {
                    return ['status' => 'unsupported', 'message' => 'Unsupported media URL'];
                }
                $chatId = (int)($sourceChat ?? $this->bot->chatId);
                if ($pending !== null) {
                    // Legacy quota items may only identify the original chat.
                    $saved = $pending['download_source'] ?? [];
                    $requester = $pending['requester_id'] ?? $saved['sender_chat']['id'] ?? $saved['from']['id'] ?? $chatId;
                } else {
                    $source ??= $this->bot->incomingMessage->data['message'] ?? [];
                    $requester = $retry ? $this->bot->userId
                        : ($source['sender_chat']['id'] ?? $source['from']['id'] ?? $this->bot->userId);
                }
                $result = $this->downloadWithLibreGet($normalized, (int)$requester, $chatId);
                if (empty($result['media'])) {
                    return ['status' => 'error', 'message' => 'LibreGet returned no media'];
                }
                return [
                    'status' => 'success',
                    'message' => '',
                    'media' => $result['media'],
                    'resolved_url' => $result['resolved_url'] ?? $normalized,
                    'caption' => $this->buildCaption($result),
                ];
            }
            if (\kirde\KobametalBot\Helpers\SocialMediaV3::requestUrl($url) === null) {
                return ['status' => 'unsupported', 'message' => 'Unsupported media URL'];
            }
            $storyId = MediaLink::instagramStoryId($url);
            if ($storyId !== null && !$this->admitStoryLookup($sourceChat ?? $this->bot->chatId)) {
                return ['status' => 'limited', 'message' => 'This chat reached its hourly Instagram Stories limit. Retry later.'];
            }
            $instagram = $this->createInstagram($url);
            $meta = $instagram->getMeta();
            // Report one summary per lookup, including manual retries. Do not
            // repeat exhaustion every five minutes during queue recovery.
            $notice = $instagram->rotationNotice();
            if ($notice !== '' && (!$background || !empty($meta['success']))) {
                try {
                    $this->bot->sendToDev($notice);
                } catch (\Throwable $error) {
                    $this->bot->log('Downloader rotation notification failed');
                }
            }

            if (!is_array($meta)) {
                return [
                    'status' => 'error',
                    'message' => 'Failed to fetch Instagram data',
                ];
            }

            if ($this->hasDownloadError($meta)) {
                $message = DownloadError::metadata($meta, $this->bot->t('downloads.failed'));

                return [
                    'status' => $this->isQuotaError($message) ? 'quota' : 'error',
                    'message' => $message,
                ];
            }

            $media = $instagram->downloadAllMedia();
            if (empty($media)) {
                return [
                    'status' => 'error',
                    'message' => $instagram->getLastError() ?: DownloadError::metadata($meta, $this->bot->t('downloads.failed')),
                ];
            }

            return [
                'status' => 'success',
                'message' => '',
                'media' => $media,
                'resolved_url' => $storyId === null ? null : 'instagram:story:'.$storyId,
                'caption' => $this->buildCaption($meta),
            ];
        } catch (\Throwable $error) {
            if (($downloader ?? null) === 'libreget' && $error instanceof \RuntimeException
                && $error->getCode() === LibreGetJob::AUDIENCE_RESTRICTED) {
                return ['status'=>'restricted', 'message'=>$error->getMessage()];
            }
            return ['status' => 'error', 'message' => DownloadError::text($error, $this->bot->t('downloads.unknown_error'))];
        }
    }

    private function hasDownloadError(array $meta): bool
    {
        return (isset($meta['success']) && (int)$meta['success'] !== 1)
            || (!empty($meta['message']) && empty($meta['links']));
    }

    private function isQuotaError(string $message): bool
    {
        return stripos($message, 'MONTHLY quota') !== false;
    }

    private function queuePendingDownload(string $url): bool
    {
        $cache = new CacheHelper();
        return $cache->withLock(self::PENDING_DOWNLOADS_CACHE_KEY, function () use ($cache, $url): bool {
            $pending = $cache->get(self::PENDING_DOWNLOADS_CACHE_KEY) ?? [];

            $inChat = 0;
            foreach ($pending as $item) {
                if ($item['chat_id'] != $this->bot->chatId) { continue; }
                if ($item['message_id'] == $this->bot->messageId && $item['url'] === $url) { return true; }
                ++$inChat;
            }
            if ($inChat >= self::MAX_PENDING_PER_CHAT || count($pending) >= self::MAX_PENDING_PER_BOT) { return false; }

            $source = $this->bot->incomingMessage->data['message'] ?? [];
            $pending[] = [
                ...($this->isYoutubeMediaUrl($url) || ($this->isInstagramMediaUrl($url) && MediaLink::instagramStoryId($url) === null)
                    ? ['requester_id'=>$source['sender_chat']['id'] ?? $this->bot->userId] : []),
                'chat_id' => $this->bot->chatId,
                'message_id' => $this->bot->messageId,
                'message_thread_id' => !empty($source['is_topic_message']) ? ($source['message_thread_id'] ?? null) : null,
                'url' => $url,
                'time' => time(),
                'download_source' => array_intersect_key($source, array_flip(['chat','sender_chat','is_automatic_forward'])),
            ];

            $cache->set(self::PENDING_DOWNLOADS_CACHE_KEY, $pending, self::PENDING_DOWNLOADS_TTL);
            return true;
        });
    }

    /** Only the server-side worker restores the original reply context. */
    public function youtubeAllowed(array $job): bool
    {
        $waiting = $job['attempts'] === 0 && array_key_exists('expires_at', $job) && $job['expires_at'] === null;
        $feature = \kirde\KobametalBot\Helpers\ChatSettings::mediaFeature($job['canonical']);
        return in_array($feature, ['media_youtube','media_threads'], true)
            && ($waiting || ($job['expires_at'] ?? 0) > time())
            && $this->bot->botName === $job['bot_name'] && $this->bot->usesYoutubeNas()
            && $this->bot->featureAvailable($feature, $job['chat_id'])
            && $this->bot->downloadSourceAllowed($job['download_source'], $job['chat_id'])
            && $this->bot->chatMediaEnabled($job['canonical'], $job['chat_id'], $job['time']);
    }

    public function finishNas(array $job, ?array $download, string $failure, bool $retryable): void
    {
        $this->withBotContext($job['chat_id'], $job['message_id'], function () use ($job, $download, $failure, $retryable): void {
            if ($this->bot->botName !== $job['bot_name']) { throw new \LogicException('Mismatched job owner'); }
            $allowed = $this->youtubeAllowed($job);
            if ($allowed && $download !== null) {
                $download['caption'] = $this->buildCaption($download);
                $sent = $this->sendDownloadedMedia($download, $job['canonical']);
                if ($sent === true) { return; }
            }
            $this->bot->releaseSourceMessageAction('media_download', $job['url']);
            if (!$allowed || !$this->youtubeAllowed($job)) { return; }
            if (!$retryable) {
                $this->sendRestrictionMessage($failure);
                return;
            }
            $this->sendRetryMessage($this->lastDownloadError ?: $failure, $job['retry']);
        }, $job['message_thread_id']);
    }

    private function sendRestrictionMessage(string $message): void
    {
        // The normal failure heading also suggests trying again.
        $this->bot->sendMessage($this->bot->t('downloads.error', ['error'=>$message]),
            $this->pendingReplyParams + ['reply'=>true]);
    }

    private function sendRetryMessage(string $message, int $retry = 0): void
    {
        $params = $this->pendingReplyParams + ['parse_mode'=>'html', 'reply'=>true];
        $heading = $retry >= self::RETRY_LIMIT ? 'downloads.attempts_exhausted' : 'downloads.failed';
        if ($retry < self::RETRY_LIMIT) {
            $params['reply_markup'] = json_encode(['inline_keyboard'=>[[[
                'text'=>$this->bot->t('common.retry'), 'callback_data'=>$retry ? 'retry_insta_'.($retry + 1) : 'retry_insta',
            ]]]]);
        }
        $this->bot->sendMessage(DownloadError::notice($this->bot, $this->bot->t($heading), $message), $params);
    }

    private function buildCaption(array $meta): string
    {
        $caption = trim(StringsHelper::removeHashtags($meta['title'] ?? ''));
        $caption = StringsHelper::truncate($caption, 950);

        if ($caption === '') {
            return '';
        }

        // Titles are plain text from the source site, sometimes with entities.
        $caption = html_entity_decode($caption, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return '<blockquote expandable>' . htmlspecialchars($caption, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</blockquote>';
    }

    /** A null result leaves delivery and any failure notice to the worker already uploading this post. */
    private function sendDownloadedMedia(array $download, string $sourceUrl): ?bool
    {
        if (!isset($download['resolved_url'])) { return $this->sendMediaChunks($download, $sourceUrl); }
        // An edit can acquire its own source claim for an alias while a chunk is in flight.
        // Only inspect chunk acknowledgements while holding the same bot/message/post lock.
        $key = 'media_delivery_'.$this->bot->chatId.'_'.$this->bot->messageId.'_'.$download['resolved_url'];
        $sent = (new CacheHelper())->withLock($key, fn() => $this->sendMediaChunks($download, $sourceUrl), false);
        if ($sent === null) { $this->lastDownloadError = 'This post is still uploading. Retry shortly.'; }
        return $sent;
    }

    private function sendMediaChunks(array $download, string $sourceUrl): bool
    {
        try {
            $chunks = array_chunk($download['media'], 10);
            // Keep the original reservation for existing edits and queued links.
            // Short links and direct equivalents share delivery acknowledgements.
            $identity = $download['resolved_url'] ?? $sourceUrl;
            $track = isset($download['resolved_url']) || count($chunks) > 1;
            foreach ($chunks as $chunkIdx => $chunk) {
                if (!$this->bot->chatMediaEnabled($sourceUrl)) { return false; }
                // A failed later group releases the link for retry. Keep each
                // acknowledged group so a retry never republishes its siblings.
                $action = 'media_chunk_' . $chunkIdx;
                if ($track && !$this->bot->claimSourceMessageAction($action, $identity)) { continue; }
                $sent = false;
                try {
                    $sent = $this->sendMediaChunk($chunk, $chunkIdx === 0 ? $download['caption'] : '');
                    if (!$sent) { return false; }
                } finally {
                    if (!$sent && $track) {
                        $this->bot->releaseSourceMessageAction($action, $identity);
                    }
                }
            }
            return $chunks !== [];
        } catch (\Throwable $error) {
            $this->lastDownloadError = DownloadError::text($error, $this->bot->t('downloads.telegram_media_failed'));
            return false;
        }
    }

    private function sendMediaChunk(array $chunk, string $caption): bool
    {
        // Telegram accepts groups of two to ten. A singleton tail needs its own send.
        if (count($chunk) === 1) { return $this->sendSingleMedia($chunk[0], $caption); }
        $params = $this->pendingReplyParams + ['reply' => true];
        if ($caption !== '') { $params['caption'] = $caption; $params['parse_mode'] = 'html'; }
        $this->bot->sendChatAction($this->hasVideo($chunk) ? 'upload_video' : 'upload_photo', $this->pendingReplyParams);
        return $this->confirmedMediaDelivery($this->bot->sendMediaGroup($chunk, $params));
    }

    private function confirmedMediaDelivery(mixed $response): bool
    {
        if (is_array($response) && !empty($response['ok'])) { return true; }
        $this->lastDownloadError = DownloadError::text(is_array($response) ? ($response['description'] ?? '') : '', $this->bot->t('downloads.telegram_media_failed'));
        return false;
    }

    private function sendSingleMedia(array $item, string $caption): bool
    {
        if ($item['type'] === 'video') {
            $this->bot->sendChatAction('upload_video', $this->pendingReplyParams);
            return $this->confirmedMediaDelivery($this->bot->sendVideo($item['path'], $this->pendingReplyParams + [
                'reply' => true, 'caption' => $caption, 'parse_mode' => 'html', 'supports_streaming' => 'true',
                'width' => (string)($item['width'] ?? ''), 'height' => (string)($item['height'] ?? ''),
                'duration' => (string)($item['duration'] ?? ''),
            ]));
        }
        $this->bot->sendChatAction('upload_photo', $this->pendingReplyParams);
        return $this->confirmedMediaDelivery($this->bot->sendPhoto($item['path'], $this->pendingReplyParams + [
            'reply' => true, 'caption' => $caption, 'parse_mode' => 'html', 'source_kind' => 'instagram',
        ]));
    }

    private function hasVideo(array $media): bool
    {
        foreach ($media as $item) {
            if (($item['type'] ?? null) === 'video') {
                return true;
            }
        }

        return false;
    }

    private function withBotContext($chatId, $messageId, callable $callback, ?int $threadId = null): void
    {
        $origChatId = $this->bot->chatId;
        $origMessageId = $this->bot->messageId;
        $origParams = $this->pendingReplyParams;

        $this->bot->chatId = $chatId;
        $this->bot->messageId = $messageId;
        $this->pendingReplyParams = ['message_thread_id' => $threadId];

        try {
            $callback();
        } finally {
            $this->bot->chatId = $origChatId;
            $this->bot->messageId = $origMessageId;
            $this->pendingReplyParams = $origParams;
        }
    }

    protected function usesLibreGet(): bool
    {
        return MediaDownloader::usesLibreGet();
    }

    protected function downloadWithLibreGet(string $url, int $requesterId, int $chatId): array
    {
        return LibreGet::download($url, $requesterId, $chatId);
    }

    protected function createInstagram($url): Instagram
    {
        return new Instagram($url, $this->bot);
    }
}
