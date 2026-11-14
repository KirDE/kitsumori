<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** One config, one database namespace, one scheduler for every configured identity. */
final class SharedPlatform
{
    private string $table;private string $state;private \Closure $api;
    public function __construct(private array $platform,private \PDO $db,?callable $api=null)
    {
        $prefix=$platform['shared']['dbPrefix'];if(!preg_match('/^[A-Za-z0-9_]*$/D',$prefix))throw new \InvalidArgumentException('Invalid common prefix');
        $this->table='`'.$prefix.'bot_platform_jobs`';$this->state='`'.$prefix.'bot_state`';
        $this->api=$api===null?static function(array $config,string $method,array $params):array{
            return (new BotGuardApi(rtrim($config['botApiHost']??PlatformConfig::DEFAULT_BOT_API_HOST,'/').'/bot'.$config['botApiToken']))($method,$params);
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
            $c=PlatformConfig::forBot($this->platform,$id);$name=RuntimeConfig::botName($c);
            if(($c['runtimeSettingsSource']??null)==='database'){
                $repo=new RuntimePolicyRepository($this->db,$c['dbPrefix'],$name);
                if($repo->get(0)===null){
                    $initial=$c['initialRuntimePolicy']??self::initialPolicy($c);$repo->write(0,$initial,0,0);
                }
            }
            $params=['url'=>$this->platform['deployment']['webhookUrl'],'secret_token'=>$c['webhookSecret'],'drop_pending_updates'=>false,
                'allowed_updates'=>$c['allowedUpdates']??['message','edited_message','channel_post','edited_channel_post','inline_query','chosen_inline_result','callback_query','my_chat_member','chat_member','chat_join_request','message_reaction']];
            $fingerprint=hash('sha256',json_encode($params,JSON_THROW_ON_ERROR));$info=($this->api)($c,'getWebhookInfo',[]);
            if(empty($info['ok']))throw new \RuntimeException('Webhook inspection failed');
            $changed=$this->marker($name,'platform_webhook_fingerprint')!==$fingerprint||($info['result']['url']??null)!==$params['url'];
            if($changed){
                $reply=($this->api)($c,'setWebhook',$params);if(empty($reply['ok']))throw new \RuntimeException('Webhook registration failed');
                $after=($this->api)($c,'getWebhookInfo',[]);if(empty($after['ok'])||($after['result']['url']??null)!==$params['url'])throw new \RuntimeException('Webhook registration not confirmed');
                $this->remember($name,'platform_webhook_fingerprint',$fingerprint);
            }
            $out[$id]=['changed'=>$changed,'url'=>$params['url']];
        }
        return $out;
    }
    public static function initialPolicy(array $c):array
    {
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
        $now??=time();$count=0;
        foreach($this->platform['bots'] as $id=>$record){$c=PlatformConfig::forBot($this->platform,$id);$name=RuntimeConfig::botName($c);
            foreach(array_replace($this->platform['shared']['jobs']??[],$record['jobs']??[]) as $key=>$job){
                if($job===false)continue;
                if(!preg_match('/^[a-z0-9_-]+$/D',(string)$key)||!preg_match('/^cli_[a-z0-9_]+\.php$/D',$job['script']??'')||!is_array($job['args']??[]))throw new \InvalidArgumentException('Invalid configured job');
                $time=(new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone($job['timezone']??$c['timezone']??'UTC'));
                if(!self::scheduled($job['schedule'],$time))continue;$slot=intdiv($now,60);
                $exists=$this->query('SELECT state FROM '.$this->table.' WHERE bot_name=? AND job_key=? AND slot=?',[$name,$key,$slot])->fetchColumn();if($exists!==false)continue;
                $this->query('INSERT INTO '.$this->table.' (bot_name,job_key,slot,script,args_json) VALUES (?,?,?,?,?)',[$name,$key,$slot,$job['script'],json_encode($job['args']??[],JSON_THROW_ON_ERROR)]);$count++;
            }
        }
        return $count;
    }
    public function work(callable $execute,?int $now=null):array
    {
        // The caller holds the one shared worker mutex. A running row is then an interrupted prior worker.
        $this->query("UPDATE ".$this->table." SET state='pending' WHERE state='running'");$now??=time();$out=[];
        $names=[];foreach(array_keys($this->platform['bots']) as $id){$c=PlatformConfig::forBot($this->platform,$id);$names[RuntimeConfig::botName($c)]=$id;}
        $rows=$this->query("SELECT * FROM ".$this->table." WHERE state='pending' AND retry_at<=? ORDER BY slot,bot_name,job_key",[$now])->fetchAll(\PDO::FETCH_ASSOC);
        foreach($rows as $row){
            $key=[$row['bot_name'],$row['job_key'],$row['slot']];
            if(!isset($names[$row['bot_name']])){$this->query("UPDATE ".$this->table." SET state='cancelled' WHERE bot_name=? AND job_key=? AND slot=?",$key);continue;}
            $this->query("UPDATE ".$this->table." SET state='running',attempts=attempts+1 WHERE bot_name=? AND job_key=? AND slot=?",$key);
            try{$rc=$execute($names[$row['bot_name']],$row['script'],json_decode($row['args_json'],true,512,JSON_THROW_ON_ERROR));}catch(\Throwable){$rc=1;}
            $done=$rc===0;$this->query('UPDATE '.$this->table.' SET state=?,retry_at=?,finished_at=? WHERE bot_name=? AND job_key=? AND slot=?',array_merge([$done?'done':'pending',$done?0:$now+60,$done?$now:null],$key));
            $out[]=['bot'=>$names[$row['bot_name']],'job'=>$row['job_key'],'success'=>$done];
        }
        return $out;
    }
}
