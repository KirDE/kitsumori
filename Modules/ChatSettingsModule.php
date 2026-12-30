<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\ChatMentions;
use kirde\KobametalBot\Helpers\ChatSettings;
use kirde\KobametalBot\Helpers\CommandReply;

require_once dirname(__DIR__) . '/Helpers/Localization.php';

class ChatSettingsModule extends Module
{
    private const MENTION_ACTIONS = ['mentions', 'mentions_enabled', 'mentions_username', 'mentions_names', 'mentions_reset'];

    public function getDescription(): string { return $this->bot->t('help.chatsettings'); }

    public function handle(IncomingMessage $message, array $params): void
    {
        $command = $message->data['message'] ?? [];
        $chatId = (int)($command['chat']['id'] ?? 0);
        $actorId = (int)($command['from']['id'] ?? 0);
        if ($chatId !== (int)$this->bot->chatId) {
            // Only a denial may cross this boundary. Never reference the foreign command or its topic.
            $address = CommandReply::recipientParameters($command);
            if ($address !== null && (int)$this->bot->chatId < 0) {
                $this->scheduleExpiry($this->bot->sendMessage($this->bot->t('settings.access_denied'), $address));
            }
            return;
        }
        if ($chatId < 0 && CommandReply::ephemeralParameters($command) === null) { return; }
        if (!$this->bot->canManageChatSettings($chatId, $actorId)) {
            $this->scheduleExpiry($this->bot->sendInitiatorReply($message, $this->bot->t('settings.access_denied'), ['reply' => true]));
            return;
        }
        $timezone = ($params[0] ?? '') === 'timezone';
        $mentions = ($params[0] ?? '') === 'mentions' && $this->bot->featureAvailable('ai_chat', $chatId);
        try {
            $notice = '';
            if ($timezone && count($params) > 1) {
                $zone = $params[1];
                if (count($params) !== 2 || ($zone !== 'reset' && !ChatSettings::validTimezone($zone))) {
                    $notice = $this->bot->t('settings.timezone_invalid');
                } else {
                    $repo = $this->bot->chatSettingsRepository();
                    $ok = $repo->change($chatId, 'timezone', $zone === 'reset' ? '' : $zone, $actorId, $repo->get($chatId)['revision']);
                    $notice = $this->bot->t($ok ? 'settings.updated' : 'settings.stale');
                }
            } elseif ($mentions && count($params) > 1) {
                try {
                    $saved = $this->saveMentions($chatId, $actorId, array_slice($params, 1));
                    $notice = $this->bot->t($saved ? 'settings.updated' : 'settings.stale');
                } catch (\InvalidArgumentException) {
                    $notice = $this->bot->t('settings.mentions_invalid', [
                        'count' => ChatMentions::MAX_NAMES, 'length' => ChatMentions::MAX_LENGTH,
                    ]);
                }
            }
            $panel = $this->panel($chatId, $mentions ? 'mentions' : ($timezone ? 'timezone' : ''));
            if ($notice !== '') { $panel['text'] = $notice . "\n\n" . $panel['text']; }
        }
        catch (\Throwable $error) {
            $this->bot->log('chat_settings_error=' . $error::class);
            $this->bot->sendInitiatorReply($message, $this->bot->t($timezone || $mentions ? 'settings.save_failed' : 'settings.load_failed'), ['reply' => true]);
            return;
        }
        $result = $this->bot->sendInitiatorReply($message, $panel['text'], [
            'reply' => true, 'reply_markup' => $panel['keyboard'],
        ]);
        if ($chatId < 0 && is_int($command['message_id'] ?? null) && $command['message_id'] > 0
            && !isset($command['ephemeral_message_id']) && self::rejectedForMissingAdminRights($result)) {
            // Group callbacks must stay bound to the group. Only the hint can go to a DM.
            $hint = $this->bot->sendMessage($this->bot->t('settings.private_command'), ['chatId' => $actorId]);
            if (empty($hint['ok'])) { $this->bot->log('chat_settings_private_hint_failed'); }
            return;
        }
        $this->scheduleExpiry($result);
    }

