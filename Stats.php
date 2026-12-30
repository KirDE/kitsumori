<?php

namespace kirde\KobametalBot;

use kirde\KobametalBot\Helpers\EconomyFormatter;
use kirde\KobametalBot\Helpers\StringsHelper;

/**
 * Stats class for analyzing bot message statistics
 */
class Stats
{
    private const TELEGRAM_SYSTEM_USER_ID = 777000;

    // The archive stores plain text without mention entities. Skip links and email addresses before matching usernames.
    private const PING_PATTERN = '~(?:\b(?:[a-z][a-z0-9+.-]*://|www\.|t\.me/)[^\s<>]+'
        . '|(?<![\p{L}\p{N}._%+-])[\p{L}\p{N}._%+-]+@[a-z0-9.-]+\.[a-z]{2,})(*SKIP)(*F)'
        . '|(?<![\p{L}\p{M}\p{N}_@/])@([a-z0-9_]{1,32})(?![\p{L}\p{M}\p{N}_@])~iu';

    private const SPECIAL_WORDS_MAP = [
        'word_jojo' => '/\b(джо джо|jo jo|jojo|джоджо)\b/iu',
        'word_frieren' => '/\b(frieren|фрирен)\b/iu',
    ];

    private Bot $bot;

    public function __construct(Bot $bot)
    {
        $this->bot = $bot;
    }

    public static function detectSpecialWords(string $content, array $themeWords = []): array
    {
        $matches = [];
        foreach (self::SPECIAL_WORDS_MAP as $wordType => $pattern) {
            if (preg_match($pattern, $content)) {
                $matches[] = $wordType;
            }
        }
        foreach ($themeWords as $word) {
            if (preg_match('/(?<!\w)' . preg_quote($word, '/') . '(?!\w)/iu', $content)) {
                $matches[] = 'word_babymetal'; // Preserve the existing report key.
                break;
            }
        }
        return $matches;
    }

    public static function isSystemUserId(int $userId): bool
    {
        return $userId === self::TELEGRAM_SYSTEM_USER_ID;
    }

    private function db(): \Medoo\Medoo
    {
        return $this->bot->db;
    }

    private function botName(): string
    {
        return $this->bot->botName;
    }

