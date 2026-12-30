<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use kirde\KobametalBot\{Bot, IncomingMessage, Instagram, Spotify};
use kirde\KobametalBot\Helpers\{CacheHelper, MediaLink, SocialMediaV3};
use kirde\KobametalBot\Modules\{InstagramModule, SpotifyModule};
use Medoo\Medoo;

$checks = 0;
function mediaCheck(bool $ok, string $reason): void
{
    global $checks;
    if (!$ok) { throw new RuntimeException($reason); }
    $checks++;
}

final class MediaFixtureBot extends Bot
{
    public array $requests = [], $failures = [], $uploads = [], $warnings = [], $edits = [], $deleted = [];
    public ?Closure $onRequest = null;
    public string $audioUrl;
    public string $uploadStatus = 'ok';
    public bool $enabled = true;

    public function __construct()
    {
        $this->botName = 'SyntheticDownloader';
        $this->chatId = -101;
        $this->messageId = 12;
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE bot_edited_message_actions (
            action_hash TEXT PRIMARY KEY, bot_name TEXT, chat_id INTEGER, message_id INTEGER,
            action_type TEXT, payload TEXT)');
        $this->db = new Medoo(['type' => 'sqlite', 'pdo' => $pdo]);
    }

    public function request(string $url): bool
    {
        mediaCheck($this->db->has('bot_edited_message_actions', [
            'bot_name' => $this->botName, 'chat_id' => $this->chatId, 'message_id' => $this->messageId,
            'payload' => $url,
        ]), 'provider request must already be claimed');
        $this->requests[] = $url;
        if ($this->onRequest !== null) {
            $callback = $this->onRequest;
            $this->onRequest = null;
            $callback();
        }
        return !in_array($url, $this->failures, true);
    }

    public function chatFeatureEnabled(string $feature, int|string|null $chatId = null): bool { return $this->enabled; }
    public function chatMediaEnabled(string $url, int|string|null $chatId = null, int $createdAt = 0): bool { return $this->enabled; }
    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string { return $key; }
    public function log($text) {}
    public function sendChatAction($action = 'typing', $params = []) {}
    public function sendPhoto($path, $params = []) { $this->uploads[] = $params; return ['ok' => true]; }
    public function sendMessage($text, $params = []) { $this->warnings[] = $params; }
    public function editMessageText($chatId, $messageId, string $text, array $params = []) { $this->edits[] = $params; }
    public function deleteMessage($chatId, $messageId) { $this->deleted[] = $messageId; }
    public function sendAudio($path, $params = [])
    {
        mediaCheck(is_file($path) && filesize($path) > 0, 'file remains present during upload');
        mediaCheck($params['filename'] === 'Artist - Track.mp3' && $params['mime_type'] === 'audio/mpeg', 'readable upload filename');
        $this->uploads[] = $params;
        if ($this->uploadStatus === 'throw') { throw new RuntimeException('fixture transport error'); }
        return ['ok' => $this->uploadStatus === 'ok'];
    }
}

final class MediaFixtureInstagram extends InstagramModule
{
    protected function usesLibreGet(): bool { return false; }
    public int $waits = 0;
    protected function waitBeforeRetry(int $seconds): void { $this->waits++; }
    protected function createInstagram($url): Instagram
    {
        return new class($this->bot->request($url)) extends Instagram {
            public function __construct(private bool $ok) {}
            public function getMeta() { return ['success' => $this->ok]; }
            public function downloadAllMedia(): array { return [['type' => 'photo', 'path' => 'synthetic.jpg']]; }
        };
    }
}

final class MediaFixtureSpotify extends Spotify
{
    public function __construct(string $url, private MediaFixtureBot $bot) { parent::__construct($url); }
    protected function resolveShortLink(string $shortUrl): string
    {
        $this->bot->request($shortUrl);
        return 'https://open.spotify.com/intl-de/track/ID1?utm_source=copy-link';
    }
    public function getMeta()
    {
        return ['success' => $this->bot->request($this->url), 'data' => [
            'title' => 'Track', 'artist' => 'Artist', 'downloadLink' => $this->bot->audioUrl,
        ]];
    }
    public function getUrl() { return $this->bot->audioUrl; }
    public function download()
    {
        $path = parent::download();
        if ($this->bot->uploadStatus === 'disable') { $this->bot->enabled = false; }
        return $path;
    }
}

