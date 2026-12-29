<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\Instagram;
use kirde\KobametalBot\Helpers\SocialMediaV3 as V3;
$n=0;
function v3check(bool $condition,string $message):void{global $n;if(!$condition)throw new RuntimeException($message);$n++;}
v3check(!defined(Instagram::class.'::USED_API_KEYS'),'no embedded fallback keys');
$config=['instaDownloaderRapidApiKeys'=>[' old ','working','working','',null,42]];
v3check(Instagram::configuredApiKeys($config)===['old','working'],'list deduplicated and validated');
v3check(Instagram::selectApiKey($config,'removed')==='old','removed persisted key cannot override config');
v3check(Instagram::selectApiKey($config,'working')==='working','working allowed persisted key reused');
v3check(Instagram::selectApiKey(['instaDownloaderRapidApiKey'=>'legacy'])==='','legacy single key not used');
v3check(Instagram::configuredApiKeys(['instaDownloaderRapidApiKeys'=>'invalid'])===[],'malformed config fails closed');
foreach(['https://youtu.be/jNQXAC9IVRw','https://www.youtube.com/shorts/jNQXAC9IVRw','https://www.youtube.com/watch?v=jNQXAC9IVRw'] as $url)v3check(str_contains(V3::requestUrl($url),'/youtube/v3/video/details?videoId=jNQXAC9IVRw'),'youtube canonical routing');
v3check(str_contains(V3::requestUrl('https://instagram.com/p/Ab_c-1/'),'/instagram/v3/media/post/details?shortcode=Ab_c-1'),'instagram shortcode routing');
v3check(str_contains(V3::requestUrl('https://facebook.com/share/r/abc/'),'/facebook/v3/post/details?url='),'facebook share links retained');
v3check(str_contains(V3::requestUrl('https://vm.tiktok.com/abc/'),'/tiktok/v3/post/details?url='),'tiktok short links retained');
foreach(['https://youtube.com.evil.test/watch?v=jNQXAC9IVRw','https://instagram.com/stories/user/0/','https://instagram.com/stories/user/not-an-id/','https://instagram.com/stories/user/123456789012345678901/','https://youtube.com/watch?v=bad'] as $url)v3check(V3::requestUrl($url)===null,'unsupported URL rejected locally');
// Exact base-64 ID routing, including values beyond signed 64-bit integers.
foreach (['123'=>'B7','9007199254740993'=>'gAAAAAAAB','18446744073709551615'=>'P__________'] as $id=>$shortcode) {
    $route=V3::requestUrl('https://www.instagram.com/stories/fixture.user/'.$id.'/?utm_source=share');
    parse_str((string)parse_url($route,PHP_URL_QUERY),$params);
    v3check(($params['shortcode']??null)===$shortcode && !isset($params['username']),'story uses exact ID without numeric precision loss or author feed');
}
$video=['label'=>'1080p','url'=>'https://media.example/video','metadata'=>['mime_type'=>'video/mp4; codecs="avc1.640028"','width'=>1920,'height'=>1080,'has_audio'=>false,'content_length'=>2000]];
$audio=['label'=>'high','url'=>'https://media.example/audio','metadata'=>['mime_type'=>'audio/mp4','has_audio'=>true,'bitrate'=>128000]];
$photo=fn($size)=>['label'=>'photo','url'=>'https://media.example/photo'.$size,'metadata'=>['width'=>$size,'height'=>$size]];
$fixture=['error'=>null,'contents'=>[['images'=>[$photo(100),$photo(1000)]],['videos'=>[$video],'audios'=>[$audio],'images'=>[$photo(500)]]],'metadata'=>['title'=>'caption']];
$storyFixture=$fixture;$storyFixture['contents']=[$fixture['contents'][1]];
$storyFixture['metadata']['additionalData']['pk']='123';
$storyUrl='https://instagram.com/stories/fixture.user/123/';
v3check(V3::normalize($storyFixture,200,0,$storyUrl)['success'],'exact single story is accepted');
$wrong=$storyFixture;$wrong['metadata']['additionalData']['pk']='124';
v3check(!V3::normalize($wrong,200,0,$storyUrl)['success'],'different story ID cannot be published');
$wrong=$storyFixture;unset($wrong['metadata']['additionalData']['pk']);
v3check(!V3::normalize($wrong,200,0,$storyUrl)['success'],'unverified story ID cannot be published');
$wrong=$storyFixture;$wrong['contents'][]=$wrong['contents'][0];
v3check(!V3::normalize($wrong,200,0,$storyUrl)['success'],'whole story reel cannot be published');
$photoStory=$storyFixture;$photoStory['contents']=[$fixture['contents'][0]];
v3check(count(V3::normalize($photoStory,200,0,$storyUrl)['images'])===1,'single photo story retained');
$m=V3::normalize($fixture,200);
v3check($m['success']&&$m['title']==='caption'&&count($m['links'])===2,'v3 envelope adapted');
v3check($m['images']===['https://media.example/photo1000']&&$m['image_slides']===[0],'best photo only and video covers suppressed');
$silent=V3::normalize(['contents'=>[['videos'=>[$video]]]],200);
v3check(Instagram::buildVideoDownloadPlans($silent['links'])[0]['kind']==='ready','originally silent video remains downloadable');
$plans=Instagram::buildVideoDownloadPlans($m['links']);v3check($plans[0]['kind']==='assemble'&&$plans[0]['height']===1080,'v3 h264 video plus audio assembled');
v3check($m['links'][0]['slide']===1&&$m['links'][0]['contentLength']===2000,'slide and size retained');
$t=V3::normalize(['contents'=>[['images'=>[$photo(1),$photo(2)]]]],200,0,'https://www.tiktok.com/@user/photo/123');v3check(count($t['images'])===2,'TikTok slideshow photos retained');
foreach(['not_found','unavailable','signin_required','age_restricted'] as $code){$e=V3::normalize(['error'=>['code'=>$code,'message'=>'source rejected']],200);v3check($e['unsupported']&&!$e['success'],'documented content rejection quiet');}
foreach([V3::normalize(['message'=>'Endpoint does not exist'],404),V3::normalize(['error'=>['code'=>'operation_timeout']],200),V3::normalize(null,0,28)] as $e)v3check(empty($e['unsupported'])&&!$e['success'],'technical error not silenced');
$render=['label'=>'1080p','renderConfig'=>['executionUrl'=>'https://render.example/start','sseStatusUrl'=>'https://render.example/events'],'metadata'=>['height'=>1080,'has_audio'=>true]];
$r=V3::normalize(['contents'=>[['videos'=>[$video],'audios'=>[$audio],'renderableVideos'=>[$render,['error'=>'plan limit']]]]],200);
v3check(count($r['links'])===3&&isset($r['links'][2]['renderConfig']),'render fallback retained and errors ignored');
$opaque=$r['links'][2];$opaque['link']='https://render.example/source-vp09-config';
v3check(count(Instagram::buildVideoDownloadPlans([$opaque]))===1,'opaque render source URL is not output codec evidence');
foreach(Instagram::buildVideoDownloadPlans($r['links']) as $plan)if($plan['kind']==='assemble')v3check(!isset($plan['video']['renderConfig']),'render config never used as raw stream');