    /**
     * Count messages by type and user for the given period
     * 
     * @param int $hours Number of hours to look back (default: 24)
     * @param int|null $chatId Optional chat ID to filter by specific chat
     * @return array Array with message counts grouped by type and user
     */
    public function countMessagesByTypeAndUser(int $hours = 24, ?int $chatId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        // Build the WHERE condition
        $where = [
            "AND" => [
                "bot_name" => $this->botName()
            ]
        ];
        
        if ($dateFrom && $dateTo) {
            $where["AND"]["date[<>]"] = [$dateFrom, $dateTo];
        } else {
            $timeThreshold = time() - ($hours * 3600);
            $where["AND"]["date[>=]"] = date('Y-m-d H:i:s', $timeThreshold);
        }
        
        // Add chat_id filter if provided
        if ($chatId !== null) {
            $where["AND"]["chat_id"] = $chatId;
        }

        // Get all messages for the period, ordered chronologically by id
        $where["ORDER"] = ["id" => "ASC"];
        $messages = $this->db()->select("bot_messages", [
            "id",
            "user_id",
            "type",
            "message_id",
            "message",
            "chat_id",
            "reply_to_message_id"
        ], $where);

        $periodMessageLookup = [];
        $replyParentIds = [];
        $periodChatIds = [];
        foreach ($messages as $message) {
            $messageChatId = (int)($message['chat_id'] ?? 0);
            $key = self::messageKey($messageChatId, (int)($message['message_id'] ?? 0));
            $periodMessageLookup[$key] = $message;
            $periodChatIds[$messageChatId] = true;
            $replyToMessageId = (int)($message['reply_to_message_id'] ?? 0);
            if ($replyToMessageId > 0) {
                $replyParentIds[$replyToMessageId] = true;
            }
        }

        $messageLookup = $periodMessageLookup;
        if (!empty($replyParentIds)) {
            $parentWhere = [
                'AND' => [
                    'bot_name' => $this->botName(),
                    'message_id' => array_keys($replyParentIds),
                ],
            ];
            $parentWhere['AND']['chat_id'] = $chatId !== null
                ? $chatId
                : array_keys($periodChatIds);
            $parentMessages = $this->db()->select('bot_messages', [
                'user_id', 'type', 'message_id', 'chat_id', 'reply_to_message_id',
            ], $parentWhere);
            foreach ($parentMessages as $parentMessage) {
                $key = self::messageKey(
                    (int)($parentMessage['chat_id'] ?? 0),
                    (int)($parentMessage['message_id'] ?? 0)
                );
                $messageLookup[$key] = $parentMessage;
            }
        }

        // Group by type and user
        $replySummary = self::summarizeReplies($messages, $messageLookup, $periodMessageLookup);
        $stats = $replySummary['stats'];
        $urlPattern = '/\b(?:https?:\/\/|www\.|t\.me\/)[^\s]+/i';
        $pingCandidates = [];

        // Keep track of streaks per chat to count consecutive messages from the same user as one mention
        $activeStreakUser = []; // chatId => userId
        $specialWordsSeenInStreak = []; // chatId => [wordType => true]
        $themeWords = [];

        // Keep track of active combos per chat to find the longest one
        $activeCombos = []; // chatId => [ 'text' => string, 'count' => int, 'starter_id' => int, 'first_message_id' => int, 'chat_id' => int, 'participants' => [userIds], 'last_user' => int ]
        $longestCombo = null; // [ 'text' => string, 'count' => int, 'starter_id' => int, 'first_message_id' => int, 'chat_id' => int, 'participants_count' => int ]

        $endComboFunc = function($chatId) use (&$activeCombos, &$longestCombo) {
            if (isset($activeCombos[$chatId])) {
                $combo = $activeCombos[$chatId];
                $uniqueParticipants = array_unique($combo['participants']);
                $participantsCount = count($uniqueParticipants);
                if ($participantsCount >= 3 && $combo['count'] >= 3) {
                    if ($longestCombo === null || $combo['count'] > $longestCombo['count']) {
                        $longestCombo = [
                            'text' => $combo['text'],
                            'count' => $combo['count'],
                            'starter_id' => $combo['starter_id'],
                            'first_message_id' => $combo['first_message_id'],
                            'chat_id' => $combo['chat_id'],
                            'participants_count' => $participantsCount
                        ];
                    }
                }
                unset($activeCombos[$chatId]);
            }
        };

        foreach ($messages as $message) {
            $type = $message['type'];
            
            if (in_array($type, Bot::SERVICE_EVENT_TYPES)) {
                continue;
            }
            
            $userId = $message['user_id'];
            $msgChatId = $message['chat_id'] ?? 0;

            // Telegram uses 777000 as the synthetic author of automatic
            // channel posts. It may break a human streak/combo, but it must
            // never compete with people in message or content statistics.
            if (self::isSystemUserId((int)$userId)) {
                unset($activeStreakUser[$msgChatId], $specialWordsSeenInStreak[$msgChatId]);
                $endComboFunc($msgChatId);
                continue;
            }

            $storedContent = (string)($message['message'] ?? '');
            $plainContent = StringsHelper::getPlainMessageText($storedContent, $type);
            $comboKey = StringsHelper::getComboMessageKey($storedContent, $type);

            if ($userId > 0 && str_contains($plainContent, '@')
                && (in_array($type, ['text', 'bot_command', 'rich_message'], true)
                    || StringsHelper::extractStoredMediaCaption($storedContent) !== null)
                && preg_match_all(self::PING_PATTERN, $plainContent, $mentions)) {
                foreach ($mentions[1] as $mention) {
                    $username = strtolower($mention);
                    $pingCandidates[$msgChatId][$username][$userId] =
                        ($pingCandidates[$msgChatId][$username][$userId] ?? 0) + 1;
                }
            }

            // Handle message streak tracking for special words
            if (!isset($activeStreakUser[$msgChatId]) || $activeStreakUser[$msgChatId] !== $userId) {
                // Streak changed or started!
                $activeStreakUser[$msgChatId] = $userId;
                $specialWordsSeenInStreak[$msgChatId] = [];
            }

            // Handle combo detection logic based on ChatActions.php rules
            if ($type === 'bot_command') {
                // bot_command can break a streak but cannot itself be the basis of one
                $endComboFunc($msgChatId);
            } else {
                // Check if there is an active combo for this chat
                if (isset($activeCombos[$msgChatId])) {
                    if ($comboKey === $activeCombos[$msgChatId]['key']) {
                        if ($userId !== $activeCombos[$msgChatId]['last_user']) {
                            $activeCombos[$msgChatId]['count']++;
                            $activeCombos[$msgChatId]['participants'][] = $userId;
                            $activeCombos[$msgChatId]['last_user'] = $userId;
                        }
                    } else {
                        // Combo broken! End the previous one and start a new one
                        $endComboFunc($msgChatId);
                        $activeCombos[$msgChatId] = [
                            'key' => $comboKey,
                            'text' => $plainContent,
                            'count' => 1,
                            'starter_id' => $userId,
                            'first_message_id' => $message['message_id'],
                            'chat_id' => $msgChatId,
                            'participants' => [$userId],
                            'last_user' => $userId
                        ];
                    }
                } else {
                    // Start new combo
                    $activeCombos[$msgChatId] = [
                        'key' => $comboKey,
                        'text' => $plainContent,
                        'count' => 1,
                        'starter_id' => $userId,
                        'first_message_id' => $message['message_id'],
                        'chat_id' => $msgChatId,
                        'participants' => [$userId],
                        'last_user' => $userId
                    ];
                }
            }
            
            // Count URLs in normalized text for every message type, including
            // media captions stored in the V1 envelope.
            if (preg_match_all($urlPattern, $plainContent, $matches)) {
                $count = count($matches[0]);
                if ($count > 0) {
                    if (!isset($stats['url'])) {
                        $stats['url'] = [];
                    }
                    if (!isset($stats['url'][$userId])) {
                        $stats['url'][$userId] = 0;
                    }
                    $stats['url'][$userId] += $count;
                }
            }

            if (in_array($type, ['text', 'bot_command', 'rich_message'], true)) {
                // Special words check with streak deduplication
                $themeWords[$msgChatId] ??= Helpers\BotProfile::strings($this->bot->themeProfile($msgChatId)['stats_words'] ?? []);
                foreach (self::detectSpecialWords($plainContent, $themeWords[$msgChatId]) as $wordType) {
                    // Check if we already counted this special word in the current streak
                    if (empty($specialWordsSeenInStreak[$msgChatId][$wordType])) {
                        $specialWordsSeenInStreak[$msgChatId][$wordType] = true;

                        if (!isset($stats[$wordType])) {
                            $stats[$wordType] = [];
                        }
                        if (!isset($stats[$wordType][$userId])) {
                            $stats[$wordType][$userId] = 0;
                        }
                        $stats[$wordType][$userId]++;
                    }
                }
            }

            if (!isset($stats[$type])) {
                $stats[$type] = [];
            }
            
            if (!isset($stats[$type][$userId])) {
                $stats[$type][$userId] = 0;
            }
            
            $stats[$type][$userId]++;
        }

        // End any remaining active combos at the end of the period
        foreach (array_keys($activeCombos) as $msgChatId) {
            $endComboFunc($msgChatId);
        }

        if ($longestCombo !== null) {
            $stats['longest_combo'] = $longestCombo;
        }
        if ($replySummary['longest_chain'] !== null) {
            $stats['longest_reply_chain'] = $replySummary['longest_chain'];
        }
        $pings = $this->countPings($pingCandidates);
        if ($pings !== []) {
            $stats['pings'] = $pings;
        }

        return $stats;
    }

