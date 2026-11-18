<?php
declare(strict_types=1);
require __DIR__.'/../vendor/autoload.php';
use kirde\KobametalBot\Helpers\{HistoryTools,ResponseToolRunner};
function ensure(bool $ok,string $label):void {if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
$pdo=new PDO('sqlite::memory:',options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE t_bot_messages(bot_name TEXT,chat_id TEXT,message_id INTEGER,user_id TEXT,type TEXT,message TEXT,date TEXT,reply_to_message_id INTEGER)');
$pdo->exec('CREATE TABLE t_bot_users(bot_name TEXT,user_id TEXT,user_username TEXT,user_first_name TEXT,user_last_name TEXT)');
$pdo->exec('CREATE TABLE t_bot_ai_dialogs(bot_name TEXT,chat_id TEXT,message_id INTEGER,user_id TEXT,role TEXT,content TEXT,created_at TEXT,reply_to_message_id INTEGER)');
$put=$pdo->prepare('INSERT INTO t_bot_messages VALUES(?,?,?,?,?,?,?,NULL)');
for($i=1;$i<=11000;$i++)$put->execute(['@fixture','-1001',$i,'7','text','unrelated','2026-01-01 00:00:00']);
$put->execute(['@fixture','-1001',7005,'7','text','Waiting for reunion day 106','2026-11-12 23:48:15']);
$put->execute(['@fixture','-1001',7100,'8','photo',json_encode(['_format'=>'telegram_message_v1','text'=>'грущу без певицы день 107','file_id'=>'fixture']),'2026-11-13 12:00:00']);
foreach([['@other','-1001',11001],['@fixture','-1002',11002],['@fixture','-1001',12001]] as [$b,$c,$id])$put->execute([$b,$c,$id,'7','text','Waiting for reunion day 999','2026-11-18 00:00:00']);
$db=new class($pdo){public function __construct(private PDO $p){}public function query(string $sql,array $args):PDOStatement{$q=$this->p->prepare(str_replace('SET STATEMENT max_statement_time=4 FOR ','',$sql));$q->execute($args);return $q;}};
$tools=new HistoryTools($db,'t_','@fixture','-1001',12000);
foreach(['сколько мы грустим без певицы?', 'Сколько дней ждём?', 'How long are we waiting?'] as $q)ensure(HistoryTools::dayCounterQuestion($q),'duration intent '.$q);
foreach(['Привет','Сколько входов в чат?','Сколько картинок?','Сколько раз я написал джо джо сегодня?','How many messages today?'] as $q)ensure(!HistoryTools::dayCounterQuestion($q),'ordinary intent '.$q);
$tools->configureQuestion('сколько мы грустим без певицы?');ensure($tools->researchMode()&&$tools->requiredResearchTool()==='find_day_counters','counter request cannot finalize before focused source lookup');
$r=$tools->execute('find_day_counters',['query'=>'reunion','author_id'=>null,'cursor'=>null]);
ensure(array_column($r['counters'],'message_id')===['7005']&&$r['counters'][0]['counter_days']===106,'source beyond four thousand recent messages found without chat/bot/future leakage');
ensure(!$r['has_more']&&$tools->requiredResearchTool()===null,'specialized lookup releases final gate without irrelevant overview calls');
$r=$tools->execute('find_day_counters',['query'=>'певиц','author_id'=>null,'cursor'=>null]);ensure($r['counters'][0]['counter_days']===107,'caption counter decoded');
$r=$tools->execute('find_day_counters',['query'=>'певиц','author_id'=>'7','cursor'=>null]);ensure(!$r['counters'],'author filter is preserved');
$small=new HistoryTools($db,'t_','@fixture','-1001',12000,1000);
$r=$small->execute('find_day_counters',['query'=>'reunion','author_id'=>null,'cursor'=>null]);ensure(!$r['counters']&&$r['has_more'],'empty bounded page is not absence');
$pages=0;do{$r=$small->execute('find_day_counters',['query'=>'reunion','author_id'=>null,'cursor'=>$r['next_cursor']]);$pages++;}while(!$r['counters']&&$r['has_more']);ensure($r['counters'][0]['message_id']==='7005'&&$pages>=3,'counter pagination traverses older windows');
echo "day_counter_tools passed\n";
