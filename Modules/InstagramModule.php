<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Instagram;
use kirde\KobametalBot\Helpers\StringsHelper;
use kirde\KobametalBot\Helpers\CacheHelper;

class InstagramModule extends Module
{

    public function getName(): string
    {
        return 'instagram';
    }

    public function getCommands(): array
    {
        return [];
    }

    public function getDescription(): string
    {
        return 'Загрузка видео/фото из Instagram, YouTube, TikTok и Facebook.';
    }

    public function shouldHandle(IncomingMessage $message): bool
    {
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

        $message = $callbackQuery['message'] ?? [];
        $errorMsgId = $message['message_id'] ?? null;
        $errorChatId = $message['chat']['id'] ?? $this->bot->chatId;

        // Parse retry attempt from callback_data: retry_insta or retry_insta_N
        $retryCount = 1;
        if (preg_match('/retry_insta_(\d+)/', $callbackData, $rm)) {
            $retryCount = (int)$rm[1];
        }

        if ($retryCount > 5) {
            $this->bot->editMessageText($errorChatId, $errorMsgId, "❌ Не удалось скачать после 5 попыток.");
            return true;
        }

        if (empty($message['reply_to_message'])) {
            $this->bot->editMessageText($errorChatId, $errorMsgId, "❌ Оригинальное сообщение не найдено.");
            return true;
        }

        if (isset($message['reply_to_message']['message_id'])) {
            $this->bot->messageId = $message['reply_to_message']['message_id'];
        }

        // Extract text + entity URLs from the original message
        $originalText = $message['reply_to_message']['text'] ?? $message['reply_to_message']['caption'] ?? '';
        $entitySources = [
            $message['reply_to_message']['entities'] ?? [],
            $message['reply_to_message']['caption_entities'] ?? [],
        ];
        foreach ($entitySources as $entities) {
            foreach ($entities as $entity) {
                if (isset($entity['type']) && $entity['type'] === 'text_link' && !empty($entity['url'])) {
                    $originalText .= ' ' . $entity['url'];
                }
            }
        }

        if (empty(trim($originalText))) {
            $this->bot->editMessageText($errorChatId, $errorMsgId, "❌ Не удалось найти ссылку.");
            return true;
        }

        // Remove button immediately and show progress
        $this->bot->editMessageText($errorChatId, $errorMsgId, "⏳ Пробую ещё раз ($retryCount/5)...");

        // Try to download
        $success = $this->retryDownload($originalText);

        if ($success) {
            $this->bot->deleteMessage($errorChatId, $errorMsgId);
        } else {
            $nextRetry = $retryCount + 1;
            if ($nextRetry > 5) {
                $this->bot->editMessageText($errorChatId, $errorMsgId, "❌ Не удалось скачать после 5 попыток.");
            } else {
                $keyboard = json_encode(['inline_keyboard' => [[['text' => "Retry ($retryCount/5)", 'callback_data' => "retry_insta_$nextRetry"]]]]);
                $this->bot->editMessageText($errorChatId, $errorMsgId, "❌ Попытка $retryCount/5 не удалась.", ['reply_markup' => $keyboard]);
            }
        }

        return true;
    }