    private function countPings(array $candidatesByChat): array
    {
        if ($candidatesByChat === []) {
            return [];
        }

        $usernames = [];
        foreach ($candidatesByChat as $candidates) {
            foreach (array_keys($candidates) as $username) {
                $usernames[$username] = true;
            }
        }
        $profiles = $this->db()->select('bot_users', ['user_id', 'user_username'], [
            'bot_name' => $this->botName(),
            'user_id[>]' => 0,
            'user_id[!]' => self::TELEGRAM_SYSTEM_USER_ID,
            'user_username[!]' => null,
        ]);
        $usernamesById = [];
        foreach ($profiles as $profile) {
            $username = strtolower((string)$profile['user_username']);
            if (isset($usernames[$username])) {
                $usernamesById[$profile['user_id']] = $username;
            }
        }
        if ($usernamesById === []) {
            return [];
        }

        // A stored username is bot-scoped. Authorship in the archive establishes
        // that the account is known in the specific chat, even outside the report period.
        $activity = $this->db()->select('bot_messages', ['chat_id', 'user_id'], [
            'bot_name' => $this->botName(),
            'chat_id' => array_keys($candidatesByChat),
            'user_id' => array_keys($usernamesById),
            'type[!]' => Bot::SERVICE_EVENT_TYPES,
            'GROUP' => ['chat_id', 'user_id'],
        ]);
        $participants = [];
        foreach ($activity as $row) {
            $participants[$row['chat_id']][$usernamesById[$row['user_id']]][$row['user_id']] = true;
        }

        $counts = [];
        foreach ($candidatesByChat as $chatId => $candidates) {
            foreach ($candidates as $username => $authors) {
                $targets = $participants[$chatId][$username] ?? [];
                if (count($targets) !== 1) {
                    continue;
                }
                foreach ($authors as $authorId => $count) {
                    if (!isset($targets[$authorId])) {
                        $counts[$authorId] = ($counts[$authorId] ?? 0) + $count;
                    }
                }
            }
        }
        return $counts;
    }

