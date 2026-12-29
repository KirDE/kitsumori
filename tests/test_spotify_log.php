<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use kirde\KobametalBot\Spotify;

require dirname(__DIR__).'/vendor/autoload.php';

if (!method_exists(Spotify::class, 'requestMetadata')) { throw new RuntimeException('Fixture transport unavailable'); }

final class SpotifyLogFixture extends Spotify
{
    public array $responses = [];

    protected function requestMetadata(): array
    {
        return array_shift($this->responses) ?? throw new RuntimeException('Unexpected provider request');
    }
}

function spotifyLogCheck(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

$root = preg_replace('/^[A-Za-z]:/', '', str_replace('\\', '/', sys_get_temp_dir())).'/spotify-log-'.bin2hex(random_bytes(6));
mkdir($root, 0700, true);
try {
    $key = 'fixture-hidden-key';
    $config = ['runtimeRoot'=>$root, 'botName'=>'Fixture', 'storageBotName'=>'@fixture-store', 'rapidApiSpotifyKey'=>$key];
    file_put_contents($root.'/config.php', '<?php return '.var_export($config, true).';');
    putenv('BOT_PROFILE_ROOT');
    putenv('BOT_PLATFORM_CONFIG_FILE='.$root.'/config.php');

    $client = new SpotifyLogFixture('https://open.spotify.com/intl-de/track/ABC123?si=fixture-hidden-tag');
    $link = 'https://media.example.test/file?signature=fixture-hidden-signature';
    $track = ['title'=>'Fixture track', 'artists'=>['First', 'Second'], 'album'=>'Test album', 'downloadLink'=>$link];
    $client->responses = [
        [json_encode(['success'=>true, 'data'=>$track]), 200, 0],
        [json_encode(['success'=>true, 'message'=>"Quota exceeded $key"]), 429, 0],
        ['{"success":false,"error":{"message":"Unavailable"}}', 200, 0],
        ['{"success":true,"data":{"title":"Pending","downloadLink":""}}', 200, 0],
        [false, 0, CURLE_OPERATION_TIMEDOUT],
    ];
    spotifyLogCheck($client->getMeta()['data'] === $track && $client->getUrl() === $link,
        'The log copy must not change provider metadata or the signed URL used for delivery');
    for ($i=0; $i<4; $i++) { $client->getMeta(); }
    (new SpotifyLogFixture('invalid'))->getMeta();

    $rows = [];
    foreach (glob($root.'/logs/spotifyLog_*.txt') as $file) {
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
            spotifyLogCheck(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d;/', $line) === 1,
                'Each lookup must occupy a single timestamped line');
            spotifyLogCheck(!str_contains($line, 'fixture-hidden') && !str_contains($line, 'media.example.test'),
                'Credentials, tracking parameters and download links must not enter the log');
            $row = json_decode(substr($line, 20), true, flags: JSON_THROW_ON_ERROR);
            spotifyLogCheck($row['event'] === 'spotify_track_lookup' && $row['bot_name'] === '@fixture-store',
                'Use the shared storage identity on every event');
            $rows[] = $row;
        }
    }
    spotifyLogCheck(count($rows) === 6, 'One event per lookup, including preflight rejection');
    [$ok, $http, $provider, $pending, $transport, $invalid] = $rows;
    spotifyLogCheck($ok['success'] && $ok['http_status'] === 200 && $ok['download_available']
        && $ok['track_url'] === 'https://open.spotify.com/track/ABC123' && $ok['data']['title'] === 'Fixture track'
        && $ok['data']['artists'] === 'First, Second' && $ok['data']['album'] === 'Test album', 'Missing track metadata');
    spotifyLogCheck(!$http['success'] && $http['http_status'] === 429 && str_contains($http['message'], 'Quota exceeded'),
        'Report the HTTP failure without the echoed key');
    spotifyLogCheck(!$provider['success'] && $provider['http_status'] === 200 && str_contains($provider['message'], 'Unavailable'),
        'Record provider rejections even with HTTP 200');
    spotifyLogCheck(!$pending['download_available'] && $pending['data']['title'] === 'Pending', 'Distinguish a missing download');
    spotifyLogCheck(!$transport['success'] && $transport['http_status'] === 0 && !empty($transport['message']), 'Transport failure');
    spotifyLogCheck(!$invalid['success'] && $invalid['http_status'] === null && !empty($invalid['message']), 'Rejected input');
} finally {
    foreach (glob($root.'/logs/spotifyLog_*.txt') as $file) { unlink($file); }
    @rmdir($root.'/logs');
    @unlink($root.'/config.php');
    rmdir($root);
}
echo "spotify_log=passed\n";
