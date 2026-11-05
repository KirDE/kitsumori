<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\PlatformConfig;
$n=0;
function platformCheck(bool $ok,string $why):void{global $n;if(!$ok)throw new RuntimeException($why);$n++;}
function platformReject(callable $fn,string $why):void{try{$fn();}catch(RuntimeException){platformCheck(true,$why);return;}platformCheck(false,$why);}
$p=['version'=>1,'shared'=>['dbUser'=>'fixture-db','chatGptApiKey'=>'fixture-provider','instaDownloaderRapidApiKeys'=>['fixture-downloader']],
 'bots'=>['one'=>['botName'=>'one','botApiToken'=>'fixture-one','dbPrefix'=>'one_','runtimeRoot'=>'/tmp/one','chatAiPolicy'=>['default_model'=>'luna']],
          'two'=>['botName'=>'two','botApiToken'=>'fixture-two','dbPrefix'=>'two_','runtimeRoot'=>'/tmp/two','chatAiPolicy'=>['default_model'=>'sol']]]];
$a=PlatformConfig::forBot($p,'one');$b=PlatformConfig::forBot($p,'two');
platformCheck($a['superAdminIds']===[],'missing admin list stays explicitly empty, never legacy bootstrap');
platformCheck($a['chatGptApiKey']===$b['chatGptApiKey']&&$a['instaDownloaderRapidApiKeys']===$b['instaDownloaderRapidApiKeys'],'same shared provider credentials');
platformCheck($a['botApiToken']!==$b['botApiToken']&&$a['dbPrefix']!==$b['dbPrefix']&&$a['runtimeRoot']!==$b['runtimeRoot'],'Telegram identity and private data isolated');
platformCheck($a['chatAiPolicy']===$p['bots']['one']['chatAiPolicy']&&$b['chatAiPolicy']===$p['bots']['two']['chatAiPolicy'],'bot policies preserved without recursive merging');
platformCheck($a['botApiHost']==='http://127.0.0.1:8081'&&$b['botApiHost']===$a['botApiHost'],'all bots default to the same large-upload local transport');
$p['bots']['new-bot']=['botName'=>'new-bot','botApiToken'=>'fixture-new','dbPrefix'=>'new_'];
platformCheck(PlatformConfig::forBot($p,'new-bot')['botApiHost']===$a['botApiHost'],'new platform bots inherit local transport without configuration copies');
$p['shared']['botApiHost']='http://localhost:8090';
foreach(array_keys($p['bots']) as $id)platformCheck(PlatformConfig::forBot($p,$id)['botApiHost']==='http://localhost:8090','one transport change reaches every existing and future bot');
foreach(['https://api.telegram.org','http://127.0.0.1:8081',null] as $override){$bad=$p;$bad['bots']['two']['botApiHost']=$override;platformReject(fn()=>PlatformConfig::forBot($bad,'two'),'bot cannot diverge or shadow shared transport');}
$p['shared']['chatGptApiKey']='fixture-replacement';platformCheck(PlatformConfig::forBot($p,'one')['chatGptApiKey']===PlatformConfig::forBot($p,'two')['chatGptApiKey'],'one platform update visible to every bot');
foreach(PlatformConfig::SHARED_CREDENTIAL_FIELDS as $field){$bad=$p;$bad['bots']['one'][$field]='override';platformReject(fn()=>PlatformConfig::forBot($bad,'one'),'no per-bot credential override');}
foreach(['botApiToken','webhookSecret','botName','storageBotName','dbPrefix','runtimeRoot'] as $field){$bad=$p;$bad['shared'][$field]='shared';platformReject(fn()=>PlatformConfig::forBot($bad,'one'),'no shared Telegram identity/private namespace');}
foreach([null,[],['version'=>2]+$p] as $bad)platformReject(fn()=>PlatformConfig::forBot($bad,'one'),'malformed platform fails closed');
platformReject(fn()=>PlatformConfig::forBot($p,'other'),'unknown bot fails closed');
platformReject(fn()=>PlatformConfig::forBot($p,'../one'),'path cannot select a bot');
$temp=tempnam(sys_get_temp_dir(),'platform-config-');
try{file_put_contents($temp,'<?php return '.var_export($p,true).';');platformCheck(PlatformConfig::load($temp,'one')===PlatformConfig::forBot($p,'one'),'private PHP platform file loads');
$p['shared']['instaDownloaderRapidApiKeys']=['fixture-new-key'];file_put_contents($temp,'<?php return '.var_export($p,true).';');clearstatcache();platformCheck(PlatformConfig::load($temp,'two')['instaDownloaderRapidApiKeys']===['fixture-new-key'],'fresh request reads changed shared credentials');
}finally{unlink($temp);}
platformReject(fn()=>PlatformConfig::load('relative.php','one'),'absolute private source required');
echo 'platform_config_checks='.$n.' passed'.PHP_EOL;
