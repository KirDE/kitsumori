<?php

declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Opt-in cleanup of Telegram join/leave service messages only; never consumes greetings. */
final class JoinMessageCleaner
{
    private \Closure $api;
    public function __construct(private ChatSettingsRepository $settings,callable $api,private int $selfId)
    {
        $this->api=\Closure::fromCallable($api);
    }
    public function handle(array $update,?int $now=null): bool
    {
        if(isset($update['edited_message'])) { return false; }
        $message=$update['message']??[];$chat=(int)($message['chat']['id']??0);$mid=(int)($message['message_id']??0);
        if($chat>=0 || $mid<=0 || (empty($message['new_chat_members']) && empty($message['left_chat_member']))
            || !in_array($message['chat']['type']??'', ['group','supergroup'],true)) { return false; }
        $config=$this->settings->get($chat);
        if(!$config['features']['delete_join_messages']) { return false; }
        $now??=time();$date=(int)($message['date']??0);
        if($date<=0 || $date>$now+30 || $date<(int)($config['active_since']['delete_join_messages']??0)) { return false; }
        $self=($this->api)('getChatMember',['chat_id'=>$chat,'user_id'=>$this->selfId]);
        if(empty($self['ok'])) { $this->failed($self);return false; }
        $member=$self['result']??[];
        if(($member['status']??'')!=='creator' && (($member['status']??'')!=='administrator' || empty($member['can_delete_messages']))) { return false; }
        $result=($this->api)('deleteMessage',['chat_id'=>$chat,'message_id'=>$mid]);
        if(!empty($result['ok']) && ($result['result']??false)===true) { return true; }
        if((int)($result['error_code']??0)===400 && stripos($result['description']??'','message to delete not found')!==false) { return true; }
        $this->failed($result);return false;
    }
    private function failed(array $result): void
    {
        $code=(int)($result['error_code']??0);
        // Before archive deduplication: let Telegram redeliver transient failures.
        if($code===0 || $code===429 || $code>=500) { throw new \RuntimeException('Membership message cleanup temporarily unavailable'); }
    }
}
