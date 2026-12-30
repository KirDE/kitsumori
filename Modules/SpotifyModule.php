<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Spotify;
use kirde\KobametalBot\Helpers\DownloadError;
use kirde\KobametalBot\Helpers\CacheHelper;
use kirde\KobametalBot\Helpers\MediaDownloader;
use kirde\KobametalBot\Helpers\MediaLink;
require_once __DIR__.'/../Helpers/MediaLink.php';

class SpotifyModule extends Module
{
    private string $lastDownloadError = '';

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
            if (MediaLink::spotify($url) !== null) {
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
        $failure = null;
        foreach ($this->extractUrls($text, $incomingMessage) as $url) {
            $result = $this->deliverTrack($url);
            if (!empty($result['disabled'])) { return; }
            if (isset($result['error'])) { $failure = $result; }
        }
        // One callback retries the entire source, so only one warning is needed.
        if ($failure !== null && $this->bot->chatFeatureEnabled('media_spotify')) {
            $keyboard = json_encode(['inline_keyboard' => [[['text' => $this->bot->t('common.retry'), 'callback_data' => 'retry_spotify']]]]);
            $heading = $this->bot->t(!empty($failure['upload']) ? 'downloads.failed' : 'downloads.spotify_failed');
            $this->bot->sendMessage(DownloadError::notice($this->bot, $heading, $failure['error']),
                ['reply' => true, 'parse_mode' => 'html', 'reply_markup' => $keyboard]);
        }
    }

    /** Keep source claims only after a confirmed upload. Short URLs are reserved before resolution. */
    private function deliverTrack(string $url): array
    {
        if (!$this->bot->chatFeatureEnabled('media_spotify')) { return ['disabled' => true]; }
        if (!$this->bot->claimSourceMessageAction('media_download', $url)) { return []; }
        $reserved = [$url];
        $spotify = null;
        $upload = false;
        try {
            // A Spotify client resolves short links in its constructor.
            if (!$this->usesSpotifyRapidApi()) {
                return ['error' => 'Spotify downloads are disabled. Ask the bot operator to enable them, then retry.'];
            }
            $spotify = $this->createSpotify($url);
            // A short URL and the direct URL can occur in the same source.
            if (MediaLink::isSpotifyShortLink($url) && $spotify->url !== '') {
                if (!$this->bot->claimSourceMessageAction('media_download', $spotify->url)) { return []; }
                $reserved[] = $spotify->url;
            }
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
            $title = (string)($meta['data']['title'] ?? '');
            $performer = $meta['data']['artists'] ?? $meta['data']['artist'] ?? '';
            if (is_array($performer)) { $performer = implode(', ', $performer); }
            $params = ['reply' => true, 'title' => $title, 'performer' => $performer,
                'filename' => Spotify::uploadFilename($performer, $title), 'mime_type' => 'audio/mpeg'];
            // Only use seconds measured from this file. Otherwise let Telegram probe it.
            $duration = $spotify->getDownloadedDuration();
            if ($duration !== null && $duration > 0) { $params['duration'] = $duration; }
            $upload = true;
            $reply = $this->bot->sendAudio($track, $params);
            if (!is_array($reply) || empty($reply['ok'])) {
                return ['upload' => true, 'error' => DownloadError::text(
                    is_array($reply) ? ($reply['description'] ?? '') : '', $this->bot->t('downloads.telegram_failed'))];
            }
            $reserved = [];
            return [];
        } catch (\Throwable $error) {
            if (!$this->bot->chatFeatureEnabled('media_spotify')) { return ['disabled' => true]; }
            $fallback = $this->bot->t($upload ? 'downloads.telegram_failed' : 'downloads.unknown_error');
            return ['upload' => $upload, 'error' => DownloadError::text($error, $fallback)];
        } finally {
            $spotify?->deleteDownload();
            foreach ($reserved as $claim) {
                $this->bot->releaseSourceMessageAction('media_download', $claim);
            }
        }
    }

    protected function usesSpotifyRapidApi(): bool
    {
        return MediaDownloader::usesSpotifyRapidApi();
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
        if (isset($callbackQuery['id'])) { $this->bot->answerCallbackQuery($callbackQuery['id']); }
        if (!$this->bot->downloadSourceAllowed($callbackQuery['message']['reply_to_message'] ?? [], $callbackQuery['message']['chat']['id'] ?? null)) { return true; }
        if (!$this->bot->chatFeatureEnabled('media_spotify')) { return true; }
        $message = $callbackQuery['message'] ?? [];
        $key = 'retry_spotify_'.$this->bot->chatId.'_'.($message['reply_to_message']['message_id'] ?? '');
        (new CacheHelper())->withLock($key, fn() => $this->retryCallback($callbackData, $callbackQuery), false);
        return true;
    }

    private function retryCallback(string $callbackData, array $callbackQuery): bool
    {
        $this->lastDownloadError = '';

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
        $urls = $this->extractUrls($text);
        $failed = false;
        foreach ($urls as $url) {
            $result = $this->deliverTrack($url);
            if (!empty($result['disabled'])) { return false; }
            if (isset($result['error'])) {
                $this->lastDownloadError = $result['error'];
                $failed = true;
            }
        }
        return $urls !== [] && !$failed;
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
            $normalizedUrl = MediaLink::spotify($url);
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
