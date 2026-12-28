<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\{Instagram};
use kirde\KobametalBot\Helpers\{RuntimeConfig,ApiRateLimiter};
$checks=0;function latencyCheck(bool $ok,string $why):void{global $checks;if(!$ok)throw new RuntimeException($why);$checks++;}
$root=sys_get_temp_dir().'/koba-latency-'.bin2hex(random_bytes(6));mkdir($root,0700);
$property=new ReflectionProperty(RuntimeConfig::class,'config');$old=$property->getValue();$property->setValue(null,['runtimeRoot'=>$root]);
function latencyCommand(string $cmd):void{exec($cmd.' 2>&1',$lines,$exit);if($exit!==0)throw new RuntimeException('Fixture command failed');}
class LatencyFixture extends Instagram {
 public array $calls=[],$logs=[],$files=[];public float $readyAfter=45;
 public function __construct(){}
 protected function videoDownloadLimits():array{return array_replace(parent::videoDownloadLimits(),['ready_after'=>$this->readyAfter]);}
 protected function downloadLinkToTemporaryFile(string $url){$this->calls[]=$url;if(!isset($this->files[$url]))return false;$dest=tempnam(sys_get_temp_dir(),'latency-copy-');copy($this->files[$url],$dest);return $dest;}
 public function log($text){$this->logs[]=$text;}
 public function run(array $links){return (new ReflectionMethod(Instagram::class,'downloadBestVideoFile'))->invoke($this,$links,'fixture.mp4');}
}
class LatencyNetwork extends Instagram {
 public array $logs=[];
 public function __construct(){}
 protected function videoDownloadLimits():array{return ['total'=>2.0,'first_byte'=>0.2,'ready_after'=>0.0,'low_speed'=>16384,'low_seconds'=>1];}
 protected function throttleVideoDownload(float $remaining):bool{return true;}
 public function fetch(string $url){return parent::downloadLinkToTemporaryFile($url);}
 public function log($text){$this->logs[]=$text;}
}
$process=null;
try{
 $video=$root.'/source.mp4';$audio=$root.'/source.m4a';
 latencyCommand('ffmpeg -y -loglevel error -f lavfi -i testsrc=size=320x240:rate=10 -t 1 -c:v libx264 -pix_fmt yuv420p -an '.escapeshellarg($video));
 latencyCommand('ffmpeg -y -loglevel error -f lavfi -i sine=frequency=440:duration=1 -c:a aac -vn '.escapeshellarg($audio));
 $links=[['link'=>'bad-video','quality'=>'only_video_1080p','height'=>1080],['link'=>'bad-audio-one','quality'=>'only_audio','audioBitrate'=>192],['link'=>'bad-audio-two','quality'=>'only_audio','audioBitrate'=>128],['link'=>'ready','quality'=>'video_360p','height'=>360]];
 $d=new LatencyFixture();$d->files=['ready'=>$video];$out=$d->run($links);
 latencyCheck(is_string($out)&&is_file($out),'ready fallback remains usable');
 latencyCheck(count(array_filter($d->calls,fn($url)=>$url==='bad-video'))===1,'same failed video is fetched only once');
 latencyCheck(!in_array('bad-audio-one',$d->calls,true)&&!in_array('bad-audio-two',$d->calls,true),'no audio request after video failure');
 $d=new LatencyFixture();$d->files=['bad-video'=>$video,'bad-audio-two'=>$audio,'ready'=>$video];$out=$d->run($links);
 latencyCheck(count(array_filter($d->calls,fn($url)=>$url==='bad-video'))===1,'successful video reused across audio alternatives');
 $selected=array_values(array_filter($d->logs,fn($line)=>is_array($line)&&($line['event']??'')==='video_selected'));
 latencyCheck(($selected[0]['height']??0)===1080,'higher-resolution working assembly still wins');
 $d=new LatencyFixture();$d->readyAfter=0;$d->files=['ready'=>$video];$d->run($links);
 latencyCheck($d->calls===['ready'],'ready fallback receives a reserved opportunity after exploration budget');
 $d=new LatencyFixture();$d->files=['bad-video'=>$audio,'ready'=>$video];$d->run($links);
 latencyCheck(!in_array('bad-audio-one',$d->calls,true),'malformed video rejected before fetching audio');
 $starts=array_filter($d->logs,fn($line)=>is_array($line)&&($line['event']??'')==='video_start');
 latencyCheck(count($starts)===1 && !str_contains(json_encode($d->logs),'https://'),'diagnostics contain trace/timing, not signed source URLs');

 // A silent first clip must not borrow a later slide's explicitly indexed track.
 $carousel=new class extends LatencyFixture {
  public array $links=[];
  public function getMeta(){return ['links'=>$this->links];}
 };
 $carousel->files=['clip0'=>$video,'clip1'=>$video,'sound1'=>$audio,'generic'=>$audio];
 $carousel->links=[
  ['link'=>'clip0','quality'=>'only_video_240p','slide'=>0],
  ['link'=>'clip1','quality'=>'only_video_240p','slide'=>1],
  ['link'=>'sound1','quality'=>'only_audio','slide'=>1],
 ];
 $clips=$carousel->downloadAllMedia();
 $hasAudio=static fn($clip)=>trim((string)shell_exec('ffprobe -v error -select_streams a -show_entries stream=codec_type -of csv=p=0 '.escapeshellarg($clip['path'])))==='audio';
 latencyCheck(count($clips)===2&&!$hasAudio($clips[0])&&$hasAudio($clips[1]),'silent first clip and sound on the second slide are preserved');
 $carousel->links[]=['link'=>'generic','quality'=>'only_audio'];
 $clips=$carousel->downloadAllMedia();
 latencyCheck(count($clips)===2&&$hasAudio($clips[0])&&$hasAudio($clips[1]),'an unindexed audio stream remains available for the first clip');

 // Real curl against a local response which sends headers but no media bytes.
 $socket=stream_socket_server('tcp://127.0.0.1:0');$address=stream_socket_get_name($socket,false);fclose($socket);
 $router=$root.'/router.php';file_put_contents($router,'<?php if ($_SERVER["REQUEST_URI"]==="/health") {echo "ok";return;} header("Content-Type: video/mp4");header("Content-Length: 100");flush();usleep(4000000);echo str_repeat("x",100);');
 $process=proc_open([PHP_BINARY,'-S',$address,$router],[0=>['file','/dev/null','r'],1=>['file',$root.'/http.log','a'],2=>['file',$root.'/http.log','a']],$pipes);
 latencyCheck(is_resource($process),'local fixture started');$ready=false;
 for($i=0;$i<50;$i++){$ch=curl_init('http://'.$address.'/health');curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT_MS=>100]);$ready=curl_exec($ch)==='ok';curl_close($ch);if($ready)break;usleep(20000);}
 latencyCheck($ready,'local fixture ready');$d=new LatencyNetwork();$start=microtime(true);$out=$d->fetch('http://'.$address.'/stall?signature=secret');$elapsed=microtime(true)-$start;
 latencyCheck($out===false && $elapsed<2.8,'empty-body transfer stops within a small time budget');
 latencyCheck(($d->logs[0]['result']??'')==='first_byte_timeout','headers without media do not defeat first-byte timeout');
 latencyCheck(!str_contains(json_encode($d->logs),'signature')&&!str_contains(json_encode($d->logs),'secret'),'transport diagnostics redact source credentials');
 $key='latency-fixture-'.bin2hex(random_bytes(4));latencyCheck(ApiRateLimiter::tryThrottle($key,1.0,0.0),'initial rate-limit slot succeeds');
 $start=microtime(true);latencyCheck(!ApiRateLimiter::tryThrottle($key,1.0,0.01) && microtime(true)-$start<0.1,'budget-aware throttle declines without sleeping');
 @unlink(sys_get_temp_dir().'/engine_api_limit_'.md5($key).'.lock');
}finally{
 if(is_resource($process)){proc_terminate($process);proc_close($process);}
 $property->setValue(null,$old);
 $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($files as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($root);
}
echo 'video_latency_checks='.$checks." passed\n";
