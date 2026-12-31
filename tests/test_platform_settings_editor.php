<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\{BotProfile, PlatformConfig, PlatformSettingsEditor as Editor, RuntimeConfig};

// The deployment probe reads a database-backed registry without Composer.
require dirname(__DIR__).'/Helpers/PlatformSettingsEditor.php';

$checks = 0;
function verifyEdit(bool $ok, string $test): void
{
    global $checks;
    if (!$ok) { throw new RuntimeException($test); }
    ++$checks;
}

function rejectEdit(callable $run, string $test): void
{
    try { $run(); }
    catch (InvalidArgumentException $error) {
        verifyEdit(!str_contains((string)$error, 'fixture-private') && !$error->getPrevious(), 'Redacted failure for '.$test);
        return;
    }
    throw new RuntimeException('Unexpectedly allowed '.$test);
}

$profile = [
    'modules'=>['help', 'welcome'], 'activation_required'=>false, 'features'=>['welcome_enabled'=>true],
    'prompts'=>['question.txt'=>'Fixture question', 'image_default'=>['First', 'Second']],
];
$platform = [
    'version'=>2,
    // The existing migration gate lets older installations locate their DB without dbName.
    'shared'=>['dbPrefix'=>'fixture_', 'runtimeRoot'=>'/tmp/fixture', 'migrationGate'=>'/tmp/fixture/gate',
        'runtimeSettingsSource'=>'database', 'superAdminIds'=>[100], 'chatGptApiKey'=>'fixture-private-provider',
        'jobs'=>['notice'=>['script'=>'cli_alert.php', 'schedule'=>'5 * * * *', 'args'=>['--alert=test']]]],
    'deployment'=>['webhookUrl'=>'https://example.invalid/invoke'],
    'profiles'=>['default'=>$profile],
    'bots'=>[
        '42'=>['botName'=>'FixtureA', 'botApiToken'=>'1:fixture-private-A', 'webhookSecret'=>'fixture-private-first'],
        '0042'=>['botName'=>'FixtureB', 'storageBotName'=>'stableB', 'botApiToken'=>'2:fixture-private-B',
            'webhookSecret'=>'fixture-private-other', 'superAdminIds'=>[200]],
    ],
];
Editor::validate($platform);
$wrapped = Editor::patch($platform, [['path'=>['shared','jobs','chat_wrapped'], 'value'=>[
    'script'=>'cli_chat_wrapped.php', 'schedule'=>'0 12 1 1 *', 'args'=>['--scheduled'],
]]]);
verifyEdit(isset($wrapped['shared']['jobs']['chat_wrapped']), 'One annual Wrapped job for every bot');
rejectEdit(fn()=>Editor::patch($wrapped, [
    ['path'=>['shared','jobs','chat_wrapped','args'], 'value'=>['--send-all']],
]), 'Scheduled delivery must recheck the effective job');
$switched = Editor::patch($platform, [['path'=>['shared','mediaDownloader'],'value'=>'rapidapi']]);
verifyEdit(PlatformConfig::forBot($switched, '42')['mediaDownloader'] === 'rapidapi'
    && PlatformConfig::forBot($switched, '0042')['mediaDownloader'] === 'rapidapi', 'One downloader switch for every bot');
$switched = Editor::patch($switched, [['path'=>['shared','mediaDownloader'],'value'=>'libreget']]);
verifyEdit(PlatformConfig::forBot($switched, '42')['mediaDownloader'] === 'libreget', 'Return to the local downloader');
$switched = Editor::patch($switched, [['path'=>['shared','spotifyDownloader'],'value'=>'disabled']]);
verifyEdit(PlatformConfig::forBot($switched, '42')['spotifyDownloader'] === 'disabled'
    && PlatformConfig::forBot($switched, '0042')['spotifyDownloader'] === 'disabled', 'Pause Spotify for every bot');