    /**
     * Get top 1 user by each message type and generate a formatted message
     * 
     * @param int $hours Number of hours to look back (default: 24)
     * @param int|null $chatId Optional chat ID to filter by specific chat
     * @return string Formatted message with top users by message type
     */
    public function generateTopMessage(int $hours = 24, ?int $chatId = null, ?string $dateFrom = null, ?string $dateTo = null): string
    {
        $stats = $this->countMessagesByTypeAndUser($hours, $chatId, $dateFrom, $dateTo);

        $topReactedMessage = null;
        try {
            $reactionSummary = $this->countReactionStats($hours, $chatId, $dateFrom, $dateTo);
            foreach ($reactionSummary['stats'] as $type => $users) {
                $stats[$type] = $users;
            }
            $topReactedMessage = $reactionSummary['top_message'];
        } catch (\Throwable $e) {
            // Keep legacy statistics available while a migration is pending.
        }

        try {
            foreach ($this->countEditStats($hours, $chatId, $dateFrom, $dateTo) as $type => $users) {
                $stats[$type] = $users;
            }
        } catch (\Throwable $e) {
            // Keep the rest of the statistics available on older schemas.
        }
        
        try {
            $treats = $this->countTreats($hours, $chatId, $dateFrom, $dateTo);
            if (!empty($treats)) {
                $stats['treat'] = $treats;
            }
        } catch (\Exception $e) {
            // Silently skip treats if query fails
        }
        
        $newMembers = $this->getNewChatMembers($hours, $chatId, $dateFrom, $dateTo);

        if (empty($stats) && empty($newMembers)) {
            if ($dateFrom && $dateTo) {
                $dateFromShort = date('d.m.Y', strtotime($dateFrom));
                $dateToShort = date('d.m.Y', strtotime($dateTo));
                return $this->bot->t('stats.empty_range', ['from' => $dateFromShort, 'to' => $dateToShort], $chatId);
            }
            return $this->bot->t('stats.empty_hours', ['hours' => $hours], $chatId);
        }

        // Get user information for all users in stats
        $allUserIds = [];
        foreach ($stats as $type => $users) {
            if (in_array($type, ['longest_combo', 'longest_reply_chain'], true)) {
                continue;
            }
            $allUserIds = array_merge($allUserIds, array_keys($users));
        }
        if (!empty($stats['longest_combo'])) {
            $allUserIds[] = $stats['longest_combo']['starter_id'];
        }
        if (!empty($stats['longest_reply_chain'])) {
            $allUserIds[] = $stats['longest_reply_chain']['starter_id'];
        }
        if (is_array($topReactedMessage) && !empty($topReactedMessage['recipient_user_id'])) {
            $allUserIds[] = (int)$topReactedMessage['recipient_user_id'];
        }
        $allUserIds = array_unique($allUserIds);

        // Fetch user data
        $userData = [];
        if (!empty($allUserIds)) {
            $users = $this->db()->select("bot_users", [
                "user_id",
                "user_first_name",
                "user_last_name",
                "user_username"
            ], [
                "AND" => [
                    "bot_name" => $this->botName(),
                    "user_id" => $allUserIds
                ]
            ]);

            foreach ($users as $user) {
                $userData[$user['user_id']] = $user;
            }
        }

        // Build the message
        if ($dateFrom && $dateTo) {
            $dateFromShort = date('d.m.Y', strtotime($dateFrom));
            $dateToShort = date('d.m.Y', strtotime($dateTo));
            $message = $this->bot->t('stats.range', ['from' => $dateFromShort, 'to' => $dateToShort], $chatId);
        } else {
            $message = $this->bot->t('stats.daily', [], $chatId);
        }
        
        // Type emoji mapping
        $typeEmojis = [
            'rich_message' => '📝',
            'text' => '💬',
            'photo' => '📷',
            'video' => '🎥',
            'audio' => '🎵',
            'voice' => '🎤',
            'sticker' => '🎨',
            'animation' => '🎬',
            'document' => '📄',
            'emoji' => '😀',
            'bot_command' => '⚙️',
            'poll' => '📊',
            'dice' => '🎲',
            'location' => '📍',
            'contact' => '👤',
            'video_note' => '🎥',
            'url' => '🔗',
            'pings' => '🔔',
            'treat' => '🍬',
            'word_jojo' => '🌟',
            'word_frieren' => '🧝‍♀️',
            'word_babymetal' => '🦊',
            'pinned_message' => '📌',
            'video_chat_started' => '📹',
            'video_chat_ended' => '📹',
            'video_chat_participants_invited' => '📹',
            'game' => '🎮',
            'venue' => '🏛️',
            'boost_added' => '🚀',
            'community_chat_joined' => '🌐',
            'reactions_received' => '❤️',
            'reactions_given' => '💞',
            'edited_messages' => '✏️',
            'replies_sent' => '↩️',
            'replies_received' => '📨',
        ];

        // Type name mapping (Russian)
        $typeNames = [
            'rich_message' => $this->bot->t('stats.rich_message', [], $chatId),
            'text' => $this->bot->t('stats.text', [], $chatId),
            'photo' => $this->bot->t('stats.photo', [], $chatId),
            'video' => $this->bot->t('stats.video', [], $chatId),
            'audio' => $this->bot->t('stats.audio', [], $chatId),
            'voice' => $this->bot->t('stats.voice', [], $chatId),
            'sticker' => $this->bot->t('stats.sticker', [], $chatId),
            'animation' => $this->bot->t('stats.animation', [], $chatId),
            'document' => $this->bot->t('stats.document', [], $chatId),
            'emoji' => $this->bot->t('stats.emoji', [], $chatId),
            'bot_command' => $this->bot->t('stats.bot_command', [], $chatId),
            'poll' => $this->bot->t('stats.poll', [], $chatId),
            'dice' => $this->bot->t('stats.dice', [], $chatId),
            'location' => $this->bot->t('stats.location', [], $chatId),
            'contact' => $this->bot->t('stats.contact', [], $chatId),
            'video_note' => $this->bot->t('stats.video_note', [], $chatId),
            'url' => $this->bot->t('stats.url', [], $chatId),
            'pings' => $this->bot->t('stats.pings', [], $chatId),
            'treat' => $this->bot->t('stats.treat', [], $chatId),
            'word_jojo' => $this->bot->t('stats.word_jojo', [], $chatId),
            'word_frieren' => $this->bot->t('stats.word_frieren', [], $chatId),
            'word_babymetal' => $this->bot->t('stats.word_babymetal', [], $chatId),
            'pinned_message' => $this->bot->t('stats.pinned_message', [], $chatId),
            'video_chat_started' => $this->bot->t('stats.video_chat_started', [], $chatId),
            'video_chat_ended' => $this->bot->t('stats.video_chat_ended', [], $chatId),
            'video_chat_participants_invited' => $this->bot->t('stats.video_chat_participants_invited', [], $chatId),
            'game' => $this->bot->t('stats.game', [], $chatId),
            'venue' => $this->bot->t('stats.venue', [], $chatId),
            'boost_added' => $this->bot->t('stats.boost_added', [], $chatId),
            'community_chat_joined' => $this->bot->t('stats.community_chat_joined', [], $chatId),
            'reactions_received' => $this->bot->t('stats.reactions_received', [], $chatId),
            'reactions_given' => $this->bot->t('stats.reactions_given', [], $chatId),
            'edited_messages' => $this->bot->t('stats.edited_messages', [], $chatId),
            'replies_sent' => $this->bot->t('stats.replies_sent', [], $chatId),
            'replies_received' => $this->bot->t('stats.replies_received', [], $chatId),
        ];

        // Sort types by total message count (descending)
        $typeTotals = [];
        foreach ($stats as $type => $users) {
            if (in_array($type, ['longest_combo', 'longest_reply_chain'], true)) {
                continue;
            }
            $typeTotals[$type] = array_sum($users);
        }
        arsort($typeTotals);

        // Generate top for each type
        foreach ($typeTotals as $type => $total) {
            $users = $stats[$type];
            
            // Sort users by message count (descending)
            arsort($users);
            
            // Get top user
            $topUserId = array_key_first($users);
            $topCount = $users[$topUserId];
            
            // Format user mention
            $userMention = StringsHelper::formatTelegramMention((int)$topUserId, $userData[$topUserId] ?? null);
            
            // Get emoji and name for type
            $normalizedType = is_string($type) && $type !== '' ? $type : 'unknown';
            $emoji = $typeEmojis[$normalizedType] ?? '❓';
            $typeName = $typeNames[$normalizedType] ?? (
                $normalizedType === 'unknown' ? $this->bot->t('stats.unknown', [], $chatId) : ucfirst($normalizedType)
            );
            
            $message .= $this->bot->t('stats.row', ['emoji' => $emoji, 'type' => $typeName, 'name' => $userMention, 'count' => $topCount], $chatId);
            if ($type === 'reactions_received' && is_array($topReactedMessage)) {
                $topMessageLink = self::buildMessageLink(
                    (int)$topReactedMessage['chat_id'],
                    (int)$topReactedMessage['message_id']
                );
                if ($topMessageLink !== null) {
                    $topMessageAuthorId = (int)($topReactedMessage['recipient_user_id'] ?? 0);
                    $topMessageAuthor = StringsHelper::formatTelegramMention(
                        $topMessageAuthorId,
                        $userData[$topMessageAuthorId] ?? null
                    );
                    $message .= $this->bot->t('stats.top_message', ['url' => $topMessageLink, 'name' => $topMessageAuthor, 'count' => (int)$topReactedMessage['count']], $chatId);
                }
            }
            $message .= "\n";
        }

        // Economy statistics
        try {
            $economyStats = $this->countEconomyStats($hours, $chatId, $dateFrom, $dateTo);
            if (!empty($economyStats)) {
                $economyUserIds = [];
                foreach ($economyStats as $cat) {
                    if (!empty($cat['user_id'])) $economyUserIds[] = $cat['user_id'];
                }
                $economyUserIds = array_unique($economyUserIds);
                $economyUserData = [];
                if (!empty($economyUserIds)) {
                    $economyUsers = $this->db()->select("bot_users", [
                        "user_id", "user_first_name", "user_last_name", "user_username"
                    ], [
                        "AND" => [
                            "bot_name" => $this->botName(),
                            "user_id" => $economyUserIds
                        ]
                    ]);
                    foreach ($economyUsers as $fu) {
                        $economyUserData[$fu['user_id']] = $fu;
                    }
                }

                $economy = new EconomyFormatter($this->bot, $chatId);
                $message .= $economy->text('stats.coins', ['emoji' => $economy->emoji('coin')]);
                $economyLabels = [
                    'earned' => [$economy->emoji('earn'), $economy->text('stats.earned')],
                    'spent' => [$economy->emoji('spend'), $economy->text('stats.spent')],
                    'penalties' => [$economy->emoji('penalty'), $economy->text('stats.penalties')],
                ];
                foreach ($economyLabels as $key => [$emoji, $label]) {
                    if (!empty($economyStats[$key])) {
                        $uid = $economyStats[$key]['user_id'];
                        $amount = EconomyFormatter::amount((int)$economyStats[$key]['amount']);
                        $mention = StringsHelper::formatTelegramMention((int)$uid, $economyUserData[$uid] ?? null);
                        $message .= "{$emoji} <b>{$label}:</b> {$mention} — <code>{$amount}</code>\n";
                    }
                }
            }
        } catch (\Exception $e) {
            // Silently skip economy stats if query fails
        }

        // Longest combo-streak statistic (placed before new kitsunes section)
        if (!empty($stats['longest_combo'])) {
            $combo = $stats['longest_combo'];
            $starterMention = StringsHelper::formatTelegramMention((int)$combo['starter_id'], $userData[$combo['starter_id']] ?? null);
            
            // Build message link to the first message of the streak
            $chatLink = '';
            $cId = (string)$combo['chat_id'];
            $mId = $combo['first_message_id'];
            if (strpos($cId, '-100') === 0 && $mId) {
                $chatLink = "https://t.me/c/" . substr($cId, 4) . "/" . $mId;
            }
            
            $streakText = $this->bot->t('stats.streak', [], $chatId);
            if ($chatLink) {
                $streakText = "<a href='{$chatLink}'>{$streakText}</a>";
            }
            
            $message .= $this->bot->t('stats.combo_title', ['text' => $streakText], $chatId);
            $message .= $this->bot->t('stats.started', ['name' => $starterMention], $chatId);
            $message .= $this->bot->t('stats.combo_length', ['count' => $combo['count'], 'members' => $combo['participants_count']], $chatId);
        }

        if (!empty($stats['longest_reply_chain'])) {
            $chain = $stats['longest_reply_chain'];
            $starterMention = StringsHelper::formatTelegramMention(
                (int)$chain['starter_id'],
                $userData[$chain['starter_id']] ?? null
            );
            $chainText = $this->bot->t('stats.chain', [], $chatId);
            $chainLink = self::buildMessageLink((int)$chain['chat_id'], (int)$chain['first_message_id']);
            if ($chainLink !== null) {
                $chainText = "<a href='{$chainLink}'>{$chainText}</a>";
            }

            $message .= $this->bot->t('stats.chain_title', ['text' => $chainText], $chatId);
            $message .= $this->bot->t('stats.started', ['name' => $starterMention], $chatId);
            $message .= $this->bot->t('stats.chain_length', ['count' => $chain['count']], $chatId);
        }

        if (!empty($newMembers)) {
            // Filter out members who have already left the group
            if ($chatId) {
                $newMembers = array_filter($newMembers, function ($member) use ($chatId) {
                    try {
                        $status = $this->bot->checkMemberStatus($chatId, $member['id']);
                        return $status && !in_array($status, ['left', 'kicked']);
                    } catch (\Exception $e) {
                        return true; // If check fails, include the member
                    }
                });
            }

            if (!empty($newMembers)) {
                $message .= $this->bot->t('stats.new_members', [], $chatId);
                foreach ($newMembers as $member) {
                    $mention = StringsHelper::formatTelegramMention((int)$member['id'], $member);
                    $message .= "👋 {$mention}\n";
                }
            }
        }

        return $message;
    }

