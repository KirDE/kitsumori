<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\TelegramApiClient;
use Medoo\Medoo;

/** A read-only view of the target audience. Never dispatch an update through this object. */
final class CommandMenuContext extends Bot
{
    private bool $manager = false;
    private string $language;

    public function __construct(#[\SensitiveParameter] array $config, ?Medoo $db, TelegramApiClient $client,
        array $scope, string $language)
    {
        parent::__construct($config, $db, $client);
        $type = $scope['type'];
        $this->chatId = $scope['chat_id'] ?? 0;
        $this->userId = $scope['user_id'] ?? ($this->chatId > 0 ? $this->chatId : 0);
        $this->manager = in_array($type, ['all_chat_administrators','chat_administrators'], true)
            || in_array($this->userId, $this->adminIds, true);
        if ($type === 'chat_member' && !$this->manager) {
            $member = $client('getChatMember', ['chat_id'=>$this->chatId, 'user_id'=>$this->userId]);
            if (empty($member['ok']) || !isset($member['result']['status'])) {
                throw new \RuntimeException('Cannot determine command audience');
            }
            $this->manager = in_array($member['result']['status'], ['administrator','creator'], true);
        }
        if ($this->userId && $db) {
            // getSettings() may initialize absent records. Menu previews must never do that.
            $encoded = $db->get('bot_settings', 'value', [
                'bot_name'=>$this->botName, 'user_id'=>$this->userId, 'setting'=>'settings',
            ]);
            if ($encoded !== null && $encoded !== false) {
                $this->settings = json_decode(gzinflate(base64_decode($encoded, true)), true, 32, JSON_THROW_ON_ERROR);
            }
        }
        $this->language = $language === '' ? parent::chatLocale() : $this->languages()->locale($language);
        if ($language !== '' && $this->language !== $language) throw new \InvalidArgumentException('Unknown menu locale');
        $this->registerModules();
    }

    public function canManageChatSettings(int $chatId, int $userId): bool
    {
        return $this->manager && $this->chatId === $chatId && $this->userId === $userId;
    }

    public function chatLocale(int|string|null $chatId = null): string
    {
        return $this->language;
    }

    public function render(string $scopeType): array
    {
        $group = $this->chatId < 0 || in_array($scopeType, ['all_group_chats','all_chat_administrators'], true);
        return CommandCatalogue::menu(CommandCatalogue::entries($this), $group);
    }
}
