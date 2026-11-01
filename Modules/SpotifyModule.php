<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Spotify;

class SpotifyModule extends Module
{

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
        $urls = $this->extractUrls($text, $incomingMessage);

        foreach ($urls as $url) {
            $spotify = new Spotify($url);
            $meta = $spotify->getMeta();
            if (!$this->bot->chatFeatureEnabled('media_spotify')) { return; }
            if ($meta['success'] != 1) {
                $msg = $this->bot->t('downloads.spotify_failed');
                $keyboard = json_encode(['inline_keyboard' => [[['text' => $this->bot->t('common.retry'), 'callback_data' => 'retry_spotify']]]]);
                $this->bot->sendMessage($msg, ['reply' => true, 'reply_markup' => $keyboard]);
            } else if (empty($meta['data']['downloadLink'])) {
                $msg = $this->bot->t('downloads.pending');
                $keyboard = json_encode(['inline_keyboard' => [[['text' => $this->bot->t('common.retry'), 'callback_data' => 'retry_spotify']]]]);
                $this->bot->sendMessage($msg, ['reply' => true, 'reply_markup' => $keyboard]);
            } else {
                try {
                    $track = $spotify->download();
                    if (!$this->bot->chatFeatureEnabled('media_spotify')) { return; }
                    if ($track && $this->bot->chatFeatureEnabled('media_spotify')) {
                        $this->bot->sendAudio($track, [
                            'reply' => true,
                            'title' => $meta['data']['title'],
                            'performer' => $meta['data']['artists'],
                            'duration' => $meta['data']['duration'],
                        ]);
                    } else {
                        $keyboard = json_encode(['inline_keyboard' => [[['text' => $this->bot->t('common.retry'), 'callback_data' => 'retry_spotify']]]]);
                        $this->bot->sendMessage($this->bot->t('downloads.failed'), ['reply' => true, 'reply_markup' => $keyboard]);
                    }
                } catch (\Exception $e) {
                    if (!$this->bot->chatFeatureEnabled('media_spotify')) { return; }
                    $keyboard = json_encode(['inline_keyboard' => [[['text' => $this->bot->t('common.retry'), 'callback_data' => 'retry_spotify']]]]);
                    $this->bot->sendMessage($this->bot->t('downloads.failed'), ['reply' => true, 'reply_markup' => $keyboard]);
                }
            }
        }
    }

    /**
     * Handle callback queries (retry button).
     */
    public function handleCallback(string $callbackData, array $callbackQuery): bool
    {
        if (strpos($callbackData, 'retry_spotify') !== 0) {
            return false;
        }
        if (!$this->bot->chatFeatureEnabled('media_spotify')) { return true; }

        $message = $callbackQuery['message'] ?? [];
        $errorMsgId = $message['message_id'] ?? null;
        $errorChatId = $message['chat']['id'] ?? $this->bot->chatId;

        $retryCount = 1;
        if (preg_match('/retry_spotify_(\d+)/', $callbackData, $rm)) {
            $retryCount = (int)$rm[1];
        }

        if ($retryCount > 5) {
            $this->bot->editMessageText($errorChatId, $errorMsgId, $this->bot->t('downloads.attempts_exhausted', [], $errorChatId));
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
                $this->bot->editMessageText($errorChatId, $errorMsgId, $this->bot->t('downloads.attempts_exhausted', [], $errorChatId));
            } else {
                $keyboard = json_encode(['inline_keyboard' => [[['text' => $this->bot->t('common.retry_count', ['count' => $retryCount], $errorChatId), 'callback_data' => "retry_spotify_$nextRetry"]]]]);
                $this->bot->editMessageText($errorChatId, $errorMsgId, $this->bot->t('downloads.attempt_failed', ['count' => $retryCount], $errorChatId), ['reply_markup' => $keyboard]);
            }
        }

        return true;
    }

    /**
     * Retry download from text with URLs. Returns true on success, false on failure.
     */
    public function retryDownload(string $text): bool
    {
        $urls = $this->extractUrls($text);
        foreach ($urls as $url) {
            $spotify = new Spotify($url);
            $meta = $spotify->getMeta();
            if (!$this->bot->chatFeatureEnabled('media_spotify')) { return false; }
            if ($meta['success'] == 1 && !empty($meta['data']['downloadLink'])) {
                try {
                    $track = $spotify->download();
                    if ($track && $this->bot->chatFeatureEnabled('media_spotify')) {
                        $this->bot->sendAudio($track, [
                            'reply' => true,
                            'title' => $meta['data']['title'],
                            'performer' => $meta['data']['artists'],
                            'duration' => $meta['data']['duration'],
                        ]);
                        return true;
                    }
                } catch (\Exception $e) {
                    // Continue to next URL if any
                }
            }
        }
        return false;
    }

    /**
     * Extract URLs from plain text and from text_link entities.
     */
    private function extractUrls($text, ?IncomingMessage $incomingMessage = null)
    {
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
