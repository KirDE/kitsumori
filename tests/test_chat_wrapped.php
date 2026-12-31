<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, ChatWrapped, TelegramApiClient};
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
foreach ([['--send'], ['--chat=5'], ['--send-all','--chat=-3'], ['--send-all','--caht=-3'],
    ['--year=24'], ['--send-all','--preview'], ['--send','--chat=-1','--chat=-2']] as $invalid) {
    try { ChatWrapped::options($invalid); throw new RuntimeException('Invalid arguments accepted'); }
    catch (InvalidArgumentException) {}
}

$dir = sys_get_temp_dir().'/wrapped-'.bin2hex(random_bytes(6));
mkdir($dir, 0700);
$pdo = new PDO('sqlite::memory:');
$db = new Medoo(['type'=>'sqlite', 'prefix'=>'t_', 'pdo'=>$pdo]);
$pdo->exec('CREATE TABLE t_bot_messages(bot_name TEXT, chat_id INTEGER, user_id INTEGER,
    type TEXT, date TEXT, reply_to_message_id INTEGER);
    CREATE TABLE t_bot_chat_settings(bot_name TEXT, chat_id INTEGER, config_json TEXT, revision INTEGER);
    CREATE TABLE t_bot_state(bot_name TEXT, state TEXT, value TEXT, PRIMARY KEY(bot_name, state))');
$insert = $pdo->prepare('INSERT INTO t_bot_messages VALUES(?,?,?,?,?,?)');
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
check(!glob($dir.'/*'), 'no leftover files');
rmdir($dir);
echo "chat_wrapped=passed\n";
