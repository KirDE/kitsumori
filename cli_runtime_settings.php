<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');ini_set('log_errors','0');
try {
require_once __DIR__.'/Helpers/RuntimePolicyRepository.php';
require_once __DIR__.'/Helpers/ChatAiPolicy.php';

// Bootstrap deliberately reads the private file, not the DB overlay being initialized.
require_once __DIR__.'/Helpers/RuntimeConfig.php';
$c=kirde\KobametalBot\Helpers\RuntimeConfig::raw();
require_once __DIR__.'/Helpers/PlatformDatabase.php';
$pdo = \kirde\KobametalBot\Helpers\PlatformDatabase::connect($c);
$identity=(string)($c['storageBotName']??('@'.$c['botName']));
$r=new kirde\KobametalBot\Helpers\RuntimePolicyRepository($pdo,$c['dbPrefix'],$identity,$c);
$options=getopt('',['seed','show','models','model:','file:','chat-id:','revision:','actor:']);
$id=(int)($options['chat-id']??0);
if (isset($options['models']) || isset($options['model'])) {
    $models = new kirde\KobametalBot\Helpers\AiModelCatalogue($c);
    if (isset($options['models'])) {
        echo json_encode($models->choices(), JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
        exit;
    }
    if (($c['runtimeSettingsSource'] ?? null) !== 'database' || !isset($options['revision'], $options['actor'])
        || filter_var($options['actor'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) === false
        || filter_var($options['revision'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]) === false
        || filter_var($options['chat-id'] ?? 0, FILTER_VALIDATE_INT) === false) {
        throw new InvalidArgumentException('Invalid model edit');
    }
    if (!$r->setModel($id, $options['model'], (int)$options['actor'], (int)$options['revision'])) {
        fwrite(STDERR,"Revision conflict\n");
        exit(2);
    }
    echo "Database model updated.\n";
}elseif(isset($options['seed'])) {
    if(($c['runtimeSettingsSource']??null)==='database'){echo "Runtime policy already activated; no settings overwritten.\n";exit(0);}
    $profile=kirde\KobametalBot\Helpers\BotProfile::resolve($c);
    $ai=kirde\KobametalBot\Helpers\ChatAiPolicy::resolve($c,-999999999999);
    unset($ai['active']);
    $features=array_replace(kirde\KobametalBot\Helpers\ChatSettings::defaults(0,kirde\KobametalBot\Helpers\ChatSettings::superAdmins($c),$c['profanityChatIds']??[]),$profile['features']);
    $settings=['modules'=>array_values(array_unique(array_merge($profile['modules'],['summary','translate']))),'features'=>$features,'ai'=>$ai,'activation_required'=>$profile['activation_required']];
    if(!$r->get(0)&&!$r->write(0,$settings,(int)($options['actor']??0),0))throw new RuntimeException('Concurrent initialization');
    echo "Seeded bot policy.\n";
    $ids=array_unique(array_merge($c['chatAiPolicy']['sol_chat_ids']??[],kirde\KobametalBot\Helpers\ChatSettings::superAdmins($c),$c['profanityChatIds']??[]));
    foreach($ids as $chatId) {
        $chatId=(int)$chatId;$scope=[];
        $scopedAi=kirde\KobametalBot\Helpers\ChatAiPolicy::resolve($c,$chatId);unset($scopedAi['active']);
        if($scopedAi!==$ai)$scope['ai']=$scopedAi;
        $scopedFlags=array_replace(kirde\KobametalBot\Helpers\ChatSettings::defaults($chatId,kirde\KobametalBot\Helpers\ChatSettings::superAdmins($c),$c['profanityChatIds']??[]),$profile['features']);
        $delta=array_diff_assoc($scopedFlags,$features);if($delta)$scope['features']=$delta;
        if($scope&&!$r->get($chatId)){
            if(!$r->write($chatId,$scope,(int)($options['actor']??0),0))throw new RuntimeException('Concurrent scope initialization');
        }
    }
    echo "Seeded existing destination policies; private configuration unchanged.\n";
}elseif(isset($options['file'])) {
    if(!isset($options['revision'],$options['actor']))throw new InvalidArgumentException('Revision and actor are required');
    $settings=json_decode(file_get_contents($options['file']),true,32,JSON_THROW_ON_ERROR);
    if(!$r->write($id,$settings,(int)$options['actor'],(int)$options['revision'])){fwrite(STDERR,"Revision conflict\n");exit(2);}
    echo "Database policy updated.\n";
}elseif(isset($options['show'])) {
    echo json_encode($r->get($id),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
}else{fwrite(STDERR,"Use --seed, --show or --file=policy.json --chat-id=0 --revision=N --actor=ID\n");exit(1);}

}catch(Throwable $error){
    $reason = in_array($error->getMessage(), ['Unknown model','Retired model','Model unavailable for this bot',
        'Model cannot answer chat requests','Unknown permitted model','Unknown default model','Invalid model edit'], true)
        ? $error->getMessage() : $error::class;
    fwrite(STDERR,"runtime_settings_error=".$reason.PHP_EOL);
    exit(1);
}
