<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, ChatWrapped, IncomingMessage, TelegramApiClient};
use kirde\KobametalBot\Helpers\{ChatWrappedCards, ChatWrappedFindings, ChatWrappedEditor, ChatWrappedOwner, ChatWrappedPersonal,
    ChatWrappedStats, ChatWrappedStories, ModuleRegistry, PlatformConfig};
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';

function editionCheck(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

$dir = sys_get_temp_dir().'/annual-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
$platform = ['version'=>2,'deployment'=>['webhookUrl'=>'https://example.invalid/fixture'],
    'shared'=>['dbPrefix'=>'x_','runtimeRoot'=>$dir,'superAdminIds'=>[81,82],'wrappedOwnerId'=>81,
        'timezone'=>'UTC','chatGptApiKey'=>'fixture','chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>[]]],
    'bots'=>['alpha'=>['botName'=>'FixtureA','botApiToken'=>'951:fake','storageBotName'=>'A'],
        'beta'=>['botName'=>'FixtureB','botApiToken'=>'952:fake','storageBotName'=>'B']],
    'profiles'=>['default'=>['features'=>[],'title'=>'Orbits','translations'=>[],
        'prompts'=>['chat_wrapped.txt'=>'Offline editing'],'modules'=>['ai','question','wrapped'],
        'wrapped'=>['color'=>'#654321','voice'=>['es'=>'¡En órbita!']]]]];
$config = PlatformConfig::forBot($platform,'alpha');
$pdo = new PDO('sqlite::memory:');
$db = new Medoo(['type'=>'sqlite','prefix'=>'x_','pdo'=>$pdo]);
$pdo->exec("CREATE TABLE x_bot_messages(bot_name TEXT, chat_id INTEGER, user_id INTEGER, type TEXT,
    date TEXT, reply_to_message_id INTEGER, message_id INTEGER, message TEXT);
    CREATE TABLE x_bot_message_reactions(bot_name TEXT,chat_id INTEGER,message_id INTEGER,actor_id INTEGER,actor_type TEXT,created_at TEXT);
    CREATE TABLE x_bot_ai_dialogs(bot_name TEXT,chat_id INTEGER,role TEXT,message_id INTEGER,reply_to_message_id INTEGER,created_at TEXT);
    CREATE TABLE x_bot_users(bot_name TEXT,user_id INTEGER,user_first_name TEXT);
    CREATE TABLE x_bot_chat_settings(bot_name TEXT,chat_id INTEGER,config_json TEXT,revision INTEGER);
    INSERT INTO x_bot_users VALUES('A',11,'Ava'),('A',12,'Bea'),('A',13,'Cal'),('B',11,'Foreign')");
$chat = -10086420;
$pdo->prepare('INSERT INTO x_bot_chat_settings VALUES(?,?,?,1)')->execute(['A',$chat,'{"locale":"es","timezone":"Europe/Berlin"}']);
$put = $pdo->prepare('INSERT INTO x_bot_messages VALUES(?,?,?,?,?,?,?,?)');
$add = static function ($id,$user,$date,$body,$parent=null,$type='text') use ($put,$chat) {
    $put->execute(['A',$chat,$user,$type,$date,$parent,$id,$body]);
};
$add(1,11,'2023-12-31 23:30:01','¿Lanzamos cometas?');
$add(2,12,'2024-01-01 10:11:12','Preparando motores',1);
$add(3,13,'2024-01-01 10:11:12','Encendido',2);
$add(4,11,'2024-01-02 12:00:00','cometas 🚀',3);
$add(5,11,'2024-01-03 12:00:00','cometas 🚀',4);
$add(6,11,'2024-01-03 12:01:00','¿Cometas?',5);
$add(7,11,'2024-01-03 12:02:00','¿Cometas?',6);
$add(8,11,'2024-01-03 12:03:00','Hasta mañana');
$add(9,11,'2024-01-07 02:00:00','Regreso');
$add(10,11,'2024-01-07 02:01:00','/q@FixtureA classified',null,'bot_command');
$add(11,12,'2024-01-07 02:02:00','/q@FixtureB private',null,'bot_command');
$add(12,13,'2024-01-07 02:03:00','/unknown',null,'bot_command');
$pdo->exec("INSERT INTO x_bot_ai_dialogs VALUES ('A',$chat,'assistant',13,10,'2024-01-07 02:01:02'),
    ('B',$chat,'assistant',14,10,'2024-01-07 02:01:03'),('A',$chat,'user',15,10,'2024-01-07 02:01:04')");
foreach (range(2,12) as $month) {
    $base = 100*$month;
    $day = sprintf('2024-%02d-12 11:00:', $month);
    if ($month < 4) {
        foreach ([1,2,3] as $i) { $add($base+$i,12,$day."0$i",'',null,$month === 2 ? 'audio' : 'sticker'); }
    }
    $add($base+4,11,$day.'04','¿Dónde aterrizamos?');
    $add($base+5,12,$day.'05','En una nueva galaxia', $base+4);
    $add($base+6,11,$day.'06','Plan confirmado', $base+5);
}
foreach ([11,12,12,13,951,777000] as $actor) {
    $pdo->prepare('INSERT INTO x_bot_message_reactions VALUES(?,?,?,?,?,?)')->execute(['A',$chat,1,$actor,'user','2024-01-01 11:22:33']);
}
$pdo->exec("INSERT INTO x_bot_message_reactions VALUES('A',$chat,2,11,'user','2024-01-02 11:22:33')");
foreach ([['A',-15,11],['A',-15,99],['B',$chat,11],['B',$chat,14],['B',$chat,951],['A',82,101]] as $i=>[$name,$group,$user]) {
    $put->execute([$name,$group,$user,'text','2024-03-03 10:00:00',null,7000+$i,'secretword']);
}
$transport = [];
$api = new TelegramApiClient($config,static function($url,$options) use (&$transport) {
    $post = $options[CURLOPT_POSTFIELDS];
    $media = json_decode($post['media'],true,32,JSON_THROW_ON_ERROR);
    $valid = str_ends_with($url,'/sendMediaGroup') && !isset($post['message_thread_id']) && !isset($post['reply_parameters'])
        && $post['protect_content'] && array_all($media,static fn($m) => $m['has_spoiler']);
    foreach ($media as $i=>$item) {
        $path = $post['media'.$i]->getFilename();
        $valid = $valid && (fileperms($path) & 0777) === 0600 && getimagesize($path)[0] === 1080;
    }
    $transport[] = [$post['chat_id'],$valid,count($media),$media[0]['caption']];
    return ['{"ok":false,"error_code":403}',403,0];
});
$bot = new class($config,$db,$api) extends Bot {
    public array $logs = [];
    public function log($text) { $this->logs[] = $text; }
};
$set = static function (int $group,int $actor,string $text,array $extra=[]) use ($bot): IncomingMessage {
    $bot->chatId = $group;
    $bot->userId = $actor;
    $raw = $extra + ['from'=>['id'=>$actor,'is_bot'=>false],'chat'=>['id'=>$group,'type'=>$group<0?'supergroup':'private'],
        'message_id'=>1234,'text'=>$text,'message_thread_id'=>42,'is_topic_message'=>true];
    return $bot->incomingMessage = new IncomingMessage('FixtureA',json_encode(['message'=>$raw]));
};
try {
    file_put_contents($dir.'/platform.php','<?php return '.var_export($platform,true).';');
    putenv('BOT_PLATFORM_CONFIG_FILE='.$dir.'/platform.php');
    $stats = new ChatWrappedStats($bot);
    $labels = [];
    $data = $stats->report($chat,2024,new DateTimeZone('UTC'),new DateTimeZone('Europe/Berlin'),$labels);
    editionCheck(count($data['chronicle'])===12 && $data['chronicle'][1]['kind']==='question'
        && $data['chronicle'][1]['sources']===[1,3,4] && $data['chronicle'][1]['count']===4, 'actual chain across local New Year');
    editionCheck($data['reactions']===3 && $data['diary']['requests']===1 && $data['diary']['answer']['total']===1
        && $data['diary']['contacts']===1, 'directed commands, confirmed replies and distinct active votes');
    foreach (['marathon'=>3,'curtain'=>4,'serial'=>4,'footnote'=>3,'curious'=>14,'sync'=>2,'switch'=>3] as $key=>$n) {
        editionCheck(($data['facts'][$key]['value'] ?? 0)===$n,'timeline '.$key);
    }
    editionCheck($data['facts']['signature']['value']===11 && $data['facts']['signature']['people']===[11],
        'a repeated word exclusive to one writer');
    $scan = new ChatWrappedFindings();
    $day = new DateTimeImmutable('2024-01-01 10:00:00 UTC');
    foreach ([11,11,11,12,13,11] as $i=>$user) {
        $scan->record($user,50+$i,'text','лунный трамвай',$day->modify("+$i days"),0,0,null);
    }
    $award = $scan->result()['facts']['ambassador'];
    editionCheck($award['value']===4 && $award['people']===[11] && $award['params']['total']===6,
        'community award tied to the actual winning phrase');
    $seen = '';
    $editor = new ChatWrappedEditor($config,static function ($input) use (&$seen) {
        $seen = $input;
        return ['order'=>['curtain','finale'],'playful'=>['finale']];
    });
    foreach (['es','ru','en'] as $locale) {
        $story = new ChatWrappedStories($bot,$chat,$locale);
        $preview = $story->build($data,null,$labels);
        $edited = $story->build($data,$editor,$labels);
        $public = $story->build($data,null);
        $private = json_encode($preview,JSON_UNESCAPED_UNICODE);
        editionCheck($edited['edited'] && str_contains($private,'Lanzamos') && str_contains($private,'Ava')
            && str_contains($private,'Bea') && str_contains($private,'Cal'), 'local evidence and names');
        $safe = json_encode([$public,$edited,$data,$preview['caption']],JSON_UNESCAPED_UNICODE);
        foreach (['Lanzamos','classified','secretword','Foreign','Preparando'] as $word) {
            editionCheck(!str_contains($safe,$word),'no raw material outside private preview');
        }
        foreach (['FixtureA','Ava','Bea','secretword','Lanzamos','classified','86420','sources','https:','/q'] as $word) {
            editionCheck(!str_contains($seen,$word),'no identifying editor input');
        }
        foreach ([1,3,4,10,13] as $id) { editionCheck(str_contains($public['caption'],"/86420/$id\""),'linked episode '.$id); }
        $last = end($preview['pages']);
        editionCheck($last['section']==='finale' && ($locale!=='es' || $last['note']==='¡En órbita!')
            && $preview['overview']['brand']['color']===0x654321, 'external localized voice and styling');
        $paths = (new ChatWrappedCards($bot->languages(),$locale))->render($data+$preview['overview'],$dir,$preview['pages']);
        editionCheck(count($paths)<=10,'album capacity');
        foreach ($paths as $path) { unlink($path); }
        $redacted = $story->build($data,null,$labels,['msg1','msg13']);
        editionCheck(!str_contains($redacted['caption'],'/86420/1"') && !str_contains($redacted['caption'],'/86420/13"')
            && !str_contains(json_encode($redacted),'Lanzamos'), 'suppress linked stories across sections');
        $review = $story->build($data,null,$labels,['diary','scene1','names','curtain']);
        editionCheck(!str_contains(json_encode($review),'Ava') && !str_contains($review['caption'],'/86420/13"')
            && count($review['overview']['scenes'])===11,'exclude selected memories and credits');
    }
    $alternative = new ChatWrappedEditor($config,static function($input) {
        $keys = array_keys(json_decode($input,true)['candidates']);
        $pick = array_values(array_filter($keys,static fn($k) => str_starts_with($k,'alt1_')))[0];
        return ['order'=>[$pick],'playful'=>[]];
    });
    $different = $story->build($data,$alternative);
    editionCheck($different['edited'] && $different['overview']['scenes'][0]!==$public['overview']['scenes'][0]
        && $different['overview']['scenes'][1]===$public['overview']['scenes'][1], 'editor can select verified alternate within one month');
    $denied = false;
    try { ChatWrapped::options(['--send-all','--exclude=diary']); } catch (InvalidArgumentException) { $denied = true; }
    editionCheck($denied, 'exclusions scoped to one chat');
    editionCheck(ChatWrapped::options(['--preview','--chat='.$chat,'--exclude=diary,scene1'])['exclude']===['diary','scene1'],
        'single group moderation');
    $set($chat,11,'/wrapped_me 2024');
    $modules = ModuleRegistry::installed()->activate($bot,["wrapped"]);
    $module = reset($modules);
    editionCheck($module->getCommands()===['/wrapped_me','/wrapped_owner'],'runtime command registration');
    $personal = new ChatWrappedPersonal($bot);
    $mine = $personal->edition($chat,11,2024);
    $copy = json_encode($mine,JSON_UNESCAPED_UNICODE);
    editionCheck($mine['pages'][0]['rows'][0][0]==='#1 / 3' && $mine['pages'][1]['rows'][2][0]==='2 / 1'
        && str_contains($mine['caption'],'/86420/1"') && count($mine['pages'][2]['trend'])===12
        && str_contains($copy,'aterrizamos × 11') && str_contains($copy,'🚀 × 2') && str_contains($copy,'Bea')
        && !str_contains($copy,'galaxia') && !str_contains($copy,'secretword'), 'own stats and vocabulary');
    editionCheck(!$personal->edition($chat,12,2024) && !$personal->edition(-15,11,2024),'no alternate target');
    foreach ([[$chat,11,'/wrapped_me 12'],[$chat,11,'/wrapped_me 2024',['sender_chat'=>['id'=>$chat]]],
        [$chat,11,'/wrapped_me 2024',['forward_origin'=>[]]],[$chat,81,'/wrapped_owner 2024'],
        [82,82,'/wrapped_owner 2024'],[11,11,'/wrapped_me 2024'],[$chat,11,'/wrapped_me@FixtureB 2024']] as $args) {
        $module->handle($set(...$args),[]);
    }
    editionCheck(!$transport,'wrong contexts and even other global admins denied');
    $module->handle($set($chat,11,'/wrapped_me@FixtureA 2024'),['2024']);
    editionCheck(count($transport)===1 && $transport[0][0]===11 && $transport[0][1] && $transport[0][2]===3
        && str_contains($transport[0][3],'Tu año'), 'private spoiler album with no fallback on rejection');
    $set(81,81,'/wrapped_owner 2024');
    $owner = new ChatWrappedOwner($bot);
    $report = $owner->report($platform,2024);
    editionCheck($report['unique']===5 && $report['overlap_bots']===1 && $report['overlap_groups']===1
        && $report['groups_total']===2 && $report['bots']['alpha']['demand']===1
        && $report['bots']['alpha']['answers']===1 && $report['bots']['beta']['messages']===2
        && $report['groups'][0]['music']===3 && $report['groups'][0]['memes']===3
        && $report['groups'][0]['growth']===-3 && $report['groups'][1]['growth']===null,'owner overlap and comparisons');
    $bad = $platform;
    unset($bad['shared']['wrappedOwnerId']);
    editionCheck(!$owner->report($bad,2024),'no implicit owner');
    $module->handle($bot->incomingMessage,['2024']);
    editionCheck(count($transport)===2 && $transport[1][0]===81 && $transport[1][1] && !$bot->logs
        && !glob($dir.'/temp/*'), 'only the platform owner, no payload logging or files');
} finally {
    putenv('BOT_PLATFORM_CONFIG_FILE');
    foreach (array_merge(glob($dir.'/temp/*') ?: [],glob($dir.'/*.jpg') ?: [],[$dir.'/platform.php']) as $path) {
        if (is_file($path)) { unlink($path); }
    }
    if (is_dir($dir.'/temp')) { rmdir($dir.'/temp'); }
    rmdir($dir);
}
echo "chat_wrapped_editions=passed\n";
