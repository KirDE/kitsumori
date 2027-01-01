<?php
declare(strict_types=1);

namespace kirde\KobametalBot\Helpers {
    // Intercept the actual short-link requests and delays without network access.
    final class ThreadsWire
    {
        public static array $responses = [], $requests = [], $delays = [], $reply = [];
    }
    function sleep(int $seconds): int { ThreadsWire::$delays[] = $seconds; return 0; }
    function curl_exec($ch): string|false
    {
        ThreadsWire::$requests[] = \curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        if (!ThreadsWire::$responses) { throw new \LogicException('Unexpected redirect lookup'); }
        ThreadsWire::$reply = array_shift(ThreadsWire::$responses);
        return curl_errno($ch) ? false : '';
    }
    function curl_errno($ch): int { return ThreadsWire::$reply[3] ?? 0; }
    function curl_getinfo($ch, $key): mixed
    {
        return match ($key) {
            CURLINFO_HTTP_CODE => ThreadsWire::$reply[0],
            CURLINFO_REDIRECT_URL => ThreadsWire::$reply[1] ?? null,
            CURLINFO_RETRY_AFTER => ThreadsWire::$reply[2] ?? 0,
        };
    }
}

namespace {
use kirde\KobametalBot\Helpers\ThreadsWire;
require dirname(__DIR__).'/vendor/autoload.php';

use kirde\KobametalBot\{Bot, IncomingMessage, Instagram, Spotify};
use kirde\KobametalBot\Helpers\{CacheHelper, ChatSettings, LibreGetSource, SocialMediaV3};
use kirde\KobametalBot\Modules\{InstagramModule, SpotifyModule};

function routeCheck(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

final class LibreRouteBot extends Bot
{
    public array $disabled = [], $claims = [], $uploads = [], $warnings = [], $edits = [], $deletions = [];
    public array $editParams = [];
    public bool $rejectNextPhoto = false;
    public bool $allowQuotaLookup = false;
    public ?Closure $duringPhoto = null;

    public function __construct() { $this->chatId = -12; $this->messageId = 34; }
    public function downloadSourceAllowed(?array $message = null, int|string|null $chatId = null): bool
    {
        return !isset($message['sender_chat']);
    }
    public function chatFeatureEnabled(string $feature, int|string|null $chatId = null): bool
    {
        return !in_array($feature, $this->disabled, true);
    }
    public function chatMediaEnabled(string $url, int|string|null $chatId = null, int $createdAt = 0): bool
    {
        return $this->chatFeatureEnabled(ChatSettings::mediaFeature($url) ?? '', $chatId);
    }
    private function key(string $action, string $payload): string
    {
        return "{$this->chatId}/{$this->messageId}/$action/$payload";
    }
    public function claimSourceMessageAction(string $action, string $payload): bool
    {
        $key = $this->key($action, $payload);
        if (isset($this->claims[$key])) { return false; }
        return $this->claims[$key] = true;
    }
    public function releaseSourceMessageAction(string $action, string $payload): void
    {
        unset($this->claims[$this->key($action, $payload)]);
    }
    public function getState($key)
    {
        if ($this->allowQuotaLookup && $key === 'instaDownloaderRapidApiKey') { return null; }
        throw new RuntimeException('Unexpected key lookup');
    }
    public function sendChatAction($action = 'typing', $params = []) {}
    public function sendMediaGroup(array $paths, $params = [])
    {
        $this->uploads[] = [array_column($paths, 'path'), $params, $this->chatId, $this->messageId];
        return ['ok' => count($paths) >= 2 && count($paths) <= 10];
    }
    public function sendPhoto($path, $params = [])
    {
        $this->uploads[] = [[$path], $params, $this->chatId, $this->messageId];
        if ($this->duringPhoto) { ($this->duringPhoto)(); }
        if ($this->rejectNextPhoto) {
            $this->rejectNextPhoto = false;
            return ['ok' => false, 'description' => 'Photo rejected'];
        }
        return ['ok' => true];
    }
    public function sendVideo($path, $params = [])
    {
        $this->uploads[] = [[$path], $params, $this->chatId, $this->messageId];
        return ['ok' => true];
    }
    public function sendAudio($path, $params = [])
    {
        $this->uploads[] = [[$path], $params, $this->chatId, $this->messageId];
        return ['ok' => true];
    }
    public function sendMessage($text, $params = []) { $this->warnings[] = [$text, $params]; }
    public function editMessageText($chatId, $messageId, string $text, array $params = [])
    {
        $this->edits[] = $text;
        $this->editParams[] = $params;
    }
    public function deleteMessage($chatId, $messageId) { $this->deletions[] = $messageId; }
    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string
    {
        return $key.' '.($parameters['error'] ?? '');
    }
    public function log($text) {}
}

class LibreSocialRoute extends InstagramModule
{
    public array $requested = [], $responses = [], $resolved = [], $identities = [];
    public int $legacyCalls = 0;
    public ?Closure $afterDownload = null;
    protected function waitBeforeRetry(int $seconds): void { throw new RuntimeException('Unexpected provider delay'); }
    protected function createInstagram($url): Instagram
    {
        $this->legacyCalls++;
        throw new RuntimeException('Unexpected legacy downloader');
    }
    protected function downloadWithLibreGet(string $url, int $requesterId, int $chatId): array
    {
        $this->requested[] = $url;
        $this->identities[] = [$requesterId, $chatId];
        $media = $this->responses[$url] ?? [];
        if ($media instanceof Throwable) { throw $media; }
        if ($this->afterDownload) { ($this->afterDownload)(); }
        return ['title' => 'A &amp; B <item> #tag', 'media' => $media,
            'resolved_url' => $this->resolved[$url] ?? explode('?', $url)[0]];
    }
}

final class StoryRoute extends LibreSocialRoute
{
    public array $rapidRequests = [], $waits = [];
    public bool $quotaExceeded = false;
    protected function waitBeforeRetry(int $seconds): void { $this->waits[] = $seconds; }
    protected function createInstagram($url): Instagram
    {
        $this->rapidRequests[] = $url;
        return new class($this->quotaExceeded) extends Instagram {
            public function __construct(private bool $quotaExceeded) {}
            public function getMeta() {
                return $this->quotaExceeded ? ['success'=>false, 'message'=>'MONTHLY quota exceeded']
                    : ['success'=>true, 'title'=>'Story'];
            }
            public function downloadAllMedia(): array { return [['type'=>'photo', 'path'=>'story.jpg']]; }
        };
    }
}

final class LibreSpotifyRoute extends SpotifyModule
{
    public array $clients = [];
    protected function createSpotify(string $url): Spotify
    {
        $this->clients[] = $url;
        return new class($url) extends Spotify {
            public function __construct($url) { $this->url = 'https://open.spotify.com/track/'.basename($url); }
            public function getMeta() {
                return ['success'=>true, 'data'=>['title'=>'Fixture', 'artists'=>'Test', 'downloadLink'=>'fixture']];
            }
            public function download() { return basename($this->url).'.mp3'; }
        };
    }
}

$root = sys_get_temp_dir().'/libre-route-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
putenv('BOT_PLATFORM_CONFIG_FILE='.$root.'/config.php');
putenv('BOT_ID=fixture');
$disabled = ($argv[1] ?? '') === 'spotify-disabled';
$platform = ['version'=>2, 'shared'=>['runtimeRoot'=>$root, 'dbPrefix'=>'fixture_'],
    'deployment'=>['webhookUrl'=>'https://example.invalid/fixture'],
    'bots'=>['fixture'=>['botName'=>'SyntheticRoute', 'botApiToken'=>'fixture-token']]];
if ($disabled) { $platform['shared']['spotifyDownloader'] = 'disabled'; }
$storiesDisabled = ($argv[1] ?? '') === 'stories-disabled';
if ($storiesDisabled) {
    $platform['shared']['instagramStoriesDownloader'] = 'disabled';
    $platform['shared']['mediaDownloader'] = $argv[2];
}
file_put_contents($root.'/config.php', '<?php return '.var_export($platform, true).';');
try {
    $bot = new LibreRouteBot();
    $thread = 'https://www.threads.com/@fixture.user/post/Ab_C-02';
    $alias = 'https://threads.net/@Fixture.User/post/Ab_C-02/?xmt=private#reply';
    $sharedPost = 'https://www.threads.com/share/Share_01';
    $story = 'https://instagram.com/stories/fixture.user/123456/?igsh=original';
    $storyCallback = static fn(string $text) => ['message'=>['chat'=>['id'=>-12], 'message_id'=>35,
        'reply_to_message'=>['message_id'=>34, 'text'=>$text]]];
    if ($storiesDisabled) {
        $stories = new StoryRoute($bot);
        foreach ([$alias, $sharedPost] as $link) {
            $post = new IncomingMessage('fixture', json_encode(['message'=>['text'=>$link]]));
            routeCheck($stories->shouldHandle($post) === ($argv[2] === 'libreget'), 'Threads requires the selected LibreGet provider');
        }
        $stories->instaDownload($story);
        $stories->handleCallback('retry_insta', $storyCallback($story));
        routeCheck(count($bot->warnings) === 1 && isset($bot->warnings[0][1]['reply_markup'])
            && str_contains($bot->warnings[0][0], 'disabled') && str_contains((string)end($bot->edits), 'disabled')
            && !$bot->claims && !$bot->uploads && !$bot->deletions
            && !$stories->requested && !$stories->rapidRequests && !$stories->waits,
            'Disabled Stories and Retry contact neither client and keep the link retryable');
        $cache = new CacheHelper();
        $bot->claimSourceMessageAction('media_download', $story);
        $cache->set('pending_quota_downloads', [[
            'chat_id'=>$bot->chatId, 'message_id'=>$bot->messageId, 'url'=>$story, 'time'=>time(),
        ]], 300);
        $stories->processPendingDownloads();
        routeCheck($cache->get('pending_quota_downloads') === null && !$bot->claims
            && !$stories->requested && !$stories->rapidRequests && !$bot->uploads
            && count($bot->warnings) === 2 && str_contains($bot->warnings[1][0], 'disabled')
            && str_contains($bot->warnings[1][1]['reply_markup'] ?? '', 'retry_insta'),
            'A disabled queued Story releases its claim and offers Retry without accessing a provider or key');
        return;
    }
    $spotify = new LibreSpotifyRoute($bot);
    $tracks = ['https://open.spotify.com/track/fixture', 'https://spoti.fi/example'];
    $track = implode(' ', $tracks);
    if ($disabled) {
        $spotify->spotifyDownload($track);
        routeCheck(count($bot->warnings) === 1 && str_contains($bot->warnings[0][0], 'Spotify downloads are disabled')
            && isset($bot->warnings[0][1]['reply_markup']) && !$spotify->retryDownload($track)
            && !$bot->claims && !$spotify->clients && !$bot->uploads,
            'Disabled Spotify releases claims and offers Retry without resolving direct or short links');
        return;
    }
    $social = new LibreSocialRoute($bot);
    $cache = new CacheHelper();
    $album = 'https://instagram.com/p/album/';
    $photos = 'https://www.tiktok.com/@fixture/photo/123';
    $photo = static fn(int $i): array => ['type' => 'photo', 'path' => "$i.jpg", 'source_kind' => 'instagram'];
    $video = ['type' => 'video', 'path' => 'clip.mp4', 'width' => 80, 'height' => 60, 'duration' => 2];
    $social->responses[$album] = [$photo(1), $video, $photo(2)];
    $social->responses[$photos] = new RuntimeException('Timeout https://example.invalid/?token=test /tmp/private');
    $source = [
        'message_id' => 34, 'chat' => ['id' => -12, 'type' => 'supergroup'], 'date' => 1, 'from' => ['id' => 1],
        'caption' => 'https://ddinstagram.com/p/album/ https://youtu.be/0123456789A https://instagram.com/profile/',
        'caption_entities' => [['type' => 'text_link', 'url' => $photos, 'offset' => 0, 'length' => 1]],
    ];
    $bot->disabled = ['media_youtube'];
    $social->handle(new IncomingMessage('fixture', json_encode(['message' => $source])), []);
    routeCheck($social->identities[0] === [1, -12], 'Use the source sender and chat for Instagram admission');
    routeCheck($social->requested === [$album, $photos], 'Only enabled media URLs and hidden caption links run');
    routeCheck($bot->uploads[0][0] === ['1.jpg', 'clip.mp4', '2.jpg'] && $bot->uploads[0][1]['reply']
        && $bot->uploads[0][1]['caption'] === '<blockquote expandable>A &amp; B &lt;item&gt;</blockquote>',
        'Mixed album keeps source order, reply and escaped caption');
    routeCheck(count($bot->warnings) === 1 && isset($bot->warnings[0][1]['reply_markup'])
        && str_contains($bot->warnings[0][0], 'Timeout') && !str_contains($bot->warnings[0][0], 'private')
        && !str_contains($bot->warnings[0][0], 'token=') && $cache->get('pending_quota_downloads') === null,
        'A redacted failure offers Retry without entering the legacy queue');
    $social->responses[$photos] = [$photo(3), $photo(4)];
    $callback = ['message' => ['chat' => ['id' => -12], 'message_id' => 35, 'reply_to_message' => $source]];
    $social->handleCallback('retry_insta', $callback);
    $social->instaDownload("edit $album $photos");
    routeCheck($social->requested === [$album, $photos, $photos] && $bot->deletions === [35]
        && $bot->uploads[1][0] === ['3.jpg', '4.jpg'], 'Retry and edits skip confirmed links');

    $long = 'https://instagram.com/p/long/';
    $social->responses[$long] = array_map($photo, range(1, 11));
    $bot->rejectNextPhoto = true;
    $bot->userId = 72;
    $social->instaDownload($long);
    routeCheck($social->retryDownload($long, source: $source) === true && end($social->identities) === [72, -12]
        && count($bot->uploads) === 5
        && count($bot->uploads[2][0]) === 10 && $bot->uploads[3][0] === ['11.jpg']
        && $bot->uploads[4][0] === ['11.jpg'] && $bot->uploads[4][1]['caption'] === '',
        'An eleven-item album retries only its rejected single-photo tail');

    $clip = 'https://vm.tiktok.com/short/';
    $social->responses[$clip] = [$video];
    $social->afterDownload = static function () use ($bot): void { $bot->disabled[] = 'media_tiktok'; };
    $social->instaDownload($clip);
    routeCheck(count($bot->uploads) === 5 && count($bot->warnings) === 2, 'Disabling during extraction prevents sending');
    $bot->disabled = [];
    $social->afterDownload = null;
    $social->instaDownload($clip);
    routeCheck($bot->uploads[5][1]['width'] === '80' && $bot->uploads[5][1]['duration'] === '2',
        'Short-link video retries retain Telegram dimensions and duration');

    $queued = ['chat_id' => -45, 'message_id' => 91, 'message_thread_id' => 3, 'url' => $album, 'time' => time()];
    $cache->set('last_quota_retry_time', time(), 300);
    $cache->set('pending_quota_downloads', [
        $queued, array_replace($queued, ['message_id' => 92, 'requester_id'=>73]),
        array_replace($queued, ['message_id' => 93, 'download_source' => ['sender_chat' => ['id' => -999]]]),
    ], 300);
    $before = count($social->requested);
    $social->processPendingDownloads();
    routeCheck(end($social->identities) === [-45, -45], 'Legacy pending work falls back to the original chat');
    routeCheck(count($cache->get('pending_quota_downloads')) === 2 && $bot->uploads[6][1]['message_thread_id'] === 3
        && array_slice($bot->uploads[6], 2) === [-45, 91], 'One queued link per update uses original chat and thread');
    $social->processPendingDownloads();
    routeCheck(end($social->identities) === [73, -45], 'Pending work never charges an unrelated update');
    $social->processPendingDownloads();
    routeCheck(count($social->requested) === $before + 2 && $bot->uploads[7][3] === 92
        && $cache->get('pending_quota_downloads') === null && $bot->chatId === -12 && $bot->messageId === 34
        && $social->legacyCalls === 0, 'No key lookup, cooldown, blocked channel, lost source or leaked context');
    $social->responses[$album.'?share=123'] = [$photo(1), $video, $photo(2)];
    $social->instaDownload($album.'?share=123');
    routeCheck(count($bot->uploads) === 8, 'An edited alias of an acknowledged post cannot deliver twice');

    // Platform snapshots are immutable. Test disabling Spotify in a separate worker.
    $worker = proc_open([PHP_BINARY, __FILE__, 'spotify-disabled'], [], $pipes);
    routeCheck(proc_close($worker) === 0, 'Disabled Spotify worker failed');
    routeCheck($spotify->retryDownload($track), 'Restoring the default allows a retry of the same links');
    $spotify->spotifyDownload($track);
    routeCheck($spotify->clients === $tracks && array_column(array_slice($bot->uploads, 8), 0)
        === [['fixture.mp3'], ['example.mp3']] && $social->legacyCalls === 0,
        'Default Spotify delivery is independent from LibreGet, and edits skip confirmed tracks');

    foreach (['libreget', 'rapidapi'] as $provider) {
        $worker = proc_open([PHP_BINARY, __FILE__, 'stories-disabled', $provider], [], $pipes);
        routeCheck(proc_close($worker) === 0, "Disabled Stories with $provider failed");
    }
    $storyBot = new LibreRouteBot();
    $stories = new StoryRoute($storyBot);
    $stories->handleCallback('retry_insta_2', $storyCallback($story));
    routeCheck($stories->rapidRequests === [$story] && !$stories->requested && $storyBot->deletions === [35]
        && count($storyBot->uploads) === 1,
        'Restoring the default Stories provider allows the same link to be retried');
    $stories->instaDownload(str_replace('igsh=original', 'igsh=edited', $story));
    routeCheck(count($storyBot->uploads) === 1 && !$storyBot->warnings, 'Changing igsh never republishes a Story');
    $stories->instaDownload(str_replace('/123456/', '/123457/', $story));
    routeCheck(count($storyBot->uploads) === 2, 'A different Story by the same author remains eligible');

    $storyBot = new LibreRouteBot();
    $stories = new StoryRoute($storyBot);
    $reel = 'https://instagram.com/reel/fixture/';
    $stories->responses[$reel] = [$video];
    $storyBot->rejectNextPhoto = true;
    $stories->instaDownload("$story $reel");
    routeCheck($stories->rapidRequests === [$story] && $stories->requested === [$reel]
        && count($storyBot->warnings) === 1 && !$stories->waits,
        'A mixed message sends only the Story to RapidAPI and still delivers the reel after a rejected photo');
    $stories->handleCallback('retry_insta', $storyCallback("$story $reel"));
    routeCheck($stories->rapidRequests === [$story, $story] && $stories->requested === [$reel]
        && $stories->waits === [Instagram::RETRY_DELAY_SECONDS] && $storyBot->deletions === [35]
        && array_column($storyBot->uploads, 0) === [['story.jpg'], ['clip.mp4'], ['story.jpg']],
        'Retry waits once for the outstanding Story and skips the acknowledged LibreGet reel');

    $queueBot = new LibreRouteBot();
    $queueBot->allowQuotaLookup = true;
    $mixed = new StoryRoute($queueBot);
    $mixed->quotaExceeded = true;
    $mixed->responses[$reel] = [$video];
    $jobs = [array_replace($queued, ['url'=>$story]), array_replace($queued, ['url'=>$reel, 'message_id'=>92])];
    $cache->set('pending_quota_downloads', $jobs, 300);
    $mixed->processPendingDownloads();
    routeCheck($cache->get('pending_quota_downloads') === $jobs && $mixed->rapidRequests === [$story]
        && !$queueBot->uploads, 'A Story quota rejection keeps the queue and starts the RapidAPI cooldown');
    $mixed->processPendingDownloads();
    $mixed->processPendingDownloads();
    routeCheck($mixed->rapidRequests === [$story] && $mixed->requested === [$reel]
        && $cache->get('pending_quota_downloads') === [$jobs[0]] && $queueBot->uploads[0][3] === 92,
        'The queued reel can pass a paused Story without resetting the quota cooldown');
    $mixed->quotaExceeded = false;
    $cache->delete('last_quota_retry_time');
    $mixed->processPendingDownloads();
    routeCheck($mixed->rapidRequests === [$story, $story] && $cache->get('pending_quota_downloads') === null
        && $queueBot->uploads[1][3] === 91 && $queueBot->uploads[1][1]['message_thread_id'] === 3,
        'Once quota is available the queued Story returns to its original message and topic');

    // Ten foreground lookups, a manual retry and a background lookup exhaust the original chat.
    $links = array_map(fn($id) => "https://instagram.com/stories/fixture/$id/", range(1, 13));
    $limitBot = new LibreRouteBot();
    $limitBot->allowQuotaLookup = true;
    $limitBot->chatId = -301;
    $limited = new StoryRoute($limitBot);
    $limited->instaDownload(implode(' ', array_slice($links, 0, 10)));
    $limited->retryDownload($links[10]);
    $job = array_replace($queued, ['chat_id'=>-301, 'url'=>$links[11]]);
    $cache->set('pending_quota_downloads', [$job], 300);
    $cache->delete('last_quota_retry_time');
    $limitBot->chatId = -302;
    $limited->processPendingDownloads();
    routeCheck($limited->rapidRequests === array_slice($links, 0, 12) && count($limitBot->uploads) === 12
        && $limitBot->uploads[11][2] === -301 && $limitBot->chatId === -302, 'Queued lookup uses the original chat');
    $limitBot->chatId = -301;
    $claims = $limitBot->claims;
    $limited = new StoryRoute($limitBot);
    $limited->instaDownload($links[12]);
    $retry = $storyCallback($links[12]);
    $retry['message']['chat']['id'] = -301;
    $limited->handleCallback('retry_insta', $retry);
    routeCheck(!$limited->rapidRequests && !$limited->requested && $limitBot->claims === $claims
        && str_contains($limitBot->warnings[0][0] ?? '', 'limit') && str_contains($limitBot->warnings[0][1]['reply_markup'] ?? '', 'retry_insta')
        && str_contains((string)end($limitBot->edits), 'limit') && !$limitBot->deletions,
        'The thirteenth Story and Retry keep the warning without contacting a provider or retaining a claim');
    $limited->responses[$reel] = [$video];
    $limited->instaDownload($reel);
    $blocked = array_replace($job, ['url'=>$links[12]]);
    $cache->set('pending_quota_downloads', [$blocked, array_replace($blocked, ['chat_id'=>-302])], 300);
    $limited->processPendingDownloads();
    routeCheck($limited->requested === [$reel] && $limited->rapidRequests === [$links[12]]
        && array_column(array_slice($limitBot->uploads, 12), 2) === [-301, -302]
        && $cache->get('pending_quota_downloads') === [$blocked],
        'An exhausted chat keeps its queued Story while a reel and another chat can still proceed');
    $cache->set('instagram_story_lookups_-301', [time() - 3601, ...array_fill(0, 11, time())], 3600);
    $limited->processPendingDownloads();
    routeCheck($cache->get('pending_quota_downloads') === null && end($limitBot->uploads)[2] === -301,
        'The queued Story resumes as soon as the oldest lookup leaves the rolling hour');

    foreach ([10, 100] as $capacity) {
        $fullBot = new LibreRouteBot();
        $fullBot->allowQuotaLookup = true;
        $fullBot->chatId = -400 - $capacity;
        $full = new StoryRoute($fullBot);
        $full->quotaExceeded = true;
        $older = array_map(fn($i) => array_replace($job, [
            'chat_id'=>$capacity === 10 ? $fullBot->chatId : -500 - $i, 'message_id'=>$i,
        ]), range(1, $capacity - 1));
        $cache->set('pending_quota_downloads', $older, 300);
        $cache->delete('last_quota_retry_time');
        $full->instaDownload($links[0]);
        $full->processPendingDownloads();
        routeCheck($full->rapidRequests === [$links[0]], 'Foreground quota rejection immediately pauses queue lookups');
        $filled = $cache->get('pending_quota_downloads');
        $claims = $fullBot->claims;
        $full->instaDownload($links[1]);
        routeCheck(count($filled) === $capacity && array_slice($filled, 0, -1) === $older
            && $cache->get('pending_quota_downloads') === $filled && count($claims) === 1 && $fullBot->claims === $claims
            && str_contains($fullBot->warnings[0][0] ?? '', 'queue')
            && str_contains($fullBot->warnings[0][1]['reply_markup'] ?? '', 'retry_insta'),
            "A full $capacity-item quota queue preserves existing work and offers Retry for the overflow");
    }

    // Interleave an edit while Telegram has yet to acknowledge the original upload.
    $racing = new LibreRouteBot();
    $original = new LibreSocialRoute($racing);
    $edited = new LibreSocialRoute($racing);
    $short = 'https://vm.tiktok.com/another/';
    $original->resolved[$short] = $photos;
    $original->responses[$short] = $edited->responses[$photos] = [$photo(7)];
    $racing->rejectNextPhoto = true;
    $racing->duringPhoto = static function () use ($racing, $edited, $photos): void {
        $racing->duringPhoto = null;
        $edited->instaDownload($photos);
    };
    $original->instaDownload($short);
    routeCheck($edited->requested === [$photos] && !$racing->claims && count($racing->warnings) === 1
        && count($racing->uploads) === 1, 'An in-flight alias cannot retain a successful source claim or send twice');
    routeCheck($edited->retryDownload($photos) && count($racing->uploads) === 2,
        'Retrying the edit delivers after the first upload failed');
    $original->instaDownload($short);
    routeCheck(count($racing->uploads) === 2, 'The acknowledged direct retry also covers the short URL');

    // Exercise the real adapter, bounded runner and Retry path with local tools and a fake Telegram sink.
    $threadBot = new LibreRouteBot();
    $threads = new InstagramModule($threadBot);
    foreach ([$thread, $alias, 'http://threads.com/@fixture.user/post/Ab_C-02/',
        'https://www.threads.net/@fixture.user/post/Ab_C-02'] as $link) {
        routeCheck(ChatSettings::mediaFeature($link) === 'media_threads' && LibreGetSource::resolve($link) === $thread
            && SocialMediaV3::requestUrl($link) === null, 'Canonical Threads post without tracking or RapidAPI');
    }
    foreach (['threads.com', 'www.threads.com', 'threads.net', 'www.threads.net'] as $host) {
        foreach (['t', 'share'] as $kind) {
            $short = "https://$host/$kind/Ab_C-02/";
            $link = $short.'?xmt=private#reply';
            $post = new IncomingMessage('fixture', json_encode(['message'=>['text'=>$link]]));
            routeCheck($threads->shouldHandle($post), 'Recognize Threads short links locally');
            $hops = [];
            $resolved = LibreGetSource::resolve($link, static function ($url) use (&$hops, $alias) {
                $hops[] = $url;
                return $alias;
            });
            routeCheck($hops === [$short] && $resolved === $thread, 'Strip tracking before the first hop and require a direct post');
        }
    }
    $chain = [$sharedPost, 'https://threads.net/t/Id_2', 'https://www.threads.com/share/Id-3', $alias];
    routeCheck(LibreGetSource::resolve($sharedPost, fn($url) => $chain[array_search($url, $chain, true) + 1]) === $thread,
        'Three same-service hops may end at a direct post');
    foreach (['https://threads.com/@fixture', 'https://threads.net/search?q=hello',
        'https://threads.com/@fixture/post/', 'https://threads.com/@fixture/post/code/other',
        'https://threads.net/@fixture/post/code%2fother', 'https://threads.com.evil.invalid/@fixture/post/code',
        'https://evil.threads.net/@fixture/post/code', 'https://user@threads.net/@fixture/post/code',
        'https://threads.com:443/@fixture/post/code', 'https://threads.com/redirect?url='.$thread,
        'https://threads.net/t/', 'https://threads.com/share/id/extra', 'https://threads.com/t/code%2fother',
        'https://evil.threads.net/t/code', 'https://threads.net.evil.invalid/share/code',
        'https://user@threads.com/share/id', 'https://threads.net:443/t/id'] as $link) {
        routeCheck(!$threads->shouldHandle(new IncomingMessage('fixture', json_encode(['message'=>['text'=>$link]]))),
            'Only supported Threads paths can trigger a download');
        try {
            LibreGetSource::resolve($link, fn()=>throw new LogicException('Unexpected redirect lookup'));
            throw new LogicException('Invalid Threads URL accepted');
        } catch (RuntimeException) {}
    }
    foreach (['https://instagram.com/p/fixture/', 'https://threads.net/@fixture', 'https://evil.threads.com/t/id',
        'https://threads.net:443/t/id', 'https://threads.com/share/id/other', $sharedPost] as $target) {
        $lookups = 0;
        try {
            LibreGetSource::resolve($sharedPost, static function () use (&$lookups, $target) {
                ++$lookups;
                return $target;
            });
            throw new LogicException('Invalid Threads redirect accepted');
        }
        catch (RuntimeException) {}
        routeCheck($lookups === ($target === $sharedPost ? 3 : 1), 'Validate every redirect and bound loops');
    }
    foreach ([[200], [0, null, 0, CURLE_OPERATION_TIMEDOUT], [503], [429, null, 4]] as $failure) {
        ThreadsWire::$requests = ThreadsWire::$delays = [];
        ThreadsWire::$responses = [$failure, [302, $alias]];
        routeCheck(LibreGetSource::resolve($sharedPost.'?xmt=private') === $thread
            && ThreadsWire::$requests === [$sharedPost, $sharedPost]
            && ThreadsWire::$delays === [max(2, $failure[2] ?? 0)], 'Retry the same sanitized Threads hop once');
    }
    foreach ([
        [$sharedPost, [[403]], []], [$sharedPost, [[404]], []], [$sharedPost, [[429, null, 60]], []],
        ['https://pin.it/abc', [[503]], []],
        [$sharedPost, [[503], [302, $chain[1]], [503]], [2]],
        [$sharedPost, [[200], [302, 'https://example.invalid/']], [2]],
    ] as [$url, $responses, $delays]) {
        ThreadsWire::$responses = $responses;
        ThreadsWire::$delays = [];
        try {
            LibreGetSource::resolve($url);
            throw new LogicException('Expected short-link failure');
        } catch (RuntimeException) {}
        routeCheck(!ThreadsWire::$responses && ThreadsWire::$delays === $delays,
            'Keep retry bounded across hops and validate the target after a retry');
    }
    ThreadsWire::$delays = [];
    $source['caption'] = 'Post';
    $source['caption_entities'] = [['type'=>'text_link', 'url'=>$alias, 'offset'=>0, 'length'=>4]];
    $incoming = new IncomingMessage('fixture', json_encode(['message'=>$source]));
    $threadBot->disabled = ['media_threads'];
    routeCheck(!$threads->shouldHandle($incoming), 'Respect the Threads chat switch on hidden caption links');
    $shortBot = new LibreRouteBot();
    $shortRoute = new LibreSocialRoute($shortBot);
    $shortAlias = 'https://threads.net/share/Share_01/?xmt=private';
    $shortBot->disabled = ['media_threads'];
    $shortRoute->instaDownload($shortAlias);
    routeCheck(!$shortRoute->requested && !$shortBot->claims, 'A disabled chat cannot start short-link resolution');
    $shortBot->disabled = [];
    $shortRoute->responses[$sharedPost] = new RuntimeException('Could not resolve short link');
    $shortRoute->instaDownload("$sharedPost $shortAlias");
    routeCheck($shortRoute->requested === [$sharedPost] && !$shortBot->claims && isset($shortBot->warnings[0][1]['reply_markup']),
        'Short-link aliases share a claim and a failed lookup offers Retry');
    $shortRoute->resolved[$sharedPost] = $thread;
    $shortRoute->responses[$sharedPost] = $shortRoute->responses[$thread] = [$video];
    routeCheck($shortRoute->retryDownload($shortAlias) === true, 'Retry can resolve the short link');
    $shortRoute->instaDownload("$shortAlias $alias");
    routeCheck($shortRoute->requested === [$sharedPost, $sharedPost, $thread] && count($shortBot->uploads) === 1,
        'A direct post edit shares the resolved short-link delivery acknowledgement');
    $threadBot->disabled = ['media_instagram'];
    routeCheck($threads->shouldHandle($incoming) && !$threads->shouldHandle(new IncomingMessage('fixture',
        json_encode(['message'=>$source + ['sender_chat'=>['id'=>-123]]]))), 'Independent Threads switch and channel policy');
    $albumBot = new LibreRouteBot();
    $albumRoute = new LibreSocialRoute($albumBot);
    $albumRoute->responses[$thread] = [$photo(1), $video, $photo(2)];
    $albumRoute->afterDownload = static function () use ($albumBot): void { $albumBot->disabled = ['media_threads']; };
    $albumRoute->instaDownload($thread);
    routeCheck(!$albumBot->uploads && !$albumBot->claims, 'Recheck the Threads switch before delivery');
    $albumBot->disabled = [];
    $albumRoute->afterDownload = null;
    $albumRoute->instaDownload("$alias $thread");
    routeCheck(count($albumBot->uploads) === 1 && $albumBot->uploads[0][0] === ['1.jpg','clip.mp4','2.jpg'],
        'Keep Threads photos and videos together in source order');
    putenv('LIBREGET_BIN_DIR='.$root);
    $tools = [
        'libreget-cli'=><<<'SH'
dir=$(dirname "$0")
case "$3" in
    */reel/Audience01/|*/p/Audience01/|*/photo/123)
        echo "$2" >> "$dir/restricted-calls"
        echo "ERROR: [Instagram] Audience01: This content isn't available to everyone: It can't be seen by certain audiences. https://example.invalid/?token=hidden" >&2
        exit 1 ;;
    */reel/Temporary01/) exit 1 ;;
    */reel/Missing01/) echo 'This content is not available' >&2; exit 1 ;;
esac
[ "$3" = 'https://www.threads.com/@fixture.user/post/Ab_C-02' ] || exit 2
echo "$2" >> "$dir/calls"
if [ ! -f "$dir/allow" ]; then
    if [ -f "$dir/recover" ]; then touch "$dir/allow"; fi
    echo "HTTP 429 https://invalid.example/?token=private" >&2
    exit 1
fi
if [ "$2" = info ]; then
    printf '{"url":"%s","platform":"threads","media_type":"Video","title":"Post"}\n' "$3"
else
    echo video > "$5/clip.mp4"
    printf '{"type":"complete","success":true,"platform":"threads","file_path":"%s/clip.mp4"}\n' "$5"
fi
SH,
        'ffprobe'=><<<'SH'
echo '{"streams":[{"codec_type":"video","codec_name":"h264","width":720,"height":1280,"duration":2}],"format":{"format_name":"mp4"}}'
SH,
        'ffmpeg'=>'for last do :; done; echo processed > "$last"',
    ];
    foreach ($tools as $name=>$script) {
        file_put_contents("$root/$name", "#!/bin/sh\nset -eu\n".str_replace("\r\n", "\n", $script));
        chmod("$root/$name", 0700);
    }
    $threads->handle($incoming, []);
    routeCheck(!$threadBot->uploads && !$threadBot->claims && count($threadBot->warnings) === 1
        && str_contains($threadBot->warnings[0][0], 'rate limited') && !str_contains($threadBot->warnings[0][0], 'private')
        && isset($threadBot->warnings[0][1]['reply_markup']) && file_get_contents("$root/calls") === "info\ninfo\n"
        && ThreadsWire::$delays === [3], 'Repeated 429 releases the claim and offers manual Retry');
    touch("$root/allow");
    $threads->handleCallback('retry_insta', ['message'=>['chat'=>['id'=>-12], 'message_id'=>35, 'reply_to_message'=>$source]]);
    $threads->instaDownload("$thread $alias");
    routeCheck(count($threadBot->uploads) === 1 && $threadBot->deletions === [35]
        && $threadBot->uploads[0][1]['height'] === '1280' && file_get_contents($threadBot->uploads[0][0][0]) === "processed\n"
        && file_get_contents("$root/calls") === "info\ninfo\ninfo\ndownload\n", 'Retry the hidden post once and deduplicate domain aliases');
    unlink("$root/allow");
    touch("$root/recover");
    file_put_contents("$root/calls", '');
    ThreadsWire::$responses = [[200], [302, $alias]];
    ThreadsWire::$delays = [];
    $recovered = new LibreRouteBot();
    (new InstagramModule($recovered))->instaDownload("$sharedPost $shortAlias");
    routeCheck(ThreadsWire::$delays === [2, 3] && !$recovered->warnings && count($recovered->uploads) === 1
        && file_get_contents("$root/calls") === "info\ninfo\ndownload\n", 'Recover both lookups without replaying delivery');
    $restrictedBot = new LibreRouteBot();
    $instagram = new InstagramModule($restrictedBot);
    $restricted = 'https://instagram.com/reel/Audience01/';
    $temporary = 'https://instagram.com/reel/Temporary01/';
    $instagram->instaDownload($restricted);
    [$notice, $params] = $restrictedBot->warnings[0];
    routeCheck(count($restrictedBot->warnings) === 1 && str_starts_with($notice, 'downloads.error ')
        && str_contains($notice, 'Instagram') && str_contains($notice, 'audience')
        && !preg_match('/retry|exit 1|Audience01|hidden|https:/i', $notice) && !isset($params['reply_markup'])
        && !$restrictedBot->uploads && !$restrictedBot->claims && file_get_contents("$root/restricted-calls") === "info\n",
        'An explicit audience restriction gives a safe notice without Retry or a download');
    $instagram->handleCallback('retry_insta_4', $storyCallback($restricted));
    routeCheck(count($restrictedBot->edits) === 2 && end($restrictedBot->edits) === $notice
        && !isset($restrictedBot->editParams[1]['reply_markup']) && !$restrictedBot->deletions && !$restrictedBot->claims,
        'Replace an existing Retry warning with the restriction instead of offering attempt five');
    $log = file_get_contents(glob("$root/logs/instaLog_*")[0]);
    routeCheck(str_contains($log, 'audience') && !preg_match('/Audience01|token=hidden/', $log),
        'Log the controlled restriction reason without the upstream diagnostic');
    $instagram->handleCallback('retry_insta_4', $storyCallback('https://instagram.com/reel/Missing01/'));
    routeCheck(str_contains(end($restrictedBot->edits), 'could not find a public post')
        && str_contains(end($restrictedBot->editParams)['reply_markup'] ?? '', 'retry_insta_5'),
        'Generic unavailability on the next callback is still retryable');

    $post = 'https://instagram.com/p/Audience01/';
    $restrictedBot->claimSourceMessageAction('media_download', $post);
    $cache->set('pending_quota_downloads', [[
        'chat_id'=>-12, 'message_id'=>34, 'message_thread_id'=>8, 'url'=>$post, 'time'=>time(),
    ]], 300);
    ThreadsWire::$requests = [];
    $instagram->processPendingDownloads();
    routeCheck($cache->get('pending_quota_downloads') === null && !$restrictedBot->claims && !ThreadsWire::$requests
        && $restrictedBot->warnings[1][0] === $notice && $restrictedBot->warnings[1][1]['message_thread_id'] === 8
        && !isset($restrictedBot->warnings[1][1]['reply_markup']) && !$restrictedBot->uploads,
        'Retire a restricted pending post in its topic without photo lookup or Retry');

    $instagram->instaDownload("$temporary $restricted");
    $instagram->handleCallback('retry_insta_4', $storyCallback("$restricted $temporary"));
    routeCheck(str_contains(end($restrictedBot->warnings)[0], 'exit 1')
        && isset($restrictedBot->warnings[2][1]['reply_markup']) && str_contains(end($restrictedBot->edits), 'exit 1')
        && str_contains(end($restrictedBot->editParams)['reply_markup'] ?? '', 'retry_insta_5') && !$restrictedBot->claims,
        'An independent extraction error keeps Retry in either link order');
    $instagram->instaDownload($photos);
    routeCheck(isset($restrictedBot->warnings[3][1]['reply_markup']), 'Other providers retain their normal error handling');
    echo "libreget_routing=passed\n";
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($root);
}
}
