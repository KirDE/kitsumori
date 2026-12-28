<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\Spotify;
$root=sys_get_temp_dir().'/spotify-duration-'.bin2hex(random_bytes(6));mkdir($root,0700);
$config=$root.'/config.php';file_put_contents($config,'<?php return '.var_export(['runtimeRoot'=>$root],true).';');putenv('BOT_CONFIG_FILE='.$config);
$file=$root.'/source.mp3';$cmd='ffmpeg -y -v error -f lavfi -i '.escapeshellarg('sine=frequency=440:duration=7.2').' -codec:a libmp3lame '.escapeshellarg($file).' 2>&1';exec($cmd,$lines,$status);if($status!==0)throw new RuntimeException('Audio fixture generation failed');
class DurationSpotify extends Spotify {
 public function __construct(string $source){$this->url='fixture';$meta=['success'=>true,'data'=>['artist'=>'fixture','title'=>'duration','duration'=>86400000,'downloadLink'=>'file://'.$source]];(new ReflectionProperty(Spotify::class,'meta'))->setValue($this,$meta);}
 protected function streamTrack(string $url,$output):void{$source=fopen($url,'rb');try{stream_copy_to_stream($source,$output);}finally{fclose($source);}}
}
try{
 foreach ([Spotify::getId3($file), (new \kirde\KobametalBot\Helpers\Music($file))->getId3()] as $metadata) {
    if (abs(($metadata['playtime_seconds'] ?? 0) - 7.2) > 1) throw new RuntimeException('getID3 cannot inspect the fixture');
 }
 $seconds=Spotify::getMp3Duration($file);if($seconds===null||abs($seconds-7)>1)throw new RuntimeException('Actual file duration must be measured in seconds');
 $client=new DurationSpotify($file);$path=$client->download();if(!is_file($path)||$client->getDownloadedDuration()!==$seconds)throw new RuntimeException('Downloaded duration must replace API milliseconds');
 if(Spotify::getMp3Duration($root.'/missing.mp3')!==null)throw new RuntimeException('Missing file cannot fabricate a duration');
 $bot=new class extends \kirde\KobametalBot\Bot {
  public array $posts=[];public function __construct(){$this->chatId=-123;$this->messageId=1;$this->urlBase='https://fixture.invalid';}
  protected function send($url,$postString,$retries=0){$this->posts[]=$postString;return ['ok'=>true,'result'=>['audio'=>['duration'=>$postString['duration']??0]]];}
 };
 $filename=Spotify::uploadFilename('fixture',str_repeat('音',150));
 $response=$bot->sendAudio($path,['duration'=>$client->getDownloadedDuration(),'filename'=>$filename,'mime_type'=>'audio/mpeg']);
 if(($response['result']['audio']['duration']??null)!==$seconds||$bot->posts[0]['duration']!==$seconds)throw new RuntimeException('Telegram transport must receive measured seconds and return its result');
 $upload=$bot->posts[0]['audio'];
 if($upload->getPostFilename()!==$filename||$upload->getMimeType()!=='audio/mpeg'||strlen($filename)>255||!mb_check_encoding($filename,'UTF-8'))throw new RuntimeException('Track name must be readable, byte-limited and separate from the temporary filename');
 $other=new DurationSpotify($file);$otherPath=$other->download();
 if($otherPath===$path||!is_file($path)||!is_file($otherPath))throw new RuntimeException('Concurrent downloads share a path');
 $client->deleteDownload();
 if(is_file($path)||!is_file($otherPath))throw new RuntimeException('Cleanup should affect only the owned file');
 $other->deleteDownload();
 echo 'spotify_duration_checks=9 passed'.PHP_EOL;
}finally{foreach(glob($root.'/temp/*')?:[] as $p)unlink($p);@rmdir($root.'/temp');@unlink($file);@unlink($config);@rmdir($root);}
