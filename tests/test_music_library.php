<?php
declare(strict_types=1);

use kirde\KobametalBot\{Bot, IncomingMessage, TelegramApiClient};
use kirde\KobametalBot\Helpers\MusicCatalogue;
use kirde\KobametalBot\Modules\{Module, MusicModule, PsychoModule, SongModule};

require dirname(__DIR__).'/vendor/autoload.php';

// Inert files only. No audio decoding, external model requests or Telegram traffic.
class getID3
{
    public function analyze($path): array
    {
        return ['playtime_seconds'=>123,'tags'=>['id3v2'=>['title'=>['Wrong embedded title']]]];
    }
}

final class LibraryBot extends Bot
{
    public array $audio = [], $messages = [], $queries = [];
    public string $answer = '';
    public ?Closure $duringSearch = null;

    public function __construct(string $name, public array $profiles)
    {
        $config = ['botName'=>$name,'botApiToken'=>'fixture-'.$name];
        $client = new TelegramApiClient($config, function(string $url, array $options): array {
            $post = $options[CURLOPT_POSTFIELDS];
            $this->audio[] = [$post['audio']->getFilename(),$post['title'],$post['chat_id'],$post['duration']];
            return ['{"ok":true,"result":{"message_id":1}}',200,0];
        });
        parent::__construct($config,null,$client);
        $this->chatId = -123;
        $this->messageId = 1;
    }

    public function themeProfile(int|string|null $chatId = null): array { return $this->profiles[$chatId ?? $this->chatId]; }
    public function t(string $key,array $parameters=[],int|string|null $chatId=null): string { return $key; }
    public function sendMessage($text,$param=[]) { $this->messages[] = $text; }
    public function getModule(string $name): ?Module { return new LibraryAi($this); }
    public function aiAccessAllowed(): bool { return true; }
    public function chatAiPolicy(int|string|null $chatId = null): array { return ['active'=>false]; }
    public function log($text) {}
}

final class LibraryAi extends Module
{
    public function getDescription(): string { return ''; }
    public function handle(IncomingMessage $message,array $params): void {}
    public function query($request,$fixed): string
    {
        $this->bot->queries[] = [$request,$fixed];
        if ($this->bot->duringSearch) ($this->bot->duringSearch)();
        return $this->bot->answer;
    }
}

