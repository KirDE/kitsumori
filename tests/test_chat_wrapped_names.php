<?php

declare(strict_types=1);

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\{ChatWrappedCards, ChatWrappedStats, ChatWrappedStories};
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';

function checkWrappedName(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

$pdo = new PDO('sqlite::memory:');
$pdo->exec("CREATE TABLE bot_users(bot_name TEXT,user_id INTEGER,user_first_name TEXT);
    CREATE TABLE bot_messages(bot_name TEXT,chat_id INTEGER,user_id INTEGER,type TEXT,date TEXT,
        reply_to_message_id INTEGER,message_id INTEGER,message TEXT);
    CREATE TABLE bot_chat_settings(bot_name TEXT,chat_id INTEGER,config_json TEXT,revision INTEGER);
    INSERT INTO bot_users VALUES ('A',1,'𝓛𝓾𝓷𝓪 ᴮᴹ'),('A',2,'𝕊𝕠𝕝'),('A',3,'🌙 Ｍａｒ-７'),
        ('A',4,'🅽🅾🆅🅰'),('A',5,'Ёлка'),('A',6,'🎈 123'),('B',1,'Foreign');
    INSERT INTO bot_messages VALUES
        ('A',-10076543,1,'text','2025-01-02 12:00:00',NULL,11,'Where is the telescope?'),
        ('A',-10076543,2,'text','2025-01-02 12:01:00',11,12,'Up on the roof!')");
$insert = $pdo->prepare("INSERT INTO bot_users VALUES ('A',?,?)");
$insert->execute([7,"𝐀𝐧𝐚\u{0301}\u{202E}🌙"]);
$insert->execute([8,str_repeat('𝔸',25)]);
$insert->execute([9,"🅐🅑 🪐 Л\u{0332}и\u{0332}с"]);
$bot = new Bot(['botName'=>'Synthetic','storageBotName'=>'A','botApiToken'=>'999:fixture',
    'timezone'=>'UTC','botApiHost'=>'https://example.invalid'],new Medoo(['type'=>'sqlite','pdo'=>$pdo]));

$names = ChatWrappedStories::displayNames($bot,range(1,9));
checkWrappedName($names[1] === 'Luna BM', 'keep the base name alongside the superscript suffix');
checkWrappedName($names[2] === 'Sol' && $names[3] === 'Mar-7' && $names[4] === 'NOVA', 'decorative alphabets');
checkWrappedName($names[5] === 'Ёлка' && $names[7] === 'Aná', 'preserve accents and remove controls');
checkWrappedName(!isset($names[6]) && $names[8] === str_repeat('A',20), 'letter requirement and length cap');
checkWrappedName($names[9] === 'AB Лис', 'keep decorated letters together and collapse separators');

$utc = new DateTimeZone('UTC');
$labels = [];
$data = (new ChatWrappedStats($bot))->report(-10076543,2025,$utc,$utc,$labels);
$stories = new ChatWrappedStories($bot,-10076543,'en');
$edition = $stories->build($data,null,$labels,full:true);
checkWrappedName(array_column($edition['chapters'][0]['rows'],0) === ['Luna BM','Sol'], 'both speakers on the expanded card');
checkWrappedName(!str_contains($edition['caption'],'Luna') && !str_contains(json_encode($data),'Luna'),
    'names stay out of captions and stats');
checkWrappedName(!str_contains(json_encode($stories->build($data,null,$labels,['names'],full:true)),'Luna'),
    'review exclusion applies to normalized names');

// The styled spelling must produce the same JPEG as its plain, font-supported equivalent.
$pdo->exec("UPDATE bot_users SET user_first_name='Luna BM' WHERE bot_name='A' AND user_id=1");
$plain = $stories->build($data,null,$labels,full:true);
$dir = sys_get_temp_dir().'/wrapped-names-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
try {
    $cards = new ChatWrappedCards($bot->languages(),'en');
    $render = static fn($book) => $cards->render($data+$book['overview'],$dir,$book['pages'],$book['chapters']);
    $styledFiles = $render($edition);
    $plainFiles = $render($plain);
    checkWrappedName(array_map('sha1_file',$styledFiles) === array_map('sha1_file',$plainFiles),
        'styled and plain names render identically');
} finally {
    foreach (glob($dir.'/*.jpg') as $path) { unlink($path); }
    rmdir($dir);
}
echo "chat_wrapped_names=passed\n";
