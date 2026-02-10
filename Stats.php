<?php

namespace kirde\KobametalBot;

use Medoo\Medoo;

/**
 * Stats class for analyzing bot message statistics
 */
class Stats
{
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
    public function countMessagesByTypeAndUser(int $hours = 24, ?int $chatId = null): array
    {
        // Calculate timestamp threshold
        $timeThreshold = time() - ($hours * 3600);
        
        // Build the WHERE condition
        $where = [
            "AND" => [
                "bot_name" => $this->botName,
                "date[>=]" => date('Y-m-d H:i:s', $timeThreshold)
            ]
        ];
        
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
        $urlPattern = '/\bhttps?:\/\/[^\s]+/i';

        foreach ($messages as $message) {
            $type = $message['type'];
            $userId = $message['user_id'];
            $content = $message['message'] ?? '';
            
            // Check for URLs in text/commands
            if ($type === 'text' || $type === 'bot_command') {
                if (preg_match($urlPattern, $content)) {
                    if (!isset($stats['url'])) {
                        $stats['url'] = [];
                    }
                    if (!isset($stats['url'][$userId])) {
                        $stats['url'][$userId] = 0;
                    }
                    $stats['url'][$userId]++;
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
    public function generateTopMessage(int $hours = 24, ?int $chatId = null): string
    {
        $stats = $this->countMessagesByTypeAndUser($hours, $chatId);
        
        $treats = $this->countTreats($hours, $chatId);
        if (!empty($treats)) {
            $stats['treat'] = $treats;
        }
        
        if (empty($stats)) {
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
        $message = "📊 <b>За последние сутки в чате отличились:</b>\n\n";
        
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
            'treat' => '🍬'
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
            'treat' => 'Угощения'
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
            $userMention = $this->formatUserMention($topUserId, $userData[$topUserId] ?? null);
            
            // Get emoji and name for type
            $emoji = $typeEmojis[$type] ?? '📝';
            $typeName = $typeNames[$type] ?? ucfirst($type);
            
            $message .= "{$emoji} <b>{$typeName}:</b> {$userMention} — {$topCount} шт.\n";
        }

        return $message;
    }

    /**
     * Count treats by user for the given period
     */
    private function countTreats(int $hours, ?int $chatId): array
    {
        $timeThreshold = time() - ($hours * 3600);
        $where = [
            "AND" => [
                "bot_name" => $this->botName,
                "reason" => 'TREAT_SPEND',
                "date[>=]" => date('Y-m-d H:i:s', $timeThreshold)
            ]
        ];

        if ($chatId !== null) {
            $where["AND"]["chat_id"] = $chatId;
        }

        $result = $this->db->select("bot_token_ledger", [
             "user_id",
             "count" => \Medoo\Medoo::raw("COUNT(*)")
        ], [
             "AND" => $where["AND"],
             "GROUP" => ["user_id"]
        ]);

        $treatStats = [];
        if ($result) {
            foreach ($result as $row) {
                $treatStats[$row['user_id']] = (int)$row['count'];
            }
        }
        return $treatStats;
    }

    /**
     * Format user mention for Telegram HTML
     * 
     * @param int $userId User ID
     * @param array|null $user User data from database
     * @return string Formatted user mention
     */
    private function formatUserMention(int $userId, ?array $user): string
    {
        if ($user === null) {
            return "<a href='tg://user?id={$userId}'>User {$userId}</a>";
        }

        if (!empty($user['user_username'])) {
            return "@" . htmlspecialchars($user['user_username']);
        }

        $name = trim(($user['user_first_name'] ?? '') . ' ' . ($user['user_last_name'] ?? ''));
        if (empty($name)) {
            $name = "User {$userId}";
        }

        return "<a href='tg://user?id={$userId}'>" . htmlspecialchars($name) . "</a>";
    }
}
