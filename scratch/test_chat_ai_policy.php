<?php
declare(strict_types=1);
require __DIR__.'/../vendor/autoload.php';
use kirde\KobametalBot\Bot;
use kirde\KobametalBot\ChatGPT;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\{ChatAiPolicy,ChatAiConfig,ArchivedMedia,QuestionMedia,HistoryTools};
use kirde\KobametalBot\Modules\{Module,AiModule,QuestionModule,ChatModule,ImageModule,ImageEditModule,MemeModule,GameModule};

$checks=0;
function demand(bool $ok,string $label):void{global $checks;$checks++;if(!$ok){throw new RuntimeException('FAIL: '.$label);}echo 'PASS: '.$label."\n";}
$config=['chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>[-1001,7]]];
foreach([-999,8,-1001,7] as $id){$p=ChatAiPolicy::resolve($config,$id);$sol=in_array($id,[-1001,7],true);
    demand($p['enabled']&&$p['model']===($sol?'gpt-6.1-sol':'gpt-6-luna')&&$p['images']===$sol&&$p['web_search']===$sol,'destination-scoped profile '.$id);
}
demand(!ChatAiPolicy::resolve([],9)['active'],'absence of activation preserves legacy access');
demand(!ChatAiPolicy::resolve($config,0)['enabled'],'missing destination never gains access');
try{ChatAiPolicy::resolve(['chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>['-1001']]],-1001);demand(false,'invalid IDs rejected');}catch(RuntimeException){demand(true,'invalid IDs rejected without expensive fallback');}

class PolicyTransport extends ChatGPT{
    public static array $requests=[];public static bool $fail=false;
    public static function call($url,$data,int $timeoutSeconds=0){
        self::$requests[]=$data;
        if(self::$fail){return ['error'=>'fixture unavailable'];}
        $text=isset($data['text']['format'])?json_encode(['reply'=>'Fixture answer','memory_action'=>'none','memory'=>'']):'Fixture answer';
        return ['output'=>[['type'=>'message','role'=>'assistant','content'=>[['type'=>'output_text','text'=>$text]]]]];
    }
}
class PolicyAi extends AiModule{
    public array $providers=[];
    public function __construct(Bot $bot){Module::__construct($bot);}
    public function getProviderClass(?string $forcedProvider=null):string{$this->providers[]=parent::getProviderClass($forcedProvider);return PolicyTransport::class;}
}
class PolicyBot extends Bot{
    public array $sent=[];public int $downloads=0;public PolicyAi $ai;
    public function __construct(array $config){$this->botName='@fixture';$this->chatId=-999;$this->userId=7;$this->messageId=20;$this->adminIds=[7];
        (new ReflectionProperty(Bot::class,'config'))->setValue($this,$config);
        $this->db=new class{public function get(...$a){return null;}public function has(...$a){return false;}public function select(...$a){return [];}public function insert(...$a){}public function update(...$a){}};
        $this->ai=new PolicyAi($this);
    }
    public function getSettings($id){return [];}
    public function checkPermissions($function,$userId=null){return false;}
    public function getDbPrefix():string{return 'test_';}
    public function chatLocale(int|string|null $chatId=null):string{return 'en';}
    public function getModule(string $name):?Module{return $name==='ai'?$this->ai:null;}
    public function sendChatAction($action='typing',$param=[]){return true;}
    public function sendMessage($text,$param=[]){$this->sent[]=[$text,$param];return [];}
    public function log($text,$filename=null):void{}
    public function downloadImage($fileId){$this->downloads++;throw new RuntimeException('Unexpected download');}
    public function downloadFileToPath($id,string $path,int $maxBytes=0):bool{$this->downloads++;throw new RuntimeException('Unexpected download');}
}
$bot=new PolicyBot($config);$ai=$bot->ai;
$dir=sys_get_temp_dir().'/koba-policy-'.bin2hex(random_bytes(6));mkdir($dir);mkdir($dir.'/logs');$cwd=getcwd();chdir($dir);
try{
    foreach(['gemini','qwen','chatgpt'] as $forced){$ai->query('Hello','',$forced,'gpt-6-astra');$r=end(PolicyTransport::$requests);
        demand($r['model']==='gpt-6-luna'&&$r['tools']===[],'forced provider/model cannot escalate Luna: '.$forced);
        demand(end($ai->providers)===ChatGPT::class,'Luna never selects an external fallback: '.$forced);
    }
    $schema=['type'=>'object','properties'=>['reply'=>['type'=>'string'],'memory_action'=>['type'=>'string'],'memory'=>['type'=>'string']],'required'=>['reply','memory_action','memory'],'additionalProperties'=>false];
    $result=$ai->queryStructured('Hello','',$schema,'fixture','gemini','gpt-6-astra');$r=end(PolicyTransport::$requests);
    demand(($result['reply']??'')==='Fixture answer'&&$r['model']==='gpt-6-luna'&&$r['tools']===[],'structured replies preserve schema without web search');
    $history=new HistoryTools($bot->db,'test_','@fixture',-999,20);
    $ai->queryWithHistory('Hello','',$history);$r=end(PolicyTransport::$requests);
    demand($r['model']==='gpt-6-luna'&&count($r['tools'])===6&&array_unique(array_column($r['tools'],'type'))===['function'],'Luna history exposes only local functions, never web search');
    $before=count(PolicyTransport::$requests);
    $ai->uploadImage('fake');$ai->uploadMedia('fake','application/pdf','fake.pdf');
    demand(isset($ai->uploadMediaStructured('fake','image/png','fake.png','p','f',$schema,'fixture')['error']),'structured visual upload blocked at AI boundary');
    $ai->imageCreate('test','gemini');$ai->imageEdit(['fake'],'test','qwen');
    demand(count(PolicyTransport::$requests)===$before,'all binary / generation / editing paths denied before provider transport');
    $image=QuestionMedia::detect(['photo'=>[['file_id'=>'photo']]]);
    $loaded=ArchivedMedia::load($bot,$image,false);
    demand(!$loaded['contents_loaded']&&$bot->downloads===0,'archived image denied before Telegram download');
    foreach(['image','video','gif'] as $kind){demand(!ChatAiPolicy::permitsMedia($bot->chatAiPolicy(),['kind'=>$kind]),'visual kind blocked: '.$kind);}
    demand(!ChatAiPolicy::permitsMedia($bot->chatAiPolicy(),['kind'=>'document','mime_type'=>'application/pdf']),'visual PDF processing blocked');
    demand(ChatAiPolicy::permitsMedia($bot->chatAiPolicy(),['kind'=>'audio']),'audio transcription remains available');
    demand(ChatAiPolicy::permitsMedia($bot->chatAiPolicy(),['kind'=>'document','mime_type'=>'text/plain']),'text documents remain available');
    $message=new IncomingMessage('fixture',json_encode(['message'=>['message_id'=>20,'date'=>1793570000,'chat'=>['id'=>-999],'from'=>['id'=>8,'first_name'=>'Fixture'],'text'=>'/q Describe','photo'=>[['file_id'=>'photo']]] ]));
    $bot->userId=8;$before=count(PolicyTransport::$requests);
    (new QuestionModule($bot))->handle($message,['Describe']);
    demand(count(PolicyTransport::$requests)===$before+1&&end(PolicyTransport::$requests)['model']==='gpt-6-luna'&&$bot->downloads===0,'ordinary member /q is enabled; current photo not downloaded');
    $message->data['message']['reply_to_message']=['message_id'=>5,'photo'=>[['file_id'=>'reply-photo']]];
    unset($message->data['message']['photo']);
    (new QuestionModule($bot))->handle($message,['Describe']);
    demand($bot->downloads===0&&end(PolicyTransport::$requests)['model']==='gpt-6-luna','reply-to-photo cannot bypass visual restriction');
    $before=count(PolicyTransport::$requests);PolicyTransport::$fail=true;
    (new QuestionModule($bot))->handle($message,['Describe']);
    demand(count(PolicyTransport::$requests)===$before+1,'Luna failure never attempts Gemini/Qwen escalation');PolicyTransport::$fail=false;
    $message->data['message']['text']='/c Hello';$before=count(PolicyTransport::$requests);
    (new ChatModule($bot))->handle($message,['Hello']);
    demand(count(PolicyTransport::$requests)===$before+1&&end(PolicyTransport::$requests)['model']==='gpt-6-luna','ordinary member /c enabled with Luna history route');
    foreach([ImageModule::class,ImageEditModule::class,MemeModule::class,GameModule::class] as $class){$before=count(PolicyTransport::$requests);(new $class($bot))->handle($message,[]);
        demand(count(PolicyTransport::$requests)===$before&&$bot->downloads===0,'image command rejected before wallets/downloads: '.$class);
    }
    (new GameModule($bot))->handlePassive($message);demand($bot->downloads===0,'passive screenshot game does not download');
    // Alternate destinations inside one process to detect leaked mutable routing state.
    $bot->chatId=-1001;$ai->query('Sol');$r=end(PolicyTransport::$requests);
    demand($r['model']==='gpt-6.1-sol'&&$r['tools'][0]['type']==='web_search','existing Sol destination retains web search');
    $bot->chatId=-999;$ai->query('Luna');demand(end(PolicyTransport::$requests)['model']==='gpt-6-luna'&&end(PolicyTransport::$requests)['tools']===[],'routing resets by destination, not sender');

    $path=$dir.'/config.php';$original=['unrelated'=>['nested'=>'fixture-secret'],'superAdminIds'=>[7]];
    file_put_contents($path,"<?php return ['unrelated'=>['nested'=>'fixture-secret'],'superAdminIds'=>[7]];");chmod($path,0600);$hash=hash('sha256',serialize($original));
    demand(ChatAiConfig::install($path,[-1001,7],$dir.'/backups',$hash)==='configured','explicit activation publishes reviewed allowlist');
    $installed=include $path;demand(array_diff_key($installed,['chatAiPolicy'=>true])===$original&&(fileperms($path)&0777)===0600,'unrelated configuration preserved and private');
    demand(count(glob($dir.'/backups/*.php'))===1,'recoverable private config backup written');
    demand(ChatAiConfig::install($path,[-1001,7],$dir.'/backups',$hash)==='already_configured','repeated activation idempotent');
    try{ChatAiConfig::install($path,[-1002],$dir.'/backups',$hash);demand(false,'reclassification rejected');}catch(RuntimeException){demand(true,'reclassification rejected rather than silently moving Sol chats');}
}finally{
    chdir($cwd);$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $file){$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());}rmdir($dir);
}
echo 'chat_ai_policy_checks='.$checks."\n";
