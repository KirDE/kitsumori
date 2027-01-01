<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Modules;

use DateTimeImmutable;
use DateTimeZone;
use kirde\KobametalBot\Helpers\{ChatWrappedCards, ChatWrappedOwner, ChatWrappedPersonal, CommandRouter, PlatformConfig, RuntimeConfig};
use kirde\KobametalBot\IncomingMessage;

/** Only an original authenticated message can request a private edition. Never fall back to the group. */
final class WrappedModule extends Module
{
    private const COOLDOWN_SECONDS = 60;

    public function getDescription(): string
    {
        return $this->bot->t('wrapped.me_help');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $raw = $message->data['message'] ?? [];
        $user = $raw['from']['id'] ?? null;
        $chat = $raw['chat']['id'] ?? null;
        if (!is_int($user) || $user <= 0 || !is_int($chat) || $this->bot->userId !== $user || $this->bot->chatId !== $chat
            || ($raw['from']['is_bot'] ?? true) !== false || isset($message->data['edited_message'])
            || array_intersect(['sender_chat','via_bot','forward_origin','forward_from','forward_date','edit_date'],
                array_keys($raw))) { return; }
        $command = CommandRouter::forBot(trim((string)($raw['text'] ?? '')), $this->bot->telegramUsername());
        if (!preg_match('~^/wrapped_(me|owner)(?:\s+([12][0-9]{3}))?$~iD', $command ?? '', $match)) { return; }
        $owner = strtolower($match[1]) === 'owner';
        $type = $raw['chat']['type'] ?? '';
        if ($owner ? ($type !== 'private' || $chat !== $user || !in_array($user,$this->bot->adminIds,true))
            : ($chat >= 0 || !in_array($type,['group','supergroup'],true))) { return; }
        try {
            $settings = $this->bot->chatSettingsRepository()->get($chat);
            $current = (int)(new DateTimeImmutable('now',new DateTimeZone($settings['timezone'])))->format('Y');
            $year = isset($match[2]) ? (int)$match[2] : $current - 1;
            if ($year > $current || !$this->bot->claimUserCooldown('wrapped', $user, self::COOLDOWN_SECONDS)) {
                return;
            }
            if ($owner) {
                $summary = new ChatWrappedOwner($this->bot);
                $report = $summary->report(PlatformConfig::readFile(RuntimeConfig::registryFile()), $year);
                if (!$report) { return; }
                $pages = $summary->pages($report);
                $caption = $this->bot->t('wrapped.owner_title').' · '.$year;
            } else {
                $edition = (new ChatWrappedPersonal($this->bot))->edition($chat,$user,$year);
                if (!$edition) { return; }
                $pages = $edition['pages'];
                $caption = $edition['caption'];
            }
            $brand = ChatWrappedCards::brand($this->bot->themeProfile($chat),$this->bot->telegramUsername());
            $cards = new ChatWrappedCards($this->bot->languages(),$settings['locale']);
            while ($pages) {
                // Eleven remaining items must be split 9+2, never 10+1.
                $part = array_splice($pages,0,count($pages) === 11 ? 9 : 10);
                $files = $cards->album($year,$this->bot->wrappedDirectory(),$part,$brand);
                try {
                    $response = $this->bot->sendMediaGroup($files, ['chatId'=>$user,'caption'=>$caption,'parse_mode'=>$owner ? null : 'HTML',
                        'has_spoiler'=>true,'temporary_files'=>true,'private_wrapped'=>true,'message_thread_id'=>null]);
                    if (empty($response['ok'])) { return; }
                } finally {
                    foreach ($files as $file) { unlink($file); }
                }
            }
        } catch (\Throwable) {
            $this->bot->log('Private Wrapped unavailable');
        }
    }
}
