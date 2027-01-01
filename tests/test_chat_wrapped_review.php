<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, IncomingMessage};
use kirde\KobametalBot\Helpers\{ChatWrappedPersonal, ChatWrappedStats, ChatWrappedStories};
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/fixtures/message_edits.php';

function checkWrappedReview(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

$pdo = new PDO('sqlite::memory:');
createMessageEditsFixture($pdo,'w_');
$chat = -10012345;
$pdo->exec("CREATE TABLE w_bot_messages(bot_name TEXT,chat_id INTEGER,user_id INTEGER,type TEXT,date TEXT,
        reply_to_message_id INTEGER,message_id INTEGER,message TEXT);
    CREATE TABLE w_bot_users(bot_name TEXT,user_id INTEGER,user_first_name TEXT);
    CREATE TABLE w_bot_chat_settings(bot_name TEXT,chat_id INTEGER,config_json TEXT,revision INTEGER);
    INSERT INTO w_bot_users VALUES ('A',1,'Ada'),('A',2,'Ben'),('A',3,'Cam');
    INSERT INTO w_bot_messages VALUES
        ('A',$chat,1,'text','2025-01-03 14:00:00',NULL,11,'Where is the violet airship?'),
        ('A',$chat,2,'rich_message','2025-01-03 14:05:00',11,12,'Old coordinates'),
        ('A',$chat,2,'text','2025-01-04 14:00:00',NULL,13,'A violet airship arrived.'),
        ('A',$chat,3,'text','2025-01-05 14:00:00',NULL,14,'Look, another violet airship!'),
        ('A',$chat,1,'text','2026-01-01 07:30:00',NULL,15,'Happy holidays!'),
        ('A',$chat,1,'text','2026-01-01 07:30:15',NULL,16,'See you soon!')");
$pdo->prepare('INSERT INTO w_bot_chat_settings VALUES(?,?,?,1)')->execute(
    ['A',$chat,'{"locale":"en","timezone":"America/Los_Angeles"}']);
$bot = new Bot(['botName'=>'Synthetic','storageBotName'=>'A','botApiToken'=>'999:fixture',
    'timezone'=>'UTC','botApiHost'=>'https://example.invalid','dbPrefix'=>'w_'],
    new Medoo(['type'=>'sqlite','prefix'=>'w_','pdo'=>$pdo]));
$bot->chatId = $chat;
$bot->userId = 1;
$bot->incomingMessage = new IncomingMessage('Synthetic',json_encode(['message'=>[
    'message_id'=>20,'from'=>['id'=>1,'is_bot'=>false],'chat'=>['id'=>$chat,'type'=>'supergroup'],
    'text'=>'/wrapped_me 2025',
]]));
$personal = (new ChatWrappedPersonal($bot))->edition($chat,1,2025);
$rows = $personal['pages'][0]['rows'];
checkWrappedReview(str_contains($rows[1][1],'31.12') && $rows[2][0] === '31.12 23:30',
    'the local peak day agrees with the peak minute across the UTC year boundary');

$stats = new ChatWrappedStats($bot);
$utc = new DateTimeZone('UTC');
$zone = new DateTimeZone('America/Los_Angeles');
$labels = [];
$before = $stats->report($chat,2025,$utc,$zone,$labels);
checkWrappedReview($before['meme']['start'] === 11 && $labels['phrases0'] === 'violet airship'
    && $labels['scene1'][0] === 'Where is the violet airship?', 'same source for phrase and dialogue');

// An edit after the year still supersedes the archived wording. Break timestamp ties by row ID.
$pdo->exec("INSERT INTO w_bot_message_edits (id,bot_name,chat_id,message_id,edit_date,edited_message) VALUES
    (1,'A',$chat,11,'2026-01-02 12:00:00','Earlier version'),
    (2,'A',$chat,11,'2026-01-02 12:00:00','Where is the balloon?'),
    (3,'A',$chat,11,'2025-01-20 11:00:00','Late arrival'),
    (4,'B',$chat,11,'2026-01-04 12:00:00','Foreign bot'),
    (5,'A',-10054321,11,'2026-01-04 12:00:00','Foreign chat')");
$edit = $pdo->prepare("INSERT INTO w_bot_message_edits (id,bot_name,chat_id,message_id,edit_date,edited_message)
    VALUES (?,'A',?,12,'2026-01-03 12:00:00',?)");
$edit->execute([6,$chat,json_encode(['blocks'=>[['text'=>'Above the harbour!']]])]);
$data = $stats->report($chat,2025,$utc,$zone,$labels);
checkWrappedReview(!isset($labels['phrases0']) && $labels['scene1'] === ['Where is the balloon?','Above the harbour!'],
    'recheck the phrase and both speakers against the latest scoped bodies');
checkWrappedReview($data['details']['edits']['count'] === 1 && $data === $stats->report($chat,2025,$utc,$zone),
    'preview lookup does not change the annual edit window or anonymous report');
$stories = new ChatWrappedStories($bot,$chat,'en');
$preview = $stories->build($data,null,$labels,full:true);
$public = json_encode([$data,$stories->build($data,null),$preview['caption']]);
checkWrappedReview(str_contains($preview['chapters'][0]['rows'][0][1],'balloon')
    && !str_contains($public,'balloon') && !str_contains($public,'harbour'), 'edited excerpts stay in local review');

foreach ([7=>'',8=>null] as $id=>$body) {
    $edit->execute([$id,$chat,$body]);
    $stats->report($chat,2025,$utc,$zone,$labels);
    checkWrappedReview(!isset($labels['scene1'][1]), 'cleared edit must not restore the original');
}

// Some older archives record edit timestamps without retaining the edited body.
$pdo->exec("DROP TABLE w_bot_message_edits;
    CREATE TABLE w_bot_message_edits(bot_name TEXT,chat_id INTEGER,message_id INTEGER,edit_date TEXT);
    INSERT INTO w_bot_message_edits VALUES ('A',$chat,21,'2025-02-13 12:00:00');
    INSERT INTO w_bot_messages VALUES
        ('A',$chat,3,'text','2025-02-12 15:00:00',NULL,20,'Where is the lighthouse?'),
        ('A',$chat,1,'text','2025-02-12 15:01:00',20,21,'Withdrawn answer');
    CREATE TABLE w_bot_message_reactions(bot_name TEXT,chat_id INTEGER,message_id INTEGER,
        actor_id INTEGER,actor_type TEXT,created_at TEXT)");
$react = $pdo->prepare("INSERT INTO w_bot_message_reactions VALUES ('A',?,21,?,'user','2025-02-12 15:02:00')");
foreach (range(2,6) as $actor) { $react->execute([$chat,$actor]); }
$data = $stats->report($chat,2025,$utc,$zone,$labels);
$preview = $stories->build($data,null,$labels,full:true);
$scene = $preview['chapters'][1];
checkWrappedReview($data['chronicle'][2]['kind'] === 'votes' && $scene['rows'][0][0] === 'Cam'
    && $scene['rows'][0][2] === [20] && str_contains($scene['rows'][0][1],'lighthouse')
    && !str_contains(json_encode($preview),'Withdrawn'), 'only the verified speaker and their own source survive');
checkWrappedReview(!str_contains(json_encode($stories->build($data,null,$labels,['msg20'],full:true)),'lighthouse'),
    'excluded context cannot reappear through an alternate');
echo "chat_wrapped_review=passed\n";
