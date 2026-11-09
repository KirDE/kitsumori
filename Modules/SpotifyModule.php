<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Spotify;
use kirde\KobametalBot\Helpers\DownloadError;

class SpotifyModule extends Module
{
    private string $lastDownloadError = '';

    public function getName(): string
    {
        return 'spotify';
    }

    public function getCommands(): array
    {
        return [];
    }

    public function getDescription(): string
    {
        return $this->bot->t('help.spotify');
    }

    public function shouldHandle(IncomingMessage $message): bool
    {
        if (!$this->bot->downloadSourceAllowed($message->data['message'] ?? [])) { return false; }
        $text = $message->data['message']['text'] ?? $message->data['message']['caption'] ?? '';
        // Detection must be local: short-link resolution belongs to the download
        // path, after the silent chat restriction has been checked.
        foreach ($this->extractCandidateUrls($text, $message) as $url) {
            if ($this->isSpotifyTrackUrl($url) || $this->isShortSpotifyUrl($url)) {
                return true;
            }
        }
        return false;
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if (!$this->shouldHandle($message) || !$this->bot->chatFeatureEnabled('media_spotify')) return;
        
        $text = $message->data['message']['text'] ?? $message->data['message']['caption'] ?? '';
        $this->spotifyDownload($text, $message);
    }

    public function spotifyDownload($text, ?IncomingMessage $incomingMessage = null)
    {
        foreach ($this->extractUrls($text, $incomingMessage) as $url) {
            $result = $this->downloadTrack($url);
            if (!empty($result['disabled'])) { return; }
            if (isset($result['error'])) {
                $keyboard = json_encode(['inline_keyboard' => [[['text' => $this->bot->t('common.retry'), 'callback_data' => 'retry_spotify']]]]);
                $this->bot->sendMessage(DownloadError::notice($this->bot, $this->bot->t('downloads.spotify_failed'), $result['error']),
                    ['reply' => true, 'parse_mode' => 'html', 'reply_markup' => $keyboard]);
                continue;
            }
            if (!$this->sendTrack($result)) {
                $keyboard = json_encode(['inline_keyboard' => [[['text' => $this->bot->t('common.retry'), 'callback_data' => 'retry_spotify']]]]);
                $this->bot->sendMessage(DownloadError::notice($this->bot, $this->bot->t('downloads.failed'), $this->lastDownloadError), ['reply' => true, 'parse_mode' => 'html', 'reply_markup' => $keyboard]);
            }
        }
    }

    private function downloadTrack(string $url): array
    {
        try {
            $spotify = $this->createSpotify($url);
            $meta = $spotify->getMeta();
            if (!$this->bot->chatFeatureEnabled('media_spotify')) { return ['disabled' => true]; }
            if (!is_array($meta) || (int)($meta['success'] ?? 0) !== 1) {
                return ['error' => DownloadError::metadata($meta, $this->bot->t('downloads.spotify_failed'))];
            }
            if (empty($meta['data']['downloadLink'])) {
                return ['error' => DownloadError::metadata($meta, $this->bot->t('downloads.pending'))];
            }
            $track = $spotify->download();
            if (!$this->bot->chatFeatureEnabled('media_spotify')) { return ['disabled' => true]; }
            if (!$track) { return ['error' => $this->bot->t('downloads.failed')]; }
            $params = ['reply' => true, 'title' => $meta['data']['title'] ?? '', 'performer' => $meta['data']['artists'] ?? $meta['data']['artist'] ?? ''];
            // The API's duration can be milliseconds or stale. Only send seconds
            // measured from the downloaded file; otherwise let Telegram probe it.
            $duration = $spotify->getDownloadedDuration();
            if ($duration !== null && $duration > 0) { $params['duration'] = $duration; }
            return ['track' => $track, 'params' => $params];
        } catch (\Throwable $e) {
            if (!$this->bot->chatFeatureEnabled('media_spotify')) { return ['disabled' => true]; }
            return ['error' => DownloadError::text($e, $this->bot->t('downloads.unknown_error'))];
        }
    }

    private function sendTrack(array $result): bool
    {
        try {
            $reply = $this->bot->sendAudio($result['track'], $result['params']);
            if (!is_array($reply) || empty($reply['ok'])) {
                $this->lastDownloadError = DownloadError::text(is_array($reply) ? ($reply['description'] ?? '') : '', $this->bot->t('downloads.telegram_failed'));
                return false;
            }
            return true;
        } catch (\Throwable $error) {
            $this->lastDownloadError = DownloadError::text($error, $this->bot->t('downloads.telegram_failed'));
            return false;
        }
    }

    protected function createSpotify(string $url): Spotify
    {
        return new Spotify($url);
    }

