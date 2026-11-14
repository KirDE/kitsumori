<?php
declare(strict_types=1);
require_once __DIR__.'/../Helpers/RuntimeConfig.php';
use kirde\KobametalBot\Helpers\RuntimeConfig;
$n=0;
function check(bool $ok,string $why):void {global $n;if(!$ok)throw new RuntimeException($why);$n++;}
function reject(callable $f,string $why):void {try{$f();}catch(Throwable){check(true,$why);return;}check(false,$why);}
putenv('BOT_CONFIG_FILE');putenv('BOT_ID');putenv('BOT_PLATFORM_CONFIG_FILE');
$profileEnv=getenv('BOT_PROFILE_ROOT');putenv('BOT_PROFILE_ROOT');
$neutral=\kirde\KobametalBot\Helpers\BotProfile::resolve([]);
check(!$neutral['legacy_reactions']&&!$neutral['activation_required'],'neutral engine defaults');
check(!array_intersect(['game','wallet','song','eva'], $neutral['modules']),'no domain persona modules by default');
if($profileEnv!==false)putenv('BOT_PROFILE_ROOT='.$profileEnv);
$root=dirname(__DIR__);check(RuntimeConfig::configFile()===$root.'/config.php','unselected config compatibility');
$base=sys_get_temp_dir().'/engine-topology-'.bin2hex(random_bytes(5));mkdir($base,0700);
$engine=$base.'/engine';mkdir($engine);mkdir($engine.'/Helpers');mkdir($base.'/private');
foreach(['cli_single_deployment.php','cli_platform.php'] as $f)copy($root.'/'.$f,$engine.'/'.$f);
file_put_contents($engine.'/public-entrypoints.json',json_encode(['index.php','log-viewer/api.php']));
mkdir($engine.'/log-viewer');file_put_contents($engine.'/log-viewer/api.php',"<?php echo getenv('BOT_CONFIG_FILE');");file_put_contents($engine.'/log-viewer/static.txt','asset');
copy($root.'/Helpers/PlatformDeployment.php',$engine.'/Helpers/PlatformDeployment.php');
file_put_contents($engine.'/Helpers/code.php','canonical');
file_put_contents($engine.'/index.php',"<?php echo getenv('BOT_CONFIG_FILE');");
file_put_contents($engine.'/cli_fixture.php',"<?php echo 'worker='.getenv('BOT_ID').PHP_EOL;");
$p=['version'=>1,'shared'=>[],'bots'=>[],'deployment'=>['engineRoot'=>$engine,'backupRoot'=>$base.'/private/backups','routes'=>[]]];
// Twenty arbitrary identities exist only in this generated external registry.
for($i=1;$i<=20;$i++){
 $id='tenant-'.$i;$target=$base.'/routes/'.$id;
 $p['bots'][$id]=['dbPrefix'=>'tenant_'.$i.'_','runtimeRoot'=>$base.'/runtime/'.$id];$p['deployment']['routes'][$id]=$target;
 mkdir($target,0700,true);mkdir($target.'/Helpers');file_put_contents($target.'/Helpers/code.php','old');
 file_put_contents($target.'/config.php','old-config');file_put_contents($target.'/index.php','old-entry');
 mkdir($target.'/images');file_put_contents($target.'/images/keep','media');
}
$registry=$base.'/registry.php';$write=static function(array $v)use($registry){file_put_contents($registry,'<?php return '.var_export($v,true).';');};
// Parent config selector validates registry for this actual engine installation.
$selector=$p;$selector['deployment']['engineRoot']=$root;$write($selector);putenv('BOT_PLATFORM_CONFIG_FILE='.$registry);
foreach(array_keys($p['bots']) as $id){putenv('BOT_ID='.$id);check(RuntimeConfig::configFile()===$p['deployment']['routes'][$id].'/config.php','dynamic identity '.$id);}
putenv('BOT_ID=not-registered');reject(fn()=>RuntimeConfig::configFile(),'unknown identity');
putenv('BOT_ID=../../escape');reject(fn()=>RuntimeConfig::configFile(),'path traversal identity');
putenv('BOT_ID=tenant-1');putenv('BOT_CONFIG_FILE=/tmp/fixture');reject(fn()=>RuntimeConfig::configFile(),'ambiguous selectors');
putenv('BOT_ID');check(RuntimeConfig::configFile()==='/tmp/fixture','worker config override');putenv('BOT_CONFIG_FILE');
$bad=$selector;$bad['deployment']['routes']['tenant-2']=$bad['deployment']['routes']['tenant-1'];$write($bad);putenv('BOT_ID=tenant-1');reject(fn()=>RuntimeConfig::configFile(),'duplicate endpoint root');
$bad=$selector;$bad['bots']['tenant-2']['dbPrefix']=$bad['bots']['tenant-1']['dbPrefix'];$write($bad);reject(fn()=>RuntimeConfig::configFile(),'duplicate database namespace');putenv('BOT_ID');
$write($p);
$run=static function(string $script,string $args='')use($engine):string{
 exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($engine.'/'.$script).' '.$args.' 2>&1',$out,$rc);
 check($rc===0,'execution '.implode("\n",$out));return implode("\n",$out);
};
$run('cli_single_deployment.php');check(!is_link($base.'/routes/tenant-1/Helpers'),'dry run leaves code intact');
$run('cli_single_deployment.php','--apply');$run('cli_single_deployment.php','--apply');clearstatcache(true);
foreach(array_keys($p['bots']) as $id){
 $d=$p['deployment']['routes'][$id];
 check(realpath($d.'/Helpers')===$engine.'/Helpers','single physical code source');
 check(file_get_contents($d.'/images/keep')==='media','media preserved');
 $out=[];exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($d.'/index.php'),$out,$rc);
 check($rc===0&&end($out)===$d.'/config.php','entrypoint identity');
 check(count(glob($base.'/private/backups/*/'.$id.'/Helpers/code.php'))===1,'source archived once');
 $nested=[];exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($d.'/log-viewer/api.php'),$nested,$nestedRc);
 check($nestedRc===0&&end($nested)===$d.'/config.php','nested web endpoint identity');
 check(realpath($d.'/log-viewer/static.txt')===$engine.'/log-viewer/static.txt','nested resource shared');
}
$output=$run('cli_platform.php','--all cli_fixture.php');
foreach(array_keys($p['bots']) as $id)check(str_contains($output,'worker='.$id."\n"),'worker selected '.$id);
reject(fn()=>$run('cli_platform.php','--all ../escape.php'),'task traversal rejected');
putenv('BOT_PLATFORM_CONFIG_FILE');
function removeTree(string $p):void{if(is_link($p)||!is_dir($p)){unlink($p);return;}foreach(scandir($p) as $n)if($n!=='.'&&$n!=='..')removeTree($p.'/'.$n);rmdir($p);}
removeTree($base);
echo 'single_deployment='.$n." passed (20 arbitrary registry-only identities)\n";
