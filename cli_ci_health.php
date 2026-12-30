<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\{PlatformConfig,BotGuardApi,PublicEntrypoints,WebhookSubscription};
$file=getenv('BOT_PLATFORM_CONFIG_FILE')?:'';
if(!is_file($file))throw new RuntimeException('External platform configuration required');
$p=PlatformConfig::readFile($file);
if(($p['version']??null)!==2||empty($p['bots']))throw new RuntimeException('Shared platform required');
if(is_file($p['shared']['migrationMarker']))throw new RuntimeException('Maintenance remains active');
$inspect=static function(array $c):array {
    $api=new BotGuardApi(rtrim($c['botApiHost'],'/').'/bot'.$c['botApiToken']);
    return $api('getWebhookInfo',[]);
};
$probe=static function(array $c):bool {
    $ch=curl_init($c['botHost']);
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>'{}',CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Telegram-Bot-Api-Secret-Token: '.$c['webhookSecret']],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>45]);
    $response=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    return $response!==false && $status===200;
};
$errors=WebhookSubscription::health($p,$inspect,$probe);
if($errors){
    fwrite(STDERR,'health=failed webhooks='.json_encode(array_count_values($errors)).PHP_EOL);
    exit(1);
}
$violation=PublicEntrypoints::firstViolation($p['deployment']['webhookUrl']);
if($violation!==null)throw new RuntimeException('Internal script is publicly reachable: '.$violation);
echo 'health=ok bot_instances='.count($p['bots']).PHP_EOL;
