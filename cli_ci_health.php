<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\{PlatformConfig,BotGuardApi};
$file=getenv('BOT_PLATFORM_CONFIG_FILE')?:'';
if(!is_file($file))throw new RuntimeException('External platform configuration required');
$p=PlatformConfig::readFile($file);
if(($p['version']??null)!==2||empty($p['bots']))throw new RuntimeException('Shared platform required');
if(is_file($p['shared']['migrationMarker']))throw new RuntimeException('Maintenance remains active');
$count=0;
foreach($p['bots'] as $id=>$record){
    $c=PlatformConfig::forBot($p,(string)$id);
    $api=new BotGuardApi(rtrim($c['botApiHost'],'/').'/bot'.$c['botApiToken']);
    $info=$api('getWebhookInfo',[]);
    if(empty($info['ok'])||($info['result']['url']??null)!==$p['deployment']['webhookUrl'])throw new RuntimeException('Webhook configuration health failed');
    $ch=curl_init($p['deployment']['webhookUrl']);
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>'{}',CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Telegram-Bot-Api-Secret-Token: '.$c['webhookSecret']],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>45]);
    $response=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($response===false||$status!==200)throw new RuntimeException('Authenticated webhook health failed');
    $count++;
}
echo 'health=ok bot_instances='.$count.PHP_EOL;
