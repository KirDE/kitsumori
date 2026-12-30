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
             'b'=>['botName'=>'nameB', 'storageBotName'=>'ownerB', 'botApiToken'=>'token-b'],
             'c'=>['botName'=>'nameC', 'storageBotName'=>'ownerC', 'botApiToken'=>'token-c']]];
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
        protected function downloadWithLibreGet(string $url, int $requesterId, int $chatId): array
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
    checkNas($job['attempts'] === 0 && $job['expires_at'] === null && $module->youtubeAllowed($job),
        'Offline waiting has no processing deadline');
    checkNas(!$module->youtubeAllowed(array_replace($job, ['attempts'=>1])), 'Only unstarted jobs can wait without a deadline');
    checkNas(!$module->youtubeAllowed(array_replace($job, ['expires_at'=>time()-1])), 'Honor legacy deadlines before dispatch');
    $job['time'] = time() - 172800;
    checkNas(YoutubeQueue::process($dir, $id, $job, $bot) === ['video'=>'TEST1234567'], 'Dispatch after a long outage');
    $job = $load($id);
    checkNas($job['attempts'] === 1 && $job['expires_at'] > time() + 86390 && $module->youtubeAllowed($job),
        'Persist the first attempt and processing deadline before dispatch');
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

    // Exercise the real bounded runner and storage with deterministic, offline tool doubles.
    file_put_contents("$root/ffprobe", <<<'SH'
#!/bin/sh
for last do :; done
codec=$(head -c 16 "$last")
case "$codec" in
  'invalid media') exit 1;;
  h264|vp9) echo '{"streams":[{"codec_type":"video","codec_name":"'$codec'","width":1920,"height":1080}]}'; exit;;
  aac|opus) echo '{"streams":[{"codec_type":"audio","codec_name":"'$codec'"}]}'; exit;;
esac
case "$last" in
  */media) video=vp9; audio=opus;;
  *) video=h264; audio=aac;;
esac
echo '{"streams":[{"codec_type":"video","codec_name":"'$video'","width":120,"height":60,"duration":2},{"codec_type":"audio","codec_name":"'$audio'"}],"format":{"format_name":"mp4"}}'
SH);
    file_put_contents("$root/ffmpeg", <<<'SH'
#!/bin/sh
for arg do
    case "$last" in -c:v) v="$arg";; -c:a) a="$arg";; -preset) preset="$arg";; esac
    last="$arg"
done
if [ "$v" = libx264 ] && [ "$preset" != veryfast ]; then exit 6; fi
case "$*" in
  *"-protocol_whitelist file -format_whitelist mov,matroska,webm -i "*/video" -protocol_whitelist file -format_whitelist mov,matroska,webm -i "*/audio" -map 0:V:0 -map 1:a:0 "*" -movflags +faststart "*)
    printf '%s/%s' "$v" "$a" > "$last"; exit;;
  *"-protocol_whitelist file "*" -c:v libx264 "*" -c:a aac "*" -movflags +faststart "*) ;;
  *" -i "*/compatible" -map "*" -c:v copy -c:a copy "*) ;;
  *) exit 5;;
