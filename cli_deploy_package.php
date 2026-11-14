<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
umask(0077);
$options=getopt('',['package:','root:']);$package=$options['package']??'';$root=$options['root']??'';$configFile=getenv('BOT_PLATFORM_CONFIG_FILE')?:'';
if(!is_file($package)||!str_starts_with($root,'/')||!is_file($configFile))throw new RuntimeException('Invalid deployment input');
$p=require $configFile;$unified=($p['version']??null)===2;$lock=null;
if($unified){
 if($p['deployment']['engineRoot']!==$root)throw new RuntimeException('Deployment target mismatch');
 $marker=$p['shared']['migrationMarker'];file_put_contents($marker,'deployment');
 $lock=fopen($p['shared']['migrationGate'],'c');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Deployment lock failed');
}
if(!is_dir($root)&&!mkdir($root,0755,true))throw new RuntimeException('Engine directory unavailable');
chmod($root,0755);
exec('tar -xzpf '.escapeshellarg($package).' -C '.escapeshellarg($root),$out,$rc);if($rc!==0)throw new RuntimeException('Package extraction failed');
// Environment points at the ONE operator-owned file; no identity appears here.
file_put_contents($root.'/.htaccess',"SetEnv BOT_PLATFORM_CONFIG_FILE ".$configFile."\n<FilesMatch \"^(cli_.*|register|retro_import|alerts)\\.php$\">\nRequire all denied\n</FilesMatch>\n");chmod($root.'/.htaccess',0644);
if($unified){
 $env=getenv();$env['BOT_PLATFORM_CONFIG_FILE']=$configFile;$env['BOT_MIGRATION_OWNER']='1';unset($env['BOT_ID'],$env['BOT_CONFIG_FILE']);
 foreach([['--schema'],['--reconcile']] as $args){$proc=proc_open(array_merge([PHP_BINARY,$root.'/cli_platform.php'],$args),[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes,$root,$env);if(!is_resource($proc)||proc_close($proc)!==0)throw new RuntimeException('Shared deployment check failed');}
 $proc=proc_open([PHP_BINARY,$root.'/cli_install_bot_guard_cron.php'],[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes,$root,$env);if(!is_resource($proc)||proc_close($proc)!==0)throw new RuntimeException('Platform scheduler installation failed');
 unlink($p['shared']['migrationMarker']);flock($lock,LOCK_UN);
 echo 'deployment=shared_active'.PHP_EOL;
}else echo 'deployment=staged_pending_shared_cutover'.PHP_EOL;
unlink($package);