    private static function rejectedForMissingAdminRights(?array $result): bool
    {
        return ($result['ok'] ?? null) === false && ($result['error_code'] ?? null) === 400
            && empty($result['delivery_uncertain']) && empty($result['partial_delivery'])
            && is_string($result['description'] ?? null)
            && preg_match('/\bBOT_NOT_ADMIN\b/i', $result['description']) === 1;
    }

    private function scheduleExpiry(?array $result): void
    {
        $messageId=(int)($result['result']['message_id']??0);
        if($messageId>0){
            try{$this->bot->scheduleMessageCleanup((int)$this->bot->chatId,$messageId,time()+120);}
            catch(\Throwable $error){$this->bot->log('settings_cleanup_error='.$error::class);}
        }
    }

    public function handleCallback(string $callbackData, array $callbackQuery): bool
    {
        if (!str_starts_with($callbackData, 'cs|')) { return false; }
        $queryId = (string)($callbackQuery['id'] ?? '');
        $chatId = (int)($callbackQuery['message']['chat']['id'] ?? 0);
        $actorId = (int)($callbackQuery['from']['id'] ?? 0);
        $target = CommandReply::panelTarget($callbackQuery);
        if (!preg_match('/^cs\|(-?[1-9][0-9]*)\|([0-9]+)\|([a-z][a-z0-9_]*)\|([a-z0-9]+)$/D', $callbackData, $parts)
            || (string)$chatId !== $parts[1] || $chatId !== (int)$this->bot->chatId
            || $target === null) {
            $this->bot->answerCallbackQuery($queryId, $this->bot->t('settings.invalid_panel'), true);
            return true;
        }
        if (!$this->bot->canManageChatSettings($chatId, $actorId)) {
            $this->bot->answerCallbackQuery($queryId, $this->bot->t('settings.need_admin'), true);
            return true;
        }
        $feature = $parts[3];
        $mentions = in_array($feature, self::MENTION_ACTIONS, true);
        if ((!$mentions && !in_array($feature, ['refresh', 'language', 'locale', 'welcome', 'welcome_reset', 'timezone', 'timezone_reset'], true)
            && !array_key_exists($feature, ChatSettings::features()))
            || ($feature === 'locale' ? !isset(\kirde\KobametalBot\Helpers\Localization::LANGUAGES[$parts[4]])
                : !in_array($parts[4], ['0', '1'], true))) {
            $this->bot->answerCallbackQuery($queryId, $this->bot->t('settings.unknown'), true);
            return true;
        }
        if ((array_key_exists($feature,ChatSettings::features()) && !$this->bot->featureAvailable($feature,$chatId))
            || ($mentions && !$this->bot->featureAvailable('ai_chat', $chatId))
            || (in_array($feature,['welcome','welcome_reset'],true) && !$this->bot->featureAvailable('welcome_enabled',$chatId))) {
            $this->bot->answerCallbackQuery($queryId,$this->bot->t('settings.unknown'),true); return true;
        }
        $repository = $this->bot->chatSettingsRepository();
        if ($repository === null) { throw new \RuntimeException('Chat settings storage unavailable'); }
        $noticeKey = 'settings.updated';
        try {
            [$key, $value] = match ($feature) {
                'welcome_reset' => ['welcome_template', ''],
                'timezone_reset' => ['timezone', ''],
                'locale' => ['locale', $parts[4]],
                default => [$feature, $parts[4] === '1'],
            };
            $revision = (int)$parts[2];
            if ($mentions) {
                $args = match ($feature) {
                    'mentions_enabled' => [$value ? 'on' : 'off'],
                    'mentions_username' => ['username', $value ? 'on' : 'off'],
                    'mentions_names' => ['names', $value ? 'reset' : 'off'],
                    'mentions_reset' => ['reset'],
                    default => [],
                };
                $saved = !$args || $this->saveMentions($chatId, $actorId, $args, $revision);
            } else {
                $saved = in_array($feature, ['refresh', 'language', 'welcome', 'timezone'], true)
                    || $repository->change($chatId, $key, $value, $actorId, $revision);
            }
            if (!$saved) { $noticeKey = 'settings.stale'; }
            $panel = $this->panel($chatId, $mentions ? 'mentions' : str_replace('_reset', '', $feature));
        } catch (\Throwable $error) {
            $this->bot->log('chat_settings_error=' . $error::class);
            $this->bot->answerCallbackQuery($queryId, $this->bot->t('settings.save_failed'), true);
            return true;
        }
        $this->bot->answerCallbackQuery($queryId, $this->bot->t($noticeKey));
        $this->bot->editPanelText($chatId, $target, $panel['text'], $panel['keyboard']);
        return true;
    }

