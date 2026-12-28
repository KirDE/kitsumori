<?php
declare(strict_types=1);
require __DIR__.'/../vendor/autoload.php';
use kirde\KobametalBot\Helpers\{HistoryTools,StringsHelper};
function ensure(bool $ok,string $label):void {if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
$pdo=new PDO('sqlite::memory:',options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE t_bot_messages(bot_name TEXT,chat_id TEXT,message_id INTEGER,user_id TEXT,type TEXT,message TEXT,date TEXT,reply_to_message_id INTEGER)');
require_once __DIR__.'/../tests/fixtures/message_edits.php';
createMessageEditsFixture($pdo,'t_');
$pdo->exec('CREATE TABLE t_bot_users(bot_name TEXT,user_id TEXT,user_username TEXT,user_first_name TEXT,user_last_name TEXT)');
$pdo->exec('CREATE TABLE t_bot_ai_dialogs(bot_name TEXT,chat_id TEXT,message_id INTEGER,user_id TEXT,role TEXT,content TEXT,created_at TEXT,reply_to_message_id INTEGER)');
$pdo->exec("INSERT INTO t_bot_users VALUES('@fixture','7','target','Target',''),('@fixture','55','actor','Inviter','')");
$user=['id'=>7,'first_name'=>'Target','username'=>'target'];$other=['id'=>8,'first_name'=>'Second'];
$put=$pdo->prepare('INSERT INTO t_bot_messages VALUES(?,?,?,?,?,?,?,NULL)');
foreach([
 ['@fixture','-1001',1,'7',null,''],
 ['@fixture','-1001',2,'7','text',json_encode([$user])],
 ['@fixture','-1001',3,'7','text','I was here before'],
 ['@fixture','-1001',30,'55','new_chat_members',json_encode([$user,$other])],
 ['@fixture','-1001',40,'55','left_chat_member',json_encode($user)],
 ['@fixture','-1001',50,'7','new_chat_member',json_encode($user)],
 ['@other','-1001',4,'7','new_chat_members',json_encode([$user])],
 ['@fixture','-1002',5,'7','new_chat_members',json_encode([$user])],
 ['@fixture','-1001',100,'7','new_chat_members',json_encode([$user])],
] as [$b,$c,$id,$u,$t,$m])$put->execute([$b,$c,$id,$u,$t,$m,'2026-01-01 12:00:00']);
$db=new class($pdo){public array $queries=[];public function __construct(private PDO $p){}public function query(string $sql,array $args):PDOStatement{$this->queries[]=$sql;$q=$this->p->prepare(str_replace('SET STATEMENT max_statement_time=4 FOR ','',$sql));$q->execute($args);return $q;}};
$t=new HistoryTools($db,'t_','@fixture','-1001',100);
$a=['participant_id'=>'7','order'=>'asc','cursor'=>null,'limit'=>1];
$r=$t->execute('get_membership_history',$a);
ensure(array_column($r['events'],'message_id')===['30']&&$r['has_more'],'first stored join uses subject identity, not inviter author; chat/bot/question cutoff enforced');
ensure($r['events'][0]['author']['user_id']==='55'&&array_column($r['events'][0]['event']['subjects'],'user_id')===['7','8'],'actor and multiple joined subjects remain distinct');
$left=$t->execute('get_membership_history',array_replace($a,['cursor'=>$r['next_cursor']]));
ensure($left['events'][0]['event']['kind']==='member_left','leave is not misclassified as joining');
$again=$t->execute('get_membership_history',array_replace($a,['cursor'=>$left['next_cursor']]));
ensure($again['events'][0]['message_id']==='50'&&!$again['has_more'],'legacy singular join and rejoin retained without first-ever claim');
$context=$t->execute('get_message_context',['message_id'=>'30','before'=>0,'after'=>0]);
ensure($context['message']['type']==='new_chat_members'&&$context['message']['event']['kind']==='members_joined'&&str_contains($context['message']['text'],'Telegram service event: members_joined'),'context exposes typed structured service event and readable meaning');
$overview=$t->execute('participant_overview',['participant_id'=>'7']);
ensure($overview['membership']['events'][0]['message_id']==='30'&&$overview['overview']['first_id']==1,'author chronology is separate from membership chronology');
ensure(StringsHelper::membershipEvent(json_encode([$user]),'text')===null&&StringsHelper::membershipEvent('',null)===null,'user-authored JSON and unknown empty rows are never inferred to be service events');
ensure(StringsHelper::membershipEvent('{bad','new_chat_members')===null&&StringsHelper::membershipEvent('[{"id":-1}]','new_chat_members')===null,'malformed and invalid identity service payloads do not invent evidence');
ensure(str_contains(StringsHelper::getPlainMessageText(json_encode($user),'left_chat_member'),'member_left'),'all shared plain-text consumers can distinguish service events');
for($id=101;$id<=1200;$id++)$put->execute(['@fixture','-1001',$id,'55','text','ordinary','2026-01-02 00:00:00']);
$put->execute(['@fixture','-1001',1300,'55','new_chat_members',json_encode([['id'=>9,'first_name'=>'Late member']]),'2026-01-03 00:00:00']);
$late=new HistoryTools($db,'t_','@fixture','-1001',1400);
$first=$late->execute('get_membership_history',['participant_id'=>'9','order'=>'asc','cursor'=>null,'limit'=>5]);
ensure($first['events']===[]&&$first['has_more']&&$first['candidates_scanned']===1000,'membership filtering occurs only AFTER a bounded indexed raw window');
$last=$late->execute('get_membership_history',['participant_id'=>'9','order'=>'asc','cursor'=>$first['next_cursor'],'limit'=>5]);
ensure(array_column($last['events'],'message_id')===['1300']&&!$last['has_more'],'empty service page cursor continues to later actual membership evidence');
ensure(!array_filter($db->queries,static fn($q)=>str_contains($q,'m.type IN')),'no unindexed service-type predicate before the SQL limit');
echo "membership_history passed\n";
