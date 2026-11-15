<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Operator-owned throughput, deterministic tenant/chat sharding, no identities. */
final class MemoryWorkerSchedule
{
    public static function options(array $settings): array
    {
        return ['workers'=>max(1,min(8,(int)($settings['workers']??1))),
            'run_seconds'=>max(1,min(300,(int)($settings['run_seconds']??50)))];
    }
    public static function shard(string $chat, int $workers): int
    {
        return (int)(hexdec(substr(hash('sha256',$chat),0,7)) % $workers);
    }
}
