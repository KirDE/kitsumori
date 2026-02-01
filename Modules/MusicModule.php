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
        return 'Получить аудиофайл песни.';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $songs = new BabymetalSongs();
        if (empty($params)) {
            $track = $songs->songFile();
        } else {
            $request = implode(' ', $params);
            $songList = BabymetalSongs::songFiles();
            $fixed = 'Find out the babymetal song from the user request in the following file list. 
            Output only one filepath without any additional text and quotes. 
            If there are multiple paths, choose one random' . json_encode($songList);
            $track = $this->bot->getModule('ai')->query($request, $fixed);
        }
        
        // Validation of track path could be useful here to avoid errors
        if (empty($track) || strpos($track, ' ') !== false && empty($params)) { 
             // weak check but original had none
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
