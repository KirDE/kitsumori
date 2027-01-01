<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

use LogicException;
use RuntimeException;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/vendor/autoload.php';

function photoCheck(bool $valid, string $reason): void
{
    if (!$valid) { throw new LogicException($reason); }
}

// Intercept cURL at the transport boundary. Exercise the real size callback,
// metadata parser, GD validation, shared storage and CLI error classification.
final class PhotoWire
{
    public static array $responses = [], $requests = [];
}
function curl_init(string $url): object { return (object)['url'=>$url]; }
function curl_setopt_array(object $ch, array $options): bool { $ch->options = $options; return true; }
function curl_getinfo(object $ch, int $key): int
{
    photoCheck($key === CURLINFO_HTTP_CODE, 'Only the HTTP status is needed');
    return $ch->status;
}
function curl_exec(object $ch): bool
{
    PhotoWire::$requests[] = $ch->url;
    photoCheck((bool)PhotoWire::$responses, 'Unexpected HTTP request');
    [$ch->status, $body] = array_shift(PhotoWire::$responses);
    $page = count(PhotoWire::$requests) === 1;
    $options = $ch->options;
    photoCheck($options[CURLOPT_PROTOCOLS] === CURLPROTO_HTTPS && !$options[CURLOPT_FOLLOWLOCATION]
        && $options[CURLOPT_USERAGENT] === 'KitsuMori/1.0'
        && $options[CURLOPT_HTTPHEADER] === ($page ? ['Accept: text/html', 'Accept-Language: en-GB,en;q=0.9'] : [])
        && !isset($options[CURLOPT_COOKIE]) && !isset($options[CURLOPT_USERPWD])
        && $options[CURLOPT_MAXFILESIZE] === ($page ? 8 * 1024 * 1024 : 10_000_000)
        && $options[CURLOPT_TIMEOUT_MS] > 0 && $options[CURLOPT_TIMEOUT_MS] <= ($page ? 15000 : 20000),
        'Bound anonymous page and photo requests');
    foreach (str_split($body, 65536) as $chunk) {
        if ($options[CURLOPT_WRITEFUNCTION]($ch, $chunk) !== strlen($chunk)) { return false; }
    }
    return true;
}

$root = sys_get_temp_dir().'/instagram-photo-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
putenv('LIBREGET_BIN_DIR='.$root);
putenv('BOT_PLATFORM_CONFIG_FILE='.$root.'/config.php');
putenv('BOT_ID=one');
$platform = ['version'=>2, 'shared'=>['runtimeRoot'=>$root, 'dbPrefix'=>'fixture_'],
    'deployment'=>['webhookUrl'=>'https://example.invalid/fixture'],
    'bots'=>['one'=>['botName'=>'Fixture_A', 'botApiToken'=>'token-a']]];
