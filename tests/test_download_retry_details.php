<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\{Bot,Spotify,Instagram};
use kirde\KobametalBot\Helpers\DownloadError;
use kirde\KobametalBot\Modules\{SpotifyModule,InstagramModule};
$n=0;function detailCheck(bool $ok,string $why):void{global $n;if(!$ok)throw new RuntimeException($why);$n++;}
class DetailBot extends Bot {
 public array $sent=[],$edited=[],$audio=[],$deleted=[];public bool $enabled=true;public string $language='ru';public array $audioReply=['ok'=>true];
 public function __construct(){$this->chatId=-123;$this->messageId=1;}
 public function chatFeatureEnabled(string $feature,int|string|null $chatId=null):bool{return $this->enabled;}
 public function chatMediaEnabled(string $url,int|string|null $chatId=null,int $createdAt=0):bool{return $this->enabled;}
 public function claimSourceMessageAction(string $action,string $url):bool{return true;}
 public function releaseSourceMessageAction(string $action,string $url):void{}
 public function sendMessage($text,$params=[]){$this->sent[]=['text'=>$text,'params'=>$params];}
 public function editMessageText($chatId,$messageId,string $text,array $params=[]){$this->edited[]=['text'=>$text,'params'=>$params];}
 public function deleteMessage($chatId,$messageId){$this->deleted[]=$messageId;}
 public function sendAudio($path,$params=[]){$this->audio[]=['path'=>$path,'params'=>$params];return $this->audioReply;}
 public function t(string $key,array $parameters=[],int|string|null $chatId=null):string{$map=require dirname(__DIR__).'/translations/'.$this->language.'/downloads.php';$text=str_starts_with($key,'downloads.')?($map[substr($key,10)]??$key):$key;foreach($parameters as $k=>$v)$text=str_replace('{'.$k.'}',(string)$v,$text);return $text;}
 public function log($x){}
}
class DetailSpotify extends Spotify {
 public array $fixture=['success'=>false,'message'=>'Upstream HTTP 503'];public ?int $seconds=7;public bool $throws=false;
 public function __construct(){}
 public function getMeta(){if($this->throws)throw new RuntimeException('HTTP 403 download denied');return $this->fixture;}
 public function download(){return '/tmp/fixture.mp3';}
 public function getDownloadedDuration():?int{return $this->seconds;}
}
class DetailSpotifyModule extends SpotifyModule {
 protected function usesSpotifyRapidApi(): bool { return true; }
 public DetailSpotify $client;
 protected function createSpotify(string $url):Spotify{return $this->client;}
}
class DetailInstagram extends Instagram {
 public array $fixture=['success'=>false,'message'=>'Upstream HTTP 502'];
 public function __construct(){}
 public function getMeta(){return $this->fixture;}
 public function downloadAllMedia():array{return [];}
 public function getLastError():string{return 'HTTP 403 while downloading media';}
}
class DetailInstagramModule extends InstagramModule {
 protected function usesLibreGet(): bool { return false; }
 public DetailInstagram $client;
 protected function waitBeforeRetry(int $seconds):void{}
 protected function createInstagram($url):Instagram{return $this->client;}
}
$payload=fn($url,$text='')=>['message'=>['chat'=>['id'=>-123],'message_id'=>2,'text'=>$text,'reply_to_message'=>['message_id'=>1,'text'=>$url]]];
$b=new DetailBot();$spotify=new DetailSpotifyModule($b);$spotify->client=new DetailSpotify();$track='https://open.spotify.com/track/123ABC';
$spotify->spotifyDownload($track);detailCheck(str_contains(end($b->sent)['text'],'503'),'initial Spotify failure has actual error');
$spotify->handleCallback('retry_spotify',$payload($track));$text=end($b->edited)['text'];detailCheck(str_contains($text,'1/5')&&str_contains($text,'503'),'Spotify retry keeps count and actual error');
$spotify->client->throws=true;$spotify->handleCallback('retry_spotify_2',$payload($track));$text=end($b->edited)['text'];detailCheck(str_contains($text,'2/5')&&str_contains($text,'403'),'Spotify retry displays current exception, not previous error');
$spotify->handleCallback('retry_spotify_5',$payload($track));$text=end($b->edited)['text'];detailCheck(str_contains($text,'5/5')&&str_contains($text,'403')&&!isset(end($b->edited)['params']['reply_markup']),'Spotify last attempt retains error and removes button');
$spotify->handleCallback('retry_spotify_6',$payload($track,"❌ Попытка 5/5\nОшибка: HTTP 401"));detailCheck(str_contains(end($b->edited)['text'],'401'),'stale exhausted callback preserves its own prior error');
$spotify->client->throws=false;$spotify->client->fixture=['success'=>true,'data'=>['downloadLink'=>'https://media.example/audio','duration'=>86400000,'title'=>'title','artists'=>'artist']];
$spotify->spotifyDownload($track);detailCheck(end($b->audio)['params']['duration']===7,'first send uses measured file seconds, never provider milliseconds');
$spotify->handleCallback('retry_spotify_3',$payload($track));detailCheck(end($b->audio)['params']['duration']===7&&$b->deleted!==[],'retry success uses measured seconds and deletes error');
$spotify->client->seconds=null;$spotify->spotifyDownload($track);detailCheck(!array_key_exists('duration',end($b->audio)['params']),'unknown duration omitted so Telegram can probe');
$b->audioReply=['ok'=>false,'description'=>'Bad Request: AUDIO_INVALID'];$spotify->handleCallback('retry_spotify_2',$payload($track));detailCheck(str_contains(end($b->edited)['text'],'AUDIO_INVALID'),'Telegram upload rejection stays visible on retry');$b->audioReply=['ok'=>true];
$media=new DetailInstagramModule($b);$media->client=new DetailInstagram();$url='https://www.instagram.com/reel/fixture/';
$media->instaDownload($url);detailCheck(str_contains(end($b->sent)['text'],'502'),'first media failure shows actual API error');
$media->handleCallback('retry_insta',$payload($url));$text=end($b->edited)['text'];detailCheck(str_contains($text,'1/5')&&str_contains($text,'502'),'media retry keeps count plus API error');
$media->client->fixture=['success'=>true,'links'=>[]];$media->handleCallback('retry_insta_4',$payload($url));$text=end($b->edited)['text'];detailCheck(str_contains($text,'4/5')&&str_contains($text,'403'),'empty download reports actual byte-transfer failure');
$media->handleCallback('retry_insta_5',$payload($url));$text=end($b->edited)['text'];detailCheck(str_contains($text,'5/5')&&str_contains($text,'403'),'last media attempt retains actual error');
foreach(['ru','en','es'] as $lang){$b->language=$lang;$media->client->fixture=['success'=>false,'message'=>'HTTP 429 <origin> & retry'];$media->handleCallback('retry_insta_2',$payload($url));$text=end($b->edited)['text'];detailCheck(str_contains($text,'2/5')&&str_contains($text,'429')&&str_contains($text,'&lt;origin&gt;')&&str_contains($text,'&amp;'),'localized retry detail safely escaped');}
$sensitive='HTTP 403 X-RapidAPI-Key: tiny-secret Authorization: Bearer tiny-bearer https://host.example/signed?token=small /var/private/file abcdefghijklmnopqrstuvwxyz0123456789';
$safe=DownloadError::text($sensitive);foreach(['tiny-secret','tiny-bearer','small','/var/private','abcdefghijklmnopqrstuvwxyz0123456789'] as $secret)detailCheck(!str_contains($safe,$secret),'credential/signed URL/private path redacted');detailCheck(str_contains($safe,'403'),'status code remains actionable');
detailCheck(DownloadError::metadata(['message'=>'','error'=>['message'=>'Upstream 502'],'http_status'=>502],'fallback')==='Upstream 502','nested actual error not hidden by empty top-level message');
echo 'download_retry_detail_checks='.$n.' passed'.PHP_EOL;
