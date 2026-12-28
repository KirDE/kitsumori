<?php

declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

use PDO;

require_once __DIR__ . '/BotGuardRepository.php';

final class SpamRepository
{
    public function __construct(private PDO $pdo, private string $prefix, private string $botName)
    {
        if (!preg_match('/^[A-Za-z0-9_]*$/D',$prefix)) { throw new \InvalidArgumentException('Invalid database prefix'); }
        $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    }
    private function table(string $name): string { return '`'.$this->prefix.$name.'`'; }
    private function query(string $sql,array $args=[]): \PDOStatement { $s=$this->pdo->prepare($sql);$s->execute($args);return $s; }
    public function locked(int $chatId,callable $fn): mixed
    {
        return (new BotGuardRepository($this->pdo,$this->prefix,$this->botName))->locked($chatId,$fn,false);
    }
    public function atomic(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try { $result=$fn();$this->pdo->commit();return $result; }
        catch (\Throwable $e) { if($this->pdo->inTransaction()){$this->pdo->rollBack();}throw $e; }
    }
    public function observe(int $user,int $now): void
    {
        if ($user<=0) { return; }
        $suffix=$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?' ON CONFLICT DO NOTHING':' ON DUPLICATE KEY UPDATE seen_at=seen_at';
        $this->query('INSERT INTO '.$this->table('bot_spam_first_seen').' (bot_name,user_id,seen_at) VALUES (?,?,?)'.$suffix,
            [$this->botName,$user,$now]);
    }
    /** Global acquaintance with this bot, not group membership or Telegram account age. */
    public function knownSince(int $user): ?int
    {
        $seen=$this->query('SELECT seen_at FROM '.$this->table('bot_spam_first_seen').' WHERE bot_name=? AND user_id=?',[$this->botName,$user])->fetchColumn();
        $mysql=$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite';
        $date=$mysql?'UNIX_TIMESTAMP(reg_date)':"CAST(strftime('%s',reg_date) AS INTEGER)";
        $registered=$this->query('SELECT MIN('.$date.') FROM '.$this->table('bot_users').' WHERE bot_name=? AND user_id=?',[$this->botName,$user])->fetchColumn();
        $times=array_filter([$seen,$registered],fn($v)=>$v!==false && $v!==null && (int)$v>0);
        return $times ? min(array_map('intval',$times)) : null;
    }

    /** Private debug destination is database-owned, never hardcoded into the engine. */
    public function debugRecipient():int
    {
        try{$raw=$this->query('SELECT config_json FROM '.$this->table('bot_runtime_settings').' WHERE bot_name=? AND chat_id=0',[$this->botName])->fetchColumn();}
        catch(\PDOException){return 0;}
        $value=$raw?json_decode($raw,true):[];$id=$value['spam_debug_recipient']??0;
        return is_int($id) && $id>0?$id:0;
    }

    public function semanticEligible(int $user,int $now,int $chat,int $message):bool
    {
        return $this->newcomerReason($user,$now,$chat,$message)!==null;
    }

    /** Return the first qualifying condition shared by AI checks and bans. */
    public function newcomerReason(int $user,int $now,int $chat,int $message):?string
    {
        $known=$this->knownSince($user);
        if($known!==null && $known<=$now && $now-$known<86400){return 'recent_acquaintance';}
        $rows=$this->query('SELECT chat_id,message_id FROM '.$this->table('bot_messages').
            " WHERE bot_name=? AND user_id=? AND type IN ('text','rich_message','photo','animation','video','audio','voice','video_note','sticker','document','location','contact','poll','dice') LIMIT 20",
            [$this->botName,$user])->fetchAll(PDO::FETCH_ASSOC);
        // Include the incoming message, which is normally scanned before archival.
        $current=false;foreach($rows as $row){if((int)$row['chat_id']===$chat && (int)$row['message_id']===$message){$current=true;break;}}
        return count($rows)+($current?0:1)<20?'few_messages':null;
    }

