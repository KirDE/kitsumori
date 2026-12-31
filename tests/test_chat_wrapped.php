<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, ChatWrapped, TelegramApiClient};
use kirde\KobametalBot\Helpers\{ChatWrappedEditor, ChatWrappedMedia, Localization, StringsHelper};
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';

function check(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

check(ChatWrapped::options([]) === ['year'=>null, 'chat'=>null, 'mode'=>'dry-run'], 'safe default');
$platform = [
    'shared'=>['jobs'=>['chat_wrapped'=>['script'=>'cli_chat_wrapped.php', 'args'=>['--scheduled']]]],
    'bots'=>['a'=>['jobs'=>['other'=>false]], 'b'=>['jobs'=>['chat_wrapped'=>false]]],
];
check(ChatWrapped::scheduled($platform, 'a') && !ChatWrapped::scheduled($platform, 'b')
    && !ChatWrapped::scheduled($platform, 'missing'), 'shared default and disabled queued job');
check(ChatWrapped::options(['--send','--chat=-55','--year=2024']) === [
    'year'=>2024, 'chat'=>-55, 'mode'=>'send',
], 'single destination');
foreach ([['--send'], ['--preview-ai'], ['--chat=5'], ['--send-all','--chat=-3'], ['--send-all','--caht=-3'],
    ['--year=24'], ['--send-all','--preview'], ['--send','--chat=-1','--chat=-2']] as $invalid) {
    try { ChatWrapped::options($invalid); throw new RuntimeException('Invalid arguments accepted'); }
    catch (InvalidArgumentException) {}
}

$dir = sys_get_temp_dir().'/wrapped-'.bin2hex(random_bytes(6));
mkdir($dir, 0700);
$pdo = new PDO('sqlite::memory:');
$db = new Medoo(['type'=>'sqlite', 'prefix'=>'t_', 'pdo'=>$pdo]);
$pdo->exec('CREATE TABLE t_bot_messages(bot_name TEXT, chat_id INTEGER, user_id INTEGER,
    type TEXT, date TEXT, reply_to_message_id INTEGER, message_id INTEGER, message TEXT);
    CREATE UNIQUE INDEX uq ON t_bot_messages(bot_name, chat_id, message_id);
    CREATE TABLE t_bot_users(bot_name TEXT,user_id INTEGER,user_first_name TEXT);
    CREATE TABLE t_bot_message_reactions(bot_name TEXT,chat_id INTEGER,message_id INTEGER,actor_id INTEGER,actor_type TEXT,created_at TEXT);
    CREATE TABLE t_bot_chat_settings(bot_name TEXT, chat_id INTEGER, config_json TEXT, revision INTEGER);
    CREATE TABLE t_bot_state(bot_name TEXT, state TEXT, value TEXT, PRIMARY KEY(bot_name, state))');
$insert = $pdo->prepare('INSERT INTO t_bot_messages(bot_name,chat_id,user_id,type,date,reply_to_message_id) VALUES(?,?,?,?,?,?)');
foreach ([
    ['A',-55,1,'text','2023-12-31 22:59:59',null],
    ['A',-55,2,'photo','2023-12-31 23:00:00',null],
    ['A',-55,2,'voice','2024-02-28 15:14:00',null],
    ['A',-55,1,'text','2024-02-29 17:31:00',1],
    ['A',-55,2,'emoji','2024-02-29 17:31:20',2],
    ['A',-55,1,'sticker','2024-02-29 17:31:59',null],
    ['A',-55,1,'poll','2024-03-01 11:00:00',null],
    ['A',-55,3,'video_note','2024-07-14 16:00:00',null],
    ['A',-55,3,'rich_message','2024-12-31 22:59:59',null],
    ['A',-55,3,'document','2024-12-31 23:00:00',null],
    ['A',-55,777000,'text','2024-02-29 17:31:42',null],
    ['A',-55,999,'text','2024-02-29 17:31:43',null],
    ['A',-55,0,'text','2024-02-29 17:31:44',null],
    ['A',-55,4,'new_chat_members','2024-02-29 17:31:45',null],
    ['A',-55,4,'bot_command','2024-02-29 17:31:46',null],
    ['A',-56,1,'text','2024-02-29 17:31:16',null],
    ['A',-57,1,'text','2024-02-29 17:31:16',null],
    ['A',-58,1,'text','2024-02-29 17:31:16',null],
    ['A',-59,1,'pinned_message','2024-02-29 17:31:16',null],
    ['A',-60,1,'text','2024-02-29 17:31:16',null],
    ['A',55,1,'text','2024-02-29 17:31:16',null],
    ['B',-55,9,'text','2024-02-29 17:31:16',null],
    ['B',-99,9,'text','2024-02-29 17:31:16',null],
] as $row) { $insert->execute($row); }
$pdo->exec('UPDATE t_bot_messages SET message_id=rowid+100');
$pdo->prepare('INSERT INTO t_bot_chat_settings VALUES(?,?,?,?)')->execute([
    'A', -55, '{"timezone":"Europe/Berlin","locale":"es"}', 1,
]);

// Capture multipart data locally, including the actual JPEG files before cleanup.
$calls = $albums = [];
$transport = static function (string $url, array $opts) use (&$calls, &$albums): array {
    $method = basename($url);
    $post = $opts[CURLOPT_POSTFIELDS];
    if (is_string($post)) { parse_str($post, $post); }
    $chat = (int)$post['chat_id'];
    $calls[] = [$method, $chat];
    if ($method === 'getChat') {
        $result = ['id'=>$chat, 'type'=>match ($chat) { -56=>'channel', -55=>'supergroup', default=>'group' }];
    } elseif ($method === 'getChatMember') {
        $result = ['user'=>['id'=>(int)$post['user_id']], 'status'=>$chat === -57 ? 'left' : 'member'];
    } elseif ($method === 'sendMediaGroup') {
        $media = json_decode($post['media'], true, flags: JSON_THROW_ON_ERROR);
        $result = [];
        foreach ($media as $i => $item) {
            $file = $post['media'.$i]->getFilename();
            $result[] = ['chat'=>['id'=>$chat], 'message_id'=>$i+1, 'media_group_id'=>'album',
                'caption'=>$item['caption'] ?? ''];
            $sizes[$i] = array_slice(getimagesize($file), 0, 3);
        }
        $albums[] = [$chat, $media, $post, $sizes];
        if ($chat === -58) { return [false, 0, CURLE_OPERATION_TIMEDOUT]; }
        if ($chat === -61) { return ['{"ok":false,"error_code":400}', 400, 0]; }
        if ($chat === -62) { array_pop($result); }
    } else {
        throw new RuntimeException('Unexpected method');
    }
    return [json_encode(['ok'=>true, 'result'=>$result]), 200, 0];
};
$build = static function (string $name) use ($db, $transport): Bot {
    $config = ['storageBotName'=>$name, 'botName'=>'Synthetic', 'botApiToken'=>'999:fixture',
        'botApiHost'=>'https://example.invalid', 'timezone'=>'UTC', 'dbPrefix'=>'t_',
        'translationCatalogues'=>['es'=>['wrapped'=>['caption'=>'Resumen {year}']]]];
    return new class($config, $db, new TelegramApiClient($config, $transport)) extends Bot {
        public function log($text) {}
    };
};
$bot = $build('A');
$wrapped = new ChatWrapped($bot, $dir, [-55=>11]);
$dry = iterator_to_array($wrapped->run(2024, null, 'dry-run'));
check(array_keys($dry) === [-60,-59,-58,-57,-56,-55] && $dry[-59]['status'] === 'empty', 'scoped discovery');
$data = $dry[-55]['report'];
check($data['messages'] === 8 && $data['authors'] === 3 && $data['days'] === 6 && $data['streak'] === 3,
    'half-open local year, leap day, service and sender filters');
check($data['peak_day'] === '2024-02-29' && $data['peak_day_count'] === 3
    && $data['peak_minute'] === '29.02 18:31' && $data['peak_minute_count'] === 3
    && $data['peak_minute_authors'] === 2, 'busiest day, minute and speakers');
check($data['peak_hour'] === 18 && $data['hours'][18] === 4 && $data['night'] === 1
    && $data['months'][2] === 4 && $data['replies'] === 2, 'summer and winter offsets, replies');
check($data['formats'] === ['text'=>2, 'visual'=>2, 'stickers'=>2, 'sound'=>1, 'other'=>1], 'format mix');
check(!$calls && !glob($dir.'/*'), 'dry run never calls transport or renders');
$preview = iterator_to_array($wrapped->run(2024, -55, 'preview'))[-55];
check(count($preview['files']) === 4 && $preview['caption'] === 'Resumen 2024'
    && !$calls && !$pdo->query('SELECT COUNT(*) FROM t_bot_state')->fetchColumn(), 'local preview and translation');
foreach ($preview['files'] as $file) {
    check((fileperms($file) & 0777) === 0600 && imagecreatefromjpeg($file) !== false, 'private decodable card');
    unlink($file);
}
$sent = iterator_to_array($wrapped->run(2024, null, 'send-all'));
check(array_column($sent, 'status') === ['sent','empty','uncertain','unavailable','unavailable','sent'],
    'channels and former groups excluded, lost ack isolated');
check(count($albums) === 3 && !glob($dir.'/*'), 'one album per eligible chat, temporary files removed');
[$chat, $media, $post, $sizes] = $albums[2];
check($chat === -55 && $post['message_thread_id'] === 11 && !isset($albums[0][2]['message_thread_id'])
    && !isset($post['has_spoiler']) && array_column($media,'caption') === ['Resumen 2024'], 'topic and one caption');
check(count($media) === 4 && $sizes === array_fill(0, 4, [1080,1080,IMAGETYPE_JPEG]), 'four square JPEGs');
foreach ($media as $i => $photo) {
    check($photo['has_spoiler'] === true && $photo['type'] === 'photo' && $photo['media'] === 'attach://media'.$i,
        'per-item spoiler and attachment');
}
check(iterator_to_array($wrapped->run(2024, -55, 'send'))[-55]['status'] === 'already_sent'
    && iterator_to_array($wrapped->run(2024, -58, 'send'))[-58]['status'] === 'uncertain'
    && count($albums) === 3, 'no repeat after success or uncertain transport');
$other = new ChatWrapped($build('B'), $dir);
check(iterator_to_array($other->run(2024, -55, 'dry-run'))[-55]['report']['messages'] === 1
    && iterator_to_array($other->run(2024, -55, 'send'))[-55]['status'] === 'sent', 'independent data and receipt');
foreach ([-61,-62] as $id) { $insert->execute(['A',$id,3,'text','2024-12-15 01:00:00',null]); }
check(iterator_to_array($wrapped->run(2024, -61, 'send'))[-61]['status'] === 'failed'
    && !$bot->getState('chat_wrapped:2024:-61'), 'explicit rejection releases the reservation');
check(iterator_to_array($wrapped->run(2024, -62, 'send'))[-62]['status'] === 'uncertain'
    && $bot->getState('chat_wrapped:2024:-62') === 'pending', 'partial album stays reserved');

// Encode synthetic v4 remote documents with rotating references and access hashes.
function fileHandle(int $kind, int $document, string $ref, int $hash): string
{
    $bytes = pack('VV', $kind | ($ref !== '' ? 1 << 25 : 0), 2);
    if ($ref !== '') {
        $tl = (strlen($ref) < 254 ? chr(strlen($ref)) : "\xfe".substr(pack('V', strlen($ref)), 0, 3)).$ref;
        $bytes .= $tl.str_repeat("\0", (-strlen($tl)) & 3);
    }
    $bytes .= pack('PPCC', $document, $hash, 32, 4);
    $encoded = preg_replace_callback('/\x00{1,255}/', static fn($run) => "\0".chr(strlen($run[0])), $bytes);
    return rtrim(strtr(base64_encode($encoded), '+/', '-_'), '=');
}

$chat = -10098765;
$add = $pdo->prepare('INSERT INTO t_bot_messages VALUES(?,?,?,?,?,?,?,?)');
$make = static function (int $id, int $user, string $type, string $date, string $body = '', int $parent = 0)
    use ($add, $chat): void {
    $add->execute(['A',$chat,$user,$type,'2024-'.$date,$parent,$id,$body]);
};
for ($i = 1; $i <= 240; ++$i) { $make($i, 1, 'photo', '01-01 10:00:00'); }
$make(241, 1, 'text', '01-01 10:00:59', 'Private text outside model');
$make(242, 1, 'new_chat_title', '01-01 10:00:59', 'Never quote this either');
$winner = fileHandle(10, 87654, '', 100);
$runner = fileHandle(10, 76543, 'fixed', 100);
$sticker = fileHandle(8, 87654, 'reference', 50);
$ranking = new ChatWrappedMedia('animation');
$ranking->add('unreadable', 1, 1, '2024-01-01');
check($ranking->result()['leader'] === null && $ranking->result()['identified'] === 0, 'no fabricated leader');
foreach ([$winner, $runner, $runner, $winner] as $i=>$handle) {
    $ranking->add($handle, 1, $i+2, '2024-01-01');
}
check($ranking->result()['ties'] === 2 && $ranking->result()['leader']['source'] === 5, 'stable tie by first sighting');
check(ChatWrappedMedia::document('animation', $winner) === ChatWrappedMedia::document('animation',
    fileHandle(10, 87654, str_repeat('r', 270), 101)), 'short and long TL reference layouts');
foreach (['', 'file', '%%%%', $sticker, substr($winner, 0, -4), fileHandle(10, 0, 'r', 1),
    fileHandle(10 | (1 << 24), 123, '', 100)] as $bad) {
    check(ChatWrappedMedia::document('animation', $bad) === null, 'bad or wrong-kind handle');
}
for ($i = 1; $i <= 26; ++$i) {
    $id = fileHandle(10, 87654, str_repeat('a', $i), 100 + $i);
    $make(300 + $i, $i % 3 + 1, 'animation', sprintf('02-%02d 07:10:00', $i),
        $i % 2 ? $id : StringsHelper::buildStoredMediaMessage($id, ['caption'=>'Never quote this']));
}
for ($i = 1; $i <= 18; ++$i) { $make(350 + $i, 3, 'animation', '03-01 12:00:00', $runner); }
$make(370, 1, 'animation', '03-02 12:00:00', 'missing');
$make(371, 1, 'sticker', '03-02 12:00:00', $sticker);
$make(372, 2, 'sticker', '03-03 12:00:00', fileHandle(8, 87654, '', 42));
foreach ([1,2,3,1] as $i=>$user) {
    $make(380+$i, $user, 'text', ['04-02','04-04','08-08','08-10'][$i].' 21:42:00',
        $i === 0 ? 'Снова  тот самый чай!' : 'снова тот самый чай');
}
$make(400, 1, 'text', '09-01 12:23:00', 'Hello');
$make(401, 2, 'text', '09-01 12:23:01', 'Hi', 400);
$make(402, 1, 'text', '09-01 12:23:02', 'Hi', 401);
$make(403, 2, 'text', '09-01 12:23:03', 'Test', 400);
$make(404, 1, 'text', '09-01 12:23:04', 'Self', 400);
$make(405, 2, 'text', '09-02 12:23:00', 'Missing', 9999);
$make(406, 2, 'text', '10-01 12:23:00', 'Later', 400);
for ($i=0; $i<5; ++$i) {
    $make(410+$i, 3, 'voice', '11-01 13:15:00');
    $make(420+$i, 1, 'text', '11-02 00:01:00', 'Test');
}
$add->execute(['B',$chat,3,'text','2024-01-01 00:00:00',null,9999,'Hidden']);
$add->execute(['A',-999,3,'text','2024-01-01 00:00:00',null,9999,'Hidden']);
$add->execute(['A',$chat,3,'text','2023-12-01 00:00:00',null,9999,'Hidden']);
$pdo->exec("INSERT INTO t_bot_users VALUES('A',1,'Лена'),('A',2,'Петя'),('A',3,'Ира'),('B',1,'Foreign')");
foreach ([[2,'A'], [2,'A'], [3,'A'], [1,'A'], [777000,'A'], [999,'A'], [4,'B']] as [$user,$owner]) {
    $pdo->prepare('INSERT INTO t_bot_message_reactions VALUES(?,?,?,?,?,?)')
        ->execute([$owner,$chat,400,$user,'user','2024-12-01 00:00:00']);
}
$report = iterator_to_array($wrapped->run(2024, $chat, 'dry-run'))[$chat]['report'];
check($report['peak_minute_count'] === 241 && $report['peak_minute_authors'] === 1
    && $report['peak_minute_photos'] === 240 && $report['facts']['typing']['value'] === 5, 'photo spike separated');
check($report['facts']['renames']['value'] === 1 && $report['facts']['ritual']['value'] === 4,
    'service events separate from totals, repeated clock minute measured in days');
check($report['gif']['identified'] === 44 && $report['gif']['total'] === 45 && $report['gif']['unique'] === 2
    && $report['gif']['leader']['count'] === 26 && $report['gif']['leader']['source'] === 326
    && $report['gif']['leader']['authors'] === 3 && $report['sticker']['leader']['count'] === 2,
    '26 distinct file IDs outrank 18 identical IDs, sticker is independent');
check($report['facts']['applause']['value'] === 2 && $report['facts']['duet']['value'] === 4
    && $report['facts']['revival']['value'] === 30 && $report['facts']['magnet']['value'] === 3
    && $report['facts']['radio']['value'] === 5, 'scoped interactions exclude old, missing and self replies');
check($report['meme']['count'] === 4 && $report['meme']['authors'] === 3 && $report['meme']['start'] === 380
    && $report['meme']['return'] === 382 && $report['meme']['end'] === 383, 'phrase chronology');
foreach ([1=>'Автор',2=>'Автора',5=>'Авторов',11=>'Авторов',21=>'Автор'] as $n=>$label) {
    check(Localization::text('wrapped.authors', ['count'=>$n], 'ru') === $label, 'author plural');
}

$requestCount = 0;
$config = ['storageBotName'=>'A','botName'=>'Synthetic','botApiToken'=>'999:fixture','chatGptApiKey'=>'fixture',
    'timezone'=>'UTC','dbPrefix'=>'t_', 'botApiHost'=>'https://example.invalid',
    'chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>[]],
    'profiles'=>['default'=>['features'=>[], 'modules'=>['ai','question'], 'prompts'=>['chat_wrapped.txt'=>'Offline fixture']]]];
$editor = new ChatWrappedEditor($config, static function ($input,$prompt,$schema,$model) use (&$requestCount) {
    ++$requestCount;
    if (str_contains($input, 'Лена') || str_contains($input, 'чай') || str_contains($input, 't.me')
        || str_contains($input, 'sources') || str_contains($input, '98765') || $prompt !== 'Offline fixture') {
        throw new RuntimeException('Unexpected data sent to editor');
    }
    return $requestCount === 1 ? ['order'=>['duet','radio','ritual','gif'], 'playful'=>['talk','gif']]
        : ['order'=>['invented'], 'playful'=>[], 'new_fact'=>'do not publish'];
});
$aiBot = new class($config, $db, new TelegramApiClient($config, $transport)) extends Bot {
    public function log($text) {}
};
$job = new ChatWrapped($aiBot, $dir, [$chat=>22], $editor);
$before = count($calls);
foreach (['preview','preview-ai','preview-ai'] as $i=>$mode) {
    $preview = iterator_to_array($job->run(2024, $chat, $mode))[$chat];
    check(count($preview['files']) === 10 && $preview['edited'] === ($i === 1) && count($calls) === $before
        && $requestCount === $i, 'preview, AI choice and invalid result fallback');
    check(str_contains($preview['caption'], ($i === 1 ? '08' : '05').'   <a href="https://t.me/c/98765/326"'),
        'caption page index follows the validated editor order');
    foreach (['/326"', '/372"', '/380"', '/382"', '/383"'] as $ref) {
        check(str_contains($preview['caption'], 'https://t.me/c/98765'.$ref), 'scoped evidence links');
    }
    foreach (['Лена','Foreign','чай','Never quote',$runner,'do not publish','people'] as $raw) {
        check(!str_contains(json_encode($preview, JSON_UNESCAPED_UNICODE), $raw), 'no raw text, names or handles in JSON');
    }
    foreach ($preview['files'] as $file) { unlink($file); }
}
$pdo->prepare('INSERT INTO t_bot_chat_settings VALUES(?,?,?,?)')->execute([
    'A', $chat, '{"features":{"ai_chat":false}}', 1,
]);
check($editor->choose($aiBot, $chat, 'ru', ['gif'=>['section'=>'gif']], $report) === null
    && $requestCount === 2, 'chat override disables editorial provider');
$pdo->prepare('DELETE FROM t_bot_chat_settings WHERE chat_id=?')->execute([$chat]);
check(iterator_to_array($job->run(2024, $chat, 'send'))[$chat]['status'] === 'sent', 'rich album accepted');
[, $rich, $post] = end($albums);
check(count($rich) === 10 && $post['message_thread_id'] === 22 && $rich[0]['parse_mode'] === 'HTML'
    && !isset($post['reply_parameters']) && array_column($rich, 'has_spoiler') === array_fill(0, 10, true),
    'one ten-photo album with HTML sources and spoilers in the requested topic');
foreach ([11,12] as $id) { $add->execute(['A',-77,1,'animation','2024-01-01 10:00:00',null,$id,$winner]); }
$basic = iterator_to_array($wrapped->run(2024, -77, 'send'))[-77];
check($basic['status'] === 'sent' && json_decode(end($albums)[2]['reply_parameters'],true)['message_id'] === 12
    && !str_contains(end($albums)[1][0]['caption'], 't.me'), 'basic group can see GIF via same-chat reply');

check(!glob($dir.'/*'), 'no leftover files');
rmdir($dir);
echo "chat_wrapped=passed\n";
