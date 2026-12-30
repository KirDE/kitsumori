<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Modules\InstagramModule;
use RuntimeException;

/** One private spool. Only the server knows which bot, chat and message own a job. */
final class YoutubeQueue
{
    public static function directory(array $shared): string
    {
        $dir = RuntimeConfig::sharedPath('data', $shared).'/youtube';
        if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
            throw new RuntimeException('YouTube queue unavailable');
        }
        return $dir;
    }

    public static function canonical(string $url): string
    {
        if (ChatSettings::mediaFeature($url) !== 'media_youtube') {
            throw new RuntimeException('Expected one YouTube video');
        }
        return LibreGetSource::resolve($url);
    }

    public static function enqueue(array $item, int $retry, string $owner): bool
    {
        $config = RuntimeConfig::load();
        if (!isset($config['youtubeNas']) || RuntimeConfig::botName($config) !== $owner) {
            throw new RuntimeException('Invalid YouTube job owner');
        }
        $dir = self::directory($config);
        $source = $item['download_source'] ?? [];
        $job = [
            'bot_name'=>$owner,
            'chat_id'=>(int)$item['chat_id'], 'message_id'=>(int)$item['message_id'],
            'message_thread_id'=>$item['message_thread_id'] ?? null,
            'time'=>(int)($item['time'] ?? 1), 'url'=>$item['url'], 'canonical'=>self::canonical($item['url']),
            'retry'=>$retry, 'attempts'=>0, 'expires_at'=>time()+86400, 'download_source'=>[],
        ];
        foreach (['chat','sender_chat'] as $field) {
            if (isset($source[$field]['type'])) {
                $job['download_source'][$field] = ['type'=>$source[$field]['type']];
            }
        }
        if (!empty($source['is_automatic_forward'])) { $job['download_source']['is_automatic_forward'] = true; }

        return (new CacheHelper())->withLock('youtube_admission', static function () use ($dir, $job): bool {
            $total = $chat = 0;
            foreach (glob($dir.'/*.job') as $path) {
                $raw = @file_get_contents($path);
                if ($raw === false) { continue; } // Concurrent completion.
                $other = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
                if ($other['bot_name'] !== $job['bot_name']) { continue; }
                ++$total;
                if ($other['chat_id'] !== $job['chat_id']) { continue; }
                ++$chat;
                if ($other['message_id'] === $job['message_id'] && $other['url'] === $job['url']) { return true; }
            }
            if ($chat >= 10 || $total >= 100) { return false; }
            $id = sprintf('%016d', (int)(microtime(true) * 1e6)).'-'.bin2hex(random_bytes(16));
            self::write("$dir/$id.job", $job);
            return true;
        });
    }

    private static function write(string $path, array $job): void
    {
        $bytes = json_encode($job, JSON_THROW_ON_ERROR);
        $tmp = $path.'.tmp';
        try {
            if (file_put_contents($tmp, $bytes) !== strlen($bytes) || !rename($tmp, $path)) {
                throw new RuntimeException('Cannot persist YouTube job');
            }
        } finally {
            if (is_file($tmp)) { unlink($tmp); }
        }
    }

    public static function owner(array $platform, string $name): string
    {
        $matches = [];
        foreach ($platform['bots'] as $id=>$record) {
            if (RuntimeConfig::botName($record) === $name) { $matches[] = (string)$id; }
        }
        if (count($matches) !== 1) { throw new RuntimeException('Unknown YouTube job owner'); }
        return $matches[0];
    }

    /** Called under the single dispatcher lease, in a fresh bot-scoped PHP process. */
    public static function process(string $dir, string $id, array $job, Bot $bot): array
    {
        if ($bot->botName !== $job['bot_name'] || self::canonical($job['url']) !== $job['canonical']) {
            throw new RuntimeException('Invalid job owner or source');
        }
        $module = new InstagramModule($bot);
        $path = "$dir/$id.job";
        $ready = "$dir/$id.ready";
        $video = null;
        $title = '';
        if ($module->youtubeAllowed($job)) {
            if (!is_dir($ready) && $job['attempts'] < 3) {
                ++$job['attempts'];
                self::write($path, $job);
                return ['video'=>substr($job['canonical'], -11)];
            }
            if (is_file("$ready/media")) {
                try {
                    $title = file_get_contents("$ready/title");
                    $video = LibreGetJob::withSlot(RuntimeConfig::sharedPath('temp', RuntimeConfig::load()),
                        static function (LibreGetJob $slot) use ($ready): array {
                            $item = LibreGetMedia::prepareYoutube("$ready/media", $slot);
                            $item['path'] = MediaStorage::storeDownloadedVideoFile(bin2hex(random_bytes(16)).'.mp4', $item['path']);
                            return $item;
                        });
                } catch (Throwable) {
                    $bot->log('youtube_processing=failed');
                }
            }
        }
        // A crash after this point can have an ambiguous Telegram result. Do not replay.
        if (!rename($path, "$dir/$id.sending")) { throw new RuntimeException('Cannot reserve delivery'); }
        $module->finishYoutube($job, $video, $title);
        unlink("$dir/$id.sending");
        return ['done'=>true];
    }
}
