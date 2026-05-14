<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\CacheHelper;
use kirde\KobametalBot\Helpers\StringsHelper;
use PDO;

class WalletModule extends Module
{
    const FOX_SCALE = 1000;

    const EMOJI_GROWTH = "5474302746398083206";
    const EMOJI_EARN   = "5188429809075652179";
    const EMOJI_SPEND  = "5474251756546331691";
    const EMOJI_COIN   = "5474165603797340555";
    const EMOJI_WALLET = "5474231875142721755";

    /**
     * Configuration for token rewards.
     * Values are in milli-tokens (1 token = 1000 milli-tokens).
     */
    protected array $rewardConfig = [
        'text_milli_per_char'   => 5,     // 100 chars = 1 token
        'photo_fixed_milli'     => 125,    // 0.25 tokens
        'video_fixed_milli'     => 250,    // 0.5 tokens
        'voice_fixed_milli'     => -100,    // -0.1 tokens
        'audio_fixed_milli'     => 250,    // 0.5 tokens
        'sticker_fixed_milli'   => 50,    // 0.1 tokens
        'animation_fixed_milli' => 250,    // 0.5 tokens
        'document_fixed_milli'  => 250,    // 0.5 tokens
        'emoji_fixed_milli'     => 50,    // 0.1 tokens
        'dice_fixed_milli'      => 100,    // 0.2 tokens
        'poll_fixed_milli'      => 250,    // 0.5 tokens
        'video_note_fixed_milli'=> 125,    // 0.25 tokens
        'location_fixed_milli'  => 150,    // 0.3 tokens
        'contact_fixed_milli'   => 150,    // 0.3 tokens
        'max_reward_milli'      => 2000,   // Max 2 tokens per message
    ];

    private CacheHelper $cache;

    public function __construct($bot)
    {
        parent::__construct($bot);
        $this->cache = new CacheHelper();
    }

    public function getUserMultiplier(int $chatId, int $userId): float
    {
        $key = "multiplier_" . $chatId . "_" . $userId;
        $data = $this->cache->get($key);
        
        $baseMultiplier = 1.0;
        $evaModule = $this->bot->getModule('eva');
        $evaUserId = $evaModule ? $evaModule->getCurrentEva($chatId) : null;
        if ($evaUserId && $evaUserId == $userId) {
            $baseMultiplier = 3.0;
        }
        
        if (!$data) {
            return $baseMultiplier;
        }

        // Support new format with last_update
        if (isset($data['last_update'])) {
            $value = $data['value'];
            // Use original_base_time reference if available, otherwise fallback to last_update
            $baseTime = $data['original_base_time'] ?? $data['last_update'];
            
            // Calculate decay: 0.1 at each 5-minute mark (00, 05, 10, 15...) relative to base time
            $now = time();
            $baseBound = floor($baseTime / 300);
            $currentBound = floor($now / 300);
            
            $decaySteps = $currentBound - $baseBound;
            $decay = $decaySteps * 0.1;

            $currentValue = max($baseMultiplier, $value - $decay);
            return $currentValue;
        }

        // Fallback for old format (expires)
        if (isset($data['expires']) && $data['expires'] > time()) {
            return max($baseMultiplier, $data['value']);
        }

        return $baseMultiplier;
    }