    /** Bounded same-author history only; never sweep another chat/bot or an entire user's history. */
    public function duplicateCandidates(int $chat,int $user,int $command,int $now):array
    {
        $date=$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite' ? "CAST(strftime('%s',m.date) AS INTEGER)" : 'UNIX_TIMESTAMP(m.date)';
        return $this->query('SELECT m.message_id,m.type,m.message FROM '.$this->table('bot_messages').' m'.
            " WHERE m.bot_name=? AND m.chat_id=? AND m.user_id=? AND m.message_id<? AND m.type IN ('text','rich_message') AND ".$date.'>=? AND '.$date.'<=? AND NOT EXISTS (SELECT 1 FROM '.$this->table('bot_message_edits').' e WHERE e.bot_name=m.bot_name AND e.chat_id=m.chat_id AND e.message_id=m.message_id) ORDER BY m.message_id DESC LIMIT 500',
            [$this->botName,$chat,$user,$command,$now-172800,$now+30])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function rules(int $chatId,bool $activeOnly=false,int $offset=0): array
    {
        $sql='SELECT * FROM '.$this->table('bot_spam_rules').' WHERE bot_name=? AND chat_id=?'.($activeOnly?' AND enabled=1':'').' ORDER BY created_at DESC,rule_id';
        if (!$activeOnly) { $sql.=' LIMIT 10 OFFSET '.max(0,$offset); }
        return $this->query($sql,[$this->botName,$chatId])->fetchAll(PDO::FETCH_ASSOC);
    }
    public function rule(int $chatId,string $id): ?array
    {
        return $this->query('SELECT * FROM '.$this->table('bot_spam_rules').' WHERE bot_name=? AND chat_id=? AND rule_id=?',[$this->botName,$chatId,$id])->fetch(PDO::FETCH_ASSOC)?:null;
    }
    public function countRules(int $chatId): int
    {
        return (int)$this->query('SELECT COUNT(*) FROM '.$this->table('bot_spam_rules').' WHERE bot_name=? AND chat_id=?',[$this->botName,$chatId])->fetchColumn();
    }
    public function learn(int $chatId,array $sample,int $actor,int $source,int $now): array
    {
        $old=$this->query('SELECT * FROM '.$this->table('bot_spam_rules').' WHERE bot_name=? AND chat_id=? AND sample_hash=?',[$this->botName,$chatId,$sample['hash']])->fetch(PDO::FETCH_ASSOC);
        if ($old) {
            // Re-training a pre-fix short sample must replace its stale usability flags
            // before setRule validates it. Keep identity/hash, and audit the refresh.
            $oldSample=json_decode($old['sample_json'],true,32,JSON_THROW_ON_ERROR);
            if (empty($oldSample['usable']) && $sample['usable']) {
                $this->query('UPDATE '.$this->table('bot_spam_rules').' SET sample_json=?,revision=revision+1 WHERE bot_name=? AND chat_id=? AND rule_id=?',
                    [json_encode($sample,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$this->botName,$chatId,$old['rule_id']]);
                $this->audit($chatId,$old['rule_id'],'refresh',$actor,$now);
                $old=$this->rule($chatId,$old['rule_id']);
            }
            if (!$old['enabled'] && $sample['usable'] && count($this->rules($chatId,true))<250) { $this->setRule($chatId,$old['rule_id'],true,$actor,(int)$old['revision'],$now); }
            return $this->rule($chatId,$old['rule_id']);
        }
        $enabled=$sample['usable'] && count($this->rules($chatId,true))<250;
        $id=bin2hex(random_bytes(8));
        $this->query('INSERT INTO '.$this->table('bot_spam_rules').' (bot_name,chat_id,rule_id,sample_hash,sample_json,enabled,created_by,created_at,source_message_id,active_since) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$this->botName,$chatId,$id,$sample['hash'],json_encode($sample,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),(int)$enabled,$actor,$now,$source,$now]);
        $this->audit($chatId,$id,'create',$actor,$now);
        return $this->rule($chatId,$id);
    }
    private function audit(int $chatId,string $id,string $action,int $actor,int $now): void
    {
        $this->query('INSERT INTO '.$this->table('bot_spam_rule_audit').' (audit_id,bot_name,chat_id,rule_id,action,actor_id,created_at) VALUES (?,?,?,?,?,?,?)',
            [bin2hex(random_bytes(16)),$this->botName,$chatId,$id,$action,$actor,$now]);
    }
    /** Call under the shared chat lock. No automatic unban is ever performed. */
    public function setRule(int $chatId,string $id,bool $enabled,int $actor,int $revision,int $now): bool
    {
        $rule=$this->rule($chatId,$id);
        if (!$rule || (int)$rule['revision']!==$revision) { return false; }
        $sample=json_decode($rule['sample_json'],true,32,JSON_THROW_ON_ERROR);
        if ($enabled && (empty($sample['usable']) || count($this->rules($chatId,true))>=250)) { return false; }
        $this->query('UPDATE '.$this->table('bot_spam_rules').' SET enabled=?,revision=revision+1,active_since=? WHERE bot_name=? AND chat_id=? AND rule_id=? AND revision=?',
            [(int)$enabled,$now,$this->botName,$chatId,$id,$revision]);
        if(!$enabled){$this->cancel($chatId,$id);}
        $this->audit($chatId,$id,$enabled?'enable':'disable',$actor,$now);return true;
    }
    public function recentProfileCheck(int $chat,int $user,int $since):bool
    {
        return (bool)$this->query('SELECT 1 FROM '.$this->table('bot_moderation_events')." WHERE bot_name=? AND chat_id=? AND user_id=? AND kind IN ('profile_check','profile') AND event_at>=? LIMIT 1",[$this->botName,$chat,$user,$since])->fetchColumn();
    }
    /** A successful undo is the durable correction, including across worker restarts. */
    public function profileCorrection(int $chat, int $user): ?array
    {
        $details = $this->query('SELECT details_json FROM '.$this->table('bot_moderation_events')."
            WHERE bot_name=? AND chat_id=? AND user_id=? AND kind='profile' AND ban_state='done'
              AND JSON_EXTRACT(details_json, '$.ban_undone_at') IS NOT NULL
            ORDER BY event_at DESC, message_id DESC LIMIT 1", [$this->botName, $chat, $user])->fetchColumn();
        return $details === false ? null : json_decode($details, true, 32, JSON_THROW_ON_ERROR);
    }
    public function event(string $key): ?array
    {
        return $this->query('SELECT * FROM '.$this->table('bot_moderation_events').' WHERE event_key=? AND bot_name=?',[$key,$this->botName])->fetch(PDO::FETCH_ASSOC)?:null;
    }
    public function record(int $chatId,int $messageId,int $user,string $rule,string $kind,int $at,array $details,string $key): array
    {
        $suffix=$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?' ON CONFLICT DO NOTHING':' ON DUPLICATE KEY UPDATE event_key=event_key';
        $this->query('INSERT INTO '.$this->table('bot_moderation_events').' (event_key,bot_name,chat_id,message_id,user_id,rule_id,kind,event_at,details_json) VALUES (?,?,?,?,?,?,?,?,?)'.$suffix,
            [$key,$this->botName,$chatId,$messageId,$user,$rule,$kind,$at,json_encode($details,JSON_THROW_ON_ERROR)]);
        return $this->event($key);
    }
    public function update(string $key,array $changes): void
    {
        $allowed=['ban_state','delete_state','state','attempts','retry_at','result_code','kind','rule_id','details_json'];$set=[];$values=[];
        foreach($changes as $field=>$value){if(!in_array($field,$allowed,true)){throw new \InvalidArgumentException('Invalid event column');}$set[]=$field.'=?';$values[]=$value;}
        $values[]=$key;$values[]=$this->botName;
        $this->query('UPDATE '.$this->table('bot_moderation_events').' SET '.implode(',',$set).' WHERE event_key=? AND bot_name=?',$values);
    }
    public function pending(int $chatId,int $now): array
    {
        return $this->query('SELECT * FROM '.$this->table('bot_moderation_events')." WHERE bot_name=? AND chat_id=? AND state='pending' AND retry_at<=? ORDER BY event_at LIMIT 30",[$this->botName,$chatId,$now])->fetchAll(PDO::FETCH_ASSOC);
    }
    public function chats(): array
    {
        return array_map('intval',$this->query('SELECT DISTINCT chat_id FROM '.$this->table('bot_moderation_events')." WHERE bot_name=? AND state='pending' UNION SELECT chat_id FROM ".$this->table('bot_spam_rules')." WHERE bot_name=? AND enabled=1",[$this->botName,$this->botName])->fetchAll(PDO::FETCH_COLUMN));
    }
    public function cancel(int $chatId,?string $rule=null,bool $similarOnly=false): void
    {
        $sql='UPDATE '.$this->table('bot_moderation_events')." SET state='cancelled',result_code='disabled' WHERE bot_name=? AND chat_id=? AND state='pending' AND kind!='debug_notice'";
        $args=[$this->botName,$chatId];if($rule!==null){$sql.=' AND rule_id=?';$args[]=$rule;}
        if($similarOnly){$sql.=" AND kind IN ('similar','semantic')";}$this->query($sql,$args);
    }
    /** Preserve newest Telegram version; a corrected message cancels old pending effects. */
    public function see(int $chatId,int $messageId,int $at,int $updateId,string $hash,int $now): bool
    {
        $old=$this->query('SELECT * FROM '.$this->table('bot_spam_seen').' WHERE bot_name=? AND chat_id=? AND message_id=?',[$this->botName,$chatId,$messageId])->fetch(PDO::FETCH_ASSOC);
        if($old && ([(int)$old['event_at'],(int)$old['update_id']]>[$at,$updateId])){return false;}
        if($old){$this->query('UPDATE '.$this->table('bot_spam_seen').' SET event_at=?,update_id=?,sample_hash=?,seen_at=? WHERE bot_name=? AND chat_id=? AND message_id=?',[$at,$updateId,$hash,$now,$this->botName,$chatId,$messageId]);}
        else{$this->query('INSERT INTO '.$this->table('bot_spam_seen').' (bot_name,chat_id,message_id,event_at,update_id,sample_hash,seen_at) VALUES (?,?,?,?,?,?,?)',[$this->botName,$chatId,$messageId,$at,$updateId,$hash,$now]);}
        if($old && $old['sample_hash']!==$hash){
            $this->query('UPDATE '.$this->table('bot_moderation_events')." SET state='cancelled',result_code='message_changed' WHERE bot_name=? AND chat_id=? AND message_id=? AND state='pending' AND kind NOT IN ('manual','debug_notice')",[$this->botName,$chatId,$messageId]);
        }
        return true;
    }
    public function stats(int $chatId,string $id): array
    {
        return $this->query('SELECT state,COUNT(*) AS total FROM '.$this->table('bot_moderation_events')." WHERE bot_name=? AND chat_id=? AND rule_id=? AND kind NOT IN ('unspam','debug_notice') GROUP BY state",[$this->botName,$chatId,$id])->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    public function prune(int $chatId,int $now): void
    {
        $this->query('DELETE FROM '.$this->table('bot_spam_seen').' WHERE bot_name=? AND chat_id=? AND seen_at<?',[$this->botName,$chatId,$now-604800]);
    }
}
