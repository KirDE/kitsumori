<?php
declare(strict_types=1);

use kirde\KobametalBot\Helpers\{BotProfile, PlatformConfig, PlatformDatabase, PlatformDeployment, RuntimePolicyRepository, SharedPlatform};

require dirname(__DIR__).'/vendor/autoload.php';
ini_set('zend.exception_ignore_args', '1');
if (!getenv('TEST_MARIADB_HOST') || !getenv('TEST_MARIADB_DATABASE')) {
    throw new RuntimeException('An isolated test database is required');
}

function expectRegistry(bool $condition, string $test): void
{
    if (!$condition) throw new RuntimeException($test);
}

function expectPrivate(string $text): void
{
    foreach (['fixture-private-', 'fixture-prompt-', 'fixture-alias-'] as $marker) {
        expectRegistry(!str_contains($text, $marker), 'Unexpected plaintext in bootstrap, command output or database');
    }
}

/** Run every operation in a new PHP process without inheriting operator overrides. */
function invokeRegistry(string $file, array $command, ?array $patch = null, bool $success = true, string $bot = ''): string
{
    $env = ['BOT_PLATFORM_CONFIG_FILE'=>$file, 'BOT_ID'=>$bot];
    $process = proc_open([PHP_BINARY, ...$command], [['pipe','r'], ['pipe','w'], ['redirect',1]],
        $pipes, dirname(__DIR__), $env);
    if (!is_resource($process)) throw new RuntimeException('Cannot start registry command');
    if ($patch !== null) fwrite($pipes[0], json_encode($patch, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    if ($command[0] !== '-r') expectPrivate($out);
    expectRegistry(($status === 0) === $success, 'Unexpected result for '.($command[0] === '-r' ? 'worker' : $command[1]));
    return $out;
}

function probeRegistry(string $file, string $id): array
{
    $code = <<<'PHP'
    require 'vendor/autoload.php';
    use kirde\KobametalBot\Helpers\{RuntimeConfig,RuntimePolicy,BotProfile};
    $c = RuntimeConfig::load();
    $chat = RuntimePolicy::forChat($c, -42);
    echo json_encode([
        RuntimeConfig::botName($c), $c['alias'], $c['superAdminIds'],
        $c['runtimeSettings']['activation_required'], $chat['runtimeSettings']['features']['welcome_enabled'],
        BotProfile::prompt(BotProfile::resolve($c), 'question'),
        $c['translationCatalogues']['en']['messages']['greeting'],
        RuntimeConfig::shared()['jobs']['guard']['schedule'],
    ], JSON_THROW_ON_ERROR);
    PHP;
    return json_decode(invokeRegistry($file, ['-r',$code], bot:$id), true, 32, JSON_THROW_ON_ERROR);
}

function checkMusicSync(string $file, PDO $db, Closure $snapshot): void
{
    $start = PlatformDeployment::read($file);
    $revision = $start['_platformRevision'];
    $profile = 'fixture-library';
    $script = 'cli_music_sync.php';
    $job = ['script'=>$script, 'schedule'=>'*/5 * * * *', 'args'=>[$profile]];
    $jobPath = ['bots','first','jobs','music_sync'];
    $change = ['cli_platform_settings.php','--patch','--revision='.$revision];
    $settings = [
        ['path'=>['profiles',$profile],'value'=>$start['profiles']['default']],
        ['path'=>['bots','first','botProfile'],'value'=>$profile],
    ];
    $before = $snapshot();
    invokeRegistry($file,$change,[...$settings,['path'=>['shared','jobs','music_sync'],'value'=>$job]],false);
    invokeRegistry($file,$change,[...$settings,['path'=>$jobPath,'value'=>['args'=>['default']]+$job]],false);
    expectRegistry($snapshot()===$before, 'Reject shared and mismatched music sync jobs atomically');
    invokeRegistry($file,$change,[...$settings,['path'=>$jobPath,'value'=>$job]]);
    $configured = PlatformDeployment::read($file);

    $root = $configured['shared']['runtimeRoot'].'/songs';
    $asset = 'Collection/01. Quiet.mp3';
    expectRegistry(mkdir($root.'/Collection',0700,true), 'Cannot create synthetic music library');
    $ffmpeg = proc_open(['ffmpeg','-nostdin','-loglevel','error','-f','lavfi','-i','anullsrc=r=44100:cl=stereo',
        '-t','2','-c:a','libmp3lame',$root.'/'.$asset], [], $pipes);
    expectRegistry(is_resource($ffmpeg) && proc_close($ffmpeg)===0 && touch($root.'/'.$asset,time()-120),
        'Cannot generate a settled, silent MP3');
    $before = $snapshot();
    invokeRegistry($file,[$script,$profile,'--preview'],bot:'first');
    invokeRegistry($file,[$script,$profile],bot:'007');
    invokeRegistry($file,[$script,'default'],bot:'first');
    expectRegistry($snapshot()===$before, 'Preview and out-of-scope workers must leave settings untouched');

    // Let the common scheduler choose the identity and arguments. Only launch the music worker.
    $scheduler = new SharedPlatform($configured,$db,static fn()=>['ok'=>true]);
    $slot = intdiv(time(),300)*300;
    $runs = [];
    $scheduler->enqueue($slot);
    $scheduler->work(static function(string $id, string $task, array $args) use ($file,$script,&$runs): int {
        if ($task === $script) {
            $runs[] = [$id,$args];
            invokeRegistry($file,[$task,...$args],bot:$id);
        }
        return 0;
    },$slot);
    expectRegistry($runs===[['first',[$profile]]], 'Only the opted-in bot runs music sync');
    $saved = PlatformDeployment::read($file);
    $songs = $saved['profiles'][$profile]['songs'] ?? [];
    expectRegistry(array_column($songs,'asset')===[$asset] && !empty($songs[0]['title']) && !empty($songs[0]['id']),
        'Scheduled scan adds a playable catalogue entry');
    $configured['profiles'][$profile]['songs'] = $songs;
    ++$configured['_platformRevision'];
    expectRegistry($saved===$configured, 'Only the selected catalogue and its revision changed');
    $after = $snapshot();
    invokeRegistry($file,[$script,$profile],bot:'first');
    expectRegistry($snapshot()===$after, 'Repeated music sync must not write a new revision');

    invokeRegistry($file,['cli_platform_settings.php','--patch','--revision='.$saved['_platformRevision']],
        [['path'=>$jobPath,'value'=>false]]);
    $disabled = $snapshot();
    expectRegistry(copy($root.'/'.$asset,$root.'/Later.mp3') && touch($root.'/Later.mp3',time()-120),
        'Cannot add a second asset');
    invokeRegistry($file,[$script,$profile],bot:'first');
    expectRegistry($snapshot()===$disabled, 'An already queued sync must respect a disabled job');
}

function checkRegistry(bool $existing): void
{
    $prefix = 'rg'.bin2hex(random_bytes(5)).'_';
    $dir = sys_get_temp_dir().'/'.$prefix;
    $file = $dir.'/registry.php';
    $shared = [
        'dbHost'=>getenv('TEST_MARIADB_HOST'), 'dbPort'=>getenv('TEST_MARIADB_PORT') ?: 3306,
        'dbName'=>getenv('TEST_MARIADB_DATABASE'), 'dbUser'=>getenv('TEST_MARIADB_USER'),
        'dbPass'=>(string)getenv('TEST_MARIADB_PASSWORD'), 'dbPrefix'=>$prefix,
        'runtimeRoot'=>$dir.'/runtime', 'migrationGate'=>$dir.'/gate', 'migrationMarker'=>$dir.'/paused',
        'runtimeSettingsSource'=>'database', 'superAdminIds'=>[101], 'timezone'=>'UTC',
        'chatGptApiKey'=>'fixture-private-provider', 'logViewerPassword'=>'fixture-private-viewer',
        'jobs'=>['guard'=>['script'=>'cli_bot_guard.php','schedule'=>'*/5 * * * *','args'=>[]]],
    ];
    $db = PlatformDatabase::connect($shared);
    $profile = BotProfile::resolve(['profiles'=>[]]);
    unset($profile['resourceRoot'], $profile['id']);
    $profile['prompts'] = ['question.txt'=>'fixture-prompt-α'];
    $p = [
        'version'=>2, 'shared'=>$shared, 'profiles'=>['default'=>$profile],
        'translations'=>['en'=>['messages'=>['greeting'=>'Hello 👋']]],
        'deployment'=>['engineRoot'=>dirname(__DIR__), 'backupRoot'=>$dir.'/backup', 'webhookUrl'=>'https://example.invalid/fixture/'],
    ];
    foreach (['first', '007'] as $id) {
        $p['bots'][$id] = [
            'botName'=>'name_'.$id, 'storageBotName'=>'store_'.$id, 'alias'=>'fixture-alias-'.$id,
            'botApiToken'=>'fixture-private-token-'.$id, 'webhookSecret'=>'fixture-private-hook-'.$id,
            'superAdminIds'=>$id==='first' ? [102] : [103], 'developerNoticeRecipient'=>104,
        ];
    }
    $tables = static fn() => array_filter($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),
        static fn($table) => str_starts_with($table, $prefix) && preg_match('/^[a-zA-Z0-9_]+$/D', $table));
    expectRegistry(!$tables(), 'Synthetic database prefix collision');
    expectRegistry(mkdir($dir,0700), 'Cannot create private registry directory');
    try {
        mkdir($dir.'/runtime',0700);
        mkdir($dir.'/backup',0700);
        $write = static function() use (&$p,$file): void {
            file_put_contents($file, '<?php return '.var_export($p,true).';');
            chmod($file,0600);
        };
        $write();
        $schema = ['cli_platform.php','--schema'];
        $cli = 'cli_platform_settings.php';
        if ($existing) {
            invokeRegistry($file,$schema);
            $repo = new RuntimePolicyRepository($db,$prefix,'store_first');
            $policy = SharedPlatform::initialPolicy(PlatformConfig::forBot($p,'first'));
            $policy['activation_required'] = true;
            expectRegistry($repo->write(0,$policy,101,0) && $repo->write(-42,['features'=>['welcome_enabled'=>false]],101,0),
                'Seed pre-existing administrator overrides');
            $db->exec("INSERT INTO {$prefix}bot_messages (bot_name,chat_id,user_id,message_id,type,message)
                VALUES ('store_first',-42,201,1,'text','preserved')");
            // Legacy installations can resolve a unique existing database via the migration gate.
            unset($p['shared']['dbName']);
            $write();
        }
        $secret = $p['bots']['first']['webhookSecret'];
        $p['bots']['first']['webhookSecret'] = $p['bots']['007']['webhookSecret'];
        $write();
        invokeRegistry($file,[$cli,'--dry-run'],success:false);
        $p['bots']['first']['webhookSecret'] = $secret;
        $write();
        $original = file_get_contents($file);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $other = posix_getpwnam('nobody');
            if ($other && chown($file, $other['uid'])) {
                try {
                    $failure = invokeRegistry($file, [$cli,'--migrate'], null, false);
                    expectRegistry(str_contains($failure, 'stage=owner') && file_get_contents($file) === $original
                        && !in_array($prefix.'bot_platform_config', $tables(), true), 'Reject a different bootstrap owner before import');
                } finally {
                    chown($file, 0);
                }
            }
        }
        invokeRegistry($file,[$cli,'--dry-run']);
        expectRegistry(file_get_contents($file)===$original && !glob($dir.'/backup/*') && !in_array($prefix.'bot_platform_config',$tables(),true),
            'Dry run must leave the registry and database untouched');
        invokeRegistry($file,[$cli,'--migrate']);
        $backups = glob($dir.'/backup/*.php');
        expectRegistry(count($backups)===2, 'Original registry and recovery bootstrap must be backed up');
        foreach ([$file,...$backups] as $private) {
            clearstatcache(true,$private);
            expectRegistry((fileperms($private)&0777)===0600,'A registry file is accessible beyond its owner');
        }
        expectPrivate(file_get_contents($file));
        $raw = require $file;
        expectRegistry($raw['version']===3 && isset($raw['settingsKey']) && $raw['database']['dbName']===$shared['dbName']
            && !array_diff(array_keys($raw),['version','database','settingsKey']),
            'Customization fields must leave the bootstrap');
        if (!$existing) invokeRegistry($file,$schema);
        $snapshot = static fn() => $db->query("SELECT revision,payload FROM {$prefix}bot_platform_config")->fetchAll(PDO::FETCH_ASSOC);
        $first = $snapshot();
        expectRegistry(count($first)===1 && (int)$first[0]['revision']===1, 'Expected one initial revision');
        expectPrivate($first[0]['payload']);
        $status = invokeRegistry($file,[$cli,'--status']);
        expectRegistry(str_contains($status, 'settings=database revision=1') && !str_contains($status,$raw['settingsKey']),
            'Status must report the active revision without exposing the bootstrap key');
        invokeRegistry($file,[$cli,'--migrate']);
        expectRegistry($snapshot()===$first, 'Repeated import overwrote the current revision');
        $platform = PlatformDeployment::read($file);
        $resolved = $p;
        $resolved['shared']['dbName'] = $shared['dbName'];
        expectRegistry(PlatformConfig::readFile($file)===$resolved && $platform===($resolved+['_platformRevision'=>1,'_registryFile'=>$file])
            && PlatformConfig::webhookIdentity($platform,'fixture-private-hook-007')==='007',
            'Resolved platform must preserve routing, identities and provider credentials');
        $expected = ['store_first','fixture-alias-first',[101,102],$existing,!$existing,'fixture-prompt-α','Hello 👋','*/5 * * * *'];
        expectRegistry(probeRegistry($file,'first')===$expected,'Worker lost runtime policy, chat override, prompt or job');
        $other = probeRegistry($file,'007');
        expectRegistry($other===['store_007','fixture-alias-007',[101,103],false,true,'fixture-prompt-α','Hello 👋','*/5 * * * *'],
            'Bot-specific policy leaked across identities');
        $patch = [
            ['path'=>['bots','first','alias'],'value'=>'fixture-alias-edited'],
            ['path'=>['bots','first','developerNoticeRecipient'],'remove'=>true],
        ];
        $change = [$cli,'--patch','--revision=1'];
        $catalogue = ['default'=>'new', 'models'=>['new'=>[
            'text'=>true, 'web_search'=>false, 'images'=>false, 'image_analysis'=>false,
        ]]];
        invokeRegistry($file,$change,[['path'=>['shared','aiModelCatalogue'],'value'=>$catalogue]],false);
        invokeRegistry($file,$change,[['path'=>['shared','aiUsage'],'value'=>['bot'=>['tokens'=>-1]]]],false);
        expectRegistry($snapshot()===$first,'Invalid caps and retirement of an active model are rejected');
        invokeRegistry($file,$change,[...$patch,['path'=>['bots','first','superAdminIds'],'value'=>[-1]]],false);
        expectRegistry($snapshot()===$first,'Invalid multi-field patch must be atomic');
        invokeRegistry($file,$change,$patch);
        $second = $snapshot();
        expectRegistry((int)$second[0]['revision']===2,'Successful patch must advance revision once');
        expectPrivate($second[0]['payload']);
        invokeRegistry($file,$change,[['path'=>['bots','first','alias'],'value'=>'fixture-alias-stale']],false);
        invokeRegistry($file,[$cli,'--migrate']);
        $expected[1] = 'fixture-alias-edited';
        $reloaded = PlatformConfig::readFile($file);
        expectRegistry(!isset($reloaded['bots']['first']['developerNoticeRecipient']) && $reloaded['bots']['007']===$p['bots']['007']
            && probeRegistry($file,'first')===$expected && probeRegistry($file,'007')===$other, 'Updated state must survive restart');
        invokeRegistry($file,[$cli,'--rollback']);
        expectRegistry((require $file)===$p && $snapshot()===$second, 'Rollback must restore v2 and retain database edits');
        invokeRegistry($file,[$cli,'--migrate']);
        expectRegistry($snapshot()===$second && probeRegistry($file,'first')===$expected,
            'Resuming after rollback must reactivate the edited snapshot');
        $options = json_decode(invokeRegistry($file, ['cli_runtime_settings.php','--models'], bot:'first'), true);
        $choice = array_key_first($options);
        $set = ['cli_runtime_settings.php','--model='.$choice,'--actor=102','--chat-id=-54'];
        invokeRegistry($file,[...$set,'--revision=invalid'],success:false,bot:'first');
        invokeRegistry($file,[...$set,'--revision=0'],bot:'first');
        invokeRegistry($file,[...$set,'--revision=0'],success:false,bot:'first');
        $saved = json_decode(invokeRegistry($file,['cli_runtime_settings.php','--show','--chat-id=-54'], bot:'first'),true);
        expectRegistry($saved['settings'] === ['ai'=>['model'=>$choice]], 'Model selector persisted only the requested override');
        $ledger = new \kirde\KobametalBot\Helpers\AiUsageLedger($db, $prefix, 'store_first');
        $ledger->reserve('attempt', -54, 'question', $choice, 86400);
        $ledger->settle('attempt', true, 0, 3, 3);
        $report = ['cli_ai_usage.php','--from=1970-01-02','--until=1970-01-03','--chat-id=-54'];
        $groups = json_decode(invokeRegistry($file,$report,bot:'first'),true)['rows'];
        expectRegistry(count($groups)===1 && $groups[0]['total_tokens']===3 && $groups[0]['bot_id']==='first'
            && !json_decode(invokeRegistry($file,$report,bot:'007'),true)['rows'], 'AI usage report respects the bot and UTC period');
        invokeRegistry($file,['cli_ai_usage.php','--from=2000-02-31'],success:false,bot:'first');
        // Keep a writer open across a catalogue update. Both orderings must
        // preserve a resolvable policy, including when the chat row is new.
        $extended = ['default'=>$choice, 'models'=>$options+['seasonal'=>$options[$choice]]];
        invokeRegistry($file,[$cli,'--patch','--revision=2'],[
            ['path'=>['shared','aiModelCatalogue'],'value'=>$extended],
        ]);
        $loaded = PlatformConfig::load($file,'first');
        $writer = new RuntimePolicyRepository($db,$prefix,'store_first',$loaded);
        $retirement = [['path'=>['shared','aiModelCatalogue','models','seasonal','enabled'],'value'=>false]];
        expectRegistry($writer->setModel(-66,'seasonal',102,0), 'Allow newly published model');
        invokeRegistry($file,[$cli,'--patch','--revision=3'],$retirement,false);
        expectRegistry($writer->setModel(-66,$choice,102,1), 'Migrate active model before retirement');
        invokeRegistry($file,[$cli,'--patch','--revision=3'],$retirement);
        expectRegistry(!$writer->setModel(-67,'seasonal',102,0) && $writer->get(-67)===null
            && !$writer->write(-66,['ai'=>['model'=>'seasonal']],102,2)
            && !$db->inTransaction() && probeRegistry($file,'first')===$expected,
            'Stale model and full-policy writers cannot undo catalogue retirement');
        $fresh = new RuntimePolicyRepository($db,$prefix,'store_first',PlatformConfig::load($file,'first'));
        expectRegistry($fresh->setModel(-67,$choice,102,0), 'Fresh policy writer can save after conflict');
        if ($existing) {
            expectRegistry($repo->get(0)===['settings'=>$policy,'revision'=>1] && $repo->get(-42)['revision']===1
                && $db->query("SELECT message FROM {$prefix}bot_messages WHERE bot_name='store_first' AND chat_id=-42")->fetchColumn()==='preserved',
                'Registration changed historical messages or runtime policy');
        }
        checkMusicSync($file,$db,$snapshot);
    } finally {
        foreach ($tables() as $table) $db->exec("DROP TABLE $table");
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        rmdir($dir);
    }
}

checkRegistry(false);
checkRegistry(true);
echo "platform_registry=fresh_and_existing_passed\n";
