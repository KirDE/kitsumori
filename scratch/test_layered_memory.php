<?php
declare(strict_types=1);
require __DIR__.'/../vendor/autoload.php';
use kirde\KobametalBot\Helpers\{MemoryExtractor,MemoryRepository,MemoryWorker,MemoryResearch,MemoryVectorIndex,MemoryModel,HistoryTools,ResponseToolRunner};
$count=0;
function ensure(bool $ok,string $label):void {global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo "PASS $label\n";}
$mysql=getenv('TEST_MEMORY_MYSQL')==='1';
if($mysql){$platform=require getenv('BOT_PLATFORM_CONFIG_FILE');$c=$platform['shared'];$db=new PDO('mysql:host=localhost;port='.(int)($c['dbPort']??3306).';dbname=ingress_missions;charset=utf8mb4',$c['dbUser'],$c['dbPass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);}
else $db=new PDO('sqlite::memory:',options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec(($mysql?'CREATE TEMPORARY TABLE':'CREATE TABLE').' t_bot_messages (bot_name TEXT,chat_id TEXT,message_id INTEGER,user_id TEXT,type TEXT,message TEXT,date TEXT,reply_to_message_id INTEGER)');
$sql=file_get_contents(__DIR__.'/../migrations/024_layered_memory.sql');$sql=str_replace('{{prefix}}','t_',$sql);
if(!$mysql){
$sql=preg_replace('/BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY/','INTEGER PRIMARY KEY AUTOINCREMENT',$sql);
$sql=preg_replace('/,\s*UNIQUE KEY memory_identity \(bot_name,chat_id,entry_key\),\s*KEY memory_scope \(bot_name,chat_id,active,kind,source_max_id\),\s*KEY memory_subject \(bot_name,chat_id,subject_user_id,active\)/',', UNIQUE (bot_name,chat_id,entry_key)',$sql);
$sql=preg_replace('/\) ENGINE=InnoDB[^;]+;/s',');',$sql);
}else $sql=str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',$sql);
$db->exec($sql);
$put=$db->prepare('INSERT INTO t_bot_messages VALUES (?,?,?,?,?,?,?,?)');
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
ensure($found['coverage']['archive_processing']['historical_complete']===true&&!$found['coverage']['selection_complete'],'finished historical ingestion is independent of incomplete ranked selection');
$early=$research->search($args,3);ensure(count($early['entries'])===1,'memory lookup respects current-question cutoff');
$filtered=$research->search(array_replace($args,['date_from'=>'2026-01-01 00:00:00']),20);ensure(count($filtered['entries'])===1&&$filtered['entries'][0]['modality']==='planned','date filters preserve plan modality');
$map=$research->map('7',20,'month');ensure(count($map['periods'])===2,'source-backed monthly maps expose multiple historical periods');
$week=$research->map('7',20,'week');ensure(count($week['periods'])>=2,'weekly maps are available');
$db->exec("UPDATE t_bot_messages SET message='Edited source' WHERE bot_name='@fixture' AND chat_id='-1001' AND message_id=1");
ensure(count($research->search($args,20)['entries'])===2,'edited source invalidates derived fact at retrieval');
$research->forget('7',7);ensure(count($repo->entries(20)['entries'])===0&&$research->map('7',20,'month')['periods']===[],'forget removes facts/episodes and all derived maps');
ensure((int)$db->query('SELECT COUNT(*) FROM t_bot_memory_vector_deletes')->fetchColumn()===3,'forget enqueues physical vector deletion durably');
$new=MemoryExtractor::normalize([$fact,$episode,$plan],$batch['sources']);$repo->commitBatch('backfill',4,4,$new,[]);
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
ResponseToolRunner::run(['input'=>[]],static function(array $r)use(&$requests){$requests++;return $requests<9?['output'=>[['type'=>'function_call','call_id'=>'c'.$requests,'name'=>'begin_research','arguments'=>'{}']]]:['output'=>[]];},
 static function()use(&$deep,&$calls){$deep=true;$calls++;return ['ok'=>true];},static function($m)use(&$metrics){$metrics=$m;},static function()use(&$deep){return $deep;});
ensure($calls===8&&$metrics['research']&&$requests===9,'research may exceed ordinary five-round limit without changing ordinary budgets');
// A different batch composition must not regenerate a selectively erased source.
$put->execute(['@fixture','-1001',8,'7','text','Another durable hobby','2026-11-02 12:00:00',null]);
$base=$repo->batch('live');$f=$fact;$f['source_ids']=['8'];$f['title']='New hobby';
$n=MemoryExtractor::normalize([$f],$base['sources']);$repo->commitBatch('live',4,8,$n,[]);
$key=$n[0]['entry_key'];ensure(!$repo->forgetEntry('8',$key,20)&&$repo->forgetEntry('7',$key,20),'selective forgetting requires an actual participant');
$f['source_ids']=['7','8'];$n=MemoryExtractor::normalize([$f],$base['sources']);$repo->commitBatch('live',8,8,$n,[]);
ensure(count($repo->entries(20)['entries'])===0,'selectively suppressed source cannot return under a new entry key');
echo 'layered_memory_checks='.$count." passed\n";
