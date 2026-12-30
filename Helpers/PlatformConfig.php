<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** One private platform configuration; bot IDs are chosen by trusted entrypoints. */
final class PlatformConfig
{
    public const DEFAULT_BOT_API_HOST = 'http://127.0.0.1:8081';

    public const SHARED_CREDENTIAL_FIELDS = [
        'dbUser', 'dbPass', 'dbHost', 'dbName', 'dbPort', 'chatGptApiKey', 'geminiApiKey', 'lrclibApiKey',
        'perplexApiKey', 'qwenApiKey', 'instaDownloaderRapidApiKeys',
        'instaDownloaderRapidApiKey', 'rapidApiSpotifyKey', 'logViewerPassword', 'youtubeApiKey',
    ];

    public static function bootstrap(string $file): array
    {
        try{$raw=(static fn($path)=>require $path)($file);}catch(\Throwable){throw new \RuntimeException('Cannot load platform configuration');}
        if(!is_array($raw))throw new \RuntimeException('Invalid configuration');return $raw;
    }

    public static function readFile(string $file, bool $withRevision = false): array
    {
        $raw = self::bootstrap($file);
        if (($raw['version'] ?? null) !== 3) return $raw;
        try {
            require_once __DIR__.'/PlatformRegistry.php';
            $snapshot = (new PlatformRegistry($raw))->read();
            $platform = $snapshot['platform'];
            if ($withRevision) $platform['_platformRevision'] = $snapshot['revision'];
            return $platform;
        } catch (\Throwable) {
            // This method also runs before the public webhook has authenticated.
            throw new \RuntimeException('Platform settings unavailable');
        }
    }

    public static function load(string $file, string $botId): array
    {
        if (!str_starts_with($file, '/') || !is_file($file)) {
            throw new \RuntimeException('Private platform configuration unavailable');
        }
        $platform = self::readFile($file, withRevision: true);
        return self::forBot($platform, $botId);
    }

    public static function webhookIdentity(array $platform,string $secret): string
    {
        if($secret==='')throw new \InvalidArgumentException('Webhook secret is required');
        $match=null;$seen=[];
        foreach($platform['bots']??[] as $id=>$bot){
            $known=$bot['webhookSecret']??'';
            if(!is_string($known)||$known===''||isset($seen[hash('sha256',$known)]))throw new \RuntimeException('Webhook secrets must be present and unique');
            $seen[hash('sha256',$known)]=true;
            if(hash_equals($known,$secret))$match=(string)$id;
        }
        if($match===null)throw new \InvalidArgumentException('Unknown webhook identity');
        return $match;
    }

