<?php

namespace kirde\KobametalBot;

use kirde\KobametalBot\Helpers\StringsHelper;

/**
 * Class Eva
 * Selects a random chat member
 */
class Eva
{
    public const DEFAULT_DAILY_TITLE = 'Ева дня';
    public const NEXT_DAILY_TITLE_STATE_PREFIX = 'eva_next_title_';

    private Bot $bot;

    public function __construct(Bot $bot)
    {
        $this->bot = $bot;
    }

    public static function normalizeDailyTitle($title): string
    {
        $title = trim((string)$title);
        return $title !== '' ? $title : self::DEFAULT_DAILY_TITLE;
    }

    public static function nextDailyTitleStateKey($chatId): string
    {
        return self::NEXT_DAILY_TITLE_STATE_PREFIX . $chatId;
    }

    public static function dailyTitleFromCurrentState($rawState): string
    {
        if (!is_string($rawState) || $rawState === '') {
            return self::DEFAULT_DAILY_TITLE;
        }

        $data = json_decode($rawState, true);
        return self::normalizeDailyTitle(is_array($data) ? ($data['title'] ?? '') : '');
    }

    private function getNextDailyTitle($chatId): string
    {
        return self::normalizeDailyTitle(
            $this->bot->getState(self::nextDailyTitleStateKey($chatId))
        );
    }

