<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__.'/vendor/autoload.php';
$c=\kirde\KobametalBot\Helpers\RuntimeConfig::load();
if (!isset($c['botHost']) || !str_starts_with($c['botHost'],'https://')) { throw new RuntimeException('Invalid webhook endpoint'); }
$args=['url'=>$c['botHost'],'drop_pending_updates'=>false,'allowed_updates'=>$c['allowedUpdates']??[
    'message','edited_message','channel_post','edited_channel_post','inline_query','chosen_inline_result',
    'callback_query','my_chat_member','chat_member','chat_join_request','message_reaction']];
if (isset($c['webhookSecret'])) { $args['secret_token']=$c['webhookSecret']; }
$ch=curl_init(rtrim($c['botApiHost']??'http://127.0.0.1:8081','/').'/bot'.$c['botApiToken'].'/setWebhook');
curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($args),
    CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>30]);
$r=json_decode((string)curl_exec($ch),true);curl_close($ch);
if (empty($r['ok'])) { fwrite(STDERR,"webhook_registration=failed\n");exit(1); }
echo "webhook_registration=verified\n";
