<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\{Bot,Instagram};
use kirde\KobametalBot\Helpers\RapidApiLog;
use kirde\KobametalBot\Modules\InstagramModule;
$n=0;function recoveryCheck(bool $ok,string $why):void{global $n;if(!$ok)throw new RuntimeException($why);$n++;}
class RecoveryBot extends Bot {
 public array $claims=[],$releases=[],$sent=[],$edited=[],$deleted=[],$photos=[],$videos=[],$groups=[];
 public mixed $reply=['ok'=>true];
 public function __construct(){$this->chatId=-123;$this->messageId=1;}
 private function key($action,$url):string{return $this->chatId.':'.$this->messageId.':'.$action.':'.$url;}
 public function chatMediaEnabled(string $url,int|string|null $chatId=null,int $createdAt=0):bool{return true;}
 public function claimSourceMessageAction(string $action,string $url):bool{$k=$this->key($action,$url);if(isset($this->claims[$k]))return false;$this->claims[$k]=true;return true;}
 public function releaseSourceMessageAction(string $action,string $url):void{unset($this->claims[$this->key($action,$url)]);$this->releases[]=[$this->chatId,$this->messageId];}
 public function sendPhoto($path,$params=[]){$this->photos[]=$path;return $this->reply;}
 public function sendVideo($path,$params=[]){$this->videos[]=$path;return $this->reply;}
 public function sendMediaGroup(array $paths,$params=[]){$this->groups[]=$paths;return $this->reply;}
 public function sendChatAction($action='typing',$params=[]){}
 public function sendMessage($text,$params=[]){$this->sent[]=$text;}
 public function editMessageText($chatId,$messageId,string $text,array $params=[]){$this->edited[]=$text;}
 public function deleteMessage($chatId,$messageId){$this->deleted[]=$messageId;}
 public function t(string $key,array $params=[],int|string|null $chatId=null):string{$s=$key;foreach($params as $k=>$v)$s.=' '.$k.'='.$v;return $s;}
 public function log($text){}
}
class RecoveryDownloader extends Instagram {
 public function __construct(public array $fixture,public array $media){}
 public function getMeta(){return $this->fixture;}
 public function downloadAllMedia():array{return $this->media;}
}
class RecoveryModule extends InstagramModule {
 public array $fixture=['success'=>false,'unsupported'=>true,'message'=>'not found'];public array $media=[['type'=>'photo','path'=>'fixture.jpg']];
 public array $steps=[];
 protected function waitBeforeRetry(int $seconds):void{$this->steps[]=[end($this->bot->edited),$seconds];}
 protected function createInstagram($url):Instagram{$this->steps[]='download';return new RecoveryDownloader($this->fixture,$this->media);}
}
// The first callback can initialize RuntimeConfig. Never cache an operator's local settings.
$originalTimezone = date_default_timezone_get();
$root=sys_get_temp_dir().'/post-retry-'.bin2hex(random_bytes(5));mkdir($root,0700);$config=$root.'/config.php';
$settings = ['mediaDownloader'=>'rapidapi','instaDownloaderRapidApiKeys' => ['verified-one', 'verified-two'], 'runtimeRoot' => $root,
    'storageBotName' => 'downloader-fixture', 'timezone' => 'Pacific/Auckland'];
