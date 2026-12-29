<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Private, instance-scoped deletion queue; survives web/CLI process restarts. */
final class MessageCleanup
{
    private \Closure $api;
    public function __construct(private string $directory,callable $api,private ?string $botName=null)
    {
        $this->api=\Closure::fromCallable($api);
        if(!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)){
            throw new \RuntimeException('Message cleanup storage unavailable');
        }
    }
    private function locked(callable $fn): mixed
    {
        $lock=fopen($this->directory.'/.lock','c');
        if(!$lock || !flock($lock,LOCK_EX)){throw new \RuntimeException('Message cleanup lock unavailable');}
        try{return $fn();}finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    private function write(string $file,array $task): void
    {
        $tmp=$file.'.'.bin2hex(random_bytes(8)).'.tmp';
        try{
            if(file_put_contents($tmp,json_encode($task,JSON_THROW_ON_ERROR))===false || !chmod($tmp,0600)
                || !rename($tmp,$file)){throw new \RuntimeException('Message cleanup persistence failed');}
        }finally{if(is_file($tmp)){unlink($tmp);}}
    }
    public function schedule(int $chat,int $message,int $due): void
    {
        if($chat===0 || $message<=0 || $due<=0){throw new \InvalidArgumentException('Invalid cleanup destination');}
        $this->locked(function()use($chat,$message,$due){
            $file=$this->directory.'/'.hash('sha256',($this->botName??'').':'.$chat.':'.$message).'.json';
            if(!is_file($file) && !is_file($file.'.failed')){
                $this->write($file,['bot_name'=>$this->botName,'chat'=>$chat,'message'=>$message,'due'=>$due,'attempts'=>0]);
            }
        });
    }
    public function tick(?int $now=null): int
    {
        $now??=time();
        return $this->locked(function()use($now){$done=0;$count=0;
            foreach(glob($this->directory.'/*.json')?:[] as $file){
                $task=json_decode(file_get_contents($file),true,16,JSON_THROW_ON_ERROR);
                if($this->botName!==null&&($task['bot_name']??null)!==$this->botName)continue;
                if($task['due']>$now){continue;}
                if(++$count>20){break;}
                try{$r=($this->api)('deleteMessage',['chat_id'=>$task['chat'],'message_id'=>$task['message']]);}
                catch(\Throwable){$r=['ok'=>false,'error_code'=>0];}
                $missing=(int)($r['error_code']??0)===400 && stripos($r['description']??'','message to delete not found')!==false;
                if(!empty($r['ok']) || $missing){unlink($file);$done++;continue;}
                $task['attempts']++;$task['code']=(int)($r['error_code']??0);
                $task['due']=$now+max(min(300,5*2**min(6,$task['attempts']-1)),(int)($r['parameters']['retry_after']??0));
                $this->write($file,$task);
                if($task['attempts']>=12){rename($file,$file.'.failed');}
            }
            return $done;
        });
    }
    public function nextDue(): ?int
    {
        $due=null;
        foreach(glob($this->directory.'/*.json')?:[] as $file){
            $raw=@file_get_contents($file);if($raw===false){continue;}
            $task=json_decode($raw,true);if($this->botName!==null&&($task['bot_name']??null)!==$this->botName)continue;if(isset($task['due'])){$due=$due===null?(int)$task['due']:min($due,(int)$task['due']);}
        }
        return $due;
    }
    public static function configured(array $config): self
    {
        return new self(RuntimeConfig::path('data',dirname(__DIR__).'/data').'/message-cleanup',
            new BotGuardApi(rtrim($config['botApiHost']??'http://127.0.0.1:8081','/').'/bot'.$config['botApiToken']),RuntimeConfig::botName($config));
    }
    public static function wake(): void
    {
        $log=RuntimeConfig::path('logs',dirname(__DIR__).'/logs').'/message-cleanup-worker.log';
        if(!is_file($log)){touch($log);chmod($log,0600);}
        $config=RuntimeConfig::configFile();$selected=RuntimeConfig::load();$id=(string)getenv('BOT_ID');
        $command=($id!==''?'env -u BOT_CONFIG_FILE BOT_ID='.escapeshellarg($id).' BOT_PLATFORM_CONFIG_FILE=':'env -u BOT_ID BOT_CONFIG_FILE=').escapeshellarg($config).' '.escapeshellarg(PHP_BINDIR.'/php').' '
            .escapeshellarg(dirname(__DIR__).'/cli_message_cleanup.php').' --wait >> '.escapeshellarg($log).' 2>&1 < /dev/null &';
        exec($command);
    }
}
