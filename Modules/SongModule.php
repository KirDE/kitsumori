<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\BabymetalSongs;

class SongModule extends Module
{
    public function getName(): string
    {
        return 'song';
    }

    public function getCommands(): array
    {
        return ['/song'];
    }

    public function getDescription(): string
    {
        return $this->bot->t('help.song');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $song = BabymetalSongs::randomSongName($this->bot->themeProfile());
        $text = $song === null ? $this->bot->t('common.music_unavailable')
            : htmlspecialchars($song, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $this->bot->sendMessage($text, ['reply' => true]);
    }
}
