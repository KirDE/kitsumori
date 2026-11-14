<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\{RuntimeConfig,MessageCleanup};
try{
    $config=RuntimeConfig::load();\kirde\KobametalBot\Helpers\PlatformGate::enter($config);$queue=MessageCleanup::configured($config);
    if(!in_array('--wait',$argv,true)){$queue->tick();exit;}
    $lock=fopen(RuntimeConfig::path('data',__DIR__.'/data').'/message-cleanup-runner-'.hash('sha256',RuntimeConfig::botName($config)).'.lock','c');
    if(!$lock || !flock($lock,LOCK_EX|LOCK_NB)){exit;}
    $deadline=microtime(true)+125;$remaining=null;
    try{
        do{
            $queue->tick();$remaining=$queue->nextDue();
            if($remaining===null || $remaining>time()+120){break;}
            // Only the detached product worker waits, never the webhook request.
            usleep(200000);
        }while(microtime(true)<$deadline);
    }finally{flock($lock,LOCK_UN);fclose($lock);}
    $remaining=$queue->nextDue();
    if($remaining!==null && $remaining<=time()+120){MessageCleanup::wake();}
    echo 'message_cleanup_completed_at='.gmdate('c').PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'message_cleanup_error='.$e::class.PHP_EOL);exit(1);}
