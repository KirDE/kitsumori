<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;

use kirde\KobametalBot\Helpers\StringsHelper;
use kirde\KobametalBot\Eva;

class EvaModule extends Module
{


    public function getName(): string
    {
        return 'eva';
    }

    public function getCommands(): array
    {
        return ['/eva', '/topeva'];
    }

    public function getDescription(): string
    {
        return 'Узнать, кто сегодня Ева. /topeva — статистика.';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if ($message->type !== 'bot_command') {
            return;
        }
        if ($this->bot->chatRestriction(false)) {
            return;
        }

        $chatId = $message->data['message']['chat']['id'];
        $command = strtolower(trim(explode(' ', $message->data['message']['text'] ?? '')[0]));

        if ($command === '/topeva') {
            $arg = strtolower(trim($params[0] ?? ''));
            if ($arg === 'all') {
                $this->showAllEva($chatId);
            } else {
                $this->showTopEva($chatId);
            }
            return;
        }

        // /eva command — check bot_state for current Eva
        $evaUserId = $this->getCurrentEva($chatId);
        
        if ($evaUserId) {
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
            $eva = new Eva($this->bot);
            $eva->pickEva($chatId);
        }
    }

    /**
     * Show Eva pick leaderboard.
     */
    private function showTopEva($chatId): void
    {
        $raw = $this->bot->getState("eva_picks_" . $chatId);
        $data = $raw ? json_decode($raw, true) : [];

        if (empty($data)) {
            $this->bot->sendMessage("Пока нет данных о выборах Евы.", ['chatId' => $chatId, 'reply' => true]);
            return;
        }

        // Build entries: count dates, find last date
        $entries = [];
        $totalPicks = 0;
        foreach ($data as $userId => $dates) {
            if (!is_array($dates)) continue;
            $count = count($dates);
            $totalPicks += $count;
            $entries[] = ['id' => $userId, 'count' => $count, 'last' => max($dates)];
        }

        // Sort: count desc, then last date desc (newer first for ties)
        usort($entries, function ($a, $b) {
            if ($b['count'] !== $a['count']) return $b['count'] - $a['count'];
            return strcmp($b['last'], $a['last']);
        });

        $top = array_slice($entries, 0, 20);

        // Fetch user data
        $userIds = array_column($top, 'id');
        $usersData = $this->bot->db->select("bot_users", [
            "user_id", "user_first_name", "user_last_name", "user_username"
        ], [
            "AND" => [
                "bot_name" => $this->bot->botName,
                "user_id" => $userIds
            ]
        ]);
        $userMap = [];
        foreach ($usersData as $ud) {
            $userMap[$ud['user_id']] = $ud;
        }

        $lines = ["🦊 <b>Топ Ев</b> (всего: $totalPicks)\n"];
        $medals = ['🥇', '🥈', '🥉'];
        foreach ($top as $i => $entry) {
            $medal = $medals[$i] ?? ($i + 1) . '.';
            $name = "<code>" . StringsHelper::formatTelegramMention((int)$entry['id'], $userMap[$entry['id']] ?? []) . "</code>";
            $lines[] = "$medal $name — <b>{$entry['count']}</b>";
        }

        $this->bot->sendMessage(implode("\n", $lines), ['chatId' => $chatId, 'reply' => true]);
    }

    /**
     * Show full chronological history of Eva picks.
     */
    private function showAllEva($chatId): void
    {
        $raw = $this->bot->getState("eva_picks_" . $chatId);
        $data = $raw ? json_decode($raw, true) : [];

        if (empty($data)) {
            $this->bot->sendMessage("Пока нет данных о выборах Евы.", ['chatId' => $chatId, 'reply' => true]);
            return;
        }

        // Flatten: [{date, userId}, ...]
        $allPicks = [];
        $allUserIds = [];
        foreach ($data as $userId => $dates) {
            if (!is_array($dates)) continue;
            $allUserIds[] = $userId;
            foreach ($dates as $date) {
                $allPicks[] = ['date' => $date, 'user_id' => $userId];
            }
        }

        // Sort by date ascending
        usort($allPicks, fn($a, $b) => strcmp($a['date'], $b['date']));

        // Fetch user data
        $allUserIds = array_unique($allUserIds);
        $usersData = $this->bot->db->select("bot_users", [
            "user_id", "user_first_name", "user_last_name", "user_username"
        ], [
            "AND" => [
                "bot_name" => $this->bot->botName,
                "user_id" => $allUserIds
            ]
        ]);
        $userMap = [];
        foreach ($usersData as $ud) {
            $userMap[$ud['user_id']] = $ud;
        }

        $lines = ["🦊 <b>Все Евы</b> (" . count($allPicks) . ")\n"];
        foreach ($allPicks as $pick) {
            $name = "<code>" . StringsHelper::formatTelegramMention((int)$pick['user_id'], $userMap[$pick['user_id']] ?? []) . "</code>";
            $lines[] = "<code>{$pick['date']}</code> — $name";
        }

        $this->bot->sendMessage(implode("\n", $lines), ['chatId' => $chatId, 'reply' => true]);
    }

    /**
     * Get current Eva user ID from bot_state.
     * Returns null if no record or record is older than 24 hours.
     */
    public function getCurrentEva($chatId): ?int
    {
        $raw = $this->bot->getState("eva_current_" . $chatId);
        if (!$raw) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!$data || empty($data['user_id']) || empty($data['timestamp'])) {
            return null;
        }
        // Check if older than 24 hours
        if ((time() - $data['timestamp']) >= 86400) {
            return null;
        }
        return (int) $data['user_id'];
    }

    public function shouldHandle(IncomingMessage $message): bool
    {
        return false;
    }
}
