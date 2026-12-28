<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\{Bot,ChatActions};
class KeywordFixture extends Bot {
 public array $sent=[];
 public function __construct(private array $profile){}
 public function themeProfile(int|string|null $chatId=null):array{return $this->profile;}
 public function sendMessage($text,$params=[]){$this->sent[]=$text;}
}
$a=new KeywordFixture(['keywords'=>[['keywords'=>['fixture'],'reply'=>'https://example.invalid/a','match'=>'exact']]]);
$b=new KeywordFixture(['keywords'=>[['keywords'=>['fixture'],'reply'=>'https://example.invalid/b','match'=>'exact']]]);
foreach([$a,$b] as $bot)(new ChatActions($bot))->keywordCheck('fixture');
if($a->sent!==['https://example.invalid/a']||$b->sent!==['https://example.invalid/b'])throw new RuntimeException('external keyword maps isolated');
$c=new KeywordFixture([]);(new ChatActions($c))->keywordCheck('fixture');if($c->sent)throw new RuntimeException('no built-in keyword replies');
echo "Configured keyword replies passed.\n";