    public function setUserMultiplier(int $chatId, int $userId, float $value, int $durationSeconds = 600): void
    {
        $key = "multiplier_" . $chatId . "_" . $userId;
        
        $baseMultiplier = 1.0;
        $evaModule = $this->bot->getModule('eva');
        $evaUserId = $evaModule ? $evaModule->getCurrentEva($chatId) : null;
        if ($evaUserId && $evaUserId == $userId) {
            $baseMultiplier = 3.0; // Sweetness 2
        }

        // Get current decayed value
        $current = $this->getUserMultiplier($chatId, $userId);
        
        // Add new value
        $newValue = $current + $value;
        
        // Read existing data to preserve original_base_time
        $data = $this->cache->get($key);
        $originalBaseTime = $data['original_base_time'] ?? time();

        // If current value (decayed) is back to baseMultiplier, reset the base time to now
        if ($current <= $baseMultiplier) {
             $originalBaseTime = time();
             $newValue = $baseMultiplier + $value; // Add bonus to base
        } else {
             $newValue = $current + $value;
        }
        
        // Save with original_base_time reference
        $this->cache->set($key, [
            // We want to store V_new. But what about T_base?
            // If we reset T_base to T_now, we lose the "partial" decay progress?
            // Or conversely, if we keep T_base, we are just adding to the curve.
            // V_new_store - f(T_now - T_base) = V_curr + Bonus
            // So V_new_store = V_curr + Bonus + f(T_now - T_base) = (V_store - f(...)) + Bonus + f(...) = V_store + Bonus.
            // YES! We just add bonus to the PREVIOUSLY STORED RAW VALUE, and keep T_base constant!
            // BUT we must cap floor at 1.0. If V_curr hit 1.0, we should reset.
            
            // Re-eval logic:
            // 1. Get raw stored data
            // 2. Calculate current decayed value
            // 3. If decayed value == 1.0, it means we fully reset. Start fresh: Value = 1.0 + Bonus, BaseTime = Now.
            // 4. If decayed value > 1.0, we are mid-decay.
            //    We want V_new_decayed at T_now = V_old_decayed + Bonus.
            //    Our formula is V(t) = V_stored - steps(t, t_base) * 0.1
            //    We want V(t_now) to jump up by Bonus.
            //    V_new_stored - steps(t_now, t_base) * 0.1 = (V_old_stored - steps(t_now, t_base) * 0.1) + Bonus
            //    => V_new_stored = V_old_stored + Bonus.
            //    So we just add bonus to the raw stored value and KEEP t_base!
        
            'value' => ($current <= $baseMultiplier) ? ($baseMultiplier + $value) : (($data['value'] ?? $baseMultiplier) + $value),
            'original_base_time' => ($current <= $baseMultiplier) ? time() : $originalBaseTime,
            'last_update' => time() // just for reference/debug
        ], 86400); 
    }

    public function getName(): string
    {
        return 'wallet';
    }

    public function getCommands(): array
    {
        return ['/balance', '/b', '/rebuild_wallets', '/topcoins', '/bottomcoins', '/bd', '/balancedetail', '/topspend', '/toppenalty', '/topshit'];
    }

    public function getDescription(): string
    {
        return 'Управление и проверка баланса FoxCoins.';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $cmd = strtolower($message->data['message']['text'] ?? '');
        if ($cmd !== '' && strpos($cmd, '/rebuild_wallets') === 0) {
             if (in_array($this->bot->userId, $this->bot->adminIds)) {
                 $this->rebuildWallets();
             }
             return;
        }

        if ($message->type === 'bot_command') {
            if ($this->bot->chatRestriction(false)) {
                return;
            }
            $cmdText = strtolower($message->data['message']['text'] ?? '');
            if (strpos($cmdText, '/topcoins') === 0) {
                $this->showTopHolders($message);
            } elseif (strpos($cmdText, '/bottomcoins') === 0) {
                $this->showBottomHolders($message);
            } elseif (strpos($cmdText, '/topspend') === 0) {
                $this->showTopSpenders($message);
            } elseif (strpos($cmdText, '/toppenalty') === 0) {
                $this->showTopPenalties($message);
            } elseif (strpos($cmdText, '/topshit') === 0) {
                $this->showTopShit($message);
            } elseif (strpos($cmdText, '/bd') === 0 || strpos($cmdText, '/balancedetail') === 0) {
                $this->showBalanceDetail($message);
            } else {
                $this->showBalance($message);
            }
            return;
        }

        // Passive handling for all other messages
        $this->processMessageReward($message);
    }

    public function shouldHandle(IncomingMessage $message): bool
    {
        // Don't reward commands or callback queries
        if ($message->type === 'bot_command' || $message->type === 'callback_query') {
            return false;
        }
        return true;
    }

    /**
     * Display current balance for the user in the current chat.
     */
    private function showBalance(IncomingMessage $message): void
    {
        $userId = $message->data['message']['from']['id'];
        $chatId = $message->data['message']['chat']['id'];
        $botName = $this->bot->botName;

        $wallet = $this->bot->db->get("bot_wallets", [
            "balance_milli",
            "reserved_milli"
        ], [
            "AND" => [
                "bot_name" => $botName,
                "chat_id" => $chatId,
                "user_id" => $userId
            ]
        ]);

        $balanceMilli = $wallet ? (int)$wallet['balance_milli'] : 0;
        $reservedMilli = $wallet ? (int)$wallet['reserved_milli'] : 0;
        
        $balance = $balanceMilli / self::FOX_SCALE;
        $available = ($balanceMilli - $reservedMilli) / self::FOX_SCALE;
        
        $walletEmoji = "<tg-emoji emoji-id=\"" . self::EMOJI_WALLET . "\">💰</tg-emoji>";
        $coinEmoji = "<tg-emoji emoji-id=\"" . self::EMOJI_COIN . "\">🪙</tg-emoji>";
        $text = $walletEmoji;
        $text .= " У вас на счету: " . $coinEmoji . " <code>" . number_format($balance, 2, '.', ' ') . "</code> <b>FoxCoins</b>\n";
        if ($reservedMilli > 0) {
            $text .= "В резерве: <code>" . number_format($reservedMilli / self::FOX_SCALE, 2, '.', ' ') . "</code>\n";
            $text .= "Доступно: <code>" . number_format($available, 2, '.', ' ') . "</code>\n";
        }
        
        $this->bot->sendMessage($text, ['reply' => true, 'parse_mode' => 'html']);
    }

