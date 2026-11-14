<?php

namespace kirde\KobametalBot\Helpers;

class ApiRateLimiter
{
    /**
     * Throttle concurrent requests to ensure a minimum interval between calls.
     *
     * @param string $apiName The name of the API / lock identifier.
     * @param float $minIntervalSeconds Minimum interval in seconds between calls (default: 2.0).
     */
    public static function throttle(string $apiName, float $minIntervalSeconds = 2.0): void
    {
        self::tryThrottle($apiName,$minIntervalSeconds,INF);
    }

    /** Reserve a slot only when its wait fits the caller's remaining budget. */
    public static function tryThrottle(string $apiName,float $minIntervalSeconds,float $maxWaitSeconds):bool
    {
        $lockFile=sys_get_temp_dir().'/engine_api_limit_'.md5($apiName).'.lock';
        $fp=@fopen($lockFile,'c+');if(!$fp){return true;}
        if(!flock($fp,LOCK_EX)){fclose($fp);return true;}
        rewind($fp);$allowedTime=(float)stream_get_contents($fp);$now=microtime(true);
        $wait=max(0.0,$allowedTime-$now);
        if($wait>$maxWaitSeconds){flock($fp,LOCK_UN);fclose($fp);return false;}
        $next=max($now,$allowedTime)+$minIntervalSeconds;
        ftruncate($fp,0);rewind($fp);fwrite($fp,(string)$next);fflush($fp);
        flock($fp,LOCK_UN);fclose($fp);
        if($wait>0){usleep((int)($wait*1000000));}
        return true;
    }
}
