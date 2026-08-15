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

            $description = $this->formatDescriptionCommands($module->getDescription());
            // Code formatting prevents Telegram from turning commands into clickable links.
            $commandsStr = implode(' ', array_map(
                fn($command) => '<code>' . htmlspecialchars($command, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>',
                $commands
            ));
            $commandEntries[] = "🔹 " . $commandsStr . "\n" . "└ <i>" . $description . "</i>";
        }

        if (!empty($commandEntries)) {
            $text .= implode("\n\n", $commandEntries);
            $text .= "\n\n" . "<i>Просто отправь мне ссылку на Instagram, YouTube или TikTok, и я попробую скачать видео!</i>";
        } else {
            $text .= "У вас нет доступных команд.";
        }

        $responses = $this->bot->sendMessage($text, [
            'parse_mode' => 'html',
            'reply' => true,
            'return_all' => true,
        ]);

        $sentIds = [];
        if (is_array($responses)) {
            foreach ($responses as $response) {
                if (!empty($response['result']['message_id'])) {
                    $sentIds[] = $response['result']['message_id'];
                }
            }
        }

        if (!empty($sentIds)) {
            $this->bot->scheduleMessageDeletion($this->bot->chatId, $sentIds, 600);
        }
    }

    /**
     * Wrap command-like tokens in descriptions with <code>, while preserving
     * existing HTML and commands that are already inside <code> tags.
     */
    private function formatDescriptionCommands(string $description): string
    {
        $parts = preg_split('/(<[^>]+>)/u', $description, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            return $description;
        }

        $insideCode = 0;
        foreach ($parts as &$part) {
            if (preg_match('/^<code\b[^>]*>$/iu', $part)) {
                $insideCode++;
                continue;
            }

            if (preg_match('/^<\/code\s*>$/iu', $part)) {
                $insideCode = max(0, $insideCode - 1);
                continue;
            }

            if ($insideCode > 0 || str_starts_with($part, '<')) {
                continue;
            }

            $part = preg_replace_callback(
                '~(?<![\p{L}\p{N}_/:])(/[a-z][a-z0-9_]*(?:@[a-z0-9_]+)?)(?![a-z0-9_])~iu',
                static fn(array $matches): string => '<code>' . $matches[1] . '</code>',
                $part
            ) ?? $part;
        }
        unset($part);

        return implode('', $parts);
    }
}