    public static function forBot(mixed $platform, string $botId): array
    {
        if (!is_array($platform) || !in_array($platform['version'] ?? null,[1,2],true)
            || !is_array($platform['shared'] ?? null) || !is_array($platform['bots'] ?? null)
            || !preg_match('/^[a-z0-9][a-z0-9_-]*$/D', $botId)
            || !is_array($platform['bots'][$botId] ?? null)) {
            throw new \RuntimeException('Invalid platform configuration or unknown bot');
        }
        $shared = $platform['shared']; $bot = $platform['bots'][$botId];
        $unified=$platform['version']===2;
        if($unified){
            foreach(['profileRoot','translationRoot'] as $field)if(array_key_exists($field,$shared))throw new \RuntimeException('Version 2 resources must be inline in the one configuration');
            if(!isset($shared['dbPrefix'],$shared['runtimeRoot'],$platform['deployment']['webhookUrl']))throw new \RuntimeException('Shared storage and invoker must be configured');
            foreach(['dbPrefix','runtimeRoot','botHost','profileRoot','translationRoot','babymetalFeedState','babymetalFeedLock','babymetalYouTubeApiState','youtubeApiKeyFile'] as $field)if(array_key_exists($field,$bot))throw new \RuntimeException('Per-instance stores/routes are not supported');
            $shared['botHost']=$platform['deployment']['webhookUrl'];
            $shared['profiles']=$platform['profiles']??[];
            $shared['translationCatalogues']=$platform['translations']??[];
            $shared['_platformVersion']=2;
        }
        if (array_key_exists('aiModelCatalogue', $bot)) {
            throw new \RuntimeException('The model catalogue must be platform-owned');
        }
        foreach ([$shared, $bot] as $scope) {
            if (array_key_exists('allowedAiModels', $scope)
                && (!is_array($scope['allowedAiModels']) || !array_is_list($scope['allowedAiModels']))) {
                throw new \RuntimeException('Expected a list of permitted models');
            }
        }
        if (isset($shared['allowedAiModels'], $bot['allowedAiModels'])
            && array_diff($bot['allowedAiModels'], $shared['allowedAiModels'])) {
            throw new \RuntimeException('Bot may only narrow permitted models');
        }
        if (array_key_exists('botApiHost', $bot)) {
            throw new \RuntimeException('Telegram transport must be platform-owned');
        }
        $nas = $shared['youtubeNas'] ?? null;
        if (array_key_exists('youtubeNas', $bot) || (array_key_exists('youtubeNas', $shared) && (
            !$unified || !is_array($nas) || !is_int($nas['port'] ?? null) || $nas['port'] < 1 || $nas['port'] > 65535
            || !is_string($nas['path'] ?? null) || !preg_match('~^/[a-zA-Z0-9/_-]+$~D', $nas['path'])
            || !is_string($nas['token'] ?? null) || !preg_match('/^[a-zA-Z0-9_-]{43,128}$/D', $nas['token'])
        ))) {
            throw new \RuntimeException('Expected shared YouTube NAS settings');
        }
        if (array_key_exists('mediaDownloader', $bot)
            || (array_key_exists('mediaDownloader', $shared)
                && !in_array($shared['mediaDownloader'], ['libreget', 'rapidapi'], true))) {
            throw new \RuntimeException('Expected one shared media downloader (libreget or rapidapi)');
        }
        foreach (['spotifyDownloader'=>'Spotify', 'instagramStoriesDownloader'=>'Instagram Stories'] as $field=>$service) {
            if (array_key_exists($field, $bot)
                || (array_key_exists($field, $shared) && !in_array($shared[$field], ['rapidapi', 'disabled'], true))) {
                throw new \RuntimeException("Expected one shared $service downloader (rapidapi or disabled)");
            }
        }
        foreach (self::SHARED_CREDENTIAL_FIELDS as $field) {
            if (array_key_exists($field, $bot)) {
                throw new \RuntimeException('Service credentials must be platform-owned');
            }
        }
        foreach (array_merge(['botApiToken','webhookSecret','botName','storageBotName'],$unified?[]:['dbPrefix','runtimeRoot']) as $field) {
            if (array_key_exists($field, $shared)) {
                throw new \RuntimeException('Bot identity and private state must be bot-scoped');
            }
        }
        if (empty($bot['botApiToken']) || empty($bot['botName']) || !isset(($unified?$shared:$bot)['dbPrefix'])) {
            throw new \RuntimeException('Incomplete bot identity');
        }
        // Operational policies stay shallow-merged, but superadmins are additive:
        // the platform roster applies to every bot; a local roster cannot revoke it.
        require_once __DIR__.'/ChatSettings.php';
        $global=ChatSettings::superAdmins(['superAdminIds'=>$shared['superAdminIds']??[]]);
        $local=ChatSettings::superAdmins(['superAdminIds'=>$bot['superAdminIds']??[]]);
        $resolved=array_replace(['superAdminIds'=>[], 'botApiHost'=>self::DEFAULT_BOT_API_HOST],$shared,$bot);
        unset($resolved['_platformRevision']);
        if (isset($platform['_platformRevision'])) $resolved['_platformRevision'] = $platform['_platformRevision'];
        $resolved['superAdminIds']=array_values(array_unique(array_merge($global,$local)));
        return $resolved;
    }
}
