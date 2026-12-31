<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, ChatWrapped};
use kirde\KobametalBot\Helpers\{ChatWrappedCards, ChatWrappedLexicon, ChatWrappedStats, ChatWrappedStories};
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';

function checkDna(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

$pdo = new PDO('sqlite::memory:');
$pdo->exec("CREATE TABLE bot_messages(bot_name TEXT, chat_id INTEGER, user_id INTEGER, type TEXT,
    date TEXT, reply_to_message_id INTEGER, message_id INTEGER, message TEXT);
    CREATE TABLE bot_message_reactions(bot_name TEXT,chat_id INTEGER,message_id INTEGER,actor_id INTEGER,actor_type TEXT,created_at TEXT);
    CREATE TABLE bot_users(bot_name TEXT,user_id INTEGER,user_first_name TEXT);
    CREATE TABLE bot_chat_settings(bot_name TEXT,chat_id INTEGER,config_json TEXT,revision INTEGER);
    INSERT INTO bot_users VALUES('A',1,'Ada'),('A',2,'Ben'),('A',3,'Cam'),('A',4,'Dani'),('B',1,'Other')");
$chat = -10077777;
$pdo->prepare('INSERT INTO bot_chat_settings VALUES(?,?,?,1)')->execute(['A',$chat,
    '{"timezone":"Europe/Berlin","locale":"ru","theme":"club"}']);
$profile = ['modules'=>[], 'features'=>[]];
$bot = new Bot(['botName'=>'Synthetic','storageBotName'=>'A','botApiToken'=>'999:fixture',
    'timezone'=>'UTC','botApiHost'=>'https://example.invalid','allowedProfiles'=>['default','club'],
    'profiles'=>['default'=>$profile+['stats_words'=>['кактусы']],
        'club'=>$profile+['stats_words'=>['Стратосфера','Неизвестная']]]],
    new Medoo(['type'=>'sqlite','pdo'=>$pdo]));
$insert = $pdo->prepare('INSERT INTO bot_messages VALUES(?,?,?,?,?,NULL,?,?)');
$add = static function (int $id, int $user, string $date, string $body, string $type='text') use ($insert,$chat) {
    $insert->execute(['A',$chat,$user,$type,'2024-'.$date,$id,$body]);
};
$add(1,1,'06-30 22:01:00',str_repeat('вот ',100).'В эфире Тихий краб летит к берегу!');
$add(2,1,'07-01 09:00:00','Повторяем, тихий краб летит.');
$add(3,2,'07-02 12:00:00','Ага, ТИХИЙ  КРАБ ЛЕТИТ! Тихий краб летит.');
$add(4,3,'07-02 12:01:00',json_encode(['blocks'=>[['text'=>'Смотрите: тихий краб летит быстро']]]),'rich_message');
$add(5,4,'07-02 12:02:00','Опять тихий краб летит мимо.');
$add(6,3,'10-15 18:31:00','Ого, тихий краб летит в закат.');
$add(7,4,'10-16 12:15:00','тихий краб летит?');
foreach (['07'=>'ракушки','08'=>'кактусы','10'=>'драконы'] as $month=>$word) {
    for ($i=1; $i<=6; ++$i) {
        $add(100*(int)$month+$i,$i,"$month-0$i 11:00:00",$word.'! Сквирч.');
    }
}
foreach ([1,2,3] as $i) {
    $add(2000+$i,$i,"08-1$i 13:15:00",'Стратосфера! Карманный закат.');
    $add(2100+$i,$i,"08-2$i 17:00:00",'@NeverShow https://example.invalid/forbidden mail@invalid.test 123456');
    $add(2200+$i,1,"09-0$i 17:00:00",'один автор спамит');
    $add(2300+$i,$i,"09-1$i 17:00:00",'тихий краб летит','bot_command');
    $add(2400+$i,999,"09-2$i 17:00:00",'тихий краб летит');
    $insert->execute(['B',$chat,$i,'text',"2024-07-0$i 12:00:00",$i,'тихий краб летит']);
    $insert->execute(['A',-10088888,$i,'text',"2024-07-0$i 12:00:00",$i,'тихий краб летит']);
    $insert->execute(['A',$chat,$i,'text',"2025-01-0$i 12:00:00",$i,'тихий краб летит']);
}
$stats = new ChatWrappedStats($bot);
$utc = new DateTimeZone('UTC');
$local = new DateTimeZone('Europe/Berlin');
$labels = [];
$data = $stats->report($chat, 2024, $utc, $local, $labels);
checkDna($data === $stats->report($chat, 2024, $utc, $local), 'same anonymous metrics with or without preview');
$m = $data['meme'];
checkDna($labels['phrases0'] === 'Тихий краб летит' && $m['start'] === 1 && $m['first'] === '2024-07-01'
    && $m['authors'] === 4 && $m['count'] === 7 && $m['days'] === 4,
    'embedded phrase in long and rich messages, normalized and counted once per message');
checkDna($m['pickup'] === 3 && $m['peak_day'] === '2024-07-02' && $m['peak'] === 3 && $m['peak_source'] === 5
    && $m['before'] === 5 && $m['return'] === 6 && $m['gap'] === 105 && $m['end'] === 7, 'timeline and sources');
checkDna($labels['phrases1'] === 'Карманный закат' && $labels['profile0'] === 'Стратосфера'
    && $data['dna']['profile']['count'] === 3 && $labels['words0'] === 'Сквирч',
    'a second expression, local vocabulary and only observed active-profile terms');
checkDna($labels['month7'] === 'ракушки' && $labels['month8'] === 'кактусы' && $labels['month10'] === 'драконы'
    && !isset($labels['month9']), 'local monthly emphasis beats year-round background and one-person repeats');
$stories = new ChatWrappedStories($bot,$chat,'ru');
$public = $stories->build($data,null);
$private = $stories->build($data,null,$labels);
$pages = array_column($private['pages'],null,'section');
checkDna($pages['meme']['title'] === '«Тихий краб летит»'
    && str_contains($pages['meme']['rows'][0][1],'Ben') && str_contains($pages['meme']['rows'][2][1],'Cam')
    && $private['overview']['topics'][7] === ['ракушки',6], 'local image inputs show words and distinct roles');
foreach ([1,3,5,6,7,701,801,1001,2001] as $id) {
    checkDna(str_contains($private['caption'], "/77777/$id\""), 'page-indexed evidence');
}
$dir = sys_get_temp_dir().'/wrapped-dna-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
try {
    $wrapped = new ChatWrapped($bot,$dir);
    $modes = [];
    foreach (['dry-run','preview','preview-ai'] as $mode) {
        $modes[$mode] = iterator_to_array($wrapped->run(2024,$chat,$mode))[$chat];
    }
    $json = json_encode([$modes,$public,$data], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    foreach (['краб','закат','стратосфера','сквирч','ракушки','кактусы','nevershow','forbidden'] as $text) {
        checkDna(!str_contains(mb_strtolower($json),$text), 'no lexemes in report, caption, public pages or CLI output');
    }
    $cards = new ChatWrappedCards($bot->languages(),'ru');
    foreach (['preview'=>$private,'preview-ai'=>$public] as $mode=>$edition) {
        $paths = $cards->render($data+$edition['overview'],$dir,$edition['pages']);
        checkDna(count($paths)<=10 && array_map('sha1_file',$paths) === array_map('sha1_file',$modes[$mode]['files']),
            'only ordinary local previews render quoted image inputs');
    }
} finally {
    foreach (glob($dir.'/*.jpg') as $path) { unlink($path); }
    rmdir($dir);
}

// Exercise spill files and an expression that starts beyond the old first-sighting limit.
$lexicon = new ChatWrappedLexicon();
$date = new DateTimeImmutable('2024-01-01 UTC');
for ($i=1; $i<=31000; ++$i) {
    $unique = strtr(substr(hash('sha256',(string)$i),0,12),'0123456789','ghijklmnop');
    $lexicon->record("вот $unique и $unique", 1, $i, $date);
}
foreach ([1,2,3] as $i) {
    $lexicon->record('осенний мох', $i, 31000+$i, $date->modify("+$i days"));
}
[$result] = $lexicon->result();
checkDna($result['phrases'][0]['start'] === 31001 && !$lexicon->previewLabels([31001=>'edited']),
    'late evidence survives and changed sources cannot supply a different quote');
echo "chat_wrapped_dna=passed\n";