file_put_contents("$root/config.php", '<?php return '.var_export($platform, true).';');
try {
    file_put_contents("$root/libreget-cli", str_replace("\r\n", "\n", <<<'SH'
#!/bin/sh
dir=$(dirname "$0")
printf '%s\n' "$*" >> "$dir/calls"
test "$1" = --json && test "$2" = info || exit 2
cat "$dir/error" >&2
exit 1
SH));
    chmod("$root/libreget-cli", 0700);
    $error = 'ERROR: [Instagram] Ab_C-02: No video in this post';
    file_put_contents("$root/error", $error);
    $url = 'https://instagram.com/p/Ab_C-02';
    $page = 'https://www.instagram.com/p/Ab_C-02/';
    $display = 'https://scontent.xx.fbcdn.net/display.jpg';
    $best = 'https://scontent.example.cdninstagram.com/photo.jpg?token=signed&x=1';
    $other = 'https://scontent.cdninstagram.com/other.jpg';
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $photo = ['code'=>'Ab_C-02','media_type'=>1,'display_uri'=>$display,'caption'=>['text'=>'Caption & text']];
    $wrap = static fn(?array $inner, string $code = 'Ab_C-02') =>
        ['result'=>['data'=>['xig_polaris_media'=>['code'=>$code, 'if_not_gated_logged_out'=>$inner]]]];
    $html = static fn(array $nodes) => '<script type="application/json">{bad json}</script>'
        .'<script data-sjs type="application/json">'.json_encode(['require'=>[['fixture',[],[$nodes]]]], JSON_THROW_ON_ERROR).'</script>';
    $foreign = ['code'=>'ab_C-02','media_type'=>1,'display_uri'=>$other];
    $recommendations = [$wrap($foreign, $foreign['code']), ['recommended'=>['display_uri'=>$other] + $photo]];
    $target = $photo + ['image_versions2'=>['candidates'=>[
        ['width'=>320,'height'=>240,'url'=>$display], ['width'=>1080,'height'=>810,'url'=>$best],
        ['width'=>4000,'height'=>4000,'url'=>'https://wrong.invalid/photo.jpg'],
    ]]];
    PhotoWire::$responses = [[200,$html([...$recommendations,$wrap($target)])], [200,$png]];
    $result = LibreGet::download($url.'?tracking=secret');
    photoCheck(PhotoWire::$requests === [$page,$best] && $result['resolved_url'] === $url
        && $result['title'] === 'Caption & text' && array_column($result['media'],'type') === ['photo']
        && file_get_contents($result['media'][0]['path']) === $png && str_ends_with($result['media'][0]['path'], '.png')
        && file_get_contents("$root/calls") === "--json info $url\n", 'Store only the verified photo, without another CLI call');

    PhotoWire::$requests = [];
    PhotoWire::$responses = [[200,$html([$wrap($photo)])], [200,$png]];
    $verified = LibreGet::verify($page);
    photoCheck(PhotoWire::$requests === [$page,$display] && $verified === ['platform'=>'instagram',
        'type'=>'Photo','items'=>['photo'],'bytes'=>strlen($png)], 'Smoke verification uses the same display_uri fallback');

    $reject = static function (string $source, array $responses, array $expected): void {
        PhotoWire::$requests = [];
        PhotoWire::$responses = $responses;
        try { LibreGet::download($source); }
        catch (RuntimeException $exception) {
            photoCheck(PhotoWire::$requests === $expected && !PhotoWire::$responses
                && !preg_match('~https?://|signed|/tmp/~', $exception->getMessage()), 'Reject safely at the expected stage');
            return;
        }
        throw new LogicException('Unexpected Instagram photo success');
    };
    foreach ([
        $html($recommendations), $html([$wrap(null)]), $html([$wrap($photo, 'wrong')]), $html([$wrap($foreign)]),
        '<script>'.json_encode($wrap($photo)).'</script>', '<meta property="og:image" content="'.$other.'">',
        $html([$wrap(['media_type'=>2] + $photo)]), $html([$wrap(['media_type'=>8] + $photo)]),
        $html([$wrap(['carousel_media'=>[$photo]] + $photo)]), $html([$wrap(['video_versions'=>[['url'=>$other]]] + $photo)]),
        $html([$wrap(['user'=>['is_private'=>true]] + $photo)]), $html([$wrap(['is_gated'=>true] + $photo)]),
        $html([$wrap(['edge_sidecar_to_children'=>['edges'=>[$photo]]] + $photo)]),
    ] as $body) { $reject($url, [[200,$body]], [$page]); }
    foreach (['http://scontent.cdninstagram.com/x', 'https://x.cdninstagram.com.evil.invalid/x',
        'https://x.fbcdn.net@127.0.0.1/x', 'https://x.fbcdn.net:8443/x', 'https://127.0.0.1/x',
        'https://x.fbcdn.net/x#fragment', "https://x.fbcdn.net/x\n"] as $bad) {
        $reject($url, [[200,$html([$wrap(['display_uri'=>$bad] + $photo)])]], [$page]);
    }
    $valid = $html([$wrap($photo)]);
    $reject($url, [[302,$valid]], [$page]);
    $reject($url, [[200,$valid.str_repeat(' ', 8 * 1024 * 1024)]], [$page]);
    foreach ([[302,$png],[200,'<html>not an image</html>'],[200,str_repeat('x', 10_000_001)]] as $reply) {
        $reject($url, [[200,$valid],$reply], [$page,$display]);
    }
    foreach (['https://instagram.com/reel/Ab_C-02/', 'https://instagram.com/tv/Ab_C-02/',
        'https://www.tiktok.com/@fixture/photo/123'] as $source) { $reject($source, [], []); }
    foreach (['HTTP 429', 'HTTP 403', 'Login required', 'HTTP 403 '.$error, 'DRM '.$error, 'not found', 'timeout'] as $message) {
        file_put_contents("$root/error", $message);
        $reject($url, [], []);
    }
    $logs = file_get_contents(glob("$root/logs/instaLog_*")[0]);
    photoCheck(!preg_match('~https?://|signed|secret|/tmp/|Caption~', $logs)
        && !str_contains(file_get_contents("$root/calls"), 'signed') && !glob("$root/temp/libreget-*/", GLOB_ONLYDIR),
        'Keep signed URLs out of arguments and logs and remove workspaces');
    echo "instagram_photo=passed\n";
} finally {
    LibreGetJob::remove($root);
}
