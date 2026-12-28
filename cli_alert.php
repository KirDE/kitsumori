<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/vendor/autoload.php';
$options=getopt('',['alert:']);$alert=$options['alert']??'';
if(!in_array($alert,['hanabie','eva','stats','monthly_stats'],true))throw new InvalidArgumentException('Unknown configured alert');
$_GET['alert']=$alert;
if (!(new kirde\KobametalBot\BotAlerts())->processAlert()) {
    // Other recipients or earlier message parts may already have succeeded.
    fwrite(STDERR, "alert_delivery_failed\n");
    exit(kirde\KobametalBot\Helpers\SharedPlatform::EXIT_UNSAFE_TO_RETRY);
}
