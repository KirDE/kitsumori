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
    foreach ($entries as $name) {
        if (!is_file($root.'/'.$name) || pathinfo($name,PATHINFO_EXTENSION)!=='php'
            || !(str_starts_with($name,'cli_') || in_array($name,['index.php','alerts.php','register.php','retro_import.php'],true))) { continue; }
        $plan[$name]="<?php\n// Compatibility route: all application code lives in the canonical engine.\nputenv('BOT_ID');\nputenv('BOT_CONFIG_FILE='.__DIR__.'/config.php');\nchdir(".var_export($root,true).");\nrequire ".var_export($root.'/'.$name,true).";\n";
    }
    echo 'bot='.$id.' wrappers='.count($plan).' shared_engine='.$root.' apply='.(int)$apply.PHP_EOL;
    if (!$apply) { continue; }
    $archive=$backup.'/'.$id;
    if (!mkdir($archive,0700)) { throw new RuntimeException('Cannot create bot backup'); }
    // Install entrypoints first; legacy code remains available to in-flight requests.
    foreach ($plan as $name=>$body) {
        $dest=$target.'/'.$name;
        if (is_file($dest) && file_get_contents($dest)===$body) { continue; }
        if (file_exists($dest) && !copy($dest,$archive.'/'.$name)) { throw new RuntimeException('Cannot back up entrypoint'); }
        $tmp=$dest.'.single-deploy.tmp';
        if (file_put_contents($tmp,$body)===false || !chmod($tmp,0644) || !rename($tmp,$dest)) { throw new RuntimeException('Cannot publish entrypoint'); }
    }
    // Compatibility paths are references, not installed code copies. Never follow
    // directory symlinks while archiving. Existing static-media URLs stay unchanged.
    foreach ($entries as $name) {
        if (isset($plan[$name])) { continue; }
        $dest=$target.'/'.$name;$source=$root.'/'.$name;
        if (is_link($dest) && readlink($dest)===$source) { continue; }
        if (file_exists($dest) || is_link($dest)) {
            if (!rename($dest,$archive.'/'.$name)) { throw new RuntimeException('Cannot archive legacy code'); }
        }
        if (!symlink($source,$dest)) { throw new RuntimeException('Cannot link shared engine'); }
    }
}
echo ($apply?'migration=applied backup='.$backup:'migration=plan_only').PHP_EOL;