    private static function messageKey(int $chatId, int $messageId): string
    {
        return $chatId . ':' . $messageId;
    }

    private static function buildMessageLink(int $chatId, int $messageId): ?string
    {
        $chatIdString = (string)$chatId;
        if (!str_starts_with($chatIdString, '-100') || $messageId <= 0) {
            return null;
        }
        return 'https://t.me/c/' . substr($chatIdString, 4) . '/' . $messageId;
    }

    /**
     * Summarize replies created inside the selected period. Direct recipients
     * may come from older parent messages, but the longest chain itself is
     * deliberately restricted to messages inside the period.
     */
    private static function summarizeReplies(
        array $periodMessages,
        array $messageLookup,
        array $periodMessageLookup
    ): array {
        $stats = ['replies_sent' => [], 'replies_received' => []];
        $longestChain = null;

        foreach ($periodMessages as $message) {
            $senderId = (int)($message['user_id'] ?? 0);
            $chatId = (int)($message['chat_id'] ?? 0);
            $messageId = (int)($message['message_id'] ?? 0);
            $replyToMessageId = (int)($message['reply_to_message_id'] ?? 0);
            $type = (string)($message['type'] ?? '');
            $parentKey = self::messageKey($chatId, $replyToMessageId);
            $parent = $messageLookup[$parentKey] ?? null;
            $recipientId = (int)($parent['user_id'] ?? 0);
            if (
                $replyToMessageId <= 0 ||
                self::isSystemUserId($senderId) ||
                in_array($type, Bot::SERVICE_EVENT_TYPES, true) ||
                (
                    is_array($parent) &&
                    (
                        self::isSystemUserId($recipientId) ||
                        in_array((string)($parent['type'] ?? ''), Bot::SERVICE_EVENT_TYPES, true)
                    )
                )
            ) {
                continue;
            }

            $stats['replies_sent'][$senderId] = ($stats['replies_sent'][$senderId] ?? 0) + 1;
            if ($recipientId > 0 && $recipientId !== $senderId && !self::isSystemUserId($recipientId)) {
                $stats['replies_received'][$recipientId] =
                    ($stats['replies_received'][$recipientId] ?? 0) + 1;
            }

            $chain = [$message];
            $seen = [self::messageKey($chatId, $messageId) => true];
            $cursorReplyId = $replyToMessageId;
            while ($cursorReplyId > 0) {
                $cursorKey = self::messageKey($chatId, $cursorReplyId);
                if (isset($seen[$cursorKey]) || !isset($periodMessageLookup[$cursorKey])) {
                    break;
                }
                $seen[$cursorKey] = true;
                $parent = $periodMessageLookup[$cursorKey];
                if (
                    self::isSystemUserId((int)($parent['user_id'] ?? 0)) ||
                    in_array((string)($parent['type'] ?? ''), Bot::SERVICE_EVENT_TYPES, true)
                ) {
                    break;
                }
                array_unshift($chain, $parent);
                $cursorReplyId = (int)($parent['reply_to_message_id'] ?? 0);
            }

            if (count($chain) >= 2 && ($longestChain === null || count($chain) > $longestChain['count'])) {
                $starter = $chain[0];
                $longestChain = [
                    'count' => count($chain),
                    'starter_id' => (int)$starter['user_id'],
                    'first_message_id' => (int)$starter['message_id'],
                    'chat_id' => (int)$starter['chat_id'],
                ];
            }
        }

        return [
            'stats' => array_filter($stats),
            'longest_chain' => $longestChain,
        ];
    }

