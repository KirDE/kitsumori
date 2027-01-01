<?php
declare(strict_types=1);
require __DIR__.'/../vendor/autoload.php';
use kirde\KobametalBot\Bot;
use kirde\KobametalBot\ChatGPT;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\ChatActions;
use kirde\KobametalBot\Helpers\{ChatAiPolicy,ChatAiConfig,ArchivedMedia,QuestionMedia,HistoryTools};
use kirde\KobametalBot\Helpers\{AiUsage,AiUsageLedger};
use kirde\KobametalBot\Modules\{Module,AiModule,QuestionModule,ChatModule,ImageModule,ImageEditModule,MemeModule,GameModule};

$checks=0;
function demand(bool $ok,string $label):void{global $checks;$checks++;if(!$ok){throw new RuntimeException('FAIL: '.$label);}echo 'PASS: '.$label."\n";}
$config=['chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>[-1001,7]]];
foreach([-999,8,-1001,7] as $id){$p=ChatAiPolicy::resolve($config,$id);$sol=in_array($id,[-1001,7],true);
    demand($p['enabled']&&$p['model']===($sol?'gpt-6.3-astra':'gpt-6-luna')&&$p['images']===$sol&&$p['web_search']===$sol,'destination-scoped profile '.$id);
}
demand(!ChatAiPolicy::resolve([],9)['active'],'absence of activation preserves legacy access');
demand(!ChatAiPolicy::resolve($config,0)['enabled'],'missing destination never gains access');
try{ChatAiPolicy::resolve(['chatAiPolicy'=>['version'=>1,'enabled'=>true,'sol_chat_ids'=>['-1001']]],-1001);demand(false,'invalid IDs rejected');}catch(RuntimeException){demand(true,'invalid IDs rejected without expensive fallback');}

class PolicyTransport extends ChatGPT{
    public static array $requests=[];public static bool $fail=false;public static ?Closure $afterCall=null;
    public static function call($url,$data,int $timeoutSeconds=0){
        self::$requests[]=$data;
        if(self::$afterCall!==null){$hook=self::$afterCall;self::$afterCall=null;$hook();}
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
    public array $sent=[];public array $flags=[];public int $downloads=0;public PolicyAi $ai;
    public function __construct(array $config){$this->botName='@fixture';$this->chatId=-999;$this->userId=7;$this->messageId=20;$this->adminIds=[7];
        (new ReflectionProperty(Bot::class,'config'))->setValue($this,$config);
        $this->db=new class{public ?PDO $pdo=null;public function get(...$a){return null;}public function has(...$a){return false;}public function select(...$a){return [];}public function insert(...$a){}public function update(...$a){}};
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
    public function downloadImage($fileId,int $maxBytes=0){$this->downloads++;return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK9sAAAAASUVORK5CYII=');}
    public function downloadFileToPath($id,string $path,int $maxBytes=0,int $readyTimeoutMs=0):bool{return file_put_contents($path,$this->downloadImage($id))!==false;}
    public function chatFeatureEnabled(string $feature,int|string|null $chatId=null):bool{return $this->flags[(string)($chatId??$this->chatId)][$feature]??parent::chatFeatureEnabled($feature,$chatId);}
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
    ChatGPT::setOperationalPolicy(ChatAiPolicy::resolve($config,-1001));
    PolicyTransport::queryStructured('Metrics','Edit',$schema,'fixture',historyTools:$history,allowTools:false);
    $r=end(PolicyTransport::$requests);
    demand($r['tools']===[] && $r['store']===false,'editor disables web, history and storage even when available');
    $ai->queryWithHistory('Hello','',$history);$r=end(PolicyTransport::$requests);
    demand($r['model']==='gpt-6-luna'&&count($r['tools'])===count(HistoryTools::definitions())&&array_unique(array_column($r['tools'],'type'))===['function'],'Luna history exposes only local functions, never web search');
    $before=count(PolicyTransport::$requests);
    $ai->imageCreate('test','gemini');$ai->imageEdit(['fake'],'test','qwen');
    demand(count(PolicyTransport::$requests)===$before,'generation and editing denied before provider transport');
    $ai->uploadImage('fake');$r=end(PolicyTransport::$requests);
    demand($r['model']==='gpt-6-luna'&&($r['input'][0]['content'][1]['type']??'')==='input_image'&&empty($r['tools']),'image analysis uses Luna without web tools');
    $visual=$ai->uploadMediaStructured('fake','image/png','fake.png','p','f',$schema,'fixture');$r=end(PolicyTransport::$requests);
    demand(($visual['reply']??'')==='Fixture answer'&&$r['model']==='gpt-6-luna'&&$r['tools']===[],'structured visual analysis uses Luna schema without search');
    $image=QuestionMedia::detect(['photo'=>[['file_id'=>'photo']]]);
    $loaded=ArchivedMedia::load($bot,$image,false);
    demand($loaded['contents_loaded']&&isset($loaded['_model_content'][0]['image_url']),'archived image analysis remains available');
    foreach(['image','video','gif'] as $kind){demand(ChatAiPolicy::permitsMedia($bot->chatAiPolicy(),['kind'=>$kind]),'visual analysis allowed: '.$kind);}
    demand(ChatAiPolicy::permitsMedia($bot->chatAiPolicy(),['kind'=>'document','mime_type'=>'application/pdf']),'PDF visual analysis remains available');
    demand(ChatAiPolicy::permitsMedia($bot->chatAiPolicy(),['kind'=>'audio']),'audio transcription remains available');
    demand(ChatAiPolicy::permitsMedia($bot->chatAiPolicy(),['kind'=>'document','mime_type'=>'text/plain']),'text documents remain available');
    $message=new IncomingMessage('fixture',json_encode(['message'=>['message_id'=>20,'date'=>1793570000,'chat'=>['id'=>-999],'from'=>['id'=>8,'first_name'=>'Fixture'],'text'=>'/q Describe','photo'=>[['file_id'=>'photo']]] ]));
    $bot->userId=8;$before=count(PolicyTransport::$requests);$downloads=$bot->downloads;
    (new QuestionModule($bot))->handle($message,['Describe']);
    demand(count(PolicyTransport::$requests)===$before+1&&end(PolicyTransport::$requests)['model']==='gpt-6-luna'&&$bot->downloads===$downloads+1,'ordinary member /q analyzes current photo on Luna');
    $message->data['message']['reply_to_message']=['message_id'=>5,'photo'=>[['file_id'=>'reply-photo']]];
    unset($message->data['message']['photo']);
    (new QuestionModule($bot))->handle($message,['Describe']);
    demand($bot->downloads===$downloads+2&&end(PolicyTransport::$requests)['model']==='gpt-6-luna','reply-to-photo analysis uses Luna');
    $db=new PDO('sqlite::memory:');
    $db->exec('CREATE TABLE test_bot_chat_settings (bot_name TEXT, chat_id INTEGER, config_json TEXT, revision INTEGER)');
    $db->prepare('INSERT INTO test_bot_chat_settings VALUES (?,?,?,1)')->execute(['@fixture',-999,'{"features":{"image_generation":false}}']);
    $bot->db->pdo=$db;
    $before=count(PolicyTransport::$requests);$downloads=$bot->downloads;
    (new QuestionModule($bot))->handle($message,['Describe']);
    $request=end(PolicyTransport::$requests);
    demand(count(PolicyTransport::$requests)===$before+1 && $bot->downloads===$downloads
        && !str_contains(json_encode($request),'input_image'),'image tools off stops /q attachment download but preserves text reply');
    demand(!ArchivedMedia::load($bot,$image,false)['contents_loaded'] && $bot->downloads===$downloads,
        'image tools off blocks archived images before download');
    $before=count(PolicyTransport::$requests);
    $ai->uploadImage('fixture');
    demand(count(PolicyTransport::$requests)===$before,'image tools off blocks direct visual provider calls');
    demand(ChatAiPolicy::permitsMedia($bot->chatAiPolicy(),['kind'=>'audio'])
        && ChatAiPolicy::permitsMedia($bot->chatAiPolicy(),['kind'=>'document','mime_type'=>'text/plain']),
        'image tools off preserves audio and plain text attachments');
    $memeBot=new class($config) extends PolicyBot {
        public array $notices=[],$edits=[];
        public int $reads=0;
        public function getState($state){$this->reads++;throw new RuntimeException('disabled callback must not read pending state');}
        public function answerCallbackQuery($id,$text=null,$showAlert=false){$this->notices[]=[$id,$text,$showAlert];}
        public function editMessageText($chatId,$messageId,string $text,array $params=[]){$this->edits[]=$text;}
    };
    $memeBot->chatId=-1001; // Callback destination, not any other active context, controls the gate.
    $memeBot->db=new class($db) {
        public int $deletes=0;
        public function __construct(public PDO $pdo){}
        public function delete(...$args){$this->deletes++;return $this;}
        public function rowCount(){return 1;}
    };
    $meme=new MemeModule($memeBot);
    $cb=['id'=>'test','from'=>['id'=>8],'message'=>['chat'=>['id'=>-999],'message_id'=>55]];
    $target='|8|'.time().'-0123456789abcdef';
    foreach(['meme_ai_gen','meme_ai_regen'] as $action){
        demand($meme->handleCallback($action.$target,$cb) && end($memeBot->notices)[1]===$memeBot->t('common.ai_images_disabled',[],-999)
            && end($memeBot->notices)[2] && $memeBot->reads===0 && $memeBot->db->deletes===0,
            'image tools off blocks pending meme button: '.$action);
    }
    $memeBot->chatId=-999;
    demand($meme->handleCallback('meme_cancel'.$target,$cb) && $memeBot->db->deletes===1 && count($memeBot->edits)===1,
        'disabled image tools still allow cancellation of a pending meme');
    unset($bot->db->pdo);
    $before=count(PolicyTransport::$requests);PolicyTransport::$fail=true;
    (new QuestionModule($bot))->handle($message,['Describe']);
    demand(count(PolicyTransport::$requests)===$before+1,'Luna failure never attempts Gemini/Qwen escalation');PolicyTransport::$fail=false;
    $message->data['message']['text']='/c Hello';$before=count(PolicyTransport::$requests);
    (new ChatModule($bot))->handle($message,['Hello']);
    demand(count(PolicyTransport::$requests)===$before+1&&end(PolicyTransport::$requests)['model']==='gpt-6-luna','ordinary member /c enabled with Luna history route');
    foreach([ImageModule::class,ImageEditModule::class,MemeModule::class] as $class){$before=count(PolicyTransport::$requests);$downloads=$bot->downloads;(new $class($bot))->handle($message,[]);
        demand(count(PolicyTransport::$requests)===$before&&$bot->downloads===$downloads,'image command rejected before wallets/downloads: '.$class);
    }

    $before=count(PolicyTransport::$requests);$downloads=$bot->downloads;
    $bot->flags['-999']['ai_chat']=false;$bot->userId=7; // configured superadmin cannot bypass an off switch
    $message->data['message']['text']='/q Describe';
    (new QuestionModule($bot))->handle($message,['Describe']);
    (new ChatModule($bot))->handle($message,['Describe']);
    demand(count(PolicyTransport::$requests)===$before&&$bot->downloads===$downloads,'AI chat off blocks /q and /c before model/media work, including superadmin');
    $message->data['message']['text']='Другой, что думаешь?';$sent=count($bot->sent);(new QuestionModule($bot))->handleChatComment($message);
    demand(count($bot->sent)===$sent&&count(PolicyTransport::$requests)===$before,'disabled passive Koba comments stay silent');
    $bot->flags['-999']['ai_chat']=true;(new QuestionModule($bot))->handle($message,['Describe']);
    demand(count(PolicyTransport::$requests)===$before+1&&end(PolicyTransport::$requests)['model']==='gpt-6-luna','re-enable resumes same Luna profile without privilege escalation');
    $actions=new ChatActions($bot);$bot->flags['-999']['profanity_filter']=false;
    $before=count(PolicyTransport::$requests);$actions->chatCheck('сука');
    demand(count(PolicyTransport::$requests)===$before,'disabled profanity filter is silent before AI calls');
    $bot->flags['-999']['profanity_filter']=true;$bot->flags['-999']['ai_chat']=false;
    $actions->chatCheck('сука');
    demand(count(PolicyTransport::$requests)===$before+1&&end(PolicyTransport::$requests)['model']==='gpt-6-luna','profanity filter independent of AI chat, uses destination Luna');
    $before=count(PolicyTransport::$requests);$actions->chatCheck('с*ка');
    demand(count(PolicyTransport::$requests)===$before,'accepted masked words do not trigger profanity AI');
    PolicyTransport::$fail=true;$sent=count($bot->sent);$actions->chatCheck('сука');
    demand(count($bot->sent)===$sent,'API failure produces no profanity correction or coin penalty');PolicyTransport::$fail=false;
    $sent=count($bot->sent);PolicyTransport::$afterCall=fn()=>($bot->flags['-999']['profanity_filter']=false);
    $actions->chatCheck('сука');demand(count($bot->sent)===$sent,'disabling profanity during AI request suppresses correction and penalties');
    $bot->flags['-999']['ai_chat']=true;$sent=count($bot->sent);
    PolicyTransport::$afterCall=fn()=>($bot->flags['-999']['ai_chat']=false);
    (new QuestionModule($bot))->handle($message,['Describe']);
    demand(count($bot->sent)===$sent,'disabling /q during inference suppresses the completed reply');
    $bot->flags['-999']['ai_chat']=true;$sent=count($bot->sent);
    PolicyTransport::$afterCall=fn()=>($bot->flags['-999']['ai_chat']=false);
    (new ChatModule($bot))->handle($message,['Describe']);
    demand(count($bot->sent)===$sent,'disabling /c during inference suppresses the completed reply');
    // Alternate destinations inside one process to detect leaked mutable routing state.
    $bot->chatId=-1001;$ai->query('Sol');$r=end(PolicyTransport::$requests);
    demand($r['model']==='gpt-6.3-astra'&&$r['tools'][0]['type']==='web_search','existing Astra destination retains web search');
    $bot->chatId=-999;$ai->query('Luna');demand(end(PolicyTransport::$requests)['model']==='gpt-6-luna'&&end(PolicyTransport::$requests)['tools']===[],'routing resets by destination, not sender');

    $synthetic = new PolicyBot(['aiModelCatalogue'=>['default'=>'plain','models'=>[
        'plain'=>['text'=>true,'web_search'=>false,'images'=>false,'image_analysis'=>false],
    ]]]);
    $synthetic->ai->query('Hello', '', 'gemini', 'ignored');
    $payload = end(PolicyTransport::$requests);
    demand($payload['model'] === 'plain' && !$payload['tools'] && end($synthetic->ai->providers) === ChatGPT::class,
        'Managed text-only provider limits also apply without legacy tiers');
    $budget = ['chats'=>[-1001=>['requests'=>0]]];
    $limitedBot = new PolicyBot($config);
    $limitedBot->chatId = -1001;
    $limitedBot->ai = new class($limitedBot) extends PolicyAi {
        public function getProviderClass(?string $forcedProvider=null):string
        {
            $this->providers[] = $forcedProvider;
            AiUsage::request('fixture', fn()=>throw new RuntimeException('Unexpected transport'), fn()=>200);
            return PolicyTransport::class;
        }
    };
    $dbUsage = new PDO('sqlite::memory:');
    $dbUsage->exec('CREATE TABLE bot_ai_usage_locks(bot_name TEXT PRIMARY KEY);
        CREATE TABLE bot_ai_usage(bot_name TEXT, request_key TEXT, chat_id INTEGER, utc_day TEXT, state TEXT, feature TEXT, accounted_tokens INTEGER);');
    $ledger = new AiUsageLedger($dbUsage, '', '@fixture', $budget);
    $incoming = new IncomingMessage('fixture',json_encode(['message'=>['message_id'=>22,'date'=>1793570000,
        'chat'=>['id'=>-1001],'from'=>['id'=>7,'first_name'=>'Fixture'],'text'=>'/q Hello']]));
    AiUsage::run(['aiUsage'=>$budget], -1001, fn()=>'question',
        fn()=>(new QuestionModule($limitedBot))->handle($incoming,['Hello']), $ledger);
    demand(count($limitedBot->ai->providers)===1 && count($limitedBot->sent)===1
        && str_contains($limitedBot->sent[0][0], '00:00 UTC'), 'Exhausted /q reports reset time without attempting fallback');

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
