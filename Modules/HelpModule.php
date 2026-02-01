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
        return 'Показать справку по командам.';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $this->bot->log('Request help');

        $text = "<b>Я Коба — великий и усатый!</b> 🦊🤘\n\n";
        $text .= "Вот что я умею:\n\n";

        $modules = $this->bot->getModules();
        $commandEntries = [];

        foreach ($modules as $module) {
            // Check if user has permission to use this module
            if (!$module->isEnabledForUser($this->bot->userId)) {
                continue;
            }

            $commands = $module->getCommands();
            if (empty($commands)) {
                // Skip modules without commands in help list (like Instagram/Spotify which are passive)
                continue;
            }

            $description = $module->getDescription();
            // Format commands: /cmd1, /cmd2
            $commandsStr = implode(' ', array_map(fn($c) => "<code>$c</code>", $commands));
            $commandEntries[] = "🔹 " . $commandsStr . "\n" . "└ <i>" . $description . "</i>";
        }

        if (!empty($commandEntries)) {
            $text .= implode("\n\n", $commandEntries);
            $text .= "\n\n" . "<i>Просто отправь мне ссылку на Instagram, YouTube или TikTok, и я попробую скачать видео!</i>";
        } else {
            $text .= "У вас нет доступных команд.";
        }

        $this->bot->sendMessage($text, ['parse_mode' => 'html']);
    }
}
