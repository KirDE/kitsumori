<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\{Bot,IncomingMessage};
final class RegistrationDb {
 public function __construct(public PDO $pdo){}
 private function where(array $where):array{$args=[];$parts=[];foreach($where['AND'] as $k=>$v){$parts[]=$k.'=?';$args[]=$v;}return [implode(' AND ',$parts),$args];}
 public function has($table,$where):bool{[$sql,$args]=$this->where($where);$s=$this->pdo->prepare('SELECT 1 FROM '.$table.' WHERE '.$sql);$s->execute($args);return (bool)$s->fetchColumn();}
 public function get($table,$columns,$where){[$sql,$args]=$this->where($where);$s=$this->pdo->prepare('SELECT '.implode(',',$columns).' FROM '.$table.' WHERE '.$sql);$s->execute($args);return $s->fetch(PDO::FETCH_ASSOC);}
 public function insert($table,$data):void{foreach($data as &$value)if($value instanceof \Medoo\Raw)$value=gmdate('Y-m-d H:i:s');unset($value);$s=$this->pdo->prepare('INSERT INTO '.$table.' ('.implode(',',array_keys($data)).') VALUES ('.implode(',',array_fill(0,count($data),'?')).')');$s->execute(array_values($data));}
 public function update($table,$data,$where):void{[$sql,$args]=$this->where($where);$s=$this->pdo->prepare('UPDATE '.$table.' SET '.implode(',',array_map(fn($k)=>$k.'=?',array_keys($data))).' WHERE '.$sql);$s->execute(array_merge(array_values($data),$args));}
}
final class RegistrationBot extends Bot {
 public array $notices=[];
 public function __construct(public RegistrationDb $fixture){$this->db=$fixture;$this->botName='@Example_Assistant_Bot';(new ReflectionProperty(Bot::class,'config'))->setValue($this,['dbPrefix'=>'','botProfile'=>'assistant','registrationNoticeRecipient'=>70001]);}
 public function t(string $key,array $parameters=[],int|string|null $chatId=null):string{return $key.' '.json_encode($parameters,JSON_UNESCAPED_UNICODE);}
 public function sendMessage($text,$params=[]){$this->notices[]=[$text,$params];return ['ok'=>true,'result'=>['message_id'=>1]];}
 public function log($text){}
 public function event(bool $callback,int $user=10):void{
  $from=['id'=>$user,'first_name'=>'Fixture','is_bot'=>false];$m=['message_id'=>20,'chat'=>['id'=>-100001,'type'=>'supergroup','title'=>'Fixture group'],'from'=>$from,'text'=>'hello'];
  $data=$callback?['callback_query'=>['id'=>'fixture','from'=>$from,'message'=>array_replace($m,['from'=>['id'=>99,'is_bot'=>true]]),'data'=>'cs|fixture']]:['message'=>$m];
  $this->incomingMessage=new IncomingMessage('fixture',json_encode($data));
 }
}
$pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE bot_users (bot_name TEXT,user_id INTEGER,user_first_name TEXT,user_last_name TEXT,user_username TEXT,reg_date TEXT)');
$pdo->exec('CREATE TABLE bot_settings (bot_name TEXT,user_id INTEGER,setting TEXT,value TEXT)');
$bot=new RegistrationBot(new RegistrationDb($pdo));$checks=0;
function rc(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
$bot->event(true);$bot->register();
rc(count($bot->notices)===1,'first callback notifies');
rc($bot->notices[0][1]===['chatId'=>70001],'recipient unchanged');
rc($bot->db->has('bot_users',['AND'=>['bot_name'=>$bot->botName,'user_id'=>10]])&&!$bot->db->has('bot_users',['AND'=>['bot_name'=>$bot->botName,'user_id'=>99]]),'callback actor registered, not panel sender');
$bot->register();$bot->event(false);$bot->register();rc(count($bot->notices)===1,'redelivery and following message do not notify again');
$bot->db->insert('bot_users',['bot_name'=>$bot->botName,'user_id'=>11,'user_first_name'=>'Cached']);
$bot->event(true,11);$bot->register();rc(count($bot->notices)===2,'cached member profile does not hide first real interaction');
$bot->event(false,12);$bot->register();rc(count($bot->notices)===3,'first message still notifies');
$bot->incomingMessage->data['message']['from']['first_name']='Updated';$bot->register();
rc(count($bot->notices)===3&&$bot->db->get('bot_users',['user_first_name'],['AND'=>['bot_name'=>$bot->botName,'user_id'=>12]])['user_first_name']==='Updated','returning user profile updated without repeat notice');
$bot->event(true,13);$bot->db->insert('bot_users',['bot_name'=>$bot->botName,'user_id'=>13,'user_first_name'=>'Legacy']);$bot->getSettings(13);$bot->register();rc(count($bot->notices)===3,'existing interaction rows prevent migration notification flood');
$bot->incomingMessage=new IncomingMessage('fixture',json_encode(['callback_query'=>['from'=>['id'=>14],'inline_message_id'=>'no-chat']]));$bot->register();rc(count($bot->notices)===3,'callback with no source chat does not create an invalid notification');
echo 'registration_checks='.$checks.' passed'.PHP_EOL;
