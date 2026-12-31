<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/vendor/autoload.php';

use kirde\KobametalBot\Helpers\{LibreGet, LibreGetJob, LibreGetSource, MediaDownloader, PlatformConfig};

function libreCheck(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}
function libreReject(callable $work, string $reason): void
{
    try { $work(); }
    catch (RuntimeException|LengthException $error) {
        libreCheck(str_contains($error->getMessage(), $reason), 'Unexpected error: '.$error->getMessage());
        return;
    }
    throw new RuntimeException('Expected failure: '.$reason);
}

if (($argv[1] ?? '') === 'worker') {
    $result = LibreGet::download('https://instagram.com/p/parallel/');
    echo $result['media'][0]['path'];
    exit;
}
if (($argv[1] ?? '') === 'providers') {
    exit(MediaDownloader::usesLibreGet() === ($argv[2] === 'libreget')
        && MediaDownloader::usesSpotifyRapidApi() === ($argv[3] === 'rapidapi')
        && MediaDownloader::usesInstagramStoriesRapidApi() === ($argv[4] === 'rapidapi') ? 0 : 1);
}

$root = sys_get_temp_dir().'/libreget-tests-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$platform = ['version'=>2, 'shared'=>['runtimeRoot'=>$root, 'dbPrefix'=>'fixture_'],
    'deployment'=>['webhookUrl'=>'https://example.invalid/fixture'], 'bots'=>[
        'one'=>['botName'=>'Fixture_A', 'botApiToken'=>'token-a'],
        'two'=>['botName'=>'Fixture_B', 'botApiToken'=>'token-b'],
    ]];
