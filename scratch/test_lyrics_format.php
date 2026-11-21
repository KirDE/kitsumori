<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\{LyricsCommand,Localization};
$checks=0;function formatCheck(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException('FAIL '.$label);$checks++;echo 'PASS '.$label.PHP_EOL;}
class LyricsFormatSink extends Bot{
 public array $requests=[];public bool $failRich=false;
 public function __construct(){
  $this->chatId=-100123;$this->messageId=42;$this->urlBase='http://fixture.invalid';
  $this->db=new class{public object $pdo;public function __construct(){$this->pdo=new class{public function errorInfo(){return [null,null,null];}};}public function log(){return '';}};
 }
 public function t(string $key,array $parameters=[],int|string|null $chatId=null):string{return Localization::text($key,$parameters,'en');}
 public function log($s){}
 protected function send($url,$post,$retries=0){$this->requests[]=['url'=>$url,'post'=>$post];return $this->failRich&&str_ends_with($url,'/sendRichMessage')?['ok'=>false]:['ok'=>true,'result'=>['message_id'=>99]];}
}
$source=['status'=>'found','record_id'=>501,'title'=>'Fixture <b>Song</b> & "Title"','artist'=>'Fixture & Artist','album'=>'Studio <Live>','duration'=>238,'script'=>'japanese','source'=>'LRCLIB','source_url'=>'https://lrclib.net/api/get/501','lyrics'=>"SELF_AUTHORED_FIXTURE first line\n第二行 🎸\n\nLiteral <b>verse</b> & &lt;tag&gt;\n/lyrics_id_999"];
$b=new LyricsFormatSink;LyricsCommand::send($b,$source);$p=$b->requests[0]['post'];$html=json_decode($p['rich_message'],true)['html'];
formatCheck(count($b->requests)===1&&str_ends_with($b->requests[0]['url'],'/sendRichMessage'),'short record uses real rich transport, not plain/sanitized message');
formatCheck(str_contains($html,'<h3>🎵 Fixture &lt;b&gt;Song&lt;/b&gt; &amp; "Title"</h3>')&&str_contains($html,'<b>Fixture &amp; Artist</b>'),'title/artist styled with literal provider metadata');
formatCheck(str_contains($html,'<i>Studio &lt;Live&gt; · 3:58</i>'),'album and readable m:ss metadata');
formatCheck(!str_contains($html,'https://')&&!str_contains($html,'/api/')&&str_contains($html,'<footer>LRCLIB</footer>'),'attribution has no API address');
formatCheck(str_contains($html,'first line<br>第二行 🎸<br><br>Literal &lt;b&gt;verse&lt;/b&gt; &amp; &amp;lt;tag&amp;gt;'),'line/stanza boundaries and literal entities survive real rich transport');
formatCheck(!str_contains($html,'<details>')&&!str_contains($html,'<pre>'),'lyrics remain readable, not hidden or monospaced');
formatCheck(json_decode($p['reply_parameters'],true)['message_id']===42&&$p['chat_id']===-100123,'rich card preserves reply and destination');
$extract=static function(array $requests):string{
 $text='';foreach($requests as $r){$html=json_decode($r['post']['rich_message'],true)['html'];preg_match('~<hr>\n(.*)\n<footer>~s',$html,$m);$text.=html_entity_decode(str_replace('<br>',"\n",$m[1]),ENT_QUOTES|ENT_HTML5,'UTF-8');}return $text;
};
formatCheck($extract($b->requests)===$source['lyrics'],'actual rich body exactly matches all source characters');
$b=new LyricsFormatSink;$long=$source;$long['lyrics']=str_repeat("Self-authored <b>not markup</b> & 日本語 👩‍🎤\n\n",700);LyricsCommand::send($b,$long);
formatCheck(count($b->requests)>1,'long escaped Unicode source split into bounded rich parts');
foreach($b->requests as $i=>$r){$html=json_decode($r['post']['rich_message'],true)['html'];formatCheck(strlen($html)<15000,'rich payload stays below conservative transport bound');formatCheck(($i===0)===isset($r['post']['reply_parameters']),'only first part replies to source');formatCheck(str_contains($html,'Part '.($i+1).'/'.count($b->requests)),'continuation has localized part number');}
formatCheck($extract($b->requests)===$long['lyrics'],'long display preserves every character in order, once');
$b=new LyricsFormatSink;$newlineHeavy=$source;$newlineHeavy['lyrics']=str_repeat("&\n",10000);LyricsCommand::send($b,$newlineHeavy);
formatCheck(max(array_map(fn($r)=>strlen(json_decode($r['post']['rich_message'],true)['html']),$b->requests))<15000&&$extract($b->requests)===$newlineHeavy['lyrics'],'newline/entity expansion is included in payload budget');
$b=new LyricsFormatSink;$b->failRich=true;LyricsCommand::send($b,$source);$fallback=$b->requests[1]['post'];
formatCheck(isset($fallback['text'])&&str_contains($fallback['text'],'Literal <b>verse</b> & &lt;tag&gt;'),'transport failure preserves literal source with existing plain fallback');
formatCheck($fallback['reply_to_message_id']===42&&!str_contains($fallback['text'],'/api/'),'fallback retains reply and omits API URL');
foreach(['instrumental','lyrics_missing'] as $status){$b=new LyricsFormatSink;LyricsCommand::send($b,array_replace($source,['status'=>$status]));$html=json_decode($b->requests[0]['post']['rich_message'],true)['html'];formatCheck(!str_contains($html,'SELF_AUTHORED_FIXTURE')&&!str_contains($html,'/api/'),'non-text record status '.$status.' is honest and formatted');}
$b=new LyricsFormatSink;LyricsCommand::send($b,['status'=>'candidates','candidates'=>[['record_id'=>501,'artist'=>'Fixture','title'=>'Song','album'=>'Album','duration'=>238,'script'=>'latin'],['record_id'=>502,'artist'=>'Cover Artist','title'=>'Song','album'=>'Cover','duration'=>220,'script'=>'latin']]]);$p=$b->requests[0]['post'];$html=json_decode($p['rich_message'],true)['html'];formatCheck(str_contains($html,'<br>/lyrics_id_501<br><br><b>Cover Artist')&&str_contains($html,'<br>/lyrics_id_502<br>')&&!str_contains($html,'<code>'),'candidate choices are separate rich blocks with command text on its own line');
$b=new LyricsFormatSink;$many=[];for($i=0;$i<8;$i++)$many[]=array_replace($source,['record_id'=>600+$i,'artist'=>str_repeat('<b>&',100),'title'=>str_repeat('<i>&',100),'album'=>str_repeat('&<p>',100)]);LyricsCommand::send($b,['status'=>'candidates','candidates'=>$many]);
formatCheck(count($b->requests)>1&&max(array_map(fn($r)=>strlen(json_decode($r['post']['rich_message'],true)['html']),$b->requests))<15000,'long escaped candidate metadata packs into bounded cards');
formatCheck(count(array_filter($b->requests,fn($r)=>isset($r['post']['reply_parameters'])))===1,'multi-card choices reply only once');
$all=implode('',array_map(fn($r)=>json_decode($r['post']['rich_message'],true)['html'],$b->requests));preg_match_all('~/lyrics_id_([0-9]+)~',$all,$ids);formatCheck(array_map('intval',$ids[1])===range(600,607),'candidate splitting preserves full commands and order exactly once');
foreach(['ru'=>'Часть 1/2','en'=>'Part 1/2','es'=>'Parte 1/2'] as $lang=>$expected)formatCheck(Localization::text('lyrics.part',['current'=>1,'total'=>2],$lang)===$expected,'part label translated in '.$lang);
echo 'lyrics_format_checks='.$checks.PHP_EOL;
