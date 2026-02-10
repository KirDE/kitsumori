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
        return stripos($text, 'spotify') !== false;
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if ($this->bot->chatRestriction()) return;
        
        $text = $message->data['message']['text'] ?? $message->data['message']['caption'] ?? '';
        $this->spotifyDownload($text);
    }

    public function spotifyDownload($message)
    {
        $urls = $this->extractUrls($message);

        foreach ($urls as $url) {
            $spotify = new Spotify($url);
            $meta = $spotify->getMeta();
            if($meta['success'] != 1) {
                $this->bot->sendMessage($meta['message'], ['reply' => true]);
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
                    }
                } catch (\Exception $e) {
                    $this->bot->sendMessage('Download Error: ' . $e->getMessage(), ['reply' => true]);
                }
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
