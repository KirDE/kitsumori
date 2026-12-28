<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\SharedTableMerger;
$n=0;function check(bool $b,string $s):void{global $n;if(!$b)throw new RuntimeException($s);$n++;}
$db=new PDO('sqlite::memory:');$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
foreach(['common_','old_a_','old_b_'] as $p){
 $db->exec('CREATE TABLE '.$p.'bot_users (id INTEGER PRIMARY KEY AUTOINCREMENT,bot_name TEXT,user_id INTEGER,user_first_name TEXT)');
 $db->exec('CREATE TABLE '.$p.'bot_messages (id INTEGER PRIMARY KEY AUTOINCREMENT,bot_name TEXT,chat_id INTEGER,message_id INTEGER,message TEXT,UNIQUE(bot_name,chat_id,message_id))');
 $db->exec('CREATE TABLE '.$p.'bot_settings (id INTEGER PRIMARY KEY AUTOINCREMENT,bot_name TEXT,user_id INTEGER,setting TEXT,value TEXT)');
 $db->exec('CREATE TABLE '.$p.'bot_token_ledger (id INTEGER PRIMARY KEY AUTOINCREMENT,bot_name TEXT,idem_key TEXT UNIQUE,amount_milli INTEGER,meta TEXT)');
 $db->exec('CREATE TABLE '.$p.'bot_alerts (id INTEGER PRIMARY KEY AUTOINCREMENT,'.($p==='common_'?'bot_name TEXT,':'').'bot_user_id INTEGER,guid TEXT,alert TEXT)');
}
$db->exec("INSERT INTO common_bot_users VALUES(1,'@Original',1,'Primary'),(2,'@A',10,'stale');INSERT INTO common_bot_messages VALUES(1,'@Original',5,1,'keep'),(2,'@A',5,1,'stale');INSERT INTO common_bot_settings VALUES(1,'@A',10,'mode','old'),(2,'@A',10,'mode','old');");
$db->exec("INSERT INTO old_a_bot_users VALUES(1,'@A',10,'current'),(2,'@A',20,'new');INSERT INTO old_b_bot_users VALUES(1,'@B',10,'other');");
$db->exec("INSERT INTO old_a_bot_messages VALUES(1,'@A',5,1,'current'),(2,'@A',5,2,'new');INSERT INTO old_b_bot_messages VALUES(1,'@B',5,1,'other');INSERT INTO old_a_bot_settings VALUES(1,'@A',10,'mode','new');");
$db->exec("INSERT INTO common_bot_token_ledger VALUES(1,'@A','event-a',500,'stable');INSERT INTO old_a_bot_token_ledger VALUES(1,'@A','event-a',500,'stable');INSERT INTO old_b_bot_token_ledger VALUES(1,'@B','event-b',100,'other');");
$db->exec("INSERT INTO old_a_bot_alerts VALUES(1,2,'guid','notice');INSERT INTO old_b_bot_alerts VALUES(1,1,'guid','notice');");
$m=new SharedTableMerger($db);$sources=[['prefix'=>'old_a_','bot_name'=>'@A'],['prefix'=>'old_b_','bot_name'=>'@B']];$tables=['bot_messages','bot_users','bot_settings','bot_token_ledger','bot_alerts'];
$r=$m->merge('common_',$sources,$tables);
check($db->query('SELECT COUNT(*) FROM common_bot_messages')->fetchColumn()==4,'union without duplicated original messages');
check($db->query("SELECT message FROM common_bot_messages WHERE bot_name='@A' AND message_id=1")->fetchColumn()==='current','current namespace is authoritative for overlap');
check($db->query("SELECT message FROM common_bot_messages WHERE bot_name='@Original'")->fetchColumn()==='keep','other histories unchanged');
check($db->query("SELECT COUNT(*) FROM common_bot_messages WHERE chat_id=5 AND message_id=1")->fetchColumn()==3,'same Telegram IDs separated by bot_name');
check($db->query("SELECT id FROM common_bot_users WHERE bot_name='@A' AND user_id=10")->fetchColumn()==2,'existing base auto ID retained');
check($db->query("SELECT COUNT(*) FROM common_bot_users")->fetchColumn()==4,'source auto ID collisions remapped');
check($db->query("SELECT COUNT(*) FROM common_bot_settings WHERE value='new'")->fetchColumn()==2,'legacy duplicate settings retained and synchronized');
check($db->query('SELECT SUM(amount_milli) FROM common_bot_token_ledger')->fetchColumn()==600,'ledger idempotency prevents double credit');
foreach($db->query('SELECT a.bot_name,u.bot_name AS owner FROM common_bot_alerts a JOIN common_bot_users u ON a.bot_user_id=u.id')->fetchAll(PDO::FETCH_ASSOC) as $row)check($row['bot_name']===$row['owner'],'dependent user IDs remapped');
$r2=$m->merge('common_',$sources,$tables);check($db->query('SELECT COUNT(*) FROM common_bot_messages')->fetchColumn()==4,'repeated merge is idempotent');
$db->exec("UPDATE old_b_bot_token_ledger SET amount_milli=999;UPDATE old_b_bot_users SET user_first_name='must rollback'");$rejected=false;
try{$m->merge('common_',$sources,$tables);}catch(RuntimeException){$rejected=true;}
check($rejected,'conflicting immutable ledger rejected');
check($db->query("SELECT user_first_name FROM common_bot_users WHERE bot_name='@B'")->fetchColumn()==='other','entire import transaction rolls back on conflict');
check($r['old_a_']['bot_messages']['verified']===2,'every source row was verified');
echo 'shared_merger='.$n." passed\n";
$db2=new PDO('sqlite::memory:');
foreach(['c_','s_'] as $prefix){
 $db2->exec('CREATE TABLE '.$prefix.'bot_ai_dialogs (id INTEGER PRIMARY KEY AUTOINCREMENT,bot_name TEXT,chat_id INTEGER,message_id INTEGER,UNIQUE(bot_name,chat_id,message_id))');
 $db2->exec('CREATE TABLE '.$prefix.'bot_ai_conversations (id INTEGER PRIMARY KEY AUTOINCREMENT,bot_name TEXT,chat_id INTEGER,conversation_id INTEGER,summary TEXT,summarized_through_id INTEGER,UNIQUE(bot_name,chat_id,conversation_id))');
}
$db2->exec("INSERT INTO c_bot_ai_dialogs VALUES(100,'@Other',1,1);INSERT INTO s_bot_ai_dialogs VALUES(5,'@A',1,5),(6,'@A',1,6);INSERT INTO s_bot_ai_conversations VALUES(1,'@A',1,1,'kept summary',5)");
(new SharedTableMerger($db2))->merge('c_',[['prefix'=>'s_','bot_name'=>'@A']],['bot_ai_conversations','bot_ai_dialogs']);
check($db2->query('SELECT summarized_through_id FROM c_bot_ai_conversations')->fetchColumn()==101,'AI summary cutoff follows remapped dialog ID');
check($db2->query("SELECT COUNT(*) FROM c_bot_ai_dialogs WHERE bot_name='@A' AND id>(SELECT summarized_through_id FROM c_bot_ai_conversations)")->fetchColumn()==1,'summary boundary includes only previously unsummarized dialog');
echo 'shared_merger_with_relations='.$n." passed\n";
$db3=new PDO('sqlite::memory:');
foreach(['c_','s_'] as $prefix){
 $db3->exec('CREATE TABLE '.$prefix.'bot_messages (id INTEGER PRIMARY KEY AUTOINCREMENT,bot_name TEXT,chat_id INTEGER,message_id INTEGER,UNIQUE(bot_name,chat_id,message_id))');
 $db3->exec('CREATE TABLE '.$prefix.'bot_token_ledger (id INTEGER PRIMARY KEY AUTOINCREMENT,bot_name TEXT,idem_key TEXT UNIQUE,amount_milli INTEGER,reason TEXT,ref_id INTEGER)');
}
$db3->exec("INSERT INTO c_bot_messages VALUES(100,'@Other',1,1);INSERT INTO s_bot_messages VALUES(5,'@A',1,5);INSERT INTO s_bot_token_ledger VALUES(1,'@A','reward',500,'CHAT_REWARD',5),(2,'@A','spend',-100,'AI_CHAT',5)");
$merger=new SharedTableMerger($db3);$merger->merge('c_',[['prefix'=>'s_','bot_name'=>'@A']],['bot_token_ledger','bot_messages']);
check($db3->query("SELECT ref_id FROM c_bot_token_ledger WHERE reason='CHAT_REWARD'")->fetchColumn()==101,'internal reward references follow remapped message IDs');
check($db3->query("SELECT ref_id FROM c_bot_token_ledger WHERE reason='AI_CHAT'")->fetchColumn()==5,'Telegram ref IDs are not mistaken for internal IDs');
$merger->merge('c_',[['prefix'=>'s_','bot_name'=>'@A']],['bot_token_ledger','bot_messages']);
check($db3->query('SELECT SUM(amount_milli) FROM c_bot_token_ledger')->fetchColumn()==400,'reward remapping remains idempotent without double credit');
foreach (['c_','s_'] as $prefix) {
    $db3->exec("CREATE TABLE {$prefix}bot_memory_cursors (bot_name TEXT,chat_id INTEGER,lane TEXT,cursor_id INTEGER,
        row_cursor INTEGER,PRIMARY KEY(bot_name,chat_id,lane))");
}
$db3->exec("INSERT INTO s_bot_messages VALUES(7,'@A',1,4);
    INSERT INTO s_bot_memory_cursors VALUES('@A',1,'live',5,5),('@A',1,'backfill',3,5)");
$merger->merge('c_',[['prefix'=>'s_','bot_name'=>'@A']],['bot_memory_cursors','bot_messages']);
check($db3->query('SELECT COUNT(*) FROM c_bot_memory_cursors WHERE row_cursor=101')->fetchColumn()==2,
    'memory snapshots follow remapped insertion IDs and leave the delayed row pending');
echo 'shared_merger_complete='.$n." passed\n";