    private static function summarizeEdits(array $edits): array
    {
        $uniqueMessages = [];
        foreach ($edits as $edit) {
            $userId = (int)($edit['user_id'] ?? 0);
            if ($userId <= 0 || self::isSystemUserId($userId)) {
                continue;
            }
            $key = self::messageKey(
                (int)($edit['chat_id'] ?? 0),
                (int)($edit['message_id'] ?? 0)
            );
            $uniqueMessages[$userId][$key] = true;
        }

        $stats = [];
        foreach ($uniqueMessages as $userId => $messages) {
            $stats[$userId] = count($messages);
        }
        return $stats;
    }

    private static function summarizeReactions(array $events): array
    {
        $stats = ['reactions_received' => [], 'reactions_given' => []];
        $messageCounts = [];
        foreach ($events as $event) {
            $recipient = (int)($event['recipient_user_id'] ?? 0);
            if ($recipient <= 0) {
                $recipient = (int)($event['message_user_id'] ?? 0);
            }
            if ($recipient <= 0 || self::isSystemUserId($recipient)) {
                continue;
            }
            $stats['reactions_received'][$recipient] = ($stats['reactions_received'][$recipient] ?? 0) + 1;
            if (($event['actor_type'] ?? '') === 'user') {
                $actor = (int)($event['actor_id'] ?? 0);
                if ($actor > 0 && !self::isSystemUserId($actor)) {
                    $stats['reactions_given'][$actor] = ($stats['reactions_given'][$actor] ?? 0) + 1;
                }
            }

            $chatId = (int)($event['chat_id'] ?? 0);
            $messageId = (int)($event['message_id'] ?? 0);
            if (
                $chatId !== 0 &&
                $messageId > 0 &&
                $recipient > 0 &&
                !self::isSystemUserId($recipient)
            ) {
                $key = self::messageKey($chatId, $messageId);
                if (!isset($messageCounts[$key])) {
                    $messageCounts[$key] = [
                        'chat_id' => $chatId,
                        'message_id' => $messageId,
                        'recipient_user_id' => $recipient,
                        'count' => 0,
                    ];
                }
                $messageCounts[$key]['count']++;
            }
        }

        $topMessage = null;
        foreach ($messageCounts as $messageCount) {
            if ($topMessage === null || $messageCount['count'] > $topMessage['count']) {
                $topMessage = $messageCount;
            }
        }

        return [
            'stats' => array_filter($stats),
            'top_message' => $topMessage,
        ];
    }

