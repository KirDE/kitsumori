<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\{PlatformConfig,BotGuardApi,PublicEntrypoints};
$file=getenv('BOT_PLATFORM_CONFIG_FILE')?:'';
if(!is_file($file))throw new RuntimeException('External platform configuration required');
$p=PlatformConfig::readFile($file);
if(($p['version']??null)!==2||empty($p['bots']))throw new RuntimeException('Shared platform required');
if(is_file($p['shared']['migrationMarker']))throw new RuntimeException('Maintenance remains active');
$count=0;
$missing=[];
foreach($p['bots'] as $id=>$record){
    $c=PlatformConfig::forBot($p,(string)$id);
    $jobs = array_replace($p['shared']['jobs'] ?? [], $record['jobs'] ?? []);
    foreach (\kirde\KobametalBot\Helpers\BotProfile::missingJobSettings($c, $jobs) as $field) {
        $missing[$field] = true;
    }
    $api=new BotGuardApi(rtrim($c['botApiHost'],'/').'/bot'.$c['botApiToken']);
    $info=$api('getWebhookInfo',[]);
    if(empty($info['ok'])||($info['result']['url']??null)!==$p['deployment']['webhookUrl'])throw new RuntimeException('Webhook configuration health failed');
    $ch=curl_init($p['deployment']['webhookUrl']);
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>'{}',CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Telegram-Bot-Api-Secret-Token: '.$c['webhookSecret']],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>45]);
    $response=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($response===false||$status!==200)throw new RuntimeException('Authenticated webhook health failed');
    $count++;
}
$violation=PublicEntrypoints::firstViolation($p['deployment']['webhookUrl']);
if($violation!==null)throw new RuntimeException('Internal script is publicly reachable: '.$violation);
// The existing collectors still work without profile content during the transition.
echo 'theme_job_preflight=' . ($missing ? 'missing_' . implode(',', array_keys($missing)) : 'ready') . PHP_EOL;
echo 'database_name=' . (empty($p['shared']['dbName']) ? 'legacy' : 'configured') . PHP_EOL;
echo 'health=ok bot_instances='.$count.PHP_EOL;
