<?php
declare(strict_types=1);

use kirde\KobametalBot\{BabymetalFeed, Hanabie};
use kirde\KobametalBot\Helpers\{BotProfile, LegacyThemeSettings, PlatformConfig, ThemeConfigUpgrade};

require dirname(__DIR__).'/vendor/autoload.php';

function importCheck(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function privateContents(string $path, string $bytes): void
{
    clearstatcache(true, $path);
    importCheck(is_file($path) && file_get_contents($path) === $bytes, 'Unexpected file content');
    if (DIRECTORY_SEPARATOR === '/') {
        importCheck((fileperms($path) & 0777) === 0600, 'Expected private file permissions');
    }
}

function fixtureRegistry(string $root): array
{
    $job = ['script'=>'cli_alert.php', 'args'=>['--alert=hanabie'], 'schedule'=>'5 * * * *'];
    $registry = [
        'version'=>2,
        'shared'=>[
            'dbPrefix'=>'fixture_', 'runtimeRoot'=>$root.'/runtime', 'migrationGate'=>$root.'/gate',
            'youtubeApiKey'=>'inline-fixture',
            'migrationMarker'=>$root.'/paused', 'jobs'=>[
                'first'=>['script'=>'cli_babymetal_feed.php','args'=>[], 'schedule'=>'*/10 * * * *'],
                'second'=>$job,
            ],
        ],
        'deployment'=>['engineRoot'=>dirname(__DIR__), 'backupRoot'=>$root.'/backups', 'webhookUrl'=>'https://example.invalid/'],
        'translations'=>['en'=>['common'=>['example'=>'Example']]],
        'profiles'=>[], 'bots'=>[],
    ];
    for ($i=1; $i<=20; $i++) {
        $profile = 'sample-'.$i;
        $registry['profiles'][$profile] = [
            'modules'=>['game'], 'features'=>[], 'activation_required'=>true,
            'prompts'=>['game'=>"Fixture $i\n'quote' and 日本語"], 'songs'=>['Sample '.$i],
        ];
        $registry['bots']['fixture-'.$i] = [
            'botName'=>'Fixture_'.$i, 'botApiToken'=>'fixture-token-'.$i, 'webhookSecret'=>'synthetic-'.$i,
            'storageBotName'=>'@original_'.$i, 'botProfile'=>$profile, 'babymetalFeedEnabled'=>$i!==7,
            'babymetalFeedChatId'=>-1000-$i,
            'jobs'=>match ($i) {
                1, 4 => [], // Both shared jobs.
                2, 5 => ['second'=>false],
                3 => ['first'=>false, 'second'=>['args'=>['--alert','hanabie']]+$job],
                6 => ['first'=>false],
                7 => ['second'=>['args'=>['--alert=stats']]+$job],
                default => ['first'=>false, 'second'=>false],
            },
        ];
    }
    $registry['profiles']['sample-4']['feed'] = ['terms'=>['Custom']];
    $registry['profiles']['sample-4']['shop'] = ['group_code'=>'G008'];
    $registry['profiles']['sample-5']['feed'] = ['terms'=>[], 'query'=>'Custom query', 'excluded_channels'=>[]];
    $registry['profiles']['sample-6']['shop'] = ['import_legacy'=>false];
    return $registry;
}

$root = sys_get_temp_dir().'/theme-import-'.bin2hex(random_bytes(8));
mkdir($root, 0700);
$file = $root.'/config.php';
$backups = $root.'/backups';
mkdir($backups, 0700);
mkdir($root.'/runtime', 0700);
try {
    $original = fixtureRegistry($root);
    $updated = LegacyThemeSettings::migrate($original);
    importCheck(LegacyThemeSettings::migrate($updated) === $updated, 'Repeated import changed settings');
    $constants = (new ReflectionClass(BabymetalFeed::class))->getConstants();
    parse_str(parse_url(Hanabie::SONY_MUSIC_SHOP_URL, PHP_URL_QUERY), $shop);
    $feed = $updated['profiles']['sample-1']['feed'];
    importCheck($feed['terms'] === explode('|', $constants['YOUTUBE_API_QUERY'])
        && $feed['api_query'] === $constants['YOUTUBE_API_QUERY']
        && $feed['query'] === $constants['SEARCH_QUERIES'][0]
        && $feed['search_queries'] === $constants['SEARCH_QUERIES']
        && $feed['priority_channel_ids'] === $constants['PRIORITY_YOUTUBE_CHANNEL_IDS']
        && $feed['relevant_channels'] === $constants['RELEVANT_CHANNELS']
        && $feed['excluded_channels'] === $constants['EXCLUDED_CHANNELS']
        && $feed['video_title_pattern'] === $constants['VIDEO_TITLE_PATTERN']
        && $feed['excluded_video_pattern'] === $constants['EXCLUDED_VIDEO_PATTERN']
        && $feed['excluded_news_authors'] === $constants['BLOCKED_NEWS_AUTHORS']
        && $feed['excluded_news_terms'] === $constants['BLOCKED_NEWS_TERMS']
        && $feed['excluded_web_domains'] === $constants['BLOCKED_WEB_DOMAINS']
        && $feed['excluded_web_terms'] === $constants['BLOCKED_WEB_TERMS'], 'Collector settings changed');
    $expected = $original;
    foreach ([1, 2, 5] as $i) {
        $expected['profiles']['sample-'.$i]['feed'] = $i===5
            ? ['query'=>'Custom query','excluded_channels'=>[]] + $feed : $feed;
    }
    foreach ([1, 3, 6] as $i) {
        $expected['profiles']['sample-'.$i]['shop']['group_code'] = $shop['cd'];
    }
    // Order of new fields within a partial section may differ.
    $partial = $updated['profiles']['sample-5']['feed'];
    ksort($partial);
    ksort($expected['profiles']['sample-5']['feed']);
    $ordered = $updated;
    $ordered['profiles']['sample-5']['feed'] = $partial;
    importCheck($ordered === $expected, 'Unrelated settings changed or an override was ignored');
    foreach ($updated['bots'] as $id=>$bot) {
        $jobs = array_replace($updated['shared']['jobs'], $bot['jobs']);
        importCheck(BotProfile::missingJobSettings(PlatformConfig::forBot($updated, $id), $jobs) === [],
            'Active profile still fails the scheduler preflight');
    }
    $shared = $original;
    $shared['bots']['fixture-3']['botProfile'] = 'sample-2';
    $combined = LegacyThemeSettings::migrate($shared);
    importCheck($combined['profiles']['sample-2']['feed'] === $feed
        && $combined['profiles']['sample-2']['shop']['group_code'] === $shop['cd']
        && $combined['profiles']['sample-3'] === $original['profiles']['sample-3'], 'Shared profile lost a job');

    $entries = [];
    foreach ($original as $name=>$value) {
        $entries[] = var_export($name,true).' => '.($name === 'version' ? '$schemaVersion' : var_export($value,true));
    }
    $expression = '$schemaVersion = 1 + 1; // keep the operator expression';
    $handWritten = "<?php\n".$expression."\nreturn [\n".implode(",\n", $entries).",\n];\n";
    $copies = [];
    foreach (['<?php return '.var_export($original,true).';', $handWritten] as $input) {
        file_put_contents($file, $input);
        chmod($file, 0600);
        importCheck(ThemeConfigUpgrade::apply($file), 'Missing scheduled settings were not written');
        importCheck(PlatformConfig::readFile($file) === $updated, 'Saved registry differs from validated settings');
        $written = file_get_contents($file);
        privateContents($file, $written);
        if ($input === $handWritten) {
            importCheck(str_contains($written, $expression) && str_contains($written, "'version' => ".'$schemaVersion'),
                'Hand-written settings or comments were flattened');
        }
        $fresh = array_diff(scandir($backups), ['.','..'], array_keys($copies));
        importCheck(count($fresh) === 1, 'Expected a unique backup');
        $copies[reset($fresh)] = $input;
        foreach ($copies as $name=>$bytes) privateContents($backups.'/'.$name, $bytes);
        importCheck(!ThemeConfigUpgrade::apply($file), 'Idempotent deployment should be a no-op');
        privateContents($file, $written);
        importCheck(count(scandir($backups)) === count($copies)+2, 'No-op created another backup');
    }

    // The existing file is operator-owned and must remain intact after its value moves inline.
    $fromFile = $original;
    unset($fromFile['shared']['youtubeApiKey']);
    $keyPath = $root.'/synthetic-value';
    $fromFile['shared']['youtubeApiKeyFile'] = $keyPath;
    $fixtureValue = 'fixture-'.bin2hex(random_bytes(5));
    file_put_contents($keyPath, $fixtureValue."\n");
    chmod($keyPath, 0600);
    $input = '<?php return '.var_export($fromFile, true).';';
    file_put_contents($file, $input);
    importCheck(ThemeConfigUpgrade::apply($file), 'Legacy file setting was not migrated');
    $migrated = PlatformConfig::readFile($file);
    importCheck(($migrated['shared']['youtubeApiKey'] ?? null) === $fixtureValue
        && $migrated['profiles'] === $updated['profiles'] && $migrated['bots'] === $original['bots'],
        'Legacy file value missing from shared settings or copied into the wrong scope');
    privateContents($keyPath, $fixtureValue."\n");
    $fresh = array_diff(scandir($backups), ['.','..'], array_keys($copies));
    importCheck(count($fresh) === 1, 'Expected one backup before moving the legacy setting');
    $copies[reset($fresh)] = $input;
    importCheck(!ThemeConfigUpgrade::apply($file), 'Imported file value must not be copied twice');

    $refuse = static function (array $invalid) use ($file): void {
        $input = '<?php return '.var_export($invalid,true).';';
        file_put_contents($file, $input);
        try {
            ThemeConfigUpgrade::apply($file);
        } catch (RuntimeException) {
            privateContents($file, $input);
            return;
        }
        throw new RuntimeException('Unsafe registry update was not refused');
    };
    $bad = $original;
    $bad['profiles']['sample-6']['shop']['group_code'] = 'invalid!';
    $refuse($bad);
    $bad = $original;
    $bad['deployment']['backupRoot'] = $root.'/not-a-directory';
    file_put_contents($bad['deployment']['backupRoot'], 'fixture');
    $refuse($bad);
    $bad['deployment']['engineRoot'] = $root.'/public';
    $bad['deployment']['backupRoot'] = $root.'/public/backups';
    mkdir($bad['deployment']['backupRoot'], 0700, true);
    $refuse($bad);
    importCheck(count(scandir($bad['deployment']['backupRoot'])) === 2, 'Backup was exposed inside the engine');
    foreach ($copies as $name=>$bytes) privateContents($backups.'/'.$name, $bytes);
    echo "Theme import passed (20 profiles, active jobs, backups, retries and failure handling).\n";
} finally {
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($root);
}
