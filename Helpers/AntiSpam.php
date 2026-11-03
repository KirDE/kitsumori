<?php

declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

require_once __DIR__.'/SpamMatcher.php';
require_once __DIR__.'/StringsHelper.php';
require_once __DIR__.'/SpamRepository.php';
require_once __DIR__.'/Localization.php';

/** Shared synchronous/worker policy. Persist decisions before Telegram side effects. */
final class AntiSpam
{
    private \Closure $api;
    private ?\Closure $diagnostic;
    private ?\Closure $cleanup;
    public function __construct(private SpamRepository $repo,private ChatSettingsRepository $settings,callable $api,
        private int $selfId,private array $superAdmins=[],private string $botName='',?callable $diagnostic=null,?callable $cleanup=null) {
        $this->api=\Closure::fromCallable($api);
        $this->diagnostic=$diagnostic===null?null:\Closure::fromCallable($diagnostic);
        $this->cleanup=$cleanup===null?null:\Closure::fromCallable($cleanup);
    }
    private function call(string $method,array $args): array
    {
        try{$r=($this->api)($method,$args);return is_array($r)?$r:['ok'=>false];}
        catch(\Throwable){return ['ok'=>false,'error_code'=>0];}
    }
    private function member(int $chat,int $user): ?array
    {
        // One bounded retry of this read-only lookup recovers transport/Telegram
        // failures. Never retry throttling, authorization errors, or malformed
        // successful responses; none of those proves a user's current role.
        $firstCode=0;
        for($attempt=1;$attempt<=2;$attempt++){
            $r=$this->call('getChatMember',['chat_id'=>$chat,'user_id'=>$user]);
            $m=!empty($r['ok'])?($r['result']??null):null;
            if(is_array($m) && (!isset($m['user']['id']) || (int)$m['user']['id']===$user)
                && in_array($m['status']??'', ['creator','administrator','member','restricted','left','kicked'],true)){
                if($attempt===2){$this->diagnose('recovered',$attempt,$firstCode);}
                return $m;
            }
            $code=(int)($r['error_code']??0);$firstCode=$attempt===1?$code:$firstCode;
            if($attempt===1 && empty($r['ok']) && ($code===0 || $code===408 || ($code>=500 && $code<=599))
                && empty($r['parameters']['retry_after'])){continue;}
            $this->diagnose('failed',$attempt,$code);return null;
        }
        return null;
    }
    private function diagnose(string $status,int $attempts,int $code): void
    {
        // Only controlled metadata: never API descriptions, URLs or user data.
        try{($this->diagnostic)?->__invoke('antispam_member_lookup='.$status.' attempts='.$attempts.' code='.$code);}
        catch(\Throwable){} // Diagnostics cannot alter moderation decisions.
    }
    private function admin(?array $member): bool { return in_array($member['status']??'', ['creator','administrator'],true); }
    private function authorized(int $chat,int $actor): bool
    {
        return $actor>0 && (in_array($actor,$this->superAdmins,true)||$this->admin($this->member($chat,$actor)));
    }
    private function protected(int $id,?array $member): bool
    {
        return $id===$this->selfId || in_array($id,$this->superAdmins,true) || $this->admin($member);
    }
    private function capable(int $chat): bool
    {
        $self=$this->member($chat,$this->selfId);
        return $this->admin($self) && !empty($self['can_restrict_members']) && !empty($self['can_delete_messages']);
    }
    private function notice(int $chat,int $reply,string $key,array $params=[]): ?int
    {
        $text=Localization::html('spam.'.$key,$params,$this->settings->get($chat)['locale']);
        $r=$this->call('sendMessage',['chat_id'=>$chat,'reply_to_message_id'=>$reply,'text'=>$text,'parse_mode'=>'HTML','disable_web_page_preview'=>true]);
        $id=!empty($r['ok'])?(int)($r['result']['message_id']??0):0;
        return $id>0?$id:null;
    }
    /** True consumes moderation commands/matches, preventing AI/download/reward execution. */
    public function handle(array $message,int $updateId=0,bool $edited=false,?int $now=null): bool
    {
        $fixedTime=$now!==null;$now??=time();$chat=(int)($message['chat']['id']??0);$mid=(int)($message['message_id']??0);
        if($chat>=0 || !in_array($message['chat']['type']??'', ['group','supergroup'],true) || $mid<=0){return false;}
        $this->repo->observe((int)($message['from']['id']??0),$now);
        $text=(string)($message['text']??'');
        if(preg_match('/^\/(spam|unspam)(?:@([A-Za-z0-9_]+))?(?:\s+(.*))?\s*$/isuD',$text,$command)
            && (empty($command[2]) || strcasecmp($command[2],ltrim($this->botName,'@'))===0)){
            if($edited){$this->scan($message,$updateId,true,$now);return true;}
            $actor=(int)($message['from']['id']??0);
            if(!empty($message['sender_chat'])){$this->notice($chat,$mid,'anonymous_admin');return true;}
            if(!empty($message['from']['is_bot']) || !$this->authorized($chat,$actor)){
                if(!$this->scan($message,$updateId,$edited,$now)){$this->notice($chat,$mid,'admin_only');}
                return true;
            }
            if(strtolower($command[1])==='unspam'){
                $id=trim($command[3]??'');
                if(!preg_match('/^[a-f0-9]{16}$/D',$id)){$this->notice($chat,$mid,'unspam_usage');return true;}
                $commandKey=hash('sha256',$this->botName.':'.$chat.':unspam:'.$mid);
                $ok=$this->repo->locked($chat,function()use($chat,$id,$actor,$now,$mid,$commandKey){
                    return $this->repo->atomic(function()use($chat,$id,$actor,$now,$mid,$commandKey){
                        if($this->repo->event($commandKey)){return null;}
                        $r=$this->repo->rule($chat,$id);
                        if(!$r || !$this->repo->setRule($chat,$id,false,$actor,(int)$r['revision'],$now)){return false;}
                        $this->repo->record($chat,$mid,$actor,$id,'unspam',$now,[],$commandKey);
                        $this->repo->update($commandKey,['state'=>'done','ban_state'=>'skipped','delete_state'=>'skipped','result_code'=>'rule_disabled']);
                        return true;
                    });
                });
                if($ok===null){return true;}
                $this->notice($chat,$mid,$ok?'rule_disabled':'rule_missing',['id'=>$id]);return true;
            }
            if(!$this->settings->enabled($chat,'antispam')){$this->notice($chat,$mid,'disabled');return true;}
            $target=$message['reply_to_message']??[];$user=(int)($target['from']['id']??0);
            if(!$user || !empty($target['sender_chat']) || !empty($target['is_automatic_forward']) || (int)($target['chat']['id']??$chat)!==$chat || empty($target['message_id'])){
                $this->notice($chat,$mid,'reply_required');return true;
            }
            $member=$this->member($chat,$user);
            if($member===null){$this->notice($chat,$mid,'roles_unknown');return true;}
            if($this->protected($user,$member)){$this->notice($chat,$mid,'protected');return true;}
            if(!$this->capable($chat)){$this->notice($chat,$mid,'missing_rights');return true;}
            $key=hash('sha256',$this->botName.':'.$chat.':manual:'.$mid);
            $result=$this->repo->locked($chat,function()use($chat,$mid,$target,$user,$actor,$now,$key){
                if(!$this->settings->enabled($chat,'antispam')){return null;}
                $event=$this->repo->event($key);$fresh=$event===null;
                if(!$event){$event=$this->repo->atomic(function()use($chat,$mid,$target,$user,$actor,$now,$key){
                    $sample=SpamMatcher::sample($target);$rule=$this->repo->learn($chat,$sample,$actor,(int)$target['message_id'],$now);
                    return $this->repo->record($chat,(int)$target['message_id'],$user,$rule['rule_id'],'manual',$now,
                        ['command_id'=>$mid,'actor_id'=>$actor,'sample_hash'=>$sample['hash']],$key);
                });}
                $this->apply($event,$now);$result=$this->repo->event($key);
                if($result['state']==='done'){$this->queueDuplicates($result,$now);}
                $result['fresh']=$fresh;return $result;
            });
            if(!$result){$this->notice($chat,$mid,'disabled');return true;}
            if(!$result['fresh']){return true;}
            $rule=$this->repo->rule($chat,$result['rule_id']);
            $notices=[];
            $notices[]=$this->notice($chat,$mid,$result['state']==='done'?($result['ban_state']==='skipped'?'trained_no_ban':'trained'):'recorded',['id'=>$result['rule_id']]);
            if(!$rule['enabled']){$notices[]=$this->notice($chat,$mid,'sample_inactive',['id'=>$rule['rule_id']]);}
            // Send every reply before removing its source command. Errors and
            // incomplete actions stay visible; only successful moderation cleans up.
            if($result['state']==='done' && $this->cleanup!==null){
                try{
                    $cleanupAt=$fixedTime?$now:time();
                    foreach(array_filter($notices) as $id){($this->cleanup)($chat,$id,$cleanupAt+30);}
                    ($this->cleanup)($chat,$mid,$cleanupAt);
                }catch(\Throwable){$this->diagnose('cleanup_failed',0,0);}
            }
            return true;
        }
        return $this->scan($message,$updateId,$edited,$now);
    }
    /** Explicit recovery of one completed admin command, not a historical rule replay. */
    public function completeManualDuplicates(string $eventKey,?int $now=null):int
    {
        $now??=time();$event=$this->repo->event($eventKey);
        if(!$event || $event['kind']!=='manual' || $event['state']!=='done' || (int)$event['event_at']<$now-172800){return 0;}
        $details=json_decode($event['details_json'],true,32,JSON_THROW_ON_ERROR);
        if(!$this->authorized((int)$event['chat_id'],(int)($details['actor_id']??0))){return 0;}
        return $this->repo->locked((int)$event['chat_id'],fn()=> $this->queueDuplicates($event,$now));
    }
    private function queueDuplicates(array $event,int $now):int
    {
        $chat=(int)$event['chat_id'];$user=(int)$event['user_id'];$rule=$this->repo->rule($chat,$event['rule_id']);
        if(!$rule || !$this->settings->enabled($chat,'antispam')){return 0;}
        $sample=json_decode($rule['sample_json'],true,32,JSON_THROW_ON_ERROR);
        if(empty($sample['usable']) || empty($sample['text'])){return 0;}
        $details=json_decode($event['details_json'],true,32,JSON_THROW_ON_ERROR);$command=(int)($details['command_id']??0);
        if(!$command){return 0;}
        $count=0;
        foreach($this->repo->duplicateCandidates($chat,$user,$command,$now) as $row){
            $id=(int)$row['message_id'];if($id===(int)$event['message_id']){continue;}
            $text=$row['type']==='rich_message' ? StringsHelper::getPlainMessageText($row['message'],'rich_message') : $row['message'];
            $payload=['text'=>$text];
            if($row['type']==='rich_message'){$rich=json_decode($row['message'],true);if(is_array($rich)){$payload['rich_message']=$rich;}}
            $candidate=SpamMatcher::sample($payload);
            if(!hash_equals($sample['hash'],$candidate['hash'])){continue;}
            $key=hash('sha256',$this->botName.':'.$chat.':manual_duplicate:'.$id.':'.$event['rule_id']);
            $duplicate=$this->repo->event($key);
            if(!$duplicate){
                $duplicate=$this->repo->record($chat,$id,$user,$event['rule_id'],'manual_duplicate',$now,
                    ['source_event'=>$event['event_key'],'sample_hash'=>$candidate['hash']],$key);
                $this->repo->update($key,['ban_state'=>'skipped']);$duplicate=$this->repo->event($key);
            }
            $count++;if($count<=10){$this->apply($duplicate,$now);}
        }
        return $count;
    }