    // Logic from Bot::instaDownload
    public function instaDownload($message, ?IncomingMessage $incomingMessage = null)
    {
        $urls = $this->extractUrls($message, $incomingMessage);
        foreach ($urls as $url) {
            $instagram = $this->createInstagram($url);
            $meta = $instagram->getMeta();
            if ((isset($meta['success']) && (int)$meta['success'] !== 1) || (!empty($meta['message']) && empty($meta['links']))) {
                if (!empty($meta['message']) && stripos($meta['message'], 'MONTHLY quota') !== false) {
                    $this->bot->sendToDev($meta['message'], $url);

                    $cache = new CacheHelper();
                    $pending = $cache->get('pending_quota_downloads') ?? [];
                    $exists = false;
                    foreach ($pending as $item) {
                        if ($item['chat_id'] == $this->bot->chatId && $item['message_id'] == $this->bot->messageId && $item['url'] === $url) {
                            $exists = true;
                            break;
                        }
                    }
                    if (!$exists) {
                        $pending[] = [
                            'chat_id' => $this->bot->chatId,
                            'message_id' => $this->bot->messageId,
                            'url' => $url,
                            'time' => time()
                        ];
                        $cache->set('pending_quota_downloads', $pending, 86400 * 30);
                    }
                    continue;
                }
                $keyboard = json_encode(['inline_keyboard' => [[['text' => 'Retry', 'callback_data' => 'retry_insta']]]]);
                $this->bot->sendMessage($meta['message'] ?? 'Failed to fetch Instagram data', ['reply' => true, 'reply_markup' => $keyboard]);
                continue;
            }

            $media = $instagram->downloadAllMedia();
            if (empty($media)) {
                $keyboard = json_encode(['inline_keyboard' => [[['text' => 'Retry', 'callback_data' => 'retry_insta']]]]);
                $this->bot->sendMessage($meta['message'] ?? 'Failed to download Instagram media', ['reply' => true, 'reply_markup' => $keyboard]);
                continue;
            }

            $caption = trim(StringsHelper::removeHashtags($meta['title'] ?? ''));
            $caption = StringsHelper::truncate($caption, 950);
            if ($caption !== '') {
                $caption = '<blockquote expandable>' . StringsHelper::sanitizeTelegramHtml($caption) . '</blockquote>';
            }

            if (count($media) === 1) {
                $item = $media[0];
                if ($item['type'] === 'video') {
                    $this->bot->sendChatAction('upload_video');
                    $this->bot->sendVideo($item['path'], [
                        'reply' => true,
                        'caption' => $caption,
                        'parse_mode' => 'html',
                        'supports_streaming' => 'true',
                        'width'  => (string)($item['width'] ?? ''),
                        'height' => (string)($item['height'] ?? ''),
                        'duration' => (string)($item['duration'] ?? ''),
                    ]);
                } else {
                    $this->bot->sendChatAction('upload_photo');
                    $this->bot->sendPhoto($item['path'], [
                        'reply' => true,
                        'caption' => $caption,
                        'parse_mode' => 'html',
                    ]);
                }
            } else {
                // Split into chunks of 10
                $chunks = array_chunk($media, 10);
                foreach ($chunks as $chunkIdx => $chunk) {
                    $chunkParam = ['reply' => true];
                    if ($chunkIdx === 0) {
                        $chunkParam['caption'] = $caption;
                        $chunkParam['parse_mode'] = 'html';
                    }

                    // Determine chat action based on contents
                    $hasVideo = false;
                    foreach ($chunk as $item) {
                        if ($item['type'] === 'video') {
                            $hasVideo = true;
                            break;
                        }
                    }
                    $this->bot->sendChatAction($hasVideo ? 'upload_video' : 'upload_photo');

                    $this->bot->sendMediaGroup($chunk, $chunkParam);
                }
            }
        }
    }

    /**
     * Retry download from text with URLs. Returns true on success, false on failure.
     * Does not send error messages — caller handles that.
     */
    public function retryDownload(string $text): bool
    {
        $urls = $this->extractUrls($text);
        foreach ($urls as $url) {
            $instagram = $this->createInstagram($url);
            $meta = $instagram->getMeta();
            if ((isset($meta['success']) && (int)$meta['success'] !== 1) || (!empty($meta['message']) && empty($meta['links']))) {
                continue;
            }

            $media = $instagram->downloadAllMedia();
            if (empty($media)) {
                continue;
            }

            $caption = trim(StringsHelper::removeHashtags($meta['title'] ?? ''));
            $caption = StringsHelper::truncate($caption, 950);
            if ($caption !== '') {
                $caption = '<blockquote expandable>' . StringsHelper::sanitizeTelegramHtml($caption) . '</blockquote>';
            }

            if (count($media) === 1) {
                $item = $media[0];
                if ($item['type'] === 'video') {
                    $this->bot->sendChatAction('upload_video');
                    $this->bot->sendVideo($item['path'], [
                        'reply' => true,
                        'caption' => $caption,
                        'parse_mode' => 'html',
                        'supports_streaming' => 'true',
                        'width'  => (string)($item['width'] ?? ''),
                        'height' => (string)($item['height'] ?? ''),
                        'duration' => (string)($item['duration'] ?? ''),
                    ]);
                } else {
                    $this->bot->sendChatAction('upload_photo');
                    $this->bot->sendPhoto($item['path'], [
                        'reply' => true,
                        'caption' => $caption,
                        'parse_mode' => 'html',
                    ]);
                }
            } else {
                $chunks = array_chunk($media, 10);
                foreach ($chunks as $chunkIdx => $chunk) {
                    $chunkParam = ['reply' => true];
                    if ($chunkIdx === 0) {
                        $chunkParam['caption'] = $caption;
                        $chunkParam['parse_mode'] = 'html';
                    }
                    $hasVideo = false;
                    foreach ($chunk as $item) {
                        if ($item['type'] === 'video') {
                            $hasVideo = true;
                            break;
                        }
                    }
                    $this->bot->sendChatAction($hasVideo ? 'upload_video' : 'upload_photo');
                    $this->bot->sendMediaGroup($chunk, $chunkParam);
                }
            }
            return true;
        }
        return false;
    }

