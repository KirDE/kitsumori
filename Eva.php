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
        $this->bot->sendMessage("Ищу сегодняшнюю Еву... 🔍", ['chatId' => $chatId]);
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
            $this->bot->sendMessage("В чате нет сообщений, не из кого выбирать.", ['chatId' => $chatId]);
            return;
        }
        
        // Shuffle users to randomly pick 10
        shuffle($userIds);
        
        $validUserIds = [];
        foreach ($userIds as $randomUserId) {
            $status = $this->bot->checkMemberStatus($chatId, $randomUserId);
            if (in_array($status, ['member', 'administrator', 'creator', 'restricted'])) {
                $validUserIds[] = $randomUserId;
                if (count($validUserIds) >= 10) {
                    break;
                }
            }
        }
        
        if (empty($validUserIds)) {
            $this->bot->sendMessage("Никого не осталось в чате.", ['chatId' => $chatId]);
            return;
        }

        // Load data for formatting mentions
        $usersData = $this->db->select("bot_users", [
           "user_id", "user_first_name", "user_last_name", "user_username" 
        ], [
            "AND" => [
                "bot_name" => $this->bot->botName,
                "user_id" => $validUserIds
            ]
        ]);
        
        $userDataMap = [];
        foreach ($usersData as $ud) {
            $userDataMap[$ud['user_id']] = $ud;
        }
        
        $mentions10 = [];
        foreach ($validUserIds as $uid) {
            $mentions10[] = StringsHelper::formatTelegramMention($uid, $userDataMap[$uid] ?? []);
        }

        // Announce 10 users
        $msg10 = "Ева скрывается среди них:\n\n" . implode("\n", $mentions10) . "\n\nЗапускаю Евадетектор... 🤖\n\nПопробуй угадать кто это";
        $this->bot->sendMessage($msg10, ['chatId' => $chatId]);
        sleep(15);

        // Pick up to 3 users from the 10
        $countFor3 = min(3, count($validUserIds));
        $keys3 = (array)array_rand($validUserIds, $countFor3); // Handle 1 element edge case safely
        $users3 = [];
        $mentions3 = [];
        
        foreach ($keys3 as $k) {
            $users3[] = $validUserIds[$k];
            $mentions3[] = $mentions10[$k]; 
        }

        if ($countFor3 > 1) {
            $msg3 = "Провожу личную проверку среди наиболее хитрых: " . implode("\n", $mentions3) . "\n\n 👁️";
            $this->bot->sendMessage($msg3, ['chatId' => $chatId]);
            sleep(3);
        }

        // Final pick
        $key1 = array_rand($users3);
        $finalUserId = $users3[$key1];
        $finalMention = $mentions3[$key1];
        
        $message = "Ева дня сегодня — " . $finalMention . " 🦊✨";
        $this->bot->sendMessage($message, ['chatId' => $chatId]);
        
        $cache = new CacheHelper();
        $cache->set("eva_" . $chatId, $finalUserId, 86400);
    }

}
