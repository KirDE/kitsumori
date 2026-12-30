<?php

namespace kirde\KobametalBot;

class ChatActions
{
    private Bot $bot;
    public function __construct(Bot $bot)
    {
        $this->bot = $bot;
    }

    public function chatCheck($message)
    {
        if (!$this->bot->chatFeatureEnabled('profanity_filter')) {
            return;
        }
        $pattern = '#(?<![а-яё])(?:(?:(?:у|[нз]а|na|(?:хитро|не)?вз?[ыьъ]|с[ьъ]|(?:и|ра)[зс]ъ?|(?:о[тб]|п[оа]д)[ьъ]?|(?:\S(?=[а-яё]))+?[оаеи-])-?)?(?:[её](?:б(?:(?=$|[^а-яё])|а|е|ё|и|й|л|н|о(?![рй])|р(?!ач)|т|у|х|ц|ч|ш|щ|ь|ы|ю|я)|п[уа](?:ц|тс))|и[пб][ае][тцд][ьъ]).*?|(?:(?:н[иеа]|(?:ра|и)[зс]|[зд]?[ао](?:т|дн[оа])?|с(?:м[еи])?|а[пб]ч|в[ъы]?|пр[еи])-?)?ху(?:[яйиеёю]|л+и(?!ган)).*?|бл(?:[эя]|еа?)(?:[дт][ьъ]?)?|сука|(?:(?:у|[нз]а|(?:хитро|не)?вз?[ыьъ]|с[ьъ]|(?:и|ра)[зс]ъ?|(?:о[тб]|п[оа]д)[ьъ]?|пр[еи])-?)?г[ао]ндон[а-яё]*|\S*?(?:п(?:[иеё]зд|ид[аое]?р|ед(?:р(?!о)|[аое]р|ик)|охую)|бля(?:[дбц]|тс)|[ое]ху[яйиеё]|хуйн).*?|(?:о[тб]?|про|на|na|вы)?м(?:анд(?:[ауеыи](?:л(?:и[сзщ])?[ауеиы])?|ой|[ао]в.*?|юк(?:ов|[ауи])?|е[нт]ь|ища)|уд(?:[яаиое].+?|е?н(?:[ьюия]|ей))|[ао]л[ао]ф[ьъ](?:[яиюе]|[еёо]й))|елд[ауые].*?|ля[тд]ь|(?:[нз]а|na|по|po)[хh])(?![а-яё])#ui';
        if (preg_match($pattern, self::prepareProfanityCheck($message))) {
            $phrases = [
                $this->bot->t('chat.profanity_0'),
                $this->bot->t('chat.profanity_1'),
                $this->bot->t('chat.profanity_2'),
                $this->bot->t('chat.profanity_3'),
                $this->bot->t('chat.profanity_4'),
                $this->bot->t('chat.profanity_5'),
                $this->bot->t('chat.profanity_6'),
                $this->bot->t('chat.profanity_7'),
                $this->bot->t('chat.profanity_8'),
                $this->bot->t('chat.profanity_9')
            ];
            $phrases2 = [
                $this->bot->t('chat.correction_0'),
                $this->bot->t('chat.correction_1'),
                $this->bot->t('chat.correction_2'),
                $this->bot->t('chat.correction_3'),
                $this->bot->t('chat.correction_4'),
                $this->bot->t('chat.correction_5'),
                $this->bot->t('chat.correction_6'),
                $this->bot->t('chat.correction_7'),
                $this->bot->t('chat.correction_8'),
                $this->bot->t('chat.correction_9')
            ];
            $fixed = "Если сообщение явно оскорбительного характера, то перепиши его без мата. 
            Если невозможно переписать, то напиши короткое милое предложение от первого лица, описывающее тебя.
            В сообщении может быть транслит, не являющийся оскорбительным, но пишущийся похоже.
            Если сообщение нормальное - напиши 'false'";
            $reply = Helpers\AiResult::attempt(fn() => $this->bot->getModule('ai')?->query($message, $fixed));
            if (!$this->bot->chatFeatureEnabled('profanity_filter')) { return; }
            // Transport failures must not become moderation replies or coin penalties.
            if ($reply !== null && strcasecmp(trim($reply), 'false') !== 0) {
                $deductionMessage = "";
                $costMilli = 2000; // 2.0 FoxCoins
                
                // Try to deduct tokens
                $walletModule = $this->bot->getModule('wallet');

                if ($walletModule) {
                    $orderId = (int)$this->bot->incomingMessage->data['message']['message_id'];
                    $spend = $walletModule->spendTokens(
                        $this->bot->botName,
                        $this->bot->chatId,
                        $this->bot->userId,
                        $orderId,
                        $costMilli,
                        'CHAT_CHECK_VIOLATION',
                        'MESSAGE',
                        ['original_message' => $message],
                        true // allowPartial
                    );
                    
                    if ($spend['already_processed']) {
                        return;
                    }
                    if ($spend['spent'] && $spend['spent_milli'] > 0) {
                        $spendEmoji = "<tg-emoji emoji-id=\"5474251756546331691\">💸</tg-emoji>";
                        $deductionMessage = "\n\n" . $this->bot->t('chat.deduction', ['emoji' => $spendEmoji, 'cost' => $spend['spent_milli'] / 1000]);
                    }
                }

                $this->bot->sendMessage(
                    htmlspecialchars($phrases[array_rand($phrases)]) . "\n" . 
                    htmlspecialchars($phrases2[array_rand($phrases)]) . "\n" .
                    "<span class=\"tg-spoiler\">" . htmlspecialchars($reply) . "</span>" . 
                    $deductionMessage, 
                    ['reply' => true, 'parse_mode' => 'html']
                );
            }
        }
    }

