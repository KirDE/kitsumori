<?php

namespace kirde\KobametalBot\Modules;
require_once dirname(__DIR__).'/Helpers/AiResult.php';
use kirde\KobametalBot\Helpers\AiResult;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\MusicCatalogue;
use kirde\KobametalBot\Helpers\BotProfile;

class PsychoModule extends Module
{

    public function getDescription(): string
    {
        return $this->bot->t('help.psycho');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if (!$this->requireAiText()) { return; }
        $profile = $this->bot->themeProfile();
        $catalogue = MusicCatalogue::resolve($profile);
        if (trim(implode(' ', $params)) === '') {
            $song = $catalogue->randomTitle();
            if ($song === null) {
                $this->bot->sendMessage($this->bot->t('common.music_unavailable'), ['reply' => true]);
                return;
            }
            $params = [$song];
        }

        $fixed = BotProfile::choice($profile, 'psycho',
            'Offer a playful interpretation of what a listener might enjoy about this song. '
            . 'Avoid diagnoses. Respond in the language of the request using Markdown.');
        $songs = $catalogue->titles;
        if ($songs) {
            $fixed .= "\nSong titles: " . implode(', ', $songs);
        }

        $response = AiResult::attempt(fn() => $this->bot->getModule('ai')->query(implode(' ', $params), $fixed));
        if ($response === null) {
            $this->bot->sendMessage($this->bot->t('common.model_failed'), ['reply' => true]);
            return;
        }
        $this->bot->sendMessage($response, ['reply' => true, 'parse_mode' => 'markdown']);
    }
}
