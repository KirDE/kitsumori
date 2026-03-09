<?php

namespace kirde\KobametalBot;

use kirde\KobametalBot\Helpers\CacheHelper;
use kirde\KobametalBot\Helpers\StringsHelper;
use Medoo\Medoo;

/**
 * Class Eva
 * Selects a random chat member
 */
class Eva
{
    private Medoo $db;
    private Bot $bot;

    public function __construct(Medoo $db, Bot $bot)
    {
        $this->db = $db;
        $this->bot = $bot;
    }

    /**
     * Pick a random Eva from the given chat ID and notify the chat.
     * Retries if the user left the chat.
     * 
     * @param int|string $chatId
     */
    public function pickEva($chatId)
    {
        $this->bot->sendMessage("Ищу сегодняшнюю Еву...", ['chatId' => $chatId]);
        sleep(3);

        // 1. Get all unique users from this chat
        $userIds = $this->db->select("bot_messages", "user_id", [
            "AND" => [
                "bot_name" => $this->bot->botName,
                "chat_id" => $chatId
            ],
            "GROUP" => "user_id"
        ]);
        
        if (empty($userIds)) {
            return;
        }
        
        $userIds = array_values(array_unique($userIds));
        $found = false;
        
        while (!$found && !empty($userIds)) {
            $randomIndex = array_rand($userIds);
            $randomUserId = $userIds[$randomIndex];
            
            $status = $this->bot->checkMemberStatus($chatId, $randomUserId);
            
            if (in_array($status, ['member', 'administrator', 'creator', 'restricted'])) {
                $found = true;
                
                $userData = $this->db->get("bot_users", [
                   "user_first_name", "user_last_name", "user_username" 
                ], [
                    "AND" => [
                        "bot_name" => $this->bot->botName,
                        "user_id" => $randomUserId
                    ]
                ]);
                
                $mention = StringsHelper::formatTelegramMention($randomUserId, $userData ?: []);
                $message = "Ева дня сегодня " . $mention;
                
                $this->bot->sendMessage($message, ['chatId' => $chatId]);
                
                $cache = new CacheHelper();
                $cache->set("eva_" . $chatId, $randomUserId, 86400);
                
                return;
            } else {
                // Not found or not in chat
                $message = "Я нашёл Еву, но она вышла из чата. Вот хитрюга. Ищу другую...";
                $this->bot->sendMessage($message, ['chatId' => $chatId]);
                
                // Remove this user from the pool
                unset($userIds[$randomIndex]);
                $userIds = array_values($userIds);
                
                // Wait 5 seconds
                sleep(5);
            }
        }
    }

}
