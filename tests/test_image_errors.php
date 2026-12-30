<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\{Bot,IncomingMessage};
use kirde\KobametalBot\Modules\{Module,AiModule,WalletModule,ImageModule,ImageEditModule};
use kirde\KobametalBot\Helpers\{ImageError,Localization};
function imageAssert(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
class FailureAi extends AiModule{
 public array $calls=[];public array $result=['error'=>'Your request was rejected by the safety system. request ID req_fixture. safety_violations=[abuse].'];
 public function __construct(Bot $b){Module::__construct($b);}
 public function query($prompt,$fixedPrompt='',?string $forcedProvider=null,?string $model=null){return 'Preserve the requested image edit.';}
 public function uploadMedia($bytes,string $mimeType,string $fileName,$prompt='',$fixedPrompt='',?string $forcedProvider=null){return 'Create the requested image from the fixture photo.';}
 public function imageCreate($prompt='',?string $forcedProvider=null){$this->calls[]=$forcedProvider;return $this->result;}
 public function imageEdit($images,$prompt='',?string $forcedProvider=null){$this->calls[]=$forcedProvider;return $this->result;}
}
class FailureWallet extends WalletModule{
 public int $spent=0;
 public function voidSpend(string $botName,int $chatId,int $userId,$refId,string $refType="ORDER",string $idemSuffix=""):bool{$this->spent--;return true;}
 public function __construct(Bot $b){Module::__construct($b);}
 public function spendTokens(string $botName,int $chatId,int $userId,$refId,int $costMilli,string $reason,string $refType='ORDER',array $meta=[],bool $allowPartial=false,string $idemSuffix=""):array{$this->spent++;return ['spent'=>true];}
}
class FailureBot extends Bot{
 public bool $imageToolsEnabled=true,$imageToolsGranted=false,$legacyRestricted=false;public int $moduleLookups=0;
 public FailureAi $ai;public FailureWallet $wallet;public array $sent=[],$diagnostics=[];
 public function __construct(){
  $this->chatId=-1007;$this->userId=7;$this->messageId=10;$this->botName='@fixture';$this->adminIds=[7];
  (new ReflectionProperty(Bot::class,'config'))->setValue($this,['botProfile'=>'default','dbPrefix'=>'test_']);
  $this->db=new class{public function get(...$args){return 999999;}};
  $this->ai=new FailureAi($this);$this->wallet=new FailureWallet($this);
 }
 public function getModule(string $n):?Module{$this->moduleLookups++;return ['ai'=>$this->ai,'wallet'=>$this->wallet][$n]??null;}
 public function chatAiPolicy(int|string|null $id=null):array{
  return ['model'=>\kirde\KobametalBot\Helpers\ChatAiPolicy::ASTRA,
   'images'=>$this->imageToolsEnabled,'image_analysis'=>$this->imageToolsEnabled,'image_access_granted'=>$this->imageToolsGranted];
 }
 public function chatRestriction($reply=true):bool{return $this->legacyRestricted;}
 public function getSettings($id){return ['image_edit'=>(int)!$this->legacyRestricted];}
 public function checkPermissions($function,$userId=null){return false;}
 public function downloadImage($id,int $maxBytes=0){return 'fixture image';}
 public function sendMessage($text,$params=[]){$this->sent[]=$text;return ['ok'=>true,'result'=>['message_id'=>11]];}
 public function sendPhoto($path,$params=[]){throw new RuntimeException('Failure cannot publish media');}
 public function log($text){$this->diagnostics[]=$text;}
 public function t(string $key,array $args=[],int|string|null $chatId=null):string{return Localization::text($key,$args,'ru');}
}
$b=new FailureBot();$b->imageToolsEnabled=false;
foreach([new ImageModule($b),new ImageEditModule($b)] as $image){
 foreach($image->getCommands() as $command){
  $m=new IncomingMessage('fixture',json_encode(['message'=>['message_id'=>10,'from'=>['id'=>7],'chat'=>['id'=>-1007],'text'=>$command.' test']]));
  $image->handle($m,['test']);
  imageAssert($b->moduleLookups===0 && $b->ai->calls===[] && $b->wallet->spent===0
   && end($b->sent)===$b->t('common.ai_images_disabled'),'image tools off blocks provider and wallet access: '.$command);
 }
}
$b=new FailureBot();$b->legacyRestricted=true;$b->userId=8;
foreach(['/ic'=>ImageModule::class,'/iec'=>ImageEditModule::class] as $command=>$class){
 $b->imageToolsGranted=false;$b->ai->calls=[];
 $m=new IncomingMessage('fixture',json_encode(['message'=>['message_id'=>10,'from'=>['id'=>8],'chat'=>['id'=>-1007],
  'text'=>$command.' test','reply_to_message'=>['message_id'=>9,'photo'=>[['file_id'=>'fixture']]]]]));
 if ($class===ImageModule::class)unset($m->data['message']['reply_to_message']);
 (new $class($b))->handle($m,['test']);
 imageAssert($b->ai->calls===[],'legacy restriction remains before explicit opt-in: '.$command);
 $b->imageToolsGranted=true;
 (new $class($b))->handle($m,['test']);
 imageAssert($b->ai->calls===['chatgpt'],'explicit opt-in grants the command to ordinary members: '.$command);
}
foreach(['/ic'=>AiModule::CHATGPT,'/ig'=>AiModule::GEMINI,'/iq'=>AiModule::QWEN] as $command=>$provider){
 $b=new FailureBot();$b->ai->result=['error'=>'Connection reset by peer'];
 $m=new IncomingMessage('fixture',json_encode(['message'=>['message_id'=>10,'from'=>['id'=>7],'chat'=>['id'=>-1007],
  'caption'=>$command.'@fixture test','photo'=>[['file_id'=>'fixture']]]]));
 (new ImageModule($b))->handle($m,['test']);
 imageAssert($b->ai->calls===[$provider] && $b->wallet->spent===0,'photo caption selects only the named provider: '.$command);
}
foreach([ImageModule::class,ImageEditModule::class] as $class){
 foreach($class===ImageModule::class?['/i','/ic']:['/ie','/iec'] as $command){
  $b=new FailureBot();$m=new IncomingMessage('fixture',json_encode(['message'=>['message_id'=>10,'from'=>['id'=>7],'chat'=>['id'=>-1007],'text'=>$command.' edit text','reply_to_message'=>['message_id'=>9,'photo'=>[['file_id'=>'fixture']]]]]));
  // Generation uses a text-only prompt; editing loads the supplied fixture bytes.
  if($class===ImageModule::class)unset($m->data['message']['reply_to_message']);
  (new $class($b))->handle($m,['edit text']);
  imageAssert($b->ai->calls===['chatgpt'],'safety refusal is terminal: '.$command);
  $notice=implode(' ',$b->sent);imageAssert(str_contains($notice,'OpenAI')&&str_contains($notice,'безопасности (abuse)')&&!str_contains($notice,'Неизвестная')&&!str_contains($notice,'req_fixture'),'precise safe notice: '.$command);
  imageAssert($b->wallet->spent===0,'no charge on refusal: '.$command);
  $b=new FailureBot();$b->ai->result=['error'=>'Connection reset by peer api_key=privatefixture https://example.test/signed?token=privatefixture'];
  (new $class($b))->handle($m,['edit text']);$forced=in_array($command,['/ic','/iec']);
  imageAssert(count($b->ai->calls)===($forced?1:3),'ordinary transport fallback preserved: '.$command);
  imageAssert(!str_contains(implode(' ',$b->sent).implode(' ',$b->diagnostics),'privatefixture'),'provider secrets never exposed: '.$command);
 }
}
foreach(['quota'=>'Your prepayment credits are depleted','authentication'=>'Incorrect API key provided','rate_limit'=>'Rate limit exceeded','transport'=>'CURL timeout','temporary'=>'Internal error encountered','input'=>'Invalid image format','provider'=>'No image data in response'] as $category=>$error){
 imageAssert(ImageError::classify(['error'=>$error])===$category,'failure classification '.$category);
 foreach(['ru','en','es'] as $locale){$bot=new class($locale){public function __construct(private string $locale){}public function t($key,$args){return Localization::text($key,$args,$this->locale);}};
  $notice=ImageError::notice($bot,['error'=>$error],'chatgpt');imageAssert(!str_contains($notice,'images.error_')&&str_contains($notice,'OpenAI'),'localized '.$locale.'/'.$category);
 }
}
foreach(['content_policy_violation','InvalidParameter.DataInspectionFailed','PROHIBITED_CONTENT','Запрос заблокирован фильтром безопасности'] as $error){imageAssert(ImageError::classify(['error'=>$error])==='safety','cross-provider safety code '.$error);}
