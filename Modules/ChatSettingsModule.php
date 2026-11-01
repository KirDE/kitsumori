<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\ChatSettings;

class ChatSettingsModule extends Module
{
    public function getName(): string { return 'chat_settings'; }
    public function getCommands(): array { return ['/chatsettings']; }
    public function getDescription(): string { return 'Настройки текущего чата для его администраторов.'; }

    public function handle(IncomingMessage $message, array $params): void
    {
        $chat = $message->data['message']['chat'] ?? [];
        $chatId = (int)($chat['id'] ?? 0);
        $actorId = (int)($message->data['message']['from']['id'] ?? 0);
        if ($chatId !== (int)$this->bot->chatId || !$this->bot->canManageChatSettings($chatId, $actorId)) {
            $this->bot->sendMessage('Настройки доступны только администраторам этого чата и суперадминам бота.', ['reply' => true]);
            return;
        }
        try { $panel = $this->panel($chatId); }
        catch (\Throwable $error) {
            $this->bot->log('chat_settings_error=' . $error::class);
            $this->bot->sendMessage('Не удалось загрузить настройки. Попробуй ещё раз.', ['reply' => true]);
            return;
        }
        $this->bot->sendMessage($panel['text'], ['reply' => true, 'reply_markup' => $panel['keyboard']]);
    }

    public function handleCallback(string $callbackData, array $callbackQuery): bool
    {
        if (!str_starts_with($callbackData, 'cs|')) { return false; }
        $queryId = (string)($callbackQuery['id'] ?? '');
        $chatId = (int)($callbackQuery['message']['chat']['id'] ?? 0);
        $actorId = (int)($callbackQuery['from']['id'] ?? 0);
        if (!preg_match('/^cs\|(-?[1-9][0-9]*)\|([0-9]+)\|([a-z_]+)\|([01])$/D', $callbackData, $parts)
            || (string)$chatId !== $parts[1] || $chatId !== (int)$this->bot->chatId
            || empty($callbackQuery['message']['message_id'])) {
            $this->bot->answerCallbackQuery($queryId, 'Некорректная панель настроек.', true);
            return true;
        }
        if (!$this->bot->canManageChatSettings($chatId, $actorId)) {
            $this->bot->answerCallbackQuery($queryId, 'Нужны права администратора этого чата или суперадмина бота.', true);
            return true;
        }
        $feature = $parts[3];
        if ($feature !== 'refresh' && !array_key_exists($feature, ChatSettings::FEATURES)) {
            $this->bot->answerCallbackQuery($queryId, 'Неизвестная настройка.', true);
            return true;
        }
        $repository = $this->bot->chatSettingsRepository();
        if ($repository === null) { throw new \RuntimeException('Chat settings storage unavailable'); }
        $notice = 'Настройки обновлены.';
        try {
            if ($feature !== 'refresh' && !$repository->change($chatId, $feature, $parts[4] === '1', $actorId, (int)$parts[2])) {
                $notice = 'Панель устарела. Показаны текущие настройки — нажми ещё раз.';
            }
            $panel = $this->panel($chatId);
        } catch (\Throwable $error) {
            $this->bot->log('chat_settings_error=' . $error::class);
            $this->bot->answerCallbackQuery($queryId, 'Не удалось обновить настройки. Обнови панель и проверь текущее состояние.', true);
            return true;
        }
        $this->bot->answerCallbackQuery($queryId, $notice);
        $this->bot->editMessageText($chatId, $callbackQuery['message']['message_id'], $panel['text'], ['reply_markup' => $panel['keyboard']]);
        return true;
    }

    private function panel(int $chatId): array
    {
        $repository = $this->bot->chatSettingsRepository();
        if ($repository === null) { throw new \RuntimeException('Chat settings storage unavailable'); }
        $settings = $repository->get($chatId);
        $rows = [];
        foreach (ChatSettings::FEATURES as $key => $label) {
            $enabled = $settings['features'][$key];
            $rows[] = [['text' => ($enabled ? '✅ ' : '⛔ ') . $label,
                'callback_data' => "cs|{$chatId}|{$settings['revision']}|{$key}|" . (int)!$enabled]];
        }
        $rows[] = [['text' => '🔄 Обновить', 'callback_data' => "cs|{$chatId}|{$settings['revision']}|refresh|0"]];
        $text = "<b>Настройки текущего чата</b>\n\nНажми на функцию, чтобы включить или выключить её.\n"
            . "Отключённые загрузчики не отвечают на ссылки. Настройки не меняют личные права и лимиты.";
        if ($settings['features']['bot_guard'] && !$this->bot->chatSettingsCapabilities($chatId)['can_restrict']) {
            $text .= "\n\n⚠️ Защита включена в настройках, но у Кобы нет подтверждённого права блокировки участников.";
        }
        return ['text' => $text, 'keyboard' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
    }
}