    /**
     * Show top 10 token holders in the current chat.
     */
    private function showTopHolders(IncomingMessage $message): void
    {
        $chatId = $message->data['message']['chat']['id'];
        $botName = $this->bot->botName;

        // Join with bot_users to get usernames
        $topHolders = $this->bot->db->select("bot_wallets", [
            "[>]bot_users" => [
                "user_id" => "user_id",
                "bot_name" => "bot_name"
            ]
        ], [
            "bot_wallets.user_id",
            "bot_wallets.balance_milli",
            "bot_users.user_username",
            "bot_users.user_first_name"
        ], [
            "AND" => [
                "bot_wallets.bot_name" => $botName,
                "bot_wallets.chat_id" => $chatId,
                "bot_wallets.user_id[!]" => 777000 // Exclude system user
            ],
            "ORDER" => ["bot_wallets.balance_milli" => "DESC"],
            "LIMIT" => 10
        ]);

        if (empty($topHolders)) {
            $this->bot->sendMessage("В этом чате пока никто не заработал FoxCoins.");
            return;
        }

        $text = "<tg-emoji emoji-id=\"" . self::EMOJI_COIN . "\">🏆</tg-emoji> <b>Лидеры FoxCoins в этом чате:</b>\n\n";
        $index = 1;
        foreach ($topHolders as $holder) {
            $balance = (int)$holder['balance_milli'] / self::FOX_SCALE;
            $name = "<code>" . StringsHelper::formatTelegramMention((int)$holder['user_id'], $holder) . "</code>";
            
            $medal = "";
            if ($index === 1) $medal = "🥇 ";
            elseif ($index === 2) $medal = "🥈 ";
            elseif ($index === 3) $medal = "🥉 ";
            else $medal = "<b>" . $index . ".</b> ";

            $text .= $medal . $name . " — <code>" . number_format($balance, 2, '.', ' ') . "</code>\n";
            $index++;
        }

        $this->bot->sendMessage($text);
    }

    /**
     * Show top 10 token holders with negative balance in the current chat.
     */
    private function showBottomHolders(IncomingMessage $message): void
    {
        $chatId = $message->data['message']['chat']['id'];
        $botName = $this->bot->botName;

        // Join with bot_users to get usernames
        $bottomHolders = $this->bot->db->select("bot_wallets", [
            "[>]bot_users" => [
                "user_id" => "user_id",
                "bot_name" => "bot_name"
            ]
        ], [
            "bot_wallets.user_id",
            "bot_wallets.balance_milli",
            "bot_users.user_username",
            "bot_users.user_first_name"
        ], [
            "AND" => [
                "bot_wallets.bot_name" => $botName,
                "bot_wallets.chat_id" => $chatId,
                "bot_wallets.user_id[!]" => 777000, // Exclude system user
                "bot_wallets.balance_milli[<]" => 0 // Only negative balances
            ],
            "ORDER" => ["bot_wallets.balance_milli" => "ASC"],
            "LIMIT" => 10
        ]);

        if (empty($bottomHolders)) {
            $this->bot->sendMessage("В этом чате пока ни у кого нет отрицательного баланса. Все молодцы!");
            return;
        }

        $text = "📉 <b>Злостные должники FoxCoins:</b>\n\n";
        $index = 1;
        foreach ($bottomHolders as $holder) {
            $balance = (int)$holder['balance_milli'] / self::FOX_SCALE;
            $name = "<code>" . StringsHelper::formatTelegramMention((int)$holder['user_id'], $holder) . "</code>";
            
            $text .= "<b>" . $index . ".</b> " . $name . " — <code>" . number_format($balance, 2, '.', ' ') . "</code>\n";
            $index++;
        }

        $this->bot->sendMessage($text);
    }

