<?php

declare(strict_types=1);
namespace kirde\KobametalBot\Modules;
use kirde\KobametalBot\Helpers\WelcomeMessage;
use kirde\KobametalBot\IncomingMessage;

class WelcomeModule extends Module
{
    public function getDescription(): string { return $this->bot->t('settings.welcome_editor'); }

    public function preProcess(IncomingMessage $message): void
    {
        $event = $message->data['message'] ?? [];
        if ($message->type === 'new_chat_members') {
            $members = $event['new_chat_members'];
        } elseif ($message->type === 'community_chat_joined'
            && ($event['chat']['type'] ?? null) === 'supergroup'
            && is_array($event['community_chat_joined']['community'] ?? null)
            && !isset($event['sender_chat']) && $message->envelope()->senderId > 0) {
            // The service payload describes the community. The sender is the joining user.
            $members = [$event['from']];
        } else {
            return;
        }

        $settings = $this->bot->chatSettingsRepository()->get((int)$this->bot->chatId);
        foreach ($members as $member) {
            $welcome = WelcomeMessage::render($settings, $member, $this->bot->languages());
            if ($welcome !== null) { $this->bot->sendMessage($welcome); }
        }
    }

    public function handle(IncomingMessage $message,array $params): void
    {
        $m=$message->data['message']??[];$chat=(int)($m['chat']['id']??0);$actor=(int)($m['from']['id']??0);
        if($chat>=0 || !in_array($m['chat']['type']??'', ['group','supergroup'],true) || !empty($m['sender_chat'])
            || $chat!==(int)$this->bot->chatId || !$this->bot->canManageChatSettings($chat,$actor)) {
            $this->bot->sendMessage($this->bot->t('settings.access_denied'),['reply'=>true]);return;
        }
        if(!preg_match('/^\/setwelcome(?:@[A-Za-z0-9_]+)?\s+(.+)$/isuD',(string)($m['text']??''),$parts)) {
            $this->bot->sendMessage($this->bot->t('settings.welcome_usage',['placeholder'=>'{name}']),['reply'=>true]);return;
        }
        $template=trim($parts[1]);if($template==='') { $this->bot->sendMessage($this->bot->t('settings.welcome_usage',['placeholder'=>'{name}']),['reply'=>true]);return; }
        if($template==='default') { $template=''; }
        if(mb_strlen($template)>1000) { $this->bot->sendMessage($this->bot->t('settings.welcome_too_long'),['reply'=>true]);return; }
        try {
            $repo=$this->bot->chatSettingsRepository();$settings=$repo->get($chat);
            $ok=$repo->change($chat,'welcome_template',$template,$actor,$settings['revision']);
        } catch (\Throwable $error) {
            $this->bot->log('welcome_settings_error='.$error::class);
            $this->bot->sendMessage($this->bot->t('settings.save_failed'),['reply'=>true]);return;
        }
        $this->bot->sendMessage($this->bot->t($ok?'settings.updated':'settings.stale'),['reply'=>true]);
    }
}
