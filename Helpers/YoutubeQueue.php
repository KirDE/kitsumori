<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Modules\InstagramModule;
use RuntimeException;

/** One private spool. Only the server knows which bot, chat and message own a job. */
final class YoutubeQueue
{
    // Bound the metadata spool separately from the broker's download budgets.
    private const PER_REQUESTER = 32;
    private const PER_CHAT = 64;
    private const PER_BOT = 128;
    private const PLATFORM = 256;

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
        // A short Threads link must reach the NAS without a server-side lookup.
        if (ChatSettings::mediaFeature($url) === 'media_threads') {
            $url = MediaLink::normalize($url) ?? '';
            $link = MediaLink::threadsPost($url) ?? MediaLink::threadsShortLink($url);
            if ($link === null || strlen($link) > 2048) { throw new RuntimeException('Invalid Threads link'); }
            return $link;
        }
        if (ChatSettings::mediaFeature($url) !== 'media_youtube') {
            throw new RuntimeException('Expected one YouTube video');
        }
        return LibreGetSource::resolve($url);
    }

    /** A Telegram sender can use several chats and bots. Legacy items may only identify the chat. */
    private static function requester(array $item): string
    {
        $source = $item['download_source'] ?? [];
        $id = $item['requester_id'] ?? $source['sender_chat']['id'] ?? $source['from']['id'] ?? null;
        if (!is_int($id) || $id === 0) { $id = (int)$item['chat_id']; }
        return hash('sha256', 'telegram:'.$id);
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
            'bot_name'=>$owner, 'requester'=>self::requester($item),
            'chat_id'=>(int)$item['chat_id'], 'message_id'=>(int)$item['message_id'],
            'message_thread_id'=>$item['message_thread_id'] ?? null,
            'time'=>(int)($item['time'] ?? 1), 'url'=>$item['url'], 'canonical'=>self::canonical($item['url']),
            'retry'=>$retry, 'attempts'=>0, 'expires_at'=>null, 'download_source'=>[],
        ];
        if (ChatSettings::mediaFeature($job['canonical']) === 'media_threads') {
            $job['service'] = 'threads';
        }
        foreach (['chat','sender_chat'] as $field) {
            if (isset($source[$field]['type'])) {
                $job['download_source'][$field] = ['type'=>$source[$field]['type']];
            }
        }
        if (!empty($source['is_automatic_forward'])) { $job['download_source']['is_automatic_forward'] = true; }

        // CacheHelper locks are bot-scoped. All producers must hold the same lock
        // from the capacity check through the atomic publication of the new job.
        $lock = fopen("$dir/admission.lock", 'c');
        if (!$lock) { throw new RuntimeException('YouTube queue unavailable'); }
        try {
            if (!flock($lock, LOCK_EX)) { throw new RuntimeException('YouTube queue unavailable'); }
            $total = $bot = $chat = $requester = 0;
            foreach (new \FilesystemIterator($dir) as $entry) {
                if ($entry->getExtension() !== 'job') { continue; }
                ++$total;
                $raw = @file_get_contents($entry->getPathname());
                if ($raw === false) { continue; } // Concurrent completion.
                $other = json_decode($raw, true);
                if (!isset($other['bot_name'], $other['chat_id'], $other['message_id'])) { continue; }
                if (($other['requester'] ?? self::requester($other)) === $job['requester']) { ++$requester; }
                if ($other['bot_name'] !== $job['bot_name']) { continue; }
                ++$bot;
                if ($other['chat_id'] !== $job['chat_id']) { continue; }
                ++$chat;
                if ($other['message_id'] === $job['message_id'] && ($other['canonical'] ?? null) === $job['canonical']) {
                    return true;
                }
            }
            if ($requester >= self::PER_REQUESTER || $chat >= self::PER_CHAT
                || $bot >= self::PER_BOT || $total >= self::PLATFORM) { return false; }
            $id = sprintf('%016d', (int)(microtime(true) * 1e6)).'-'.bin2hex(random_bytes(16));
            self::write("$dir/$id.job", $job);
            return true;
        } finally {
            fclose($lock);
        }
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
        $threads = ChatSettings::mediaFeature($job['canonical']) === 'media_threads';
        $download = null;
        $retryable = true;
        $failure = $threads ? 'Unable to prepare public Threads media.' : 'Unable to prepare a public YouTube video.';
        if ($module->youtubeAllowed($job)) {
            if (!is_dir($ready) && $job['attempts'] < 3) {
                // Start the deadline on first dispatch. Never extend an existing deadline.
                $job['expires_at'] ??= time() + 86400;
                ++$job['attempts'];
                self::write($path, $job);
                return $threads ? ['threads'=>parse_url($job['canonical'], PHP_URL_PATH)]
                    : ['video'=>substr($job['canonical'], -11)];
            }
            $split = is_file("$ready/video") || is_file("$ready/audio");
            if ($threads && is_file("$ready/failure")) {
                $reason = file_get_contents("$ready/failure");
                $retryable = $reason !== 'region';
                $failure = match ($reason) {
                    'region' => 'Threads restricts access to this post in the download region.',
                    'rate' => 'Threads rate limited the request. Retry later.',
                    'redirect' => 'Could not resolve the Threads link. Send the direct post link.',
                    'missing' => 'Threads did not return the requested post data. Retry later.',
                    'media' => 'No supported public media found in this Threads post.',
                    default => $failure,
                };
            } elseif ($threads && is_file("$ready/album.json")) {
                try {
                    $download = LibreGet::prepareThreadsAlbum($ready, $job);
                } catch (\Throwable) {
                    $bot->log('threads_processing=failed');
                }
            } elseif (!$threads && ($split || is_file("$ready/media"))) {
                try {
                    $title = file_get_contents("$ready/title");
                    $video = LibreGetJob::withSlot(RuntimeConfig::sharedPath('temp', RuntimeConfig::load()),
                        static function (LibreGetJob $slot) use ($ready, $split): array {
                            $item = $split
                                ? LibreGetMedia::prepareYoutube("$ready/video", $slot, "$ready/audio")
                                : LibreGetMedia::prepareYoutube("$ready/media", $slot);
                            $item['path'] = MediaStorage::storeDownloadedVideoFile(bin2hex(random_bytes(16)).'.mp4', $item['path']);
                            return $item;
                        });
                    $download = ['resolved_url'=>$job['canonical'], 'media'=>[$video], 'title'=>$title];
                } catch (\Throwable) {
                    $bot->log('youtube_processing=failed');
                }
            }
        }
        // A crash after this point can have an ambiguous Telegram result. Do not replay.
        if (!rename($path, "$dir/$id.sending")) { throw new RuntimeException('Cannot reserve delivery'); }
        $module->finishNas($job, $download, $failure, $retryable);
        unlink("$dir/$id.sending");
        return ['done'=>true];
    }
}
