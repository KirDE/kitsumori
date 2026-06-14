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
        return 'Загрузка треков из Spotify.';
    }

    public function shouldHandle(IncomingMessage $message): bool
    {
        $text = $message->data['message']['text'] ?? $message->data['message']['caption'] ?? '';
        $allText = $text . ' ' . $this->getEntityUrls($message);
        return stripos($allText, 'spotify') !== false;
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if ($this->bot->chatRestriction()) return;
        
        $text = $message->data['message']['text'] ?? $message->data['message']['caption'] ?? '';
        $this->spotifyDownload($text, $message);
    }

    public function spotifyDownload($text, ?IncomingMessage $incomingMessage = null)
    {
        $urls = $this->extractUrls($text, $incomingMessage);

        foreach ($urls as $url) {
            $spotify = new Spotify($url);
            $meta = $spotify->getMeta();
            if ($meta['success'] != 1) {
                $msg = !empty($meta['message']) ? $meta['message'] : 'Failed to fetch Spotify data';
                $keyboard = json_encode(['inline_keyboard' => [[['text' => 'Retry', 'callback_data' => 'retry_spotify']]]]);
                $this->bot->sendMessage($msg, ['reply' => true, 'reply_markup' => $keyboard]);
            } else if (empty($meta['data']['downloadLink'])) {
                $msg = !empty($meta['message']) ? $meta['message'] : 'Песня скачивается в фоновом режиме. Пожалуйста, попробуйте еще раз через 1-2 минуты.';
                $keyboard = json_encode(['inline_keyboard' => [[['text' => 'Retry', 'callback_data' => 'retry_spotify']]]]);
                $this->bot->sendMessage($msg, ['reply' => true, 'reply_markup' => $keyboard]);
            } else {
                try {
                    $track = $spotify->download();
                    if ($track) {
                        $this->bot->sendAudio($track, [
                            'reply' => true,
                            'title' => $meta['data']['title'],
                            'performer' => $meta['data']['artists'],
                            'duration' => $meta['data']['duration'],
                        ]);
                    } else {
                        $keyboard = json_encode(['inline_keyboard' => [[['text' => 'Retry', 'callback_data' => 'retry_spotify']]]]);
                        $this->bot->sendMessage('Download Error: Failed to retrieve track link.', ['reply' => true, 'reply_markup' => $keyboard]);
                    }
                } catch (\Exception $e) {
                    $keyboard = json_encode(['inline_keyboard' => [[['text' => 'Retry', 'callback_data' => 'retry_spotify']]]]);
                    $this->bot->sendMessage('Download Error: ' . $e->getMessage(), ['reply' => true, 'reply_markup' => $keyboard]);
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

        $message = $callbackQuery['message'] ?? [];
        $errorMsgId = $message['message_id'] ?? null;
        $errorChatId = $message['chat']['id'] ?? $this->bot->chatId;

        $retryCount = 1;
        if (preg_match('/retry_spotify_(\d+)/', $callbackData, $rm)) {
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
                $keyboard = json_encode(['inline_keyboard' => [[['text' => "Retry ($retryCount/5)", 'callback_data' => "retry_spotify_$nextRetry"]]]]);
                $this->bot->editMessageText($errorChatId, $errorMsgId, "❌ Попытка $retryCount/5 не удалась.", ['reply_markup' => $keyboard]);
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
            if ($meta['success'] == 1 && !empty($meta['data']['downloadLink'])) {
                try {
                    $track = $spotify->download();
                    if ($track) {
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

        $urls = array_unique($urls);
        return array_values(array_filter($urls, [$this, 'isDownloadableUrl']));
    }

    /**
     * Check if the URL is downloadable by this module.
     */
    private function isDownloadableUrl(string $url): bool
    {
        return stripos($url, 'spotify') !== false;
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
