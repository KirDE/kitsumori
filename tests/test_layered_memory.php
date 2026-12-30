<?php
declare(strict_types=1);
require __DIR__.'/../vendor/autoload.php';
require_once __DIR__.'/fixtures/message_edits.php';
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\PlatformDatabase;
use kirde\KobametalBot\Helpers\MessageArchive;
use kirde\KobametalBot\Helpers\{MemoryExtractor,MemoryRepository,MemoryWorker,MemoryResearch,MemoryVectorIndex,MemoryModel,HistoryTools,ResponseToolRunner};
$count=0;
function ensure(bool $ok,string $label):void {global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo "PASS $label\n";}
$mysql=getenv('TEST_MEMORY_MYSQL')==='1';
if ($mysql && getenv('TEST_MARIADB_HOST') && getenv('TEST_MARIADB_DATABASE')) {
    $db=PlatformDatabase::connect([
        'dbHost'=>getenv('TEST_MARIADB_HOST'),'dbPort'=>getenv('TEST_MARIADB_PORT')?:3306,
        'dbName'=>getenv('TEST_MARIADB_DATABASE'),'dbUser'=>getenv('TEST_MARIADB_USER'),
        'dbPass'=>(string)getenv('TEST_MARIADB_PASSWORD'),
    ]);
}
elseif($mysql){$platform=require getenv('BOT_PLATFORM_CONFIG_FILE');$db=PlatformDatabase::connect($platform['shared']);}
else $db=new PDO('sqlite::memory:',options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$idColumn = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
$db->exec(($mysql?'CREATE TEMPORARY TABLE':'CREATE TABLE')." t_bot_messages (id $idColumn,bot_name VARCHAR(100),chat_id BIGINT,message_id INTEGER,user_id TEXT,type TEXT,message TEXT,date TEXT,reply_to_message_id INTEGER)"
    .($mysql?' CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci':''));
createMessageEditsFixture($db,'t_');
$sql=file_get_contents(__DIR__.'/../migrations/024_layered_memory.sql')."\n".file_get_contents(__DIR__.'/../migrations/026_memory_recovery.sql');
$sql.="\n".file_get_contents(__DIR__.'/../migrations/028_memory_ingestion.sql');
$sql=str_replace('{{prefix}}','t_',$sql);
if(!$mysql){
$sql=str_replace('ADD COLUMN IF NOT EXISTS','ADD COLUMN',$sql);
$sql=preg_replace('/BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY/','INTEGER PRIMARY KEY AUTOINCREMENT',$sql);
$sql=preg_replace('/,\s*UNIQUE KEY memory_identity \(bot_name,chat_id,entry_key\),\s*KEY memory_scope \(bot_name,chat_id,active,kind,source_max_id\),\s*KEY memory_subject \(bot_name,chat_id,subject_user_id,active\)/',', UNIQUE (bot_name,chat_id,entry_key)',$sql);
$sql=preg_replace('/\) ENGINE=InnoDB[^;]+;/s',');',$sql);
}else $sql=str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',$sql);
$db->exec($sql);
$put=$db->prepare('INSERT INTO t_bot_messages (bot_name,chat_id,message_id,user_id,type,message,date,reply_to_message_id) VALUES (?,?,?,?,?,?,?,?)');
foreach([
 ['@fixture','-1001',1,'7','I collect vinyl records.','2025-01-10 12:00:00',null],
 ['@fixture','-1001',2,'8','He promised to become a drummer.','2025-01-11 12:00:00',1],
 ['@fixture','-1001',3,'7','That was a joke!','2025-01-11 12:01:00',2],
 ['@fixture','-1001',4,'7','I will learn guitar.','2026-05-12 12:00:00',null],
 ['@fixture','-1002',5,'7','PRIVATE CHAT SECRET','2026-05-12 12:00:00',null],
 ['@other','-1001',6,'7','OTHER BOT SECRET','2026-05-12 12:00:00',null],
] as [$b,$c,$id,$u,$t,$d,$p])$put->execute([$b,$c,$id,$u,'text',$t,$d,$p]);
$repo=new MemoryRepository($db,'t_','@fixture','-1001');$repo->initialize();
$batch=$repo->batch('backfill');ensure(array_column($batch['sources'],'message_id')===['1','2','3','4'],'batch never crosses chat or bot');
$fact=['kind'=>'fact','subject_user_id'=>'7','participants'=>['7'],'title'=>'Vinyl','content'=>'Collects vinyl records.','modality'=>'direct','confidence'=>0.95,'source_ids'=>['1']];
$episode=['kind'=>'episode','subject_user_id'=>'7','participants'=>['7','8'],'title'=>'Drummer joke','content'=>'A drummer promise was discussed, then explicitly called a joke.','modality'=>'joke','confidence'=>0.9,'source_ids'=>['2','3']];
$plan=['kind'=>'fact','subject_user_id'=>'7','participants'=>['7'],'title'=>'Guitar plan','content'=>'Plans to learn guitar, not evidence of having learned it.','modality'=>'planned','confidence'=>0.95,'source_ids'=>['4']];
$bad=$fact;$bad['source_ids']=['5'];$wrong=$fact;$wrong['source_ids']=['2'];$joke=$fact;$joke['modality']='joke';
$norm=MemoryExtractor::normalize([$fact,$episode,$plan,$bad,$wrong,$joke],$batch['sources']);
ensure(count($norm)===3,'unknown sources, other-author facts and joke-as-fact rejected');
ensure($norm[1]['participants']===['8','7']&&$norm[1]['modality']==='joke','episode retains actual speakers without becoming a personal fact');
$failed=new MemoryWorker($repo,static fn()=>throw new RuntimeException('provider unavailable'),static fn()=>[]);
try{$failed->run('backfill');}catch(RuntimeException){}
ensure((int)$repo->cursors()[0]['cursor_id']===0,'provider failure does not advance historical cursor');
$extract=static fn()=>['entries'=>[$fact,$episode,$plan],'usage'=>['input_tokens'=>100,'output_tokens'=>30],'model'=>'gpt-6-luna'];
$embed=static fn(array $s)=>array_fill(0,count($s),array_fill(0,256,0.1));$worker=new MemoryWorker($repo,$extract,$embed);
$result=$worker->run('backfill');ensure($result['cursor']===4&&$result['usage']['model']==='gpt-6-luna','cheap batch persists measured usage and advances cursor');
ensure(count($repo->entries(20)['entries'])===3&&$worker->run('backfill')['idle'],'historical completion is idempotent');
ensure($worker->run('live')['idle'],'live cursor begins at initial archive ceiling');
$put->execute(['@fixture','-1001',7,'7','text','New memory after initial backfill','2026-11-01 12:00:00',null]);
$live=$repo->batch('live');ensure($live['cursor']===4&&$live['next']===7,'new messages processed independently of historical cursor');
$research=new MemoryResearch($repo,'@fixture','-1001');
$args=['query'=>'','participant_id'=>'7','kind'=>'all','date_from'=>null,'date_to'=>null,'limit'=>16];
$found=$research->search($args,20);ensure(count($found['entries'])===3&&count($found['coverage']['returned_periods'])===2,'broad retrieval covers older and newer periods');
$localized=$research->personal('7',20,'es',new \kirde\KobametalBot\Helpers\LanguageCatalogue([]));
ensure(str_contains($localized,'Entradas seleccionadas')&&str_contains($localized,$found['entries'][0]['entry_key']),'localized personal entries retain deletion IDs');
ensure($found['coverage']['archive_processing']['historical_complete']===true&&!$found['coverage']['selection_complete'],'finished historical ingestion is independent of incomplete ranked selection');
$early=$research->search($args,3);ensure(count($early['entries'])===1,'memory lookup respects current-question cutoff');
$filtered=$research->search(array_replace($args,['date_from'=>'2026-01-01 00:00:00']),20);ensure(count($filtered['entries'])===1&&$filtered['entries'][0]['modality']==='planned','date filters preserve plan modality');
$map=$research->map('7',20,'month');ensure(count($map['periods'])===2,'source-backed monthly maps expose multiple historical periods');
$week=$research->map('7',20,'week');ensure(count($week['periods'])>=2,'weekly maps are available');
$incoming=new IncomingMessage('@fixture',json_encode(['edited_message'=>[
    'message_id'=>1,'from'=>['id'=>7],'chat'=>['id'=>-1001],'text'=>'Edited source','edit_date'=>1770100000
]]));
$edit=$db->prepare('INSERT INTO t_bot_message_edits (id,bot_name,chat_id,message_id,user_id,original_message,edited_message,edit_date) VALUES (?,?,?,?,?,?,?,?)');
$original=$batch['sources'][0]['text'];
$edit->execute([1,'@fixture',-1001,1,7,$original,'intermediate edit','2026-01-01 10:00:00']);
$edit->execute([2,$incoming->botName,-1001,1,7,$original,$incoming->dbMessage,date('Y-m-d H:i:s',1770100000)]);
$edit->execute([3,'@fixture',-1001,1,7,$original,'out of order','2026-01-15 10:00:00']);
$edit->execute([4,'@fixture',-1002,1,7,$original,'wrong chat','2026-12-01 10:00:00']);
$edit->execute([5,'@other',-1001,1,7,$original,'wrong bot','2026-12-01 10:00:00']);
ensure($repo->batch('live')['sources'][0]['text']==='Edited source','overlap uses latest saved edit in its own scope');
$medoo=new \Medoo\Medoo(['type'=>$mysql?'mysql':'sqlite','pdo'=>$db,'prefix'=>'t_']);
$read=$medoo->get('bot_messages',['message'=>MessageArchive::bodyColumn('@fixture'),'user_id'],
    ['bot_name'=>'@fixture','chat_id'=>-1001,'message_id'=>1]);
ensure($read['message']==='Edited source','Medoo reply and summary reads use the same prefixed edit history');
if ($mysql) {
    $db->exec('CREATE TEMPORARY TABLE t_bot_users (bot_name VARCHAR(100),user_id BIGINT,user_first_name TEXT,user_last_name TEXT,user_username TEXT)');
    $tool=new HistoryTools($medoo,'t_','@fixture',-1001,20);
    $context=$tool->execute('get_message_context',['message_id'=>'2','before'=>0,'after'=>0]);
    ensure($context['reply_parents'][0]['text']==='Edited source','MariaDB bounded archive lookup resolves edited parents');
}
ensure($db->query('SELECT message FROM t_bot_messages WHERE message_id=1')->fetchColumn()===$original,'original content preserved for combo checks');
ensure(!(new MemoryRepository($db,'t_','@fixture','-1001'))->valid($norm[0],20),'uncached source validation sees edits');
ensure(count($research->search($args,20)['entries'])===2,'edited source invalidates derived fact at retrieval');
ensure(!str_contains($research->personal('7',20),'vinyl'),'personal lookup cannot surface edited content');
ensure($repo->auditVectors()['invalidated']===1,'audit invalidates vector derived from edited source');
$research->forget('7',7);ensure(count($repo->entries(20)['entries'])===0&&$research->map('7',20,'month')['periods']===[],'forget removes facts/episodes and all derived maps');
ensure((int)$db->query('SELECT COUNT(*) FROM t_bot_memory_vector_deletes')->fetchColumn()===3,'forget enqueues physical vector deletion durably');
$new=MemoryExtractor::normalize([$fact,$episode,$plan],$batch['sources']);$repo->commitBatch('backfill',$repo->batch('backfill'),$new,[]);
ensure(count($repo->entries(20)['entries'])===0,'historical retries cannot resurrect forgotten material');
ensure(count((new MemoryRepository($db,'t_','@fixture','-1002'))->entries(20)['entries'])===0,'memory tenant and chat isolation');
$filter=MemoryVectorIndex::filter('@fixture','-1001',100,'7','episode','2026-01-01','2027-01-01');
ensure(count($filter['must'])===6&&$filter['must'][0]['match']['value']==='@fixture'&&$filter['must'][1]['match']['value']==='-1001','Qdrant mandatory scope plus participant/kind/date filters');
ensure(MemoryVectorIndex::pointId('a','1','x')!==MemoryVectorIndex::pointId('b','1','x'),'deterministic vector IDs cannot collide across tenants');
$definitions=json_decode(json_encode(HistoryTools::definitions()));
$begin=array_values(array_filter($definitions,static fn($d)=>$d->name==='begin_research'))[0];
ensure(is_object($begin->parameters->properties),'zero-argument tool serializes properties as an object for strict Responses schema');
$idleModel=new MemoryModel('unused');$idleModel->embeddingUsage=['total_tokens'=>99];
ensure($idleModel->embeddings([])===[]&&$idleModel->embeddingUsage===[],'empty embedding batches never reuse or bill previous request usage');
ensure((new MemoryModel('unused'))->model()==='gpt-6-luna','background default is inexpensive and independent of foreground model');
ensure(MemoryResearch::broad('Давай сюда все компроматы на меня')&&!MemoryResearch::broad('Привет, как дела?'),'broad research routing does not affect ordinary questions');
// Dynamic research escalation must work even after model-selected begin_research.
$deep=false;$calls=0;$requests=0;$metrics=null;
ResponseToolRunner::run(['input'=>[]],static function(array $r)use(&$requests){$requests++;return $requests<9?['output'=>[['type'=>'function_call','call_id'=>'c'.$requests,'name'=>'begin_research','arguments'=>'{}']]]:['output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>'Finished']]]]];},
 static function()use(&$deep,&$calls){$deep=true;$calls++;return ['ok'=>true];},static function($m)use(&$metrics){$metrics=$m;},static function()use(&$deep){return $deep;});
ensure($calls===8&&$metrics['research']&&$requests===9,'research may exceed ordinary five-round limit without changing ordinary budgets');
// A different batch composition must not regenerate a selectively erased source.
$put->execute(['@fixture','-1001',8,'7','text','Another durable hobby','2026-11-02 12:00:00',null]);
$base=$repo->batch('live');$f=$fact;$f['source_ids']=['8'];$f['title']='New hobby';
$n=MemoryExtractor::normalize([$f],$base['sources']);$repo->commitBatch('live',$base,$n,[]);
ensure(!$repo->forgetEntry('7','everything',20),'invalid memory ID is a safe no-op');
$key=$n[0]['entry_key'];ensure(!$repo->forgetEntry('8',$key,20)&&$repo->forgetEntry('7',$key,20),'selective forgetting requires an actual participant');
$f['source_ids']=['7','8'];$n=MemoryExtractor::normalize([$f],$base['sources']);$repo->commitBatch('live',$repo->batch('live'),$n,[]);
ensure(count($repo->entries(20)['entries'])===0,'selectively suppressed source cannot return under a new entry key');

// Each dispatch reconstructs the worker and reads its failures from SQL.
for ($id=1;$id<=40;$id++) {
    $put->execute(['@fixture','-2000',$id,'7','text','item '.$id,'2026-01-01 01:00:00',$id===40?1:null]);
}
$scope=static fn()=>new MemoryRepository($db,'t_','@fixture','-2000');
$sizes=[];
$poison=static function(array $sources)use(&$sizes):array {
    $sizes[]=count($sources);
    if (count($sources)>1) {
        return ['entries'=>MemoryModel::decodeExtraction(['status'=>'incomplete','incomplete_details'=>['reason'=>'max_output_tokens'],
            'usage'=>['input_tokens'=>23,'output_tokens'=>7]])];
    }
    return ['entries'=>MemoryModel::decodeExtraction(['output'=>[['content'=>[['type'=>'output_text','text'=>'{"entries":[']]]]])];
};
$runBad=static fn()=>(new MemoryWorker($scope(),$poison,$embed))->run('backfill');
for ($attempt=1;$attempt<=4;$attempt++) {
    $bad=$runBad();
    ensure($bad['status']==='retry' && $bad['attempts']===$attempt && $bad['cursor']===0,'parse retry '.$attempt.' holds the cursor');
}
$before=$scope()->cursors();
$usage=array_column($before,null,'lane')['backfill'];
ensure((int)$usage['input_tokens']===69 && (int)$usage['output_tokens']===21,'failed extractions count reported token usage');
$unavailable=static fn()=>['entries'=>MemoryModel::decodeExtraction(['status'=>'failed','error'=>['code'=>429]])];
$failedRequests=0;
foreach ([
    new MemoryWorker($scope(),$unavailable,$embed),
    new MemoryWorker($scope(),static fn()=>['entries'=>MemoryModel::decodeExtraction(['output'=>[]])],$embed),
    new MemoryWorker($scope(),static fn()=>throw new JsonException('bad HTTP response'),$embed),
    new MemoryWorker($scope(),$extract,static fn()=>throw new RuntimeException('embedding unavailable')),
] as $failure) {
    try { $failure->run('backfill'); } catch (RuntimeException|JsonException) { $failedRequests++; }
}
ensure($failedRequests===4 && $scope()->cursors()===$before,'provider and embedding errors cannot consume a parse attempt or advance the cursor');
$skip=$runBad();
ensure($sizes===[40,25,5,1,1] && $skip['status']==='skipped' && $skip['cursor']===1,'only the isolated malformed source is skipped after bounded retries');
$skipped=$db->query('SELECT * FROM t_bot_memory_skipped')->fetchAll(PDO::FETCH_ASSOC);
ensure(count($skipped)===1 && $skipped[0]['bot_name']==='@fixture' && (string)$skipped[0]['chat_id']==='-2000'
    && $skipped[0]['lane']==='backfill' && (int)$skipped[0]['message_id']===1 && (int)$skipped[0]['attempts']===5,
    'quarantine contains scoped metadata for the exact failed source');
$resumed=$scope()->batch('backfill');
ensure(count($resumed['sources'])===39 && !in_array('1',array_column($resumed['sources'],'message_id'),true),
    'skipped source cannot re-enter through overlap or reply-parent context');
$empty=static fn()=>['entries'=>MemoryModel::decodeExtraction(['output'=>[['content'=>[['type'=>'output_text','text'=>'{"entries":[]}']]]]])];
$ok=new MemoryWorker($scope(),$empty,$embed);
ensure($ok->run('backfill')['cursor']===40 && $ok->run('live')['idle'],'subsequent batch advances normally with separate live cursor');
$coverage=(new MemoryResearch($scope(),'@fixture','-2000'))->archiveProcessing();
ensure(!$coverage['historical_complete'] && $coverage['status']==='historical_with_gaps','quarantine remains visible in reported coverage');

$put->execute(['@fixture','-2000',41,'7','text','old body','2026-01-02 01:00:00',2]);
$edit->execute([6,'@fixture',-2000,2,7,'item 2','parent correction','2026-01-02 01:00:00']);
$edit->execute([7,'@fixture',-2000,41,7,'old body','new body','2026-01-02 01:01:00']);
$sources=array_column($scope()->batch('live')['sources'],'text','message_id');
ensure($sources['41']==='new body' && $sources['2']==='parent correction','new extraction and distant reply parent use the current text');
$badLive=new MemoryWorker($scope(),$poison,$embed);
ensure($badLive->run('live')['attempts']===1 && $ok->run('live')['cursor']===41,'fresh lane retries independently then recovers');
$put->execute(['@fixture','-2000',42,'7','text','next item','2026-01-02 01:00:00',null]);
ensure($badLive->run('live')['attempts']===1,'successful extraction clears the per-position retry state');
// A slow moderation check may archive an earlier Telegram message after a later one.
$late = new MemoryRepository($db, 't_', '@fixture', '-3000');
$put->execute(['@fixture','-3000',9,'7','text','initial message','2026-01-02 01:00:00',null]);
$late->initialize();
$put->execute(['@fixture','-3000',11,'7','text','later message','2026-01-02 01:00:02',null]);
$extractLate = static function (array $sources) use ($fact): array {
    $items = [];
    foreach ($sources as $source) {
        $items[] = ['source_ids'=>[$source['message_id']]] + $fact;
    }
    return ['entries'=>$items];
};
$lateWorker = new MemoryWorker($late, $extractLate, $embed);
ensure($lateWorker->run('live')['cursor']===11, 'first arrival advances the Telegram high water mark');
$put->execute(['@fixture','-3000',10,'7','text','late source','2026-01-02 01:00:01',null]);
$stale = $late->batch('live');
ensure($stale['fresh_ids']===['10'] && $stale['next']===11, 'late source is fresh independently of overlap');
ensure($lateWorker->run('live')['usage']['entries']===1 && $lateWorker->run('live')['idle'], 'late source is extracted exactly once');
ensure(count($late->entries(20)['entries'])===2 && $late->batch('backfill')['fresh_ids']===['9'], 'live and historical snapshots do not overlap');
try {
    $late->commitBatch('live', $stale, [], []);
    throw new RuntimeException('stale insertion cursor committed');
} catch (RuntimeException $error) {
    ensure($error->getMessage()==='Cursor changed', 'insertion position prevents stale replay');
}
$put->execute(['@fixture','-3000',8,'7','text','late malformed source','2026-01-02 01:00:00',null]);
$lateBad = new MemoryWorker($late, $poison, $embed);
for ($attempt=0; $attempt<5; $attempt++) $result = $lateBad->run('live');
ensure($result['status']==='skipped' && $lateWorker->run('live')['idle']
    && (int)$db->query("SELECT message_id FROM t_bot_memory_skipped WHERE chat_id=-3000")->fetchColumn()===8,
    'quarantine records the late ID without rewinding the Telegram position');
echo 'layered_memory_checks='.$count." passed\n";