function checkMusic(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

$tmp = sys_get_temp_dir().'/music-library-'.bin2hex(random_bytes(6));
$root = $tmp.'/runtime/songs';
mkdir($root.'/Album',0700,true);
$env = getenv('BOT_PLATFORM_CONFIG_FILE');
try {
    $config = $tmp.'/config.php';
    file_put_contents($config,'<?php return '.var_export(['runtimeRoot'=>$tmp.'/runtime'],true).';');
    putenv('BOT_PLATFORM_CONFIG_FILE='.$config);
    $first = ['id'=>'same','title'=>'Echo','asset'=>'Album/first.mp3'];
    $second = ['id'=>'same','title'=>'Echo','asset'=>'Album/second.FLAC'];
    $shared = ['id'=>'shared','title'=>'Sky','asset'=>'common.mp3'];
    $left = ['id'=>'amber','title'=>'Amber','asset'=>'left.mp3'];
    $right = ['id'=>'blue','title'=>'Blue','asset'=>'right.mp3'];
    $a = ['songs'=>[$first,$left,$shared,
        ['id'=>'absent','title'=>'Absent','asset'=>'missing.mp3'],
        ['id'=>'escape','title'=>'Outside','asset'=>'../outside.mp3'],
        ['id'=>'link','title'=>'Linked','asset'=>'linked.mp3'],
        ['id'=>'wrong','title'=>'Text','asset'=>'ignored.txt'],
    ]];
    $b = ['songs'=>[$second,$right,$shared]];
    $bot = new LibraryBot('one', [-123=>$a,-456=>$b]);
    $other = new LibraryBot('two', [-123=>$b]);
    $music = new MusicModule($bot);
    $msg = new IncomingMessage('fixture',json_encode(['message'=>[
        'message_id'=>1,'text'=>'/music','chat'=>['id'=>-123,'type'=>'supergroup'],'from'=>['id'=>1],
    ]]));
    $music->handle($msg,[]);
    checkMusic($bot->messages===['common.music_unavailable'] && !$bot->queries && !$bot->audio,
        'Empty storage never invokes the model or transport');
    foreach ([$first,$second,$shared,$left,$right] as $track) file_put_contents($root.'/'.$track['asset'],'fixture');
    file_put_contents($root.'/ignored.txt','fixture');
    file_put_contents($root.'/unlisted.mp3','fixture');
    file_put_contents($tmp.'/runtime/outside.mp3','fixture');
    if (PHP_OS_FAMILY!=='Windows') symlink($tmp.'/runtime/outside.mp3',$root.'/linked.mp3');
    checkMusic(MusicCatalogue::resolve($a)->titles===['Echo','Amber','Sky'], 'Only declared readable assets become candidates');
    checkMusic(!MusicCatalogue::resolve(['songs'=>[$first,$second]])->candidates(), 'Ambiguous duplicate IDs fail closed');
    foreach (['ECH','echo','same'] as $query) {
        $music->handle($msg,[$query]);
        checkMusic(end($bot->audio)===[$root.'/Album/first.mp3','Echo',-123,123], 'Local ID or title chooses the declared file');
    }
    checkMusic(!$bot->queries, 'Simple lookups need no model');
    (new MusicModule($other))->handle($msg,['Echo']);
    checkMusic(end($other->audio)===[$root.'/Album/second.FLAC','Echo',-123,123], 'Same ID and title on another bot select its own file');
    $bot->answer = " shared\n";
    $music->handle($msg,['different spelling']);
    [$request,$prompt] = end($bot->queries);
    checkMusic($request==='different spelling' && str_contains($prompt,'"id":"amber"') && str_contains($prompt,'"title":"Sky"')
        && !str_contains($prompt,'Blue') && !str_contains($prompt,'Absent') && !str_contains($prompt,$root)
        && !str_contains($prompt,'.mp3') && end($bot->audio)[0]===$root.'/common.mp3', 'Model sees only active IDs and titles');
    foreach (['blue','https://example.invalid/a.mp3',$config,'','shared.mp3',$root.'/Album/first.mp3'] as $answer) {
        $bot->answer = $answer;
        $before = count($bot->audio);
        $music->handle($msg,['unmatched alias']);
        checkMusic(count($bot->audio)===$before && end($bot->messages)==='common.music_not_found', 'Reject non-catalogue answers');
    }
    $bot->answer = 'same';
    $bot->duringSearch = static function() use ($bot,$b): void { $bot->profiles[-123] = $b; };
    $before = count($bot->audio);
    $music->handle($msg,['unmatched alias']);
    checkMusic(count($bot->audio)===$before,'Switching profiles during lookup invalidates the previous file');
    $bot->duringSearch = null;
    $music->handle($msg,['unmatched alias']);
    checkMusic(end($bot->audio)[0]===$root.'/Album/second.FLAC' && !str_contains(end($bot->queries)[1],'Amber'),
        'Same chat uses the newly selected profile');
    $bot->profiles[-123] = $a;
    $bot->chatId = -456;
    $music->handle($msg,['shared']);
    checkMusic(end($bot->audio)===[$root.'/common.mp3','Sky',-456,123], 'Explicit sharing across profile and chat');
    for ($i=0; $i<12; ++$i) {
        $music->handle($msg,[]);
        checkMusic(in_array(end($bot->audio)[0],[$root.'/common.mp3',$root.'/Album/second.FLAC',$root.'/right.mp3'],true),
            'Random selection stays within active assets');
    }
    (new SongModule($bot))->handle($msg,[]);
    checkMusic(in_array(end($bot->messages),['Echo','Blue','Sky'],true),'Random title uses the same catalogue');
    (new PsychoModule($bot))->handle($msg,[]);
    [$title,$prompt] = end($bot->queries);
    checkMusic(in_array($title,['Echo','Blue','Sky'],true) && str_contains($prompt,'Echo, Blue, Sky')
        && !str_contains($prompt,'Amber'), 'Interpretation uses only the destination titles');
    $before = count($bot->audio);
    $bot->duringSearch = static function() use ($root): void { unlink($root.'/Album/second.FLAC'); };
    $music->handle($msg,['unmatched alias']);
    checkMusic(count($bot->audio)===$before,'Removed audio cannot be delivered from a stale selection');
    $bot->profiles[-456] = ['songs'=>[]];
    $calls = count($bot->queries);
    $music->handle($msg,['Echo']);
    checkMusic(count($bot->audio)===$before && count($bot->queries)===$calls
        && end($bot->messages)==='common.music_unavailable','Empty profile never falls back to inventory');
    checkMusic(!MusicCatalogue::resolve(['songs'=>['Echo']])->candidates(),'Legacy titles never authorize an asset by name');
    putenv('BOT_PLATFORM_CONFIG_FILE='.$tmp.'/absent.php');
    checkMusic(!MusicCatalogue::resolve($a)->candidates(),'Missing runtime root fails closed');
    echo "music_catalogue=passed\n";
} finally {
    putenv($env===false ? 'BOT_PLATFORM_CONFIG_FILE' : 'BOT_PLATFORM_CONFIG_FILE='.$env);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    rmdir($tmp);
}
