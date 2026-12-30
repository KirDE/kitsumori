<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Deployment topology is private operator configuration, never a source-code inventory. */
final class PlatformDeployment
{
    public static function read(?string $file=null): array
    {
        $file??=getenv('BOT_PLATFORM_CONFIG_FILE')?:'';
        if (!str_starts_with($file,'/')||!is_file($file)) { throw new \RuntimeException('External platform registry unavailable'); }
        require_once __DIR__.'/PlatformConfig.php';$p=PlatformConfig::readFile($file, withRevision: true);
        if (!is_array($p)||!in_array($p['version']??null,[1,2],true)||!is_array($p['bots']??null)||!$p['bots']||!is_array($p['deployment']??null)) {
            throw new \RuntimeException('Invalid external platform registry');
        }
        foreach (['engineRoot','backupRoot'] as $key) { self::absolute($p['deployment'][$key]??null); }
        if (realpath($p['deployment']['engineRoot'])!==realpath(dirname(__DIR__))) { throw new \RuntimeException('Registry engine root does not match this installation'); }
        if($p['version']===2){
            require_once __DIR__.'/PlatformConfig.php';
            self::absolute($p['shared']['runtimeRoot']??null);
            if(!preg_match('/^[A-Za-z0-9_]*$/D',$p['shared']['dbPrefix']??''))throw new \RuntimeException('Invalid common table prefix');
            if(!str_starts_with($p['deployment']['webhookUrl']??'','https://')||isset($p['deployment']['routes']))throw new \RuntimeException('Exactly one invoker URL is required');
            $secrets=[];$names=[];
            foreach($p['bots'] as $id=>$record){
                $c=PlatformConfig::forBot($p,(string)$id);$secret=$c['webhookSecret']??'';$name=$c['storageBotName']??('@'.$c['botName']);
                if($secret===''||isset($secrets[hash('sha256',$secret)])||isset($names[$name]))throw new \RuntimeException('Duplicate or missing identity');
                $secrets[hash('sha256',$secret)]=true;$names[$name]=true;
            }
            $p['_registryFile']=$file;return $p;
        }
        $paths=[];$prefixes=[];$runtimeRoots=[];
        foreach ($p['bots'] as $id=>$bot) {
            $id = (string)$id;
            if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/D',$id)||!is_array($bot)) { throw new \RuntimeException('Invalid registered identity'); }
            $path=$p['deployment']['routes'][$id]??null;self::absolute($path);
            if (isset($paths[$path])) { throw new \RuntimeException('Duplicate endpoint root'); }$paths[$path]=true;
            self::absolute($bot['runtimeRoot']??null);
            if(isset($runtimeRoots[$bot['runtimeRoot']])){throw new \RuntimeException('Duplicate runtime root');}
            $runtimeRoots[$bot['runtimeRoot']]=true;
            if(str_starts_with($p['deployment']['backupRoot'].'/',$path.'/')){throw new \RuntimeException('Rollback archive must not be inside a public route');}
            $prefix=$bot['dbPrefix']??null;
            if (!is_string($prefix)||!preg_match('/^[A-Za-z0-9_]*$/D',$prefix)||isset($prefixes[$prefix])) { throw new \RuntimeException('Invalid or duplicate bot database namespace'); }$prefixes[$prefix]=true;
        }
        if (array_diff(array_keys($p['deployment']['routes']??[]),array_keys($p['bots']))) { throw new \RuntimeException('Unregistered route'); }
        $p['_registryFile']=$file;
        return $p;
    }
    private static function absolute(mixed $path): void
    {
        if (!is_string($path)||!str_starts_with($path,'/')||str_contains($path,"\0")||preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$path)||str_ends_with($path,'/')) {
            throw new \RuntimeException('Invalid deployment path');
        }
    }
    public static function configFile(array $platform,string $id): string
    {
        if (!isset($platform['bots'][$id])||(($platform['version']??1)===1&&!isset($platform['deployment']['routes'][$id]))) { throw new \InvalidArgumentException('Unknown registered bot'); }
        if(($platform['version']??1)===2)return $platform['_registryFile'];
        return $platform['deployment']['routes'][$id].'/config.php';
    }
}
