<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\{Bot,Instagram,IncomingMessage};
use kirde\KobametalBot\Helpers\{ChatSettings,SocialMediaV3,RuntimePolicy,BotProfile};
use kirde\KobametalBot\Modules\InstagramModule;
$n=0;function extendedCheck(bool $ok,string $why):void{global $n;if(!$ok)throw new RuntimeException($why);$n++;}
class ExtendedBot extends Bot {
 public array $flags=[];
 public function __construct(){$this->chatId=-123;$this->messageId=1;}
 public function chatMediaEnabled(string $url,int|string|null $chatId=null,int $createdAt=0):bool{return $this->flags[ChatSettings::mediaFeature($url)]??true;}
 public function log($x){}
}
$b=new ExtendedBot();$module=new InstagramModule($b);
$msg=fn($url)=>new IncomingMessage('extended',json_encode(['message'=>['message_id'=>1,'chat'=>['id'=>-123,'type'=>'supergroup'],'from'=>['id'=>123],'text'=>$url]]));
$cases=[
 'https://x.com/user/status/1234567890'=>'media_twitter',
 'https://twitter.com/user/status/1234567890/video/1?foo=bar'=>'media_twitter',
 'https://mobile.twitter.com/user/status/1234567890'=>'media_twitter',
 'https://x.com/i/web/status/1234567890/photo/2'=>'media_twitter',
 'https://t.co/abcd123'=>'media_twitter',
 'https://www.pinterest.com/pin/123456789/'=>'media_pinterest',
 'https://in.pinterest.com/pin/123456789/'=>'media_pinterest',
 'https://pinterest.co.uk/pin/123456789/'=>'media_pinterest',
 'https://pinterest.de/pin/123456789/'=>'media_pinterest',
 'https://pin.it/AbCd123'=>'media_pinterest',
];
foreach($cases as $url=>$feature){
 extendedCheck(ChatSettings::mediaFeature($url)===$feature,'right DB feature');
 extendedCheck($module->shouldHandle($msg($url)),'valid media URL accepted');
 $api=SocialMediaV3::requestUrl($url);extendedCheck(str_contains($api,$feature==='media_twitter'?'/twitter/v3/post/details?':'/pinterest/v3/pin/details?'),'right v3 endpoint');
 if($feature==='media_twitter')extendedCheck(!str_contains($api,'renderableFormats'),'Twitter does not receive unsupported render params');
 $b->flags[$feature]=false;extendedCheck(!$module->shouldHandle($msg($url)),'DB opt-out prevents download');$b->flags=[];
}
foreach(['https://x.com/user','https://twitter.com/search?q=test','https://pinterest.com/user/board/','https://pinterest.com.evil.test/pin/123/','https://x.com.evil.test/u/status/123'] as $url)extendedCheck(!$module->shouldHandle($msg($url)),'non-media or spoofed host ignored');
foreach(['https://token@x.com/u/status/123','https://x.com:8443/u/status/123','file:///x.com/u/status/123'] as $url)extendedCheck(SocialMediaV3::requestUrl($url)===null,'credential/port/scheme URL rejected');
foreach(['invalid_url','invalid_platform_url'] as $code){$invalid=SocialMediaV3::normalize(['error'=>['code'=>$code,'message'=>'not a media post']],200);extendedCheck($invalid['unsupported'],'non-media short-link destination quietly skipped');}
$pinPhoto=SocialMediaV3::normalize(['contents'=>[['images'=>[['url'=>'https://media.example/photo.jpg','metadata'=>['width'=>100,'height'=>100]]],'renderableVideos'=>[['error'=>'No HLS playlist']]]]],200);
extendedCheck(count($pinPhoto['images'])===1,'photo pin retained when requested rendering is unavailable');
$text=SocialMediaV3::normalize(['error'=>null,'contents'=>[],'metadata'=>['post'=>['isTextOnly'=>true]]],200);
extendedCheck(!$text['success']&&$text['unsupported'],'text-only tweet quietly skipped');
$gif=['url'=>'https://media.example/gif.mp4','label'=>'720p','metadata'=>['has_audio'=>false,'mime_type'=>'video/mp4; codecs="avc1"','height'=>720]];
$fixture=['error'=>null,'contents'=>[['images'=>[['url'=>'https://media.example/one.jpg','metadata'=>['width'=>100,'height'=>100]]]],['videos'=>[$gif,['url'=>'https://media.example/playlist.m3u8','label'=>'HLS','metadata'=>['mime_type'=>'application/vnd.apple.mpegurl']]]]],'metadata'=>['title'=>'fixture']];
$r=SocialMediaV3::normalize($fixture,200,0,'https://x.com/u/status/123');
extendedCheck(count($r['images'])===1&&count($r['links'])===1,'mixed tweet attachments retained, raw HLS excluded');
extendedCheck($r['links'][0]['slide']===1&&$r['image_slides']===[0],'display order retained');
extendedCheck(Instagram::buildVideoDownloadPlans($r['links'])[0]['kind']==='ready','silent Twitter GIF downloadable');
foreach(['default','assistant','community'] as $theme){$p=BotProfile::resolve(['botProfile'=>$theme]);extendedCheck($p['features']['media_twitter']&&$p['features']['media_pinterest'],'all bot themes offer both platforms');}
$legacy=['modules'=>['instagram'],'features'=>ChatSettings::defaults(0,[]),'ai'=>['enabled'=>true,'model'=>'gpt-6-luna','web_search'=>false,'images'=>false,'image_analysis'=>true],'activation_required'=>false];
unset($legacy['features']['media_twitter'],$legacy['features']['media_pinterest']);
$adapted=RuntimePolicy::forChat(['runtimePolicies'=>[0=>$legacy]],-1);
extendedCheck(!$adapted['runtimeSettings']['features']['media_twitter']&&!$adapted['runtimeSettings']['features']['media_pinterest'],'old DB row stays valid, new platforms OFF until DB initialization');
$mysql=getenv('KOBA_RUNTIME_MYSQL_TEST_CONFIG');
if($mysql){
 $c=require $mysql;$pdo=new PDO('mysql:host=localhost;dbname=ingress_missions;charset=utf8mb4',$c['dbUser'],$c['dbPass']);
 $sql=str_replace(['{{prefix}}','CREATE TABLE IF NOT EXISTS'],['np_','CREATE TEMPORARY TABLE IF NOT EXISTS'],file_get_contents(dirname(__DIR__).'/migrations/020_runtime_settings.sql'));$pdo->exec($sql);
 $q=$pdo->prepare('INSERT INTO np_bot_runtime_settings (bot_name,chat_id,config_json,revision) VALUES (?,?,?,?)');
 $q->execute(['fixture',0,json_encode($legacy),7]);$disabled=$legacy;$disabled['features']['media_twitter']=false;$q->execute(['disabled',0,json_encode($disabled),3]);$q->execute(['fixture',-55,json_encode(['features'=>['media_pinterest'=>false]]),2]);
 $migration=str_replace('{{prefix}}','np_',file_get_contents(dirname(__DIR__).'/migrations/021_twitter_pinterest_downloads.sql'));$pdo->exec($migration);
 $rows=$pdo->query('SELECT bot_name,chat_id,config_json,revision FROM np_bot_runtime_settings ORDER BY bot_name,chat_id')->fetchAll(PDO::FETCH_ASSOC);
 foreach($rows as $row){$policy=json_decode($row['config_json'],true);if((int)$row['chat_id']===0){extendedCheck($policy['features']['media_pinterest']===true,'migration initializes Pinterest boolean');extendedCheck($policy['features']['media_twitter']===($row['bot_name']==='fixture'),'migration preserves explicit opt-out');RuntimePolicy::validate($policy,true);}else{extendedCheck((int)$row['revision']===2&&$policy['features']['media_pinterest']===false,'chat override untouched');}}
 extendedCheck((int)$pdo->query('SELECT COUNT(*) FROM np_bot_runtime_settings_audit')->fetchColumn()===2,'migration audits defaults only');
 $pdo->exec($migration);extendedCheck((int)$pdo->query('SELECT COUNT(*) FROM np_bot_runtime_settings_audit')->fetchColumn()===2,'migration retry idempotent');
}
echo 'extended_download_checks='.$n.' passed'.PHP_EOL;