    private function countEditStats(
        int $hours,
        ?int $chatId,
        ?string $dateFrom = null,
        ?string $dateTo = null
    ): array {
        $where = ['AND' => ['bot_name' => $this->botName()]];
        if ($dateFrom && $dateTo) {
            $where['AND']['edit_date[<>]'] = [$dateFrom, $dateTo];
        } else {
            $where['AND']['edit_date[>=]'] = date('Y-m-d H:i:s', time() - ($hours * 3600));
        }
        if ($chatId !== null) {
            $where['AND']['chat_id'] = $chatId;
        }

        $edits = $this->db()->select('bot_message_edits', [
            'user_id', 'chat_id', 'message_id',
        ], $where);
        $editStats = self::summarizeEdits($edits);
        return $editStats === [] ? [] : ['edited_messages' => $editStats];
    }

    /**
     * Count reactions that are still active and were added during the
     * requested period. The state table removes withdrawn reactions, unlike
     * the append-only audit event table.
     */
    private function countReactionStats(int $hours, ?int $chatId, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $where = ['AND' => [
            'bot_name' => $this->botName(),
        ]];
        if ($dateFrom && $dateTo) {
            $where['AND']['created_at[<>]'] = [$dateFrom, $dateTo];
        } else {
            $where['AND']['created_at[>=]'] = date('Y-m-d H:i:s', time() - ($hours * 3600));
        }
        if ($chatId !== null) {
            $where['AND']['chat_id'] = $chatId;
        }

        $events = $this->db()->select('bot_message_reactions', [
            'message_user_id', 'actor_type', 'actor_id', 'chat_id', 'message_id', 'reaction_key',
        ], $where);
        return self::summarizeReactions($events);
    }

