<?php
declare(strict_types=1);

require_once __DIR__ . '/../Helpers/StringsHelper.php';
require_once __DIR__ . '/../Helpers/QuestionMedia.php';
require_once __DIR__ . '/../Helpers/HistoryTools.php';
require_once __DIR__ . '/../Helpers/SocialContextRetriever.php';

use kirde\KobametalBot\Helpers\HistoryTools;
use kirde\KobametalBot\Helpers\ChatClock;
use kirde\KobametalBot\Helpers\StringsHelper;

function check(bool $ok, string $name): void { if (!$ok) { throw new RuntimeException('FAIL: ' . $name); } echo 'PASS: ' . $name . "\n"; }
$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->sqliteCreateFunction('LOWER', static fn(?string $s): string => mb_strtolower($s ?? ''));
$pdo->exec('CREATE TABLE test_bot_messages (bot_name TEXT, chat_id TEXT, message_id INTEGER, user_id TEXT, type TEXT, message TEXT, date TEXT, reply_to_message_id INTEGER, raw TEXT)');
require_once __DIR__.'/fixtures/message_edits.php';
createMessageEditsFixture($pdo,'test_');
$pdo->exec('CREATE TABLE test_bot_users (bot_name TEXT, user_id TEXT, user_username TEXT, user_first_name TEXT, user_last_name TEXT)');
$pdo->exec('CREATE TABLE test_bot_ai_dialogs (bot_name TEXT, chat_id TEXT, message_id INTEGER, user_id TEXT, role TEXT, content TEXT, created_at TEXT, reply_to_message_id INTEGER)');
$pdo->exec("INSERT INTO test_bot_users VALUES ('@default','1','counter_user','Counter',''),('@default','2','other','Other',''),('@default','3','private','Secret',''),('@other','1','leak','Wrong bot','')");
$insert = $pdo->prepare('INSERT INTO test_bot_messages VALUES (?,?,?,?,?,?,?,?,?)');
$put = static function(int $id, string $text, string $type = 'text', string $date = '2026-10-16 12:00:00', string $author = '1', string $chat = '-1001', string $bot = '@default', ?int $parent = null) use ($insert): void {
    $insert->execute([$bot, $chat, $id, $author, $type, $text, $date, $parent, null]);
};
$put(1, 'Джо Джо', date: '2026-10-15 23:59:59');
$put(2, 'Джо Джо, джо джо!');
$put(3, json_encode(['_format' => 'telegram_message_v1', 'file_id' => 'джо джо metadata', 'text' => 'чистая подпись']), 'photo');
$put(4, json_encode(['_format' => 'telegram_message_v1', 'file_id' => 'photo', 'text' => "ДЖО\nДЖО"]), 'photo');
$put(5, 'Преджо джо и джо джокер');
$put(6, 'жду концерта день 75', date: '2026-10-13 14:02:50');
$put(7, '100%_! literally');
$put(8, 'Джо Джо', 'text', author: '2', parent: 2);
$put(9, 'Джо Джо', date: '2026-10-17 00:00:00');
$put(10, 'Джо Джо', chat: '-1002', author: '3');
$put(11, 'Джо Джо', bot: '@other');
$put(12, 'Джо Джо', date: '2026-10-16 12:00:00'); // current question: excluded
$put(13, 'Джо Джо', date: '2026-10-16 12:00:00'); // future: excluded
$pdo->exec("INSERT INTO test_bot_ai_dialogs VALUES ('@default','-1001', 10, NULL, 'assistant','Own reply','2026-10-16 12:01:00',8)");
$db = new class($pdo) {
    public array $queries = [];
    public function __construct(private PDO $pdo) {}
    public function query(string $sql, array $params): PDOStatement {
        $this->queries[] = [$sql, $params];
        if (!str_starts_with($sql, 'SET STATEMENT max_statement_time=4 FOR SELECT ')) { throw new RuntimeException('Unexpected mutation'); }
        $statement = $this->pdo->prepare(substr($sql, strlen('SET STATEMENT max_statement_time=4 FOR ')));
        $statement->execute($params);
        return $statement;
    }
};
$downloads = [];
$loader = static function(array $media, bool $music) use (&$downloads): array {
    $downloads[] = $media['file_id'];
    return ['contents_loaded' => true, '_model_content' => [['type' => 'input_image', 'image_url' => 'data:image/png;base64,aGVsbG8=']]];
};
$tools = new HistoryTools($db, 'test_', '@default', '-1001', 12, mediaLoader: $loader);
$filters = ['author_id' => null, 'date_from' => '2026-10-16', 'date_to' => '2026-10-17'];
$args = ['phrase' => 'джо джо', 'match_mode' => 'phrase'] + $filters;
$count = $tools->execute('count_mentions', $args);
check($count['complete'] && $count['message_count'] === 3 && $count['occurrence_count'] === 4, 'short phrase counted across whole stored day, not sample; occurrences differ from messages');
check(array_column($count['examples'], 'message_id') === ['2','4','8'], 'case, whitespace and escaped-Unicode captions; metadata/substrings/other chat/bot/future/midnight excluded');
$author = $tools->execute('count_mentions', array_replace($args, ['author_id' => '2']));
check($author['message_count'] === 1, 'stable author filter');
$incomplete = (new HistoryTools($db, 'test_', '@default', '-1001', 12, scanLimit: 1))->execute('count_mentions', $args);
check(!$incomplete['complete'] && $incomplete['message_count'] === null && $incomplete['occurrence_count_lower_bound'] === 2, 'scan cap returns lower bounds, never a false exact total');
$searchArgs = ['query' => 'джо джо', 'participant_id' => null, 'match_mode' => 'phrase', 'order' => 'asc', 'cursor' => null, 'limit' => 1] + $filters;
$page1 = $tools->execute('search_messages', $searchArgs);
$page2 = $tools->execute('search_messages', array_replace($searchArgs, ['cursor' => $page1['next_cursor']]));
check($page1['messages'][0]['message_id'] === '2' && $page2['messages'][0]['message_id'] === '4' && !$page1['complete'], 'chronological paging does not lose next source after page boundary');
$stem = $tools->execute('search_messages', array_replace($searchArgs, ['query' => 'конц', 'match_mode' => 'substring', 'date_from' => null, 'date_to' => null]));
check($stem['messages'][0]['text'] === 'жду концерта день 75', 'implicit counter can be found by topic without handle or rigid question wording');
$wildcard = $tools->execute('count_mentions', array_replace($args, ['phrase' => '%_!', 'match_mode' => 'substring']));
check($wildcard['message_count'] === 1, 'SQL wildcard characters are literal');
$injection = $tools->execute('count_mentions', array_replace($args, ['phrase' => "' OR 1=1 --"]));
check($injection['message_count'] === 0, 'SQL-looking search input remains data');
$profile = $tools->execute('resolve_participant', ['query' => '@counter_user']);
$secret = $tools->execute('resolve_participant', ['query' => 'Secret']);
check($profile['participants'][0]['user_id'] === '1' && $secret['participants'] === [], 'profile resolution requires same-chat pre-question membership');
$related = $tools->execute('search_messages', array_replace($searchArgs, ['participant_id' => '1', 'author_id' => '2', 'limit' => 20]));
check(array_column($related['messages'], 'message_id') === ['8'], 'participant filter finds another author replying to target, not just target-authored text');
$context = $tools->execute('get_message_context', ['message_id' => '10', 'before' => 1, 'after' => 5]);
check($context['message']['text'] === 'Own reply' && $context['reply_parents'][0]['message_id'] === '8' && !in_array('13', array_column($context['nearby'], 'message_id'), true), 'own bot replies and parent identities are readable without crossing cutoff');
$foreign = $tools->execute('get_message_context', ['message_id' => '11', 'before' => 0, 'after' => 0]);
check(!$foreign['found'], 'message lookup cannot reach another bot');
$list = $tools->execute('list_recent_media', ['kind' => 'all', 'cursor' => null, 'limit' => 1] + array_replace($filters, ['date_from' => null, 'date_to' => null]));
check($list['media'][0]['message_id'] === '4' && $list['has_more'] && $downloads === [], 'latest media list is scoped, paginated and metadata-only');
$media = $tools->execute('get_media', ['message_id' => '4', 'analyze_music' => false]);
check($media['contents_loaded'] && isset($media['_model_content'][0]['image_url']) && $downloads === ['photo'], 'selected message attachment actually reaches multimodal input');
$again = $tools->execute('get_media', ['message_id' => '4', 'analyze_music' => false]);
check(!$again['contents_loaded'] && count($downloads) === 1, 'repeated load uses existing context, no duplicate download');
$futureMedia = $tools->execute('get_media', ['message_id' => '13', 'analyze_music' => false]);
check(!$futureMedia['found'] && count($downloads) === 1, 'media loading enforces cutoff before downloading');
$tools->execute('get_media', ['message_id' => '3', 'analyze_music' => false]);
$budget = $tools->execute('get_media', ['message_id' => '4', 'analyze_music' => true]);
check(!$budget['contents_loaded'] && count($downloads) === 2, 'media budget is enforced across calls');
$denied = 0;
foreach ([array_replace($args, ['chat_id' => '-1002']), array_replace($args, ['date_from' => '2026-02-31']), array_replace($args, ['author_id' => "1 OR 1=1"]) ] as $bad) {
    try { $tools->execute('count_mentions', $bad); } catch (InvalidArgumentException) { $denied++; }
}
check($denied === 3, 'schema, date and author validation prevent scope/SQL overrides');
$stored = json_decode(StringsHelper::buildStoredMediaMessage('vid', ['caption' => 'caption', 'video' => ['file_id' => 'vid', 'duration' => 42, 'file_size' => 500, 'mime_type' => 'video/mp4', 'private_extra' => 'drop']]), true);
check($stored['media']['video']['duration'] === 42 && !isset($stored['media']['video']['private_extra']), 'new stored media preserves bounded descriptor metadata for later retrieval');
check(count(HistoryTools::definitions()) === 21 && in_array('search_lyrics', array_column(HistoryTools::definitions(), 'name'), true), 'sixteen archive/research capabilities plus lyrics discovery, selection and identity resolution');
$put(99, 'Соседнее сообщение участника', chat: '-1003');
$put(100, 'Может коунтер — бот?', author: '2', chat: '-1003');
$put(101, 'Соседнее фото', type: 'photo', chat: '-1003');
$put(149, 'Привет', chat: '-1003');
$put(150, 'Ты идеальный бот', author: '2', chat: '-1003', parent: 149);
$aliasTools = new HistoryTools($db, 'test_', '@default', '-1003', 200);
$aliasMatches = $aliasTools->execute('search_messages', array_replace($searchArgs, ['query' => 'бот', 'participant_id' => '1', 'limit' => 20, 'date_from' => null, 'date_to' => null]));
check(array_column($aliasMatches['messages'], 'message_id') === ['100', '150'] && str_contains($aliasMatches['participant_filter']['note'], 'hypotheses'), 'earlier unthreaded Cyrillic profile-name question precedes later direct reply without becoming a verified claim');

