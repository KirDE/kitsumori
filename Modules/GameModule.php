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
        return 'Игра «Угадай песню».';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $text = $message->data['message']['text'] ?? '';

        if (stripos($text, '/game_secret') === 0) {
            $this->bot->setState('game_secret', implode(' ', $params));
            $this->bot->sendMessage("Песня загадана: <b>" . implode(' ', $params) . "</b>");
            return;
        }

        // /game command
        $gameState = $this->bot->getState('game');
        if ($gameState == 'running') {
            $this->bot->setState('game', 'stop');
            $msg = 'Игра остановлена!';
        } else {
            $this->bot->setState('game', 'running');
            $msg = 'Игра началась!';
        }
        $this->bot->sendMessage($msg);
    }
    
    // Game compare logic is called passively when an image is uploaded and game is running.
    // We need to implement passive handling.
    public function shouldHandle(IncomingMessage $message): bool
    {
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
        $photo = $this->getPhoto($message->data['message']['photo']);
        if ($photo) {
            $this->gameCompare($photo);
        }
    }

    private function gameCompare($photo)
    {
        $gameSecret = $this->bot->getState('game_secret');
        $fixed = 'Какая песня BABYMETAL играет на этом скриншоте. Только название песни, никакого сопроводительного текста. Если название совпадёт с "' . $gameSecret . '". напиши "Угадано! <название песни>"';
        $message = $this->bot->getModule('ai')->uploadImage($photo, $fixed);
        if (stripos($message, 'Угадано') !== false) {
            $this->bot->sendMessage($message, ['reply' => true]);
        }
    }
    
    private function getPhoto($photos)
    {
        $fileId = end($photos)['file_id'];

        $filePath = $this->bot->getFilePath($fileId);
        if ($filePath) {
            $fileUrl = 'https://api.telegram.org/file/bot' . $this->bot->botApiToken . '/' . $filePath;
            $localFilePath = 'images/' . basename($filePath);
            $file = file_get_contents($fileUrl);
            file_put_contents($localFilePath, $file);
            return $file;
        }
        return false;
    }
}