$temp=tempnam(sys_get_temp_dir(),'v3-config-');file_put_contents($temp,'<?php return '.var_export($config,true).';');putenv('BOT_CONFIG_FILE='.$temp);
class V3TestBot {public array $saved=[];public function getState($x){return 'removed';}public function setState($x,$v){$this->saved[$x]=$v;}}
class V3TestDownloader extends Instagram {
 public array $calls=[];public array $responses=[];
 public function log($x){}
 protected function throttleMetadata():void{}
 protected function requestMetadata(string $url, string $key): array {
    $this->calls[] = $key;
    [$body, $status, $error] = $this->responses[$key];
    return [json_encode($body, JSON_THROW_ON_ERROR), $status, $error];
 }
}
try{
 $b=new V3TestBot();$d=new V3TestDownloader('https://instagram.com/p/fixture/',$b);
 $d->responses=['old'=>[['message'=>'Endpoint does not exist'],404,0],'working'=>[$fixture,200,0]];
 v3check($d->getMeta()['success']&&$d->calls===['old','working'],'actual v3 request rotates past old-version key');
 v3check(($b->saved['instaDownloaderRapidApiKey']??null)==='working','only successful key persisted');
 $d=new V3TestDownloader('https://instagram.com/p/fixture/',$b);$d->responses=['old'=>[['message'=>'MONTHLY quota exceeded'],429,0],'working'=>[['message'=>'MONTHLY quota exceeded'],429,0]];
 v3check(!$d->getMeta()['success']&&count($d->calls)===2,'exhausted key pool bounded, no recursion');
 $d=new V3TestDownloader('https://instagram.com/p/fixture/',$b);$d->responses=['old'=>[['error'=>['code'=>'not_found','message'=>'gone']],404,0]];
 v3check($d->getMeta()['unsupported']&&$d->calls===['old'],'missing content does not burn key pool');
 $d=new V3TestDownloader('https://instagram.com/p/fixture/',$b);$d->responses=['old'=>[['message'=>'per second rate limit'],429,0]];
 v3check(!$d->getMeta()['success']&&$d->calls===['old'],'per-second throttling does not rotate keys');
}finally{unlink($temp);}
echo 'social_media_v3_checks='.$n.' passed'.PHP_EOL;
