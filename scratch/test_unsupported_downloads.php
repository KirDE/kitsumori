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
 public function sendMessage($text,$params=[]){$this->sent[]=$text;}
 public function deleteMessage($chatId,$messageId){$this->deleted[]=$messageId;}
 public function editMessageText($chatId,$messageId,$text,$params=[]){$this->edited[]=$text;}
 public function t(string $key,array $parameters=[],int|string|null $chatId=null):string{return $key;}
 public function log($text){}
}
class QuietDownloader extends Instagram {
 public function __construct(private mixed $fixture){}
 public function getMeta(){return $this->fixture;}
 public function downloadAllMedia():array{return [];}
}
class QuietDownloadModule extends InstagramModule {
 public mixed $fixture=['success'=>false,'message'=>'Error: failed to get content.'];
 protected function createInstagram($url):Instagram{return new QuietDownloader($this->fixture);}
}
$n=0;function quietCheck(bool $ok,string $why):void{global $n;if(!$ok)throw new RuntimeException($why);$n++;}
$b=new QuietDownloadBot();$module=new QuietDownloadModule($b);$url='https://www.facebook.com/share/r/fixture/';
$m=new IncomingMessage('quiet',json_encode(['message'=>['message_id'=>2,'date'=>1,'chat'=>['id'=>-123,'type'=>'supergroup'],'from'=>['id'=>20],'text'=>$url]]));
quietCheck($module->shouldHandle($m),'Facebook share reel recognized as potentially downloadable');
$module->handle($m,[]);quietCheck($b->sent===[]&&$b->released===1,'explicit unsupported API content silently skipped, no retry message');
$pending=new ReflectionMethod(InstagramModule::class,'retryPendingItem');
quietCheck($pending->invoke($module,['url'=>$url,'chat_id'=>-123,'message_id'=>2,'time'=>1])===true&&$b->sent===[],'unsupported pending item removed silently');
$module->handleCallback('retry_insta',['message'=>['chat'=>['id'=>-123],'message_id'=>3,'reply_to_message'=>['message_id'=>2,'text'=>$url]]]);
quietCheck($b->deleted===[3]&&$b->sent===[]&&count($b->edited)===1,'explicit retry removes obsolete error instead of nagging again');
$download=new ReflectionMethod(InstagramModule::class,'downloadMediaForUrl');
foreach(['Private video','Unsupported URL','No media found'] as $message){$module->fixture=['success'=>false,'message'=>$message];quietCheck($download->invoke($module,$url)['status']==='unsupported','definitive content rejection quiet: '.$message);}
$module->fixture=['success'=>false,'message'=>'MONTHLY quota exceeded'];quietCheck($download->invoke($module,$url)['status']==='quota','quota remains recoverable');
foreach([null,['success'=>false,'message'=>'Upstream temporarily unavailable'],['success'=>false,'message'=>'Invalid API key']] as $fixture){$module->fixture=$fixture;quietCheck($download->invoke($module,$url)['status']==='error','technical/auth/transport failure is not misclassified as unsupported');}
$module->fixture=['success'=>false,'message'=>'Upstream temporarily unavailable'];$beforeRelease=$b->released;$module->handle($m,[]);
quietCheck(count($b->sent)===1&&$b->released===$beforeRelease+1,'technical download failure keeps existing retry behavior');
echo 'unsupported_download_checks='.$n.' passed'.PHP_EOL;