    /**
     * Show top 10 spenders in the current chat.
     */
    private function showTopSpenders(IncomingMessage $message): void
    {
        $chatId = $message->data['message']['chat']['id'];
        $botName = $this->bot->botName;

        // Query ledger for negative amounts, sum them up
        $topSpenders = $this->bot->db->select("bot_token_ledger", [
            "[>]bot_users" => [
                "user_id" => "user_id",
                "bot_name" => "bot_name"
            ]
        ], [
            "bot_token_ledger.user_id",
            "total_spent_milli" => \Medoo\Medoo::raw("SUM(ABS(<amount_milli>))"),
            "bot_users.user_username",
            "bot_users.user_first_name"
        ], [
            "AND" => [
                "bot_token_ledger.bot_name" => $botName,
                "bot_token_ledger.chat_id" => $chatId,
                "bot_token_ledger.amount_milli[<]" => 0,
                "bot_token_ledger.user_id[!]" => 777000
            ],
            "GROUP" => ["bot_token_ledger.user_id"],
            "ORDER" => ["total_spent_milli" => "DESC"],
            "LIMIT" => 10
        ]);

        if (empty($topSpenders)) {
            $this->bot->sendMessage("В этом чате пока никто не тратил FoxCoins.");
            return;
        }

        $text = "<tg-emoji emoji-id=\"" . self::EMOJI_SPEND . "\">💸</tg-emoji> <b>Топ транжир FoxCoins в этом чате:</b>\n\n";
        $index = 1;
        foreach ($topSpenders as $spender) {
            $spent = (int)$spender['total_spent_milli'] / self::FOX_SCALE;
            $name = "<code>" . StringsHelper::formatTelegramMention((int)$spender['user_id'], $spender) . "</code>";
            
            $medal = "";
            if ($index === 1) $medal = "💰 ";
            elseif ($index === 2) $medal = "💵 ";
            elseif ($index === 3) $medal = "🪙 ";
            else $medal = "<b>" . $index . ".</b> ";

            $text .= $medal . $name . " — <code>" . number_format($spent, 2, '.', ' ') . "</code>\n";
            $index++;
        }

        $this->bot->sendMessage($text);
    }

    /**
     * Show top 10 penalty payers in the current chat.
     */
    private function showTopPenalties(IncomingMessage $message): void
    {
        $chatId = $message->data['message']['chat']['id'];
        $botName = $this->bot->botName;

        // Query ledger for specific penalty reasons, sum absolute amounts
        $topPenalties = $this->bot->db->select("bot_token_ledger", [
            "[>]bot_users" => [
                "user_id" => "user_id",
                "bot_name" => "bot_name"
            ]
        ], [
            "bot_token_ledger.user_id",
            "total_penalty_milli" => \Medoo\Medoo::raw("SUM(ABS(<amount_milli>))"),
            "bot_users.user_username",
            "bot_users.user_first_name"
        ], [
            "AND" => [
                "bot_token_ledger.bot_name" => $botName,
                "bot_token_ledger.chat_id" => $chatId,
                "bot_token_ledger.reason" => ['CHAT_CHECK_VIOLATION', 'COMBO_BREAK_PENALTY'],
                "bot_token_ledger.user_id[!]" => 777000
            ],
            "GROUP" => ["bot_token_ledger.user_id"],
            "ORDER" => ["total_penalty_milli" => "DESC"],
            "LIMIT" => 10
        ]);

        if (empty($topPenalties)) {
            $this->bot->sendMessage("В этом чате пока никого не штрафовали.", ['reply' => true]);
            return;
        }

        $text = "🚨 <b>Топ злостных нарушителей</b>\n\n";
        $text .= "<i>в FoxCoins</i>\n\n";
        $index = 1;
        foreach ($topPenalties as $penalty) {
            $amount = (int)$penalty['total_penalty_milli'] / self::FOX_SCALE;
            $name = "<code>" . StringsHelper::formatTelegramMention((int)$penalty['user_id'], $penalty) . "</code>";
            
            if ($index === 1) $medal = "👹 ";
            elseif ($index === 2) $medal = "👿 ";
            elseif ($index === 3) $medal = "💀 ";
            else $medal = "<b>" . $index . ".</b> ";

            $text .= $medal . $name . " — <code>" . number_format($amount, 2, '.', ' ') . "</code>\n";
            $index++;
        }

        $this->bot->sendMessage($text, ['reply' => true]);
    }

