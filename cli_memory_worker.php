<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\{RuntimeConfig,MemoryModel,MemoryRepository,MemoryWorker,ChatAiPolicy,MemoryVectorIndex,BotProfile,RuntimePolicy,ChatSettingsRepository,ChatSettings};
$config=RuntimeConfig::load();$settings=$config['memory']??[];
if(($settings['enabled']??true)===false){echo "memory_worker=disabled\n";exit;}
$name=RuntimeConfig::botName($config);$prefix=$config['dbPrefix'];
if(!preg_match('/^[A-Za-z0-9_]*$/D',$prefix))throw new InvalidArgumentException('Invalid prefix');
$lock=fopen(RuntimeConfig::path('data',__DIR__.'/data').'/memory-'.hash('sha256',$name).'.lock','c');
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){echo "memory_worker=busy\n";exit;}
try{
 $db=new PDO('mysql:host=localhost;port='.(int)($config['dbPort']??3306).';dbname=ingress_missions;charset=utf8mb4',$config['dbUser'],$config['dbPass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $q=$db->prepare('SELECT chat_id,MAX(message_id) AS latest FROM `'.$prefix.'bot_messages` WHERE bot_name=? GROUP BY chat_id');$q->execute([$name]);$chats=$q->fetchAll(PDO::FETCH_ASSOC);
 // Round-robin across all chats, live lane first; persist position independently of batch success.
 $state=RuntimeConfig::path('data',__DIR__.'/data').'/memory-turn-'.hash('sha256',$name).'.json';$turn=is_file($state)?(json_decode(file_get_contents($state),true)['turn']??0):0;
 $index=empty($settings['qdrant_url'])?null:new MemoryVectorIndex($settings['qdrant_url'],$settings['qdrant_api_key']??'',$settings['collection']??'community_memory_v1');
 $chatSettings=new ChatSettingsRepository($db,$prefix,$name,ChatSettings::superAdmins($config),$config);
 $vectorFailures=0;
 $sync=static function(MemoryRepository $repo)use($index,&$vectorFailures):void{if($index===null)return;try{echo json_encode(['vectors'=>$repo->syncVectors($index)]).PHP_EOL;}catch(Throwable){$vectorFailures++;fwrite(STDERR,"memory_vector_index=unavailable_pending_retry\n");}};
 $model=new MemoryModel((string)($config['chatGptApiKey']??''),$settings);$done=0;
 for($i=0;$i<count($chats)&&$done<2;$i++){
  $tmp=$state.'.tmp';file_put_contents($tmp,json_encode(['turn'=>$turn+$i+1]));chmod($tmp,0600);rename($tmp,$state);
  $chat=$chats[($turn+$i)%count($chats)]['chat_id'];$policy=ChatAiPolicy::resolve($config,(int)$chat);
  if(($policy['active']&&!$policy['enabled'])||in_array((string)$chat,array_map('strval',$settings['excluded_chats']??[]),true))continue;
  if(!$chatSettings->enabled((int)$chat,'ai_chat'))continue;
  $profile=BotProfile::resolve(RuntimePolicy::forChat($config,(int)$chat));
  if((int)$chat>0&&$profile['activation_required']){
   $activation=$db->prepare('SELECT value FROM `'.$prefix.'bot_settings` WHERE bot_name=? AND user_id=? AND setting=?');$activation->execute([$name,$chat,'access_code']);
   if(!$activation->fetchColumn())continue;
  }
  $repo=new MemoryRepository($db,$prefix,$name,$chat);$worker=new MemoryWorker($repo,$model->extract(...),$model->embeddings(...),$model->embeddingModel(),fn()=>$model->embeddingUsage);
  echo json_encode(['audit'=>$repo->auditVectors()]).PHP_EOL;
  $sync($repo);
  $productive=false;
  foreach(['live','backfill'] as $lane){
   $result=$worker->run($lane);
   if(empty($result['idle'])){$productive=true;echo json_encode(['chat_id'=>(string)$chat]+$result,JSON_UNESCAPED_SLASHES).PHP_EOL;}
  }
  $sync($repo);
  // Completed small chats must not starve a large archive for an entire rotation.
  // They are still checked for new live messages and vector maintenance.
  if($productive)$done++;
 }
 $tmp=$state.'.tmp';file_put_contents($tmp,json_encode(['turn'=>$turn+max(1,$i)]));chmod($tmp,0600);rename($tmp,$state);
 echo 'memory_worker=complete model='.$model->model().' chats='.$done.' vector_failures='.$vectorFailures.PHP_EOL;
 if($vectorFailures)exit(1);
}catch(Throwable $e){fwrite(STDERR,'memory_worker_error='.$e::class.PHP_EOL);exit(1);}
finally{flock($lock,LOCK_UN);fclose($lock);}
