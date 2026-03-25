<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\CacheHelper;
use kirde\KobametalBot\Helpers\StringsHelper;
use kirde\KobametalBot\Eva;

class EvaModule extends Module
{
    private CacheHelper $cache;

    public function __construct($bot)
    {
        parent::__construct($bot);
        $this->cache = new CacheHelper();
    }

    public function getName(): string
    {
        return 'eva';
    }

    public function getCommands(): array
    {
        return ['/eva'];
    }

    public function getDescription(): string
    {
        return 'Узнать, кто сегодня Ева.';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if ($message->type === 'bot_command') {
            if ($this->bot->chatRestriction(false)) {
                return;
            }
            
            $chatId = $message->data['message']['chat']['id'];
            $evaUserId = $this->cache->get("eva_" . $chatId);
            
            if ($evaUserId) {
                // Fetch user data
                $userData = $this->bot->db->get("bot_users", [
                   "user_first_name", "user_last_name", "user_username" 
                ], [
                    "AND" => [
                        "bot_name" => $this->bot->botName,
                        "user_id" => $evaUserId
                    ]
                ]);
                
                $mention = StringsHelper::formatTelegramMention($evaUserId, $userData ?: []);
                $reply = "Ева дня сегодня <code>" . $mention . "</code>";
                $this->bot->sendMessage($reply, ['chatId' => $chatId, 'reply' => true]);
            } else {
                // If not found in cache, run the finding process
                $eva = new Eva($this->bot->db, $this->bot);
                $eva->pickEva($chatId);
            }
        }
    }

    public function shouldHandle(IncomingMessage $message): bool
    {
        return false;
    }
}