    /**
     * Show top 10 users who swore the most in the current chat.
     */
    private function showTopShit(IncomingMessage $message): void
    {
        $chatId = $message->data['message']['chat']['id'];
        $botName = $this->bot->botName;

        // Query ledger for specific penalty reason (CHAT_CHECK_VIOLATION), count incidents
        $topShit = $this->bot->db->select("bot_token_ledger", [
            "[>]bot_users" => [
                "user_id" => "user_id",
                "bot_name" => "bot_name"
            ]
        ], [
            "bot_token_ledger.user_id",
            "violation_count" => \Medoo\Medoo::raw("COUNT(1)"),
            "total_penalty_milli" => \Medoo\Medoo::raw("SUM(ABS(<amount_milli>))"),
            "bot_users.user_username",
            "bot_users.user_first_name"
        ], [
            "AND" => [
                "bot_token_ledger.bot_name" => $botName,
                "bot_token_ledger.chat_id" => $chatId,
                "bot_token_ledger.reason" => 'CHAT_CHECK_VIOLATION',
                "bot_token_ledger.user_id[!]" => 777000
            ],
            "GROUP" => ["bot_token_ledger.user_id"],
            "ORDER" => ["violation_count" => "DESC"],
            "LIMIT" => 10
        ]);

        if (empty($topShit)) {
            $this->bot->sendMessage("В этом чате пока никто не ругался.", ['reply' => true]);
            return;
        }

        $text = "💩 <b>Топ матершинников</b>\n\n";
        $index = 1;
        foreach ($topShit as $shit) {
            $count = (int)$shit['violation_count'];
            $amount = (int)$shit['total_penalty_milli'] / self::FOX_SCALE;
            $name = "<code>" . StringsHelper::formatTelegramMention((int)$shit['user_id'], $shit) . "</code>";
            
            if ($index === 1) $medal = "🤬 ";
            elseif ($index === 2) $medal = "👿 ";
            elseif ($index === 3) $medal = "🤡 ";
            else $medal = "<b>" . $index . ".</b> ";

            $text .= $medal . $name . " — <code>" . $count . "</code> раз(а) (на <code>" . number_format($amount, 2, '.', ' ') . "</code>)\n";
            $index++;
        }

        $this->bot->sendMessage($text, ['reply' => true]);
    }

    /**
     * Show detailed breakdown of earnings/spendings for the current user.
     */
    private function showBalanceDetail(IncomingMessage $message): void
    {
        $userId = $message->data['message']['from']['id'];
        $chatId = $message->data['message']['chat']['id'];
        $botName = $this->bot->botName;

        // Fetch all activities for this user in this chat from the ledger
        $activities = $this->bot->db->select("bot_token_ledger", [
            "amount_milli",
            "reason",
            "meta"
        ], [
            "AND" => [
                "bot_name" => $botName,
                "chat_id" => $chatId,
                "user_id" => $userId
            ]
        ]);

        if (empty($activities)) {
            $this->bot->sendMessage("У вас пока не было транзакций в этом чате.", ['reply' => true]);
            return;
        }

        $earnings = [];
        $spendings = [];
        $totalEarned = 0;
        $totalSpent = 0;

        foreach ($activities as $act) {
            $amount = (int)$act['amount_milli'];
            $meta = json_decode($act['meta'] ?? '{}', true);
            $type = $meta['type'] ?? $act['reason'];
            
            // Normalize names for display
            $displayType = $this->getDisplayType($type, $act['reason']);

            if ($amount >= 0) {
                $earnings[$displayType] = ($earnings[$displayType] ?? 0) + $amount;
                $totalEarned += $amount;
            } else {
                $spendings[$displayType] = ($spendings[$displayType] ?? 0) + abs($amount);
                $totalSpent += abs($amount);
            }
        }

        $growthEmoji = "<tg-emoji emoji-id=\"" . self::EMOJI_GROWTH . "\">📊</tg-emoji>";
        $text = $growthEmoji . " <b>Детализация FoxCoins</b>\n\n";

        $earningEmoji = "<tg-emoji emoji-id=\"" . self::EMOJI_EARN . "\">🪙</tg-emoji>";
        $spendingEmoji = "<tg-emoji emoji-id=\"" . self::EMOJI_SPEND . "\">🔥</tg-emoji>";
        $coinEmoji = "<tg-emoji emoji-id=\"" . self::EMOJI_COIN . "\">🪙</tg-emoji>";

        if (!empty($earnings)) {
            $text .= $earningEmoji . " <b>Заработано:</b>\n";
            foreach ($earnings as $label => $sum) {
                $text .= "• " . $label . ": <code>" . number_format($sum / self::FOX_SCALE, 2, '.', ' ') . "</code>\n";
            }
            $text .= "<b>Всего получено:</b> <code>" . number_format($totalEarned / self::FOX_SCALE, 2, '.', ' ') . "</code>\n\n";
        }

        if (!empty($spendings)) {
            $text .= $spendingEmoji . " <b>Потрачено:</b>\n";
            foreach ($spendings as $label => $sum) {
                $text .= "• " . $label . ": <code>" . number_format($sum / self::FOX_SCALE, 2, '.', ' ') . "</code>\n";
            }
            $text .= "<b>Всего списано:</b> <code>" . number_format($totalSpent / self::FOX_SCALE, 2, '.', ' ') . "</code>\n\n";
        }

        $balance = ($totalEarned - $totalSpent) / self::FOX_SCALE;
        $text .= $coinEmoji . " <b>Чистый баланс:</b> <code>" . number_format($balance, 2, '.', ' ') . "</code>";

        $this->bot->sendMessage($text, ['reply' => true, 'parse_mode' => 'html']);
    }

