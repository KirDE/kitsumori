<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/vendor/autoload.php';

use kirde\KobametalBot\{Bot, IncomingMessage};
use kirde\KobametalBot\Helpers\{CacheHelper, LibreGetJob, PlatformConfig, RuntimeConfig, YoutubeQueue};
use kirde\KobametalBot\Modules\InstagramModule;

function checkNas(bool $condition, string $reason): void
{
    if (!$condition) { throw new RuntimeException($reason); }
}

class NasBot extends Bot
{
    public array $claims = [], $sent = [], $errors = [];
    public int $since = 0;
    public bool $channels = true;
    public function downloadSourceAllowed(?array $message = null, int|string|null $chatId = null): bool
    {
        return $this->channels || !isset($message['sender_chat']);
    }
    public function chatMediaEnabled(string $url, int|string|null $chatId = null, int $createdAt = 0): bool
    {
        return !$createdAt || $createdAt >= $this->since;
    }
    public function claimSourceMessageAction(string $action, string $payload): bool
    {
        $key = "$this->chatId/$this->messageId/$action/$payload";
        if (isset($this->claims[$key])) { return false; }
        return $this->claims[$key] = true;
    }
    public function releaseSourceMessageAction(string $action, string $payload): void
    {
        unset($this->claims["$this->chatId/$this->messageId/$action/$payload"]);
    }
    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string { return $key; }
    public function log($text) {}
    public function sendChatAction($action = 'typing', $params = []) {}
    public function sendVideo($path, $params = [])
    {
        $this->sent[] = [$this->chatId, $this->messageId, $params, file_get_contents($path)];
        return ['ok'=>true];
    }
    public function sendMessage($message, $params = []) { $this->errors[] = $params; }
    public function editMessageText($chatId, $messageId, string $text, array $params = []) {}
    public function deleteMessage($chatId, $messageId) {}
}

$root = sys_get_temp_dir().'/nas-test-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$platform = ['version'=>2, 'shared'=>['dbPrefix'=>'fixture_', 'runtimeRoot'=>$root,
    'youtubeNas'=>['port'=>10240, 'path'=>'/fixture', 'token'=>str_repeat('k', 48)]],
    'deployment'=>['webhookUrl'=>'https://example.invalid/fixture'],
    'bots'=>['a'=>['botName'=>'nameA', 'storageBotName'=>'ownerA', 'botApiToken'=>'token-a'],
             'b'=>['botName'=>'nameB', 'storageBotName'=>'ownerB', 'botApiToken'=>'token-b']]];
putenv('BOT_PLATFORM_CONFIG_FILE='.$root.'/config.php');
putenv('BOT_ID=a');
putenv('LIBREGET_BIN_DIR='.$root);
file_put_contents($root.'/config.php', '<?php return '.var_export($platform,true).';');
try {
    $config = RuntimeConfig::load();
    $bot = new NasBot($config);
    $bot->chatId = -321;
    $bot->messageId = 12;
    $dir = YoutubeQueue::directory($config);
    $module = new class($bot) extends InstagramModule {
        public array $local = [];
        protected function downloadWithLibreGet(string $url): array
        {
            $this->local[] = $url;
            return ['media'=>[['type'=>'video','path'=>__FILE__]]];
        }
    };
    $url = 'https://youtu.be/TEST1234567?list=private&si=tracking';
    $canonical = 'https://www.youtube.com/watch?v=TEST1234567';
    $msg = ['message_id'=>12, 'chat'=>['id'=>-321,'type'=>'supergroup','title'=>'private'],
        'sender_chat'=>['id'=>-55,'type'=>'channel'], 'is_topic_message'=>true,'message_thread_id'=>8,
        'text'=>"$url $canonical https://youtu.be/bad https://unknown.youtube.com/watch?v=TEST1234567"];
    $bot->incomingMessage = new IncomingMessage('fixture', json_encode(['message'=>$msg]));
    $module->handle($bot->incomingMessage, []);
    $module->instaDownload($canonical);
    $jobs = glob("$dir/*.job");
    checkNas(count($jobs) === 1 && !$module->local && !$bot->sent && !$bot->errors, 'Canonical claim and deferred delivery');
    $id = basename($jobs[0], '.job');
    $load = static fn(string $id) => json_decode(file_get_contents("$dir/$id.job"), true, flags: JSON_THROW_ON_ERROR);
    $job = $load($id);
    checkNas($job['bot_name'] === 'ownerA' && $job['canonical'] === $canonical
        && !preg_match('/private|tracking|token|sender_id/', json_encode($job)), 'Minimal context');
    checkNas(YoutubeQueue::owner($platform, $job['bot_name']) === 'a', 'Owner from platform');
    $foreign = new InstagramModule(new NasBot(PlatformConfig::forBot($platform, 'b')));
    checkNas(!$foreign->youtubeAllowed($job), 'Never deliver to another bot');
    $bad = $platform;
    $bad['bots']['b']['youtubeNas'] = [];
    try { PlatformConfig::forBot($bad, 'b'); throw new LogicException('Per-bot override accepted'); }
    catch (RuntimeException) {}
    checkNas(!$module->youtubeAllowed(array_replace($job, ['expires_at'=>time()-1])), 'Discard stale work');
    $bot->channels = false;
    checkNas(!$module->youtubeAllowed($job), 'Recheck channel policy');
    $bot->channels = true;
    $bot->since = time()+1;
    checkNas(!$module->youtubeAllowed($job), 'Respect active_since');
    $bot->since = 0;
    checkNas(YoutubeQueue::process($dir, $id, $job, $bot) === ['video'=>'TEST1234567'] && $load($id)['attempts'] === 1,
        'Persist attempt before dispatch');

    // Exercise the real bounded runner and storage with deterministic, offline tool doubles.
    file_put_contents("$root/ffprobe", <<<'SH'
#!/bin/sh
for last do :; done
case "$last" in
  */media) video=vp9; audio=opus;;
  *) video=h264; audio=aac;;
