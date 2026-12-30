<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

use kirde\KobametalBot\TelegramApiClient;

/** One config, one database namespace, one scheduler for every configured identity. */
final class SharedPlatform
{
    /** A task may already have published part of its output. Never replay that slot. */
    public const EXIT_UNSAFE_TO_RETRY = 70;
    private const MAX_ATTEMPTS = 3;
    private const RETENTION_SECONDS = 7 * 86400;
    private const CATCH_UP_MINUTES = 60;
    private const WEBHOOK_RETRY_SECONDS = 900;
    private string $table;private string $state;private \Closure $api;
    public function __construct(private array $platform,private \PDO $db,?callable $api=null)
    {
        $prefix=$platform['shared']['dbPrefix'];if(!preg_match('/^[A-Za-z0-9_]*$/D',$prefix))throw new \InvalidArgumentException('Invalid common prefix');
        $this->table='`'.$prefix.'bot_platform_jobs`';$this->state='`'.$prefix.'bot_state`';
        $this->api=$api===null?static function(array $config,string $method,array $params):array{
            return (new TelegramApiClient($config))($method,$params);
        }:\Closure::fromCallable($api);
    }
    private function query(string $sql,array $params=[]):\PDOStatement{$q=$this->db->prepare($sql);$q->execute($params);return $q;}
    private function marker(string $bot,string $key):?string{$q=$this->query('SELECT value FROM '.$this->state.' WHERE bot_name=? AND state=?',[$bot,$key]);$v=$q->fetchColumn();return $v===false?null:(string)$v;}
    private function remember(string $bot,string $key,string $value):void{
        if($this->marker($bot,$key)===null)$this->query('INSERT INTO '.$this->state.' (bot_name,state,value) VALUES (?,?,?)',[$bot,$key,$value]);
        else $this->query('UPDATE '.$this->state.' SET value=? WHERE bot_name=? AND state=?',[$value,$bot,$key]);
    }
    public function reconcile():array
    {
        $out=[];
        foreach($this->platform['bots'] as $id=>$_){
            $stage='policy_initialization';
            try {
                $c=PlatformConfig::forBot($this->platform,(string)$id);
                $name=RuntimeConfig::botName($c);
                if(($c['runtimeSettingsSource']??null)==='database'){
                    self::seedPolicy(new RuntimePolicyRepository($this->db,$c['dbPrefix'],$name,$c),$c);
                }
                $stage='webhook_inspection';
                $plan=WebhookSubscription::plan($c,$this->db);
                $params=['url'=>$this->platform['deployment']['webhookUrl'],'secret_token'=>$c['webhookSecret'],'drop_pending_updates'=>false,
                    'allowed_updates'=>$plan['updates']];
                $fingerprint=hash('sha256',json_encode($params,JSON_THROW_ON_ERROR));
                // Upgrade an old order-sensitive fingerprint only after comparing
                // the observed webhook. Never re-register every bot on rollout.
                $legacy=array_replace($params,['allowed_updates'=>$c['allowedUpdates']??$plan['updates']]);
                $previous=hash('sha256',json_encode($legacy,JSON_THROW_ON_ERROR));
                $info=($this->api)($c,'getWebhookInfo',[]);
                $mismatch=WebhookSubscription::mismatch($info,$params['url'],$params['allowed_updates']);
                $recorded=$this->marker($name,'platform_webhook_fingerprint');
                $changed=!in_array($recorded,[$fingerprint,$previous],true)||$mismatch!==null;
                $deferred=$this->marker($name,'platform_webhook_retry');
                // Some servers keep omitting a non-default list. Report the failure
                // on every tick, but don't keep setting the same webhook every minute.
                if($mismatch==='allowed_updates' && $deferred!==null && str_starts_with($deferred,$fingerprint.':')
                    && (int)substr($deferred,strlen($fingerprint)+1)>time()){
                    $out[$id]=['error'=>'webhook_confirmation'];
                    continue;
                }
                if($changed){
                    $stage='webhook_registration';
                    // A transport failure may still rotate a secret. The old
                    // fingerprint must not be trusted after a config rollback.
                    if($recorded!==null)$this->query('DELETE FROM '.$this->state.' WHERE bot_name=? AND state=?',[$name,'platform_webhook_fingerprint']);
                    $reply=($this->api)($c,'setWebhook',$params);
                    if(($reply['ok']??false)!==true || ($reply['result']??true)!==true)throw new \RuntimeException('Webhook registration failed');
                    $stage='webhook_confirmation';
                    $after=($this->api)($c,'getWebhookInfo',[]);
                    $remaining=WebhookSubscription::mismatch($after,$params['url'],$params['allowed_updates']);
                    if($remaining==='allowed_updates'){
                        $this->remember($name,'platform_webhook_retry',$fingerprint.':'.(time()+self::WEBHOOK_RETRY_SECONDS));
                    }
                    if($remaining!==null)throw new \RuntimeException('Webhook registration not confirmed');
                }
                if($changed||$recorded!==$fingerprint){
                    $this->remember($name,'platform_webhook_fingerprint',$fingerprint);
                }
                if($deferred!==null)$this->query('DELETE FROM '.$this->state.' WHERE bot_name=? AND state=?',[$name,'platform_webhook_retry']);
                $out[$id]=['changed'=>$changed,'url'=>$params['url']];
                if ($plan['missing']) $out[$id]['excluded_handlers']=$plan['missing'];
            } catch (\Throwable) {
                // A transport exception can include a URL containing the token.
                $out[$id]=['error'=>$stage];
            }
        }
        return $out;
    }
    public static function seedPolicy(RuntimePolicyRepository $repo,array $config):void
    {
        if($repo->get(0)===null){
            $repo->write(0,$config['initialRuntimePolicy']??self::initialPolicy($config),0,0);
        }
    }
    public static function initialPolicy(array $c):array
    {
        require_once __DIR__.'/ChatAiPolicy.php';
        $profile=BotProfile::resolve($c);$ai=ChatAiPolicy::resolve($c,-1);unset($ai['active']);
        return ['modules'=>$profile['modules'],'features'=>array_replace(ChatSettings::defaults(0,ChatSettings::superAdmins($c)),$profile['features']),
            'ai'=>$ai,'activation_required'=>$profile['activation_required']];
    }
    public static function scheduled(string $expression,\DateTimeImmutable $time):bool
    {
        $parts=preg_split('/\s+/',trim($expression));if(count($parts)!==5)throw new \InvalidArgumentException('Five-field cron expression required');
        $values=[(int)$time->format('i'),(int)$time->format('G'),(int)$time->format('j'),(int)$time->format('n'),(int)$time->format('w')];$min=[0,0,1,1,0];$max=[59,23,31,12,7];$matches=[];
        foreach($parts as $i=>$field){$hit=false;foreach(explode(',',$field) as $piece){
            if(!preg_match('/^(\*|\d+(?:-\d+)?)(?:\/(\d+))?$/D',$piece,$m))throw new \InvalidArgumentException('Invalid schedule');
            $step=isset($m[2])?(int)$m[2]:1;if($step<1)throw new \InvalidArgumentException('Invalid schedule step');
            if($m[1]==='*'){$lo=$min[$i];$hi=$max[$i];}else{$range=explode('-',$m[1]);$lo=(int)$range[0];$hi=(int)($range[1]??$range[0]);}
            if($lo<$min[$i]||$hi>$max[$i]||$hi<$lo)throw new \InvalidArgumentException('Schedule outside field bounds');
            $v=$values[$i];if($i===4&&$v===0&&$lo>0&&$hi===7)$v=7;
            if($v>=$lo&&$v<=$hi&&($v-$lo)%$step===0)$hit=true;
        }$matches[$i]=$hit;}
        $day=($parts[2]!=='*'&&$parts[4]!=='*')?($matches[2]||$matches[4]):($matches[2]&&$matches[4]);
        return $matches[0]&&$matches[1]&&$day&&$matches[3];
    }
    public function enqueue(?int $now=null):int
    {
        $now ??= time();
        $slot = intdiv($now, 60);
        $count = 0;
        foreach ($this->platform['bots'] as $id=>$record) {
            $id = (string)$id;
            $config = PlatformConfig::forBot($this->platform, $id);
            $name = RuntimeConfig::botName($config);
            $last = $this->marker($name, 'platform_schedule_slot');
            // New identities start now. Never replay a deployment's past jobs for them.
            $first = $last === null ? $slot : max((int)$last + 1, $slot - self::CATCH_UP_MINUTES);
            if ($first > $slot) continue;

            foreach (array_replace($this->platform['shared']['jobs']??[], $record['jobs']??[]) as $key=>$job) {
                if ($job === false) continue;
                if (!preg_match('/^[a-z0-9_-]+$/D',(string)$key) || !preg_match('/^cli_[a-z0-9_]+\.php$/D',$job['script']??'') || !is_array($job['args']??[])) {
                    throw new \InvalidArgumentException('Invalid configured job');
                }
                $timezone = new \DateTimeZone($job['timezone']??$config['timezone']??'UTC');
                // Work backwards: only the newest match can remain pending.
                for ($candidate=$slot; $candidate >= $first; --$candidate) {
                    $time = (new \DateTimeImmutable('@'.($candidate*60)))->setTimezone($timezone);
                    if (!self::scheduled($job['schedule'], $time)) continue;
                    if ($this->queueLatest($name, (string)$key, $candidate, $job, $now)) ++$count;
                    break;
                }
            }
            // A crash before this write rechecks slots safely using the queue's primary key.
            $this->remember($name, 'platform_schedule_slot', (string)$slot);
        }
        return $count;
    }