    private function getDisplayType(string $type, string $reason): string
    {
        $map = [
            'text' => 'Сообщения',
            'photo' => 'Фотографии',
            'video' => 'Видео',
            'animation' => 'GIF / Анимации',
            'voice' => 'Голосовые',
            'audio' => 'Аудио',
            'sticker' => 'Стикеры',
            'document' => 'Документы',
            'emoji' => 'Эмодзи',
            'dice' => 'Кубики / Игры',
            'poll' => 'Опросы',
            'video_note' => 'Видеосообщения',
            'location' => 'Геолокация',
            'contact' => 'Контакты',
            'IMAGE_GEN' => 'Генерация картинок',
            'IMAGE_EDIT' => 'Редактирование картинок',
            'CHAT_CHECK_VIOLATION' => 'Штраф за грубость',
            'COMBO_BREAK_PENALTY' => 'Прерывание комбо (штраф)',
            'COMBO_STREAK_REWARD' => 'Участие в комбо (награда)',
            'CHAT_REWARD' => 'Прочее общение',
            'TREAT_SPEND' => 'Угощения'
        ];

        return $map[$type] ?? ($map[$reason] ?? $type);
    }

    /**
     * Logic to calculate tokens and call awardForMessage
     */
    private function processMessageReward(IncomingMessage $message): void
    {
        $userId = $message->data['message']['from']['id'] ?? null;
        $chatId = $message->data['message']['chat']['id'] ?? null;
        $messageId = $message->data['message']['message_id'] ?? null;
        
        if (!$userId || !$chatId || !$messageId) return;

        $amountMilli = 0;
        $text = $message->data['message']['text'] ?? $message->data['message']['caption'] ?? '';
        $type = $message->type;
        $meta = ['type' => $type, 'len' => mb_strlen($text)];

        switch ($type) {
            case 'text':
                $amountMilli = mb_strlen($text) * $this->rewardConfig['text_milli_per_char'];
                break;
            case 'emoji':
                $amountMilli = !empty($text) ? mb_strlen($text) * $this->rewardConfig['text_milli_per_char'] : $this->rewardConfig['emoji_fixed_milli'];
                break;
            case 'photo':
                $amountMilli = $this->rewardConfig['photo_fixed_milli'] + (mb_strlen($text) * $this->rewardConfig['text_milli_per_char']);
                break;
            case 'dice':
                $amountMilli = $this->rewardConfig['dice_fixed_milli'];
                break;
            case 'poll':
                $amountMilli = $this->rewardConfig['poll_fixed_milli'];
                break;
            case 'video_note':
                $amountMilli = $this->rewardConfig['video_note_fixed_milli'];
                break;
            case 'location':
                $amountMilli = $this->rewardConfig['location_fixed_milli'];
                break;
            case 'contact':
                $amountMilli = $this->rewardConfig['contact_fixed_milli'];
                break;
            case 'video':
            case 'animation':
            case 'document':
                $amountMilli = $this->rewardConfig[$type . '_fixed_milli'] + (mb_strlen($text) * $this->rewardConfig['text_milli_per_char']);
                break;
            case 'voice':
                $amountMilli = $this->rewardConfig['voice_fixed_milli'];
                break;
            case 'audio':
                $amountMilli = $this->rewardConfig['audio_fixed_milli'];
                break;
            case 'sticker':
                $amountMilli = $this->rewardConfig['sticker_fixed_milli'];
                break;
        }

        // Reward Decay System
        $botName = $this->bot->botName;
        
        // Determine time window duration
        $decayMinutes = 15; // default for images, gifs, audio, video, stickers
        if ($type === 'text') {
            $decayMinutes = 1; // 1 minute for text messages
        }

        $recentMessagesCount = $this->bot->db->count("bot_messages", [
            "AND" => [
                "bot_name" => $botName,
                "chat_id" => $chatId,
                "user_id" => $userId,
                "type" => $type,
                "date[>=]" => \Medoo\Medoo::raw("DATE_SUB(NOW(), INTERVAL $decayMinutes MINUTE)")
            ]
        ]);
        
        $decayMultiplier = 1.0;
        if ($recentMessagesCount > 1) {
            $decaySteps = $recentMessagesCount - 1;
            $decayMultiplier = max(0.0, 1.0 - ($decaySteps * 0.1));
        }

        if ($decayMultiplier < 1.0) {
            $amountMilli = (int)($amountMilli * $decayMultiplier);
            $meta['decay'] = $decayMultiplier;
        }

        // Check for Sweetness Multiplier (Treat Effect)
        $multiplier = $this->getUserMultiplier((int)$chatId, (int)$userId);
        if ($multiplier > 1.0 && $amountMilli > 0) {
            $amountMilli = (int)($amountMilli * $multiplier);
        }

        // Low balance boost: x1.5 if user has less than 10 tokens
        if ($amountMilli > 0) {
            $currentBalanceMilli = (int)($this->bot->db->get("bot_wallets", "balance_milli", [
                "AND" => [
                    "bot_name" => $botName,
                    "chat_id" => $chatId,
                    "user_id" => $userId
                ]
            ]) ?? 0);

            if ($currentBalanceMilli < 10 * self::FOX_SCALE) {
                $amountMilli = (int)($amountMilli * 1.5);
                $meta['low_balance_boost'] = 1.5;
            }
        }

        // Apply global limit
        $amountMilli = min($amountMilli, $this->rewardConfig['max_reward_milli']);

        if ($amountMilli != 0) {
            $this->awardForMessage($this->bot->botName, $chatId, $messageId, $userId, (int)$amountMilli, $meta);
        }
    }