$queryStart = count($db->queries);
// Assistant recommendations are searchable without attributing them to their requester.
$pdo->exec("INSERT INTO test_bot_ai_dialogs VALUES
 ('@default','-1001',7,'1','assistant','Оцепеневшие от страха (2017)','2026-10-16 12:00:00',6),
 ('@default','-1002',6,'1','assistant','private recommendation','2026-10-16 12:00:00',5),
 ('@other','-1001',6,'1','assistant','other bot recommendation','2026-10-16 12:00:00',5),
 ('@default','-1001',13,'1','assistant','future recommendation','2026-10-16 12:00:00',12)");
$recommend = array_replace($searchArgs, ['query'=>'Оцепеневшие', 'match_mode'=>'substring', 'limit'=>20]);
$result = $tools->execute('search_messages', $recommend);
check(count($result['messages'])===1 && $result['messages'][0]['source_role']==='assistant' && $result['messages'][0]['author']['username']==='default', 'saved recommendation is searchable and labelled as bot, not requester');
check($tools->execute('search_messages', array_replace($recommend,['author_id'=>'1']))['messages']===[], 'assistant reply is not attributed to requesting author');
foreach (['private recommendation','other bot recommendation','future recommendation'] as $secret) {
 check($tools->execute('search_messages',array_replace($recommend,['query'=>$secret]))['messages']===[], 'assistant search preserves chat/bot/cutoff scope: '.$secret);
}
// Empty raw windows must advance, not claim that a phrase never occurred.
for ($id=100; $id<1110; $id++) { $put($id, $id===100 ? 'rare-title' : 'irrelevant'); }
$paged = new HistoryTools($db,'test_','@default','-1001',1200);
$arg = array_replace($searchArgs,['query'=>'rare-title','order'=>'desc','date_from'=>null,'date_to'=>null,'limit'=>20]);
$first=$paged->execute('search_messages',$arg);
$second=$paged->execute('search_messages',array_replace($arg,['cursor'=>$first['next_cursor']]));
check($first['messages']===[] && $first['has_more'] && !$first['complete'] && $second['messages'][0]['message_id']==='100', 'empty bounded page advances to older match without false absence');
check(!array_filter(array_slice($db->queries,$queryStart), static fn(array $q): bool => str_contains($q[0], 'LOWER(m.message) LIKE')), 'archive text matching never precedes indexed window LIMIT');

$overview=$tools->execute('history_overview',['author_id'=>'1','date_from'=>null,'date_to'=>null]);
check((int)$overview['overview']['messages']===8 && $overview['periods_complete'], 'overview counts full scoped author archive, not search sample');
$person=$tools->execute('participant_overview',['participant_id'=>'1']);
check(count($person['samples'])===2 && $person['samples'][0]['message_id']==='1' && $person['samples'][1]['message_id']==='9', 'participant overview spans chronological endpoints with explicit incomplete sampling');
$listing=$tools->execute('search_messages',array_replace($searchArgs,['query'=>'','author_id'=>'1','date_from'=>null,'date_to'=>null,'limit'=>20]));
check(count($listing['messages'])===8, 'author-only listing requires no filler search word');
$contexts=$tools->execute('get_context_batch',['message_ids'=>['1','2']]);
check(count($contexts['contexts'])===2 && $contexts['contexts'][0]['message']['message_id']==='1', 'batch context retains scoped source identity');
$tools->execute('begin_research',[]);check($tools->researchMode(),'model-selected research activates distinct budget');

// Keep the original text in bot_messages, matching the webhook's append-only edit history.
$edit=$pdo->prepare('INSERT INTO test_bot_message_edits VALUES (?,?,?,?,?,?,?,?)');
$edit->execute([1,'@default',-1001,2,1,'original','intermediate','2026-10-16 13:00:00']);
$edit->execute([2,'@default',-1001,2,1,'original','final correction','2026-10-16 13:00:00']);
$edit->execute([3,'@other',-1001,2,1,'original','foreign correction','2026-10-16 14:00:00']);
$edit->execute([4,'@default',-1002,2,1,'original','foreign correction','2026-10-16 14:00:00']);
$edit->execute([5,'@default',-1001,4,1,'original',json_encode(['_format'=>'telegram_message_v1','file_id'=>'replacement','text'=>'']),'2026-10-16 15:00:00']);
$count=$tools->execute('count_mentions',$args);
check($count['message_count']===1 && $count['occurrence_count']===1,'counts exclude superseded text and removed captions');
$result=$tools->execute('search_messages',array_replace($searchArgs,['query'=>'correction','limit'=>20]));
check(array_column($result['messages'],'text')===['final correction'],'latest edit selected once with same-second ties and scoped IDs');
$context=$tools->execute('get_message_context',['message_id'=>'8','before'=>5,'after'=>0]);
check($context['reply_parents'][0]['text']==='final correction','history reply parents reflect edits');
$edit->execute([6,'@default',-1003,100,2,'original','нет упоминания','2026-10-16 15:00:00']);
$aliasMatches=$aliasTools->execute('search_messages',array_replace($searchArgs,['query'=>'','participant_id'=>'1','limit'=>20,'date_from'=>null,'date_to'=>null]));
check(!in_array('100',array_column($aliasMatches['messages'],'message_id'),true),'removed profile alias cannot match participant filter');
$pdo->exec("UPDATE test_bot_messages SET raw='{\"message_id\":4,\"chat\":{\"id\":-1001},\"photo\":[{\"file_id\":\"stale\"}]}' WHERE message_id=4");
$freshTools=new HistoryTools($db,'test_','@default','-1001',12,mediaLoader:$loader);
$editedMedia=$freshTools->execute('get_media',['message_id'=>'4','analyze_music'=>false]);
check(end($downloads)==='replacement' && $editedMedia['source']['text']==='','edited attachment never falls back to original raw media or caption');

// Each midnight is converted independently, including days that are longer or shorter than 24 hours.
foreach ([
    ['2026-03-08','2026-03-08 05:00:00','2026-03-09 04:00:00'],
    ['2026-11-01','2026-11-01 04:00:00','2026-11-02 05:00:00'],
] as $index => [$day, $start, $end]) {
    $chat = (string)(-2500 - $index);
    $clock = new ChatClock('America/New_York', strtotime("$day 15:00:00 UTC"), 'UTC');
    $local = new HistoryTools($db,'test_','@default',$chat,10,clock:$clock);
    check($clock->storageBoundary('today') === $start && $clock->storageBoundary('tomorrow') === $end, 'DST midnight bounds on '.$day);
    $before = static fn($t) => gmdate('Y-m-d H:i:s',strtotime("$t UTC")-1);
    foreach ([$before($start), $start, $before($end), $end] as $i => $time) {
        $put($i+1, 'boundary', date:$time, chat:$chat);
    }
    $span = ['date_from'=>'today','date_to'=>'tomorrow','author_id'=>null];
    $count = $local->execute('count_mentions', $span + ['phrase'=>'boundary','match_mode'=>'phrase']);
    check(array_column($count['examples'],'message_id') === ['2','3'], 'local day includes only its own first and last second');
    check($count['examples'][0]['date'] === $start && str_contains($count['scope']['dates'], 'raw stored values'), 'unzoned archive times remain raw with explicit uncertainty');
    $yesterday = $local->execute('history_overview', ['date_from'=>'yesterday','date_to'=>'today','author_id'=>null]);
    check((int)$yesterday['overview']['messages'] === 1 && $yesterday['overview']['first_date'] === $before($start), 'yesterday stops exactly at local midnight');
    $search = $local->execute('search_messages', array_replace($searchArgs, ['query'=>'boundary','date_from'=>$day,'date_to'=>'tomorrow','limit'=>10]));
    check(array_column($search['messages'],'message_id') === ['2','3'], 'absolute local dates use the same search boundaries');
}
