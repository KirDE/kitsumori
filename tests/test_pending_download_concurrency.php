<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\{Bot,Instagram};
use kirde\KobametalBot\Helpers\CacheHelper;
use kirde\KobametalBot\Modules\InstagramModule;
class PendingFixtureBot extends Bot {
 public function __construct(){$this->chatId=-321;$this->messageId=99;}
 public function downloadSourceAllowed(?array $m=null,int|string|null $c=null):bool{return true;}
 public function chatMediaEnabled(string $u,int|string|null $c=null,int $t=0):bool{return true;}
 public function getState($key){return trim(file_get_contents(getenv('PENDING_TEST_ROOT').'/key'));}
 public function sendChatAction($action='typing',$params=[]){return null;}
 public function sendVideo($path,$params=[]){file_put_contents(getenv('PENDING_TEST_ROOT').'/sent',$this->messageId."\n",FILE_APPEND|LOCK_EX);return ['ok'=>true];}
 public function t(string $key,array $p=[],int|string|null $c=null):string{return $key;}
 public function log($text){}
}
class PendingFixtureInstagram extends Instagram {
 public function __construct(){}
 public function getMeta(){return ['success'=>true,'title'=>'fixture'];}
 public function downloadAllMedia():array{
  $root=getenv('PENDING_TEST_ROOT');file_put_contents($root.'/entered','1',FILE_APPEND|LOCK_EX);
  $deadline=microtime(true)+8;
  while(!is_file($root.'/release')&&microtime(true)<$deadline)usleep(10000);
  if(!is_file($root.'/release'))throw new RuntimeException('Fixture barrier timeout');
  return [['type'=>'video','path'=>'fixture.mp4']];
 }
}
class PendingFixtureModule extends InstagramModule {
 protected function usesLibreGet(): bool { return false; }
 protected function createInstagram($url):Instagram{return new PendingFixtureInstagram();}
}
if(($argv[1]??'')==='worker'){(new PendingFixtureModule(new PendingFixtureBot()))->processPendingDownloads();file_put_contents(getenv('PENDING_TEST_ROOT').'/done-'.getmypid(),'1');exit;}
if(($argv[1]??'')==='other-bot'){
 $result=(new CacheHelper())->withLock('pending_quota_downloads_worker',fn()=>true,false);
 if($result!==true)throw new RuntimeException('Other bot blocked by unrelated worker');exit;
}
$root=sys_get_temp_dir().'/pending-race-'.bin2hex(random_bytes(5));mkdir($root,0700,true);
putenv('PENDING_TEST_ROOT='.$root);putenv('BOT_PLATFORM_CONFIG_FILE');putenv('BOT_ID');putenv('BOT_CONFIG_FILE='.$root.'/config.php');
$config=['botName'=>'RaceFixture','runtimeRoot'=>$root.'/runtime','instaDownloaderRapidApiKeys'=>['fixture-old','fixture-new']];
file_put_contents($root.'/config.php','<?php return '.var_export($config,true).';');
file_put_contents($root.'/other.php','<?php return '.var_export(array_replace($config,['botName'=>'OtherFixture']),true).';');
file_put_contents($root.'/key','fixture-old');
$cache=new CacheHelper();$first=['chat_id'=>-321,'message_id'=>1,'url'=>'https://www.instagram.com/reel/fixtureA/','time'=>time(),'download_source'=>[]];
$second=array_replace($first,['message_id'=>2,'url'=>'https://www.instagram.com/reel/fixtureB/']);
$cache->set('pending_quota_downloads',[$first],3600);$processes=[];
function startRaceWorker(string $mode,array $env=[]){$env=array_replace(getenv(),$env);$p=proc_open([PHP_BINARY,__FILE__,$mode],[0=>['file','/dev/null','r'],1=>['file',getenv('PENDING_TEST_ROOT').'/child.log','a'],2=>['file',getenv('PENDING_TEST_ROOT').'/child.log','a']],$pipes,null,$env);if(!is_resource($p))throw new RuntimeException('Child start failed');return $p;}
try{
 $processes[]=startRaceWorker('worker');$deadline=microtime(true)+4;
 while(!is_file($root.'/entered')&&microtime(true)<$deadline)usleep(10000);
 if(!is_file($root.'/entered'))throw new RuntimeException('First worker never entered downloader');
 file_put_contents($root.'/key','fixture-new'); // Reproduces the live cooldown bypass.
 $p=startRaceWorker('worker');$processes[]=$p;
 $deadline=microtime(true)+4;
 while(strlen((string)file_get_contents($root.'/entered'))<2&&!glob($root.'/done-*')&&microtime(true)<$deadline){clearstatcache();usleep(10000);}
 if(strlen((string)file_get_contents($root.'/entered'))<2&&!glob($root.'/done-*'))throw new RuntimeException('Second worker never reached its barrier');
 $other=startRaceWorker('other-bot',['BOT_CONFIG_FILE'=>$root.'/other.php']);
 if(proc_close($other)!==0)throw new RuntimeException('Bot isolation failed');
 // Enqueue through the real mutation path while the first upload is in flight.
 $bot=new PendingFixtureBot();$bot->messageId=2;$module=new PendingFixtureModule($bot);
 (new ReflectionMethod(InstagramModule::class,'queuePendingDownload'))->invoke($module,$second['url']);
 file_put_contents($root.'/release','1');
 foreach($processes as $p)if(proc_close($p)!==0)throw new RuntimeException('Worker failed');$processes=[];
 $sent=file($root.'/sent',FILE_IGNORE_NEW_LINES);if($sent!==['1'])throw new RuntimeException('Concurrent queue consumers uploaded source more than once');
 $pending=$cache->get('pending_quota_downloads');if(count($pending??[])!==1||$pending[0]['message_id']!==2)throw new RuntimeException('Worker acknowledgement lost new arrival');
 $bot->messageId=3;
 (new ReflectionMethod(InstagramModule::class,'queuePendingDownload'))->invoke($module,'https://www.instagram.com/reel/fixtureC/');
 $p=startRaceWorker('worker');if(proc_close($p)!==0)throw new RuntimeException('Next worker failed');
 $pending=$cache->get('pending_quota_downloads');
 if(file($root.'/sent',FILE_IGNORE_NEW_LINES)!==['1','2']||count($pending??[])!==1||$pending[0]['message_id']!==3)throw new RuntimeException('Worker must only process one item per incoming update');
 $p=startRaceWorker('worker');if(proc_close($p)!==0)throw new RuntimeException('Final worker failed');
 if(file($root.'/sent',FILE_IGNORE_NEW_LINES)!==['1','2','3']||$cache->get('pending_quota_downloads')!==null)throw new RuntimeException('Remaining source not delivered exactly once');
 try{$cache->withLock('throw',fn()=>throw new RuntimeException('fixture'));}catch(RuntimeException){}
 if($cache->withLock('throw',fn()=>true,false)!==true)throw new RuntimeException('Exception retained lease');
 echo "pending_download_concurrency=5 passed (real processes, one upload/source, new arrivals retained, bot isolation, exception release)\n";
}finally{
 file_put_contents($root.'/release','1');foreach($processes as $p)proc_close($p);
 $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($files as $f){if($f->isDir())rmdir($f->getPathname());else unlink($f->getPathname());}rmdir($root);
}