    /**
     * 1) awardForMessage
     * Implementation following instructions precisely.
     */
    public function awardForMessage(string $botName, int $chatId, int $messageId, int $userId, int $rewardMilli, array $meta = []): array
    {
        // idem_str = bot_name + ":msg:" + chat_id + ":" + message_id + ":" + user_id
        $idemStr = $botName . ":msg:" . $chatId . ":" . $messageId . ":" . $userId;
        $idemKey = hash('sha256', $idemStr, true);

        $result = ['awarded' => false, 'balance' => 0];

        try {
            $this->bot->db->action(function($db) use ($botName, $chatId, $messageId, $userId, $rewardMilli, $idemKey, $meta, &$result) {
                // Check if already processed (Idempotency)
                if ($db->has("bot_token_ledger", ["idem_key" => $idemKey])) {
                    $result['awarded'] = false;
                    return;
                }

                // Get internal message ID if exists
                $internalMsg = $db->get("bot_messages", "id", [
                    "AND" => [
                        "bot_name" => $botName,
                        "chat_id" => $chatId,
                        "message_id" => $messageId
                    ]
                ]);

                // Insert into ledger
                $db->insert("bot_token_ledger", [
                    "bot_name" => $botName,
                    "chat_id" => $chatId,
                    "user_id" => $userId,
                    "amount_milli" => $rewardMilli,
                    "reason" => 'CHAT_REWARD',
                    "ref_type" => 'MESSAGE',
                    "ref_id" => $internalMsg ?: null,
                    "idem_key" => $idemKey,
                    "meta" => json_encode($meta)
                ]);

                // Upsert wallet
                $walletExists = $db->has("bot_wallets", [
                    "AND" => [
                        "bot_name" => $botName,
                        "chat_id" => $chatId,
                        "user_id" => $userId
                    ]
                ]);

                if (!$walletExists) {
                    $newBalance = $rewardMilli;
                    $db->insert("bot_wallets", [
                        "bot_name" => $botName,
                        "chat_id" => $chatId,
                        "user_id" => $userId,
                        "balance_milli" => $newBalance,
                        "reserved_milli" => 0
                    ]);
                    $result['balance'] = $newBalance;
                } else {
                    // Update balance (can be negative)
                    $current = (int)$db->get("bot_wallets", "balance_milli", [
                        "AND" => [
                            "bot_name" => $botName,
                            "chat_id" => $chatId,
                            "user_id" => $userId
                        ]
                    ]);
                    $newBalance = $current + $rewardMilli;
                    
                    $db->update("bot_wallets", [
                        "balance_milli" => $newBalance
                    ], [
                        "AND" => [
                            "bot_name" => $botName,
                            "chat_id" => $chatId,
                            "user_id" => $userId
                        ]
                    ]);
                    $result['balance'] = $newBalance;
                }

                $result['awarded'] = true;
            });
        } catch (\Exception $e) {
            // Log error or handle
            $this->bot->log("awardForMessage Error: " . $e->getMessage());
        }

        return $result;
    }

