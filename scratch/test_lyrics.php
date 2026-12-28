<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\{LyricsClient,LyricsCommand,HistoryTools,ResponseToolRunner,CommandRouter,Localization};
use kirde\KobametalBot\{Bot,IncomingMessage};
use kirde\KobametalBot\Modules\QuestionModule;
$checks=0;
function ck(bool $ok,string $name):void{global $checks;if(!$ok)throw new RuntimeException('FAIL '.$name);$checks++;echo 'PASS '.$name.PHP_EOL;}
function record(int $id=1,array $v=[]):array{return array_replace(['id'=>$id,'artistName'=>'Fixture Band','trackName'=>'架空 (Test Song)','albumName'=>'Studio','duration'=>210,'plainLyrics'=>"Synthetic fixture line A\nSynthetic fixture line B",'syncedLyrics'=>null,'instrumental'=>false],$v);}
function args(array $v=[]):array{return array_replace(['artist'=>'Fixture Band','title'=>'Test Song','album'=>null,'duration'=>null,'record_id'=>null,'script'=>'any'],$v);}
function client(array $records,int $http=200):LyricsClient{return new LyricsClient([],fn()=>['http'=>$http,'data'=>$records]);}
$r=client([record()])->find(args());ck($r['status']==='found'&&$r['record_id']===1&&$r['lyrics']===record()['plainLyrics'],'exact source and source wording preserved');
ck($r['source_url']==='https://lrclib.net/api/get/1','stable source provenance');
ck(client([record()])->find(args(['artist'=>'Other Band']))['status']==='not_found','different artist never substituted');
ck(client([record()])->find(args(['title'=>'Wrong Song']))['status']==='not_found','different title never substituted');
ck(client([record()])->find(args(['artist'=>null]))['status']==='needs_query','missing artist asks rather than guesses');
ck(client([record()])->find(args(['duration'=>213]))['status']==='not_found','duration mismatch excludes edition');
ck(client([record()])->find(args(['duration'=>212]))['status']==='found','documented two second duration tolerance');
ck(client([record()])->find(args(['album'=>'Live']))['status']==='not_found','album is an exact constraint');
ck(client([record(),record(2,['albumName'=>'Live'])])->find(args())['status']==='ambiguous','live and studio versions require a choice');
ck(client([record(),record(2)])->find(args())['status']==='found','identical source duplicate deduplicated');
ck(client([record(),record(2,['plainLyrics'=>'別の歌詞です'])])->find(args())['status']==='ambiguous','different texts/scripts in same edition not conflated');
$r=client([record(),record(2,['plainLyrics'=>'別の歌詞です'])])->find(args(['script'=>'japanese']));ck($r['status']==='found'&&$r['record_id']===2,'Japanese script constraint');
ck(LyricsClient::textScript('Fixture lyrics')==='latin'&&LyricsClient::textScript('Слова')==='cyrillic','script labels do not claim original or translated language');
ck(client([record(1,['plainLyrics'=>null,'syncedLyrics'=>"[00:01.00]Fixture A\n[01:02.123]Fixture B"])])->find(args())['lyrics']==="Fixture A\nFixture B",'timestamp fallback strips timing but preserves source lines');
ck(client([record(1,['plainLyrics'=>null,'instrumental'=>true])])->find(args())['status']==='instrumental','instrumental is explicit');
ck(client([record(1,['plainLyrics'=>null])])->find(args())['status']==='lyrics_missing','record with missing text not invented');
$idClient=new LyricsClient([],fn($path)=>['http'=>200,'data'=>record(123)]);ck($idClient->find(args(['artist'=>null,'title'=>null,'record_id'=>123]))['record_id']===123,'exact selected record ID retrieval');
ck($idClient->find(args(['record_id'=>124]))['status']==='invalid_response','wrong ID response rejected');
ck(client([])->find(args())['status']==='not_found','empty search honest');
foreach([401=>'authentication_failed',403=>'authentication_failed',404=>'not_found',429=>'rate_limited',500=>'unavailable',503=>'unavailable',0=>'unavailable'] as $http=>$status)ck(client([],$http)->find(args())['status']===$status,'HTTP '.$http.' distinct failure');
ck((new LyricsClient([],fn()=>throw new RuntimeException('private secret')))->find(args())===['status'=>'unavailable'],'transport exception sanitized');
ck(client(['not'=>'list'])->find(args())['status']==='invalid_response','non-array-list search payload rejected');
ck(client([['id'=>'bad']])->find(args())['status']==='invalid_response','malformed record cannot invent a source');
ck(client([record()])->find(args(['title'=>str_repeat('x',251)]))['status']==='invalid_query','bounded query');
foreach([['duration'=>-1],['duration'=>3601],['record_id'=>0],['script'=>'romaji']] as $bad)ck(client([record()])->find(args($bad))['status']==='invalid_query','invalid query rejected');
$root=sys_get_temp_dir().'/lyrics-test-'.bin2hex(random_bytes(5));mkdir($root,0700);$calls=0;$seen=[];
try{
 $c=new LyricsClient(['runtimeRoot'=>$root,'lrclibApiKey'=>'SYNTHETIC_KEY'],function($path,$params,$headers)use(&$calls,&$seen){$calls++;$seen=$headers;return ['http'=>200,'data'=>[record()]];});
 $c->find(args());$c->find(args());ck($calls===1,'successful lookup cached');ck(in_array('Lrclib-Api-Key: SYNTHETIC_KEY',$seen,true),'registered key travels only in request header');
 ck(in_array('User-Agent: KitsuMori/1.0 (https://github.com/KirDE/kitsumori)',$seen,true),'client identifies the KitsuMori repository');
 foreach(glob($root.'/cache/lyrics/*') as $f){ck((fileperms($f)&0777)===0600,'cache file is private');ck(!str_contains(file_get_contents($f),'SYNTHETIC_KEY'),'key absent from cache');unlink($f);}
 $calls=0;$c=new LyricsClient(['runtimeRoot'=>$root],function()use(&$calls){$calls++;return ['http'=>429,'headers'=>['retry-after'=>'120']];});$one=$c->find(args());$two=$c->find(args(['title'=>'Other']));ck($one['retry_after']===120&&$two['status']==='rate_limited'&&$calls===1,'Retry-After enforced across different queries');
 foreach(glob($root.'/cache/lyrics/*') as $f)unlink($f);
 $calls=0;$c=new LyricsClient(['runtimeRoot'=>$root],function()use(&$calls){$calls++;return ['http'=>500];});$c->find(args());$c->find(args());ck($calls===2,'provider outage not cached as missing song');
 $calls=0;$c=new LyricsClient(['runtimeRoot'=>$root],function()use(&$calls){$calls++;return ['http'=>200,'data'=>$calls===1?['broken'=>'object']:[record()]];});ck($c->find(args())['status']==='invalid_response'&&$c->find(args())['status']==='found'&&$calls===2,'malformed HTTP200 is retryable, not cached as absence');
}finally{foreach(glob($root.'/cache/lyrics/*')?:[] as $f)unlink($f);rmdir($root.'/cache/lyrics');rmdir($root.'/cache');rmdir($root);}
ck(LyricsCommand::query('Fixture Band | Test Song')['artist']==='Fixture Band','precise artist delimiter');
ck(LyricsCommand::query('Fixture Band | Test Song | Studio | 210')['duration']===210,'album and duration parsing');
ck(LyricsCommand::query('id:123')['record_id']===123,'record command parsing');
ck(LyricsCommand::query('Test Song')===null&&LyricsCommand::query('a | b | c | 0')===null,'underspecified/invalid commands do not guess');
ck(LyricsCommand::query('', ['audio'=>['performer'=>'Fixture Band','title'=>'Test Song','duration'=>210]])['duration']===210,'audio reply metadata lookup');
ck(LyricsCommand::query('', ['audio'=>['title'=>'Test Song']])===null,'incomplete audio metadata asks for artist');
$text=str_repeat("Synthetic 👩‍🎤 line <b>not markup</b>\n",300);$parts=LyricsCommand::parts($text);ck(implode('',$parts)===$text&&max(array_map(fn($s)=>strlen(mb_convert_encoding($s,'UTF-16LE','UTF-8'))/2,$parts))<=4096,'lossless multiline/emoji Telegram chunking');
class LyricsBot extends Bot{
 public array $sent=[];public bool $access=true,$enabled=true;
 public function __construct(){$this->chatId=-91;$this->messageId=2;$this->botName='@Fixture';$this->botApiToken='100:fixture';$this->adminIds=[7];$this->db=new class{public function get(...$a){return null;}};}
 public function sendMessage($s,$p=[]){$this->sent[]=[$s,$p];}
 public function t(string $key,array $parameters=[],int|string|null $chatId=null):string{return $key;}
 public function aiAccessAllowed():bool{return $this->access;}
 public function chatFeatureEnabled(string $feature,int|string|null $chatId=null):bool{return $this->enabled;}
 public function chatAiPolicy(int|string|null $chatId=null):array{return ['active'=>true,'enabled'=>$this->enabled];}
 public function telegramUsername():string{return 'Fixture';}
 public function themeProfile(int|string|null $chatId=null):array{return ['passive_private'=>false,'mention_pattern'=>null,'alias_pattern'=>null];}
 public function getSettings($chatId=null){return ['q'=>1];}
 public function log($s){}
}
$b=new LyricsBot;LyricsCommand::run($b,'Fixture Band | Test Song',[],client([record()]));ck(count($b->sent)===1&&str_contains($b->sent[0][0],'Synthetic fixture line A')&&$b->sent[0][1]['literal_rich_html']===true,'command uses escaped rich source text without AI');
$b=new LyricsBot;LyricsCommand::send($b,['status'=>'found','artist'=>'Fixture','title'=>'Test','album'=>'Studio','duration'=>2,'script'=>'latin','source'=>'LRCLIB','source_url'=>'https://lrclib.net/api/get/1','lyrics'=>$text]);ck(count($b->sent)>1,'long command source delivered in safe parts');
$b=new LyricsBot;$q=new QuestionModule($b);ck(in_array('/lyrics',$q->getCommands(),true),'command registered in shared question capability');
$message=new IncomingMessage('Fixture',json_encode(['message'=>['message_id'=>2,'chat'=>['id'=>-91],'from'=>['id'=>7],'text'=>'/lyrics@Fixture']]));$q->handle($message,[]);ck(end($b->sent)[0]==='lyrics.usage','actual module accepts addressed exact command without AI');
$short=new IncomingMessage('Fixture',json_encode(['message'=>['message_id'=>3,'chat'=>['id'=>-91],'from'=>['id'=>7],'text'=>'/l@Fixture']]));$q->handle($short,[]);ck(end($b->sent)[0]==='lyrics.usage'&&in_array('/l',$q->getCommands(),true),'short addressed alias uses same handler');
$b->enabled=false;$q->handle($message,[]);ck(end($b->sent)[0]==='common.ai_chat_disabled','command honors disabled chat policy');
$b->access=false;$q->handle($message,[]);ck(end($b->sent)[0]==='activation.activation_required','command honors activation');
ck(CommandRouter::forBot('/l@Other a | b','Fixture')===null,'foreign targeted command remains foreign');
$tools=new HistoryTools(new stdClass,'t_','@Fixture',-91,2,lyricsLookup:fn($a)=>client([record()])->find($a));
$tools->configureQuestion('найди текст песни Fixture Band Test Song');ck($tools->requiredResearchTool()==='find_lyrics','lyrics source tool required before model final');$r=$tools->execute('find_lyrics',args());ck($r['status']==='found'&&!isset($r['scope']['chat_id'])&&$tools->requiredResearchTool()===null,'external source tool is separate from archive and completes without archive research');
$ordinary=new HistoryTools(new stdClass,'t_','@Fixture',-91,2);$ordinary->configureQuestion('Привет, как дела?');ck(!$ordinary->researchMode(),'ordinary dialogue stays tool-free');
$compose=new HistoryTools(new stdClass,'t_','@Fixture',-91,2);$compose->configureQuestion('Сочини текст песни про кота');ck(!$compose->researchMode(),'new song composition not forced through existing-song database');
try{$tools->execute('find_lyrics',args(['extra'=>'bad']));throw new RuntimeException('accepted');}catch(InvalidArgumentException){ck(true,'tool argument schema rejects injection');}
foreach(['ru','en','es'] as $l){$t=require dirname(__DIR__).'/translations/'.$l.'/lyrics.php';ck(count($t)===15,'complete lyrics locale '.$l);}
echo 'lyrics_checks='.$checks.PHP_EOL;
