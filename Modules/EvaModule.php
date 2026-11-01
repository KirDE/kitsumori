<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;

use kirde\KobametalBot\Helpers\StringsHelper;
use kirde\KobametalBot\Eva;

class EvaModule extends Module
{
    private const TOP_PAGE_SIZE = 20;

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
        return $this->bot->t('help.eva');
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
            $dailyTitle = htmlspecialchars(
                Eva::dailyTitleFromCurrentState($this->bot->getState("eva_current_" . $chatId)),
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            );
            if ($dailyTitle === Eva::DEFAULT_DAILY_TITLE) { $dailyTitle = $this->bot->t('eva.daily_title', [], $chatId); }
            $reply = $this->bot->t('eva.today', ['title' => $dailyTitle, 'name' => $mention], $chatId);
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
        $page = $this->buildTopEvaPage($chatId, 0);
        if ($page === null) {
            $this->bot->sendMessage($this->bot->t('eva.empty', [], $chatId), ['chatId' => $chatId, 'reply' => true]);
            return;
        }

        $this->bot->sendMessage($page['text'], [
            'chatId' => $chatId,
            'reply' => true,
            'reply_markup' => $page['reply_markup'],
        ]);
    }

    private function buildTopEvaPage($chatId, int $requestedPage): ?array
    {
        $raw = $this->bot->getState("eva_picks_" . $chatId);
        $data = $raw ? json_decode($raw, true) : [];

        if (empty($data)) {
            return null;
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

        $pageCount = max(1, (int)ceil(count($entries) / self::TOP_PAGE_SIZE));
        $pageIndex = max(0, min($requestedPage, $pageCount - 1));
        $offset = $pageIndex * self::TOP_PAGE_SIZE;
        $top = array_slice($entries, $offset, self::TOP_PAGE_SIZE);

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

        $pageLabel = $pageCount > 1 ? ' — ' . $this->bot->t('common.page', ['page' => $pageIndex + 1, 'total' => $pageCount], $chatId) : '';
        $lines = [$this->bot->t('eva.top', ['picks' => $totalPicks, 'members' => count($entries), 'page' => $pageLabel], $chatId)];
        $medals = ['🥇', '🥈', '🥉'];
        foreach ($top as $i => $entry) {
            $position = $offset + $i;
            $medal = $medals[$position] ?? ($position + 1) . '.';
            $name = "<code>" . StringsHelper::formatTelegramMention((int)$entry['id'], $userMap[$entry['id']] ?? []) . "</code>";
            $lines[] = "$medal $name — <b>{$entry['count']}</b>";
        }

        return [
            'text' => implode("\n", $lines),
            'reply_markup' => self::buildTopEvaKeyboard($pageIndex, $pageCount, $this->bot->chatLocale($chatId)),
            'page_index' => $pageIndex,
            'page_count' => $pageCount,
        ];
    }

    public static function buildTopEvaKeyboard(int $pageIndex, int $pageCount, string $locale = 'ru'): string
    {
        if ($pageCount <= 1) {
            return json_encode(['inline_keyboard' => []]);
        }

        require_once dirname(__DIR__) . '/Helpers/Localization.php';
        $buttons = [];
        if ($pageIndex > 0) {
            $buttons[] = [
                'text' => \kirde\KobametalBot\Helpers\Localization::text('common.back', [], $locale),
                'callback_data' => 'eva_top|' . ($pageIndex - 1),
            ];
        }
        $buttons[] = [
            'text' => ($pageIndex + 1) . '/' . $pageCount,
            'callback_data' => 'eva_top_noop',
        ];
        if ($pageIndex < $pageCount - 1) {
            $buttons[] = [
                'text' => \kirde\KobametalBot\Helpers\Localization::text('common.next', [], $locale),
                'callback_data' => 'eva_top|' . ($pageIndex + 1),
            ];
        }

        return json_encode(['inline_keyboard' => [$buttons]], JSON_UNESCAPED_UNICODE);
    }

    public function handleCallback(string $callbackData, array $callbackQuery): bool
    {
        if ($callbackData === 'eva_top_noop') {
            $this->bot->answerCallbackQuery($callbackQuery['id'] ?? '');
            return true;
        }
        if (!preg_match('/^eva_top\|(\d+)$/', $callbackData, $matches)) {
            return false;
        }

        $message = $callbackQuery['message'] ?? [];
        $chatId = $message['chat']['id'] ?? null;
        $messageId = $message['message_id'] ?? null;
        if (!$chatId || !$messageId) {
            $this->bot->answerCallbackQuery($callbackQuery['id'] ?? '', $this->bot->t('eva.page_failed'), true);
            return true;
        }

        $page = $this->buildTopEvaPage($chatId, (int)$matches[1]);
        if ($page === null) {
            $this->bot->answerCallbackQuery($callbackQuery['id'] ?? '', $this->bot->t('eva.unavailable', [], $chatId), true);
            return true;
        }

        $this->bot->editMessageText($chatId, $messageId, $page['text'], [
            'parse_mode' => 'html',
            'reply_markup' => $page['reply_markup'],
        ]);
        $this->bot->answerCallbackQuery(
            $callbackQuery['id'] ?? '',
            $this->bot->t('common.page', ['page' => $page['page_index'] + 1, 'total' => $page['page_count']], $chatId)
        );
        return true;
    }

    /**
     * Show full chronological history of Eva picks.
     */
    private function showAllEva($chatId): void
    {
        $raw = $this->bot->getState("eva_picks_" . $chatId);
        $data = $raw ? json_decode($raw, true) : [];

        if (empty($data)) {
            $this->bot->sendMessage($this->bot->t('eva.empty', [], $chatId), ['chatId' => $chatId, 'reply' => true]);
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

        $lines = [$this->bot->t('eva.all', ['count' => count($allPicks)], $chatId)];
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