    public static function prepareProfanityCheck(string $message): string
    {
        // An asterisk inside a word is the chat's accepted way to mask it.
        // Remove only those masked words before checking; standalone asterisks
        // and any unmasked profanity in the same message remain detectable.
        return preg_replace(
            '/(?<![\p{L}\p{N}_])[\p{L}\p{N}_]+(?:\*+[\p{L}\p{N}_]+)+(?![\p{L}\p{N}_])/u',
            '',
            $message
        );
    }

    public function emojiCheck($textMessage)
    {
        if (stripos($textMessage, "🧠🧠🧠") !== false
            && in_array(5431817050165102289, $this->bot->incomingMessage->customEmojis)
            && in_array(5429364799932743953, $this->bot->incomingMessage->customEmojis)
            && in_array(5429159122538874556, $this->bot->incomingMessage->customEmojis)) {

            $this->bot->function = 'question';
            $this->bot->runModule('question', explode(' ', ($this->bot->themeProfile()['reaction_prompts']['praise']??'Поблагодари за личную похвалу.')));
        } else if (stripos($textMessage, "🧠🧠") !== false
            && in_array(5431817050165102289, $this->bot->incomingMessage->customEmojis)
            && in_array(5429159122538874556, $this->bot->incomingMessage->customEmojis)) {
            $this->bot->function = 'question';
            $this->bot->runModule('question', 
                explode(' ', ($this->bot->themeProfile()['reaction_prompts']['insult']??'Ответь на оскорбление без грубости. Сообщение: ').str_ireplace("🧠🧠", '', $textMessage.''))
            );
        }
    }

    public function aliasCheck(string $textMessage): bool
    {
        if (str_starts_with(ltrim($textMessage), '/') ||
            !self::containsAlias($textMessage,$this->bot->themeProfile()['alias_pattern']??null)) {
            return false;
        }

        $questionModule = $this->bot->getModule('question');
        if (!$questionModule || !method_exists($questionModule, 'handleChatComment')) {
            return false;
        }

        $messageId = $this->bot->incomingMessage->data['message']['message_id'] ?? 'unknown';
        $this->bot->log('ChatActions: configured alias matched for message_id=' . $messageId);
        $this->bot->function = 'question';
        $questionModule->handleChatComment($this->bot->incomingMessage);
        return true;
    }

    public static function containsAlias(string $textMessage,?string $pattern): bool
    {
        return $pattern!==null && preg_match('/(?<![\p{L}\p{N}_])(?:'.$pattern.')(?![\p{L}\p{N}_])/iu',$textMessage)===1;
    }

    /**
     * Keyword auto-reply configuration.
     * 'keywords' — list of trigger words/phrases (lowercase).
     * 'reply'    — the bot's response.
     * 'match'    — 'exact' (full message must equal keyword) or 'contains' (keyword anywhere in the message).
     */

