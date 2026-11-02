<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__.'/vendor/autoload.php';
use kirde\KobametalBot\Helpers\{RuntimeConfig,ChatSettings,ChatSettingsRepository,BotProfile};
$c=RuntimeConfig::load();
$o=getopt('',['chat-id:','theme:','actor-id:','revision:']);
if (array_diff(['chat-id','theme','actor-id','revision'],array_keys($o))
    || !preg_match('/^-?[1-9][0-9]*$/D',(string)$o['chat-id'])
    || !ctype_digit((string)$o['revision'])
    || !in_array((int)$o['actor-id'],ChatSettings::superAdmins($c),true)) {
    fwrite(STDERR,"Required: --chat-id --theme --actor-id (configured superadmin) --revision\n"); exit(1);
}
BotProfile::resolve($c,(string)$o['theme']);
$pdo=new PDO('mysql:host='.($c['dbHost']??'localhost').';dbname='.($c['dbName']??'ingress_missions').';charset=utf8mb4',
    $c['dbUser'],$c['dbPass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$r=new ChatSettingsRepository($pdo,$c['dbPrefix'],$c['storageBotName']??('@'.$c['botName']),ChatSettings::superAdmins($c),$c);
$ok=$r->change((int)$o['chat-id'],'theme',(string)$o['theme'],(int)$o['actor-id'],(int)$o['revision']);
echo json_encode(['updated'=>$ok,'revision'=>$r->get((int)$o['chat-id'])['revision']]).PHP_EOL;
exit($ok?0:2);
