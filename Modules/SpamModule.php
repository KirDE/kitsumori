<?php

declare(strict_types=1);
namespace kirde\KobametalBot\Modules;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\CommandReply;

class SpamModule extends Module
{
    public function getName():string{return 'spam';}
    public function getCommands():array{return ['/spam','/unspam'];}
    public function getDescription():string{return $this->bot->t('spam.help');}
    public function isEnabledForUser(int $userId):bool{return $this->bot->canManageChatSettings((int)$this->bot->chatId,$userId);}
    public function handle(IncomingMessage $message,array $params):void
    {
        $this->bot->antiSpamService()?->handle($message->data['message']??[],(int)($message->data['update_id']??0));
    }
    public function handleCallback(string $callbackData,array $query):bool
    {
        if(!str_starts_with($callbackData,'sp|')){return false;}
        $chat=(int)($query['message']['chat']['id']??0);$actor=(int)($query['from']['id']??0);$qid=$query['id']??'';
        if(str_starts_with($callbackData,'sp|undo|')){
            $this->handleUndo(substr($callbackData,8),$query,$chat,$actor,$qid);
            return true;
        }
        $target = CommandReply::panelTarget($query);
        if(!preg_match('/^sp\|(-[1-9][0-9]*)\|(list|view|on|off)\|([a-f0-9]+)(?:\|([0-9]+))?$/D',$callbackData,$p)
            || $chat!==(int)$this->bot->chatId || (string)$chat!==$p[1] || $target === null){
            $this->bot->answerCallbackQuery($qid,$this->bot->t('settings.invalid_panel'),true);return true;
        }
        if(!$this->bot->canManageChatSettings($chat,$actor)){$this->bot->answerCallbackQuery($qid,$this->bot->t('settings.need_admin'),true);return true;}
        $repo=$this->bot->spamRepository();if(!$repo){throw new \RuntimeException('Spam storage unavailable');}
        $notice='settings.updated';
        if(in_array($p[2],['on','off'],true)){
            if(strlen($p[3])!==16 || !isset($p[4])){$this->bot->answerCallbackQuery($qid,$this->bot->t('settings.invalid_panel'),true);return true;}
            $ok=$repo->locked($chat,fn()=> $repo->atomic(fn()=> $repo->setRule($chat,$p[3],$p[2]==='on',$actor,(int)$p[4],time())));
            if(!$ok){$notice='settings.stale';}
        }
        if($p[2]==='list'){
            if(!ctype_digit($p[3])){$this->bot->answerCallbackQuery($qid,$this->bot->t('settings.invalid_panel'),true);return true;}
            $panel=$this->listPanel($chat,min(100000,(int)$p[3]));
        }else{$panel=$this->rulePanel($chat,$p[3]);}
        $this->bot->answerCallbackQuery($qid,$this->bot->t($notice));
        $this->bot->editPanelText($chat, $target, $panel['text'], $panel['keyboard']);
        return true;
    }
    private function handleUndo(string $token,array $query,int $chat,int $actor,string $qid):void
    {
        $key=base64_decode($token,true);
        $message=$query['message']??[];
        $result='settings.invalid_panel';
        if($key!==false && strlen($key)===32 && base64_encode($key)===$token
            && ($message['chat']['type']??'')==='private' && !empty($message['message_id']) && $chat===(int)$this->bot->chatId){
            $result=$this->bot->antiSpamService()?->undoBan(bin2hex($key),$chat,$actor)??$result;
        }
        $success=$result==='spam.ban_undone';
        $this->bot->answerCallbackQuery($qid,$this->bot->t($result),!$success);
        if($success){$this->bot->editMessageReplyMarkup($chat,$message['message_id']);}
    }
    private function keyboard(array $rows):string{return json_encode(['inline_keyboard'=>$rows],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
    private function listPanel(int $chat,int $page):array
    {
        $repo=$this->bot->spamRepository();$total=$repo->countRules($chat);$page=min($page,max(0,(int)ceil($total/10)-1));
        $rows=[];$text=$this->bot->t('spam.rules_title',['count'=>$total]);
        foreach($repo->rules($chat,false,$page*10) as $rule){
            $sample=json_decode($rule['sample_json'],true,32,JSON_THROW_ON_ERROR);
            $preview=preg_replace('/[\p{C}\s]+/u',' ',mb_substr($sample['text'],0,40));
            $rows[]=[['text'=>($rule['enabled']?'✅ ':'⛔ ').$rule['rule_id'].' '.$preview,'callback_data'=>"sp|{$chat}|view|{$rule['rule_id']}"]];
        }
        $navigation=[];
        if($page>0){$navigation[]=['text'=>$this->bot->t('common.back'),'callback_data'=>'sp|'.$chat.'|list|'.($page-1)];}
        if(($page+1)*10<$total){$navigation[]=['text'=>$this->bot->t('common.next'),'callback_data'=>'sp|'.$chat.'|list|'.($page+1)];}
        if($navigation){$rows[]=$navigation;}
        $settings=$this->bot->chatSettingsRepository()->get($chat);
        $rows[]=[['text'=>$this->bot->t('spam.back_settings'),'callback_data'=>"cs|{$chat}|{$settings['revision']}|refresh|0"]];
        if(!$total){$text.="\n\n".$this->bot->t('spam.no_rules');}
        return ['text'=>$text,'keyboard'=>$this->keyboard($rows)];
    }
    private function rulePanel(int $chat,string $id):array
    {
        $repo=$this->bot->spamRepository();$rule=$repo->rule($chat,$id);$rows=[];
        if(!$rule){$text=$this->bot->t('spam.rule_missing');}
        else{
            $sample=json_decode($rule['sample_json'],true,32,JSON_THROW_ON_ERROR);$stats=$repo->stats($chat,$id);
            $text=$this->bot->th('spam.rule_details',['id'=>$id,'sample'=>mb_substr($sample['text'],0,1000),
                'status'=>$this->bot->t($rule['enabled']?'spam.enabled':'spam.inactive'),
                'done'=>(int)($stats['done']??0),'pending'=>(int)($stats['pending']??0),'failed'=>(int)($stats['failed']??0)]);
            if(empty($sample['usable'])){$text.="\n\n".$this->bot->t('spam.sample_inactive',['id'=>$id]);}
            else{$action=$rule['enabled']?'off':'on';$rows[]=[['text'=>$this->bot->t($rule['enabled']?'spam.disable_rule':'spam.enable_rule'),
                'callback_data'=>"sp|{$chat}|{$action}|{$id}|{$rule['revision']}"]];}
        }
        $rows[]=[['text'=>$this->bot->t('common.back'),'callback_data'=>"sp|{$chat}|list|0"]];
        return ['text'=>$text,'keyboard'=>$this->keyboard($rows)];
    }
}