$switched = Editor::patch($switched, [['path'=>['shared','spotifyDownloader'],'value'=>'rapidapi']]);
verifyEdit(PlatformConfig::forBot($switched, '42')['spotifyDownloader'] === 'rapidapi'
    && PlatformConfig::forBot($switched, '42')['mediaDownloader'] === 'libreget', 'Restore Spotify independently');
$switched = Editor::patch($switched, [['path'=>['shared','instagramStoriesDownloader'],'value'=>'disabled']]);
verifyEdit(PlatformConfig::forBot($switched, '42')['instagramStoriesDownloader'] === 'disabled'
    && PlatformConfig::forBot($switched, '0042')['instagramStoriesDownloader'] === 'disabled', 'Pause Stories for every bot');
$switched = Editor::patch($switched, [['path'=>['shared','instagramStoriesDownloader'],'value'=>'rapidapi']]);
verifyEdit(PlatformConfig::forBot($switched, '42')['instagramStoriesDownloader'] === 'rapidapi'
    && PlatformConfig::forBot($switched, '42')['mediaDownloader'] === 'libreget', 'Restore Stories independently');
$original = $platform;
$before = PlatformConfig::forBot($platform, '0042');
$patch = [
    ['path'=>['bots',42,'alias'], 'value'=>'Label ☀'],
    ['path'=>['bots','42','botName'], 'value'=>'FixtureRenamed'],
    ['path'=>['bots','42','botApiToken'], 'value'=>'1:fixture-private-rotated'],
    ['path'=>['bots','42','optional',-9876,'threshold'], 'value'=>0],
    ['path'=>['bots','42','superAdminIds'], 'value'=>[300,400]],
    ['path'=>['bots','42','superAdminIds','0'], 'remove'=>true],
    ['path'=>['bots','42','jobs','notice'], 'value'=>false],
    ['path'=>['bots','42','optional','-9876','enabled'], 'value'=>null],
];
$edited = Editor::patch($platform, $patch);
$first = PlatformConfig::forBot($edited, '42');
verifyEdit($platform === $original && PlatformConfig::forBot($edited, '0042') === $before,
    'A bot patch cannot mutate its input or a different identity');
verifyEdit(RuntimeConfig::botName($first)==='@FixtureA' && $first['botName']==='FixtureRenamed'
    && $first['alias']==='Label ☀', 'Renaming an implicit storage identity keeps existing rows accessible');
verifyEdit($first['optional'][-9876]===['threshold'=>0,'enabled'=>null] && $first['superAdminIds']===[100,400]
    && $first['jobs']['notice']===false, 'Numeric map keys, list removal, nested settings and job overrides');

$newBot = ['botName'=>'FixtureC', 'storageBotName'=>'stableC', 'botApiToken'=>'3:fixture-private-C',
    'webhookSecret'=>'fixture-private-third', 'botProfile'=>'custom', 'allowedProfiles'=>['custom']];
$expanded = Editor::patch($edited, [
    ['path'=>['bots','0'], 'value'=>$newBot],
    ['path'=>['profiles','custom'], 'value'=>$profile],
    ['path'=>['profiles','custom','prompts','question.txt'], 'value'=>'New question'],
    ['path'=>['profiles','custom','prompts','image_default',0], 'value'=>'New image'],
    ['path'=>['translations','de','common','welcome'], 'value'=>'Hallo'],
    ['path'=>['shared','jobs','notice','schedule'], 'value'=>'*/15 * * * *'],
    ['path'=>['bots','0042','superAdminIds'], 'remove'=>true],
]);
$third = PlatformConfig::forBot($expanded, '0');
verifyEdit(PlatformConfig::webhookIdentity($expanded, 'fixture-private-third')==='0'
    && BotProfile::prompt(BotProfile::resolve($third),'question')==='New question'
    && $third['profiles']['custom']['prompts']['image_default']===['New image', 'Second']
    && $third['translationCatalogues']['de']['common']['welcome']==='Hallo', 'Onboard bot and inline resources together');
