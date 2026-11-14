<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;
final class PlatformGate
{
    private static $handle=null;
    public static function enter(array $config):void
    {
        if(self::$handle!==null||getenv('BOT_MIGRATION_OWNER')==='1'||empty($config['migrationGate']))return;
        $marker=$config['migrationMarker']??($config['migrationGate'].'.paused');
        $f=fopen($config['migrationGate'],'c');
        if(!$f||!flock($f,LOCK_SH|LOCK_NB)||is_file($marker)){
            if(PHP_SAPI!=='cli'){http_response_code(503);header('Retry-After: 30');}
            exit;
        }
        self::$handle=$f;
    }
}
