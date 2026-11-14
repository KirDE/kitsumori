<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/vendor/autoload.php';
$p=kirde\KobametalBot\Helpers\PlatformDeployment::read();
if(($p['version']??null)!==2)throw new RuntimeException('Complete the shared-storage migration first');
echo 'single_invoker='.$p['deployment']['webhookUrl'].' configured_bots='.count($p['bots']).PHP_EOL;
echo 'No per-instance directories, configuration shims or stores are provisioned.'.PHP_EOL;
