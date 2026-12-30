<?php

declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

require_once __DIR__.'/SpamMatcher.php';
require_once __DIR__.'/CommandReply.php';
require_once __DIR__.'/StringsHelper.php';
require_once __DIR__.'/SpamRepository.php';
require_once __DIR__.'/Localization.php';

/** Shared synchronous/worker policy. Persist decisions before Telegram side effects. */
final class AntiSpam
{
    private \Closure $api;
    private ?\Closure $diagnostic;
    private ?\Closure $cleanup;
    private ?\Closure $semantic;
    private ?\Closure $profileMatcher;
    // botName scopes persisted events; botUsername is the independent Telegram command target.
    public function __construct(private SpamRepository $repo,private ChatSettingsRepository $settings,callable $api,
        private int $selfId,private array $superAdmins=[],private string $botName='',?callable $diagnostic=null,?callable $cleanup=null,?callable $semantic=null,private ?string $botUsername=null,?callable $profileMatcher=null) {
        $this->api=\Closure::fromCallable($api);
        $this->diagnostic=$diagnostic===null?null:\Closure::fromCallable($diagnostic);
        $this->cleanup=$cleanup===null?null:\Closure::fromCallable($cleanup);
        $this->semantic=$semantic===null?null:\Closure::fromCallable($semantic);
        $this->profileMatcher=$profileMatcher===null?null:\Closure::fromCallable($profileMatcher);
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
    private function notice(array $message, string $key, array $params = [], bool $ephemeral = false): ?int
    {
        $chat = (int)$message['chat']['id'];
        $address = $ephemeral ? CommandReply::ephemeralParameters($message, true)
            : ['reply_to_message_id' => $message['message_id']];
        if ($address === null) { return null; }
        $text = Localization::html('spam.'.$key, $params, $this->settings->get($chat)['locale'], $this->settings->languages());
        $response = $this->call('sendMessage', $address + [
            'chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true,
        ]);
        $id = !empty($response['ok']) ? (int)($response['result']['message_id'] ?? 0) : 0;
        return $id > 0 ? $id : null;
    }
    /** True consumes moderation commands/matches, preventing AI/download/reward execution. */
    public function handle(array $message,int $updateId=0,bool $edited=false,?int $now=null): bool
    {
        $fixedTime=$now!==null;$now??=time();$chat=(int)($message['chat']['id']??0);$mid=(int)($message['message_id']??0);
        if($chat>=0 || !in_array($message['chat']['type']??'', ['group','supergroup'],true) || $mid<=0){return false;}
        $this->repo->observe((int)($message['from']['id']??0),$now);
        $text=(string)($message['text']??'');
        if(preg_match('/^\/(spam|unspam)(?:@([A-Za-z0-9_]+))?(?:\s+(.*))?\s*$/isuD',$text,$command)
            && (empty($command[2]) || strcasecmp($command[2],ltrim($this->botUsername??$this->botName,'@'))===0)){
            if($edited){$this->scan($message,$updateId,true,$now);return true;}
            $actor=(int)($message['from']['id']??0);
            if(!empty($message['sender_chat'])){$this->notice($message,'anonymous_admin');return true;}
            if(!empty($message['from']['is_bot']) || !$this->authorized($chat,$actor)){
                if(!$this->scan($message,$updateId,$edited,$now)){$this->notice($message,'admin_only');}
                return true;
            }
            if(strtolower($command[1])==='unspam'){
                $id=trim($command[3]??'');
                if(!preg_match('/^[a-f0-9]{16}$/D',$id)){$this->notice($message,'unspam_usage');return true;}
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
                $this->notice($message,$ok?'rule_disabled':'rule_missing',['id'=>$id]);return true;
            }
            if(!$this->settings->enabled($chat,'antispam')){$this->notice($message,'disabled');return true;}
            $target=$message['reply_to_message']??[];$user=(int)($target['from']['id']??0);
            if(!$user || !empty($target['sender_chat']) || !empty($target['is_automatic_forward']) || (int)($target['chat']['id']??$chat)!==$chat || empty($target['message_id'])){
                $this->notice($message,'reply_required');return true;
            }
            $member=$this->member($chat,$user);
            if($member===null){$this->notice($message,'roles_unknown');return true;}
            if($this->protected($user,$member)){$this->notice($message,'protected');return true;}
            if(!$this->capable($chat)){$this->notice($message,'missing_rights');return true;}
            $key=hash('sha256',$this->botName.':'.$chat.':manual:'.$mid);
            $result=$this->repo->locked($chat,function()use($chat,$mid,$target,$user,$actor,$now,$key){
                if(!$this->settings->enabled($chat,'antispam')){return null;}
                $event=$this->repo->event($key);$fresh=$event===null;
                if(!$event){$event=$this->repo->atomic(function()use($chat,$mid,$target,$user,$actor,$now,$key){
                    $sample=SpamMatcher::sample($target);$rule=$this->repo->learn($chat,$sample,$actor,(int)$target['message_id'],$now);
                    return $this->repo->record($chat,(int)$target['message_id'],$user,$rule['rule_id'],'manual',$now,
                        ['command_id'=>$mid,'actor_id'=>$actor,'sample_hash'=>$sample['hash'],'debug'=>$this->debugEvidence($target)],$key);
                });}
                $this->apply($event,$now);$result=$this->repo->event($key);
                if($result['state']==='done'){$this->queueDuplicates($result,$now);}
                $result['fresh']=$fresh;return $result;
            });
            if(!$result){$this->notice($message,'disabled');return true;}
            if(!$result['fresh']){return true;}
            $rule=$this->repo->rule($chat,$result['rule_id']);
            $details=json_decode($result['details_json'],true,32,JSON_THROW_ON_ERROR);
            $outcome='recorded';$params=['id'=>$result['rule_id']];
            if($result['state']==='done'){
                $outcome=!empty($details['ban_performed'])?'trained':'trained_no_ban';
                $params['reason']=$this->banReasonText($details,$this->settings->get($chat)['locale']);
            }
            $notices = [$this->notice($message, $outcome, $params, ephemeral: true)];
            if (!$rule['enabled']) {
                $notices[] = $this->notice($message, 'sample_inactive', ['id' => $rule['rule_id']], ephemeral: true);
            }
            // Only positive ordinary message IDs can go to the deleteMessage queue.
            if($result['state']==='done' && $this->cleanup!==null){
                try{
                    $cleanupAt = $fixedTime ? $now : time();
                    foreach (array_filter($notices) as $id) { ($this->cleanup)($chat, $id, $cleanupAt + 30); }
                    ($this->cleanup)($chat, $mid, $cleanupAt);
                }catch(\Throwable){$this->diagnose('cleanup_failed',0,0);}
            }
            return true;
        }
        return $this->scanProfile($message,$now) || $this->scan($message,$updateId,$edited,$now);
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
                $duplicate=$this->repo->record($chat,$id,$user,$event['rule_id'],'manual_duplicate',$now,[
                    'source_event'=>$event['event_key'],'sample_hash'=>$candidate['hash'],'ban_reason'=>'duplicate',
                    'debug'=>array_replace($details['debug']??[],['text'=>$text]),
                ],$key);
            }
            $count++;if($count<=10){$this->apply($duplicate,$now);}
        }
        return $count;
    }

    /** Profile moderation is independent of message text, learned templates and fuzzy matching. */
    private function scanProfile(array $message,int $now):bool
    {
        $chat=(int)$message['chat']['id'];$mid=(int)$message['message_id'];$user=(int)($message['from']['id']??0);
        $at=(int)($message['edit_date']??$message['date']??0);$config=$this->settings->get($chat);
        if($this->profileMatcher===null || !$config['features']['antispam'] || $user<=0 || !empty($message['from']['is_bot'])
            || !empty($message['sender_chat']) || !empty($message['is_automatic_forward']) || $at<$now-172800 || $at>$now+30
            || $at<(int)($config['active_since']['antispam']??0) || $user===$this->selfId || in_array($user,$this->superAdmins,true)
            || !$this->repo->semanticEligible($user,$now,$chat,$mid)){return false;}
        $key=hash('sha256',$this->botName.':'.$chat.':profile:'.$mid);
        $created=$this->repo->locked($chat,function()use($chat,$mid,$user,$at,$now,$key,$message){
            if($this->repo->recentProfileCheck($chat,$user,$now-3600)){return false;}
            $this->repo->record($chat,$mid,$user,'','profile_check',$at,['debug'=>$this->debugEvidence($message),'from'=>array_intersect_key($message['from'],array_flip(['first_name','last_name','username']))],$key);return true;
        });
        if(!$created){return false;}
        $this->resolveProfile($key,$now);$event=$this->repo->event($key);
        return $event && $event['kind']==='profile' && in_array($event['state'],['pending','done'],true);
    }

    private function profileWasCleared(int $chat, int $user, array $metadata, array $profile): bool
    {
        $correction = $this->repo->profileCorrection($chat, $user);
        if ($correction === null) { return false; }
        $original = $correction['profile_fetch'] ?? [];
        // A private profile becoming unavailable is not evidence that the user changed it.
        $fallback = ($metadata['source'] ?? '') === 'update_fallback'
            || ($original['source'] ?? '') === 'update_fallback';
        $field = $fallback ? 'visible_hash' : 'profile_hash';
        if (isset($original[$field], $metadata[$field])) {
            return hash_equals($original[$field], $metadata[$field]);
        }
        // Older decisions retained only a quote. Never act on a queued decision
        // whose profile cannot be compared after an administrator's correction.
        if (!isset($metadata['profile_hash'])) { return true; }
        if (($metadata['source'] ?? '') === 'update_fallback' && ($original['source'] ?? '') !== 'update_fallback') {
            return true;
        }
        $quote = $correction['profile_evidence'] ?? '';
        foreach ($profile as $value) {
            if (str_contains($value, $quote)) { return true; }
        }
        return false;
    }

    private function resolveProfile(string $key,int $now):void
    {
        $event=$this->repo->event($key);
        if(!$event || $event['state']!=='pending' || $event['kind']!=='profile_check' || (int)$event['retry_at']>$now || $this->profileMatcher===null){return;}
        $chat=(int)$event['chat_id'];$user=(int)$event['user_id'];$config=$this->settings->get($chat);
        if(!$config['features']['antispam'] || (int)$event['event_at']<max($now-172800,(int)($config['active_since']['antispam']??0))
            || !$this->repo->semanticEligible($user,$now,$chat,(int)$event['message_id'])){
            $this->repo->update($key,['state'=>'cancelled','result_code'=>'profile_disabled']);return;
        }
        $claimed=$this->repo->locked($chat,function()use($key,$now){
            $e=$this->repo->event($key);if(!$e || $e['kind']!=='profile_check' || $e['state']!=='pending' || (int)$e['retry_at']>$now){return false;}
            $this->repo->update($key,['retry_at'=>$now+45]);return true;
        });
        if(!$claimed){return;}
        $member=$this->member($chat,$user);
        if($member===null){$this->retry($event,['error_code'=>0],$now,'profile_role');return;}
        if($this->protected($user,$member)){$this->repo->update($key,['state'=>'cancelled','result_code'=>'protected']);return;}
        $response=$this->call('getChat',['chat_id'=>$user]);$data=$response['result']??null;$profileSource='getChat';
        if(empty($response['ok']) && in_array((int)($response['error_code']??0),[400,403],true)){
            // Bot API may not expose a private chat/bio for a group-only user.
            // The authenticated update still supplies the visible name/username.
            $d=json_decode($event['details_json'],true);$data=$d['from']??[];$profileSource='update_fallback';
        }elseif(empty($response['ok']) || !is_array($data) || (int)($data['id']??0)!==$user || ($data['type']??'')!=='private'){
            $this->retry($event,['error_code'=>(int)($response['error_code']??0),'parameters'=>$response['parameters']??[]],$now,'profile_fetch');return;
        }
        $profile=[];foreach(['first_name','last_name','username','bio'] as $field){$profile[$field]=is_string($data[$field]??null)?mb_substr($data[$field],0,1200):'';}
        $profile['personal_channel_title']=is_string($data['personal_chat']['title']??null)?mb_substr($data['personal_chat']['title'],0,1200):'';
        $profileMetadata=['source'=>$profileSource,'bio_status'=>$profileSource==='update_fallback'?'unavailable':(array_key_exists('bio',$data)?'present':'absent'),'fields_present'=>array_keys(array_filter($profile,fn($value)=>$value!==''))];
        $profileMetadata['profile_hash'] = hash('sha256', json_encode($profile, JSON_THROW_ON_ERROR));
        $profileMetadata['visible_hash'] = hash('sha256', json_encode([
            $profile['first_name'], $profile['last_name'], $profile['username'],
        ], JSON_THROW_ON_ERROR));
        $cleared = $this->profileWasCleared($chat, $user, $profileMetadata, $profile);
        $answer = null;
        if (!$cleared) {
            try{$answer=($this->profileMatcher)($profile);}catch(\Throwable){$answer=['available'=>false,'error_code'=>0];}
        }
        $this->repo->locked($chat,function()use($key,$event,$answer,$profile,$profileMetadata,$chat,$user,$now,$cleared){
            $current=$this->repo->event($key);$config=$this->settings->get($chat);
            if(!$current || $current['state']!=='pending' || $current['kind']!=='profile_check'){return;}
            if(!$config['features']['antispam'] || (int)$event['event_at']<(int)($config['active_since']['antispam']??0)
                || !$this->repo->semanticEligible($user,$now,$chat,(int)$event['message_id'])){
                $this->repo->update($key,['state'=>'cancelled','result_code'=>'profile_disabled']);return;
            }
            $details=json_decode($current['details_json'],true);unset($details['from']);
            // Only a positive profile decision can be undone.
            $details['profile_fetch'] = array_diff_key($profileMetadata, ['profile_hash'=>true, 'visible_hash'=>true]);
            if ($cleared) {
                $this->repo->update($key, ['state'=>'done', 'ban_state'=>'skipped', 'delete_state'=>'skipped',
                    'result_code'=>'profile_approved', 'details_json'=>json_encode($details, JSON_THROW_ON_ERROR)]);
                return;
            }
            if(empty($answer['available'])){$this->retry($current,$answer,$now,'profile_model');return;}
            $details['decision']=['spam'=>($answer['spam']??false)===true,'score'=>$answer['score']??null,'reason'=>mb_substr((string)($answer['reason']??''),0,400),'model'=>(string)($answer['model']??''),'policy'=>(string)($answer['policy']??'')];
            $evidence=$answer['evidence']??'';$grounded=false;
            foreach($profile as $value){if(is_string($evidence) && mb_strlen($evidence)>=12 && str_contains($value,$evidence)){$grounded=true;}}
            if(($answer['spam']??false)!==true || !is_numeric($answer['score']??null) || $answer['score']<0.98 || $answer['score']>1 || !$grounded){
                $this->repo->update($key,['state'=>'done','ban_state'=>'skipped','delete_state'=>'skipped','result_code'=>'profile_clear','details_json'=>json_encode($details,JSON_THROW_ON_ERROR)]);return;
            }
            $details['profile_fetch']=$profileMetadata;
            $details['method']='profile';$details['score']=$answer['score'];
            $details['profile_evidence']=mb_substr($evidence,0,500);$details['reason']=mb_substr((string)($answer['reason']??''),0,400);
            $this->repo->update($key,['kind'=>'profile','details_json'=>json_encode($details,JSON_THROW_ON_ERROR),'retry_at'=>0,'attempts'=>0]);
            $this->apply($this->repo->event($key),$now);
        });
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
        $result=$this->repo->locked($chat,function()use($chat,$mid,$user,$at,$updateId,$sample,$now,$message){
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
                    ['sample_hash'=>$sample['hash'],'score'=>$match['score'],'debug'=>$this->debugEvidence($message)],$key);
                $this->apply($event,$now);return true;
            }
            if($this->semantic!==null && $this->repo->semanticEligible($user,$now,$chat,$mid) && $config['features']['spam_fuzzy'] && !$sample['quoted'] && mb_strlen($sample['normal'])>=12
                && $at>=(int)($config['active_since']['spam_fuzzy']??0)){
                $refs=[];foreach($this->repo->rules($chat,true) as $rule){
                    $rs=json_decode($rule['sample_json'],true);
                    if($at>=(int)$rule['active_since'] && !empty($rs['usable']) && !empty($rs['text'])){$refs[$rule['rule_id']]=(int)$rule['revision'];}
                }
                if($refs){
                    $key=hash('sha256',$this->botName.':'.$chat.':semantic:'.$mid.':'.$sample['hash'].':'.$at);
                    $this->repo->record($chat,$mid,$user,'','semantic',$at,['sample_hash'=>$sample['hash'],'text'=>$sample['text'],'debug'=>$this->debugEvidence($message),'rules'=>$refs,'checked'=>[]],$key);
                    return $key;
                }
            }
            return false;
        });
        if(is_string($result)){
            $this->resolveSemantic($result,$now);
            $event=$this->repo->event($result);
            return $event && $event['kind']==='similar' && in_array($event['state'],['pending','done'],true);
        }
        return $result;
    }
    /** Model HTTP is outside the chat lock; the final decision is revalidated under it. */
    private function resolveSemantic(string $key,int $now):void
    {
        $event=$this->repo->event($key);
        if(!$event || $event['kind']!=='semantic' || $event['state']!=='pending' || (int)$event['retry_at']>$now || $this->semantic===null){return;}
        $chat=(int)$event['chat_id'];$details=json_decode($event['details_json'],true,32,JSON_THROW_ON_ERROR);
        $config=$this->settings->get($chat);
        if(!$config['features']['antispam'] || !$config['features']['spam_fuzzy'] || (int)$event['event_at']<$now-172800
            || !$this->repo->semanticEligible((int)$event['user_id'],$now,$chat,(int)$event['message_id'])){
            $this->repo->locked($chat,function()use($key){$current=$this->repo->event($key);if($current && $current['state']==='pending' && $current['kind']==='semantic'){$this->repo->update($key,['state'=>'cancelled','result_code'=>'semantic_disabled']);}});return;
        }
        $rules=[];$bytes=0;
        foreach($details['rules'] as $id=>$revision){
            // PHP coerces all-decimal rule IDs used as JSON object keys to integers.
            $id=(string)$id;
            if(in_array($id,$details['checked'],true)){continue;}
            $r=$this->repo->rule($chat,$id);$sample=$r?json_decode($r['sample_json'],true):null;
            if(!$r || !$r['enabled'] || (int)$r['revision']!==$revision || (int)$r['active_since']>(int)$event['event_at'] || empty($sample['usable'])){continue;}
            $length=mb_strlen($sample['text']);if($rules && $bytes+$length>32000){break;}
            $bytes+=$length;$rules[]=['id'=>$id,'text'=>$sample['text']];
        }
        // A short lease prevents webhook redelivery/worker overlap from doubling API cost.
        $claimed=$this->repo->locked($chat,function()use($key,$event,$now){
            $current=$this->repo->event($key);
            if(!$current || $current['state']!=='pending' || $current['kind']!=='semantic' || (int)$current['retry_at']>$now || $current['details_json']!==$event['details_json']){return false;}
            $this->repo->update($key,['retry_at'=>$now+30]);return true;
        });
        if(!$claimed){return;}
        try{$answer=$rules?($this->semantic)($details['text'],$rules):['available'=>true,'rule_id'=>null,'score'=>1.0];}
        catch(\Throwable){$answer=['available'=>false,'error_code'=>0];}
        $this->repo->locked($chat,function()use($key,$event,$details,$rules,$answer,$chat,$now){
            $current=$this->repo->event($key);
            if(!$current || $current['state']!=='pending' || $current['kind']!=='semantic' || $current['details_json']!==$event['details_json']){return;}
            $config=$this->settings->get($chat);
            if(!$config['features']['antispam'] || !$config['features']['spam_fuzzy']
                || !$this->repo->semanticEligible((int)$event['user_id'],$now,$chat,(int)$event['message_id'])
                || (int)$event['event_at']<max((int)($config['active_since']['antispam']??0),(int)($config['active_since']['spam_fuzzy']??0))){
                $this->repo->update($key,['state'=>'cancelled','result_code'=>'disabled']);return;
            }
            if(empty($answer['available'])){$this->retry($current,$answer,$now,'semantic');return;}
            $id=$answer['rule_id']??null;
            if($id!==null){
                $rule=$this->repo->rule($chat,$id);
                if(!in_array($id,array_column($rules,'id'),true) || !$rule || !$rule['enabled']
                    || (int)$rule['revision']!==($details['rules'][$id]??null) || (int)$rule['active_since']>(int)$event['event_at']){
                    $this->repo->update($key,['state'=>'cancelled','result_code'=>'semantic_rule_changed']);return;
                }
                $details=['debug'=>$details['debug']??[],'sample_hash'=>$details['sample_hash'],'score'=>$answer['score'],'method'=>'semantic','model'=>$answer['model']??'', 'reason'=>$answer['reason']??''];
                $this->repo->update($key,['kind'=>'similar','rule_id'=>$id,'details_json'=>json_encode($details,JSON_THROW_ON_ERROR),'result_code'=>'semantic_match','attempts'=>0,'retry_at'=>0]);
                $this->apply($this->repo->event($key),$now);return;
            }
            $details['checked']=array_values(array_unique(array_merge($details['checked'],array_column($rules,'id'))));
            // If no eligible rules remain, finish. Otherwise persist the batch cursor.
            $remaining=false;foreach($details['rules'] as $rid=>$rev){$rid=(string)$rid;$r=$this->repo->rule($chat,$rid);if(!in_array($rid,$details['checked'],true) && $r && $r['enabled'] && (int)$r['revision']===$rev && (int)$r['active_since']<=(int)$event['event_at']){$remaining=true;break;}}
            $this->repo->update($key,['details_json'=>json_encode($details,JSON_THROW_ON_ERROR),'state'=>$remaining?'pending':'done',
                'ban_state'=>$remaining?'pending':'skipped','delete_state'=>$remaining?'pending':'skipped','result_code'=>$remaining?'semantic_next_batch':'semantic_clear']);
        });
    }
    /** Called with the shared chat lock; successful effects are recorded independently. */
    private function apply(array $event,int $now): void
    {
        if($event['kind']==='debug_notice'){$this->sendDebug($event,$now);return;}
        if(in_array($event['kind'],['semantic','profile_check'],true)){return;}
        if($event['state']!=='pending' || (int)$event['retry_at']>$now){return;}
        $chat=(int)$event['chat_id'];$key=$event['event_key'];$config=$this->settings->get($chat);$rule=$this->repo->rule($chat,$event['rule_id']);
        $automatic=!in_array($event['kind'],['manual','manual_duplicate'],true);
        if(!$config['features']['antispam'] || (int)$event['event_at']<(int)($config['active_since']['antispam']??0)
            || ($event['kind']!=='profile' && (!$rule || ($automatic && (!$rule['enabled'] || (int)$event['event_at']<(int)$rule['active_since']))))
            || ($event['kind']==='profile' && !$this->repo->semanticEligible((int)$event['user_id'],$now,$chat,(int)$event['message_id']))
            || ($event['kind']==='similar' && (!$config['features']['spam_fuzzy'] || (int)$event['event_at']<(int)($config['active_since']['spam_fuzzy']??0)))){
            $this->repo->update($key,['state'=>'cancelled','result_code'=>'disabled']);return;
        }
        $user=(int)$event['user_id'];
        // The moderator can undo a prior ban during classification or before a worker retry.
        if ($event['kind'] === 'profile') {
            $details = json_decode($event['details_json'], true, 32, JSON_THROW_ON_ERROR);
            if ($this->profileWasCleared($chat, $user, $details['profile_fetch'] ?? [], [$details['profile_evidence'] ?? ''])) {
                $this->repo->update($key, ['state'=>'cancelled', 'result_code'=>'profile_approved']);
                return;
            }
        }
        $member=$this->member($chat,$user);
        if($this->protected($user,$member)){$this->repo->update($key,['state'=>'cancelled','result_code'=>'protected']);return;}
        if($member===null || !$this->capable($chat)){$this->retry($event,['error_code'=>403],$now,'rights_unknown');return;}
        if($event['ban_state']==='pending'){
            $metadata=json_decode($event['details_json'],true,32,JSON_THROW_ON_ERROR);
            $reason=match(true){
                $event['kind']==='manual_duplicate'=>'duplicate',
                $member['status']==='kicked'=>'already_banned',
                default=>$this->repo->newcomerReason($user,$now,$chat,(int)$event['message_id'])??'established',
            };
            $ban=in_array($reason,['recent_acquaintance','few_messages'],true);
            if($ban){
                $result=$this->call('banChatMember',['chat_id'=>$chat,'user_id'=>$user,'revoke_messages'=>false]);
                if(empty($result['ok'])){$this->retry($event,$result,$now,'ban');return;}
            }
            $metadata['ban_performed']=$ban;
            $metadata['ban_reason']=$reason;
            $this->repo->update($key,['ban_state'=>$ban?'done':'skipped','details_json'=>json_encode($metadata,JSON_THROW_ON_ERROR)]);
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
        $this->queueDebug($this->repo->event($key),$now);
        $this->repo->update($key,['state'=>'done','result_code'=>'ok']);
    }
    private function debugEvidence(array $message):array
    {
        $from=$message['from']??[];$name=trim(($from['first_name']??'').' '.($from['last_name']??''));
        if(!empty($from['username'])){$name.=' (@'.mb_substr($from['username'],0,40).')';}
        return ['text'=>(string)($message['text']??$message['caption']??'[media without caption]'),
            'author'=>mb_substr($name,0,120),'source'=>mb_substr((string)($message['chat']['title']??''),0,80)];
    }
    private function banReasonText(array $metadata,string $locale):string
    {
        return Localization::text('spam.ban_reason_'.($metadata['ban_reason']??'unavailable'),[],$locale,$this->settings->languages());
    }

    private function queueDebug(array $event,int $now):void
    {
        $metadata=json_decode($event['details_json'],true);$recipient=$this->repo->debugRecipient();
        if(!$recipient || $event['delete_state']!=='done'){return;}
        $locale=$this->settings->get($recipient)['locale'];
        $banned=!empty($metadata['ban_performed']);
        $evidence=$metadata['debug']??[];
        $header=Localization::text('spam.debug_notice',[
            'outcome'=>Localization::text($banned?'spam.debug_banned':'spam.debug_deleted',[],$locale,$this->settings->languages()),
            'bot'=>$this->botName,'source'=>$evidence['source']??'','chat'=>(string)$event['chat_id'],
            'author'=>$evidence['author']??'','user'=>(string)$event['user_id'],
            'method'=>$metadata['method']??$event['kind'],'reason'=>$this->banReasonText($metadata,$locale),
        ],$locale,$this->settings->languages())."\n";
        if(!empty($metadata['profile_evidence'])){
            $header.=Localization::text('spam.debug_profile_evidence',['evidence'=>$metadata['profile_evidence']],$locale,$this->settings->languages())."\n";
        }
        $text=(string)($evidence['text']??'[message text unavailable]');$parts=[];
        // A Unicode code point can take two of Telegram's UTF-16 code units.
        $partSize=max(1,min(1500,intdiv(8192-strlen(mb_convert_encoding($header,'UTF-16LE','UTF-8')),4)));
        for($i=0,$n=max(1,mb_strlen($text));$i<$n;$i+=$partSize){$parts[]=$header.mb_substr($text,$i,$partSize);}
        $key=hash('sha256',$event['event_key'].':debug');
        $notice=$this->repo->record((int)$event['chat_id'],(int)$event['message_id'],(int)$event['user_id'],$event['rule_id'],'debug_notice',$now,
            ['recipient'=>$recipient,'parts'=>$parts,'sent'=>0,'source_event'=>$event['event_key'],'allow_undo'=>$banned],$key);
        $this->sendDebug($notice,$now);
    }
    private function sendDebug(array $event,int $now):void
    {
        if($event['state']!=='pending' || (int)$event['retry_at']>$now){return;}
        $d=json_decode($event['details_json'],true);$key=$event['event_key'];
        if($this->repo->debugRecipient()!==($d['recipient']??null)){$this->repo->update($key,['state'=>'cancelled','result_code'=>'debug_disabled']);return;}
        for($i=$d['sent'];$i<count($d['parts']);$i++){
            $args=['chat_id'=>$d['recipient'],'text'=>$d['parts'][$i],'disable_web_page_preview'=>true];
            if($i===0 && !empty($d['allow_undo'])){
                $args['reply_markup']=json_encode(['inline_keyboard'=>[[[
                    'text'=>Localization::text('spam.undo_ban',[],$this->settings->get($d['recipient'])['locale'],$this->settings->languages()),
                    'callback_data'=>'sp|undo|'.base64_encode(hex2bin($key)),
                ]]]],JSON_THROW_ON_ERROR);
            }
            $response=$this->call('sendMessage',$args);
            if(empty($response['ok'])){$this->retry($event,$response,$now,'debug');return;}
            $d['sent']=$i+1;$this->repo->update($key,['details_json'=>json_encode($d,JSON_THROW_ON_ERROR)]);
        }
        $this->repo->update($key,['state'=>'done','ban_state'=>'skipped','delete_state'=>'skipped','result_code'=>'debug_sent']);
    }

    public function undoBan(string $noticeKey,int $recipient,int $actor):string
    {
        if($recipient<=0 || $actor!==$recipient){return 'settings.invalid_panel';}
        $notice=$this->repo->event($noticeKey);
        if(!$notice || $notice['kind']!=='debug_notice'){return 'settings.invalid_panel';}
        $chat=(int)$notice['chat_id'];
        return $this->repo->locked($chat,function()use($notice,$chat,$recipient,$actor){
            $payload=json_decode($notice['details_json'],true,32,JSON_THROW_ON_ERROR);
            if(($payload['recipient']??null)!==$recipient || $this->repo->debugRecipient()!==$recipient || empty($payload['allow_undo'])){
                return 'settings.invalid_panel';
            }
            $event=$this->repo->event($payload['source_event']);
            if(!$event || (int)$event['chat_id']!==$chat || $event['ban_state']!=='done'){return 'settings.invalid_panel';}
            $details=json_decode($event['details_json'],true,32,JSON_THROW_ON_ERROR);
            if(empty($details['ban_performed'])){return 'settings.invalid_panel';}
            if(!$this->authorized($chat,$actor)){return 'settings.need_admin';}
            if(!empty($details['ban_undone_at'])){return 'spam.ban_undone';}
            $result=$this->call('unbanChatMember',['chat_id'=>$chat,'user_id'=>(int)$event['user_id'],'only_if_banned'=>true]);
            if(empty($result['ok'])){return 'spam.undo_failed';}
            $details['ban_undone_at']=time();
            $details['ban_undone_by']=$actor;
            $this->repo->update($event['event_key'],['details_json'=>json_encode($details,JSON_THROW_ON_ERROR)]);
            return 'spam.ban_undone';
        });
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
        $now??=time();$deadline=microtime(true)+20;
        foreach($this->repo->pending($chat,$now) as $event){
            if(microtime(true)>$deadline){break;}
            if($event['kind']==='profile_check'){$this->resolveProfile($event['event_key'],$now);continue;}
            if($event['kind']==='semantic'){$this->resolveSemantic($event['event_key'],$now);continue;}
            $this->repo->locked($chat,function()use($event,$now){
                $current=$this->repo->event($event['event_key']);if(!$current){return;}$this->apply($current,$now);
                if($current['kind']==='manual'){$finished=$this->repo->event($current['event_key']);if($finished['state']==='done'){$this->queueDuplicates($finished,$now);}}
            });
        }
        $this->repo->locked($chat,fn()=> $this->repo->prune($chat,$now));
    }
}
