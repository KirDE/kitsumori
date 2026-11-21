<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\{HistoryTools,LyricsClient,ResponseToolRunner};
$n=0;function resolutionCheck(bool $ok,string $label):void{global $n;if(!$ok)throw new RuntimeException('FAIL '.$label);$n++;echo 'PASS '.$label.PHP_EOL;}
$missing=fn()=>['status'=>'not_found'];
$make=static function(bool $web=true,$lookup=null):HistoryTools{global $missing;$t=new HistoryTools(new stdClass,'f_','@Fixture',-1,9,lyricsLookup:$lookup??$missing);$t->configureQuestion('Коба, найди текст песни фраза из названия');$t->configureWebSearch($web);return $t;};
$find=['artist'=>null,'title'=>'Uncertain Title','album'=>null,'duration'=>null,'record_id'=>null,'script'=>'any'];
$t=$make();resolutionCheck($t->requiredResearchTool()==='find_lyrics','catalog evidence required initially');$r=$t->execute('find_lyrics',$find);resolutionCheck($t->requiredResearchTool()==='web_search'&&str_contains($r['hint'],'original user keywords'),'catalog miss requires web identity recovery, not premature artist question');
$t->observeBuiltinTools([['type'=>'message','content'=>[['text'=>'I searched the web']]]]);resolutionCheck($t->requiredResearchTool()==='web_search','model prose is not web evidence');
$t->observeBuiltinTools([['type'=>'web_search_call','status'=>'completed']]);resolutionCheck($t->requiredResearchTool()==='search_lyrics','completed web search must be followed by catalog verification');$t->execute('search_lyrics',['query'=>'Resolved Artist Resolved Song','duration'=>null]);resolutionCheck($t->requiredResearchTool()===null,'one post-web catalog recheck completes bounded recovery even if missing');
$t=$make(false);$t->execute('find_lyrics',$find);resolutionCheck($t->requiredResearchTool()===null,'disabled web policy is never overridden');
foreach(['unavailable','authentication_failed','rate_limited','invalid_query','invalid_response'] as $status){$t=$make(true,fn()=>['status'=>$status]);$t->execute('find_lyrics',$find);resolutionCheck($t->requiredResearchTool()===null,'provider '.$status.' is not a miss/recovery loop');}
$t=$make();$t->execute('find_lyrics',$find);$t->observeBuiltinTools([['type'=>'web_search_call','status'=>'failed']]);resolutionCheck($t->requiredResearchTool()===null,'failed hosted web attempt does not force indefinite retries');
foreach(['Коба, текст unravel','текст unravel','Коба, слова песни Fixture','Find lyrics Fixture'] as $q)resolutionCheck(LyricsClient::isLyricsRequest($q)&&LyricsClient::wantsDisplay($q),'bare/explicit lyric display intent: '.$q);
foreach(['Коба, текст статьи','текст ошибки программы','Сочини текст песни','Привет'] as $q)resolutionCheck(!LyricsClient::isLyricsRequest($q),'nonmusical/composition excluded: '.$q);
$t=$make();$turn=0;$requests=[];$candidate=['record_id'=>501,'artist'=>'Fixture Artist','title'=>'Resolved Song','album'=>'Fixture Album','duration'=>200,'has_lyrics'=>true,'source_url'=>'https://fixture.invalid/source'];
$lookup=static fn($a,$name)=>($a['query']??'')==='Resolved Artist Resolved Song'?['status'=>'candidates','candidates'=>[$candidate]]:['status'=>'not_found'];
$t=$make(true,$lookup);
$function=static fn(string $name,array $a,string $id)=>['type'=>'function_call','name'=>$name,'call_id'=>$id,'arguments'=>json_encode($a)];
$response=ResponseToolRunner::run(['model'=>'fixture','input'=>[],'tools'=>array_merge([['type'=>'web_search']],HistoryTools::definitions())],function($request)use(&$turn,&$requests,$function,$find){
 $requests[]=$request;$turn++;
 $output=match($turn){
  1=>[$function('find_lyrics',$find,'find')],
  2=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>'Premature artist question']]]],
  3=>[['type'=>'web_search_call','status'=>'completed','id'=>'ws_fixture','action'=>['type'=>'search','query'=>'original keywords song identity']],['type'=>'message','content'=>[['type'=>'output_text','text'=>'Resolved Artist — Resolved Song']]]],
  4=>[$function('search_lyrics',['query'=>'Resolved Artist Resolved Song','duration'=>null],'verify')],
  default=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>'Verified catalog choices']]]]
 };return ['output'=>$output];
},$t->execute(...),null,$t->researchMode(...),$t->requiredResearchTool(...),null,$t->observeBuiltinTools(...));
resolutionCheck(($requests[1]['tool_choice']??null)===['type'=>'web_search'],'hosted web search uses built-in tool choice, not a function name');
resolutionCheck(($requests[3]['tool_choice']??null)===['type'=>'function','name'=>'search_lyrics'],'premature final after web is gated by fresh catalog evidence');
resolutionCheck($turn===5&&$t->requiredResearchTool()===null,'native loop completes recovery without restarting the question');
$paired=array_filter($requests[4]['input'],fn($v)=>($v['type']??'')==='function_call_output');resolutionCheck(count($paired)===2,'function call IDs/results retained around hosted web search');
$seen=array_filter($requests[4]['input'],fn($v)=>($v['type']??'')==='web_search_call');resolutionCheck(count($seen)===1,'web source context survives stateless loop continuation');
resolutionCheck($t->takeLyricsChoices()[0]['record_id']===501,'verified candidates pass to deterministic display formatter');
$t=$make(true,fn()=>['status'=>'candidates','candidates'=>[$candidate,array_replace($candidate,['record_id'=>502,'title'=>'Other Song'])]]);$t->execute('search_lyrics',['query'=>'Broad words','duration'=>null]);$chosen=$t->takeLyricsChoices([502,999,501,502]);resolutionCheck(array_column($chosen,'record_id')===[502,501],'only nominated observed candidates are rendered, in model semantic order');resolutionCheck($t->takeLyricsChoices([502])===[],'nominated choice presentation remains consume-once');
$t=$make(true,fn()=>['status'=>'candidates','candidates'=>[$candidate]]);$t->execute('search_lyrics',['query'=>'Broad words','duration'=>null]);resolutionCheck($t->takeLyricsChoices([])===[],'unrelated broad hits are not auto-presented after a negative answer');
resolutionCheck(($requests[1]['reasoning']['effort']??'')==='medium','hard identity recovery increases reasoning for this request without changing model');
$verified=array_replace($candidate,['status'=>'found','lyrics_in_model_context'=>false]);$t=$make(true,fn()=> $verified);$t->execute('find_lyrics',array_replace($find,['record_id'=>501]));resolutionCheck($t->takeLyricsSelection()['record_id']===501&&$t->takeLyricsSelection()===null,'sole last explicitly verified ID commits display once without redundant selection');
$t=$make(true,fn()=> $verified);$t->execute('search_lyrics',['query'=>'Fixture','duration'=>null]);resolutionCheck($t->takeLyricsSelection()===null,'unverified broad discovery never auto-selects an ID');
$t=$make(true,fn($a)=>array_replace($verified,['record_id'=>$a['record_id']]));$t->execute('find_lyrics',array_replace($find,['record_id'=>501]));$t->execute('find_lyrics',array_replace($find,['record_id'=>502]));resolutionCheck($t->takeLyricsSelection()===null,'multiple verified versions still require a semantic or user choice');
echo 'lyrics_resolution_checks='.$n.PHP_EOL;
