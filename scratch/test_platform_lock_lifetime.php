<?php
declare(strict_types=1);
// Run the actual CLI orchestration with local database/API boundaries replaced.
// A detached grandchild stays alive after --work exits, as real memory workers do.
$root=sys_get_temp_dir().'/platform-lock-'.bin2hex(random_bytes(6));
mkdir($root.'/vendor',0700,true);mkdir($root.'/data',0700,true);mkdir($root.'/logs',0700,true);
$cli=file_get_contents(dirname(__DIR__).'/cli_platform.php');
$cli=preg_replace('/\$db=new PDO\(.*?;\$service=/', '$db=new PDO("sqlite::memory:");$service=', $cli,1,$replaced);
if($replaced!==1)throw new RuntimeException('CLI database boundary changed');
file_put_contents($root.'/cli_platform.php',$cli);
file_put_contents($root.'/vendor/autoload.php', <<<'STUB'
<?php
namespace kirde\KobametalBot\Helpers;
class PlatformDeployment {public static function read(){return ['version'=>2,'shared'=>['runtimeRoot'=>dirname(__DIR__)],'_registryFile'=>__FILE__];}}
class PlatformGate {public static function enter($c){}}
class SharedPlatform {
 public function __construct($p,$db){}
 public function reconcile(){return [];}
 public function enqueue(){return 0;}
 public function work($execute){
  // Preserve inherited descriptors in a real detached process, not a mocked flock.
  $root=dirname(__DIR__);
  exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/descendant.php').' > /dev/null 2>&1 < /dev/null &');
  $deadline=microtime(true)+3;
  while(!is_file($root.'/ready')&&microtime(true)<$deadline)usleep(10000);
  if(!is_file($root.'/ready'))throw new \RuntimeException('Descendant failed to start');
  return [];
 }
}
STUB);
file_put_contents($root.'/descendant.php','<?php file_put_contents(__DIR__."/ready",getmypid());$until=microtime(true)+5;while(!is_file(__DIR__."/stop")&&microtime(true)<$until)usleep(10000);');
$handles=[];
try{
 exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/cli_platform.php').' --tick',$out,$rc);
 if($rc!==0)throw new RuntimeException('Tick failed');
 $deadline=microtime(true)+3;
 while(!is_file($root.'/ready')&&microtime(true)<$deadline)usleep(10000);
 if(!is_file($root.'/ready'))throw new RuntimeException('Missing detached descendant');
 // Allow the worker to finish its epilogue; descendant remains alive until stop.
 usleep(100000);
 foreach(['platform-tick.lock','platform-worker.lock'] as $name){
  $h=fopen($root.'/data/'.$name,'c');$handles[]=$h;
  if(!flock($h,LOCK_EX|LOCK_NB))throw new RuntimeException('Detached descendant retained '.$name);
 }
 echo "platform_lock_lifetime=2 passed (real detached descendant, tick and worker leases released)\n";
}finally{
 file_put_contents($root.'/stop','1');usleep(50000);
 foreach($handles as $h){flock($h,LOCK_UN);fclose($h);}
 $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($files as $f){if($f->isDir())rmdir($f->getPathname());else unlink($f->getPathname());}rmdir($root);
}
