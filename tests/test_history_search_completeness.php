<?php
declare(strict_types=1);
require __DIR__.'/../vendor/autoload.php';
use kirde\KobametalBot\Helpers\{HistoryTools,ResponseToolRunner};
function ensure(bool $ok,string $label):void {if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
$pdo=new PDO('sqlite::memory:',options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE t_bot_messages(bot_name TEXT,chat_id TEXT,message_id INTEGER,user_id TEXT,type TEXT,message TEXT,date TEXT,reply_to_message_id INTEGER)');
require_once __DIR__.'/fixtures/message_edits.php';
createMessageEditsFixture($pdo,'t_');
$pdo->exec('CREATE TABLE t_bot_users(bot_name TEXT,user_id TEXT,user_username TEXT,user_first_name TEXT,user_last_name TEXT)');
$pdo->exec('CREATE TABLE t_bot_ai_dialogs(bot_name TEXT,chat_id TEXT,message_id INTEGER,user_id TEXT,role TEXT,content TEXT,created_at TEXT,reply_to_message_id INTEGER)');
$put=$pdo->prepare('INSERT INTO t_bot_messages VALUES(?,?,?,?,?,?,?,NULL)');
for($i=1;$i<=3100;$i++)$put->execute(['@fixture','-1001',$i,'7','text',$i===3005?'hidden duet reference':'unrelated','2026-01-01 00:00:00']);
foreach([['@other','-1001',3006],['@fixture','-1002',3007],['@fixture','-1001',4001]] as [$b,$c,$id])$put->execute([$b,$c,$id,'7','text','hidden duet reference','2026-01-01 00:00:00']);
$db=new class($pdo){public function __construct(private PDO $p){}public function query(string $sql,array $args):PDOStatement{$q=$this->p->prepare(str_replace('SET STATEMENT max_statement_time=4 FOR ','',$sql));$q->execute($args);return $q;}};
$new=static fn()=>new HistoryTools($db,'t_','@fixture','-1001',4000);
$args=['query'=>'duet','match_mode'=>'substring','author_id'=>'7','participant_id'=>null,'date_from'=>null,'date_to'=>null,'order'=>'asc','cursor'=>null,'limit'=>20];
foreach(['Найди все её сумошные реплики','Собери все упоминания','Покажи полную историю','Find all messages about the duet'] as $question)ensure(HistoryTools::requiresCompleteSearch($question),'exhaustive intent: '.$question);
foreach(['Привет','Дай пять примеров реплик','Как прошёл концерт?'] as $question)ensure(!HistoryTools::requiresCompleteSearch($question),'ordinary request remains bounded: '.$question);
$tools=$new();$tools->requireCompleteSearch();
$tools->execute('history_overview',['author_id'=>'7','date_from'=>null,'date_to'=>null]);
$tools->execute('get_context_batch',['message_ids'=>['1']]);
$steps=0;$found=[];$metrics=null;$requests=[];
$answer=static fn()=>['output'=>[['type'=>'message','role'=>'assistant','content'=>[['type'=>'output_text','text'=>'Evidence-based answer']]]]];
$call=static fn($id,$name,$a)=>['output'=>[['type'=>'function_call','call_id'=>$id,'name'=>$name,'arguments'=>json_encode($a)]]];
ResponseToolRunner::run(['input'=>[]],static function($r)use(&$steps,&$requests,$args,$answer,$call){$requests[]=$r;$steps++;if($steps===1)return $call('start','search_messages',$args);if(($r['tool_choice']['name']??'')==='continue_search')return $call('next'.$steps,'continue_search',new stdClass());return $answer();},
 static function($name,$a)use($tools,&$found){$r=$tools->execute($name,$a);foreach($r['messages']??[] as $m)$found[]=$m['message_id'];return $r;},static function($m)use(&$metrics){$metrics=$m;},$tools->researchMode(...),$tools->requiredResearchTool(...),$tools->searchStatus(...));
ensure($found===['3005'],'premature final after an empty first page is rejected; source after three pages found without chat/bot/cutoff leakage');
ensure($metrics['stop_reason']==='model_final'&&$metrics['search_progress']['pending_streams']===0&&$metrics['tool_calls']===2,'contiguous search exhausts before final; actual stop reason and coverage recorded');
ensure($tools->requiredResearchTool()===null,'completed stream releases final-answer gate');
$t=$new();$t->requireCompleteSearch();$first=$t->execute('search_messages',$args);
$t->execute('search_messages',array_replace($args,['cursor'=>'3100']));
ensure($t->searchStatus()['pending_streams']===1,'jump to an exhausted later cursor cannot close an unvisited middle');
$t->execute('search_messages',array_replace($args,['order'=>'desc']));
ensure($t->searchStatus()['pending_streams']===2,'switching search direction cannot close old unfinished stream');
$next=$t->execute('continue_search',[]);ensure(array_column($next['messages'],'message_id')===['3005']&&$next['candidates_scanned']===2100,'batched continuation retains exact original cursor and filters without skipped middle');
$ordinary=$new();$ordinary->execute('search_messages',$args);ensure($ordinary->requiredResearchTool()===null,'ordinary sample is not forced to scan the full archive');
// Refusing all forced calls cannot bypass the gate silently: a bounded final is labelled.
$t=$new();$t->requireCompleteSearch();$t->execute('search_messages',$args);$last=null;$m=null;
ResponseToolRunner::run(['input'=>[]],static function($r)use(&$last,$answer){$last=$r;return $answer();},static fn()=>[],static function($v)use(&$m){$m=$v;},$t->researchMode(...),$t->requiredResearchTool(...),$t->searchStatus(...));
ensure($m['stop_reason']==='budget_exhausted'&&$m['search_progress']['pending_streams']===1&&$last['tool_choice']==='none','refusal to continue ends only at explicit request budget with pending search visible');
ensure(str_contains(end($last['input'])['content'],'does NOT mean the saved archive'),'budget warning cannot imply unfinished archive ingestion');
ensure(str_contains(HistoryTools::instructions(),'это подтверждённая подборка'),'instructions distinguish ranked selection from archive readiness');
$finalInstruction = end($last['input'])['content'];
ensure(str_contains($finalInstruction, 'only evidence already returned') && str_contains($finalInstruction, 'request limit')
    && str_contains($finalInstruction, 'incomplete'), 'final answer must disclose incomplete verification and stay grounded in returned evidence');
ensure(str_contains($finalInstruction, 'own words') && str_contains($finalInstruction, 'role')
    && str_contains($finalInstruction, 'conversation'), 'model phrases the caveat in character and in context');
ensure(!str_contains(mb_strtolower(HistoryTools::instructions()), 'проверка остановлена по лимиту'),
    'history instructions do not prescribe a stock reply for exhausted requests');
echo "history_search_completeness passed\n";
