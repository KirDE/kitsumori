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
        return 'Получить случайное название песни BABYMETAL.';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $text = BabymetalSongs::randomSongName();
        $this->bot->sendMessage($text, ['reply' => true]);
    }
}
