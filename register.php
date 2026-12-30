<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__.'/vendor/autoload.php';
$c=\kirde\KobametalBot\Helpers\RuntimeConfig::load();
if (!isset($c['botHost']) || !str_starts_with($c['botHost'],'https://')) { throw new RuntimeException('Invalid webhook endpoint'); }
$plan=\kirde\KobametalBot\Helpers\WebhookSubscription::plan($c);
if ($plan['missing']) fwrite(STDERR, 'excluded_handlers='.implode(',', $plan['missing']).PHP_EOL);
$args=['url'=>$c['botHost'],'drop_pending_updates'=>false,'allowed_updates'=>$plan['updates']];
if (isset($c['webhookSecret'])) { $args['secret_token']=$c['webhookSecret']; }
$api=new \kirde\KobametalBot\TelegramApiClient($c);
$r=$api('setWebhook',$args);
if (empty($r['ok']) || ($r['result']??null)!==true) { fwrite(STDERR,"webhook_registration=failed\n");exit(1); }
echo "webhook_registration=verified\n";
