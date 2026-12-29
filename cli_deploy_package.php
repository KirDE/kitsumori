<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
umask(0077);
$options=getopt('',['package:','root:']);$package=$options['package']??'';$root=$options['root']??'';$configFile=getenv('BOT_PLATFORM_CONFIG_FILE')?:'';
if(!is_file($package)||!str_starts_with($root,'/')||!is_file($configFile))throw new RuntimeException('Invalid deployment input');
$p=require $configFile;$unified=($p['version']??null)===2;$lock=null;
if($unified&&($p['deployment']['engineRoot']??null)!==$root)throw new RuntimeException('Deployment target mismatch');
// Composer refuses to load on an unsuitable PHP version, which would stop every bot.
// Check the command line and the website before anything changes.
exec('tar -xzOf '.escapeshellarg($package).' composer.json',$manifest,$rc);
$require=$rc===0?(json_decode(implode("\n",$manifest),true)['require']??[]):[];
if(preg_match('/^>=(\d+(?:\.\d+)*)$/D',$require['php']??'',$minimum)!==1)throw new RuntimeException('Package PHP requirement unavailable');
// symfony/polyfill-mbstring requires iconv even when mbstring is loaded.
$extensions=['pdo_mysql','iconv'];
foreach(array_keys($require) as $name)if(str_starts_with($name,'ext-'))$extensions[]=substr($name,4);
$probe='<?php echo json_encode(["php"=>PHP_VERSION,"missing"=>array_values(array_filter('.var_export($extensions,true).',fn($name)=>!extension_loaded($name)))]);';
$demand=static function(string $place,?array $runtime) use($minimum):void{
 if(!isset($runtime['php'],$runtime['missing']))throw new RuntimeException($place.' PHP version could not be checked');
 if(version_compare($runtime['php'],$minimum[1],'<'))throw new RuntimeException($place.' uses PHP '.$runtime['php'].', but '.$minimum[1].' is required');
 if($runtime['missing'])throw new RuntimeException($place.' PHP lacks extensions: '.implode(', ',$runtime['missing']));
};
$demand('Command line',['php'=>PHP_VERSION,'missing'=>array_values(array_filter($extensions,fn($name)=>!extension_loaded($name)))]);
if($unified&&is_dir($root)){
 $url=$p['deployment']['webhookUrl'];$directory='runtime-check-'.bin2hex(random_bytes(16));
 try{
  // The access rules allow this file name in every directory.
  if(!mkdir($root.'/'.$directory)||file_put_contents($root.'/'.$directory.'/index.php',$probe)===false)throw new RuntimeException('Website PHP check could not be created');
  chmod($root.'/'.$directory,0755);chmod($root.'/'.$directory.'/index.php',0644);
  $ch=curl_init((str_ends_with($url,'/')?$url:dirname($url).'/').$directory.'/index.php');
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15]);
  $body=curl_exec($ch);
 }finally{@unlink($root.'/'.$directory.'/index.php');@rmdir($root.'/'.$directory);}
 $runtime=json_decode((string)$body,true);$demand('Website',is_array($runtime)?$runtime:null);
}
if($unified){
 $marker=$p['shared']['migrationMarker'];file_put_contents($marker,'deployment');
 $lock=fopen($p['shared']['migrationGate'],'c');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Deployment lock failed');
}
if(!is_dir($root)&&!mkdir($root,0755,true))throw new RuntimeException('Engine directory unavailable');
chmod($root,0755);
exec('tar -xzpf '.escapeshellarg($package).' -C '.escapeshellarg($root),$out,$rc);if($rc!==0)throw new RuntimeException('Package extraction failed');
// Environment points at the ONE operator-owned file; no identity appears here.
require_once $root.'/Helpers/PublicEntrypoints.php';
\kirde\KobametalBot\Helpers\PublicEntrypoints::install($root,$configFile);
if($unified){
 $env=getenv();$env['BOT_PLATFORM_CONFIG_FILE']=$configFile;$env['BOT_MIGRATION_OWNER']='1';unset($env['BOT_ID'],$env['BOT_CONFIG_FILE']);
 foreach([['--schema'],['--reconcile']] as $args){$proc=proc_open(array_merge([PHP_BINARY,$root.'/cli_platform.php'],$args),[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes,$root,$env);if(!is_resource($proc)||proc_close($proc)!==0)throw new RuntimeException('Shared deployment check failed');}
 $proc=proc_open([PHP_BINARY,$root.'/cli_install_bot_guard_cron.php'],[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes,$root,$env);if(!is_resource($proc)||proc_close($proc)!==0)throw new RuntimeException('Platform scheduler installation failed');
 // Prepare the external profiles while this release still runs the original collectors.
 // A failed import must leave the previous configuration and collectors operational.
 try {
     require_once $root.'/vendor/autoload.php';
     $changed = \kirde\KobametalBot\Helpers\ThemeConfigUpgrade::apply($configFile);
     echo $changed ? "theme_job_migration=applied backup=verified\n" : "theme_job_migration=unchanged\n";
 } catch (\Throwable) {
     throw new RuntimeException('Theme settings migration failed');
 } finally {
     unlink($p['shared']['migrationMarker']);
     flock($lock,LOCK_UN);
 }
 echo 'deployment=shared_active'.PHP_EOL;
}else echo 'deployment=staged_pending_shared_cutover'.PHP_EOL;
unlink($package);
