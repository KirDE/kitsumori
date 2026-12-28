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

    /**
     * Productive chats can consume multiple batches per run. A failed chat gets
     * one attempt per dispatch, even if its peers have a long backfill queue.
     */
    public static function rotate(array $chats, int $turn, float $deadline, callable $saveTurn,
        callable $process, callable $reportFailure): int
    {
        $failed=[];
        $idle=0;
        $count=count($chats);
        while ($idle<$count && microtime(true)<$deadline) {
            $chat=$chats[$turn % $count];
            $saveTurn(++$turn);
            $idle++;
            if (isset($failed[$chat]))continue;
            try {
                if ($process($chat))$idle=0;
            } catch (\Throwable $error) {
                $failed[$chat]=true;
                $reportFailure($chat,$error);
            }
        }
        return count($failed);
    }
}
