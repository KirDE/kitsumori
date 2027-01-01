<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, ChatWrapped, IncomingMessage, TelegramApiClient};
use kirde\KobametalBot\Helpers\{ChatWrappedCards, ChatWrappedEditor, ChatWrappedPersonal, ChatWrappedStats,
    ChatWrappedStories, CommandCatalogue};
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';

function checkExtended(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

$entries = [[['/help'],'Help'],[['/wrapped_me'],'Wrapped']];
foreach ([false,true] as $group) {
    checkExtended(array_column(CommandCatalogue::menu($entries,$group),'command') ===
        ($group ? ['help','wrapped_me'] : ['help']), 'keep preceding help command');
}
try {
    ChatWrapped::options(['--preview-full']);
    throw new RuntimeException('Full review requires one chat');
} catch (InvalidArgumentException) {}

$pdo = new PDO('sqlite::memory:');
$pdo->exec("CREATE TABLE bot_messages(bot_name TEXT,chat_id INTEGER,user_id INTEGER,type TEXT,date TEXT,
    reply_to_message_id INTEGER,message_id INTEGER,message TEXT);
    CREATE UNIQUE INDEX scope ON bot_messages(bot_name,chat_id,message_id);
    CREATE TABLE bot_message_reactions(bot_name TEXT,chat_id INTEGER,message_id INTEGER,actor_id INTEGER,
        actor_type TEXT,created_at TEXT,reaction_key TEXT);
    CREATE TABLE bot_message_edits(bot_name TEXT,chat_id INTEGER,message_id INTEGER,edit_date TEXT);
    CREATE TABLE bot_ai_dialogs(bot_name TEXT,chat_id INTEGER,role TEXT,message_id INTEGER,
        reply_to_message_id INTEGER,created_at TEXT,conversation_id INTEGER);
    CREATE TABLE bot_outgoing_original_media(bot_name TEXT,chat_id INTEGER,message_id INTEGER,
        source_kind TEXT,created_at TEXT);
    CREATE TABLE bot_users(bot_name TEXT,user_id INTEGER,user_first_name TEXT);
    CREATE TABLE bot_chat_settings(bot_name TEXT,chat_id INTEGER,config_json TEXT,revision INTEGER);
    INSERT INTO bot_users VALUES('A',1,'Ada'),('A',2,'Ben'),('A',3,'Cam'),('A',4,'Dee'),('B',1,'Foreign')");
$chat = -10056789;
$pdo->prepare('INSERT INTO bot_chat_settings VALUES(?,?,?,1)')->execute(['A',$chat,'{"timezone":"UTC","locale":"ru"}']);
$config = ['botName'=>'Synthetic','storageBotName'=>'A','botApiToken'=>'999:fixture','timezone'=>'UTC',
    'botApiHost'=>'https://example.invalid','chatGptApiKey'=>'fixture',
    'chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>[]],
    'profiles'=>['default'=>['features'=>[],'modules'=>['ai','question','wrapped'],
        'prompts'=>['chat_wrapped.txt'=>'Offline editing','chat_wrapped_draft.txt'=>'Fixture voice']]]];
$api = new TelegramApiClient($config,static function () { throw new LogicException('Unexpected transport'); });
$bot = new Bot($config,new Medoo(['type'=>'sqlite','pdo'=>$pdo]),$api);
$put = $pdo->prepare('INSERT INTO bot_messages VALUES(?,?,?,?,?,?,?,?)');
$add = static function (int $id,int $user,string $date,string $text,string $type='text',?int $parent=null)
    use ($put,$chat) {
    $put->execute(['A',$chat,$user,$type,$date,$parent,$id,$text]);
};
$topics = ['Кометы','Маяки','Орбиты','Ракеты','Планеты','Туманы','Барханы','Корабли','Океаны','Плавники','Аэростаты','Метеоры'];
foreach ($topics as $i=>$topic) {
    $month = sprintf('%02d',$i+1);
    $day = $i === 11 ? 31 : '01';
    $add($i+1,1,"2023-$month-$day 00:00:00",'предыдущий');
    $base = 1000*($i+1);
    $add($base,1,"2024-$month-01 21:01:00",'Ну, лунный паром! 🪐');
    // A longer but empty chain should lose to an exchange about an actual subject.
    foreach (range(1,19) as $j) {
        $add($base+$j,2+$j%2,"2024-$month-02 12:00:".sprintf('%02d',$j),'ок','text',$j===1?null:$base+$j-1);
    }
    $when = "2024-$month-03 15:";
    $add($base+20,2,$when.'00:00',"$topic уже видны за маяком?");
    $add($base+21,1,$when.($i%3===1?'00':'01').':00',"$topic прямо по курсу!",'text',$base+20);
    $add($base+22,$i%3===2?2:4,$when.'02:00',"$topic попали в кадр!",'text',$base+21);
    if ($i%4 === 1) {
        $add($base+23,1,$when.'02:03','До завтра!');
        $add($base+24,1,$when.'02:15',"$topic вижу снова!");
    }
    if ($i%4 === 3) {
        $add($base+23,2,$when.'02:00',"$topic поймали!");
    }
}
$add(13000,1,'2024-12-31 21:01:00','Ну, до следующего года!');
foreach (range(1,240) as $i) {
    $add(1500+$i,1,'2024-01-19 09:00:01','','photo');
}
$add(2026,1,'2024-02-05 13:15:00','А это уже кадр дня','text',2022);
$add(2027,3,'2024-02-05 13:16:00','Какой удачный ракурс!','text',2026);
foreach (range(1,887) as $i) {
    $add(7000+30+$i,1,'2024-07-14 08:04:02',$i <= 108 ? '{"media":{"voice":{"duration":12}}}' : 'opaque','voice');
}
$add(8001+30,2,'2024-08-15 18:00:00','/q@Synthetic PRIVATE','bot_command');
foreach ([['A',$chat],['B',$chat],['A',-77]] as [$identity,$group]) {
    $pdo->exec("INSERT INTO bot_message_edits VALUES ('$identity',$group,7021,'2024-07-04 10:00:00'),
        ('$identity',$group,7021,'2024-08-05 11:00:00');
        INSERT INTO bot_outgoing_original_media VALUES ('$identity',$group,8881,'ai_edited','2024-08-21 09:00:00')");
    foreach ([[7021,2,'emoji:🌙'],[7021,2,'emoji:🌞'],[7021,3,'custom_emoji:54545'],
        [7021,1,'emoji:🌞'],[7021,999,'emoji:🌞'],[7000,2,'emoji:🌙'],[7020,1,'emoji:🌞']] as [$post,$actor,$emoji]) {
        $pdo->prepare('INSERT INTO bot_message_reactions VALUES(?,?,?,?,?,?,?)')
            ->execute([$identity,$group,$post,$actor,'user','2024-07-04 09:01:00',$emoji]);
    }
    foreach ([7020,7021,7022] as $i=>$id) {
        $pdo->prepare('INSERT INTO bot_ai_dialogs VALUES(?,?,?,?,?,?,?)')
            ->execute([$identity,$group,'assistant',7920+$i,$id,'2024-07-21 12:00:00',77]);
    }
}
$put->execute(['B',$chat,1,'text','2024-07-01 00:00:00',null,7000,'SECRET']);
$put->execute(['A',-77,1,'voice','2024-07-01 00:00:00',null,7001,'opaque']);

$utc = new DateTimeZone('UTC');
$stats = new ChatWrappedStats($bot);
$labels = [];
$data = $stats->report($chat,2024,$utc,$utc,$labels);
$metrics = $data['details'];
$rx = $metrics['feedback'];
checkExtended($metrics['voice']['known']===108 && $metrics['voice']['messages']===887
    && $metrics['voice']['seconds']===1296,'partial duration');
checkExtended($metrics['text']['words']>100 && $metrics['text']['characters']>$metrics['text']['words']
    && $metrics['peak']['month']===7 && $metrics['emoji']['count']===12,'text, peak, emoji');
checkExtended($metrics['edits']['count']===2 && $metrics['edits']['posts']===1 && $metrics['edits']['first']==='2024-07-04'
    && $metrics['edits']['last']==='2024-08-05','observed edit window');
checkExtended($rx['total']===5 && $rx['count']===4 && $rx['actors']===3 && $rx['kinds']['🌙']===2
    && $rx['first']==='2024-07-04' && $rx['kinds']['custom']===1,'typed reactions, votes and people');
checkExtended($metrics['comparison']['previous']===12 && $metrics['comparison']['change']===$data['messages']-12,
    'calendar comparison');
$partial = $stats->report(-77,2024,$utc,$utc)['details'];
foreach (['comparison','edits','feedback','text','emoji'] as $key) {
    checkExtended($partial[$key]===null,'no synthetic zero for '.$key);
}
checkExtended($partial['voice']['seconds']===null,'missing duration');
foreach (['opening'=>13,'catchline'=>12,'encorefast'=>12,'timekeeper'=>13,'gallery'=>240,'surge'=>887,
    'ovation'=>4,'cheer'=>3,'marathonai'=>3,'hub'=>3] as $key=>$count) {
    checkExtended(($data['facts'][$key]['value'] ?? null)===$count,'evidence for '.$key);
}
checkExtended($labels['opening']==='ну' && $labels['catchline']==='лунный паром'
    && $data['facts']['gallery']['params']['photos']===240,'actual personal habits and photography');
checkExtended($data['diary']['pictures']['ai_edited']['count']===1 && $data['diary']['requests']===1
    && $data['facts']['marathonai']['sources']===[7020,7922],'scoped outputs and conversation');
$kinds = array_column($data['chronicle'],'kind');
checkExtended(count($kinds)===12 && count(array_unique($kinds))>=4,'varied documented scenes');
foreach ($data['chronicle'] as $month=>$scene) {
    checkExtended(!in_array($scene['kind'],['thread','exchange','question'],true) || $scene['count']<=3,
        'acknowledgements do not win by depth');
    checkExtended(!empty($labels['scene'.$month]) || $scene['kind']==='gallery','context for month '.$month);
}
$dir = sys_get_temp_dir().'/extended-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
try {
    foreach (['ru','es','en'] as $locale) {
        $book = new ChatWrappedStories($bot,$chat,$locale);
        $edition = $book->build($data,null,$labels,full:true);
        $evidence = array_merge(...array_values($edition['sources']));
        foreach (['gallery','surge','timekeeper','opening','catchline','hub','ovation','cheer','marathonai',
            'encorefast','voice','feedback','comparison','edits','emoji','peak','text','ai_edited','command'] as $key) {
            checkExtended(isset($evidence[$key][0]) && str_contains($evidence[$key][0],'/56789/'),'source '.$key);
        }
        if ($locale==='ru') {
            checkExtended(str_contains(json_encode($edition['chapters'],JSON_UNESCAPED_UNICODE),'Полумесяц × 2'),
                'localized reaction names');
        }
        checkExtended(count($edition['pages'])<=6 && count($edition['chapters'])>10,'supplement beyond album capacity');
        $local = json_encode($edition['chapters'],JSON_UNESCAPED_UNICODE);
        foreach (['Ada','ну','лунный паром','0:21:36','2024-07-04','/q'] as $term) {
            checkExtended(str_contains($local,$term),'rendered detail '.$term);
        }
        $hidden = $book->build($data,null,$labels,['msg7021','diary','names','gallery'],full:true);
        checkExtended(!str_contains($hidden['caption'],'/56789/7021"'), 'hidden source removed from caption');
        $json = json_encode($hidden,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        foreach (['Ada','лунный','/56789/7021"','ai_edited','gallery','marathonai'] as $term) {
            checkExtended(!str_contains($json,$term),'exclude '.$term);
        }
        $images = (new ChatWrappedCards($bot->languages(),$locale))->render(
            $data+$edition['overview'],$dir,$edition['pages'],$edition['chapters']);
        checkExtended(count($images)===max(array_keys($edition['sources'])),'each page has its sources');
        foreach ($images as $path) {
            checkExtended((fileperms($path)&0777)===0600 && getimagesize($path)[0]===1080,'private JPEG');
            unlink($path);
        }
    }
    $seen = [];
    $editor = new ChatWrappedEditor($config,static function ($input,$prompt,$schema) use (&$seen) {
        $seen[] = [$input,$prompt,isset($schema['properties']['draft'])];
        return ['order'=>['hub'],'playful'=>[],'draft'=>['subject'=>'gallery','title'=>'Луна в кадре',
            'quip'=>'Ещё один кадр и в космос!']];
    });
    $job = new ChatWrapped($bot,$dir,[],$editor);
    $review = iterator_to_array($job->run(2024,$chat,'preview-full'))[$chat];
    checkExtended(!$seen && $review['status']==='preview' && count($review['files'])>10 && isset($review['sources']),
        'full CLI preview uses no model');
    $book = new ChatWrappedStories($bot,$chat,'ru');
    $draft = $book->build($data,$editor,$labels,review:true);
    checkExtended($draft['edited'] && str_contains($draft['pages'][0]['title'],'Луна в кадре')
        && str_contains($draft['pages'][0]['note'],'в космос') && str_contains($draft['caption'],'/56789/1501"')
        && $seen[0][2] && str_contains($seen[0][1],'Fixture voice'),'local profile draft anchored to proof');
    $public = $book->build($data,$editor);
    checkExtended(!$seen[1][2] && !$public['edited'],'unexpected generated prose rejected');
    $ai = iterator_to_array($job->run(2024,$chat,'preview-ai'))[$chat];
    checkExtended($ai['edited'] && count($ai['files'])<=10,'AI preview renders bounded album');
    $leaks = json_encode([$public,$seen,$ai,$review,$draft['caption']],JSON_UNESCAPED_UNICODE);
    foreach (['Луна в кадре','лунный','Кометы','Foreign','PRIVATE','SECRET','54545'] as $secret) {
        checkExtended(!str_contains($leaks,$secret),'local-only material');
    }
    $invalid = new ChatWrappedEditor($config,static fn() => ['order'=>['hub'],'playful'=>[],
        'draft'=>['subject'=>'hub','title'=>'@handle','quip'=>'https://example.invalid']]);
    checkExtended(!$book->build($data,$invalid,review:true)['edited'],'unsafe draft rejected');
    $off = new ChatWrappedEditor(['chatGptApiKey'=>'']+$config,static function () use (&$seen) { $seen[] = true; });
    checkExtended(!$book->build($data,$off,review:true)['edited'] && count($seen)===3,'AI disabled');
    $bot->userId = 1;
    $bot->chatId = $chat;
    $bot->incomingMessage = new IncomingMessage('Synthetic',json_encode(['message'=>['message_id'=>55,
        'from'=>['id'=>1,'is_bot'=>false],'chat'=>['id'=>$chat,'type'=>'supergroup'],'text'=>'/wrapped_me']]));
    $mine = (new ChatWrappedPersonal($bot))->edition($chat,1,2024);
    $json = json_encode($mine,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    foreach (['0:21:36','12 / ','2024-08-05','/56789/7020','/56789/7021'] as $term) {
        checkExtended(str_contains($json,$term),'own evidence '.$term);
    }
    checkExtended(str_contains($mine['caption'],'/56789/1"'),'personal comparison link');
    checkExtended(str_contains($json,'Первое слово') && str_contains($json,'Припев')
        && !str_contains($json,'лунный паром') && str_contains($mine['caption'],'/56789/13000"'),
        'personal habit evidence without DM quotations');
    $personalImages = (new ChatWrappedCards($bot->languages(),'ru'))->album(2024,$dir,$mine['pages'],[]);
    foreach ($personalImages as $file) { unlink($file); }
    checkExtended(!str_contains($json,'Кометы уже') && count($mine['pages'])<=10,'own projection only');
    $pdo->exec("DELETE FROM bot_messages WHERE bot_name='A' AND chat_id=$chat AND message_id=6");
    checkExtended(!$stats->report($chat,2024,$utc,$utc)['details']['comparison'],'missing month suppresses comparison');
    checkExtended(!str_contains((new ChatWrappedPersonal($bot))->edition($chat,1,2024)['caption'],'/56789/1"'),
        'no extrapolation in personal edition');
} finally {
    foreach (glob($dir.'/*.jpg') as $path) { unlink($path); }
    rmdir($dir);
}
echo "Extended Wrapped review OK\n";
