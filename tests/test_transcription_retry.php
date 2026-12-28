<?php
declare(strict_types=1);
require_once __DIR__.'/../ChatGPT.php';
use kirde\KobametalBot\ChatGPT;
class RetryTranscriber extends ChatGPT {
 public static array $responses=[];public static array $paths=[];public static int $delays=0;
 protected static function transcriptionRequest(string $p,string $m,string $n):array{if(!is_file($p)||file_get_contents($p)!=='fixture-audio')throw new RuntimeException('Retry lost audio');self::$paths[]=$p;return array_shift(self::$responses);}
 protected static function transcriptionRetryDelay(int $n):void{self::$delays++;}
}
$cases=[
 'reset then success'=>[[[false,0,56],['{"text":"日本語の説明"}',200,0]],'日本語の説明',2],
 'server error then success'=>[[['{}',503,0],['{"text":"speech"}',200,0]],'speech',2],
 'permanent authentication'=>[[['{}',401,0]],'',1],
 'bad media'=>[[['{}',400,0]],'',1],
 'billing quota'=>[[['{}',429,0]],'',1],
 'silent audio'=>[[['{"text":""}',200,0]],'',1],
 'bounded reset failure'=>[[[false,0,56],[false,0,56],[false,0,56]],'',3],
];
foreach($cases as $label=>[$responses,$expected,$calls]){
 RetryTranscriber::$responses=$responses;RetryTranscriber::$paths=[];RetryTranscriber::$delays=0;
 $actual=RetryTranscriber::transcribeAudio('fixture-audio','audio/mpeg','clip.mp3');
 if($actual!==$expected||count(RetryTranscriber::$paths)!==$calls||RetryTranscriber::$delays!==$calls-1)throw new RuntimeException($label);
 foreach(RetryTranscriber::$paths as $path)if(is_file($path))throw new RuntimeException('Temporary audio leaked');
 echo "PASS: $label\n";
}
