<?php
declare(strict_types=1);
// One-time topology migration. No Telegram API calls, database writes or cron edits.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$apply=in_array('--apply',$argv,true);
$root=__DIR__;
require_once $root.'/Helpers/PlatformDeployment.php';
$platform=\kirde\KobametalBot\Helpers\PlatformDeployment::read();
$private=$platform['deployment']['backupRoot'];
// The private vhost directory is outside the public document root.
if (!is_dir(dirname($private))) { throw new RuntimeException('Private vhost directory unavailable'); }
$publicEntries=json_decode(file_get_contents($root.'/public-entrypoints.json'),true,512,JSON_THROW_ON_ERROR);
$publicDirectories=[];foreach($publicEntries as $entry){if(str_contains($entry,'/'))$publicDirectories[explode('/',$entry)[0]]=true;}
$entries=array_filter(scandir($root), static fn($n)=>$n!=='.' && $n!=='..'
    && !in_array($n,['config.php','.youtube-api-key','.env','.git','images','songs','logs','data','dumps','insta'],true));
$backup=$private.'/'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));
if ($apply && !mkdir($backup,0700,true)) { throw new RuntimeException('Cannot create private rollback archive'); }
$lock=fopen($private.'.lock','c');
if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) { throw new RuntimeException('Migration already running'); }
foreach (array_keys($platform['bots']) as $id) {
    $target=$platform['deployment']['routes'][$id];
    if ($target===$root) { continue; }
    if (!is_dir($target) && $apply && !mkdir($target,0755,true)) { throw new RuntimeException('Cannot create bot endpoint'); }
    // Retain the same registry and identity, but resolve helper code from the sole engine.
    $config="<?php\nrequire_once ".var_export($root.'/Helpers/PlatformConfig.php',true).";\nreturn \\kirde\\KobametalBot\\Helpers\\PlatformConfig::load(".var_export($platform['_registryFile'],true).", ".var_export($id,true).");\n";
    $plan=['config.php'=>$config];
    $scripts=array_values(array_unique(array_merge($publicEntries,array_values(array_filter($entries,static fn($n)=>str_starts_with($n,'cli_')&&pathinfo($n,PATHINFO_EXTENSION)==='php')))));
    foreach ($scripts as $name) {
        if (!is_file($root.'/'.$name)) { continue; }
        $plan[$name]="<?php\n// Fixed route to the universal engine.\nputenv('BOT_ID');\nputenv('BOT_CONFIG_FILE='.".var_export($target.'/config.php',true).");\nchdir(".var_export($root,true).");\nrequire ".var_export($root.'/'.$name,true).";\n";
    }
    echo 'bot='.$id.' wrappers='.count($plan).' shared_engine='.$root.' apply='.(int)$apply.PHP_EOL;
    if (!$apply) { continue; }
    $archive=$backup.'/'.$id;
    if (!mkdir($archive,0700)) { throw new RuntimeException('Cannot create bot backup'); }
    foreach (array_keys($publicDirectories) as $dir) {
        $dest=$target.'/'.$dir;
        if (!is_file($dest.'/.engine-route') || is_link($dest)) {
            if (file_exists($dest)||is_link($dest)) {
                if(!rename($dest,$archive.'/'.$dir)){throw new RuntimeException('Cannot archive routed directory');}
            }
            if(!mkdir($dest,0755,true)||file_put_contents($dest.'/.engine-route',$root)===false){throw new RuntimeException('Cannot create routed directory');}
        }
    }
    // Install entrypoints first; legacy code remains available to in-flight requests.
    foreach ($plan as $name=>$body) {
        $dest=$target.'/'.$name;
        if(!is_dir(dirname($dest))&&!mkdir(dirname($dest),0755,true)){throw new RuntimeException('Cannot create entrypoint directory');}
        if(!is_dir(dirname($archive.'/'.$name))&&!mkdir(dirname($archive.'/'.$name),0700,true)){throw new RuntimeException('Cannot create nested backup');}
        if (is_file($dest) && file_get_contents($dest)===$body) { continue; }
        if (file_exists($dest) && !copy($dest,$archive.'/'.$name)) { throw new RuntimeException('Cannot back up entrypoint'); }
        $tmp=$dest.'.single-deploy.tmp';
        if (file_put_contents($tmp,$body)===false || !chmod($tmp,0644) || !rename($tmp,$dest)) { throw new RuntimeException('Cannot publish entrypoint'); }
    }
    $linkResources=function(string $relative)use(&$linkResources,$root,$target,$archive,$plan):void{
        foreach(scandir($root.'/'.$relative) as $name){
            if($name==='.'||$name==='..')continue;
            $path=$relative.'/'.$name;if(isset($plan[$path]))continue;
            $source=$root.'/'.$path;$dest=$target.'/'.$path;
            $nested=false;foreach(array_keys($plan) as $entry)if(str_starts_with($entry,$path.'/')){$nested=true;break;}
            if($nested){if(!is_dir($dest)&&!mkdir($dest,0755,true))throw new RuntimeException('Nested route directory');$linkResources($path);continue;}
            if(is_link($dest)&&readlink($dest)===$source)continue;
            if(file_exists($dest)||is_link($dest)){
                if(!is_dir(dirname($archive.'/'.$path))&&!mkdir(dirname($archive.'/'.$path),0700,true))throw new RuntimeException('Resource backup directory');
                if(!rename($dest,$archive.'/'.$path))throw new RuntimeException('Resource backup');
            }
            if(!symlink($source,$dest))throw new RuntimeException('Shared public resource link');
        }
    };
    foreach(array_keys($publicDirectories) as $dir)$linkResources($dir);
    // Compatibility paths are references, not installed code copies. Never follow
    // directory symlinks while archiving. Existing static-media URLs stay unchanged.
    foreach ($entries as $name) {
        if (isset($plan[$name])||isset($publicDirectories[$name])) { continue; }
        $dest=$target.'/'.$name;$source=$root.'/'.$name;
        if (is_link($dest) && readlink($dest)===$source) { continue; }
        if (file_exists($dest) || is_link($dest)) {
            if (!rename($dest,$archive.'/'.$name)) { throw new RuntimeException('Cannot archive legacy code'); }
        }
        if (!symlink($source,$dest)) { throw new RuntimeException('Cannot link shared engine'); }
    }
}
echo ($apply?'migration=applied backup='.$backup:'migration=plan_only').PHP_EOL;
