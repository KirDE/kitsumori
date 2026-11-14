<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/vendor/autoload.php';
$options=getopt('',['alert:']);$alert=$options['alert']??'';
if(!in_array($alert,['hanabie','eva','stats','monthly_stats'],true))throw new InvalidArgumentException('Unknown configured alert');
$_GET['alert']=$alert;(new kirde\KobametalBot\BotAlerts())->processAlert();