file_put_contents($config, '<?php return '.var_export($settings, true).';');
putenv('BOT_PLATFORM_CONFIG_FILE');
putenv('BOT_CONFIG_FILE='.$config);
$b=new RecoveryBot();$m=new RecoveryModule($b);$url='https://www.instagram.com/p/DfTpQCKIaR0/?rpxt=fixture';
$m->instaDownload($url);recoveryCheck($b->claims===[]&&count($b->sent)===1&&str_contains($b->sent[0],'not found'),'missing response reports failure and does not permanently claim a post');
$m->fixture=['success'=>true,'title'=>'','links'=>[]];$b->reply=['ok'=>false,'description'=>'Bad Request: PHOTO_INVALID'];$m->instaDownload($url);
recoveryCheck($b->claims===[]&&count($b->photos)===1&&str_contains(end($b->sent),'PHOTO_INVALID'),'photo rejection releases claim and reports real Telegram error');
$b->reply=['ok'=>true];$m->instaDownload($url);recoveryCheck(count($b->photos)===2&&count($b->claims)===1,'same source can recover and success is retained');
$m->instaDownload($url);recoveryCheck(count($b->photos)===2,'confirmed delivery still deduplicated');
$b=new RecoveryBot();$m=new RecoveryModule($b);$m->fixture=['success'=>true,'title'=>''];$b->reply=null;$m->instaDownload($url);
recoveryCheck($b->claims===[]&&count($b->sent)===1,'unconfirmed empty response is a failure, not completion');
$callback=['message'=>['chat'=>['id'=>-123],'message_id'=>2,'reply_to_message'=>['message_id'=>1,'text'=>$url]]];
$b->reply=['ok'=>false,'description'=>'HTTP 413 upload rejected'];$m->handleCallback('retry_insta_2',$callback);
recoveryCheck($m->steps===['download',['downloads.retrying count=2',30],'download'],'initial download is immediate and retry waits after showing progress');
recoveryCheck($b->deleted===[]&&str_contains(end($b->edited),'413')&&str_contains(end($b->edited),'count=2'),'failed callback retains error/count and does not delete warning');
$b->reply=['ok'=>true];$m->handleCallback('retry_insta_3',$callback);
recoveryCheck($b->deleted===[2]&&count($b->claims)===1,'successful callback records delivery and removes error');
$m->steps=[];
$m->handleCallback('retry_insta_6',$callback);
recoveryCheck($m->steps===[],'exhausted callback neither waits nor downloads');
$callbackMany=$callback;
$callbackMany['message']['reply_to_message']['text'].=' https://instagram.com/reel/fixture/';
$m->fixture=['success'=>false,'message'=>'missing'];
$m->handleCallback('retry_insta',$callbackMany);
recoveryCheck($m->steps===[['downloads.retrying count=1',30],'download'] && $b->deleted===[2],'retry skips delivered link, waits once and keeps the failed link actionable');
$b=new RecoveryBot();$m=new RecoveryModule($b);$m->fixture=['success'=>true,'title'=>''];$m->media=[['type'=>'video','path'=>'fixture.mp4','width'=>10,'height'=>10,'duration'=>1]];$b->reply=['ok'=>false,'description'=>'VIDEO_INVALID'];$m->instaDownload($url);
recoveryCheck(count($b->videos)===1&&$b->claims===[]&&str_contains(end($b->sent),'VIDEO_INVALID'),'video upload failure preserved too');
$m->media=[['type'=>'photo','path'=>'one.jpg'],['type'=>'photo','path'=>'two.jpg']];$b->reply=['ok'=>false,'description'=>'ALBUM_INVALID'];$m->instaDownload($url);
recoveryCheck(count($b->groups)===1&&$b->claims===[]&&str_contains(end($b->sent),'ALBUM_INVALID'),'album rejection does not commit a source');
$b=new RecoveryBot();$m=new RecoveryModule($b);$pending=new ReflectionMethod($m,'retryPendingItem');
$pending->invoke($m,['url'=>$url,'chat_id'=>-999,'message_id'=>5,'time'=>1]);
recoveryCheck(end($b->releases)===[-999,5]&&$b->chatId===-123&&$b->messageId===1,'pending content failure releases the correct original scope');

