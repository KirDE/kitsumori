<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\{LyricsClient,LyricsCommand,HistoryTools,CommandRouter};
$deliveryChecks=0;function passDelivery(bool $v,string $why):void{global $deliveryChecks;if(!$v)throw new RuntimeException('FAIL '.$why);$deliveryChecks++;echo 'PASS '.$why.PHP_EOL;}
$verse="SELF_AUTHORED_FIXTURE_VERSE\nA paper moon above a test-only sea.\n";
$record=['id'=>501,'artistName'=>'Fixture Artist','trackName'=>'Fixture Song','albumName'=>'Fixture Album','duration'=>120,'plainLyrics'=>$verse,'syncedLyrics'=>'[00:01]'.$verse,'instrumental'=>false];
$client=new LyricsClient([],fn($path)=>['http'=>200,'data'=>str_starts_with($path,'/api/get/')?$record:[$record]]);
$lookup=fn($a,$name)=>$name==='search_lyrics'?$client->discover($a):$client->findForModel($a);
$tools=new HistoryTools(new stdClass,'t_','@Fixture',-2,9,lyricsLookup:$lookup);$tools->configureQuestion('Пришли текст песни Fixture Artist — Fixture Song');
$r=$tools->execute('find_lyrics',['artist'=>null,'title'=>null,'album'=>null,'duration'=>null,'record_id'=>501,'script'=>'any']);
passDelivery($r['status']==='found'&&$r['has_lyrics']&&$r['lyrics_in_model_context']===false,'lookup returns availability and metadata');
passDelivery(!str_contains(json_encode($r),'SELF_AUTHORED_FIXTURE_VERSE')&&!isset($r['lyrics']),'no lyric body reaches model output');
$dirty=LyricsClient::modelMetadata(['status'=>'found','lyrics'=>$verse,'plainLyrics'=>$verse,'syncedLyrics'=>$verse,'_model_content'=>[['text'=>$verse]],'unknown_payload'=>$verse,'candidates'=>[['record_id'=>501,'artist'=>'Fixture','title'=>'Fixture','lyrics'=>$verse,'content_note'=>$verse]]]);
passDelivery(!str_contains(json_encode($dirty),'SELF_AUTHORED_FIXTURE_VERSE')&&$dirty['candidates'][0]['selection_command']==='/lyrics_id_501','recursive allowlist excludes hidden payloads and unknown fields');
passDelivery($tools->execute('select_lyrics_record',['record_id'=>999])['status']==='unknown_record','unseen ID cannot select an external action');
$selected=$tools->execute('select_lyrics_record',['record_id'=>501]);passDelivery($selected['status']==='selected'&&!str_contains(json_encode($selected),'SELF_AUTHORED_FIXTURE_VERSE'),'selection is metadata only, not a send');
passDelivery($tools->takeLyricsSelection()['record_id']===501&&$tools->takeLyricsSelection()===null,'selection consumed exactly once');
$other=new HistoryTools(new stdClass,'t_','@Other',-3,10,lyricsLookup:$lookup);$other->configureQuestion('Пришли текст песни');passDelivery($other->execute('select_lyrics_record',['record_id'=>501])['status']==='unknown_record','IDs cannot cross request/bot/chat instances');
foreach(['Найди текст песни, нужны только ID и ссылка. Сам текст не цитируй.','Find lyrics metadata only, do not send the text.','Привет'] as $q){$t=new HistoryTools(new stdClass,'t_','@Fixture',-2,9,lyricsLookup:$lookup);$t->configureQuestion($q);$t->execute('search_lyrics',['query'=>'Fixture Song','duration'=>null]);passDelivery($t->execute('select_lyrics_record',['record_id'=>501])['status']==='selection_not_requested','metadata-only or unrelated request cannot enqueue display');}
passDelivery(CommandRouter::forBot('/lyrics_id_501','FixtureBot')==='/lyrics id:501','compact command normalizes before legacy underscore split');
passDelivery(CommandRouter::forBot('/lyrics_id_501@FixtureBot','FixtureBot')==='/lyrics id:501','addressed compact command uses same exact ID route');
passDelivery(CommandRouter::forBot('/lyrics_id_501@OtherBot','FixtureBot')===null,'foreign compact command does not route here');
passDelivery(CommandRouter::forBot('/q keep @OtherBot in arguments','FixtureBot')==='/q keep @OtherBot in arguments','argument mentions untouched');
passDelivery(CommandRouter::forBot('/lyrics id:501','FixtureBot')==='/lyrics id:501','old exact syntax remains compatible');
ob_start();require __DIR__.'/test_bot_profiles.php';ob_end_clean();
function deliveryVisible(array $sent):string{return html_entity_decode(strip_tags(str_replace('<br>',"\n",implode('',array_column($sent,0)))),ENT_QUOTES|ENT_HTML5,'UTF-8');}
class DeliveryFixtureBot extends ProfileBot{
 public LyricsClient $lyrics;public bool $allowed=true;
 public function lyricsClient():LyricsClient{return $this->lyrics;}
 public function chatFeatureEnabled(string $feature,int|string|null $chatId=null):bool{return $this->allowed&&parent::chatFeatureEnabled($feature,$chatId);}
}
class DeliveryFixtureAi extends ProfileAi{
 public LyricsClient $lyrics;public array $toolResults=[];public bool $skip=false;public ?Closure $after=null;
 private function select(HistoryTools $tools):void{
  $client=$this->lyrics;(new ReflectionProperty(HistoryTools::class,'lyricsLookup'))->setValue($tools,fn($a,$name)=>$name==='search_lyrics'?$client->discover($a):$client->findForModel($a));
  $this->toolResults[]=$tools->execute('find_lyrics',['artist'=>null,'title'=>null,'album'=>null,'duration'=>null,'record_id'=>501,'script'=>'any']);
  $this->toolResults[]=$tools->execute('select_lyrics_record',['record_id'=>501]);
  if($this->after!==null)($this->after)();
 }
 public function queryStructured($prompt,$fixedPrompt,array $schema,string $schemaName,?string $forcedProvider=null,?string $model=null,?HistoryTools $historyTools=null):array{$this->select($historyTools);return ['reply'=>$this->skip?'[SKIP]':'Catalog selection complete','memory_action'=>'none','memory'=>''];}
 public function queryWithHistory($prompt,$fixedPrompt,HistoryTools $historyTools):string{$this->select($historyTools);return 'Catalog selection complete';}
}
function deliveryBot(PDO $pdo,LyricsClient $client):DeliveryFixtureBot{
 $b=new DeliveryFixtureBot($pdo);$b->botName='@DeliveryFixture';$b->botApiToken='123456:fixture';$b->lyrics=$client;
 (new ReflectionProperty(\kirde\KobametalBot\Bot::class,'config'))->setValue($b,['botProfile'=>'community','dbPrefix'=>'mb_','botUsername'=>'DeliveryFixture','chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>[]]]);
 $b->fixtureAi=new DeliveryFixtureAi($b);$b->fixtureAi->lyrics=$client;return $b;
}
$b=deliveryBot($pdo,$client);$b->input('/q Пришли текст песни Fixture Artist — Fixture Song');(new \kirde\KobametalBot\Modules\QuestionModule($b))->handle($b->incomingMessage,['Пришли','текст','песни','Fixture']);$sent=deliveryVisible($b->sent);
passDelivery(str_contains($sent,trim($verse))&&!str_contains($sent,'Catalog selection complete'),'q commits selection through independent source sender, not model prose');
passDelivery(!str_contains(json_encode($b->fixtureAi->toolResults),'SELF_AUTHORED_FIXTURE_VERSE'),'actual q tool outputs remain metadata only');
$b=deliveryBot($pdo,$client);$b->input('/c Пришли текст песни Fixture Artist — Fixture Song');(new \kirde\KobametalBot\Modules\ChatModule($b))->handle($b->incomingMessage,['Пришли','текст','песни','Fixture']);passDelivery(str_contains(deliveryVisible($b->sent),trim($verse)),'chat route shares the same independent delivery');
$b=deliveryBot($pdo,$client);$b->input('Пришли текст песни Fixture Artist — Fixture Song');$b->incomingMessage->data['message']['reply_to_message']=['message_id'=>19,'from'=>['id'=>123456],'text'=>'Earlier bot message'];$b->fixtureAi->skip=true;(new \kirde\KobametalBot\Modules\QuestionModule($b))->handle($b->incomingMessage,[]);passDelivery(count($b->sent)===0,'semantic SKIP suppresses a queued selection');
$b=deliveryBot($pdo,$client);$b->input('/q Пришли текст песни Fixture Artist');$b->fixtureAi->after=function()use($b){$b->allowed=false;};(new \kirde\KobametalBot\Modules\QuestionModule($b))->handle($b->incomingMessage,['Пришли','текст','песни']);passDelivery(count($b->sent)===0,'post-model access change suppresses queued delivery');
$b=deliveryBot($pdo,$client);$b->input('/lyrics_id_501');$q=new \kirde\KobametalBot\Modules\QuestionModule($b);(new ReflectionProperty(\kirde\KobametalBot\Bot::class,'modules'))->setValue($b,[$q]);$r=(new ReflectionMethod(\kirde\KobametalBot\Bot::class,'dispatchToModules'))->invoke($b,'/lyrics_id_501');passDelivery($r===true&&str_contains(deliveryVisible($b->sent),trim($verse)),'actual dispatcher and question handler accept one clickable command');
$b=deliveryBot($pdo,$client);LyricsCommand::send($b,['status'=>'candidates','candidates'=>[['record_id'=>501,'artist'=>'Fixture','title'=>'Song','album'=>'Album','duration'=>120,'script'=>'latin']]]);$text=$b->sent[0][0];passDelivery(str_contains($text,'<br>/lyrics_id_501<br>')&&!str_contains($text,'/lyrics id:')&&$b->sent[0][1]['literal_rich_html']===true,'candidate command emitted as a separate text node, not code or link');
passDelivery(preg_match('~^/[a-z0-9_]{1,32}$~','/lyrics_id_501')===1,'selection format fits Telegram bot_command grammar');
$t=new HistoryTools(new stdClass,'t_','@Fixture',-2,9,lyricsLookup:$lookup);$t->configureQuestion('Пришли текст песни Fixture Artist');$t->execute('search_lyrics',['query'=>'Fixture Song','duration'=>null]);$b=deliveryBot($pdo,$client);
passDelivery(LyricsCommand::deliverSelection($b,$t)&&str_contains($b->sent[0][0],'/lyrics_id_501')&&!str_contains($b->sent[0][0],'SELF_AUTHORED_FIXTURE_VERSE'),'unselected ambiguity uses deterministic plain candidate commands');
$count=count($b->sent);passDelivery(!LyricsCommand::deliverSelection($b,$t)&&count($b->sent)===$count,'presentation choices also consumed once');
echo 'lyrics_delivery_checks='.$deliveryChecks.PHP_EOL;
