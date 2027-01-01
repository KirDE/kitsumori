<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, IncomingMessage};
use kirde\KobametalBot\Helpers\{ChatWrappedCards, ChatWrappedLexicon, ChatWrappedPersonal, ChatWrappedStats, ChatWrappedStories, Localization};
use kirde\KobametalBot\Modules\WrappedModule;
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';

function checkWrappedLimit(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

$date = new DateTimeImmutable('2025-01-01 UTC');
$streams = count(get_resources('stream'));
$limited = static function (ChatWrappedLexicon $scan, string $reason) use ($date,$streams): void {
    checkWrappedLimit(count(get_resources('stream')) === $streams, 'release all streams on '.$reason);
    // Later posts must not restart a scan or supply a winner from a different slice.
    foreach ([1,2,3] as $i) {
        $scan->record('violet airship',$i,300000+$i,$date->modify("+$i days"),personal:true);
    }
    [$dna,$people,$speaker,$habits,$topics] = $scan->result();
    checkWrappedLimit(($dna['limit'] ?? null) === $reason && !$dna['phrases'] && !$dna['months']
        && !$dna['words'] && $dna['profile'] === null && $dna['shared_words'] === null
        && $dna['profile_posts'] === null && !$people && !$speaker && !$habits && !$topics
        && !$scan->previewSources() && !$scan->topPersonalWords(), 'discard partial rankings on '.$reason);
};

$scan = new ChatWrappedLexicon();
for ($i=1; $i<=250001; ++$i) { $scan->record('/',1,$i,$date); }
$limited($scan,'messages');
$scan = new ChatWrappedLexicon();
$block = '/'.str_repeat('a',16383);
for ($i=1; $i<=1025; ++$i) { $scan->record($block,1,$i,$date); }
$limited($scan,'input_bytes');
$scan = new ChatWrappedLexicon();
for ($i=1; $i<=98305; ++$i) { $scan->record('comet',1,$i,$date); }
$limited($scan,'bucket');

$groupScan = new ChatWrappedLexicon();
$personalScan = new ChatWrappedLexicon();
for ($i=0; $i<129; ++$i) {
    $words = [];
    for ($j=0; $j<1024; ++$j) {
        $words[] = 'sky'.strtr(dechex($i*1024+$j),'0123456789','ghijklmnop');
    }
    $groupScan->record(implode(', ',$words),1,$i+1,$date);
    $personalScan->record(implode(', ',$words),1,$i+1,$date,personal:true);
}
$limited($groupScan,'dictionary');
$limited($personalScan,'dictionary');

// Reproduce the final bytes of a full spill budget without allocating 128 MiB in CI.
$scan = new ChatWrappedLexicon();
$budget = new ReflectionProperty($scan,'tempBytes');
$budget->setValue($scan,128*1024*1024-43);
$scan->record('comet',1,1,$date);
checkWrappedLimit($budget->getValue($scan) === 128*1024*1024, 'pending record fits exactly');
$scan->record('comet',1,2,$date);
$limited($scan,'temp_bytes');

// Losing even a whole record on disk invalidates the entire analysis.
$scan = new ChatWrappedLexicon();
for ($i=1; $i<=2048; ++$i) { $scan->record('comet',1,$i,$date); }
$buckets = (new ReflectionProperty($scan,'streams'))->getValue($scan);
ftruncate(reset($buckets), 43);
$scan->result();
$limited($scan,'storage');

$pdo = new PDO('sqlite::memory:');
$pdo->exec("CREATE TABLE w_bot_messages(bot_name TEXT,chat_id INTEGER,user_id INTEGER,type TEXT,date TEXT,
        reply_to_message_id INTEGER,message_id INTEGER,message TEXT);
    CREATE TABLE w_bot_users(bot_name TEXT,user_id INTEGER,user_first_name TEXT);
    CREATE TABLE w_bot_chat_settings(bot_name TEXT,chat_id INTEGER,config_json TEXT,revision INTEGER);
    CREATE TABLE w_bot_state(bot_name TEXT,state TEXT,value TEXT,PRIMARY KEY(bot_name,state))");
$chat = -10012345;
$put = $pdo->prepare("INSERT INTO w_bot_messages VALUES ('A',?,?,'text',?,NULL,?,?)");
foreach ([1,1,1,2,3] as $i=>$user) {
    $put->execute([$chat,$user,"2025-01-0".($i+1)." 12:00:00",$i+1,'violet airship']);
}
$config = ['botName'=>'Synthetic','storageBotName'=>'A','botApiToken'=>'999:fixture',
    'timezone'=>'UTC','botApiHost'=>'https://example.invalid','dbPrefix'=>'w_'];
$db = new Medoo(['type'=>'sqlite','prefix'=>'w_','pdo'=>$pdo]);
$bot = new class($config,$db) extends Bot {
    public function log($text) { throw new RuntimeException('Unexpected command failure'); }
    public function sendMediaGroup(array $paths, $param = []) { throw new RuntimeException('Unexpected transport'); }
};
$request = static function (int $group,int $actor,string $command) use ($bot): IncomingMessage {
    $bot->chatId = $group;
    $bot->userId = $actor;
    return $bot->incomingMessage = new IncomingMessage('Synthetic',json_encode(['message'=>[
        'from'=>['id'=>$actor,'is_bot'=>false],'chat'=>['id'=>$group,'type'=>'supergroup'],
        'message_id'=>42,'text'=>$command,
    ]]));
};
$request($chat,1,'/wrapped_me 2025');
$stats = new ChatWrappedStats($bot);
$utc = new DateTimeZone('UTC');
$labels = [];
$full = $stats->report($chat,2025,$utc,$utc,$labels);
checkWrappedLimit(!$full['phrase_limit'] && $labels['phrases0'] === 'violet airship'
    && $full['facts']['ambassador']['value'] === 3, 'ordinary scan includes verified phrase and award');

$put->execute([$chat,1,'2025-02-01 12:00:00',6,str_repeat('x',16385)]);
$put->execute([$chat,1,'2025-12-30 12:00:00',7,'late voice']);
$data = $stats->report($chat,2025,$utc,$utc,$labels);
checkWrappedLimit($data['phrase_limit'] && $data['dna']['limit'] === 'message_bytes'
    && $data['messages'] === 7 && $data['last_day'] === '2025-12-30' && $data['meme'] === null
    && !isset($labels['phrases0']) && !array_intersect(['ambassador','opening','catchline','signature','shift'],
        array_keys($data['facts'])), 'continue non-lexical stats without announcing a prefix winner');
foreach (['ru','en','es'] as $locale) {
    $pdo->prepare("INSERT OR REPLACE INTO w_bot_chat_settings VALUES ('A',?,?,1)")
        ->execute([$chat,json_encode(['locale'=>$locale])]);
    $warning = Localization::text('wrapped.lexicon_limited',[],$locale,$bot->languages());
    $stories = new ChatWrappedStories($bot,$chat,$locale);
    $story = $stories->build($data,null,$labels);
    checkWrappedLimit(str_contains($story['caption'],$warning)
        && !str_contains($stories->build($full,null)['caption'],$warning), 'conditional warning '.$locale);
    $personal = (new ChatWrappedPersonal($bot))->edition($chat,1,2025);
    checkWrappedLimit(str_contains($personal['caption'],$warning) && $personal['pages'][2]['note'] === $warning
        && !str_contains(json_encode($personal),'violet'), 'private warning and no partial words '.$locale);
    $cards = new ChatWrappedCards($bot->languages(),$locale);
    $paths = $cards->render($data+$story['overview'],sys_get_temp_dir(),$story['pages']);
    try {
        checkWrappedLimit(count($paths) <= 10 && getimagesize($paths[0])[0] === 1080, 'limited album '.$locale);
    } finally {
        foreach ($paths as $path) { unlink($path); }
    }
    $pdo->exec('DELETE FROM w_bot_chat_settings');
}

// An empty request reserves the scan too. A second request must stop before opening the archive.
$module = new WrappedModule($bot);
$module->handle($request(-10,1,'/wrapped_me 2999'),[]);
checkWrappedLimit(!$pdo->query('SELECT COUNT(*) FROM w_bot_state')->fetchColumn(), 'invalid year costs no slot');
$module->handle($request(-10,1,'/wrapped_me 2025'),[]);
checkWrappedLimit((int)$pdo->query('SELECT COUNT(*) FROM w_bot_state')->fetchColumn() === 1, 'reserved by command');
$pdo->exec('DROP TABLE w_bot_messages');
$module->handle($request(-11,1,'/wrapped_me 2024'),[]);
$other = new Bot(['storageBotName'=>'B']+$config,$db);
checkWrappedLimit(!$bot->claimUserCooldown('wrapped',1,60) && $bot->claimUserCooldown('wrapped',2,60)
    && $other->claimUserCooldown('wrapped',1,60), 'user scope crosses chats and years but stays isolated by bot');
$pdo->exec("UPDATE w_bot_state SET value='1' WHERE bot_name='A'");
checkWrappedLimit($bot->claimUserCooldown('wrapped',1,60) && !$other->claimUserCooldown('wrapped',1,60),
    'expiry renews only the matching reservation');
echo "chat_wrapped_limits=passed\n";
