<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/Bot.php';
require_once dirname(__DIR__).'/Helpers/MessageCleanup.php';
use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\MessageCleanup;
final class DelayedCleanupBot extends Bot {
 public array $scheduled=[];
 public function __construct() {}
 public function scheduleMessageCleanup(int $chat,int $message,int $due):void {$this->scheduled[]=[$chat,$message,$due];}
}
$checks=0;function checkDelayed(bool $ok,string $label):void {global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
$b=new DelayedCleanupBot();$before=time();$b->scheduleMessageDeletion('-100123',[71,72,71],600);$after=time();
checkDelayed(count($b->scheduled)===2,'all distinct summary parts persist');
foreach($b->scheduled as [$chat,$id,$due]){
 checkDelayed($chat===-100123 && in_array($id,[71,72],true),'exact destination');
 checkDelayed($due >= $before+600 && $due <= $after+600,'full ten-minute delay');
}
checkDelayed($b->scheduled[0][2]===$b->scheduled[1][2],'multipart shared deadline');
$dir=sys_get_temp_dir().'/delayed-cleanup-'.bin2hex(random_bytes(6));$deleted=[];
try {
 $q=new MessageCleanup($dir,fn()=>['ok'=>true],'fixture-one');
 foreach($b->scheduled as [$chat,$id,$due])$q->schedule($chat,$id,$due);
 unset($q);
 $new=new MessageCleanup($dir,function($method,$args)use(&$deleted){$deleted[]=$args;return ['ok'=>true];},'fixture-one');
 checkDelayed($new->tick($before+599)===0 && !$deleted,'no early delete');
 $foreign=new MessageCleanup($dir,fn()=>throw new RuntimeException('foreign deletion'),'fixture-two');
 checkDelayed($foreign->tick($after+600)===0,'bot scope preserved');
 checkDelayed($new->tick($after+600)===2 && count($deleted)===2,'worker deletes after restart without incoming messages');
 checkDelayed($new->tick($after+601)===0,'completed cleanup not repeated');
 $b->scheduled=[];$b->scheduleMessageDeletion(-100123,[73],15);
 checkDelayed(count($b->scheduled)===1 && $b->scheduled[0][2]>=time()+14,'existing short-delay callers retained');
 echo 'delayed_cleanup_checks='.$checks." passed\n";
} finally {foreach(glob($dir.'/*')?:[] as $f)unlink($f);if(is_file($dir.'/.lock'))unlink($dir.'/.lock');rmdir($dir);}