final class MediaFixtureSpotifyModule extends SpotifyModule
{
    public ?Spotify $client = null;
    protected function createSpotify(string $url): Spotify
    {
        return $this->client = new MediaFixtureSpotify($url, $this->bot);
    }
}

$root = sys_get_temp_dir().'/media-fixture-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
putenv('BOT_PLATFORM_CONFIG_FILE');
putenv('BOT_CONFIG_FILE='.$root.'/config.php');
file_put_contents($root.'/config.php', '<?php return '.var_export(['botName' => 'SyntheticDownloader', 'runtimeRoot' => $root], true).';');
$server = null;
try {
    // Only a loopback server and a generated test tone are used for byte transfers.
    exec('ffmpeg -v error -f lavfi -i sine=frequency=300:duration=1 -c:a libmp3lame '.escapeshellarg($root.'/tone.mp3'), $output, $status);
    mediaCheck($status === 0, 'audio fixture generation');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    file_put_contents($root.'/router.php', <<<'PHP'
<?php
switch ($_SERVER['REQUEST_URI']) {
    case '/health': echo 'ready'; break;
    case '/large': header('Content-Length: 50000001'); echo 'too large'; break;
    case '/invalid': echo '<html>Error</html>'; break;
    case '/audio': readfile(__DIR__.'/tone.mp3'); break;
    default: http_response_code(503); echo 'unavailable';
}
PHP);
    $server = proc_open([PHP_BINARY, '-S', $address, $root.'/router.php'], [
        ['file', '/dev/null', 'r'], ['file', $root.'/server.log', 'a'], ['file', $root.'/server.log', 'a'],
    ], $pipes);
    $base = 'http://'.$address;
    for ($i = 0; $i < 50; $i++) {
        if (@file_get_contents($base.'/health') === 'ready') { break; }
        usleep(20000);
    }
    mediaCheck($i < 50, 'loopback fixture ready');

    $bot = new MediaFixtureBot();
    $instagram = new MediaFixtureInstagram($bot);
    foreach ([
        'https://www.ddinstagram.com/p/ddinstagram/' => 'instagram.com',
        'https://kkinstagram.com/reel/fixture/).' => 'instagram.com',
        'https://www.youtube-nocookie.com/embed/0123456789A' => 'youtube.com',
        'https://facebook.com/watch/?v=123' => 'facebook.com',
        'https://tiktok.com/@fixture/photo/123' => 'tiktok.com',
    ] as $url => $domain) {
        $instagram->instaDownload($url);
        mediaCheck(str_ends_with((string)parse_url(end($bot->requests), PHP_URL_HOST), $domain)
            && SocialMediaV3::requestUrl($url) !== null, 'mirror reaches the correct provider');
    }
    mediaCheck(count($bot->uploads) === 5 && str_ends_with($bot->requests[0], '/p/ddinstagram/'), 'only the host is rewritten');
    mediaCheck(MediaLink::spotify('https://open.spotify.com.evil.invalid/track/ID1') === null, 'unrelated Spotify suffix rejected');
    mediaCheck(MediaLink::spotify('https://open.spotify.com/intl-de/track/ID1/?utm_source=copy-link).')
        === 'https://open.spotify.com/track/ID1', 'localized and tracked direct URL uses track ID');

    foreach (['insta' => 'https://instagram.com/p/', 'spotify' => 'https://open.spotify.com/track/'] as $kind => $prefix) {
        $bot = new MediaFixtureBot();
        $bot->audioUrl = $base.'/audio';
        $module = $kind === 'insta' ? new MediaFixtureInstagram($bot) : new MediaFixtureSpotifyModule($bot);
        $download = $kind === 'insta' ? $module->instaDownload(...) : $module->spotifyDownload(...);
        [$a, $b, $c] = [$prefix.'ID1', $prefix.'ID2', $prefix.'ID3'];
        $text = "($a). $b";
        $source = ['message_id' => 12, 'caption' => $text,
            'caption_entities' => [['type' => 'text_link', 'url' => $c, 'offset' => 0, 'length' => 1]],
            'chat' => ['id' => -101, 'type' => 'supergroup'], 'date' => 1, 'from' => ['id' => 123]];
        $message = new IncomingMessage('fixture', json_encode(['message' => $source]));
        $callback = ['message' => ['message_id' => 13, 'chat' => $source['chat'], 'reply_to_message' => $source]];
        $bot->failures = [$b, $c];
        $download($text, $message);
        mediaCheck($bot->requests === [$a, $b, $c] && count($bot->uploads) === 1 && count($bot->warnings) === 1, "$kind initial multi-link source");
        $download('typo corrected '.$a);
        mediaCheck($bot->requests === [$a, $b, $c], "$kind edit never calls provider for a successful link");
        $bot->requests = [];
        $bot->failures = [$b];
        $bot->onRequest = static fn() => $module->handleCallback('retry_'.$kind, $callback);
        $module->handleCallback('retry_'.$kind, $callback);
        mediaCheck($bot->requests === [$b, $c] && count($bot->uploads) === 2, "$kind duplicate tap and all outstanding URLs");
        mediaCheck($bot->deleted === [] && count($bot->edits) === 2 && isset($bot->edits[1]['reply_markup']), "$kind later success does not erase earlier failure");
        $bot->failures = $bot->requests = [];
        $module->handleCallback('retry_'.$kind.'_2', $callback);
        mediaCheck($bot->requests === [$b] && count($bot->uploads) === 3 && $bot->deleted === [13], "$kind last outstanding URL completed");
        if ($kind === 'insta') {
            mediaCheck($module->waits === 2, 'one wait per admitted retry');
        } else {
            mediaCheck(!glob($root.'/temp/spotify_*'), 'successful upload cleans its temporary file immediately');
        }
        $bot->messageId++;
        $download($a);
        mediaCheck(count($bot->uploads) === 4, "$kind same link in a new source is independent");
    }

    $bot = new MediaFixtureBot();
    $bot->audioUrl = $base.'/audio';
    $spotify = new MediaFixtureSpotifyModule($bot);
    $spotify->spotifyDownload('https://spoti.fi/fixture. https://open.spotify.com/intl-de/track/ID1?utm_source=copy-link');
    mediaCheck($bot->requests === ['https://spoti.fi/fixture', 'https://open.spotify.com/track/ID1'] && count($bot->uploads) === 1, 'short and direct URL resolve to one track');
    $url = 'https://open.spotify.com/track/ID2';
    foreach (['/large', '/invalid', '/unavailable'] as $path) {
        $bot->audioUrl = $base.$path;
        $before = count($bot->warnings);
        $spotify->spotifyDownload($url);
        mediaCheck(count($bot->warnings) === $before + 1 && !glob($root.'/temp/spotify_*'), 'failed stream cleans up and releases source');
    }
    $bot->audioUrl = $base.'/audio';
    foreach (['reject', 'throw', 'disable', 'ok'] as $mode) {
        $bot->enabled = true;
        $bot->uploadStatus = $mode;
        $before = count($bot->requests);
        $spotify->spotifyDownload($url);
        mediaCheck(count($bot->requests) === $before + 1 && !glob($root.'/temp/spotify_*'), 'temporary file and failed claim cleaned up for '.$mode);
    }
    $bot = new MediaFixtureBot();
    $module = new MediaFixtureInstagram($bot);
    $cache = new CacheHelper();
    $bot->incomingMessage = new IncomingMessage('fixture', json_encode(['message' => $source + ['message_thread_id' => 42, 'is_topic_message' => true]]));
    $queue = new ReflectionMethod(InstagramModule::class, 'queuePendingDownload');
    $queued = 'https://instagram.com/p/queued';
    $queue->invoke($module, $queued);
    mediaCheck($cache->get('pending_quota_downloads')[0]['message_thread_id'] === 42, 'pending source retains its topic');
    $module->preProcess($bot->incomingMessage);
    mediaCheck($bot->requests === [], 'foreground preprocessing does not touch the provider');
    $bot->claimSourceMessageAction('media_download', $queued);
    $pending = new ReflectionMethod(InstagramModule::class, 'retryPendingItem');
    $pending->invoke($module, $cache->get('pending_quota_downloads')[0]);
    mediaCheck($bot->uploads[0]['message_thread_id'] === 42, 'pending delivery explicitly addresses original topic');
    $bot->incomingMessage = new IncomingMessage('fixture', json_encode(['message' => $source + ['message_thread_id' => 999]]));
    $queue->invoke($module, $queued.'2');
    $plain = $cache->get('pending_quota_downloads')[1];
    $bot->claimSourceMessageAction('media_download', $plain['url']);
    $pending->invoke($module, $plain);
    mediaCheck(array_key_exists('message_thread_id', $bot->uploads[1]) && $bot->uploads[1]['message_thread_id'] === null,
        'non-topic replies cannot inherit a triggering thread');
    echo 'media_reliability_checks='.$checks." passed\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($root);
}