    /**
     * Count treats by user for the given period
     */
    private function countTreats(int $hours, ?int $chatId, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $where = [
            "AND" => [
                "bot_name" => $this->botName(),
                "reason" => 'TREAT_SPEND',
                "user_id[!]" => self::TELEGRAM_SYSTEM_USER_ID,
            ]
        ];

        // TREAT_SPEND.ref_id is a Telegram message id, not a local row id.
        if ($dateFrom && $dateTo) {
            $where["AND"]["created_at[<>]"] = [$dateFrom, $dateTo];
        } else {
            $timeThreshold = time() - ($hours * 3600);
            $where["AND"]["created_at[>=]"] = date('Y-m-d H:i:s', $timeThreshold);
        }

        if ($chatId !== null) {
            $where["AND"]["chat_id"] = $chatId;
        }

        $where["GROUP"] = ["user_id"];

        $result = $this->db()->select("bot_token_ledger", [
             "user_id",
             "count" => \Medoo\Medoo::raw("COUNT(*)")
        ], $where);

        $treatStats = [];
        if ($result) {
            foreach ($result as $row) {
                $treatStats[$row['user_id']] = (int)$row['count'];
            }
        }
        return $treatStats;
    }

    /**
     * Get users who joined the chat in the given period
     */
    private function getNewChatMembers(int $hours, ?int $chatId, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $where = [
            "AND" => [
                "bot_name" => $this->botName(),
                "type" => 'new_chat_members'
            ]
        ];

        if ($dateFrom && $dateTo) {
            $where["AND"]["date[<>]"] = [$dateFrom, $dateTo];
        } else {
            $timeThreshold = time() - ($hours * 3600);
            $where["AND"]["date[>=]"] = date('Y-m-d H:i:s', $timeThreshold);
        }

        if ($chatId !== null) {
            $where["AND"]["chat_id"] = $chatId;
        }

        $result = $this->db()->select("bot_messages", ["message"], $where);

        $newMembers = [];
        if ($result) {
            foreach ($result as $row) {
                if (!empty($row['message'])) {
                    $members = json_decode($row['message'], true);
                    if (is_array($members)) {
                        foreach ($members as $member) {
                            if (isset($member['id'])) {
                                $newMembers[$member['id']] = $member;
                            }
                        }
                    }
                }
            }
        }
        return $newMembers;
    }

    /**
     * Count earnings, spendings and penalties for the given period
     */
    private function countEconomyStats(int $hours, ?int $chatId, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $where = [
            "AND" => [
                "bot_name" => $this->botName(),
            ]
        ];

        if ($dateFrom && $dateTo) {
            $where["AND"]["created_at[<>]"] = [$dateFrom, $dateTo];
        } else {
            $timeThreshold = time() - ($hours * 3600);
            $where["AND"]["created_at[>=]"] = date('Y-m-d H:i:s', $timeThreshold);
        }

        if ($chatId !== null) {
            $where["AND"]["chat_id"] = $chatId;
        }

        $where["AND"]["user_id[!]"] = self::TELEGRAM_SYSTEM_USER_ID;

        $result = $this->db()->select("bot_token_ledger", [
            "user_id",
            "amount_milli",
            "reason"
        ], $where);

        $penaltyReasons = ['CHAT_CHECK_VIOLATION', 'COMBO_BREAK_PENALTY'];
        $spendReasons = ['TREAT_SPEND', 'IMAGE_GEN', 'IMAGE_EDIT'];

        // Accumulate per user
        $earned = [];   // user_id => total
        $spent = [];
        $penalties = [];

        if ($result) {
            foreach ($result as $row) {
                $uid = $row['user_id'];
                $amount = (int)$row['amount_milli'];
                $reason = $row['reason'];

                if ($amount > 0) {
                    $earned[$uid] = ($earned[$uid] ?? 0) + $amount;
                } elseif (in_array($reason, $penaltyReasons)) {
                    $penalties[$uid] = ($penalties[$uid] ?? 0) + abs($amount);
                } elseif ($reason === 'REACTION_RECEIVED') {
                    // A removed reaction reverses prior earnings; it is not spending.
                    continue;
                } elseif ($amount < 0) {
                    $spent[$uid] = ($spent[$uid] ?? 0) + abs($amount);
                }
            }
        }

        $stats = [];

        if (!empty($earned)) {
            arsort($earned);
            $topUid = array_key_first($earned);
            $stats['earned'] = ['user_id' => $topUid, 'amount' => $earned[$topUid]];
        }
        if (!empty($spent)) {
            arsort($spent);
            $topUid = array_key_first($spent);
            $stats['spent'] = ['user_id' => $topUid, 'amount' => $spent[$topUid]];
        }
        if (!empty($penalties)) {
            arsort($penalties);
            $topUid = array_key_first($penalties);
            $stats['penalties'] = ['user_id' => $topUid, 'amount' => $penalties[$topUid]];
        }

        return $stats;
    }

}
