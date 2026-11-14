<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** One immutable configuration per PHP request/worker; no message-selected tenant. */
require_once __DIR__.'/BotProfile.php';

final class RuntimeConfig
{
    private static ?array $config=null;
    /** Identity comes only from deployment environment, never request input. */
    public static function configFile(): string
    {
        $id=getenv('BOT_ID');
        if ($id!==false && $id!=='') {
            if (!in_array($id,['kobametal','pmni2-core','prolosos'],true)) {
                throw new \InvalidArgumentException('Unknown deployment bot');
            }
            if (getenv('BOT_CONFIG_FILE')) {
                throw new \InvalidArgumentException('Ambiguous bot selection');
            }
            return dirname(__DIR__,2).'/'.$id.'/config.php';
        }
        return getenv('BOT_CONFIG_FILE') ?: dirname(__DIR__).'/config.php';
    }
    public static function load(): array
    {
        if (self::$config!==null) { return self::$config; }
        $path=self::configFile();
        $config=require $path;
        if (!is_array($config)) { throw new \RuntimeException('Invalid runtime configuration'); }
        if (($config['runtimeSettingsSource']??null)==='database') {
            require_once __DIR__.'/RuntimePolicyRepository.php';
            $pdo=new \PDO('mysql:host=localhost;dbname=ingress_missions;charset=utf8mb4',$config['dbUser'],$config['dbPass']);
            $identity=(string)($config['storageBotName']??('@'.$config['botName']));
            $config['runtimePolicies']=(new RuntimePolicyRepository($pdo,$config['dbPrefix'],$identity))->all();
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
