<?php
declare(strict_types=1);
namespace kirde\KobametalBot;

use kirde\KobametalBot\Helpers\{SharedPlatform,WebhookSubscription};

require dirname(__DIR__).'/vendor/autoload.php';

function verify(bool $condition, string $test): void
{
    if (!$condition) throw new \RuntimeException($test);
}

// Inspect the form sent by the real default transport without any network.
function curl_init(string $url): object { return (object)['url'=>$url]; }
function curl_setopt_array(object $ch, array $params): bool
{
    parse_str($params[CURLOPT_POSTFIELDS], $ch->form);
    return true;
}
function curl_exec(object $ch): string
{
    $GLOBALS['forms'][] = $ch->form;
    return '{"ok":true,"result":true}';
}
function curl_close(object $ch): void {}
function curl_getinfo(object $ch, int $key): int { return 200; }
function curl_errno(object $ch): int { return 0; }
$wire = new TelegramApiClient(['botApiHost'=>'https://example.invalid','botApiToken'=>'fixture']);
foreach ([[], ['message','message_reaction']] as $updates) {
    $wire('setWebhook', ['allowed_updates'=>$updates,'drop_pending_updates'=>false]);
    $form = array_pop($forms);
    verify($form['allowed_updates']===json_encode($updates) && $form['drop_pending_updates']==='0', 'one JSON form field even for defaults');
}

$db = new \PDO('sqlite::memory:');
$db->exec('CREATE TABLE bot_state(bot_name TEXT, state TEXT, value TEXT, PRIMARY KEY(bot_name,state))');
$url = 'https://example.invalid/webhook/';
$p = ['version'=>2, 'shared'=>['dbPrefix'=>'','runtimeRoot'=>sys_get_temp_dir()], 'deployment'=>['webhookUrl'=>$url]];
foreach (['first','defaults','last'] as $name) {
    $p['bots'][$name] = [
        'botName'=>$name, 'botApiToken'=>'token_'.$name, 'webhookSecret'=>'secret_'.$name,
        'allowedUpdates'=>$name==='defaults' ? [] : ['message_reaction','message','message'],
    ];
}
$remote = $sets = [];
$behavior = 'ok';
$api = static function(array $c, string $method, array $params) use (&$remote,&$sets,&$behavior): array {
    $name = $c['botName'];
    if ($method==='getWebhookInfo') {
        return ['ok'=>true,'result'=>$remote[$name]??['url'=>'']];
    }
    if ($method!=='setWebhook' || $params['url']!==$c['botHost'] || $params['secret_token']!==$c['webhookSecret']
        || $params['drop_pending_updates']!==false) throw new \LogicException('Unsafe registration');
    $sets[] = $name;
    $remote[$name] = ['url'=>$params['url']];
    if ($params['allowed_updates']!==[] && ($name!=='first' || $behavior!=='missing')) {
        $remote[$name]['allowed_updates'] = $name==='first' && $behavior==='lost' ? ['message'] : $params['allowed_updates'];
    }
    return ['ok'=>true,'result'=>true];
};
$service = new SharedPlatform($p,$db,$api);
verify(array_column($service->reconcile(),'changed')===[true,true,true], 'initial registration including explicit default');
verify($remote['first']['allowed_updates']===['message','message_reaction'], 'canonical updates on wire');
$legacy = ['url'=>$url,'secret_token'=>'secret_first','drop_pending_updates'=>false,
    'allowed_updates'=>$p['bots']['first']['allowedUpdates']];
$db->prepare("UPDATE bot_state SET value=? WHERE bot_name='@first' AND state='platform_webhook_fingerprint'")
    ->execute([hash('sha256',json_encode($legacy))]);
$sets = [];
verify(!$service->reconcile()['first']['changed'] && !$sets, 'migrate matching pre-upgrade fingerprint without registration');
$remote['first']['allowed_updates'] = ['message_reaction','message','message_reaction'];
$remote['defaults']['allowed_updates'] = [];
$p['bots']['first']['allowedUpdates'] = ['message','message_reaction'];
$service = new SharedPlatform($p,$db,$api);
$sets = [];
verify(array_column($service->reconcile(),'changed')===[false,false,false] && !$sets, 'order, duplicates and equivalent defaults');
foreach ([['message'], ['message','message_reaction','poll'], [], null] as $drift) {
    $sets = [];
    if ($drift===null) unset($remote['first']['allowed_updates']);
    else $remote['first']['allowed_updates'] = $drift;
    verify($service->reconcile()['first']['changed']===true && $sets===['first'], 'repair only lost or extra subscriptions');
    verify(array_column($service->reconcile(),'changed')===[false,false,false] && $sets===['first'], 'idempotent after repair');
}
$sets = [];
$remote['first']['allowed_updates'] = 'unavailable';
verify($service->reconcile()['first']['error']==='webhook_inspection' && !$sets, 'malformed inspection cannot cause registration');
$remote['first']['allowed_updates'] = ['message'];
$behavior = 'missing';
$result = $service->reconcile();
verify($result['first']['error']==='webhook_confirmation' && !$result['last']['changed'], 'absent subscription is not confirmation');
verify($service->reconcile()['first']['error']==='webhook_confirmation' && $sets===['first'], 'no minute-by-minute repair loop');
$db->exec("UPDATE bot_state SET value=substr(value,1,65)||'0' WHERE state='platform_webhook_retry'");
$behavior = 'ok';
verify($service->reconcile()['first']['changed'] && $sets===['first','first'], 'repair resumes after backoff');

// Rotate a secret with an unconfirmed update. The new fingerprint must not be trusted.
$sets = [];
$p['bots']['first']['webhookSecret'] = 'rotated';
$behavior = 'lost';
$service = new SharedPlatform($p,$db,$api);
verify($service->reconcile()['first']['error']==='webhook_confirmation', 'wrong confirmed set rejects registration');
$probed = [];
$errors = WebhookSubscription::health($p,
    static function(array $c) use ($api): array {
        if ($c['botName']==='defaults') throw new \RuntimeException($c['botApiToken']);
        return $api($c,'getWebhookInfo',[]);
    },
    static function(array $c) use (&$probed): bool { $probed[]=$c['botName']; return true; }
);
verify($errors===['first'=>'allowed_updates','defaults'=>'inspection'] && $probed===['last'], 'health checks all bots and only returns safe failure categories');
$behavior = 'ok';
$remote['first']['allowed_updates'] = ['message','message_reaction'];
verify($service->reconcile()['first']['changed'] && $sets===['first','first'], 'later matching list cannot hide unconfirmed secret rotation');
verify(!$service->reconcile()['first']['changed'], 'confirmed secret rotation is stable');
echo "webhook_subscription=passed\n";