    /** Both the tick and the worker hold this row lock when transferring retry state. */
    private function latest(string $name, string $key): array|false
    {
        $lock = $this->db->getAttribute(\PDO::ATTR_DRIVER_NAME)==='mysql' ? ' FOR UPDATE' : '';
        return $this->query("SELECT * FROM {$this->table} WHERE bot_name=? AND job_key=? ORDER BY slot DESC LIMIT 1".$lock,
            [$name,$key])->fetch(\PDO::FETCH_ASSOC);
    }

    private function atomic(callable $change): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $change();
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function queueLatest(string $name, string $key, int $slot, array $job, int $now): bool
    {
        return $this->atomic(function () use ($name,$key,$slot,$job,$now): bool {
            $last = $this->latest($name, $key);
            if ($last && $last['slot'] >= $slot) return false;

            // A fresh minute must not reset a failing every-minute job's backoff.
            $args = json_encode($job['args']??[], JSON_THROW_ON_ERROR);
            $carry = $last && $last['state']==='pending' && $last['script']===$job['script'] && $last['args_json']===$args;
            $this->cancelOlder($name, $key, $slot, $now);
            $this->query("INSERT INTO {$this->table} (bot_name,job_key,slot,script,args_json,attempts,retry_at) VALUES (?,?,?,?,?,?,?)",
                [$name,$key,$slot,$job['script'],$args,$carry?$last['attempts']:0,$carry?$last['retry_at']:0]);
            return true;
        });
    }