verifyEdit($third['jobs']['notice']['schedule']==='*/15 * * * *' && $expanded['bots'][42]===$edited['bots'][42]
    && PlatformConfig::forBot($expanded,'0042')['superAdminIds']===[100], 'Explicit shared defaults and removal');

foreach ([
    ['version'], ['deployment','webhookUrl'], ['bots'], ['bots','42'], ['bots','42','storageBotName'],
    ['bots','0042','storageBotName'], ['bots','42','_platformVersion'], ['bots','42','migrationGate'],
    ['bots','42','dbName'], ['bots','42','runtimePolicies'], ['bots','42','runtimeSettingsSource'],
    ['bots','42','alias',0], ['bots','42','alias',false], ['bots','42','__proto__'], ['bots','42',"null\0key"],
    ['shared','dbUser'], ['shared','dbPrefix'], ['shared','runtimeRoot'], ['shared','botApiHost'],
    ['shared','migrationMarker'], ['shared','profileRoot'], ['shared','youtubeApiKeyFile'],
    ['shared','mediaDownloader'], ['bots','42','mediaDownloader'],
    ['shared','spotifyDownloader'], ['bots','42','spotifyDownloader'],
    ['shared','instagramStoriesDownloader'], ['bots','42','instagramStoriesDownloader'],
] as $path) {
    rejectEdit(fn()=>Editor::patch($edited,[['path'=>$path, 'value'=>'fixture-private-bad']]),'restricted or malformed path');
}
foreach ([
    [], [['path'=>['bots','42','alias']]], [['path'=>['bots','42','alias'], 'value'=>'bad', 'remove'=>true]],
    [['path'=>['bots','42'], 'remove'=>true]], [['path'=>['bots','42','missing'], 'remove'=>true]],
    [['path'=>['bots','new'], 'value'=>['migrationGate'=>'/tmp/other']+$newBot]],
    [['path'=>['bots','42','botApiToken'], 'value'=>'5:fixture-private-swapped']],
    [['path'=>['bots','42','webhookSecret'], 'value'=>'fixture-private-other'],
        ['path'=>['bots','0042','webhookSecret'], 'value'=>'fixture-private-first']],
    [['path'=>['bots','42','jobs','task'], 'value'=>['script'=>'cli_deploy_package.php','schedule'=>'* * * * *']]],
    [['path'=>['shared','jobs','notice','schedule'], 'value'=>'99 * * * *']],
    [['path'=>['shared','jobs','notice','timezone'], 'value'=>'fixture-private-timezone']],
    [['path'=>['profiles','default','modules'], 'value'=>['question']]],
    [['path'=>['profiles','default','features'], 'value'=>['welcome_enabled'=>'false']]],
    [['path'=>['profiles','default','prompts','question.txt'], 'value'=>['not a text file']]],
    [['path'=>['bots','42','botProfile'], 'value'=>'missing']],
    [['path'=>['bots','42','superAdminIds'], 'value'=>[0]]],
    [['path'=>['bots','42','alias'], 'value'=>'new'], ['path'=>['bots','42','webhookSecret'], 'remove'=>true]],
] as $batch) {
    rejectEdit(fn()=>Editor::patch($platform,$batch),'malformed or unsafe edit');
}
foreach ([
    ['storageBotName','@fixturea'], ['botName','fixturea'], ['webhookSecret','fixture-private-first'],
    ['botApiToken','1:fixture-private-different'], ['botApiToken',''], ['webhookSecret',''],
    ['dbPass','fixture-private-password'], ['runtimeRoot','/tmp/other'], ['allowedUpdates','message'],
] as [$key,$value]) {
    $invalid = $platform;
    $invalid['bots']['0042'][$key] = $value;
    rejectEdit(fn()=>Editor::validate($invalid),'ambiguous or invalid migration data');
}
verifyEdit($platform===$original,'Failed batches leave all prior values intact');
echo 'platform_editor_checks='.$checks." passed\n";