    public function keywordCheck($textMessage)
    {
        // Clean punctuation, symbols, and whitespace from edges
        $cleanText = preg_replace('/^[\p{P}\p{S}\s]+|[\p{P}\p{S}\s]+$/u', '', mb_strtolower($textMessage));

        foreach (($this->bot->themeProfile()['keywords']??[]) as $entry) {
            foreach ($entry['keywords'] as $keyword) {
                $matched = ($entry['match'] === 'exact')
                    ? ($cleanText === $keyword)
                    : (mb_strpos($cleanText, $keyword) !== false);

                if ($matched) {
                    $this->bot->sendMessage($entry['reply'], ['reply' => true]);
                    if ((int)($entry['mute_seconds'] ?? 0) > 0) {
                        $this->keywordMute((int)$entry['mute_seconds']);
                    }
                    break; // Exit the inner loop to prevent multiple matches for the same entry, but continue checking other entries
                }
            }
        }
    }

    private function keywordMute(int $baseSeconds): void
    {
        $chat = (int)$this->bot->chatId;
        $user = (int)$this->bot->userId;
        $message = (int)($this->bot->incomingMessage->data['message']['message_id'] ?? 0);
        if ($chat >= 0 || $user <= 0 || $message <= 0) {
            return;
        }

        // The old mute_count_<user> had no chat identity and cannot seed this state.
        $key = "keyword_mute_{$chat}_{$user}";
        $ledger = new Helpers\BotGuardRepository($this->bot->db->pdo, $this->bot->getDbPrefix(), $this->bot->botName);
        try {
            $ledger->locked($key, function () use ($key, $chat, $user, $message, $baseSeconds): void {
                $now = time();
                $zone = $this->bot->chatSettingsRepository()?->get($chat)['timezone'] ?? date_default_timezone_get();
                $day = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d');
                $state = json_decode($this->bot->getState($key) ?: '{}', true, 16, JSON_THROW_ON_ERROR);
                $seen = array_filter($state['seen'] ?? [], static fn(int $at) => $at > $now - 86400);
                if (isset($seen[$message])) {
                    return;
                }

                // Claim before the API call. A lost response must not trigger another attempt,
                // including a retry after local midnight or another matching keyword rule.
                $seen[$message] = $now;
                $count = ($state['day'] ?? null) === $day ? (int)$state['count'] : 0;
                $state = ['day' => $day, 'count' => $count, 'seen' => $seen];
                $this->bot->setState($key, json_encode($state, JSON_THROW_ON_ERROR));
                if ($this->bot->muteUser($user, $baseSeconds * ($count + 1), $chat)) {
                    ++$state['count'];
                    $this->bot->setState($key, json_encode($state, JSON_THROW_ON_ERROR));
                }
            }, transactionalSqlite: false);
        } catch (\Throwable $error) {
            $this->bot->log('keyword_mute_error=' . $error::class);
        }
    }

    public function stringCheck($string)
    {
        if (time() < strtotime('2026-01-01 12:00:00') && (stripos(mb_strtolower($string), 'новы') !== false || stripos(mb_strtolower($string), 'ново') !== false)) {
            $this->bot->function = 'question';
            $this->bot->runModule('question', 
                explode(' ', 'Поздравь написавшего ('.$this->bot->userName.') с новым 2026 годом! . Если в сообщении что то особенное, то можно поздравить основываясь на это. вот сообщение: '.$string)
            );
        }
    }