class TransientPost extends Instagram {
 public array $calls=[];public array $responses=[];public int $index=0;
 public array $delays=[];
 protected function waitBeforeRetry(int $seconds):void{$this->delays[]=[count($this->calls),$seconds];}
 public array $events = [];
 public array $times = [];
 public bool $writeLog = false;
 public function log($text) {
    $this->events[] = $text;
    if ($this->writeLog) { parent::log($text); }
 }
 protected function metadataTime(): int { return array_shift($this->times) ?? parent::metadataTime(); }
 protected function throttleMetadata():void{}
 protected function requestMetadata(string $url, string $key): array {
    $this->calls[] = $key;
    return $this->responses[min($this->index++, count($this->responses) - 1)];
 }
}

function readRapidApiReport(string $path): array
{
    $script = dirname(__DIR__).'/scripts/rapidapi-monthly-report.php';
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' '.escapeshellarg($path), $lines, $status);
    recoveryCheck($status === 0, 'monthly report reads the local log');
    return json_decode(implode("\n", $lines), true, flags: JSON_THROW_ON_ERROR);
}

try{
 $story = new TransientPost('https://instagram.com/stories/fixture.user/18446744073709551615/?igsh=share');
 $story->responses = [['{"metadata":{"additionalData":{"pk":18446744073709551615}},'
    .'"contents":[{"images":[{"url":"https://media.example/story.jpg"}]}]}', 200, 0]];
 recoveryCheck($story->getMeta()['success'] && count($story->calls) === 1,
    'A numeric Story ID beyond signed 64-bit survives the raw RapidAPI response without rounding');
 $missing = ['{"error":{"code":"not_found","message":"temporarily not found","details":{"retry":true}}}', 200, 0];
 $success = ['{"error":null,"metadata":{"pk":18446744073709551619,"extra":{}},'
    .'"contents":[{"images":[{"url":"https://media.example/photo.jpg"}],"videos":['
    .'{"url":"https://media.example/hd.mp4","metadata":{"width":1280}},'
    .'{"url":"https://media.example/sd.mp4","metadata":{"width":640}}]}]}', 200, 0];
 $busyBot = new RecoveryBot();
 $busyModule = new RecoveryModule($busyBot);
 $busyModule->fixture = ['success'=>true,'title'=>''];
 $held = Instagram::tryRetryDelay(function () use ($missing, $success, $busyBot, $busyModule, $callback): void {
    $other = new TransientPost('https://instagram.com/p/another/');
    $other->responses = [$missing, $success];
    recoveryCheck($other->getMeta()['error_code'] === 'not_found' && count($other->calls) === 1 && !$other->delays,
        'occupied slot preserves the initial failure without an early automatic retry');
    recoveryCheck($busyModule->handleCallback('retry_insta_5', $callback) && !$busyModule->steps
        && !$busyBot->edited && !$busyBot->deleted, 'busy callback keeps the last button without waiting or downloading');
 });
 recoveryCheck($held, 'a free slot admits a retry');
 $busyModule->handleCallback('retry_insta_5', $callback);
 recoveryCheck($busyModule->steps === [['downloads.retrying count=5',30],'download'] && $busyBot->deleted === [2],
    'the same last button works after release and still waits before downloading');
 $d=new TransientPost($url);$d->responses=[$missing,$success];recoveryCheck($d->getMeta()['success']&&$d->calls===['verified-one','verified-one'],'one transient Instagram miss rechecked on the SAME verified key');
 recoveryCheck($d->delays===[[1,30]],'not_found waits once between requests');
 $d=new TransientPost($url);$d->responses=[['{"error":{"code":"unavailable","message":"temporary"}}',200,0],$success];
 recoveryCheck($d->getMeta()['success']&&$d->delays===[[1,30]],'unavailable waits once between requests');
 $d=new TransientPost($url);$d->responses=[$missing];recoveryCheck(!$d->getMeta()['success']&&count($d->calls)===2,'repeated missing response bounded at two calls');
 $d=new TransientPost($url);$d->responses=[['{"error":{"code":"signin_required","message":"private"}}',200,0]];recoveryCheck(!$d->getMeta()['success']&&count($d->calls)===1,'private/sign-in response not retried');
 $d=new TransientPost('https://www.facebook.com/reel/123/');$d->responses=[$missing];recoveryCheck(!$d->getMeta()['success']&&count($d->calls)===1,'content recheck does not change other platforms');
 $alerts=new class extends RecoveryBot {
    public array $notices=[];
    public function getState($state){return 'verified-two';}
    public function setState($state,$value){}
    public function sendToDev($message,$originalUrl=null){$this->notices[]=[$message,$originalUrl];}
 };
 $module=new class($alerts) extends RecoveryModule {
    public array $responses=[];
    public TransientPost $downloader;
    protected function createInstagram($url):Instagram {
        $d=new class($url,$this->bot) extends TransientPost {
            public function downloadAllMedia():array{return [['type'=>'photo','path'=>'fixture.jpg']];}
        };
        $d->responses=$this->responses;
        return $this->downloader = $d;
    }
 };
 $quota = ['{"message":"MONTHLY quota exceeded for verified-one","headers":{"Authorization":"Bearer fixture-auth","X-RapidAPI-Key":"verified-two"}}', 429, 0];
 $module->responses=[$quota];
 $module->handleCallback('retry_insta_4',$callback);
 recoveryCheck($alerts->notices===[['RapidAPI: #2 (monthly quota) → #1 (monthly quota). No usable keys left.',null]],'manual retry sends one safe exhaustion summary in actual slot order');
 $pending->invoke($module,['url'=>$url,'chat_id'=>-123,'message_id'=>1,'time'=>1]);
 recoveryCheck(count($alerts->notices)===1,'queue recheck does not repeat exhaustion alerts');
 recoveryCheck(count($module->downloader->events) === 2
    && array_column($module->downloader->events, 'limit') === ['monthly_quota', 'monthly_quota'],
    'both attempts in a background recheck are logged');
 $module->responses=[$quota,$success];
 $module->instaDownload($url);
 recoveryCheck(count($alerts->photos)===1&&($alerts->notices[1]??null)===['RapidAPI: #2 (monthly quota) → #1 (success).',null],'successful rotation notifies and delivers');
 $module->responses=[$missing];
 $alerts->messageId=2;
 $module->retryDownload($url);
 recoveryCheck(count($alerts->notices)===2,'content retries do not notify');

 $january = $root.'/logs/instaLog_2026-01.txt';
 $february = $root.'/logs/instaLog_2026-02.txt';
 $start = strtotime('2026-01-15T00:00:00Z');
 $d = new TransientPost($url);
 $d->writeLog = true;
 $d->responses = [$quota, $missing, $success];
 $d->times = range($start, $start + 5);
 recoveryCheck($d->getMeta()['success'] && $d->calls === ['verified-one', 'verified-two', 'verified-two'],
    'one lookup exercises rotation followed by a same-key retry');
 recoveryCheck($d->delays===[[2,30]],'only the same-key retry waits during a lookup with rotation');
 [$one, $two, $retry] = array_column($d->events, 'key_id');
 $rows = array_map(
    static fn(string $line): array => json_decode(substr($line, 20), true, flags: JSON_THROW_ON_ERROR),
    file($january),
 );
 $lookupId = $rows[0]['lookup_id'];
 recoveryCheck($rows === $d->events && preg_match('/^[0-9a-f]{32}$/D', $lookupId) === 1
    && array_column($rows, 'lookup_id') === array_fill(0, 3, $lookupId)
    && array_column($rows, 'attempt_number') === [1, 2, 3]
    && array_column($rows, 'attempt_type') === ['initial', 'rotation', 'same_key_retry']
    && array_column($rows, 'key_slot') === [1, 2, 2]
    && $d->rotationNotice() === 'RapidAPI: #1 (monthly quota) → #2 (success).',
    'mixed lookup is ordered and correlated in the written log using the notice slots');
 recoveryCheck($one !== $two && $two === $retry && array_column($d->events, 'success') === [false, false, true],
    'telemetry attributes all three outcomes to the credentials actually used');
 $quotaBody = json_decode($rows[0]['response_body'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
 recoveryCheck(str_contains($quotaBody['message'] ?? '', 'MONTHLY quota exceeded') && $rows[0]['http_status'] === 429
    && ($rows[1]['response_body'] ?? null) === $missing[0] && ($rows[2]['response_body'] ?? null) === $success[0],
    'rotation, provider error and retry preserve their own full responses including all variants and the original numeric ID');
 recoveryCheck(array_column($d->events, 'bot_name') === array_fill(0, 3, 'downloader-fixture'),
    'each attempt keeps the configured storage identity');

 // Simulate a fresh worker reading a reordered pool from the same config.
 $runtimeConfig = new ReflectionProperty(\kirde\KobametalBot\Helpers\RuntimeConfig::class, 'config');
 $settings['instaDownloaderRapidApiKeys'] = array_reverse($settings['instaDownloaderRapidApiKeys']);
 file_put_contents($config, '<?php return '.var_export($settings, true).';');
 $runtimeConfig->setValue(null, null);
 $d = new TransientPost($url);
 $d->writeLog = true;
 $plain = "Per-second rate limit\n2026-01-15 00:00:07;".json_encode($rows[2], JSON_THROW_ON_ERROR);
 $d->responses = [[$plain, 429, 0]];
 $d->times = [$start + 6, $start + 7];
 $d->getMeta();
 recoveryCheck($d->events[0]['response_body'] === $plain && count(file($january)) === 4,
    'multiline non-JSON text remains a single attempt even when it contains a log-like line');
 recoveryCheck($d->calls === ['verified-two'] && $d->events[0]['key_id'] === $two
    && $d->events[0]['limit'] === 'rate_limit' && $d->events[0]['key_slot'] === 1
    && $d->events[0]['lookup_id'] !== $lookupId && $d->events[0]['attempt_number'] === 1
    && $d->events[0]['attempt_type'] === 'initial',
    'an independent lookup starts a new sequence and a reordered key keeps its fingerprint');

 $boundary = strtotime('2026-02-01T00:00:00Z');
 $d = new TransientPost($url, new class {
    public function getState($state) { return 'verified-one'; }
 });
 $d->writeLog = true;
 $d->responses = [$quota, [false, 0, CURLE_OPERATION_TIMEDOUT]];
 $d->times = [$boundary - 1, $boundary, $boundary + 1, $boundary + 2];
 $d->getMeta();
 recoveryCheck($d->events[0]['observed_at'] === '2026-02-01T00:00:00Z'
    && $d->events[1]['http_status'] === 0 && $d->events[1]['curl_error'] === CURLE_OPERATION_TIMEDOUT,
    'rollover preserves the response timestamp and transport failures retain actual HTTP and cURL status');
 recoveryCheck(!array_key_exists('response_body', $d->events[1]) && !empty($d->events[1]['transport_error']),
    'a missing response reports the transport failure');
 $d = new TransientPost($url);
 $d->responses = [['', 502, 0]];
 $d->getMeta();
 recoveryCheck($d->events[0]['response_body'] === '' && !isset($d->events[0]['transport_error']),
    'an empty HTTP response is distinct from a transport failure');

 $redacted = RapidApiLog::redact(json_encode([
    'headers' => [['name'=>'Authorization', 'value'=>'private-header']],
    'cookies' => [['sessionid'=>'private-session']],
    'renderConfig' => [
        'executionUrl'=>'https://render.example/start/42?format=hd&signature=private-start&codec=h264',
        'sseStatusUrl'=>'https://render.example/events/42?token=private-status&mode=sse',
    ],
    'url' => 'https://user:private-pass@example.test/video?sig=private-signature&width=720&access_token=private-token',
    'error' => ['message'=>'retry with Bearer private-token', 'clientSecret'=>'private-secret'],
 ], JSON_THROW_ON_ERROR));
 recoveryCheck(!str_contains($redacted, 'private-') && str_contains(json_decode($redacted, true)['url'], 'width=720')
    && RapidApiLog::redact($redacted) === $redacted, 'redaction preserves media details and stays safe on reread');
 recoveryCheck(json_decode($redacted, true)['renderConfig'] === [
    'executionUrl'=>'https://render.example/start/42?format=hd&signature=[redacted]&codec=h264',
    'sseStatusUrl'=>'https://render.example/events/42?token=[redacted]&mode=sse',
 ], 'render execution and status URLs retain their paths and non-secret parameters');
 $redacted = RapidApiLog::redact("Bad gateway\nX-RapidAPI-Key: private-key\nCookie: a=private-cookie; b=private-other\nRetry later");
 recoveryCheck(!str_contains($redacted, 'private-') && str_ends_with($redacted, 'Retry later'),
    'plain provider errors hide credentials without dropping subsequent lines');

 file_put_contents($january, "2026-01-01 10:00:00;Array\n(\n    [success] => 1\n)\n", FILE_APPEND);
 $jan = readRapidApiReport($january);
 $feb = readRapidApiReport($february);
 $janKeys = array_column($jan['keys'], null, 'key_id');
 recoveryCheck($jan['month_utc'] === '2026-01' && count($janKeys) === 2
    && $janKeys[$one] === ['key_id' => $one, 'requests' => 2, 'successes' => 0, 'failures' => 2,
        'first_monthly_quota_rejection_at' => '2026-01-15T00:00:01Z']
    && $janKeys[$two] === ['key_id' => $two, 'requests' => 3, 'successes' => 1, 'failures' => 2,
        'first_monthly_quota_rejection_at' => null], 'January counts attempts once and ignores legacy entries');
 recoveryCheck($feb === ['month_utc' => '2026-02', 'keys' => [['key_id' => $two, 'requests' => 1,
    'successes' => 0, 'failures' => 1, 'first_monthly_quota_rejection_at' => null]]],
    'February starts fresh and counts the post-rollover rotation attempt');
 $logged = file_get_contents($january).file_get_contents($february);
 foreach (['verified-one', 'verified-two', 'fixture-auth', $url] as $private) {
    recoveryCheck(!str_contains($logged, $private), 'telemetry excludes echoed credentials and the original request URL');
 }
 $d = new TransientPost('https://example.invalid/unsupported');
 $d->getMeta();
 recoveryCheck($d->calls === [] && $d->events === [], 'unsupported URLs do not produce attempt events');
 $runtimeConfig->setValue(null, array_replace($settings, ['instaDownloaderRapidApiKeys' => []]));
 $d = new TransientPost($url);
 $d->getMeta();
 recoveryCheck($d->calls === [] && $d->events === [], 'an empty key pool does not produce attempt events');
}finally{
 date_default_timezone_set($originalTimezone);
 foreach (glob($root.'/logs/instaLog_*.txt') as $path) { unlink($path); }
 if (is_dir($root.'/logs')) { rmdir($root.'/logs'); }
 if (is_file($root.'/data/instagram-retry.lock')) { unlink($root.'/data/instagram-retry.lock'); }
 if (is_dir($root.'/data')) { rmdir($root.'/data'); }
 foreach (glob($root.'/cache/*.lock') as $path) { unlink($path); }
 if (is_dir($root.'/cache')) { rmdir($root.'/cache'); }
 unlink($config);
 rmdir($root);
}
$transport=new class extends Bot {public function __construct(){$this->chatId=-1;$this->urlBase='https://fixture.invalid';}protected function send($url,$post,$retries=0){return ['ok'=>false,'description'=>'VIDEO_INVALID'];}};
recoveryCheck(($transport->sendVideo('fixture.mp4')['description']??null)==='VIDEO_INVALID','real sendVideo returns transport acknowledgment');
echo 'instagram_post_recovery_checks='.$n.' passed'.PHP_EOL;