    /**
     * 2) spendTokens
     * Lock wallet row FOR UPDATE, Verify funds, Insert Ledger, Update Wallet.
     */
    public function spendTokens(string $botName, int $chatId, int $userId, $refId, int $costMilli, string $reason, string $refType = 'ORDER', array $meta = [], bool $allowPartial = false): array
    {
        // idem_str = bot_name + ":" + refType + ":" + chat_id + ":" + refId + ":" + user_id
        $idemStr = $botName . ":" . strtolower($refType) . ":" . $chatId . ":" . $refId . ":" . $userId;
        $idemKey = hash('sha256', $idemStr, true);

        $result = ['spent' => false, 'error' => null, 'spent_milli' => 0];

        try {
            $this->bot->db->action(function($db) use ($botName, $chatId, $userId, $refId, $costMilli, $reason, $refType, $idemKey, $meta, $allowPartial, &$result) {
                // Idempotency check
                if ($db->has("bot_token_ledger", ["idem_key" => $idemKey])) {
                    $result['spent'] = true; // Already processed
                    // We can't easily know the past spent_milli here without another query, 
                    // but usually idempotency is for retries.
                    return;
                }

                // Lock wallet row FOR UPDATE
                $pdo = $db->pdo;
                $stmt = $pdo->prepare("SELECT balance_milli, reserved_milli FROM " . $this->bot->getDbPrefix() . "bot_wallets WHERE bot_name = ? AND chat_id = ? AND user_id = ? FOR UPDATE");
                $stmt->execute([$botName, $chatId, $userId]);
                $wallet = $stmt->fetch(PDO::FETCH_ASSOC);

                $balance = $wallet ? (int)$wallet['balance_milli'] : 0;
                $reserved = $wallet ? (int)$wallet['reserved_milli'] : 0;
                $available = $balance - $reserved;

                $actualSpendMilli = $costMilli;
                if ($available < $costMilli) {
                    if ($allowPartial && $available > 0) {
                        $actualSpendMilli = $available;
                    } else {
                        $result['spent'] = false;
                        $result['error'] = 'INSUFFICIENT_FUNDS';
                        return false; // Rollback
                    }
                }

                // Insert negative into ledger
                $db->insert("bot_token_ledger", [
                    "bot_name" => $botName,
                    "chat_id" => $chatId,
                    "user_id" => $userId,
                    "amount_milli" => -$actualSpendMilli,
                    "reason" => $reason,
                    "ref_type" => $refType,
                    "ref_id" => $refId,
                    "idem_key" => $idemKey,
                    "meta" => json_encode($meta)
                ]);

                // Update wallet
                $db->update("bot_wallets", [
                    "balance_milli[-]" => $actualSpendMilli
                ], [
                    "AND" => [
                        "bot_name" => $botName,
                        "chat_id" => $chatId,
                        "user_id" => $userId
                    ]
                ]);

                $result['spent'] = true;
                $result['spent_milli'] = $actualSpendMilli;
            });
        } catch (\Exception $e) {
            $this->bot->log("spendTokens Error: " . $e->getMessage());
            $result['error'] = 'DB_ERROR';
        }

        return $result;
    }

    /**
     * Integrity check: rebuild wallets from ledger
     */
    public function rebuildWallets(): void
    {
        $this->bot->db->action(function($db) {
            // Clear existing wallets to be safe, or just update? 
            // Rebuild is simpler if we truncate or clear first.
            $db->delete("bot_wallets", ["bot_name" => $this->bot->botName]);

            // Sum by user/chat
            $summaries = $db->select("bot_token_ledger", [
                "chat_id",
                "user_id",
                "total" => \Medoo\Medoo::raw("SUM(amount_milli)")
            ], [
                "bot_name" => $this->bot->botName,
                "GROUP" => ["chat_id", "user_id"]
            ]);

            foreach ($summaries as $row) {
                $db->insert("bot_wallets", [
                    "bot_name" => $this->bot->botName,
                    "chat_id" => $row['chat_id'],
                    "user_id" => $row['user_id'],
                    "balance_milli" => $row['total'],
                    "reserved_milli" => 0
                ]);
            }
        });

        $this->bot->sendMessage("✅ Wallets rebuilt successfully from ledger.", ['reply' => true]);
    }
}
