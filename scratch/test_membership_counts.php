<?php
declare(strict_types=1);
require __DIR__.'/../vendor/autoload.php';
use kirde\KobametalBot\Helpers\{HistoryTools,ResponseToolRunner};
function ensure(bool $ok,string $label):void {if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
$p=new PDO('sqlite::memory:',options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$p->sqliteCreateFunction('LOWER',static fn(?string $s)=>mb_strtolower($s??''));
$p->exec('CREATE TABLE t_bot_messages(bot_name TEXT,chat_id TEXT,message_id INTEGER,user_id TEXT,type TEXT,message TEXT,date TEXT,reply_to_message_id INTEGER)');
require_once __DIR__.'/../tests/fixtures/message_edits.php';
createMessageEditsFixture($p,'t_');
$p->exec('CREATE TABLE t_bot_users(bot_name TEXT,user_id TEXT,user_username TEXT,user_first_name TEXT,user_last_name TEXT)');
$p->exec('CREATE TABLE t_bot_ai_dialogs(bot_name TEXT,chat_id TEXT,message_id INTEGER,user_id TEXT,role TEXT,content TEXT,created_at TEXT,reply_to_message_id INTEGER)');
$p->exec("INSERT INTO t_bot_users VALUES('@fixture','7','fablelyandia','別名',''),('@fixture','55','inviter','Inviter',''),('@fixture','8','different','Different',''),('@fixture','99','fablelandia','Private','')");
$put=$p->prepare('INSERT INTO t_bot_messages VALUES(?,?,?,?,?,?,?,NULL)');$u=['id'=>7,'first_name'=>'Historical name'];
foreach([
 ['@fixture','-1001',1,'8','text','another author'],
 ['@fixture','-1001',2,'7','text','ordinary'],
 ['@fixture','-1001',3,'55','new_chat_members',json_encode([$u])],
 ['@fixture','-1001',9,'55','left_chat_member',json_encode($u)],
 ['@fixture','-1001',12,'55','new_chat_members',json_encode([$u,['id'=>8],$u])],
 ['@fixture','-1001',12,'55','new_chat_members',json_encode([$u,['id'=>8],$u])], // duplicated stored source, not another entry
 ['@fixture','-1001',13,'7','new_chat_member',json_encode($u)],
 ['@fixture','-1001',16,'7',null,''],
 ['@fixture','-1001',17,'7','text',json_encode([$u])],
 ['@fixture','-1001',200000,'7','new_chat_members',json_encode([$u])],
 ['@fixture','-1002',14,'99','new_chat_members',json_encode([$u])],
 ['@other','-1001',15,'7','new_chat_members',json_encode([$u])],
] as [$b,$c,$id,$author,$type,$text])$put->execute([$b,$c,$id,$author,$type,$text,'2026-01-01 00:00:00']);
for($id=100;$id<10150;$id++)$put->execute(['@fixture','-1001',$id,'7','text','ordinary payload','2026-01-02 00:00:00']);
$db=new class($p){public array $queries=[];public function __construct(private PDO $p){}public function query($sql,$a){$this->queries[]=$sql;$q=$this->p->prepare(str_replace('SET STATEMENT max_statement_time=4 FOR ','',$sql));$q->execute($a);return $q;}};
$t=new HistoryTools($db,'t_','@fixture','-1001',150000);$t->configureQuestion('Сколько раз фаблеляндия входила в чат?');
$r=$t->execute('resolve_participant',['query'=>'фаблеляндия']);
ensure(count($r['participants'])===1&&$r['participants'][0]['user_id']==='7'&&str_contains($r['identity_basis'],'hypothesis'),'Cyrillic nickname resolves through a current Latin username, not unrelated/private profiles');
ensure($t->researchMode()&&$t->requiredResearchTool()==='count_membership_events','shared membership-count intent requires the event counter after unique identity resolution');
$c=$t->execute('count_membership_events',['participant_id'=>'7']);
ensure($c['complete']&&$c['join_count']===3&&$c['leave_count']===1,'exact joins/leaves across multiple metadata pages, inviter not subject, multi-member duplicates once');
ensure($c['legacy_rows_without_type']===1&&array_column($c['examples'],'message_id')===['3','9','12','13'],'ordinary/unknown records and bot/chat/future sources are not counted as joins');
ensure($t->requiredResearchTool()===null,'verified count supplies direct event evidence without unrelated history/context gates');
ensure(!array_filter($db->queries,static fn($q)=>str_contains($q,'m.type IN')||preg_match('/SELECT m\.message_id,m\.type,m\.message/',$q)),'compact metadata precedes payload hydration, no global unindexed type/text filter');
$small=new HistoryTools($db,'t_','@fixture','-1001',150000,membershipScanLimit:4);$partial=$small->execute('count_membership_events',['participant_id'=>'7']);
ensure(!$partial['complete']&&$partial['join_count']===null&&$partial['join_count_lower_bound']===1&&$partial['incomplete_reason']==='scan_limit','bounded incomplete scan returns only honest lower bounds, never a false exact total');
$put->execute(['@fixture','-1001',20,'8','new_chat_members','invalid JSON','2026-01-01 00:00:00']);
$bad=$t->execute('count_membership_events',['participant_id'=>'7']);ensure(!$bad['complete']&&$bad['incomplete_reason']==='unreadable_service_payload','unreadable service metadata cannot certify an exact count');
$p->exec("INSERT INTO t_bot_users VALUES('@fixture','8','fablelandia','Different','')");
$ambiguous=(new HistoryTools($db,'t_','@fixture','-1001',150000))->execute('resolve_participant',['query'=>'фаблеляндия']);
ensure(count($ambiguous['participants'])===2,'transliteration collisions remain separate candidates, never silently merged');
foreach(['How many times did this person join the chat?','Сколько входов в группу?','Сколько раз вышла из чата?'] as $q)ensure(HistoryTools::membershipCountQuestion($q),'membership intent: '.$q);
foreach(['Сколько раз я написал слово чат?','Сколько раз была в Турции?','Привет'] as $q)ensure(!HistoryTools::membershipCountQuestion($q),'unrelated request not routed to membership: '.$q);
echo "membership_counts passed\n";
