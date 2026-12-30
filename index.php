<?php
namespace kirde\KobametalBot;
require __DIR__.'/vendor/autoload.php';
try{$platform=Helpers\PlatformConfig::readFile(Helpers\RuntimeConfig::registryFile());}catch(\Throwable){http_response_code(503);exit;}
if(PHP_SAPI!=='cli' && ($platform['version']??null)===2){
    try{Helpers\RuntimeConfig::selectBot(Helpers\PlatformConfig::webhookIdentity($platform,$_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN']??''));}
    catch(\InvalidArgumentException){http_response_code(403);exit;}
    catch(\Throwable){http_response_code(503);exit;}
}
$config=Helpers\RuntimeConfig::load();
if(PHP_SAPI!=='cli' && isset($config['webhookSecret']) && !hash_equals($config['webhookSecret'],$_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN']??'')){http_response_code(403);exit;}
Helpers\PlatformGate::enter($config);
set_time_limit(600);
ignore_user_abort(true);
$bot = new Bot($config);
$bot->processUpdate(new IncomingMessage($bot->telegramUsername(), file_get_contents('php://input')));