    /**
     * Extract URLs from plain text and from text_link entities.
     */
    private function extractUrls($text, ?IncomingMessage $incomingMessage = null): array
    {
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
            if ($normalizedUrl !== null) {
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
        $url = trim($url, " \t\n\r\0\x0B.,!?;:)]}>\"'");

        if (!$this->hasSupportedHost($url)) {
            return null;
        }

        return $this->isSupportedMediaUrl($url) ? $url : null;
    }

    private function isSupportedMediaUrl(string $url): bool
    {
        return $this->isInstagramMediaUrl($url)
            || $this->isYoutubeMediaUrl($url)
            || $this->isFacebookMediaUrl($url)
            || $this->isTikTokMediaUrl($url);
    }

    private function isInstagramMediaUrl(string $url): bool
    {
        $host = $this->getUrlHost($url);
        if ($host === null || !$this->isInstagramHost($host)) {
            return false;
        }

        $path = $this->getUrlPath($url);
        return preg_match('~^/(?:p|reel|reels|tv)/[^/?#]+/?$~i', $path) === 1
            || preg_match('~^/stories/[^/?#]+/\d+/?$~i', $path) === 1;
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
        if ($path === '/watch' || $path === '/video.php') {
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
        return preg_match('~^/@[^/]+/video/\d+/?$~i', $path) === 1
            || preg_match('~^/t/[^/?#]+/?$~i', $path) === 1
            || preg_match('~^/embed/v2/\d+/?$~i', $path) === 1;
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
            || $this->isTikTokHost($host);
    }

    private function isInstagramHost(string $host): bool
    {
        return $host === 'instagram.com'
            || str_ends_with($host, '.instagram.com')
            || $host === 'ddinstagram.com'
            || str_ends_with($host, '.ddinstagram.com')
            || $host === 'kkinstagram.com'
            || str_ends_with($host, '.kkinstagram.com');
    }

    private function isYoutubeHost(string $host): bool
    {
        return $host === 'youtube.com'
            || str_ends_with($host, '.youtube.com')
            || $host === 'youtube-nocookie.com'
            || str_ends_with($host, '.youtube-nocookie.com')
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
        $urls = [];
        $entitySources = [
            $message->data['message']['entities'] ?? [],
            $message->data['message']['caption_entities'] ?? [],
        ];
        foreach ($entitySources as $entities) {
            foreach ($entities as $entity) {
                if (isset($entity['type']) && $entity['type'] === 'text_link' && !empty($entity['url'])) {
                    $urls[] = $entity['url'];
                }
            }
        }
        return implode(' ', $urls);
    }

    /**
     * Called on every incoming message. Triggers pending download processing if there are cached items.
     */
    public function preProcess(IncomingMessage $message): void
    {
        $this->processPendingDownloads();
    }

    /**
     * Retries any pending downloads cached during quota limitation.
     */
    public function processPendingDownloads(): void
    {
        $cache = new CacheHelper();
        $pending = $cache->get('pending_quota_downloads');
        if (empty($pending)) {
            return;
        }

        $config = include __DIR__ . '/../config.php';
        $currentApiKey = $config['instaDownloaderRapidApiKey'] ?? '';

        $lastApiKey = $cache->get('last_tried_api_key');
        $lastRetryTime = (int)$cache->get('last_quota_retry_time');

        $apiKeyChanged = ($currentApiKey !== $lastApiKey);
        $cooldownPassed = (time() - $lastRetryTime >= 300); // 5 minutes cooldown

        if (!$apiKeyChanged && !$cooldownPassed) {
            return;
        }

        $cache->set('last_tried_api_key', $currentApiKey, 86400 * 30);
        $cache->set('last_quota_retry_time', time(), 86400 * 30);

        // Deduplicate: keep only the latest entry for each (chat_id, url)
        $uniquePending = [];
        foreach ($pending as $item) {
            $key = $item['chat_id'] . '_' . md5($item['url']);
            $uniquePending[$key] = $item;
        }
        $pending = array_values($uniquePending);

        $remaining = $pending;
        foreach ($pending as $idx => $item) {
            $success = $this->retryPendingItem($item);
            if ($success) {
                // Remove from local remaining list and update cache immediately
                unset($remaining[$idx]);
                $this->updatePendingCache($cache, array_values($remaining));
            } else {
                // If it failed due to quota (returned false), stop processing the rest
                break;
            }
        }
    }

    /**
     * Helper to update the pending downloads cache.
     */
    private function updatePendingCache(CacheHelper $cache, array $pending): void
    {
        if (!empty($pending)) {
            $cache->set('pending_quota_downloads', $pending, 86400 * 30);
        } else {
            $cache->delete('pending_quota_downloads');
        }
    }

    /**
     * Retries a single pending item. Returns true if it should be removed from the queue.
     */
    private function retryPendingItem(array $item): bool
    {
        $url = $item['url'];
        $instagram = $this->createInstagram($url);
        $meta = $instagram->getMeta();

        if ((isset($meta['success']) && (int)$meta['success'] !== 1) || (!empty($meta['message']) && empty($meta['links']))) {
            if (!empty($meta['message']) && stripos($meta['message'], 'MONTHLY quota') !== false) {
                return false;
            }

            // Other error - send error to chat and remove from queue
            $origChatId = $this->bot->chatId;
            $origMessageId = $this->bot->messageId;

            $this->bot->chatId = $item['chat_id'];
            $this->bot->messageId = $item['message_id'];

            $keyboard = json_encode(['inline_keyboard' => [[['text' => 'Retry', 'callback_data' => 'retry_insta']]]]);
            $this->bot->sendMessage($meta['message'] ?? 'Failed to fetch Instagram data', ['reply' => true, 'reply_markup' => $keyboard]);

            $this->bot->chatId = $origChatId;
            $this->bot->messageId = $origMessageId;
            return true;
        }

        $media = $instagram->downloadAllMedia();

        $origChatId = $this->bot->chatId;
        $origMessageId = $this->bot->messageId;

        $this->bot->chatId = $item['chat_id'];
        $this->bot->messageId = $item['message_id'];

        if (empty($media)) {
            $keyboard = json_encode(['inline_keyboard' => [[['text' => 'Retry', 'callback_data' => 'retry_insta']]]]);
            $this->bot->sendMessage($meta['message'] ?? 'Failed to download Instagram media', ['reply' => true, 'reply_markup' => $keyboard]);
        } else {
            $caption = trim(StringsHelper::removeHashtags($meta['title'] ?? ''));
            $caption = StringsHelper::truncate($caption, 950);
            if ($caption !== '') {
                $caption = '<blockquote expandable>' . StringsHelper::sanitizeTelegramHtml($caption) . '</blockquote>';
            }

            if (count($media) === 1) {
                $mediaItem = $media[0];
                if ($mediaItem['type'] === 'video') {
                    $this->bot->sendChatAction('upload_video');
                    $this->bot->sendVideo($mediaItem['path'], [
                        'reply' => true,
                        'caption' => $caption,
                        'parse_mode' => 'html',
                        'supports_streaming' => 'true',
                        'width'  => (string)($mediaItem['width'] ?? ''),
                        'height' => (string)($mediaItem['height'] ?? ''),
                        'duration' => (string)($mediaItem['duration'] ?? ''),
                    ]);
                } else {
                    $this->bot->sendChatAction('upload_photo');
                    $this->bot->sendPhoto($mediaItem['path'], [
                        'reply' => true,
                        'caption' => $caption,
                        'parse_mode' => 'html',
                    ]);
                }
            } else {
                $chunks = array_chunk($media, 10);
                foreach ($chunks as $chunkIdx => $chunk) {
                    $chunkParam = ['reply' => true];
                    if ($chunkIdx === 0) {
                        $chunkParam['caption'] = $caption;
                        $chunkParam['parse_mode'] = 'html';
                    }
                    $hasVideo = false;
                    foreach ($chunk as $mediaItem) {
                        if ($mediaItem['type'] === 'video') {
                            $hasVideo = true;
                            break;
                        }
                    }
                    $this->bot->sendChatAction($hasVideo ? 'upload_video' : 'upload_photo');
                    $this->bot->sendMediaGroup($chunk, $chunkParam);
                }
            }
        }

        $this->bot->chatId = $origChatId;
        $this->bot->messageId = $origMessageId;
        return true;
    }

    /**
     * Factory method for Instagram downloader instance (overridable in tests).
     */
    protected function createInstagram($url): Instagram
    {
        return new Instagram($url, $this->bot);
    }
}
