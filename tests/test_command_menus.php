<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\{CommandCatalogue, CommandMenuContext, CommandMenus};
use kirde\KobametalBot\TelegramApiClient;

require dirname(__DIR__).'/vendor/autoload.php';
putenv('BOT_PLATFORM_CONFIG_FILE='.sys_get_temp_dir().'/missing-'.bin2hex(random_bytes(6)));
function menuCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

$config = static fn(string $id, array $modules) => [
    'botName'=>$id, 'botApiToken'=>$id.':fixture', 'superAdminIds'=>[123],
    'profiles'=>['default'=>['features'=>[], 'modules'=>$modules, 'activation_required'=>false]],
];
$alpha = $config('100', ['help','settings','chat_settings','welcome','spam','bottle']);
$beta = $config('200', ['help']);
$member = ['type'=>'chat_member','chat_id'=>-10,'user_id'=>55];
$admin = ['type'=>'chat_administrators','chat_id'=>-10];
$normal = ['type'=>'chat','chat_id'=>-10];
$factory = static function (array $config): Closure {
    $client = new TelegramApiClient($config, static function ($url, $options) {
        menuCheck(str_ends_with($url, '/getChatMember'), 'rendering must never write to Telegram');
        return ['{"ok":true,"result":{"status":"administrator"}}',200,0];
    });
    return static fn($scope,$locale) => (new CommandMenuContext($config,null,$client,$scope,$locale))->render($scope['type']);
};
$render = $factory($alpha);
$regular = array_column($render($normal,'en'),null,'command');
$managers = array_column($render($admin,'en'),null,'command');
$personal = array_column($render($member,'en'),null,'command');
$super = array_column($render(array_replace($member,['user_id'=>123]),'en'),null,'command');
menuCheck(isset($regular['help'],$regular['bottle']) && !isset($regular['chatsettings']) && !isset($regular['spam'])
    && !isset($regular['settings']) && !isset($regular['бутылка']), 'regular group menu uses public Telegram commands');
menuCheck($managers['chatsettings']['is_ephemeral'] && $managers['spam']['is_ephemeral'] && isset($personal['setwelcome'])
    && !isset($personal['settings']) && $super['settings']['is_ephemeral'], 'admin and per-member menus');
menuCheck($regular['help']['description'] !== $render($normal,'es')[0]['description'], 'language-specific menu');
menuCheck(!in_array('chatsettings',array_column($factory($beta)($admin,'en'),'command'),true),'second bot isolation');
$long = CommandCatalogue::menu([[['/test'], '<b>Hi</b> &amp; '.str_repeat('я',310)]],false);
menuCheck(mb_strlen($long[0]['description'])===256 && str_starts_with($long[0]['description'],'Hi & '),'plain bounded description');

$managed = [['scope'=>$normal,'language_code'=>'en'], ['scope'=>$admin,'language_code'=>'es'], ['scope'=>$member]];
$remote = ['private_unmanaged'=>[['command'=>'old']]];
$writes = [];
$api = static function (string $method,array $params) use (&$remote,&$writes) {
    $key = json_encode([$params['scope'],$params['language_code']]);
    if ($method === 'getMyCommands') return ['ok'=>true,'result'=>$remote[$key]??[]];
    $writes[] = $method;
    if ($method === 'setMyCommands') $remote[$key]=$params['commands'];
    elseif ($method === 'deleteMyCommands') unset($remote[$key]);
    else throw new RuntimeException('Unexpected method');
    return ['ok'=>true,'result'=>true];
};
$preview = CommandMenus::sync($managed,$api,$render,false);
menuCheck(count($preview)===3 && !$writes && count($remote)===1,'preview has no writes');
CommandMenus::sync($managed,$api,$render,true);
CommandMenus::sync($managed,$api,$render,true);
menuCheck($writes===array_fill(0,3,'setMyCommands'),'unchanged scopes are idempotent');
$managed[2]['delete']=true;
$changes = CommandMenus::sync($managed,$api,$factory($beta),true);
menuCheck(count($writes)===6 && end($writes)==='deleteMyCommands' && $remote['private_unmanaged'][0]['command']==='old'
    && !in_array('spam',array_column($changes[1]['commands'],'command'),true),'module removal and explicit scope retirement');
foreach ([[['scope'=>['type'=>'chat_member','chat_id'=>-2]]],[$managed[0],$managed[0]]] as $invalid) {
    try {
        CommandMenus::sync($invalid,$api,$render,true);
        throw new RuntimeException('Invalid scope accepted');
    } catch (InvalidArgumentException) {}
}
menuCheck(count($writes)===6,'validate all managed scopes before writes');
echo "command_menus=passed\n";
