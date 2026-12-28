<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\Spotify;
$root=sys_get_temp_dir().'/spotify-duration-'.bin2hex(random_bytes(6));mkdir($root,0700);
$config=$root.'/config.php';file_put_contents($config,'<?php return '.var_export(['runtimeRoot'=>$root],true).';');putenv('BOT_CONFIG_FILE='.$config);
$file=$root.'/source.mp3';$cmd='ffmpeg -y -v error -f lavfi -i '.escapeshellarg('sine=frequency=440:duration=7.2').' -codec:a libmp3lame '.escapeshellarg($file).' 2>&1';exec($cmd,$lines,$status);if($status!==0)throw new RuntimeException('Audio fixture generation failed');
class DurationSpotify extends Spotify {
 public function __construct(string $source){$this->url='fixture';$meta=['success'=>true,'data'=>['artist'=>'fixture','title'=>'duration','duration'=>86400000,'downloadLink'=>'file://'.$source]];(new ReflectionProperty(Spotify::class,'meta'))->setValue($this,$meta);}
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
 $response=$bot->sendAudio($path,['duration'=>$client->getDownloadedDuration()]);
 if(($response['result']['audio']['duration']??null)!==$seconds||$bot->posts[0]['duration']!==$seconds)throw new RuntimeException('Telegram transport must receive measured seconds and return its result');
 echo 'spotify_duration_checks=6 passed'.PHP_EOL;
}finally{foreach(glob($root.'/images/*')?:[] as $p)unlink($p);@rmdir($root.'/images');@unlink($file);@unlink($config);@rmdir($root);}
