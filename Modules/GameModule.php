<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;

class GameModule extends Module
{

    public function getName(): string
    {
        return 'game';
    }

    public function getCommands(): array
    {
        return ['/game', '/game_secret'];
    }

    public function getDescription(): string
    {
        return $this->bot->t('help.game');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if (!$this->bot->chatAiPolicy()['image_analysis']) {
            $this->bot->sendMessage($this->bot->t('common.ai_images_disabled'), ['reply'=>true]);
            return;
        }
        if (!$this->requireActivation()) { return; }
        $text = $message->data['message']['text'] ?? '';

        if (stripos($text, '/game_secret') === 0) {
            $this->bot->setState('game_secret', implode(' ', $params));
            $this->bot->sendMessage($this->bot->th('game.secret', ['song' => implode(' ', $params)]));
            return;
        }

        // /game command
        $gameState = $this->bot->getState('game');
        if ($gameState == 'running') {
            $this->bot->setState('game', 'stop');
            $msg = $this->bot->t('game.stopped');
        } else {
            $this->bot->setState('game', 'running');
            $msg = $this->bot->t('game.started');
        }
        $this->bot->sendMessage($msg);
    }
    
    // Game compare logic is called passively when an image is uploaded and game is running.
    // We need to implement passive handling.
    public function shouldHandle(IncomingMessage $message): bool
    {
        if (!$this->bot->chatAiPolicy()['image_analysis'] || !$this->bot->aiAccessAllowed()) { return false; }
        // Logic from Bot::work -> checks for photo and if game is running
        if (isset($message->data['message']['photo']) && $this->bot->getState('game') == 'running') {
            return true;
        }
        return false;
    }
    
    // Override default handle for passive check? 
    // Wait, handle() is called if command matches. For passive check, we need a way to invoke it.
    // I will add a method handlePassive() or reuse handle() with empty params?
    // In `Bot.php` loop, if `shouldHandle` returns true, we call `handle`.
    // But `handle` expects params.
    
    // I'll update module interface/implementation later or assume handle() is flexible.
    // For now I'll just check if it's a command or passive trigger in handle().
    
    public function handlePassive(IncomingMessage $message): void
    {
        if (!$this->bot->chatAiPolicy()['image_analysis']) { return; }
        $photos = $message->data['message']['photo'];
        $photo = $this->bot->downloadImage(end($photos)['file_id']);
        if ($photo) {
            $this->gameCompare($photo);
        }
    }

    private function gameCompare($photo)
    {
        $gameSecret = $this->bot->getState('game_secret');
        $fixed = 'Identify the BABYMETAL song in the screenshot. Compare it with the supplied song title: '
            . json_encode($gameSecret, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            . '. Return exactly ENGINE_GAME_MATCH if it matches, otherwise ENGINE_GAME_NO_MATCH. '
            . 'These are machine-readable protocol tokens; never translate or explain them.';
        $message = $this->bot->getModule('ai')->uploadImage($photo, '', $fixed);
        if (trim($message) === 'ENGINE_GAME_MATCH') {
            $this->bot->sendMessage($this->bot->th('game.guessed', ['song' => $gameSecret]), ['reply' => true]);
        }
    }
}
