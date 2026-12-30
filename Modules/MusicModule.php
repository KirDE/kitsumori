<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\AiResult;
use kirde\KobametalBot\Helpers\Music;
use kirde\KobametalBot\Helpers\MusicCatalogue;

class MusicModule extends Module
{

    public function getDescription(): string
    {
        return $this->bot->t('help.music');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $catalogue = MusicCatalogue::resolve($this->bot->themeProfile());
        $candidates = $catalogue->candidates();
        if (!$candidates) {
            $this->bot->sendMessage($this->bot->t('common.music_unavailable'), ['reply' => true]);
            return;
        }
        $request = trim(implode(' ', $params));
        $track = $catalogue->choose($request);
        if ($track === null) {
            if (!$this->requireAiText()) return;
            $fixed = 'Select the matching track. Output only its exact ID, or an empty string if none matches. Tracks: '
                . json_encode($candidates, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $id = AiResult::attempt(fn() => $this->bot->getModule('ai')->query($request, $fixed));
            $track = $catalogue->byId(trim($id ?? ''));
        }
        // Recheck the destination and file after a potentially slow model request.
        if (!$track || MusicCatalogue::resolve($this->bot->themeProfile())->byId($track['id']) !== $track) {
            $this->bot->sendMessage($this->bot->t('common.music_not_found'), ['reply' => true]);
            return;
        }

        $music = new Music($track['path']);
        $this->bot->sendAudio($track['path'], [
            'reply' => true,
            'title' => $track['title'],
            'performer' => $music->getArtist(),
            'duration' => $music->getDuration(),
        ]);
    }
}