esac
echo '{"streams":[{"codec_type":"video","codec_name":"'$video'","width":120,"height":60,"duration":2},{"codec_type":"audio","codec_name":"'$audio'"}],"format":{"format_name":"mp4"}}'
SH);
    file_put_contents("$root/ffmpeg", <<<'SH'
#!/bin/sh
case "$*" in
  *"-protocol_whitelist file "*" -c:v libx264 "*" -c:a aac "*" -movflags +faststart "*) ;;
  *" -i "*/compatible" -map "*" -c:v copy -c:a copy "*) ;;
  *) exit 5;;
esac
for last do :; done
printf processed > "$last"
SH);
    chmod("$root/ffmpeg",0700);
    chmod("$root/ffprobe",0700);
    file_put_contents("$root/compatible", 'fixture');
    LibreGetJob::withSlot($root, static function (LibreGetJob $slot) use ($root): void {
        $item = \kirde\KobametalBot\Helpers\LibreGetMedia::prepareYoutube("$root/compatible", $slot);
        checkNas(is_file($item['path']), 'Copy compatible video and audio');
    });
    mkdir("$dir/$id.ready");
    file_put_contents("$dir/$id.ready/title", 'A &amp; B <item>');
    file_put_contents("$dir/$id.ready/media", 'fixture');
    $bot->chatId = -999;
    $bot->messageId = 22;
    checkNas(YoutubeQueue::process($dir, $id, $load($id), $bot) === ['done'=>true], 'Consume completed result');
    checkNas(count($bot->sent) === 1 && !$bot->errors && !file_exists("$dir/$id.job"), 'One server-side delivery');
    [$chat, $message, $params, $data] = $bot->sent[0];
    checkNas([$chat,$message,$params['message_thread_id'],$data] === [-321,12,8,'processed']
        && $params['reply'] && $params['width'] === '120' && str_contains($params['caption'],'&lt;item&gt;')
        && $bot->chatId === -999 && $bot->messageId === 22, 'Server reply context, escaped caption and processed video');

    $module->instaDownload("https://instagram.com/p/fixture/ $url");
    checkNas($module->local === ['https://instagram.com/p/fixture/'] && count($bot->sent) === 2, 'Other provider unchanged');
    $next = static fn() => basename(glob("$dir/*.job")[0], '.job');
    $id = $next();
    for ($i=0; $i<3; $i++) {
        checkNas(YoutubeQueue::process($dir, $id, $load($id), $bot) === ['video'=>'TEST1234567'], 'Reconnect');
    }
    checkNas(YoutubeQueue::process($dir, $id, $load($id), $bot) === ['done'=>true] && count($bot->errors) === 1, 'Bound disconnect retries');
    $msg['message_id'] = 22;
    $msg['text'] = $url;
    $module->handleCallback('retry_insta_5', ['message'=>['chat'=>['id'=>-999],'message_id'=>23,'reply_to_message'=>$msg]]);
    $id = $next();
    checkNas($load($id)['retry'] === 5 && $load($id)['message_thread_id'] === 8, 'Manual retry preserves budget and topic');
    mkdir("$dir/$id.ready");
    YoutubeQueue::process($dir, $id, $load($id), $bot);
    checkNas(count($bot->errors) === 2 && !isset($bot->errors[1]['reply_markup']), 'No more retries');

    $cache = new CacheHelper();
    $cache->set('pending_quota_downloads', [['chat_id'=>-44, 'message_id'=>17, 'time'=>time(),
        'download_source'=>[], 'url'=>$url, 'message_thread_id'=>9]], 600);
    $module->processPendingDownloads();
    $id = $next();
    checkNas($load($id)['chat_id'] === -44 && $load($id)['message_thread_id'] === 9
        && !$cache->get('pending_quota_downloads'), 'Migrate pending work with original destination');
    $bot->since = time()+1;
    YoutubeQueue::process($dir, $id, $load($id), $bot);
    checkNas(!glob("$dir/*.job") && count($bot->errors) === 2 && count($bot->sent) === 2, 'Disabled work discarded silently');

    for ($i=1; $i<=11; $i++) {
        checkNas(YoutubeQueue::enqueue(array_replace($job, ['message_id'=>$i]), 0, 'ownerA') === ($i <= 10), 'Chat limit');
    }
    echo "youtube_queue=passed\n";
} finally {
    LibreGetJob::remove($root);
}
