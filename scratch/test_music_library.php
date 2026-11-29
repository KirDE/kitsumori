<?php
declare(strict_types=1);
namespace JamesHeinrich\GetID3 { class GetID3 { public function analyze($path) { return ['playtime_seconds'=>123]; } } }
namespace {
$base=dirname(__DIR__);
foreach (['Helpers/StringsHelper.php','Helpers/RuntimeConfig.php','BabymetalSongs.php','Bot.php','IncomingMessage.php','Helpers/Music.php','Modules/Module.php','Modules/MusicModule.php'] as $f) require_once $base.'/'.$f;
use kirde\KobametalBot\BabymetalSongs;
use kirde\KobametalBot\Bot;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Modules\MusicModule;
class LibraryBot extends Bot {
 public array $audio=[];public array $messages=[];public string $answer='';public int $queries=0;
 public function __construct(){}
 public function t(string $key,array $parameters=[],int|string|null $chatId=null):string{return $key;}
 public function sendMessage($text,$param=[]){$this->messages[]=$text;}
 public function sendAudio($audio,$param=[]){$this->audio[]=$audio;}
 public function getModule(string $name): ?\kirde\KobametalBot\Modules\Module {return new LibraryAi($this);}
}
class LibraryAi extends \kirde\KobametalBot\Modules\Module {
 public function getName():string{return 'ai';}public function getCommands():array{return [];}public function getDescription():string{return '';}
 public function handle(IncomingMessage $message,array $params):void{}
 public function query($request,$fixed){$this->bot->queries++;return $this->bot->answer;}
}
$n=0;function check($ok,$label){global $n;if(!$ok)throw new \RuntimeException($label);$n++;}
$tmp=sys_get_temp_dir().'/music-library-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/runtime');mkdir($tmp.'/runtime/songs');mkdir($tmp.'/runtime/songs/Album');mkdir($tmp.'/code');mkdir($tmp.'/code/songs');
$cwd=getcwd();$vars=[];foreach(['BOT_PLATFORM_CONFIG_FILE','BOT_CONFIG_FILE','BOT_ID'] as $v)$vars[$v]=getenv($v);
try {
 chdir($tmp.'/code');file_put_contents('songs/Wrong.mp3','fixture');
 $config=$tmp.'/config.php';file_put_contents($config,'<?php return '.var_export(['runtimeRoot'=>$tmp.'/runtime'],true).';');putenv('BOT_PLATFORM_CONFIG_FILE='.$config);
 check(BabymetalSongs::songFiles()===[],'empty runtime does not fall back to code songs');check(BabymetalSongs::songFile()===null,'empty random is safe');
 $b=new LibraryBot();$m=new MusicModule($b);$msg=new IncomingMessage('fixture',json_encode(['message'=>['message_id'=>1,'text'=>'/m monochrom','chat'=>['id'=>-123,'type'=>'supergroup'],'from'=>['id'=>1]] ]));
 $m->handle($msg,['monochrom']);check($b->messages===['common.music_unavailable'] && $b->queries===0 && $b->audio===[],'empty library never calls AI/upload');
 $track=$tmp.'/runtime/songs/Album/BABYMETAL - Monochrome.mp3';file_put_contents($track,'fixture');$flac=$tmp.'/runtime/songs/Album/Other.FLAC';file_put_contents($flac,'fixture');file_put_contents($tmp.'/runtime/songs/ignored.txt','fixture');
 $files=BabymetalSongs::songFiles();check(count($files)===2 && in_array($track,$files,true) && in_array($flac,$files,true),'recursive MP3/FLAC runtime paths');
 foreach(['monochrom','MONOCHROME'] as $query){$m->handle($msg,[$query]);check(end($b->audio)===$track,'title fragment/case selects existing track');}check($b->queries===0,'simple matching avoids AI');
 $m->handle($msg,[]);check(in_array(end($b->audio),$files,true),'random selects library file');
 foreach(['https://example.com/a.mp3',$config,'invented.mp3','',"```\n$track\n```",'songs/Wrong.mp3'] as $answer){$b->answer=$answer;$before=count($b->audio);$m->handle($msg,['unmatched alias']);check(count($b->audio)===$before && end($b->messages)==='common.music_not_found','invalid model output blocked');}
 $b->answer=" $flac\n";$m->handle($msg,['unmatched alias']);check(end($b->audio)===$flac,'exact allowlisted AI path accepted');
 unlink($track);unlink($flac);unlink($tmp.'/runtime/songs/ignored.txt');rmdir($tmp.'/runtime/songs/Album');rmdir($tmp.'/runtime/songs');check(BabymetalSongs::songFiles()===[],'missing directory safe');
 putenv('BOT_PLATFORM_CONFIG_FILE='.$tmp.'/absent.php');check(BabymetalSongs::songFiles()===['songs/Wrong.mp3'],'legacy no-config library preserved');
 echo "Music library checks: $n passed\n";
} finally {
 chdir($cwd);foreach($vars as $v=>$value)putenv($value===false?$v:$v.'='.$value);
 $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($tmp);
}
}