$config = $root.'/config.php';
file_put_contents($config, '<?php return '.var_export($platform, true).';');
putenv('BOT_PLATFORM_CONFIG_FILE='.$config);
putenv('BOT_ID=one');
putenv('LIBREGET_BIN_DIR='.$root);
putenv('TEST_PRIVATE_KEY=fixture-private-value');
$processes = [];
try {
    libreCheck(MediaDownloader::usesLibreGet() && MediaDownloader::usesSpotifyRapidApi()
        && MediaDownloader::usesInstagramStoriesRapidApi(), 'Only Stories and Spotify default to RapidAPI');
    foreach (['libreget', 'rapidapi'] as $social) {
        foreach (['rapidapi', 'disabled'] as $spotify) {
            foreach (['rapidapi', 'disabled'] as $stories) {
                $variant = $platform;
                $variant['shared']['mediaDownloader'] = $social;
                $variant['shared']['spotifyDownloader'] = $spotify;
                $variant['shared']['instagramStoriesDownloader'] = $stories;
                $path = $root."/$social-$spotify-$stories.php";
                file_put_contents($path, '<?php return '.var_export($variant, true).';');
                $process = proc_open([PHP_BINARY, __FILE__, 'providers', $social, $spotify, $stories], [], $pipes, null,
                    ['BOT_PLATFORM_CONFIG_FILE'=>$path] + getenv());
                libreCheck(proc_close($process) === 0, "Independent settings for $social, $spotify and $stories");
            }
        }
    }
    $bad = $platform;
    $bad['bots']['one']['mediaDownloader'] = 'rapidapi';
    libreReject(fn()=>PlatformConfig::forBot($bad, 'one'), 'shared media downloader');
    $bad = $platform;
    $bad['shared']['mediaDownloader'] = 'wrong';
    libreReject(fn()=>PlatformConfig::forBot($bad, 'one'), 'shared media downloader');
    $bad = $platform;
    $bad['bots']['one']['instagramStoriesDownloader'] = 'disabled';
    libreReject(fn()=>PlatformConfig::forBot($bad, 'one'), 'shared Instagram Stories downloader');
    $bad = $platform;
    $bad['shared']['instagramStoriesDownloader'] = 'libreget';
    libreReject(fn()=>PlatformConfig::forBot($bad, 'one'), 'shared Instagram Stories downloader');

    foreach (['https://evil.invalid/reel/a/', 'https://instagram.com.invalid/p/test/',
        'https://instagram.com:8080/p/test', 'https://other@instagram.com/p/test',
        'https://youtube.com/watch?v=short', 'https://youtube.com/playlist?list=a',
        'https://www.facebook.com/profile', 'https://pinterest.com/search/pins/',
        'https://open.spotify.com/track/1', 'https://x.com/fixture/status/1;touch',
        'https://www.tiktok.com/@fixture/photo/1/../../2'] as $url) {
        libreReject(fn()=>LibreGetSource::resolve($url), 'Unsupported');
    }
    libreReject(fn()=>LibreGetSource::resolve('https://instagram.com/stories/fixture/123'), 'Stories');
    libreReject(fn()=>LibreGetSource::resolve('https://t.co/abc', fn()=>'https://youtube.com/watch?v=0123456789A'), 'Unsupported');
    libreReject(fn()=>LibreGetSource::resolve('https://pin.it/abc', fn()=>'https://pin.it/abc'), 'Unsupported');
    libreCheck(LibreGetSource::resolve('https://pin.it/abc', static fn($url) => str_contains($url,'pin.it')
        ? 'https://api.pinterest.com/url_shortener/abc/redirect/' : 'https://www.pinterest.com/pin/name--123/')
        === 'https://www.pinterest.com/pin/123/', 'Only a pin short link may use the intermediate resolver');
    foreach (['https://t.co/abc'=>'https://mobile.twitter.com/test/status/123/video/1',
        'https://fb.watch/abc/'=>'https://www.facebook.com/watch/?v=123',
        'https://pin.it/abc'=>'https://www.pinterest.de/pin/123/',
        'https://vm.tiktok.com/abc/'=>'https://www.tiktok.com/@fixture/photo/123'] as $short=>$target) {
        libreCheck(LibreGetSource::resolve($short, fn()=>$target) === $target, 'Same-site short link');
    }
    libreCheck(LibreGetSource::resolve('https://youtu.be/0123456789A?list=x&t=10') ===
        'https://www.youtube.com/watch?v=0123456789A', 'Canonical single video');

    $image = imagecreatetruecolor(30, 30);
    imagejpeg($image, $root.'/slide.jpg');
    $gen = proc_open(['ffmpeg','-nostdin','-v','error','-f','lavfi','-i','color=s=80x60:r=5',
        '-t','1','-c:v','libx264','-an',$root.'/clip.mp4'], [], $pipes);
    libreCheck(proc_close($gen) === 0, 'Generate a silent synthetic clip');
    $gen = proc_open(['ffmpeg','-nostdin','-v','error','-f','lavfi','-i','color=s=1080x1920:r=2',
        '-t','1','-c:v','mpeg4','-an',$root.'/portrait.mp4'], [], $pipes);
    libreCheck(proc_close($gen) === 0, 'Generate a silent non-H.264 portrait clip');
    // The Linux shebang needs LF even when Docker mounts a Windows checkout.
    file_put_contents($root.'/libreget-cli', str_replace("\r\n", "\n", <<<'CLI'
#!/usr/bin/env php
<?php
if (getenv('TEST_PRIVATE_KEY') || getenv('BOT_PLATFORM_CONFIG_FILE') || getenv('HOME') !== getcwd()) { exit(4); }
if ($argv[1] === 'info') {
    // A caption must not inject a URL into the native, human-readable list.
    echo "Platform: tiktok\nType: Carousel\nFormats: 2\n  photo_1  jpg  ? https://evil.invalid/1.jpg\n  photo_2  jpg  ? https://evil.invalid/2.jpg\n";
    exit;
}
[$exe, $json, $action, $url] = $argv;
if ($json !== '--json' || str_contains($url,'?')) { exit(5); }
$id = basename($url);
$platform = match (parse_url($url, PHP_URL_HOST)) {
    'www.threads.com' => 'threads', 'www.tiktok.com' => 'tiktok', default => 'instagram',
};
$type = match($id) { 'mixed','123','124','partial'=>'Carousel', 'large','456'=>'Video', default=>'Photo' };
if ($action === 'info') {
    if ($id === 'denied') { fwrite(STDERR,"HTTP 403 https://invalid.example/path?secret=hidden /tmp/private"); exit(1); }
    if ($id === 'parallel') {
        file_put_contents(__DIR__.'/entered',getcwd()."\n",FILE_APPEND|LOCK_EX);
        $stop = microtime(true)+8;
        while (!is_file(__DIR__.'/release') && microtime(true)<$stop) { usleep(10000); }
    }
    echo json_encode(['platform'=>$platform,'url'=>$url,'title'=>$id==='124'?str_repeat('z',300):'caption',
        'media_type'=>$type,'format_count'=>$id === 'mixed' ? 11 : 2]);
    exit;
}
$dir = $argv[array_search('-o',$argv)+1];
if ($action !== 'download' || dirname($dir) !== getcwd() || !is_dir($dir)) { exit(6); }
if ($id === 'mixed') {
    foreach ([11,10,8,7,6,5,4,3,2,1] as $i) { copy(__DIR__.'/slide.jpg', "$dir/item_$i.jpg"); }
    copy(__DIR__.($platform === 'threads' ? '/clip.mp4' : '/portrait.mp4'), "$dir/item_9.mp4");
    $path = "$dir/item_11.jpg";
} elseif ($id === '123') {
    foreach ([1,2] as $i) { copy(__DIR__.'/slide.jpg', $path = "$dir/post_photo_$i.jpg"); }
} elseif ($id === '456') {
    // The highest-resolution TikTok file may be HEVC at every requested height.
    $selector = $argv[array_search('--format',$argv)+1];
    if (!str_starts_with($selector, 'b[ext=mp4][vcodec^=h264]')
        || !str_contains($selector,'[vcodec^=avc1]') || in_array('-q',$argv)) { exit(7); }
    copy(__DIR__.'/clip.mp4', $path = "$dir/tiktok.mp4");
} elseif ($id === 'large') {
    $path = "$dir/large.mp4";
    $height = in_array('-q',$argv) ? $argv[array_search('-q',$argv)+1] : 'best';
    file_put_contents(__DIR__.'/quality',$height."\n",FILE_APPEND);
    if ($height === '720') { copy(__DIR__.'/clip.mp4', $path); }
    else { ftruncate(fopen($path,'w'),1900000000); }
} elseif ($id === 'linked') {
    symlink(__DIR__.'/slide.jpg', $path = "$dir/link.jpg");
} else {
    copy(__DIR__.'/slide.jpg', $path = "$dir/item_1.jpg");
    if ($id === 'escape') { $path = __DIR__.'/slide.jpg'; }
}
echo "{\"type\":\"progress\",\"percent\":95}\n";
echo json_encode(['type'=>'complete','platform'=>$platform,'success'=>$id!=='failed','file_path'=>$path])."\n";
CLI));
    chmod($root.'/libreget-cli', 0700);
    $ig = 'https://www.instagram.com/p/';
    $album = LibreGet::download($ig.'mixed/?token=do-not-log');
    libreCheck($album['title'] === 'caption' && count($album['media']) === 11
        && $album['media'][8]['type'] === 'video' && $album['media'][9]['type'] === 'photo'
        && $album['media'][8]['duration'] === 1 && $album['media'][0]['source_kind'] === 'instagram'
        && array_all($album['media'], fn($item)=>is_file($item['path'])), 'Mixed album survives cleanup in numeric order');
    $portrait = $album['media'][8];
    libreCheck([$portrait['width'], $portrait['height']] === [1080, 1920], 'Preserve portrait resolution');
    $probe = proc_open(['ffprobe','-v','error','-show_entries','stream=codec_name','-of','csv=p=0',$portrait['path']],
        [1=>['pipe','w']], $pipes);
    $codecs = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    libreCheck(proc_close($probe) === 0 && trim($codecs) === 'h264', 'Transcode the silent slide without adding audio');
    $thread = LibreGet::download('https://threads.net/@fixture/post/mixed?xmt=do-not-log');
    libreCheck($thread['resolved_url'] === 'https://www.threads.com/@fixture/post/mixed'
        && array_column($thread['media'], 'type') === array_column($album['media'], 'type')
        && $thread['media'][8]['width'] === 80, 'Threads mixed carousel preserves slide order and video dimensions');
    $ready = $root.'/threads.ready';
    mkdir($ready);
    copy("$root/slide.jpg", "$ready/item-0.jpg");
    copy("$root/portrait.mp4", "$ready/item-1.mp4");
    file_put_contents("$ready/album.json", json_encode(['post'=>'/@fixture/post/mixed', 'title'=>'Album',
        'items'=>[['type'=>'photo','size'=>filesize("$root/slide.jpg")],
                  ['type'=>'video','size'=>filesize("$root/portrait.mp4")]]], JSON_THROW_ON_ERROR));
    $nas = LibreGet::prepareThreadsAlbum($ready, ['canonical'=>'https://www.threads.com/share/example',
        'requester'=>hash('sha256','fixture'), 'chat_id'=>-100]);
    libreCheck($nas['resolved_url'] === $thread['resolved_url'] && array_column($nas['media'],'type') === ['photo','video']
        && $nas['media'][1]['height'] === 1920 && count(scandir($ready)) === 5
        && array_all($nas['media'], fn($item)=>is_file($item['path'])), 'Prepare an ordered NAS album and keep ready inputs intact');
    $photos = LibreGet::download('https://www.tiktok.com/@example/photo/123');
    libreCheck(array_column($photos['media'], 'type') === ['photo','photo'], 'Both TikTok photos kept');
    $tiktok = LibreGet::download('https://www.tiktok.com/@example/video/456');
    libreCheck($tiktok['media'][0]['type'] === 'video', 'Prefer compatible TikTok video before retrying at lower quality');
    libreReject(fn()=>LibreGet::download('https://www.tiktok.com/@example/photo/124'), 'photo source');
    $video = LibreGet::download($ig.'large');
    libreCheck($video['media'][0]['width'] === 80 && file_get_contents($root.'/quality') === "best\n720\n",
        'Oversized video discarded before lower-quality retry');
    foreach (['escape'=>'mismatched','linked'=>'Unsafe','partial'=>'incomplete','failed'=>'confirm','denied'=>'403'] as $id=>$why) {
        libreReject(fn()=>LibreGet::download($ig.$id), $why);
    }
    $logs = file_get_contents(glob($root.'/logs/instaLog_*')[0]);
    libreCheck(!preg_match('~secret|https?://|/tmp|do-not-log|hidden~', $logs), 'Logs exclude raw URLs, paths and CLI output');
    $temp = $root.'/temp';
    libreReject(fn()=>LibreGetJob::withSlot($temp, fn($job)=>$job->run([PHP_BINARY,'-r','sleep(15);'], 1)), 'timed out');
    libreReject(fn()=>LibreGetJob::withSlot($temp, fn($job)=>$job->run([PHP_BINARY,'-r','echo str_repeat("a",400000);'], 2)), 'output exceeded');
    foreach (['one','two'] as $id) {
        $processes[$id] = proc_open([PHP_BINARY,__FILE__,'worker'], [1=>['file',$root.'/'.$id,'w']], $pipes, null,
            ['BOT_ID'=>$id]+getenv());
    }
    $stop = microtime(true)+5;
    while (count(@file($root.'/entered') ?: []) < 2 && microtime(true)<$stop) { usleep(10000); }
    libreCheck(count(array_unique(file($root.'/entered'))) === 2, 'Two bot workers run in distinct workspaces');
    libreReject(fn()=>LibreGet::download($ig.'extra'), 'busy');
    touch($root.'/release');
    foreach ($processes as $id=>$process) {
        $exit = proc_close($process);
        unset($processes[$id]);
        libreCheck($exit === 0 && is_file(file_get_contents($root.'/'.$id)), 'Worker stored a valid result');
    }
    libreCheck(file_get_contents($root.'/one') !== file_get_contents($root.'/two')
        && glob($temp.'/libreget-*', GLOB_ONLYDIR) === [], 'No overwritten files or leaked job directories');
    echo "libreget_adapter=passed\n";
} finally {
    touch($root.'/release');
    foreach ($processes as $process) { proc_close($process); }
    LibreGetJob::remove($root);
}
