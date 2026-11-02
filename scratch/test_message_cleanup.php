<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\MessageCleanup;
$root=sys_get_temp_dir().'/message-cleanup-'.bin2hex(random_bytes(8));mkdir($root,0700);$checks=0;
function cleanupCheck(bool $ok,string $label): void {global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
try{
 $calls=[];$api=function($method,$args)use(&$calls){$calls[]=[$method,$args];return ['ok'=>true];};
 $queue=new MessageCleanup($root.'/one',$api);
 $queue->schedule(-100,50,1030);$queue->schedule(-100,50,1000);
 cleanupCheck($queue->nextDue()===1030,'duplicate enqueue cannot shorten original deadline');
 cleanupCheck($queue->tick(1029)===0 && !$calls,'confirmation remains visible for the full30seconds');
 $again=new MessageCleanup($root.'/one',$api);
 cleanupCheck($again->tick(1030)===1 && count($calls)===1 && $calls[0][1]===['chat_id'=>-100,'message_id'=>50],'new process deletes exact message when deadline arrives');
 cleanupCheck($again->tick(1031)===0 && count($calls)===1,'completed job not replayed');
 $queue->schedule(-100,60,1040);$other=new MessageCleanup($root.'/two',$api);
 cleanupCheck($other->nextDue()===null && $other->tick(1040)===0,'bot instances cannot consume each others tasks');
 $file=(glob($root.'/one/*.json')?:[])[0];cleanupCheck((fileperms($file)&0777)===0600,'persisted message identifiers are private');
 $attempts=0;$rate=new MessageCleanup($root.'/rate',function()use(&$attempts){$attempts++;return $attempts===1?['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>60]]:['ok'=>true];});
 $rate->schedule(-100,70,1000);cleanupCheck($rate->tick(1000)===0 && $rate->nextDue()===1060,'rate-limit retry_after is preserved');
 cleanupCheck($rate->tick(1059)===0 && $attempts===1,'no early rate-limit retry');
 cleanupCheck($rate->tick(1060)===1 && $attempts===2,'failed cleanup survives until retry');
 $gone=new MessageCleanup($root.'/gone',fn()=>['ok'=>false,'error_code'=>400,'description'=>'Bad Request: message to delete not found']);
 $gone->schedule(-100,80,1000);cleanupCheck($gone->tick(1000)===1 && $gone->nextDue()===null,'already deleted message is an idempotent success');
 $lost=new MessageCleanup($root.'/lost',fn()=>['ok'=>false,'error_code'=>403]);$lost->schedule(-100,90,1000);
 for($i=0;$i<12;$i++){$lost->tick($lost->nextDue());}
 cleanupCheck($lost->nextDue()===null && count(glob($root.'/lost/*.failed'))===1,'permanent failure is bounded and retained for diagnosis');
 $private=new MessageCleanup($root.'/private',$api);$private->schedule(100,120,1120);
 cleanupCheck($private->tick(1119)===0 && $private->tick(1120)===1,'own settings panel may expire after120seconds in a private chat');
 foreach([[0,1,1000],[-100,0,1000],[-100,1,0]] as $bad){$rejected=false;try{$queue->schedule(...$bad);}catch(InvalidArgumentException){$rejected=true;}cleanupCheck($rejected,'invalid cleanup destinations rejected');}
 echo 'message_cleanup_checks='.$checks.' passed'.PHP_EOL;
}finally{
 $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($it as $file){$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());}rmdir($root);
}
