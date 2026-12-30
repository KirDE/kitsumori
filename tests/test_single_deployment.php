<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\{PlatformConfig,RuntimeConfig,BotProfile,SharedPlatform,MessageCleanup};
$n=0;function check(bool $b,string $s):void{global $n;if(!$b)throw new RuntimeException($s);$n++;}
function reject(callable $f,string $s):void{$ok=false;try{$f();}catch(Throwable){$ok=true;}check($ok,$s);}
$root=sys_get_temp_dir().'/one-config-'.bin2hex(random_bytes(5));mkdir($root,0700,true);
$p=['version'=>2,'shared'=>['dbPrefix'=>'u_','runtimeRoot'=>$root.'/runtime','jobs'=>['guard'=>['script'=>'cli_bot_guard.php','args'=>[],'schedule'=>'* * * * *']]],'profiles'=>[],'translations'=>[],
 'deployment'=>['engineRoot'=>dirname(__DIR__),'backupRoot'=>$root.'/backup','webhookUrl'=>'https://example.invalid/one-invoker/'],'bots'=>[]];
for($i=1;$i<=20;$i++)$p['bots']['tenant-'.$i]=['botName'=>'Fixture_'.$i,'botApiToken'=>'fixture-token-'.$i,'webhookSecret'=>'fixture-secret-'.$i];
// PHP coerces decimal keys to integers, but the worker contract uses strings.
foreach (['0', '42', '0042'] as $i=>$key) {
    $old = 'tenant-'.($i + 15);
    $p['bots'][$key] = $p['bots'][$old];
    unset($p['bots'][$old]);
}
$file=$root.'/config.php';file_put_contents($file,'<?php return '.var_export($p,true).';');
$db=new PDO('sqlite::memory:');$db->exec('CREATE TABLE u_bot_messages(bot_name TEXT,chat_id INTEGER,message_id INTEGER,message TEXT,PRIMARY KEY(bot_name,chat_id,message_id))');
$inspect=$root.'/inspect.php';file_put_contents($inspect,'<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php',true).';echo json_encode(\\kirde\\KobametalBot\\Helpers\\RuntimeConfig::raw());');
check(count(\kirde\KobametalBot\Helpers\PlatformDeployment::read($file)['bots'])===20,'deployment accepts decimal keys');
foreach($p['bots'] as $id=>$b){
 $id=(string)$id;
 $c=PlatformConfig::forBot($p,$id);check($c['dbPrefix']==='u_','one table namespace');check($c['runtimeRoot']===$root.'/runtime','one filesystem root');check($c['botHost']===$p['deployment']['webhookUrl'],'exact same invoker URL');
 check(PlatformConfig::webhookIdentity($p,$b['webhookSecret'])===$id,'secret selects correct identity');
 $cmd='env -u BOT_CONFIG_FILE BOT_PLATFORM_CONFIG_FILE='.escapeshellarg($file).' BOT_ID='.escapeshellarg($id).' '.escapeshellarg(PHP_BINARY).' '.escapeshellarg($inspect);exec($cmd,$out,$rc);check($rc===0,'real config loader executes');$got=json_decode(end($out),true);check($got['botName']===$b['botName']&&$got['dbPrefix']==='u_','same config file selects correct record');
 $q=$db->prepare('INSERT INTO u_bot_messages VALUES(?,?,?,?)');$q->execute([RuntimeConfig::botName($c),5,42,$id]);
}
check($db->query('SELECT COUNT(*) FROM u_bot_messages')->fetchColumn()==20,'20 bots coexist in ONE physical table with identical Telegram IDs');
foreach(array_keys($p['bots']) as $id){$id=(string)$id;$c=PlatformConfig::forBot($p,$id);$q=$db->prepare('SELECT message FROM u_bot_messages WHERE bot_name=? AND chat_id=5 AND message_id=42');$q->execute([RuntimeConfig::botName($c)]);check($q->fetchColumn()===$id,'read scope remains bot_name');}
reject(fn()=>PlatformConfig::webhookIdentity($p,''),'missing secret rejected');reject(fn()=>PlatformConfig::webhookIdentity($p,'unknown'),'unknown secret rejected');
$bad=$p;$bad['bots']['tenant-2']['webhookSecret']=$bad['bots']['tenant-1']['webhookSecret'];reject(fn()=>PlatformConfig::webhookIdentity($bad,'fixture-secret-1'),'ambiguous secrets rejected');
$bad=$p;$bad['bots']['tenant-1']['dbPrefix']='extra_';reject(fn()=>PlatformConfig::forBot($bad,'tenant-1'),'per-bot table sets forbidden');
$bad=$p;$bad['bots']['tenant-1']['runtimeRoot']=$root.'/separate';reject(fn()=>PlatformConfig::forBot($bad,'tenant-1'),'per-bot stores forbidden');
check(count(scandir($root))===4,'adding 20 records created only one config and test script, no bot directories');
// One cleanup directory must not let an instance use its token for another instance's task.
$callsA=[];$callsB=[];$a=new MessageCleanup($root.'/queue',function($m,$v)use(&$callsA){$callsA[]=$v;return ['ok'=>true];},'@A');$b=new MessageCleanup($root.'/queue',function($m,$v)use(&$callsB){$callsB[]=$v;return ['ok'=>true];},'@B');
$a->schedule(5,42,1);$b->schedule(5,42,1);$a->tick(2);check(count($callsA)===1&&count(glob($root.'/queue/*.json'))===1,'shared cleanup queue filters bot identity');$b->tick(2);check(count($callsB)===1&&!glob($root.'/queue/*.json'),'other identity processes only own task');
check(SharedPlatform::scheduled('*/10 * * * *',new DateTimeImmutable('2026-11-14 19:20:00')),'cron interval');check(!SharedPlatform::scheduled('*/10 * * * *',new DateTimeImmutable('2026-11-14 19:21:00')),'cron nonmatch');reject(fn()=>SharedPlatform::scheduled('99 * * * *',new DateTimeImmutable()),'invalid schedule rejected');
$db->exec('CREATE TABLE u_bot_state(id INTEGER PRIMARY KEY,bot_name TEXT,state TEXT,value TEXT)');$db->exec("CREATE TABLE u_bot_platform_jobs(bot_name TEXT,job_key TEXT,slot INTEGER,script TEXT,args_json TEXT,state TEXT DEFAULT 'pending',attempts INTEGER DEFAULT 0,retry_at INTEGER DEFAULT 0,finished_at INTEGER,PRIMARY KEY(bot_name,job_key,slot))");
$urls=$updates=[];$sets=0;
$api=function($c,$method,$args)use(&$urls,&$updates,&$sets){
    $id=$c['botName'];
    if($method==='getWebhookInfo')return ['ok'=>true,'result'=>['url'=>$urls[$id]??'','allowed_updates'=>$updates[$id]??[]]];
    check($args['drop_pending_updates']===false,'pending updates preserved');
    $urls[$id]=$args['url'];$updates[$id]=$args['allowed_updates'];$sets++;
    return ['ok'=>true];
};
$service=new SharedPlatform($p,$db,$api);$service->reconcile();check($sets===20&&count(array_unique($urls))===1,'all 20 tokens register the ONE exact URL');$service->reconcile();check($sets===20,'unchanged config does not reregister');
$now=1794679200;check($service->enqueue($now)===20,'new records automatically receive configured jobs');check($service->enqueue($now)===0,'same minute does not duplicate jobs');$executed=[];$service->work(function(string $id,$script,$args)use(&$executed){$executed[]=$id;return 0;},$now);check(count(array_unique($executed))===20,'one scheduler handles all identities');
foreach(['0','42','0042'] as $key)check(in_array($key,$executed,true),'worker preserves the exact string ID');
function clean(string $d):void{foreach(scandir($d) as $n){if($n==='.'||$n==='..')continue;$f=$d.'/'.$n;if(is_dir($f))clean($f);else unlink($f);}rmdir($d);}clean($root);
echo 'single_invoker_shared_storage='.$n." passed (20 records, 1 config, 1 invoker, 1 table set)\n";
