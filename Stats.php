<?php

namespace kirde\KobametalBot;

use kirde\KobametalBot\Helpers\StringsHelper;
use Medoo\Medoo;

/**
 * Stats class for analyzing bot message statistics
 */
class Stats
{
    private const SPECIAL_WORDS_MAP = [
        'word_jojo' => '/\b(джо джо|jo jo|jojo|джоджо)\b/iu',
        'word_frieren' => '/\b(frieren|фрирен)\b/iu',
        'word_babymetal' => '/\b(babymetal|bm|бм|бэбики)\b/iu',
    ];

    private Medoo $db;
    private string $botName;

    public function __construct(Medoo $db, string $botName)
    {
        $this->db = $db;
        $this->botName = $botName;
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
                "bot_name" => $this->botName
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

        // Get all messages for the period
        $messages = $this->db->select("bot_messages", [
            "user_id",
            "type",
            "message_id",
            "message"
        ], $where);

        // Group by type and user
        $stats = [];
        $urlPattern = '/\b(?:https?:\/\/|www\.|t\.me\/)[^\s]+/i';

        foreach ($messages as $message) {
            $type = $message['type'];
            
            if ($type === 'new_chat_members' || $type === 'left_chat_member') {
                continue;
            }
            
            $userId = $message['user_id'];
            $content = $message['message'] ?? '';
            
            // Check for URLs in text/commands
            if ($type === 'text' || $type === 'bot_command') {
                if (preg_match_all($urlPattern, $content, $matches)) {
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

                // Special words check
                foreach (self::SPECIAL_WORDS_MAP as $wordType => $pattern) {
                    if (preg_match_all($pattern, $content, $matches)) {
                        $count = count($matches[0]);
                        if ($count > 0) {
                            if (!isset($stats[$wordType])) {
                                $stats[$wordType] = [];
                            }
                            if (!isset($stats[$wordType][$userId])) {
                                $stats[$wordType][$userId] = 0;
                            }
                            $stats[$wordType][$userId] += $count;
                        }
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

        return $stats;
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
                return "📊 <b>Статистика с {$dateFromShort} по {$dateToShort}</b>\n\nНет сообщений за указанный период.";
            }
            return "📊 <b>Статистика за последние {$hours} ч.</b>\n\nНет сообщений за указанный период.";
        }

        // Get user information for all users in stats
        $allUserIds = [];
        foreach ($stats as $type => $users) {
            $allUserIds = array_merge($allUserIds, array_keys($users));
        }
        $allUserIds = array_unique($allUserIds);

        // Fetch user data
        $userData = [];
        if (!empty($allUserIds)) {
            $users = $this->db->select("bot_users", [
                "user_id",
                "user_first_name",
                "user_last_name",
                "user_username"
            ], [
                "AND" => [
                    "bot_name" => $this->botName,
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
            $message = "📊 <b>Статистика с {$dateFromShort} по {$dateToShort}:</b>\n\n";
        } else {
            $message = "📊 <b>За последние сутки в чате отличились:</b>\n\n";
        }
        
        // Type emoji mapping
        $typeEmojis = [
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
            'treat' => '🍬',
            'word_jojo' => '🌟',
            'word_frieren' => '🧝‍♀️',
            'word_babymetal' => '🦊'
        ];

        // Type name mapping (Russian)
        $typeNames = [
            'text' => 'Текстовые сообщения',
            'photo' => 'Фотографии',
            'video' => 'Видео',
            'audio' => 'Аудио',
            'voice' => 'Голосовые сообщения',
            'sticker' => 'Стикеры',
            'animation' => 'GIF-анимации',
            'document' => 'Документы',
            'emoji' => 'Эмодзи',
            'bot_command' => 'Команды бота',
            'poll' => 'Опросы',
            'dice' => 'Кубики',
            'location' => 'Геолокации',
            'contact' => 'Контакты',
            'video_note' => 'Видеосообщения',
            'url' => 'Ссылки',
            'treat' => 'Угощения',
            'word_jojo' => 'Упоминания ДжоДжо',
            'word_frieren' => 'Упоминания Фрирен',
            'word_babymetal' => 'Упоминания BABYMETAL'
        ];

        // Sort types by total message count (descending)
        $typeTotals = [];
        foreach ($stats as $type => $users) {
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
            $emoji = $typeEmojis[$type] ?? '📝';
            $typeName = $typeNames[$type] ?? ucfirst($type);
            
            $message .= "{$emoji} <b>{$typeName}:</b> {$userMention} — {$topCount} шт.\n";
        }

        if (!empty($newMembers)) {
            $message .= "\n<b>🎉 Новые кицунята:</b>\n";
            foreach ($newMembers as $member) {
                $mention = StringsHelper::formatTelegramMention((int)$member['id'], $member);
                $message .= "👋 {$mention}\n";
            }
        }

        return $message;
    }

    /**
     * Count treats by user for the given period
     */
    private function countTreats(int $hours, ?int $chatId, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $where = [
            "AND" => [
                "bot_token_ledger.bot_name" => $this->botName,
                "bot_token_ledger.reason" => 'TREAT_SPEND'
            ]
        ];

        if ($dateFrom && $dateTo) {
            $where["AND"]["bot_messages.date[<>]"] = [$dateFrom, $dateTo];
        } else {
            $timeThreshold = time() - ($hours * 3600);
            $where["AND"]["bot_messages.date[>=]"] = date('Y-m-d H:i:s', $timeThreshold);
        }

        if ($chatId !== null) {
            $where["AND"]["bot_token_ledger.chat_id"] = $chatId;
        }

        $where["GROUP"] = ["bot_token_ledger.user_id"];

        $result = $this->db->select("bot_token_ledger", [
            "[>]bot_messages" => ["ref_id" => "id"]
        ], [
             "bot_token_ledger.user_id",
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
                "bot_name" => $this->botName,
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

        $result = $this->db->select("bot_messages", ["message"], $where);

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

}
