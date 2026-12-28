<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\BabymetalSongs;
use kirde\KobametalBot\Helpers\Music;

class MusicModule extends Module
{

    public function getName(): string
    {
        return 'music';
    }

    public function getCommands(): array
    {
        return ['/music', '/m'];
    }

    public function getDescription(): string
    {
        return $this->bot->t('help.music');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $songList = BabymetalSongs::songFiles();
        if ($songList === []) {
            $this->bot->sendMessage($this->bot->t('common.music_unavailable'), ['reply' => true]);
            return;
        }
        if (empty($params)) {
            $track = $songList[array_rand($songList)];
        } else {
            $request = implode(' ', $params);
            // Common title fragments (including missing final letters) need no model.
            $matches = array_values(array_filter($songList, static fn($path) =>
                mb_stripos(pathinfo($path, PATHINFO_FILENAME), trim($request)) !== false));
            if ($matches !== []) {
                $track = $matches[array_rand($matches)];
            } else {
                if (!$this->requireAiText()) { return; }
                $fixed = 'Select a song from the supplied file list. Output only one exact filepath, '
                    . 'without quotes or commentary. If none matches, output an empty string. File list: '
                    . json_encode($songList, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $track = trim($this->bot->getModule('ai')->query($request, $fixed));
            }
        }
        // Never upload model-invented paths, URLs, or other local files.
        if (!in_array($track, $songList, true) || !is_file($track) || !is_readable($track)) {
            $this->bot->sendMessage($this->bot->t('common.music_not_found'), ['reply' => true]);
            return;
        }

        $music = new Music($track);
        $this->bot->sendAudio($track, [
            'reply' => true,
            'title' => $music->getTitle(),
            'performer' => $music->getArtist(),
            'duration' => $music->getDuration(),
        ]);
    }
}
