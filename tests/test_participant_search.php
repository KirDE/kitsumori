<?php
declare(strict_types=1);
require_once __DIR__.'/../Helpers/HistoryTools.php';
use kirde\KobametalBot\Helpers\{HistoryTools,ParticipantNameMatcher};
function expect(bool $ok,string $name):void{if(!$ok)throw new RuntimeException($name);echo "PASS $name\n";}
$pdo=new PDO('sqlite::memory:',options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE bot_messages(bot_name TEXT,chat_id TEXT,message_id INTEGER,user_id TEXT)');
$pdo->exec('CREATE TABLE bot_users(bot_name TEXT,user_id TEXT,user_username TEXT,user_first_name TEXT,user_last_name TEXT)');
$u=$pdo->prepare('INSERT INTO bot_users VALUES(?,?,?,?,?)');
// Fictional fixture identities reproduce mixed-script/digit shape, never live IDs.
foreach([['bot','1','el4ikt0p41k','Эль4ukТоп4uk',''],['bot','2','elya_fixture','Эля пример',''],['bot','3','el4ik_secret','Эль4ukСекрет',''],['other','1','el4ik_other','Эльчик другой бот',''],['bot','4','el4ik_future','Эльчик будущее','']] as $r)$u->execute($r);
$pdo->exec("INSERT INTO bot_messages VALUES('bot','chat',1,'1'),('bot','chat',2,'2'),('bot','otherchat',3,'3'),('other','chat',4,'1'),('bot','chat',50,'4')");
$db=new class($pdo){public array $queries=[];function __construct(private PDO $p){}function query($sql,$a){$this->queries[]=$sql;if(!str_starts_with($sql,'SET STATEMENT max_statement_time=4 FOR SELECT '))throw new RuntimeException('read only');$q=$this->p->prepare(substr($sql,strlen('SET STATEMENT max_statement_time=4 FOR ')));$q->execute($a);return $q;}};
$t=new HistoryTools($db,'','bot','chat',50);
$search=fn($q,$cursor=null,$limit=8)=>$t->execute('search_participants',['query'=>$q,'cursor'=>$cursor,'limit'=>$limit]);
foreach(['Эльчик','Эльчиктопчик','Эльчикпопчик','elchiktopchik','el4ikt0p41k','Эль4uk'] as $q){$r=$search($q);expect(($r['participants'][0]['user_id']??null)==='1',"mixed-script or typo lookup: $q");expect(count($r['participants'])===1,'no cross-chat/bot/future leakage');}
$r=$search('Эля');expect(array_column($r['participants'],'user_id')===['2','1'],'exact name plus separate weak nickname candidate');
expect($r['participants'][1]['match']['score']===25&&str_contains($r['participants'][1]['match']['basis'],'not_a_confirmed'),'diminutive is not asserted as fact');
expect($r['participants'][0]['seen_message_id']==='2'&&$r['complete'],'stable activity evidence and complete small window');
expect($search('Эля',null,1)['candidates_truncated']&&!$search('Эля',null,1)['complete'],'top-k is not exhaustive');
expect($search('not_a_name')['participants']===[],'true small-window miss');
expect($search('Эльчик','1')['participants']===[],'cursor cannot repeat newer authors');
$bad=0;foreach([['query'=>'x','cursor'=>null,'limit'=>8],['query'=>'Эля','cursor'=>null,'limit'=>8,'chat_id'=>'other'],['query'=>'Эля','cursor'=>'1 OR 1=1','limit'=>8]] as $a){try{$t->execute('search_participants',$a);}catch(InvalidArgumentException){$bad++;}}expect($bad===3,'argument and scope validation');
expect(!preg_grep('/JOIN|EXISTS|DISTINCT/i',$db->queries),'candidate-first SQL avoids unindexed joins/global existence');
$pdo->beginTransaction();$m=$pdo->prepare("INSERT INTO bot_messages VALUES('bot','chat',?,'2')");for($i=100;$i<=10100;$i++)$m->execute([$i]);$pdo->commit();
$large=new HistoryTools($db,'','bot','chat',20000);
$r=$large->execute('search_participants',['query'=>'Эльчик','cursor'=>null,'limit'=>8]);expect($r['participants']===[]&&$r['has_more']&&!$r['complete'],'empty bounded page preserves older-author continuation');
$r=$large->execute('search_participants',['query'=>'Эльчик','cursor'=>$r['next_cursor'],'limit'=>8]);expect(in_array('1',array_column($r['participants'],'user_id'),true)&&!$r['complete'],'next page finds quiet author without claiming whole-search completeness');
expect(ParticipantNameMatcher::match('Эльчиктопчик',['user_first_name'=>'Совсем другой'])===null,'unrelated names excluded');
expect(str_contains(HistoryTools::instructions(),'даже если найден один точный профиль'),'single exact result does not skip candidate search');
expect(ParticipantNameMatcher::match('Эльчик',['user_first_name'=>'12345'])===null,'numeric display names do not crash normalization');
expect(ParticipantNameMatcher::keys('123')===['123','i2z'],'numeric normalization keys remain strings');
echo "PARTICIPANT_SEARCH_OK\n";
