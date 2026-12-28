<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\ChatGPT;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\AiResult;
use kirde\KobametalBot\Helpers\CacheHelper;
use kirde\KobametalBot\Helpers\StringsHelper;

class TreatModule extends Module
{
    const TREAT_COST = 1;
    private $cache;

    public function __construct($bot)
    {
        parent::__construct($bot);
        $this->cache = new CacheHelper();
    }

    public function getName(): string
    {
        return 'treat';
    }

    public function getCommands(): array
    {
        return ['/treat', '/sweetness', '/toptreat'];
    }

    public function description(): string
    {
        return $this->bot->t('help.treat');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $cmd = strtolower($message->data['message']['text'] ?? '');
        if (strpos($cmd, '/treat') === 0) {
            $this->treat($message);
        } elseif (strpos($cmd, '/sweetness') === 0) {
            $this->showSweetness($message);
        } elseif (strpos($cmd, '/toptreat') === 0) {
            $this->showTopTreats($message);
        }
    }
    
    public function getDescription(): string
    {
        return $this->bot->t('help.treat');
    }

    public function preProcess(IncomingMessage $message): void
    {
        // Activity is now queried directly from the bot_messages database table
    }

    /**
     * Treat command logic
     */
    private function treat(IncomingMessage $message): void
    {
        $userId = $message->data['message']['from']['id'];
        $chatId = $message->data['message']['chat']['id'];
        $text = trim(substr($message->data['message']['text'], 6)); // Remove /treat
        
        if (empty($text)) {
            $text = $this->bot->t('treat.default');
        }

        $activeUsers = $this->getActiveUsers($chatId);
        
        // Ensure sender is included
        if (!in_array($userId, $activeUsers)) {
             $activeUsers[] = $userId;
        }

        $isAlone = (count($activeUsers) === 1 && $activeUsers[0] == $userId);

        if (empty($activeUsers)) {
            $this->bot->sendMessage($this->bot->t('treat.empty'), ['reply' => true]);
            return;
        }

        $costPerUser = self::TREAT_COST * WalletModule::FOX_SCALE; // 1 Token
        $totalCost = count($activeUsers) * $costPerUser;

        // Check balance via DB directly or Wallet module?
        // Let's query DB as WalletModule does.
        $botName = $this->bot->botName;
        $wallet = $this->bot->db->get("bot_wallets", ["balance_milli"], [
            "AND" => [
                "bot_name" => $botName,
                "chat_id" => $chatId,
                "user_id" => $userId
            ]
        ]);
        $balance = $wallet ? (int)$wallet['balance_milli'] : 0;

        if ($balance < $totalCost) {
            $msg = $this->bot->t('treat.intro');
            $msg .= $this->bot->t('treat.balance', ['amount' => number_format($balance / WalletModule::FOX_SCALE, 2, '.', ' ')]);
            $msg .= $this->bot->t('treat.cost', ['cost' => self::TREAT_COST]);
            $msg .= $this->bot->t('treat.total', ['amount' => number_format($totalCost / WalletModule::FOX_SCALE)]);
            $msg .= $this->bot->t('treat.insufficient');
            
            $this->bot->sendMessage($msg, ['reply' => true]);
            return;
        }

        // Distribute Treats & Sweetness
        $beneficiaries = [];
        
        // Count total treats made by THIS user (TREAT_SPEND)
        $previousTreats = $this->bot->db->count("bot_token_ledger", [
            "AND" => [
                "bot_name" => $botName,
                "chat_id" => $chatId,
                "user_id" => $userId,
                "reason" => 'TREAT_SPEND'
            ]
        ]);
        $totalTreats = $previousTreats + 1; // +1 for current transaction

        // Spend tokens via WalletModule
        // Accessing WalletModule instance
        $walletModule = $this->bot->getModule('wallet');
        if (!$walletModule) {
            $this->bot->sendMessage($this->bot->t('wallet.unavailable'));
            return;
        }

        $spendResult = $walletModule->spendTokens(
            $botName, 
            $chatId, 
            $userId, 
            $message->data['message']['message_id'], 
            $totalCost, 
            'TREAT_SPEND', 
            'TREAT'
        );

        if ($spendResult['already_processed']) {
            return;
        }
        if (!$spendResult['spent']) {
            $this->bot->sendMessage($this->bot->t('wallet.debit_failed'));
            return;
        }
        
        foreach ($activeUsers as $targetUserId) {
            // Apply multiplier for 10 minutes
            // 0.3 sweetness adds 0.3 to multiplier level.
            $walletModule->setUserMultiplier($chatId, $targetUserId, 0.3, 10 * 60);
            
            // Get the NEW multiplier to display
            $newMultiplier = $walletModule->getUserMultiplier($chatId, $targetUserId);
            
            // Level = Multiplier - 1.0
            $userSweetnessLevel = $newMultiplier - 1.0;

            // Get User Name
            $userData = $this->bot->db->get("bot_users", ["user_first_name", "user_username"], [
                "AND" => ["bot_name" => $botName, "user_id" => $targetUserId]
            ]);

            $displayName = StringsHelper::formatTelegramMention($targetUserId, $userData);

            $beneficiaries[] = $displayName . " (" . number_format($userSweetnessLevel, 2) . ")";
        }
        
        // Update sweet users list
        $this->addToSweetList($chatId, $activeUsers);

        // Final Output
        $senderName = !empty($message->data['message']['from']['username']) ? "@" . $message->data['message']['from']['username'] : $message->data['message']['from']['first_name'];
        $newBalance = ($balance - $totalCost) / WalletModule::FOX_SCALE;
        
        // Deduction Message
        $msg = $this->bot->t('treat.intro');
        $msg .= $this->bot->t('treat.balance', ['amount' => number_format($balance / WalletModule::FOX_SCALE, 2, '.', ' ')]);
        $msg .= $this->bot->t('treat.cost', ['cost' => 1]);
        $msg .= $this->bot->t('treat.total', ['amount' => number_format($totalCost / WalletModule::FOX_SCALE, 0)]);
        $msg .= $this->bot->t('treat.debit');

        // Prepare AI Prompt based on a situation
        if ($isAlone) {
             $prompt = "Напиши короткое, смешное сообщение в чат.\n" .
                      "Ситуация: Пользователь '$senderName' хотел угостить всех '$text', но в чате никого нет, поэтому он ест это сам.\n" .
                      "Сделай акцент на одиночестве (forever alone), но с юмором и лёгким стёбом. Заменяй нецензурные слова на безопасные аналоги.\n" .
                      "Используй 1-2 эмодзи. Выведи ТОЛЬКО текст сообщения. Не модифицируй имя пользователя.";
        } else {
            $prompt = "Напиши короткое, веселое сообщение в чат.\n" .
                      "Ситуация: Пользователь '$senderName' угощает всех участников чата.\n" .
                      "Предмет угощения (или текст пользователя): '$text'.\n" .
                      "Задача: Сформулируй фразу типа '$senderName угощает всех $text', но сделай это грамматически правильно, с юмором и лёгким стёбом. Заменяй нецензурные слова на безопасные аналоги.\n" .
                      "Используй 1-2 эмодзи. Выведи ТОЛЬКО текст сообщения. Не модифицируй имя пользователя.";
        }

        // The treat is already paid for. A disabled provider must not suppress the receipt.
        $aiMsg = AiResult::attempt(fn() => $this->bot->getModule('ai')?->query(
            $prompt, '', AiModule::CHATGPT, ChatGPT::CURRENT_MODEL
        ));
        if ($aiMsg !== null) {
            $msg .= htmlspecialchars(trim($aiMsg), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n\n";
        } else {
            // Fallbacks
             if ($isAlone) {
                $msg .= $this->bot->th('treat.alone', ['name' => $senderName, 'text' => $text]);
            } else {
                $msg .= $this->bot->th('treat.fallback', ['name' => $senderName, 'text' => $text]);
            }
        }
        $msg .= $this->bot->t('treat.level') . implode("\n", $beneficiaries) . "\n\n";
        $msg .= "FoxCoins: <code>" . number_format($newBalance, 2, '.', ' ') . "</code>\n";
        $msg .= $this->bot->t('treat.count', ['count' => $totalTreats]);

        $this->bot->sendMessage($msg, ['reply' => true]);
    }

    private function getActiveUsers(int $chatId): array
    {
        $botName = $this->bot->botName;
        $activeUsers = $this->bot->db->select("bot_messages", "user_id", [
            "AND" => [
                "bot_name" => $botName,
                "chat_id" => $chatId,
                "date[>=]" => \Medoo\Medoo::raw("DATE_SUB(NOW(), INTERVAL 10 MINUTE)")
            ],
            "GROUP" => "user_id"
        ]);
        
        if (empty($activeUsers)) {
            return [];
        }
        
        return array_map('intval', $activeUsers);
    }
    
    // Hook into message processing to update active status
    public function updateActivity(int $chatId, int $userId): void
    {
         // No longer using cache, activity is read directly from db
    }

    private function showSweetness(IncomingMessage $message): void
    {
        $chatId = $message->data['message']['chat']['id'];
        
        $walletModule = $this->bot->getModule('wallet');
        if (!$walletModule) {
             $this->bot->sendMessage($this->bot->t('wallet.unavailable'));
             return;
        }

        $sweetUsersList = $this->getSweetList($chatId);
        
        $evaModule = $this->bot->getModule('eva');
        $evaUserId = $evaModule ? $evaModule->getCurrentEva($chatId) : null;
        if ($evaUserId && !in_array($evaUserId, $sweetUsersList)) {
            $sweetUsersList[] = $evaUserId;
        }
        
        $displayList = [];
        $newList = [];
        
        foreach ($sweetUsersList as $userId) {
            $multiplier = $walletModule->getUserMultiplier($chatId, $userId);
            if ($multiplier > 1.0) {
                $sweetness = $multiplier - 1.0;
                
                // Keep in list
                $newList[] = $userId;

                // Get name
                $userData = $this->bot->db->get("bot_users", ["user_first_name", "user_username"], [
                    "AND" => ["bot_name" => $this->bot->botName, "user_id" => $userId]
                ]);

                $displayName = "<code>" . StringsHelper::formatTelegramMention($userId, $userData) . "</code>";
                
                $displayList[] = $displayName . " (" . number_format($sweetness, 2) . ")";
            }
        }
        
        // Update cache with pruned list
        if (count($newList) !== count($sweetUsersList)) {
             $this->cache->set("sweet_users_list_" . $chatId, $newList, 86400);
        }
        
        if (empty($displayList)) {
             $this->bot->sendMessage($this->bot->t('treat.no_sweet'), ['reply' => true]);
        } else {
             $msg = $this->bot->t('treat.ranking') . implode("\n", $displayList);
             $this->bot->sendMessage($msg, ['reply' => true, 'parse_mode' => 'html']);
        }
    }

    private function getSweetList(int $chatId): array
    {
        $key = "sweet_users_list_" . $chatId;
        return $this->cache->get($key) ?? [];
    }

    private function addToSweetList(int $chatId, array $userIds): void
    {
         $key = "sweet_users_list_" . $chatId;
         $list = $this->cache->get($key) ?? [];
         $updated = false;
         foreach ($userIds as $uid) {
             if (!in_array($uid, $list)) {
                 $list[] = $uid;
                 $updated = true;
             }
         }
         if ($updated) {
             $this->cache->set($key, $list, 86400);
         }
    }

    private function showTopTreats(IncomingMessage $message): void
    {
        $chatId = $message->data['message']['chat']['id'];
        $botName = $this->bot->botName;

        $topTreats = $this->bot->db->select("bot_token_ledger", [
            "[>]bot_users" => [
                "user_id" => "user_id",
                "bot_name" => "bot_name"
            ]
        ], [
            "bot_token_ledger.user_id",
            "total_spent_milli" => \Medoo\Medoo::raw("SUM(ABS(<amount_milli>))"),
            "count" => \Medoo\Medoo::raw("COUNT(*)"),
            "bot_users.user_username",
            "bot_users.user_first_name"
        ], [
            "AND" => [
                "bot_token_ledger.bot_name" => $botName,
                "bot_token_ledger.chat_id" => $chatId,
                "bot_token_ledger.reason" => 'TREAT_SPEND',
                "bot_token_ledger.user_id[!]" => 777000
            ],
            "GROUP" => ["bot_token_ledger.user_id"],
            "ORDER" => ["total_spent_milli" => "DESC"],
            "LIMIT" => 10
        ]);

        if (empty($topTreats)) {
            $this->bot->sendMessage($this->bot->t('treat.no_generous'), ['reply' => true]);
            return;
        }

        $text = $this->bot->t('treat.generous');
        $index = 1;
        foreach ($topTreats as $user) {
            $spent = (int)$user['total_spent_milli'] / WalletModule::FOX_SCALE;
            $name = "<code>" . StringsHelper::formatTelegramMention((int)$user['user_id'], $user) . "</code>";
            
            $medal = "<b>" . $index . ".</b> ";
            if ($index === 1) $medal = "🥇 ";
            elseif ($index === 2) $medal = "🥈 ";
            elseif ($index === 3) $medal = "🥉 ";

            $text .= $medal . $name . " — " . $user['count'] . " (" . number_format($spent, 0, '.', ' ') . ")\n";
            $index++;
        }

        $this->bot->sendMessage($text, ['reply' => true, 'parse_mode' => 'html']);
    }
}