    private function scan(array $message,int $updateId,bool $edited,int $now): bool
    {
        $chat=(int)$message['chat']['id'];$mid=(int)$message['message_id'];
        if(!empty($message['sender_chat']) || !empty($message['is_automatic_forward'])){return false;}
        $user=(int)($message['from']['id']??0);
        if($user<=0 || $user===$this->selfId || in_array($user,$this->superAdmins,true)){return false;}
        $config=$this->settings->get($chat);
        if(!$config['features']['antispam'] || !$this->repo->rules($chat,true)){return false;}
        $at=(int)($edited?($message['edit_date']??0):($message['date']??0));
        if($at<=0 || $at<$now-172800 || $at>$now+30 || $at<(int)($config['active_since']['antispam']??0)){return false;}
        $sample=SpamMatcher::sample($message);
        return $this->repo->locked($chat,function()use($chat,$mid,$user,$at,$updateId,$sample,$now){
            $config=$this->settings->get($chat);
            if(!$config['features']['antispam'] || $at<(int)($config['active_since']['antispam']??0)){return false;}
            if(!$this->repo->see($chat,$mid,$at,$updateId,$sample['hash'],$now)){return true;}
            foreach($this->repo->rules($chat,true) as $rule){
                if($at<(int)$rule['active_since']){continue;}
                $match=SpamMatcher::match(json_decode($rule['sample_json'],true,32,JSON_THROW_ON_ERROR),$sample,$config['features']['spam_fuzzy']);
                if(!$match || ($match['kind']==='similar' && $at<(int)($config['active_since']['spam_fuzzy']??0))){continue;}
                $target=$this->member($chat,$user);
                if($this->protected($user,$target)){return false;}
                $key=hash('sha256',$this->botName.':'.$chat.':auto:'.$mid.':'.$sample['hash']);
                $event=$this->repo->record($chat,$mid,$user,$rule['rule_id'],$match['kind'],$at,
                    ['sample_hash'=>$sample['hash'],'score'=>$match['score']],$key);
                $this->apply($event,$now);return true;
            }
            return false;
        });
    }
    /** Called with the shared chat lock; successful effects are recorded independently. */
    private function apply(array $event,int $now): void
    {
        if($event['state']!=='pending' || (int)$event['retry_at']>$now){return;}
        $chat=(int)$event['chat_id'];$key=$event['event_key'];$config=$this->settings->get($chat);$rule=$this->repo->rule($chat,$event['rule_id']);
        $automatic=!in_array($event['kind'],['manual','manual_duplicate'],true);
        if(!$config['features']['antispam'] || (int)$event['event_at']<(int)($config['active_since']['antispam']??0)
            || !$rule || ($automatic && (!$rule['enabled'] || (int)$event['event_at']<(int)$rule['active_since']))
            || ($event['kind']==='similar' && (!$config['features']['spam_fuzzy'] || (int)$event['event_at']<(int)($config['active_since']['spam_fuzzy']??0)))){
            $this->repo->update($key,['state'=>'cancelled','result_code'=>'disabled']);return;
        }
        $user=(int)$event['user_id'];$member=$this->member($chat,$user);
        if($this->protected($user,$member)){$this->repo->update($key,['state'=>'cancelled','result_code'=>'protected']);return;}
        if($member===null || !$this->capable($chat)){$this->retry($event,['error_code'=>403],$now,'rights_unknown');return;}
        if(!in_array($event['ban_state'],['done','skipped'],true)){
            $known=$this->repo->knownSince($user);
            if($known===null || $known>$now || $now-$known>=86400){
                $this->repo->update($key,['ban_state'=>'skipped']);
            } else {
                $result=($member['status']==='kicked')?['ok'=>true]:$this->call('banChatMember',['chat_id'=>$chat,'user_id'=>$user,'revoke_messages'=>false]);
                if(empty($result['ok'])){$this->retry($event,$result,$now,'ban');return;}
                $this->repo->update($key,['ban_state'=>'done']);
            }
        }
        if($event['delete_state']!=='done'){
            $result=$this->call('deleteMessage',['chat_id'=>$chat,'message_id'=>(int)$event['message_id']]);
            $missing=(int)($result['error_code']??0)===400 && stripos($result['description']??'','message to delete not found')!==false;
            if(empty($result['ok']) && !$missing){
                if((int)($result['error_code']??0)===400 && stripos($result['description']??'',"can't be deleted")!==false){
                    $this->repo->update($key,['delete_state'=>'failed','state'=>'failed','result_code'=>'delete_unavailable']);return;
                }
                $this->retry($event,$result,$now,'delete');return;
            }
            $this->repo->update($key,['delete_state'=>'done']);
        }
        $this->repo->update($key,['state'=>'done','result_code'=>'ok']);
    }
    private function retry(array $event,array $result,int $now,string $phase): void
    {
        $attempts=(int)$event['attempts']+1;
        $delay=max(min(3600,60*2**min(5,$attempts-1)),min(86400,(int)($result['parameters']['retry_after']??0)));
        $this->repo->update($event['event_key'],['attempts'=>$attempts,'retry_at'=>$now+$delay,
            'state'=>$attempts>=12?'failed':'pending','result_code'=>$phase.'_'.(int)($result['error_code']??0)]);
    }
    public function tick(int $chat,?int $now=null): void
    {
        $now??=time();$this->repo->locked($chat,function()use($chat,$now){
            $deadline=microtime(true)+20;
            foreach($this->repo->pending($chat,$now) as $event){if(microtime(true)>$deadline){break;}$this->apply($event,$now);
                if($event['kind']==='manual'){$finished=$this->repo->event($event['event_key']);if($finished['state']==='done'){$this->queueDuplicates($finished,$now);}}
            }
            $this->repo->prune($chat,$now);
        });
    }
}
