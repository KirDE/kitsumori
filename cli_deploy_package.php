<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
umask(0077);
$options=getopt('',['package:','root:']);$package=$options['package']??'';$root=$options['root']??'';$configFile=getenv('BOT_PLATFORM_CONFIG_FILE')?:'';
if(!is_file($package)||!str_starts_with($root,'/')||!is_file($configFile))throw new RuntimeException('Invalid deployment input');
$p=require $configFile;
if (($p['version'] ?? null) === 3) {
    // The deploy helper runs from a private temporary location before extraction.
    require_once $root.'/Helpers/PlatformConfig.php';
    $p=\kirde\KobametalBot\Helpers\PlatformConfig::readFile($configFile);
}
$unified=($p['version']??null)===2;$lock=null;
if($unified&&($p['deployment']['engineRoot']??null)!==$root)throw new RuntimeException('Deployment target mismatch');
// Composer refuses to load on an unsuitable PHP version, which would stop every bot.
// Check the command line and the website before anything changes.
exec('tar -xzOf '.escapeshellarg($package).' composer.json',$manifest,$rc);
$require=$rc===0?(json_decode(implode("\n",$manifest),true)['require']??[]):[];
if(preg_match('/^>=(\d+(?:\.\d+)*)$/D',$require['php']??'',$minimum)!==1)throw new RuntimeException('Package PHP requirement unavailable');
// symfony/polyfill-mbstring requires iconv even when mbstring is loaded.
$extensions=['pdo_mysql','iconv'];
foreach(array_keys($require) as $name)if(str_starts_with($name,'ext-'))$extensions[]=substr($name,4);
$libreGet = $unified && ($p['shared']['mediaDownloader'] ?? 'libreget') !== 'rapidapi';
$probe='<?php $runtime=["php"=>PHP_VERSION,"missing"=>array_values(array_filter('.var_export($extensions,true).',fn($name)=>!extension_loaded($name)))];';
if ($libreGet) {
    // Test the website's actual PATH and PHP functions, without running a user URL or exposing paths.
    $probe .= '$temp='.var_export(rtrim($p['shared']['runtimeRoot'], '/').'/temp',true).';';
    $probe .= <<<'PHP'
    $runtime['libreget'] = function_exists('proc_open') && function_exists('posix_kill');
    $env = ['PATH'=>(getenv('LIBREGET_BIN_DIR', true) ?: '/opt/libreget/bin').':'.(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
        'TMPDIR'=>$temp, 'FLATPAK_ID'=>'org.libreget.cli'];
    $sink = tmpfile();
    foreach (['libreget-cli','yt-dlp','node','ffmpeg','ffprobe'] as $tool) {
        if (!$runtime['libreget'] || !$sink) { $runtime['libreget'] = false; break; }
        $flag = in_array($tool,['ffmpeg','ffprobe'],true) ? '-version' : '--version';
        $child = @proc_open(['timeout','-s','KILL','5','prlimit','--',$tool,$flag],[['pipe','r'],$sink,$sink],$pipes,null,$env);
        if (!$child) { $runtime['libreget'] = false; break; }
        fclose($pipes[0]);
        $runtime['libreget'] = proc_close($child) === 0;
    }
    if ($sink) { fclose($sink); }
    PHP;
}
$probe .= 'echo json_encode($runtime);';
$demand=static function(string $place,?array $runtime) use($minimum,$libreGet):void{
 if(!isset($runtime['php'],$runtime['missing']))throw new RuntimeException($place.' PHP version could not be checked');
 if(version_compare($runtime['php'],$minimum[1],'<'))throw new RuntimeException($place.' uses PHP '.$runtime['php'].', but '.$minimum[1].' is required');
 if($runtime['missing'])throw new RuntimeException($place.' PHP lacks extensions: '.implode(', ',$runtime['missing']));
 if($libreGet && empty($runtime['libreget']))throw new RuntimeException($place.' LibreGet dependencies unavailable. See docs/downloader-api.md');
};
$process = proc_open([PHP_BINARY], [['pipe','r'],['pipe','w'],STDERR], $pipes);
if (!$process) { throw new RuntimeException('CLI preflight unavailable'); }
fwrite($pipes[0], $probe);
fclose($pipes[0]);
$cliRuntime = stream_get_contents($pipes[1]);
fclose($pipes[1]);
if (proc_close($process) !== 0) { throw new RuntimeException('CLI preflight failed'); }
$demand('Command line',json_decode($cliRuntime,true));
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
 require_once $root.'/Helpers/ReleaseFiles.php';
 $removed=\kirde\KobametalBot\Helpers\ReleaseFiles::reconcile($root,$package,$p['shared']['runtimeRoot'].'/data');
 echo 'obsolete_release_files_removed='.$removed.PHP_EOL;
 $env=getenv();$env['BOT_PLATFORM_CONFIG_FILE']=$configFile;$env['BOT_MIGRATION_OWNER']='1';unset($env['BOT_ID'],$env['BOT_CONFIG_FILE']);
 foreach([['--schema'],['--reconcile']] as $args){$proc=proc_open(array_merge([PHP_BINARY,$root.'/cli_platform.php'],$args),[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes,$root,$env);if(!is_resource($proc)||proc_close($proc)!==0)throw new RuntimeException('Shared deployment check failed');}
 $proc=proc_open([PHP_BINARY,$root.'/cli_install_bot_guard_cron.php'],[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes,$root,$env);if(!is_resource($proc)||proc_close($proc)!==0)throw new RuntimeException('Platform scheduler installation failed');
 unlink($p['shared']['migrationMarker']);flock($lock,LOCK_UN);
 echo 'deployment=shared_active'.PHP_EOL;
}else echo 'deployment=staged_pending_shared_cutover'.PHP_EOL;
unlink($package);
