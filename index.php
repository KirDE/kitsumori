<?php
namespace kirde\KobametalBot;
require __DIR__.'/vendor/autoload.php';
$config=Helpers\RuntimeConfig::load();
if (PHP_SAPI!=='cli' && isset($config['webhookSecret'])
    && !hash_equals($config['webhookSecret'],$_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN']??'')) {
    http_response_code(403); exit;
}
new Bot();
