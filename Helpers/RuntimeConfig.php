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
        $file = getenv('BOT_PLATFORM_CONFIG_FILE') ?: ($_SERVER['BOT_PLATFORM_CONFIG_FILE'] ?? null);
        if (!$file && PHP_SAPI !== 'cli') {
            require_once __DIR__.'/PublicEntrypoints.php';
            $file = PublicEntrypoints::installedRegistry(dirname(__DIR__));
        }
        return $file ?: (getenv('BOT_CONFIG_FILE') ?: dirname(__DIR__).'/config.php');
    }
    public static function selectBot(string $id): void
    {
        if(self::$config!==null)throw new \LogicException('A process cannot switch bot identity');
        self::$selectedBot=$id;putenv('BOT_ID='.$id);
    }
    public static function configFile(): string { return self::registryFile(); }
    public static function raw(): array
    {
        require_once __DIR__.'/PlatformConfig.php';$path=self::registryFile();$raw=PlatformConfig::readFile($path, withRevision: true);
        if(!is_array($raw))throw new \RuntimeException('Invalid configuration');
        if(isset($raw['bots'],$raw['version'])){
            require_once __DIR__.'/PlatformConfig.php';
            $id=self::$selectedBot??getenv('BOT_ID');
            if($id===false||$id==='')throw new \RuntimeException('Explicit bot identity is required');
            return PlatformConfig::forBot($raw,$id);
        }
        return $raw;
    }
    public static function shared(?array $platform = null): array
    {
        require_once __DIR__.'/PlatformConfig.php';
        $platform ??= PlatformConfig::readFile(self::registryFile());
        return isset($platform['bots']) ? ($platform['shared'] ?? []) : $platform;
    }
    public static function sharedPath(string $kind, ?array $config = null): string
    {
        $root = ($config ?? self::shared())['runtimeRoot'] ?? null;
        if(!is_string($root)||!str_starts_with($root,'/')||!in_array($kind,['cache','logs','images','data','temp'],true))throw new \RuntimeException('Invalid shared path');
        $dir=$root.'/'.$kind;if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new \RuntimeException('Shared path unavailable');return $dir;
    }
    public static function botName(array $config): string {return (string)($config['storageBotName']??('@'.($config['botName']??'')));}
    public static function logRecord(string $content, ?string $owner = null): string
    {
        require_once __DIR__.'/LogArchive.php';
        return LogArchive::record($content, $owner ?? self::botName(self::$config ?? []));
    }
    public static function load(): array
    {
        if (self::$config!==null) { return self::$config; }
        $config=self::raw();
        require_once __DIR__.'/PlatformGate.php';PlatformGate::enter($config);
        if (!is_array($config)) { throw new \RuntimeException('Invalid runtime configuration'); }
        if (($config['runtimeSettingsSource']??null)==='database') {
            require_once __DIR__.'/RuntimePolicyRepository.php';
            require_once __DIR__.'/PlatformDatabase.php';
            $repository=new RuntimePolicyRepository(PlatformDatabase::connect($config),$config['dbPrefix'],self::botName($config),$config);
            if(($config['_platformVersion']??1)===2){
                require_once __DIR__.'/SharedPlatform.php';
                SharedPlatform::seedPolicy($repository,$config);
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
