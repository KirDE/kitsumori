<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Instagram;
use kirde\KobametalBot\Helpers\StringsHelper;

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
        $allText = $text . ' ' . $this->getEntityUrls($message);
        return stripos($allText, 'instagram') !== false
            || stripos($allText, 'youtu') !== false
            || stripos($allText, 'reel/') !== false
            || (stripos($allText, 'facebook') !== false && stripos($allText, 'videos') !== false)
            || stripos($allText, 'tiktok') !== false;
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
            $instagram = new Instagram($url);
            $meta = $instagram->getMeta();
            if ((isset($meta['success']) && (int)$meta['success'] !== 1) || (!empty($meta['message']) && empty($meta['links']))) {
                if (!empty($meta['message']) && stripos($meta['message'], 'MONTHLY quota') !== false) {
                    $this->bot->sendToDev($meta['message'], $url);
                    continue;
                }
                $keyboard = json_encode(['inline_keyboard' => [[['text' => 'Retry', 'callback_data' => 'retry_insta']]]]);
                $this->bot->sendMessage($meta['message'] ?? 'Failed to fetch Instagram data', ['reply' => true, 'reply_markup' => $keyboard]);
                continue;
            }
            if (stripos($url, '/p/') !== false) {
                $images = $instagram->downloadImages();
                $caption = trim(StringsHelper::removeHashtags($meta['title'] ?? ''));
                if ($caption !== '') {
                    $caption = '<blockquote expandable>' . StringsHelper::sanitizeTelegramHtml($caption) . '</blockquote>';
                }
                if($images){
                    $this->bot->sendChatAction('upload_photo');
                    $this->bot->sendImage($images, ['reply' => true, 'caption' => $caption, 'parse_mode' => 'html']);
                }
            } else {
                $video = $instagram->download();
                $keyboard = json_encode(['inline_keyboard' => [[['text' => 'Retry', 'callback_data' => 'retry_insta']]]]);
                if (is_array($video) && !empty($video['error'])) {
                    if (stripos($video['error'], 'MONTHLY quota') !== false) {
                        $this->bot->sendToDev($video['error'], $url);
                        continue;
                    }
                    $this->bot->sendMessage($video['error'], ['reply' => true, 'reply_markup' => $keyboard]);
                    continue;
                } else if (empty($video) || !is_string($video)) {
                    $this->bot->sendMessage('Unknown error', ['reply' => true, 'reply_markup' => $keyboard]);
                    continue;
                }
                try {
                    $dimensions = $instagram->getVideoDimensions($video);
                } catch (\Throwable $e) {
                    $this->bot->sendMessage($e->getMessage() ?: 'Failed to analyze video', ['reply' => true, 'reply_markup' => $keyboard]);
                    continue;
                }
                $caption = trim(StringsHelper::removeHashtags($meta['title'] ?? ''));
                if ($caption !== '') {
                    $caption = '<blockquote expandable>' . StringsHelper::sanitizeTelegramHtml($caption) . '</blockquote>';
                }
                $this->bot->sendChatAction('upload_video');
                $this->bot->sendVideo($video, [
                    'reply' => true,
                    'caption' => $caption,
                    'parse_mode' => 'html',
                    'supports_streaming' => 'true',
                    'width'  => (string)$dimensions['width'],
                    'height' => (string)$dimensions['height'],
                    'duration' => (string)$dimensions['duration'],
                ]);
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
            $instagram = new Instagram($url);
            $meta = $instagram->getMeta();
            if ((isset($meta['success']) && (int)$meta['success'] !== 1) || (!empty($meta['message']) && empty($meta['links']))) {
                continue;
            }
            if (stripos($url, '/p/') !== false) {
                $images = $instagram->downloadImages();
                if ($images) {
                    $caption = trim(StringsHelper::removeHashtags($meta['title'] ?? ''));
                    if ($caption !== '') {
                        $caption = '<blockquote expandable>' . StringsHelper::sanitizeTelegramHtml($caption) . '</blockquote>';
                    }
                    $this->bot->sendChatAction('upload_photo');
                    $this->bot->sendImage($images, ['reply' => true, 'caption' => $caption, 'parse_mode' => 'html']);
                    return true;
                }
            } else {
                $video = $instagram->download();
                if (is_string($video) && !empty($video)) {
                    try {
                        $dimensions = $instagram->getVideoDimensions($video);
                    } catch (\Throwable $e) {
                        continue;
                    }
                    $caption = trim(StringsHelper::removeHashtags($meta['title'] ?? ''));
                    if ($caption !== '') {
                        $caption = '<blockquote expandable>' . StringsHelper::sanitizeTelegramHtml($caption) . '</blockquote>';
                    }
                    $this->bot->sendChatAction('upload_video');
                    $this->bot->sendVideo($video, [
                        'reply' => true,
                        'caption' => $caption,
                        'parse_mode' => 'html',
                        'supports_streaming' => 'true',
                        'width' => (string)$dimensions['width'],
                        'height' => (string)$dimensions['height'],
                        'duration' => (string)$dimensions['duration'],
                    ]);
                    return true;
                }
            }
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

        return array_unique($urls);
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