esac
printf processed > "$last"
SH);
    chmod("$root/ffmpeg",0700);
    chmod("$root/ffprobe",0700);
    file_put_contents("$root/compatible", 'fixture');
    LibreGetJob::withSlot($root, static function (LibreGetJob $slot) use ($root): void {
        $item = \kirde\KobametalBot\Helpers\LibreGetMedia::prepareYoutube("$root/compatible", $slot);
        checkNas(is_file($item['path']), 'Copy compatible video and audio');
        file_put_contents("$root/video", 'h264');
        $large = fopen("$root/audio", 'wb');
        fwrite($large, 'aac');
        ftruncate($large, \kirde\KobametalBot\Instagram::TELEGRAM_VIDEO_LIMIT_BYTES - 4);
        fclose($large);
        try {
            \kirde\KobametalBot\Helpers\LibreGetMedia::prepareYoutube("$root/video", $slot, "$root/audio");
            throw new LogicException('Combined input limit was ignored');
        } catch (LengthException) {}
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
    $bot->userId = 92;
    $module->handleCallback('retry_insta_5', ['message'=>['chat'=>['id'=>-999],'message_id'=>23,'reply_to_message'=>$msg]]);
    $id = $next();
    checkNas($load($id)['retry'] === 5 && $load($id)['message_thread_id'] === 8, 'Manual retry preserves budget and topic');
    $retryKey = $load($id)['requester'];
    checkNas($retryKey !== $job['requester'], 'Charge the person pressing Retry, not the original channel');
    mkdir("$dir/$id.ready");
    YoutubeQueue::process($dir, $id, $load($id), $bot);
    checkNas(count($bot->errors) === 2 && !isset($bot->errors[1]['reply_markup']), 'No more retries');

    $cache = new CacheHelper();
    $cache->set('pending_quota_downloads', [['chat_id'=>-44, 'message_id'=>17, 'time'=>time(),
        'download_source'=>[], 'url'=>$url, 'message_thread_id'=>9]], 600);
    $module->processPendingDownloads();
    $id = $next();
    checkNas($load($id)['chat_id'] === -44 && $load($id)['message_thread_id'] === 9
        && $load($id)['requester'] !== $retryKey && !$cache->get('pending_quota_downloads'),
        'Migrate pending work without borrowing the current user');
    $legacy = $load($id);
    unset($legacy['requester']);
    file_put_contents("$dir/$id.job", json_encode($legacy, JSON_THROW_ON_ERROR));
    for ($message = 18; $message <= 49; ++$message) {
        checkNas(YoutubeQueue::enqueue(array_replace($legacy, ['message_id'=>$message]), 0, 'ownerA') === ($message <= 48),
            'Older jobs without requester metadata count toward the source chat fallback');
    }
    $bot->since = time()+1;
    foreach (glob("$dir/*.job") as $path) {
        $id = basename($path, '.job');
        YoutubeQueue::process($dir, $id, $load($id), $bot);
    }
    checkNas(!glob("$dir/*.job") && count($bot->errors) === 2 && count($bot->sent) === 2, 'Disabled work discarded silently');

    $failedBot = new NasBot($config);
    $failedBot->chatId = -321;
    $failedBot->messageId = 24;
    (new InstagramModule($failedBot))->instaDownload($canonical);
    $id = $next();
    mkdir("$dir/$id.ready");
    file_put_contents("$dir/$id.ready/title", 'Fixture');
    file_put_contents("$dir/$id.ready/media", 'invalid media');
    checkNas(YoutubeQueue::process($dir, $id, $load($id), $failedBot) === ['done'=>true]
        && !file_exists("$dir/$id.job") && !file_exists("$dir/$id.sending"), 'Retire failed media preparation');
    checkNas(!$failedBot->sent && !$failedBot->claims && count($failedBot->errors) === 1
        && json_decode($failedBot->errors[0]['reply_markup'], true)['inline_keyboard'][0][0]['callback_data'] === 'retry_insta',
        'Probe failure sends no video, releases the claim and offers Retry');

    $pairBot = new NasBot($config);
    $pairBot->chatId = -321;
    $pairBot->messageId = 40;
    foreach ([
        ['h264','aac','copy/copy'], ['h264','opus','copy/aac'],
        ['vp9','aac','libx264/copy'], ['vp9','opus','libx264/aac'],
        ['h264',null,null], ['h264','vp9',null], ['aac','opus',null],
    ] as [$picture, $sound, $expected]) {
        ++$pairBot->messageId;
        (new InstagramModule($pairBot))->instaDownload($canonical);
        $id = $next();
        mkdir("$dir/$id.ready");
        file_put_contents("$dir/$id.ready/title", 'Split fixture');
        file_put_contents("$dir/$id.ready/video", $picture);
        if ($sound !== null) { file_put_contents("$dir/$id.ready/audio", $sound); }
        checkNas(YoutubeQueue::process($dir, $id, $load($id), $pairBot) === ['done'=>true], 'Retire pair');
        if ($expected === null) {
            checkNas(!$pairBot->sent && isset($pairBot->errors[0]['reply_markup']), 'Reject incomplete or mismatched tracks');
        } else {
            checkNas(!$pairBot->errors && count($pairBot->sent) === 1 && $pairBot->sent[0][3] === $expected,
                "Choose codecs independently for $picture and $sound");
        }
        $pairBot->sent = $pairBot->errors = [];
    }

    $bot->since = 0;
    $bot->chatId = -101;
    // Three ordinary messages from the same user arrive before the first download finishes.
    for ($i = 0; $i < 3; ++$i) {
        $bot->messageId = 25 + $i;
        $request = ['chat'=>['id'=>-101,'type'=>'supergroup'], 'message_id'=>$bot->messageId, 'from'=>['id'=>92],
            'date'=>time() - 12 + $i * 6, 'text'=>"https://youtu.be/SYNTHETIC0$i"];
        $bot->incomingMessage = new IncomingMessage('fixture', json_encode(['message'=>$request]));
        $module->handle($bot->incomingMessage, []);
        if ($i === 0) {
            $id = $next();
            checkNas(YoutubeQueue::process($dir, $id, $load($id), $bot) === ['video'=>'SYNTHETIC00'], 'Busy NAS');
        }
    }
    $requests = array_map(fn($path) => $load(basename($path, '.job')), glob("$dir/*.job"));
    checkNas(array_column($requests, 'message_id') === [25,26,27] && array_column($requests, 'attempts') === [1,0,0]
        && count($bot->errors) === 2 && count($module->local) === 1, 'Keep the third request without Retry or fallback');
    $bot->since = time()+1;
    foreach (glob("$dir/*.job") as $path) {
        $id = basename($path, '.job');
        YoutubeQueue::process($dir, $id, $load($id), $bot);
    }
    $bot->since = 0;
    $bot->messageId = 30;
    $links = array_map(fn($i) => "https://youtu.be/SYNTHETIC0$i", range(0, 9));
    $burst = ['chat'=>['id'=>-101,'type'=>'supergroup'], 'message_id'=>30, 'from'=>['id'=>92],
        'text'=>implode(' ', $links).' '.YoutubeQueue::canonical($links[0])];
    $bot->incomingMessage = new IncomingMessage('fixture', json_encode(['message'=>$burst]));
    $module->handle($bot->incomingMessage, []);
    $files = glob("$dir/*.job");
    $queued = array_map(fn($path) => $load(basename($path, '.job'))['canonical'], $files);
    checkNas($queued === array_map(YoutubeQueue::canonical(...), $links)
        && count($bot->errors) === 2 && count($module->local) === 1,
        'Queue every distinct video in one message without Retry, duplicates or provider fallback');
    $first = $load($next());
    checkNas($first['requester'] === $retryKey && !isset($first['download_source']['from']),
        'The same person has one budget across messages and retries');
    $admit = static fn(int $chat, int $user) => YoutubeQueue::enqueue([
        'url'=>$canonical, 'message_id'=>$user, 'chat_id'=>$chat, 'requester_id'=>$user, 'time'=>time(),
    ], 0, 'ownerA');
    foreach (range(1, 32 - count($links)) as $i) { checkNas($admit(-200-$i, 92), 'Backlog across chats'); }
    checkNas(!$admit(-102, 92), 'Changing chat cannot bypass the requester limit');
    // An edit adds one new video while the requester is at the storage limit.
    $burst['text'] .= ' '.$canonical;
    $bot->incomingMessage = new IncomingMessage('fixture', json_encode(['message'=>$burst]));
    $module->handle($bot->incomingMessage, []);
    checkNas(count(glob("$dir/*.job")) === 32 && count($bot->errors) === 3
        && isset($bot->errors[2]['reply_markup']) && count($module->local) === 1
        && $bot->claimSourceMessageAction('media_download', $canonical)
        && !$bot->claimSourceMessageAction('media_download', YoutubeQueue::canonical($links[9])),
        'Real storage refusal offers Retry and releases only the rejected link');
    $bot->releaseSourceMessageAction('media_download', $canonical);
    foreach (range(1, 64 - count($links)) as $i) { checkNas($admit(-101, 1000+$i), 'Backlog within a chat'); }
    checkNas(!$admit(-101, 95), 'Chat limit across users');
    foreach (range(1, 128 - count(glob("$dir/*.job"))) as $i) { checkNas($admit(-300-$i, 2000+$i), 'Backlog across users'); }
    checkNas(!$admit(-401, 96), 'Bot limit across chats');

    // Independent PHP processes have immutable platform identities. The first
    // producer tries the same user on another bot, then leaves one free slot.
    $producer = static function (string $botId, int ...$users): array {
        $code = <<<'PHP'
require 'vendor/autoload.php';
use kirde\KobametalBot\Helpers\{RuntimeConfig, YoutubeQueue};
$owner = RuntimeConfig::botName(RuntimeConfig::load());
echo "ready\n";
foreach (array_slice($argv, 1) as $user) {
    echo (int)YoutubeQueue::enqueue(['chat_id'=>-(int)$user, 'message_id'=>1, 'requester_id'=>(int)$user,
        'url'=>'https://youtu.be/TEST1234567', 'time'=>time()], 0, $owner);
}
PHP;
        $proc = proc_open([PHP_BINARY, '-r', $code, ...array_map('strval', $users)],
            [1=>['pipe','w']], $pipes, dirname(__DIR__), ['BOT_ID'=>$botId] + getenv());
        checkNas(is_resource($proc) && fgets($pipes[1]) === "ready\n", 'Producer started');
        return [$proc, $pipes[1]];
    };
    $result = static function (array $child): string {
        [$proc, $out] = $child;
        $value = stream_get_contents($out);
        fclose($out);
        checkNas(proc_close($proc) === 0, 'Producer finished');
        return $value;
    };
    checkNas($result($producer('b', 92, ...range(3001, 3127))) === '0'.str_repeat('1', 127), 'One requester budget across bots');
    $lock = fopen("$dir/admission.lock", 'c');
    checkNas(flock($lock, LOCK_EX), 'Hold admission until both contenders start');
    $left = $producer('b', 301);
    $right = $producer('c', 302);
    flock($lock, LOCK_UN);
    fclose($lock);
    $race = [$result($left), $result($right)];
    sort($race);
    checkNas($race === ['0','1'] && count(glob("$dir/*.job")) === 256, 'Exactly one producer takes the last slot');
    checkNas(YoutubeQueue::enqueue($first, 0, 'ownerA') && count(glob("$dir/*.job")) === 256,
        'An identical source stays idempotent at capacity');
    unlink($files[0]);
    checkNas($module->retryDownload($burst['text']) === true && count(glob("$dir/*.job")) === 256
        && !$bot->claimSourceMessageAction('media_download', $canonical),
        'Completion frees capacity for Retry of only the rejected link');
    echo "youtube_queue=passed\n";
} finally {
    LibreGetJob::remove($root);
}
