<?php
declare(strict_types=1);
require_once __DIR__.'/../Instagram.php';require_once __DIR__.'/../Helpers/SocialMediaV3.php';
use kirde\KobametalBot\Instagram;use kirde\KobametalBot\Helpers\SocialMediaV3;
$data=['contents'=>[['videos'=>[['url'=>'https://example.test/video','label'=>'720p','metadata'=>['height'=>720,'has_audio'=>false,'mime_type'=>'video/mp4; codecs="avc1"']]],'audios'=>[
 ['url'=>'https://example.test/english','metadata'=>['mime_type'=>'audio/mp4','bitrate'=>130384,'is_original'=>false,'is_auto_dubbed'=>true,'language'=>'en-US']],
 ['url'=>'https://example.test/original','metadata'=>['mime_type'=>'audio/mp4','bitrate'=>130381,'is_original'=>true,'language'=>'ja','audio_track'=>['id'=>'ja.4']]],
 ['url'=>'https://example.test/original-low','metadata'=>['mime_type'=>'audio/mp4','bitrate'=>50000,'is_original'=>true,'language'=>'ja']],
]]]];
$links=SocialMediaV3::normalize($data,200,0,'https://www.youtube.com/watch?v=abcdefghijk')['links'];
$links[]=['link'=>'https://example.test/unknown-ready','height'=>1080];
$plans=Instagram::buildVideoDownloadPlans($links);
if(($plans[0]['audio']['language']??'')!=='ja'||($plans[0]['audio']['bitrate']??0)!==130381)throw new RuntimeException('Original must win');
foreach($plans as $p)if(($p['kind']??'')!=='assemble'||!($p['audio']['is_original']??false))throw new RuntimeException('Dub/unknown ready fallback');
if(count(array_filter($plans,fn($p)=>($p['audio']['link']??'')==='https://example.test/original-low'))===0)throw new RuntimeException('Original quality fallback lost');
$single=Instagram::buildVideoDownloadPlans([['link'=>'https://example.test/only','height'=>720]]);
if(($single[0]['kind']??'')!=='ready')throw new RuntimeException('Unknown single track must remain supported');
echo "PASS: metadata preserved; original beats higher-bitrate dub; remux unknown ready; original-only fallbacks; single track unchanged\n";

$readyOriginal=Instagram::buildVideoDownloadPlans([
 ['link'=>'https://example.test/ready-original','height'=>360,'is_original'=>true],
 ['link'=>'https://example.test/ready-dub','height'=>1080,'is_auto_dubbed'=>true],
 ['link'=>'https://example.test/dub','hasVideo'=>false,'is_auto_dubbed'=>true,'bitrate'=>999999],
]);
if(count($readyOriginal)!==1||($readyOriginal[0]['link']['link']??'')!=='https://example.test/ready-original')throw new RuntimeException('Ready-only original lost to a dub');
echo "PASS: original available only as ready media excludes dubbed assembly and ready fallbacks\n";
