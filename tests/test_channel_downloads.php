<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\{Bot, IncomingMessage};
use kirde\KobametalBot\Helpers\{RuntimePolicy, DownloadSource};
use kirde\KobametalBot\Modules\{InstagramModule, SpotifyModule};
$n=0;
function channelCheck(bool $ok,string $why):void {global $n;if(!$ok)throw new RuntimeException($why);$n++;}
class ChannelDownloadBot extends Bot {
 public function __construct(bool $allow) {$this->chatId=-123;$this->messageId=1;(new ReflectionProperty(Bot::class,'config'))->setValue($this,['runtimeSettings'=>['downloads_from_channels'=>$allow]]);}
 public function chatMediaEnabled(string $url,int|string|null $chatId=null,int $createdAt=0):bool{return true;}
 public function chatFeatureEnabled(string $feature,int|string|null $chatId=null):bool{return true;}
 public function log($text){}
 public function sendMessage($text,$params=[]){throw new RuntimeException('Unexpected send');}
 public function editMessageText($chatId,$messageId,$text,$params=[]){throw new RuntimeException('Unexpected edit');}
}
class ChannelInstagram extends InstagramModule {
 protected function createInstagram($url):\kirde\KobametalBot\Instagram {throw new RuntimeException('Unexpected provider call');}
}
class ChannelSpotify extends SpotifyModule {
 protected function createSpotify(string $url):\kirde\KobametalBot\Spotify {throw new RuntimeException('Unexpected provider call');}
}
$human=['message_id'=>1,'date'=>1,'chat'=>['id'=>-123,'type'=>'supergroup'],'from'=>['id'=>20]];
$channel=$human+['sender_chat'=>['id'=>-999,'type'=>'channel']];
$auto=$human+['is_automatic_forward'=>true];
$anonymous=$human+['sender_chat'=>['id'=>-123,'type'=>'supergroup']];
$manual=$human+['forward_origin'=>['type'=>'channel','chat'=>['type'=>'channel']]];
foreach([$channel,$auto,array_replace($human,['chat'=>['id'=>-999,'type'=>'channel']])] as $source) {
 channelCheck(!DownloadSource::allowed(['runtimeSettings'=>['downloads_from_channels'=>false]],$source,-123),'channel restricted');
 channelCheck(DownloadSource::allowed([],$source,-123),'existing bots retain downloads');
 foreach(['https://youtube.com/watch?v=fixture','https://instagram.com/p/fixture/','https://tiktok.com/@test/video/123','https://facebook.com/share/r/fixture/','https://x.com/test/status/123','https://pinterest.com/pin/123/','https://open.spotify.com/track/1234567890123456789012'] as $url) {
  $b=new ChannelDownloadBot(false);$b->incomingMessage=new IncomingMessage('fixture',json_encode(['message'=>$source+['text'=>$url]]));
  foreach([new ChannelInstagram($b),new ChannelSpotify($b)] as $module) {
   channelCheck(!$module->shouldHandle($b->incomingMessage),'no channel trigger');
   $module->handle($b->incomingMessage,[]);
   $callback=['message'=>['chat'=>['id'=>-123],'reply_to_message'=>$source+['text'=>$url]]];
   channelCheck($module->handleCallback($module instanceof InstagramModule?'retry_insta':'retry_spotify',$callback),'channel retry consumed without effects');
  }
 }
}
foreach([$human,$anonymous,$manual] as $source) {
 $b=new ChannelDownloadBot(false);
 channelCheck($b->downloadSourceAllowed($source),'ordinary/anonymous/manual messages allowed');
 $m=new IncomingMessage('fixture',json_encode(['message'=>$source+['text'=>'https://youtube.com/watch?v=fixture']]));
 channelCheck((new ChannelInstagram($b))->shouldHandle($m),'human links still detected');
 $m=new IncomingMessage('fixture',json_encode(['edited_message'=>$channel+['text'=>'https://youtube.com/watch?v=fixture']]));
 channelCheck(!(new ChannelInstagram($b))->shouldHandle($m),'edited channel post restricted');
}
$b=new ChannelDownloadBot(false);$m=new ChannelInstagram($b);$pending=new ReflectionMethod(InstagramModule::class,'retryPendingItem');
foreach([$channel,$auto,[]] as $source)channelCheck($pending->invoke($m,['chat_id'=>-123,'message_id'=>1,'url'=>'https://youtube.com/watch?v=fixture','download_source'=>$source])===true,'pending channel or legacy unknown removed without network');
RuntimePolicy::validate(['downloads_from_channels'=>false]);
try{RuntimePolicy::validate(['downloads_from_channels'=>'false']);throw new RuntimeException('Invalid bool accepted');}catch(InvalidArgumentException){channelCheck(true,'policy validates boolean');}
echo 'channel_download_checks='.$n.' passed'.PHP_EOL;