    private function saveMentions(int $chatId, int $actor, array $args, ?int $revision = null): bool
    {
        $repository = $this->bot->chatSettingsRepository();
        $settings = $repository->get($chatId);
        $override = ChatMentions::edit($settings['config']['mentions'] ?? [], $args);
        return $repository->change($chatId, 'mentions', $override, $actor, $revision ?? $settings['revision']);
    }

    private function mentionPanel(int $chatId, array $settings): array
    {
        $profile = $this->bot->themeProfile($chatId);
        $override = $settings['config']['mentions'] ?? [];
        $enabled = $override['enabled'] ?? true;
        $username = $override['username'] ?? true;
        $names = $override['names'] ?? array_unique(array_filter([
            $profile['mention_pattern'] ?? null, $profile['alias_pattern'] ?? null,
        ], 'is_string'));
        $list = $names ? mb_strimwidth(implode(', ', $names), 0, 1200, '…') : $this->bot->t('settings.mentions_none');
        $text = '<b>' . $this->bot->t('settings.mentions') . "</b>\n\n";
        $text .= $this->bot->t(isset($override['names']) ? 'settings.mentions_custom' : 'settings.mentions_profile',
            ['names' => htmlspecialchars($list, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')]);
        $text .= "\n\n" . $this->bot->t('settings.mentions_usage');
        $policy = $this->bot->chatAiPolicy($chatId);
        if (!$settings['features']['ai_chat'] || ($policy['active'] && !$policy['enabled'])) {
            $text .= "\n\n" . $this->bot->t('common.ai_chat_disabled');
        }
        $prefix = "cs|{$chatId}|{$settings['revision']}|";
        $rows = [
            [['text' => ($enabled ? '✅ ' : '⛔ ') . $this->bot->t('settings.mentions_enabled'),
                'callback_data' => $prefix . 'mentions_enabled|' . (int)!$enabled]],
            [['text' => ($username ? '✅ @' : '⛔ @') . ltrim($this->bot->telegramUsername(), '@'),
                'callback_data' => $prefix . 'mentions_username|' . (int)!$username]],
            [['text' => $this->bot->t($names ? 'settings.mentions_clear' : 'settings.mentions_restore'),
                'callback_data' => $prefix . 'mentions_names|' . (int)!$names]],
            [['text' => $this->bot->t('settings.mentions_reset'), 'callback_data' => $prefix . 'mentions_reset|0']],
            [['text' => $this->bot->t('common.back'), 'callback_data' => $prefix . 'refresh|0']],
        ];
        return ['text' => $text, 'keyboard' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
    }

    private function panel(int $chatId, string $tab = ''): array
    {
        $repository = $this->bot->chatSettingsRepository();
        if ($repository === null) { throw new \RuntimeException('Chat settings storage unavailable'); }
        $settings = $repository->get($chatId);
        if ($tab === 'mentions') {
            return $this->mentionPanel($chatId, $settings);
        }
        $rows = [];
        $timezone = $this->bot->t('settings.timezone', ['zone' => $settings['timezone']]);
        if ($tab === 'timezone') {
            $text = $timezone . "\n\n" . $this->bot->t('settings.timezone_usage', ['zone' => $repository->defaultTimezone()]);
            if (isset($settings['config']['timezone'])) {
                $rows[] = [['text' => $this->bot->t('settings.timezone_reset', ['zone' => $repository->defaultTimezone()]),
                    'callback_data' => "cs|{$chatId}|{$settings['revision']}|timezone_reset|0"]];
            }
            $rows[] = [['text' => $this->bot->t('common.back'), 'callback_data' => "cs|{$chatId}|{$settings['revision']}|refresh|0"]];
            return ['text' => $text, 'keyboard' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
        }
        if ($tab === 'welcome') {
            $text=$this->bot->t('settings.welcome_usage',['placeholder'=>'{name}']);
            $text .= "\n\n" . ($settings['welcome_template']==='' ? $this->bot->t('settings.welcome_default') : $this->bot->t('settings.welcome_current',['text'=>htmlspecialchars($settings['welcome_template'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')]));
            $rows[]=[['text'=>$this->bot->t('settings.welcome_default'),'callback_data'=>"cs|{$chatId}|{$settings['revision']}|welcome_reset|0"]];
            $rows[]=[['text'=>$this->bot->t('common.back'),'callback_data'=>"cs|{$chatId}|{$settings['revision']}|refresh|0"]];
            return ['text'=>$text,'keyboard'=>json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)];
        }
        if ($tab === 'language') {
            foreach (\kirde\KobametalBot\Helpers\Localization::LANGUAGES as $locale => $name) {
                $rows[] = [['text' => ($settings['locale'] === $locale ? '✅ ' : '') . $name,
                    'callback_data' => "cs|{$chatId}|{$settings['revision']}|locale|{$locale}"]];
            }
            $rows[] = [['text' => $this->bot->t('common.back'), 'callback_data' => "cs|{$chatId}|{$settings['revision']}|refresh|0"]];
            return ['text' => $this->bot->t('settings.choose_language'),
                'keyboard' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
        }
        foreach (array_keys(ChatSettings::features()) as $key) {
            if (!$this->bot->featureAvailable($key,$chatId)) { continue; }
            $enabled = $settings['features'][$key];
            $rows[] = [['text' => ($enabled ? '✅ ' : '⛔ ') . $this->bot->t('settings.' . $key),
                'callback_data' => "cs|{$chatId}|{$settings['revision']}|{$key}|" . (int)!$enabled]];
            if ($key === 'ai_chat') {
                $rows[] = [['text' => $this->bot->t('settings.mentions'),
                    'callback_data' => "cs|{$chatId}|{$settings['revision']}|mentions|0"]];
            }
        }
        $rows[] = [['text' => $this->bot->t('settings.language', ['language' => \kirde\KobametalBot\Helpers\Localization::LANGUAGES[$settings['locale']]]),
            'callback_data' => "cs|{$chatId}|{$settings['revision']}|language|0"]];
        $rows[] = [['text' => $timezone, 'callback_data' => "cs|{$chatId}|{$settings['revision']}|timezone|0"]];
        if ($this->bot->featureAvailable('welcome_enabled',$chatId)) $rows[] = [['text' => $this->bot->t('settings.welcome_editor'), 'callback_data' => "cs|{$chatId}|{$settings['revision']}|welcome|0"]];
        if ($this->bot->featureAvailable('antispam',$chatId)) $rows[] = [['text' => $this->bot->t('spam.rules_button'), 'callback_data' => "sp|{$chatId}|list|0"]];
        $rows[] = [['text' => $this->bot->t('common.refresh'), 'callback_data' => "cs|{$chatId}|{$settings['revision']}|refresh|0"]];
        $text = $this->bot->t('settings.title') . "\n\n" . $this->bot->t('settings.intro');
        $cap = null;
        if ($settings['features']['bot_guard'] || $settings['features']['antispam'] || $settings['features']['delete_join_messages']) {
            $cap = $this->bot->chatSettingsCapabilities($chatId);
        }
        if ($settings['features']['bot_guard'] && empty($cap['can_restrict'])) {
            $text .= "\n\n" . $this->bot->t('settings.missing_rights');
        }
        if ($settings['features']['antispam']) {
            if(empty($cap['can_restrict']) || empty($cap['can_delete'])){$text .= "\n\n" . $this->bot->t('spam.missing_rights');}
        }
        if ($settings['features']['delete_join_messages'] && empty($cap['can_delete'])) {
            $text .= "\n\n" . $this->bot->t('settings.join_missing_rights');
        }
        return ['text' => $text, 'keyboard' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
    }
}
