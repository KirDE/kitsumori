<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;

class HelpModule extends Module
{

    public function getName(): string
    {
        return 'help';
    }

    public function getCommands(): array
    {
        return ['/help', '/start'];
    }

    public function getDescription(): string
    {
        return 'Shows help information.';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $this->bot->log('Request help');

        $text = "Я Коба великий и усатый!\n\n";
        $text .= "/help\nShows this text.\n";

        if ($this->bot->checkPermissions('admin')) {
             $text .= "/settings\nSetting management of the bot!\n\n";
        }
        
        // Dynamic help from other modules can be added here if we iterate over them in Bot and pass them, 
        // or we just keep it simple for now.
        
        $this->bot->sendMessage($text);
    }
}