    /**
     * Handle callback queries (retry button).
     */
    public function handleCallback(string $callbackData, array $callbackQuery): bool
    {
        if (strpos($callbackData, 'retry_spotify') !== 0) {
            return false;
        }
        $this->lastDownloadError = '';
        if (!$this->bot->downloadSourceAllowed($callbackQuery['message']['reply_to_message'] ?? [], $callbackQuery['message']['chat']['id'] ?? null)) { return true; }
        if (!$this->bot->chatFeatureEnabled('media_spotify')) { return true; }

        $message = $callbackQuery['message'] ?? [];
        $errorMsgId = $message['message_id'] ?? null;
        $errorChatId = $message['chat']['id'] ?? $this->bot->chatId;

        $retryCount = 1;
        if (preg_match('/retry_spotify_(\d+)/', $callbackData, $rm)) {
            $retryCount = max(1, (int)$rm[1]);
        }

        if ($retryCount > 5) {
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
            $this->bot->editMessageText($errorChatId, $errorMsgId, $this->bot->t('downloads.link_missing', [], $errorChatId));
            return true;
        }

        // Remove button immediately and show progress
        $this->bot->editMessageText($errorChatId, $errorMsgId, $this->bot->t('downloads.retrying', ['count' => $retryCount], $errorChatId));

        // Try to download
        $success = $this->retryDownload($originalText);
        if (!$this->bot->chatFeatureEnabled('media_spotify')) { return true; }

        if ($success) {
            $this->bot->deleteMessage($errorChatId, $errorMsgId);
        } else {
            $nextRetry = $retryCount + 1;
            if ($nextRetry > 5) {
                $this->bot->editMessageText($errorChatId, $errorMsgId, DownloadError::notice($this->bot, $this->bot->t('downloads.attempts_exhausted', [], $errorChatId), $this->lastDownloadError ?: DownloadError::previous($message['text'] ?? ''), $errorChatId));
            } else {
                $keyboard = json_encode(['inline_keyboard' => [[['text' => $this->bot->t('common.retry_count', ['count' => $retryCount], $errorChatId), 'callback_data' => "retry_spotify_$nextRetry"]]]]);
                $this->bot->editMessageText($errorChatId, $errorMsgId, DownloadError::notice($this->bot, $this->bot->t('downloads.attempt_failed', ['count' => $retryCount], $errorChatId), $this->lastDownloadError, $errorChatId), ['reply_markup' => $keyboard]);
            }
        }

        return true;
    }

    /**
     * Retry download from text with URLs. Returns true on success, false on failure.
     */
    public function retryDownload(string $text): bool
    {
        $this->lastDownloadError = '';
        foreach ($this->extractUrls($text) as $url) {
            $result = $this->downloadTrack($url);
            if (!empty($result['disabled'])) { return false; }
            if (isset($result['error'])) { $this->lastDownloadError = $result['error']; continue; }
            if ($this->sendTrack($result)) { return true; }
        }
        return false;
    }

    /**
     * Extract URLs from plain text and from text_link entities.
     */
    private function extractUrls($text, ?IncomingMessage $incomingMessage = null)
    {
        if (!$this->bot->downloadSourceAllowed($incomingMessage?->data['message'] ?? null)) { return []; }
        if (!$this->bot->chatFeatureEnabled('media_spotify')) { return []; }
        $normalizedUrls = [];
        foreach ($this->extractCandidateUrls($text, $incomingMessage) as $url) {
            $normalizedUrl = $this->normalizeDownloadableUrl($url);
            if ($normalizedUrl !== null) {
                $normalizedUrls[] = $normalizedUrl;
            }
        }

        return array_values(array_unique($normalizedUrls));
    }

    /** Collect link candidates without performing any network requests. */
    private function extractCandidateUrls($text, ?IncomingMessage $incomingMessage = null): array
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

        return array_values(array_unique($urls));
    }

    /**
     * Check if the URL is downloadable by this module.
     */
    private function normalizeDownloadableUrl(string $url): ?string
    {
        if (!$this->isSpotifyUrl($url)) {
            return null;
        }

        if ($this->isSpotifyTrackUrl($url)) {
            return $url;
        }

        if (!$this->isShortSpotifyUrl($url)) {
            return null;
        }

        $resolvedUrl = $this->resolveFinalUrl($url);
        if ($resolvedUrl === null || !$this->isSpotifyTrackUrl($resolvedUrl)) {
            return null;
        }

        return $resolvedUrl;
    }

    private function isSpotifyUrl(string $url): bool
    {
        $host = $this->getUrlHost($url);
        if ($host === null) {
            return false;
        }

        return str_contains($host, 'spotify.com')
            || $host === 'spotify.link'
            || str_ends_with($host, '.spotify.link')
            || $host === 'spotify.app.link'
            || str_ends_with($host, '.spotify.app.link')
            || $host === 'spoti.fi';
    }

    private function isSpotifyTrackUrl(string $url): bool
    {
        $host = $this->getUrlHost($url);
        $path = parse_url($url, PHP_URL_PATH) ?? '';

        if ($host !== 'open.spotify.com' && $host !== 'play.spotify.com') {
            return false;
        }

        return preg_match('~^/(?:intl-[a-z]{2}/)?track/[A-Za-z0-9]+/?$~i', $path) === 1;
    }

    private function isShortSpotifyUrl(string $url): bool
    {
        $host = $this->getUrlHost($url);
        if ($host === null) {
            return false;
        }

        return $host === 'spotify.link'
            || str_ends_with($host, '.spotify.link')
            || $host === 'spotify.app.link'
            || str_ends_with($host, '.spotify.app.link')
            || $host === 'spoti.fi';
    }

    private function getUrlHost(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        return strtolower($host);
    }

    private function resolveFinalUrl(string $url): ?string
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_NOBODY, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_exec($ch);
        $finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        return is_string($finalUrl) && $finalUrl !== '' ? $finalUrl : null;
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
}
