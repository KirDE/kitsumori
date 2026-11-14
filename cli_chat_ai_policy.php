<?php
declare(strict_types=1);
if (getenv('BOT_ID') || getenv('BOT_CONFIG_FILE')) { throw new \RuntimeException('Legacy flat-config mutation is disabled for selected bots; use cli_runtime_settings.php'); }
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/vendor/autoload.php';
try{
    $options=getopt('',['apply:']);
    if(!isset($options['apply'])){throw new RuntimeException('Supply a reviewed inventory snapshot with --apply');}
    $snapshot=json_decode(file_get_contents($options['apply']),true,64,JSON_THROW_ON_ERROR);
    $c=require __DIR__.'/config.php';
    if(($c['runtimeSettingsSource']??null)==='database'){throw new RuntimeException('Use cli_runtime_settings.php for database-owned AI settings');}
    if(($snapshot['bot_name']??null)!=='@'.ltrim($c['botName'],'@') || !isset($snapshot['sol_chat_ids'],$snapshot['config_fingerprint'],$snapshot['legacy_settings_fingerprint'])){
        throw new RuntimeException('Invalid inventory snapshot');
    }
    $p=$c['dbPrefix'];if(!preg_match('/^[A-Za-z0-9_]*$/D',$p)){throw new RuntimeException('Invalid prefix');}
    $db=new PDO('mysql:host=localhost;port='.(int)($c['dbPort']??3306).';dbname=ingress_missions;charset=utf8mb4',$c['dbUser'],$c['dbPass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $s=$db->prepare('SELECT user_id,value FROM `'.$p.'bot_settings` WHERE bot_name=? AND setting=? ORDER BY user_id');
    $s->execute([$snapshot['bot_name'],'settings']);
    $rows=$s->fetchAll(PDO::FETCH_ASSOC);
    // Runtime may create new empty settings rows during deployment. Recheck the
    // privilege classification, rather than treating those harmless rows as drift.
    $sol=array_merge([-1009000000004,-1009000000003],array_map('intval',$c['superAdminIds']));
    foreach($rows as $row){$v=json_decode(gzinflate(base64_decode($row['value'])),true,32,JSON_THROW_ON_ERROR);
        foreach(['q','c','image_edit'] as $key){if(($v[$key]??0)==1){$sol[]=(int)$row['user_id'];}}
    }
    $sol=array_values(array_unique($sol));sort($sol);
    if($sol!==$snapshot['sol_chat_ids']){throw new RuntimeException('AI access changed since snapshot');}
    $result=\kirde\KobametalBot\Helpers\ChatAiConfig::install(__DIR__.'/config.php',$sol,__DIR__.'/data/private-config-backups',$snapshot['config_fingerprint']);
    echo 'chat_ai_policy='.$result.' sol_chats='.count($sol).' default_model=gpt-6-luna'.PHP_EOL;
}catch(Throwable $error){fwrite(STDERR,'chat_ai_policy_error='.$error::class.PHP_EOL);exit(1);}
