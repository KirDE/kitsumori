<?php
declare(strict_types=1);
require_once __DIR__.'/../Helpers/RuntimeConfig.php';
use kirde\KobametalBot\Helpers\RuntimeConfig;
$n=0;
function check(bool $ok,string $why):void { global $n; if(!$ok)throw new RuntimeException($why);$n++; }
putenv('BOT_CONFIG_FILE');putenv('BOT_ID');
$root=dirname(__DIR__);
check(RuntimeConfig::configFile()===$root.'/config.php','legacy canonical default');
foreach(['kobametal','pmni2-core','prolosos'] as $id){
 putenv('BOT_ID='.$id);
 check(RuntimeConfig::configFile()===dirname($root).'/'.$id.'/config.php','explicit identity '.$id);
}
foreach(['../kobametal','unknown','prolosos/../kobametal'] as $id){
 putenv('BOT_ID='.$id);$rejected=false;
 try{RuntimeConfig::configFile();}catch(InvalidArgumentException){$rejected=true;}
 check($rejected,'reject unregistered identity');
}
putenv('BOT_ID=prolosos');putenv('BOT_CONFIG_FILE=/tmp/test.php');$rejected=false;
try{RuntimeConfig::configFile();}catch(InvalidArgumentException){$rejected=true;}
check($rejected,'ambiguous selection fails closed');
putenv('BOT_ID');check(RuntimeConfig::configFile()==='/tmp/test.php','isolated worker/config override');
putenv('BOT_CONFIG_FILE');
// Exercise the actual migration on a temporary vhost with old code and runtime data.
$base=sys_get_temp_dir().'/koba-topology-'.bin2hex(random_bytes(5));
$engine=$base.'/site/bot/kobametal';mkdir($engine,0700,true);mkdir($base.'/private',0700);
copy($root.'/cli_single_deployment.php',$engine.'/cli_single_deployment.php');
file_put_contents($engine.'/index.php',"<?php echo getenv('BOT_CONFIG_FILE'); ");
mkdir($engine.'/Helpers');file_put_contents($engine.'/Helpers/code.php','canonical');
foreach(['pmni2-core','prolosos'] as $id){
 $d=$base.'/site/bot/'.$id;mkdir($d);mkdir($d.'/Helpers');file_put_contents($d.'/Helpers/code.php','old');
 file_put_contents($d.'/config.php','old-config');file_put_contents($d.'/index.php','old-entry');
 mkdir($d.'/images');file_put_contents($d.'/images/keep','media');
}
$run=static function(string $args)use($engine):string{
 exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($engine.'/cli_single_deployment.php').' '.$args.' 2>&1',$out,$rc);
 check($rc===0,'migration execution '.implode("\n",$out));return implode("\n",$out);
};
$run('');check(!is_link($base.'/site/bot/prolosos/Helpers'),'dry run leaves code intact');
$run('--apply');$run('--apply');clearstatcache(true);
foreach(['pmni2-core','prolosos'] as $id){
 $d=$base.'/site/bot/'.$id;
 check(realpath($d.'/Helpers')===$engine.'/Helpers','single physical helper source');
 check(file_get_contents($d.'/images/keep')==='media','media preserved');
 exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($d.'/index.php'),$out,$rc);
 check($rc===0 && end($out)===$d.'/config.php','legacy entrypoint dispatch');
 check(count(glob($base.'/private/kobametal-single-deploy/*/'.$id.'/Helpers/code.php'))===1,'old source archived exactly once');
}
function removeTree(string $p):void{if(is_link($p)||!is_dir($p)){unlink($p);return;}foreach(scandir($p) as $n)if($n!=='.'&&$n!=='..')removeTree($p.'/'.$n);rmdir($p);}
removeTree($base);
echo 'single_deployment='.$n." passed\n";
