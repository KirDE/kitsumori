<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/Helpers/PlatformDeployment.php';
use kirde\KobametalBot\Helpers\PlatformDeployment;
$p=PlatformDeployment::read();
$mode=$argv[1]??'';$script=$argv[2]??'';
if(!in_array($mode,['--all','--check'],true)||!preg_match('/^cli_[a-z0-9_]+\.php$/D',$script)||in_array($script,['cli_platform.php','cli_single_deployment.php'],true)||!is_file(__DIR__.'/'.$script)){
 throw new InvalidArgumentException('Usage: cli_platform.php --all|--check cli_task.php [task arguments]');
}
foreach(array_keys($p['bots']) as $id){
 if($mode==='--check'&&!in_array($script,$p['deployment']['checks'][$id]??[],true)){continue;}
 $env=getenv();unset($env['BOT_CONFIG_FILE']);$env['BOT_ID']=$id;$env['BOT_PLATFORM_CONFIG_FILE']=$p['_registryFile'];
 $process=proc_open(array_merge([PHP_BINARY,__DIR__.'/'.$script],array_slice($argv,3)),[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes,__DIR__,$env);
 if(!is_resource($process)||proc_close($process)!==0){throw new RuntimeException('Registered bot task failed: '.$id);}
 echo 'platform_task=passed bot='.$id.' task='.$script.PHP_EOL;
}
