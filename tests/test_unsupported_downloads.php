<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\{Bot,Instagram,IncomingMessage};
use kirde\KobametalBot\Modules\InstagramModule;
class QuietDownloadBot extends Bot {
 public array $sent=[],$deleted=[],$edited=[];public int $released=0;
 public function __construct(){$this->chatId=-123;$this->messageId=2;}
 public function chatMediaEnabled(string $url,int|string|null $chatId=null,int $createdAt=0):bool{return true;}
 public function claimSourceMessageAction(string $action,string $url):bool{return true;}
 public function releaseSourceMessageAction(string $action,string $url):void{$this->released++;}
 public function sendMessage($text,$params=[]){$this->sent[]=['text'=>$text,'params'=>$params];}
 public function deleteMessage($chatId,$messageId){$this->deleted[]=$messageId;}
 public function editMessageText($chatId,$messageId,$text,$params=[]){$this->edited[]=['text'=>$text,'params'=>$params];}
 public function t(string $key,array $parameters=[],int|string|null $chatId=null):string{return $key;}
 public function log($text){}
}
class QuietDownloader extends Instagram {
 public function __construct(private mixed $fixture){}
 public function getMeta(){return $this->fixture;}
 public function downloadAllMedia():array{return [];}
}
class QuietDownloadModule extends InstagramModule {
 protected function usesLibreGet(): bool { return false; }
 public mixed $fixture=['success'=>false,'message'=>'Error: failed to get content.'];
 public int $clients=0;
 public array $delays=[];
 protected function waitBeforeRetry(int $seconds):void{$this->delays[]=$seconds;}
 protected function createInstagram($url):Instagram{$this->clients++;return new QuietDownloader($this->fixture);}
}
$n=0;function quietCheck(bool $ok,string $why):void{global $n;if(!$ok)throw new RuntimeException($why);$n++;}
$b=new QuietDownloadBot();$module=new QuietDownloadModule($b);
$pending=new ReflectionMethod(InstagramModule::class,'retryPendingItem');
$fixtures=[['success'=>false,'message'=>'Error: failed to get content.'],
 ['success'=>false,'unsupported'=>true,'error_code'=>'unavailable','message'=>'Content unavailable'],
 ['success'=>false,'unsupported'=>true,'error_code'=>'not_found','message'=>'Post not found'],
 ['success'=>false,'unsupported'=>true,'message'=>'Private post'],
 ['success'=>false,'unsupported'=>true,'message'=>'No media found'],
 ['success'=>true,'links'=>[],'images'=>[]]];
foreach(['https://www.facebook.com/share/r/fixture/','https://www.instagram.com/p/fixture/'] as $url){
 foreach($fixtures as $fixture){
  $module->fixture=$fixture;$b->sent=$b->deleted=$b->edited=$module->delays=[];
  $m=new IncomingMessage('quiet',json_encode(['message'=>['message_id'=>2,'date'=>1,'chat'=>['id'=>-123,'type'=>'supergroup'],'from'=>['id'=>20],'text'=>$url]]));
  quietCheck($module->shouldHandle($m),'supported URL reaches downloader');$released=$b->released;
  $module->handle($m,[]);
  quietCheck(count($b->sent)===1 && isset($b->sent[0]['params']['reply_markup']) && $b->released===$released+1,
   'failed supported content produces error and Retry, and releases the claim');
  $module->handleCallback('retry_insta',['message'=>['chat'=>['id'=>-123],'message_id'=>3,'reply_to_message'=>['message_id'=>2,'text'=>$url]]]);
  quietCheck($b->deleted===[] && count($b->edited)===2 && isset($b->edited[1]['params']['reply_markup']),
   'failed explicit retry preserves error and next Retry button instead of deleting it');
  $b->sent=[];
  quietCheck($pending->invoke($module,['url'=>$url,'chat_id'=>-123,'message_id'=>2,'time'=>1])===true && count($b->sent)===1
   && isset($b->sent[0]['params']['reply_markup']),'pending recovery exposes supported-content failure with Retry');
  quietCheck($module->delays===(str_contains($url,'instagram.com')?[30]:[]),'only the Instagram button retry waits');
 }
}
$download=new ReflectionMethod(InstagramModule::class,'downloadMediaForUrl');
$module->fixture=['success'=>false,'message'=>'MONTHLY quota exceeded'];
quietCheck($download->invoke($module,'https://www.instagram.com/p/fixture/')['status']==='quota','quota retains existing queue recovery');
$before=$module->clients;
quietCheck($download->invoke($module,'https://www.instagram.com/example_profile/')['status']==='unsupported' && $module->clients===$before,
 'unsupported non-media URL is rejected locally, without API work');
$m->data['message']['text']='https://www.instagram.com/example_profile/';
quietCheck(!$module->shouldHandle($m),'ordinary profile link is still ignored');
echo 'unsupported_download_checks='.$n.' passed'.PHP_EOL;
