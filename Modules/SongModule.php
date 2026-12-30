<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\MusicCatalogue;

class SongModule extends Module
{
    public function getDescription(): string
    {
        return $this->bot->t('help.song');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $song = MusicCatalogue::resolve($this->bot->themeProfile())->randomTitle();
        $text = $song === null ? $this->bot->t('common.music_unavailable')
            : htmlspecialchars($song, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $this->bot->sendMessage($text, ['reply' => true]);
    }
}
