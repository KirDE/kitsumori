<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, ChatWrapped};
use kirde\KobametalBot\Helpers\{ChatWrappedStats, ChatWrappedStories};
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';

function verifyWrapped(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

$pdo = new PDO('sqlite::memory:');
$pdo->exec("CREATE TABLE bot_messages(bot_name TEXT, chat_id INTEGER, user_id INTEGER,
    type TEXT, date TEXT, reply_to_message_id INTEGER, message_id INTEGER, message TEXT);
    CREATE TABLE bot_message_reactions(bot_name TEXT,chat_id INTEGER,message_id INTEGER,actor_id INTEGER,actor_type TEXT,created_at TEXT);
    CREATE TABLE bot_users(bot_name TEXT,user_id INTEGER,user_first_name TEXT);
    CREATE TABLE bot_chat_settings(bot_name TEXT, chat_id INTEGER, config_json TEXT, revision INTEGER);
    INSERT INTO bot_users VALUES('A',60101,'Ada'),('A',60102,'Ben'),('A',60103,'Cora'),('A',60104,'Dani'),
        ('B',60101,'Foreign'),('B',60105,'Unrelated')");
$bot = new Bot(['botName'=>'Synthetic','storageBotName'=>'A','botApiToken'=>'999:fixture',
    'botApiHost'=>'https://example.invalid','timezone'=>'UTC','localization'=>['default'=>'en']],
    new Medoo(['type'=>'sqlite','pdo'=>$pdo]));
$chat = -10012345;
$settings = $pdo->prepare('INSERT INTO bot_chat_settings VALUES(?,?,?,1)');
$settings->execute(['A',$chat,'{"timezone":"Europe/Berlin","locale":"es"}']);
$settings->execute(['B',$chat,'{"locale":"ru"}']);
$insert = $pdo->prepare('INSERT INTO bot_messages VALUES(?,?,?,?,?,?,?,?)');
$react = $pdo->prepare('INSERT INTO bot_message_reactions VALUES(?,?,?,?,?,?)');
$stamp = '2024-07-01 09:00:00';

// More than ten ineligible posts outrank the real winner before content / sender filtering.
foreach ([[999,'text'],[777000,'photo'],[0,'text'],[-4,'text'],[60102,null],[60102,''],
    [60102,'pinned_message'],[60102,'bot_command'],[60102,'community_chat_joined'],[60102,'invoice'],
    [60102,'new_chat_title'],[60102,'video_chat_started']] as $i => [$author,$type]) {
    $insert->execute(['A',$chat,$author,$type,'2024-01-01 00:00:00',null,$i+1,'']);
    foreach ([81,82,83,84,85] as $actor) { $react->execute(['A',$chat,$i+1,$actor,'user',$stamp]); }
}
$phrase = 'never print this phrase';
foreach ([
    [20,60101,'2024-06-30 22:05:01',null,$phrase],
    [21,60102,'2024-06-30 22:05:02',null,''],
    [22,60103,'2024-06-30 22:05:03',null,''],
    [23,60104,'2024-06-30 22:05:04',null,''],
    [24,60102,'2024-07-02 12:00:00',null,$phrase],
    [25,60103,'2024-08-02 12:00:00',20,$phrase],
    [26,60101,'2024-08-02 15:00:00',null,''],
    [27,60101,'2024-08-02 16:00:00',null,''],
] as [$id,$author,$date,$parent,$text]) {
    $insert->execute(['A',$chat,$author,'text',$date,$parent,$id,$text]);
}
foreach ([81,82,83,83,60101,999,777000,0] as $actor) { $react->execute(['A',$chat,20,$actor,'user',$stamp]); }
foreach ([81,82,83] as $actor) { $react->execute(['A',$chat,21,$actor,'user',$stamp]); }
$react->execute(['B',$chat,21,84,'user',$stamp]);
$react->execute(['A',-10,21,85,'user',$stamp]);
$react->execute(['A',$chat,21,86,'chat',$stamp]);
$react->execute(['A',$chat,21,87,'user','2024-12-31 23:00:00']);
$insert->execute(['B',$chat,60101,'text','2024-01-01 00:00:00',null,20,'']);
$insert->execute(['A',-10,60105,'text',$stamp,null,20,'']);
foreach (['2024-01-01 00:00:00','2024-12-31 23:59:59'] as $i => $date) {
    $insert->execute(['A',-11,60101,'text',$date,null,$i+1,'']);
}
$dir = sys_get_temp_dir().'/wrapped-offline-'.bin2hex(random_bytes(6));
mkdir($dir, 0700);
$job = new ChatWrapped($bot, $dir);
$reports = iterator_to_array($job->run(2024, null, 'dry-run'));
$report = $reports[$chat]['report'];
verifyWrapped($report['facts']['applause'] === ['section'=>'events','value'=>3,'sources'=>[20]],
    'eligible reaction leader after exclusions, distinct actors, local year and stable tie');
verifyWrapped($report['locale'] === 'es' && $report['first_day'] === '2024-07-01' && $report['last_day'] === '2024-08-02'
    && $report['partial'] && $report['span_days'] === 33 && $report['days'] === 3, 'local calendar and sparse coverage');
verifyWrapped(!$reports[-11]['report']['partial'] && $reports[-11]['report']['span_days'] === 366
    && $reports[-11]['report']['days'] === 2, 'leap-year span separate from observed days');
verifyWrapped($reports[-10]['report']['locale'] === 'en' && $reports[-10]['report']['span_days'] === 1,
    'instance language fallback, one observed date');
verifyWrapped($report['format_leaders']['text'] === ['count'=>3,'source'=>27], 'only eligible posts for format credits');

$stats = new ChatWrappedStats($bot);
$read = static fn() => $stats->report($chat, 2024, new DateTimeZone('UTC'), new DateTimeZone('Europe/Berlin'));
$stories = new ChatWrappedStories($bot, $chat, 'es');
$edition = $stories->build($read(), null);
$pages = array_column($edition['pages'], null, 'section');
verifyWrapped(str_contains($edition['overview']['minute_names'], 'Ada, Ben, Cora y 1 más')
    && str_contains($edition['overview']['format_names']['text'], 'Ada (3)'), 'localized overview credits');
foreach (['meme'=>['Ada','Cora'], 'talk'=>['Ada','Cora'], 'events'=>['Ben','aplauso para Ada']] as $section=>$names) {
    foreach ($names as $name) {
        verifyWrapped(str_contains(json_encode($pages[$section]), $name), 'named source on '.$section);
    }
}
verifyWrapped(str_contains($edition['caption'], '04   <a href="https://t.me/c/12345/27"'), 'format source page');
try {
    $previews = iterator_to_array($job->run(2024, null, 'preview'));
    verifyWrapped(str_contains($previews[$chat]['caption'], 'del 01.07 al 02.08')
        && str_contains($previews[-10]['caption'], 'only for 01.07')
        && str_contains($previews[-11]['caption'], 'Your chat in 2024.'), 'each group uses its own localized range');
    $output = json_encode([$reports,array_column($previews, 'report'),array_column($previews, 'caption')], JSON_THROW_ON_ERROR);
    foreach (['credits','people','60101','Ada','Ben','Cora','Foreign','Unrelated',$phrase] as $secret) {
        verifyWrapped(!str_contains($output, $secret), 'no private metadata in CLI output');
    }
} finally {
    foreach (glob($dir.'/*.jpg') as $path) { unlink($path); }
    rmdir($dir);
}
$pdo->exec("DELETE FROM bot_users WHERE bot_name='A' AND user_id=60101");
$anonymous = $stories->build($read(), null);
verifyWrapped(!str_contains(json_encode($anonymous), 'Foreign') && !isset($anonymous['overview']['format_names']['text'])
    && str_contains($anonymous['caption'], '/12345/20"'), 'missing name preserves source without foreign fallback');
$insert->execute(['A',$chat,60102,'text','2024-08-02 17:00:00',null,28,'']);
verifyWrapped(!isset($read()['format_leaders']['text']), 'tie has no individual title');

// Valid synthetic v4 GIF, same document and different opening and closing senders.
$bytes = pack('VVPPCC', 10, 2, 123, 987, 32, 4);
$encoded = preg_replace_callback('/\x00+/', static fn($run) => "\0".chr(strlen($run[0])), $bytes);
$handle = rtrim(strtr(base64_encode($encoded), '+/', '-_'), '=');
foreach ([60102,60102,60102,60104] as $i => $user) {
    $insert->execute(['A',$chat,$user,'animation','2024-09-0'.($i + 1).' 11:00:00',null,30+$i,$handle]);
}
$extra = $read();
verifyWrapped($extra['facts']['regular']['value'] === 6, 'regular counts distinct observed days per author');
$edition = $stories->build($extra, null);
$media = array_column($edition['pages'], null, 'section')['gif'];
verifyWrapped(str_contains($media['rows'][1][1], 'Ben') && str_contains($media['rows'][1][1], 'Dani')
    && str_contains($edition['caption'], '/12345/30"') && str_contains($edition['caption'], '/12345/33"'),
    'opening and closing senders backed by matching media links');
$rename = $pdo->prepare("INSERT INTO bot_users VALUES('A',60101,?)");
$rename->execute([str_repeat('Щ',20)]);
foreach ([60102,60103] as $user) {
    $pdo->prepare("UPDATE bot_users SET user_first_name=? WHERE bot_name='A' AND user_id=?")
        ->execute([str_repeat('Ш',19).($user % 10),$user]);
}
verifyWrapped(str_ends_with($stories->build($extra, null)['overview']['minute_names'], 'y 2 más'),
    'wide names leave room for the rest of the group');
echo "chat_wrapped_coverage=passed\n";
