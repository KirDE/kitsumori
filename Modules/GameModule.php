<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;

class GameModule extends Module {

    public function getName(): string {
        return 'game';
    }

    public function getCommands(): array {
        return ['/game', '/game_secret'];
    }

    public function getDescription(): string {
        return 'Guess the song game.';
    }

    public function handle(IncomingMessage $message, array $params): void {
        $text = $message->data['message']['text'] ?? '';
        
        if (stripos($text, '/game_secret') === 0) {
            $this->bot->set_state('game_secret', implode(' ', $params));
            $this->bot->sendMessage("Песня загадана: <b>" . implode(' ', $params) . "</b>");
            return;
        }
        
        // /game command
        $gameState = $this->bot->get_state('game');
        if ($gameState == 'running') {
            $this->bot->set_state('game', 'stop');
            $msg = 'Игра остановлена!';
        } else {
            $this->bot->set_state('game', 'running');
            $msg = 'Игра началась!';
        }
        $this->bot->sendMessage($msg);
    }
    
    // Game compare logic is called passively when an image is uploaded and game is running.
    // We need to implement passive handling.
    public function shouldHandle(IncomingMessage $message): bool {
        // Logic from Bot::work -> checks for photo and if game is running
        if (isset($message->data['message']['photo']) && $this->bot->get_state('game') == 'running') {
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
    
    public function handlePassive(IncomingMessage $message): void {
        $photo = $this->getPhoto($message->data['message']['photo']);
        if ($photo) {
             $this->gameCompare($photo);
        }
    }

    private function gameCompare($photo) {
		$gameSecret = $this->bot->get_state('game_secret');
		$fixed = 'Какая песня BABYMETAL играет на этом скриншоте. Только название песни, никакого сопроводительного текста. Если название совпадёт с "' . $gameSecret . '". напиши "Угадано! <название песни>"' ;
        $message = $this->bot->aiUploadImage($photo, $fixed);
		if(stripos($message, 'Угадано') !== false) {
			$this->bot->sendMessage($message, ['reply' => true]);
		}
	}
    
    private function getPhoto($photos) {
        // Need to access Bot's getFilePath essentially or copy logic.
        // Bot::getPhoto logic:
        $file_id = end($photos)['file_id'];
        
        // Helper to get file path from Bot w/o duplicating code?
        // Bot methods are private. I should make them public or move to Helper.
        // I will rely on Bot exposing a method `getPhotoContent($photos)` or similar.
        // In the interim, I assume I can copy the logic using public Bot properties.
        // But `getFilePath` is private. I must make it public in Bot refactor.
        
        // Assuming Bot::getFilePath will be made public or we use a public wrapper.
        // For now I'll implement logic assuming I can call $this->bot->getFilePath().
        
        $file_path = $this->bot->getFilePath($file_id); // Needs to be public
		if ($file_path) {
			$file_url = 'https://api.telegram.org/file/bot' . $this->bot->botApiToken . '/' . $file_path;
			$local_file_path = 'images/' . basename($file_path);
			$file = file_get_contents($file_url);
			file_put_contents($local_file_path, $file);
			return $file;
		}
        return false;
    }
}
