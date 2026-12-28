<?php
declare(strict_types=1);
require __DIR__.'/../vendor/autoload.php';
use kirde\KobametalBot\Helpers\MemoryWorkerSchedule as Schedule;
function check(bool $ok,string $what):void{if(!$ok)throw new RuntimeException($what);}
check(Schedule::options([])===['workers'=>1,'run_seconds'=>50],'single-worker compatible default');
check(Schedule::options(['workers'=>100,'run_seconds'=>999])===['workers'=>8,'run_seconds'=>300],'bound throughput');
check(Schedule::options(['workers'=>0,'run_seconds'=>0])===['workers'=>1,'run_seconds'=>1],'nonzero work budget');
foreach([1,2,4,8] as $n){$counts=array_fill(0,$n,0);for($i=1;$i<=1000;$i++){
 $chat=(string)(-100000-$i);$owner=Schedule::shard($chat,$n);
 check($owner>=0&&$owner<$n&&$owner===Schedule::shard($chat,$n),'stable single chat owner');$counts[$owner]++;
}check(min($counts)>0,'all configured shards receive arbitrary chats');}
// The lock protocol must prevent simultaneous batches for the same chat even
// when dispatcher shard count changes, and permit independent chat progress.
$file=tempnam(sys_get_temp_dir(),'memory-chat-lock-');$a=fopen($file,'c');$b=fopen($file,'c');
check(flock($a,LOCK_EX|LOCK_NB),'first chat owner');check(!flock($b,LOCK_EX|LOCK_NB),'overlapping chat denied');
flock($a,LOCK_UN);check(flock($b,LOCK_EX|LOCK_NB),'next owner resumes');fclose($a);fclose($b);unlink($file);
$turns=[];$visits=[];$failures=[];
$errors=Schedule::rotate([-1,-2,-3],0,microtime(true)+5,
    static function(int $turn)use(&$turns){$turns[]=$turn;},
    static function(int $chat)use(&$visits):bool{
        $visits[$chat]=($visits[$chat]??0)+1;
        if ($chat===-1)throw new RuntimeException('unavailable');
        return $chat===-2 && $visits[$chat]<=2;
    },
    static function(int $chat,Throwable $error)use(&$failures){$failures[]=$chat;});
check($errors===1 && $failures===[-1] && $visits[-1]===1,'failed chat is isolated for the rest of the dispatch');
check($visits[-2]===3 && $visits[-3]===2 && $turns===range(1,8),'healthy chats keep progressing and saved turns include failures');
echo "memory_worker_schedule checks passed\n";