    public function comboCheck()
    {
        if ($this->bot->chatRestriction(false)) {
            return;
        }
        // Exclude service events from streak detection
        $excludedTypes = Bot::SERVICE_EVENT_TYPES;

        // A later update may already have been persisted by another worker.
        $breakerMsgId = (int)($this->bot->incomingMessage->data['message']['message_id'] ?? 0);
        if ($breakerMsgId <= 0) {
            return;
        }
        $messages = $this->bot->db->select("bot_messages", [
            "message_id",
            "user_id",
            "message",
            "type"
        ], [
            "AND" => [
                "bot_name" => $this->bot->botName,
                "chat_id" => $this->bot->chatId,
                "message_id[<=]" => $breakerMsgId,
                "type[!]" => $excludedTypes
            ],
            "ORDER" => ["bot_messages.message_id" => "DESC"],
            "LIMIT" => 300
        ]);

        if (count($messages) < 2 || (int)$messages[0]['message_id'] !== $breakerMsgId
            || (int)$messages[0]['user_id'] !== (int)$this->bot->userId) {
            return;
        }

        foreach ($messages as &$message) {
            $message['message'] = Helpers\StringsHelper::getComboMessageKey(
                (string)($message['message'] ?? ''),
                $message['type'] ?? null
            );
        }
        unset($message);

        // bot_command can break a streak but cannot itself be the basis of one
        if ($messages[1]['type'] === 'bot_command') {
            return;
        }

        $comboText = $messages[1]['message'];
        $comboCount = 1; 
        $participants = [$messages[1]['user_id']];
        $streakMessageIds = [$messages[1]['message_id']];
        $lastUser = $messages[1]['user_id'];

        for ($i = 2; $i < count($messages); $i++) {
            $msg = $messages[$i];
            if ($msg['message'] === $comboText) {
                $streakMessageIds[] = $msg['message_id'];
                if ($msg['user_id'] !== $lastUser) {
                    $comboCount++;
                    $participants[] = $msg['user_id'];
                    $lastUser = $msg['user_id'];
                }
            } else {
                break;
            }
        }

        $uniqueParticipantsIds = array_unique($participants);

        if (
            $messages[0]['message'] !== $comboText
            && count($uniqueParticipantsIds) > 2 
        ) {
            $usersCount = count($uniqueParticipantsIds);
            
            // Now fetch names for the breakdown since we actually have a combo break
            $usersData = $this->bot->db->select("bot_users", [
                "user_id",
                "user_username",
                "user_first_name"
            ], [
                "AND" => [
                    "bot_name" => $this->bot->botName,
                    "user_id" => $uniqueParticipantsIds
                ]
            ]);
            
            $participantsDataMap = [];
            foreach ($usersData as $ud) {
                $participantsDataMap[$ud['user_id']] = [
                    'username' => $ud['user_username'],
                    'first_name' => $ud['user_first_name']
                ];
            }
            
            $walletModule = $this->bot->getModule('wallet');
            $transactionInfo = "";

            if ($walletModule) {
                $breakerId = $this->bot->userId;
                $chatId = $this->bot->chatId;
                $botName = $this->bot->botName;

                // Deduct from breaker
                $penaltyMilli = $usersCount * 1000;
                $spend = $walletModule->spendTokens(
                    $botName,
                    $chatId,
                    $breakerId,
                    $breakerMsgId,
                    $penaltyMilli,
                    'COMBO_BREAK_PENALTY',
                    'MESSAGE',
                    ['participants_count' => $usersCount],
                    true // allowPartial
                );

                if ($spend['already_processed']) {
                    return;
                }

                // Get breaker info
                $breakerName = !empty($this->bot->userName) ? "@" . $this->bot->userName : $this->bot->incomingMessage->data['message']['from']['first_name'];
                $breakerName = htmlspecialchars($breakerName);

                if ($spend['spent'] && $spend['spent_milli'] > 0) {
                    $actualSpentMilli = (int)$spend['spent_milli'];
                    $actualSpent = $actualSpentMilli / 1000;
                    
                    $spendEmoji = "<tg-emoji emoji-id=\"5474251756546331691\">💸</tg-emoji>";
                    $alertEmoji = "<tg-emoji emoji-id=\"5474302746398083206\">🚨</tg-emoji>";
                    
                    $transactionInfo .= "\n\n" . $alertEmoji . $this->bot->t('chat.penalty');
                    $transactionInfo .= $spendEmoji . " <code>{$breakerName}</code> — <code>" . number_format($actualSpent, $actualSpentMilli % 10 ? 3 : 2, '.', ' ') . "</code> FoxCoins";
                    if ($actualSpentMilli < $penaltyMilli) {
                        $transactionInfo .= $this->bot->t('chat.all_balance');
                    }

                    // Check which streak participants edited their messages
                    $editedUserIds = [];
                    if (!empty($streakMessageIds)) {
                        $edits = $this->bot->db->select("bot_message_edits", [
                            "user_id"
                        ], [
                            "AND" => [
                                "bot_name" => $botName,
                                "chat_id" => $chatId,
                                "message_id" => $streakMessageIds
                            ]
                        ]);
                        foreach ($edits as $edit) {
                            $editedUserIds[] = $edit['user_id'];
                        }
                        $editedUserIds = array_unique($editedUserIds);
                    }

                    // Award to participants
                    // Reward should not be higher than deducted amount.
                    $rewardPerParticipantMilli = (int)floor($actualSpentMilli / $usersCount);
                    
                    if ($rewardPerParticipantMilli > 0) {
                        $earnEmoji = "<tg-emoji emoji-id=\"5188429809075652179\">🎁</tg-emoji>";
                        $starEmoji = "<tg-emoji emoji-id=\"5474165603797340555\">⭐</tg-emoji>";
                        $editEmoji = "✏️";
                        
                        $transactionInfo .= "\n\n" . $earnEmoji . $this->bot->t('chat.rewards');
                        foreach ($uniqueParticipantsIds as $participantId) {
                            $pData = $participantsDataMap[$participantId] ?? ['username' => '', 'first_name' => 'Участник'];
                            $pName = !empty($pData['username']) ? "@" . $pData['username'] : $pData['first_name'];
                            $pName = htmlspecialchars($pName);

                            // Deny reward if user edited their streak message
                            if (in_array($participantId, $editedUserIds)) {
                                $transactionInfo .= $this->bot->t('chat.no_reward', ['emoji' => $editEmoji, 'name' => $pName]);
                                continue;
                            }

                            $award = $walletModule->awardForMessage(
                                $botName,
                                $chatId,
                                $breakerMsgId,
                                (int)$participantId,
                                $rewardPerParticipantMilli,
                                ['reason' => 'COMBO_STREAK_REWARD', 'breaker_user_id' => $breakerId]
                            );
                            
                            if ($award['awarded']) {
                                $transactionInfo .= $starEmoji . " <code>{$pName}</code> + <code>" . number_format($rewardPerParticipantMilli / 1000, $rewardPerParticipantMilli % 10 ? 3 : 2, '.', ' ') . "</code>\n";
                            }
                        }
                    }
                }
            }

            $this->bot->sendMessage(
                $this->bot->t('chat.combo', ['messages' => $comboCount, 'users' => $usersCount]) . $transactionInfo,
                ['reply' => true, 'parse_mode' => 'html']
            );
        }
    }

