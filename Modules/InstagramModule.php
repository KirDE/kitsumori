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
        return stripos($text, 'instagram') !== false
            || stripos($text, 'youtu') !== false
            || stripos($text, 'reel/') !== false
            || (stripos($text, 'facebook') !== false && stripos($text, 'videos') !== false)
            || stripos($text, 'tiktok') !== false;
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $text = $message->data['message']['text'] ?? $message->data['message']['caption'] ?? '';
        $this->instaDownload($text);
    }
    
    // Logic from Bot::instaDownload
    public function instaDownload($message)
    {
        $urls = $this->extractUrls($message);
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
    
    private function extractUrls($text)
    {
        $pattern = '/\bhttps?:\/\/[^\s]+/i';
        preg_match_all($pattern, $text, $matches);
        return $matches[0] ?? [];
    }
}