    private function cancelOlder(string $name, string $key, int $slot, int $now): void
    {
        $this->query("UPDATE {$this->table} SET state='cancelled',finished_at=?,retry_at=0
            WHERE bot_name=? AND job_key=? AND slot<? AND state='pending'", [$now,$name,$key,$slot]);
    }

    private function alertFailure(string $id, array $row): void
    {
        $text = sprintf('Platform job failed: bot=%s job=%s slot=%d attempts=%d', $id, $row['job_key'], $row['slot'], $row['attempts']);
        error_log($text);
        $config = PlatformConfig::forBot($this->platform, $id);
        if (empty($config['developerNoticeRecipient'])) return;
        try {
            $response = ($this->api)($config, 'sendMessage', ['chat_id'=>(int)$config['developerNoticeRecipient'], 'text'=>$text]);
            if (!empty($response['ok'])) return;
        } catch (\Throwable) {
            // A rejected token can also prevent delivery of the operator notice.
        }
        error_log('Platform job failure notice undelivered for bot='.$id);
    }

    private function setState(array $row, string $state, int $now, int $retry=0): bool
    {
        $updated = $this->query("UPDATE {$this->table} SET state=?,retry_at=?,finished_at=?
            WHERE bot_name=? AND job_key=? AND slot=? AND state=?",
            [$state,$retry,$state==='pending'?null:$now,$row['bot_name'],$row['job_key'],$row['slot'],$row['state']]);
        return $updated->rowCount()===1;
    }

    private function retry(array $row, int $now): string
    {
        return $this->atomic(function () use ($row,$now): string {
            $retry = $now + 60 * (2 ** max(0,(int)$row['attempts']-1));
            $last = $this->latest($row['bot_name'], $row['job_key']);
            if ($last['slot'] > $row['slot']) {
                // A tick can enqueue the next minute while this process runs.
                // Keep its newer slot, but carry the failed attempt and delay.
                if ($last['state']==='pending' && $last['script']===$row['script'] && $last['args_json']===$row['args_json']) {
                    $this->query("UPDATE {$this->table} SET attempts=?,retry_at=? WHERE bot_name=? AND job_key=? AND slot=?",
                        [$row['attempts'],$retry,$last['bot_name'],$last['job_key'],$last['slot']]);
                }
                $this->setState($row,'cancelled',$now);
                return 'cancelled';
            }
            $this->setState($row,'pending',$now,$retry);
            return 'pending';
        });
    }

    public function work(callable $execute,?int $now=null):array
    {
        $start = $now ?? time();
        $cutoff = $start - self::RETENTION_SECONDS;
        $this->query("DELETE FROM {$this->table} WHERE state IN ('done','failed','cancelled')
            AND (finished_at<? OR (finished_at IS NULL AND slot<?))", [$cutoff,intdiv($cutoff,60)]);
        // Compact pre-upgrade backlogs before reading the runnable rows.
        $duplicates = $this->query("SELECT bot_name,job_key,MAX(slot) AS slot FROM {$this->table}
            WHERE state='pending' GROUP BY bot_name,job_key HAVING COUNT(*)>1")->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($duplicates as $row) {
            $this->cancelOlder($row['bot_name'], $row['job_key'], (int)$row['slot'], $start);
        }

        $names = [];
        foreach (array_keys($this->platform['bots']) as $id) {
            $names[RuntimeConfig::botName(PlatformConfig::forBot($this->platform,(string)$id))] = (string)$id;
        }
        $out = [];
        $rows = $this->query("SELECT * FROM {$this->table} WHERE state='running'
            OR (state='pending' AND (retry_at<=? OR attempts>=?)) ORDER BY slot,bot_name,job_key",
            [$start,self::MAX_ATTEMPTS])->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $id = $names[$row['bot_name']]??null;
            if ($id === null) {
                $this->setState($row,'cancelled',$start);
                continue;
            }

            // The caller holds the worker mutex. Any running row is therefore
            // an interrupted prior attempt which already consumed its budget.
            $rc = 1;
            if ($row['state']==='pending' && $row['attempts'] < self::MAX_ATTEMPTS) {
                $claim = $this->query("UPDATE {$this->table} SET state='running',attempts=attempts+1
                    WHERE bot_name=? AND job_key=? AND slot=? AND state='pending' AND retry_at<=?",
                    [$row['bot_name'],$row['job_key'],$row['slot'],$start]);
                if ($claim->rowCount()!==1) continue; // superseded or delayed since the SELECT
                ++$row['attempts'];
                $row['state'] = 'running';
                try {
                    $rc = $execute($id,$row['script'],json_decode($row['args_json'],true,512,JSON_THROW_ON_ERROR));
                } catch (\Throwable) {
                    $rc = 1;
                }
            }

            if ($rc===0 || $rc===self::EXIT_UNSAFE_TO_RETRY || $row['attempts']>=self::MAX_ATTEMPTS) {
                $state = $rc===0 ? 'done' : 'failed';
                if (!$this->setState($row,$state,$now??time())) continue;
                if ($state==='failed') $this->alertFailure($id, $row);
            } else {
                $state = $this->retry($row,$now??time());
            }
            $out[] = ['bot'=>$id,'job'=>$row['job_key'],'success'=>$rc===0,'state'=>$state,'attempts'=>(int)$row['attempts']];
        }
        return $out;
    }
}