    public function suggestCommand(string $textMessage)
    {
        if ($this->bot->chatRestriction(false)) {
            return;
        }

        // Extract the entered command (first word, e.g., /top)
        $enteredCmd = trim(explode(' ', $textMessage)[0]);
        $enteredCmdLower = mb_strtolower($enteredCmd);

        // Strip the bot name if it is attached, e.g. /top@ExampleBot -> /top
        $enteredCmdLower = str_ireplace(mb_strtolower($this->bot->botName), "", $enteredCmdLower);

        if (strlen($enteredCmdLower) <= 1) {
            return;
        }

        // Collect all valid commands across all modules
        $allCommands = [];
        foreach ($this->bot->getModules() as $module) {
            $allCommands = array_merge($allCommands, $module->getCommands());
        }
        $allCommands = array_unique($allCommands);

        $suggestions = [];
        foreach ($allCommands as $command) {
            $commandLower = mb_strtolower($command);
            
            // Calculate Levenshtein distance
            $distance = levenshtein($enteredCmdLower, $commandLower);
            
            // Check for prefix match (e.g. /top is the start of /topcoins)
            $isPrefix = (mb_strpos($commandLower, $enteredCmdLower) === 0);
            $isSubstring = ($isPrefix || mb_strpos($commandLower, $enteredCmdLower) !== false || mb_strpos($enteredCmdLower, $commandLower) !== false);
            
            if ($distance <= 3 || $isSubstring) {
                // Score scoring: lower is better (more similar)
                $score = $distance;
                if ($isPrefix) {
                    $score -= 10; // Massive boost for prefix matches (highly relevant!)
                } elseif ($isSubstring) {
                    $score -= 2; // Medium boost for substring matches
                }
                $suggestions[$command] = $score;
            }
        }

        if (!empty($suggestions)) {
            // Sort suggestions by score (ascending: lower is more similar)
            asort($suggestions);
            
            // Pick top 5 suggestions
            $topSuggestions = array_slice(array_keys($suggestions), 0, 5);
            
            // Format suggestion message
            $formatted = implode($this->bot->t('common.or'), array_map(fn($cmd) => "<code>{$cmd}</code>", $topSuggestions));
            
            $this->bot->sendMessage(
                $this->bot->t('chat.unknown_command', ['commands' => $formatted]),
                ['reply' => true, 'parse_mode' => 'html']
            );
        }
    }
}