    /**
     * Pick a random Eva from the given chat ID and notify the chat.
     * Retries if the user left the chat.
     * 
     * @param int|string $chatId
     */
    public function pickEva($chatId): bool
    {
        // The command and the scheduler use separate DB sessions. Reserve the
        // whole chat before announcing, even when the draw crosses midnight.
        // No transaction or wallet row lock is held during Telegram calls.
        $pdo = $this->bot->db->pdo;
        $key = hash('sha256', 'eva:' . $this->bot->botName . ':' . (int)$chatId);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$key]);
        $acquired = $lock->fetchColumn();
        if ($acquired === null || $acquired === false) {
            throw new \RuntimeException('Eva draw lock unavailable');
        }
        if ((int)$acquired !== 1) {
            return true; // Another worker is already announcing the draw.
        }
        try {
            $current = json_decode((string)$this->bot->getState('eva_current_' . $chatId), true);
            if (!empty($current['user_id']) && date('Y-m-d', (int)($current['timestamp'] ?? 0)) === date('Y-m-d')) {
                return true;
            }
            return $this->draw($chatId);
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
        }
    }

    private function draw($chatId): bool
    {
        $announce = fn(string $text): bool => !empty($this->bot->sendMessage($text, ['chatId' => $chatId])['ok']);
        $delivered = $announce($this->bot->t('eva.searching', [], $chatId));
        sleep(3);

        // 1. Get all unique users from this chat
        $userIds = $this->bot->db->select("bot_messages", "user_id", [
            "AND" => [
                "bot_name" => $this->bot->botName,
                "chat_id" => $chatId
            ],
            "GROUP" => "user_id"
        ]);
        
        if (empty($userIds)) {
            return $announce($this->bot->t('eva.no_messages', [], $chatId)) && $delivered;
        }
        
        // Shuffle users to randomly pick 10
        shuffle($userIds);
        
        $validUserIds = [];
        $memberUsers = [];
        foreach ($userIds as $randomUserId) {
            $memberUser = null;
            $status = $this->bot->checkMemberStatus($chatId, $randomUserId, $memberUser);
            if (in_array($status, ['member', 'administrator', 'creator', 'restricted'])) {
                // Telegram can exceptionally return an active User object with
                // an empty first_name and no username. Such a profile cannot be
                // presented meaningfully, so keep looking instead of exposing
                // an internal User#123 placeholder as an Eva candidate.
                $hasDisplayIdentity = is_array($memberUser) && (
                    trim((string)($memberUser['first_name'] ?? '')) !== '' ||
                    trim((string)($memberUser['last_name'] ?? '')) !== '' ||
                    trim((string)($memberUser['username'] ?? '')) !== ''
                );
                if (!$hasDisplayIdentity) {
                    $this->bot->log('Eva: skipped member without a display identity: ' . $randomUserId);
                    continue;
                }
                $validUserIds[] = $randomUserId;
                $memberUsers[(string)$randomUserId] = $memberUser;
                if (count($validUserIds) >= 10) {
                    break;
                }
            }
        }
        
        if (empty($validUserIds)) {
            return $announce($this->bot->t('eva.no_members', [], $chatId)) && $delivered;
        }

        // Load data for formatting mentions
        $usersData = $this->bot->db->select("bot_users", [
           "user_id", "user_first_name", "user_last_name", "user_username" 
        ], [
            "AND" => [
                "bot_name" => $this->bot->botName,
                "user_id" => $validUserIds
            ]
        ]);
        
        $userDataMap = [];
        foreach ($usersData as $ud) {
            $userDataMap[(string)$ud['user_id']] = $ud;
        }
        
        $mentions10 = [];
        foreach ($validUserIds as $uid) {
            // Prefer the fresh getChatMember profile. The DB may contain an old or
            // incomplete row, and Telegram IDs can exceed a 32-bit INT.
            $userData = $memberUsers[(string)$uid] ?? $userDataMap[(string)$uid] ?? [];
            $mentions10[] = StringsHelper::formatTelegramMention($uid, $userData);
        }

        // Announce 10 users
        $msg10 = $this->bot->t('eva.detecting', ['names' => implode("\n", $mentions10)], $chatId);
        $delivered = $announce($msg10) && $delivered;
        sleep(15);

        // Pick up to 3 users from the 10 (shuffle for true randomness)
        $countFor3 = min(3, count($validUserIds));
        $indices = range(0, count($validUserIds) - 1);
        shuffle($indices);
        $indices3 = array_slice($indices, 0, $countFor3);
        $users3 = [];
        $mentions3 = [];
        
        foreach ($indices3 as $k) {
            $users3[] = $validUserIds[$k];
            $mentions3[] = $mentions10[$k]; 
        }

        if ($countFor3 > 1) {
            $msg3 = $this->bot->t('eva.checking', ['names' => implode("\n", $mentions3)], $chatId);
            $delivered = $announce($msg3) && $delivered;
            sleep(3);
        }

        // Final pick (cryptographic randomness)
        $finalIdx = random_int(0, count($users3) - 1);
        $finalUserId = $users3[$finalIdx];
        $finalMention = $mentions3[$finalIdx];
        
        $dailyTitle = $this->getNextDailyTitle($chatId);
        $safeDailyTitle = htmlspecialchars($dailyTitle === self::DEFAULT_DAILY_TITLE ? $this->bot->t('eva.daily_title', [], $chatId) : $dailyTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $message = $this->bot->t('eva.selected', ['title' => $safeDailyTitle, 'name' => $finalMention], $chatId);
        $result = $this->bot->sendMessage($message, ['chatId' => $chatId]);
        if (empty($result['ok']) && empty($result['delivery_uncertain']) && empty($result['partial_delivery'])) {
            return false;
        }
        $delivered = !empty($result['ok']) && $delivered;

        // Record the pick in bot_state: {userId: ["YYYY-MM-DD", ...]}
        $stateKey = "eva_picks_" . $chatId;
        $raw = $this->bot->getState($stateKey);
        $picks = $raw ? json_decode($raw, true) : [];
        if (!is_array($picks)) $picks = [];
        if (!isset($picks[$finalUserId]) || !is_array($picks[$finalUserId])) {
            $picks[$finalUserId] = [];
        }
        $timestamp = time();
        $picks[$finalUserId][] = date('Y-m-d', $timestamp);
        $this->bot->db->action(function () use ($chatId, $finalUserId, $dailyTitle, $timestamp, $stateKey, $picks) {
            $this->bot->setState($stateKey, json_encode($picks, JSON_THROW_ON_ERROR));
            $this->bot->setState("eva_current_" . $chatId, json_encode([
                'user_id' => $finalUserId,
                'timestamp' => $timestamp,
                'title' => $dailyTitle,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            // Do not consume a new override set during the announcement.
            $this->bot->db->update('bot_state', ['value'=>''], [
                'bot_name'=>$this->bot->botName,
                'state'=>self::nextDailyTitleStateKey($chatId),
                'value'=>$dailyTitle,
            ]);
        });
        return $delivered;
    }

}
