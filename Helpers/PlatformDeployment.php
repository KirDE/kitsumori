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
        $p=(static fn($f)=>require $f)($file);
        if (!is_array($p)||($p['version']??null)!==1||!is_array($p['bots']??null)||!$p['bots']||!is_array($p['deployment']??null)) {
            throw new \RuntimeException('Invalid external platform registry');
        }
        foreach (['engineRoot','backupRoot'] as $key) { self::absolute($p['deployment'][$key]??null); }
        if (realpath($p['deployment']['engineRoot'])!==realpath(dirname(__DIR__))) { throw new \RuntimeException('Registry engine root does not match this installation'); }
        $paths=[];$prefixes=[];$runtimeRoots=[];
        foreach ($p['bots'] as $id=>$bot) {
            if (!is_string($id)||!preg_match('/^[a-z0-9][a-z0-9_-]*$/D',$id)||!is_array($bot)) { throw new \RuntimeException('Invalid registered identity'); }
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
        if (!isset($platform['bots'][$id],$platform['deployment']['routes'][$id])) { throw new \InvalidArgumentException('Unknown registered bot'); }
        return $platform['deployment']['routes'][$id].'/config.php';
    }
}
