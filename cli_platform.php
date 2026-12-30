<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\{JoinRequestInbox,PlatformDeployment,PlatformDatabase,PlatformGate,RuntimeConfig,SharedPlatform};
$p=PlatformDeployment::read();$mode=$argv[1]??'';
$execute=static function(string $id,string $script,array $args=[])use($p):int{
 if(!preg_match('/^cli_[a-z0-9_]+\.php$/D',$script)||in_array($script,['cli_platform.php','cli_single_deployment.php','cli_platform_settings.php'],true)||!is_file(__DIR__.'/'.$script))throw new InvalidArgumentException('Invalid platform task');
 $env=getenv();unset($env['BOT_CONFIG_FILE']);$env['BOT_ID']=$id;$env['BOT_PLATFORM_CONFIG_FILE']=$p['_registryFile'];
 $process=proc_open(array_merge([PHP_BINARY,__DIR__.'/'.$script],$args),[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes,__DIR__,$env);return is_resource($process)?proc_close($process):1;
};
if(in_array($mode,['--tick','--work','--reconcile'],true)){
 if($p['version']!==2)throw new RuntimeException('Unified configuration required');PlatformGate::enter($p['shared']);
 $db=PlatformDatabase::connect($p['shared']);$service=new SharedPlatform($p,$db);
 $data=$p['shared']['runtimeRoot'].'/data';if(!is_dir($data)&&!mkdir($data,0700,true))throw new RuntimeException('Shared data unavailable');
 if($mode==='--work'){
  $lock=fopen($data.'/platform-worker.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit;
  try{echo json_encode($service->work($execute)).PHP_EOL;}finally{flock($lock,LOCK_UN);fclose($lock);}exit;
 }
 $lock=fopen($data.'/platform-tick.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit;
 $webhooks=$service->reconcile();
 echo json_encode(['webhooks'=>$webhooks]).PHP_EOL;
 // Deployment checks must still report failure after inspecting every bot.
 // A periodic tick continues with the queue even when a webhook failed.
 if($mode==='--reconcile')exit(array_column($webhooks,'error') ? 1 : 0);
 // Expire old application data even after the operator switches the inbox off.
 foreach($p['bots'] ?? [] as $bot){
  try{(new JoinRequestInbox($db,$p['shared']['dbPrefix'],RuntimeConfig::botName($bot)))->expire(time());}
  catch(Throwable){error_log('join_request_expiry_failed');}
 }
 echo 'enqueued='.$service->enqueue().PHP_EOL;
 $log=$p['shared']['runtimeRoot'].'/logs/platform-worker.log';if(!is_dir(dirname($log)))mkdir(dirname($log),0700,true);
 // Detached workers inherit open descriptors. Release the tick lease explicitly
 // before spawning: descendants must never suppress the next scheduled minute.
 flock($lock,LOCK_UN);fclose($lock);
 $cmd='env -u BOT_ID -u BOT_CONFIG_FILE BOT_PLATFORM_CONFIG_FILE='.escapeshellarg($p['_registryFile']).' '.escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' --work >> '.escapeshellarg($log).' 2>&1 < /dev/null &';exec($cmd);exit;
}
if(!in_array($mode,['--all','--check','--schema'],true))throw new InvalidArgumentException('Unknown platform operation');
$script=$mode==='--schema'?'cli_migrate.php':($argv[2]??'');$args=$mode==='--schema'?[]:array_slice($argv,3);
foreach(array_keys($p['bots']) as $id){
 if($mode==='--check'&&!in_array($script,$p['deployment']['checks'][$id]??[],true))continue;
 $rc=$execute((string)$id,$script,$args);if($rc!==0)exit($rc);echo 'platform_task=passed bot='.$id.' task='.$script.PHP_EOL;
 if($mode==='--schema'&&$p['version']===2)break;
}
