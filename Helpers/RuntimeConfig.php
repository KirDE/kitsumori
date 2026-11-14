<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** One immutable configuration per PHP request/worker; no message-selected tenant. */
require_once __DIR__.'/BotProfile.php';

final class RuntimeConfig
{
    private static ?array $config=null;
    private static ?string $selectedBot=null;
    public static function registryFile(): string
    {
        return getenv('BOT_PLATFORM_CONFIG_FILE') ?: ($_SERVER['BOT_PLATFORM_CONFIG_FILE']??(getenv('BOT_CONFIG_FILE')?:dirname(__DIR__).'/config.php'));
    }
    public static function selectBot(string $id): void
    {
        if(self::$config!==null)throw new \LogicException('A process cannot switch bot identity');
        self::$selectedBot=$id;putenv('BOT_ID='.$id);
    }
    public static function configFile(): string { return self::registryFile(); }
    public static function raw(): array
    {
        require_once __DIR__.'/PlatformConfig.php';$path=self::registryFile();$raw=PlatformConfig::readFile($path);
        if(!is_array($raw))throw new \RuntimeException('Invalid configuration');
        if(isset($raw['bots'],$raw['version'])){
            require_once __DIR__.'/PlatformConfig.php';
            $id=self::$selectedBot??(getenv('BOT_ID')?:null);
            if($id===null)throw new \RuntimeException('Explicit bot identity is required');
            return PlatformConfig::forBot($raw,$id);
        }
        return $raw;
    }
    public static function shared(): array
    {
        require_once __DIR__.'/PlatformConfig.php';$p=PlatformConfig::readFile(self::registryFile());
        return isset($p['bots'])?($p['shared']??[]):$p;
    }
    public static function sharedPath(string $kind): string
    {
        $c=self::shared();$root=$c['runtimeRoot']??null;
        if(!is_string($root)||!str_starts_with($root,'/')||!in_array($kind,['cache','logs','images','data','temp'],true))throw new \RuntimeException('Invalid shared path');
        $dir=$root.'/'.$kind;if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new \RuntimeException('Shared path unavailable');return $dir;
    }
    public static function botName(array $config): string {return (string)($config['storageBotName']??('@'.($config['botName']??'')));}
    public static function load(): array
    {
        if (self::$config!==null) { return self::$config; }
        $config=self::raw();
        require_once __DIR__.'/PlatformGate.php';PlatformGate::enter($config);
        if (!is_array($config)) { throw new \RuntimeException('Invalid runtime configuration'); }
        if (($config['runtimeSettingsSource']??null)==='database') {
            require_once __DIR__.'/RuntimePolicyRepository.php';
            $pdo=new \PDO('mysql:host=localhost;dbname=ingress_missions;charset=utf8mb4',$config['dbUser'],$config['dbPass']);
            $identity=(string)($config['storageBotName']??('@'.($config['botName']??'')));
            $repository=new RuntimePolicyRepository($pdo,$config['dbPrefix'],$identity);
            if(($config['_platformVersion']??1)===2 && $repository->get(0)===null){
                $initial=$config['initialRuntimePolicy']??null;
                if(!is_array($initial))throw new \RuntimeException('New bot needs initialRuntimePolicy in the single configuration');
                $repository->write(0,$initial,0,0);
            }
            $config['runtimePolicies']=$repository->all();
            $config=RuntimePolicy::forChat($config,0);
        }
        BotProfile::resolve($config);
        if (isset($config['timezone']) && !date_default_timezone_set($config['timezone'])) { throw new \InvalidArgumentException('Invalid instance timezone'); }
        return self::$config=$config;
    }
    public static function path(string $kind, string $legacy): string
    {
        $file=self::configFile();
        if (self::$config===null && !is_file($file)) { return $legacy; }
        $config=self::load();
        if (empty($config['runtimeRoot'])) { return $legacy; }
        if (!in_array($kind,['cache','logs','images','data','temp'],true) || !str_starts_with($config['runtimeRoot'],'/')) {
            throw new \InvalidArgumentException('Invalid runtime path');
        }
        $dir=rtrim($config['runtimeRoot'],'/').'/'.$kind;
        if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) { throw new \RuntimeException('Runtime directory unavailable'); }
        return $dir;
    }
}
