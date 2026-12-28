<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Themes are trusted packages, not bot credentials or model/spending tiers. */
final class BotProfile
{
    private const MODULES = [
        'ai'=>'AiModule','chat'=>'ChatModule','chat_settings'=>'ChatSettingsModule',
        'eva'=>'EvaModule','game'=>'GameModule','help'=>'HelpModule','image_edit'=>'ImageEditModule',
        'image_file'=>'ImageFileModule','image'=>'ImageModule','instagram'=>'InstagramModule',
        'meme'=>'MemeModule','music'=>'MusicModule','psycho'=>'PsychoModule','question'=>'QuestionModule',
        'settings'=>'SettingsModule','song'=>'SongModule','spam'=>'SpamModule','spotify'=>'SpotifyModule',
        'summary'=>'SummaryModule','translate'=>'TranslateModule','treat'=>'TreatModule',
        'user'=>'UserModule','wallet'=>'WalletModule','welcome'=>'WelcomeModule',
        'code'=>'CodeModule','bottle'=>'BottleModule',
    ];

    private static function root(array $config): ?string
    {
        $root=$config['profileRoot']??(getenv('BOT_PROFILE_ROOT')?:null);
        if ($root!==null && (!is_string($root) || !str_starts_with($root,'/') || !is_dir($root))) {
            throw new \InvalidArgumentException('External profile root unavailable');
        }
        return $root;
    }
    public static function names(array $config=[]): array
    {
        if(isset($config['profiles'])&&is_array($config['profiles']))return array_keys($config['profiles'])?:['default'];
        $root=self::root($config);
        if ($root===null) { return ['default']; }
        return array_values(array_map('basename',array_filter(glob($root.'/*',GLOB_ONLYDIR)?:[],
            static fn($d)=>preg_match('/^[a-z0-9][a-z0-9_-]*$/D',basename($d)) && is_file($d.'/profile.php'))));
    }
    public static function resolve(array $config, ?string $chatTheme = null): array
    {
        $default=$config['botProfile']??'default';
        $allowed=$config['allowedProfiles']??[$default];
        if (!is_string($default)||!is_array($allowed)||!array_is_list($allowed)||!in_array($default,$allowed,true)) {
            throw new \InvalidArgumentException('Invalid profile configuration');
        }
        foreach ($allowed as $theme) {
            if (!is_string($theme)||!in_array($theme,self::names($config),true)) { throw new \InvalidArgumentException('Unknown external profile'); }
        }
        $selected=$chatTheme??$default;
        if (!in_array($selected,$allowed,true)) { throw new \InvalidArgumentException('Profile is not installed for this instance'); }
        $root=self::root($config);
        if(isset($config['profiles'][$selected])){$profile=$config['profiles'][$selected];$root=null;}
        elseif ($root!==null) { $profile=require $root.'/'.$selected.'/profile.php'; }
        else {
            $profile=['title'=>'Assistant','translations'=>[],'passive_private'=>false,'mention_pattern'=>null,
                'modules'=>['ai','chat','chat_settings','help','question','settings','spam','summary','translate'],
                'legacy_reactions'=>false,'legacy_commands'=>false,'activation_required'=>false,'passive_activated'=>false,'features'=>[]];
        }
        if (!is_array($profile)) { throw new \InvalidArgumentException('Invalid external profile'); }
        $profile['resourceRoot']=$root===null?null:$root.'/'.$selected;
        // Downloaders are shared core capabilities, independent of the chat theme.
        $profile['modules'] = array_values(array_unique(array_merge($profile['modules'], ['instagram','spotify'])));
        $profile['features'] = array_replace(array_fill_keys([
            'media_spotify','media_instagram','media_youtube','media_tiktok','media_facebook','media_twitter','media_pinterest',
        ], true), $profile['features']);
        if (isset($config['runtimeSettings'])) {
            require_once __DIR__.'/RuntimePolicy.php';
            RuntimePolicy::validate($config['runtimeSettings'],true);
            $settings=$config['runtimeSettings'];
            $profile['modules']=$settings['modules'];
            $profile['features']=$settings['features'];
            $profile['activation_required']=$settings['activation_required'];
        }
        $profile['id'] = $selected;
        return $profile;
    }

    public static function classes(array $profile): array
    {
        $classes=[];
        foreach ($profile['modules'] as $module) {
            if (!isset(self::MODULES[$module]) || isset($classes[$module])) { throw new \InvalidArgumentException('Invalid profile module'); }
            $classes[$module]='kirde\\KobametalBot\\Modules\\'.self::MODULES[$module];
        }
        foreach (['question'=>['ai'],'chat'=>['ai'],'image'=>['ai','wallet'],'game'=>['ai','wallet'],
            'meme'=>['ai','wallet'],'image_edit'=>['ai','wallet'],'treat'=>['wallet'],'summary'=>['ai'],'translate'=>['ai'],'music'=>['ai'],'psycho'=>['ai'],'user'=>['ai']] as $module=>$dependencies) {
            if (isset($classes[$module]) && array_diff($dependencies,array_keys($classes))) { throw new \InvalidArgumentException('Missing module dependency'); }
        }
        return $classes;
    }

    public static function prompt(array $profile, string $mode, bool $private = true): string
    {
        if (!in_array($mode,['question','image','chat'],true)) { throw new \InvalidArgumentException('Unknown prompt mode'); }
        $file=$mode.'.txt';
        if ($mode==='chat') { $file=$profile['chat_prompt']??null; }
        if ($mode==='question' && !$private) { $file=$profile['group_prompt']??$file; }
        if ($file===null) { return ''; }
        return self::asset($profile,$file);
    }

    /** Read-only upgrade diagnostics. Return field names only, never profile values or bot IDs. */
    public static function missingJobSettings(array $config, array $jobs): array
    {
        $profile = $config['profiles'][$config['botProfile'] ?? 'default'] ?? [];
        $missing = [];
        foreach ($jobs as $job) {
            if (!$job) continue;
            $script = $job['script'] ?? '';
            if ($script === 'cli_babymetal_feed.php' && !empty($config['babymetalFeedEnabled'])
                && !self::strings($profile['feed']['terms'] ?? [])) {
                $missing['feed.terms'] = true;
            }
            $args = array_values($job['args'] ?? []);
            $index = array_search('--alert', $args, true);
            $shopAlert = in_array('--alert=hanabie', $args, true)
                || ($index !== false && ($args[$index + 1] ?? '') === 'hanabie');
            $group = $profile['shop']['group_code'] ?? '';
            if ($script === 'cli_alert.php' && $shopAlert
                && (!is_string($group) || !preg_match('/^[A-Z0-9]{1,32}$/D', $group))) {
                $missing['shop.group_code'] = true;
            }
        }
        return array_keys($missing);
    }

    /** Optional inline instructions or a list of alternatives for this chat. */
    public static function choice(array $profile, string $key, string $fallback): string
    {
        $options = self::strings($profile['prompts'][$key] ?? []);
        return $options ? $options[array_rand($options)] : $fallback;
    }

    public static function strings(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];
        $result = [];
        foreach ($values as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $result[] = trim($entry);
            }
        }
        return $result;
    }

    public static function asset(array $profile,string $file): string
    {
        if (!preg_match('/^[a-z0-9_-]+\.txt$/D',$file)) { throw new \InvalidArgumentException('Invalid profile asset'); }
        if(isset($profile['prompts'][$file]))return trim((string)$profile['prompts'][$file]);
        if (empty($profile['resourceRoot'])) { return ''; }
        $path=$profile['resourceRoot'].'/'.$file;
        if (!is_file($path)) { throw new \RuntimeException('External profile asset unavailable'); }
        return trim(file_get_contents($path));
    }

    public static function mentioned(array $profile,string $text,string $username): bool
    {
        if ($profile['mention_pattern']===null) { return false; }
        return preg_match('/(?<![\p{L}\p{N}_])(?:'.$profile['mention_pattern'].'|@'.preg_quote($username,'/').')(?![\p{L}\p{N}_])/iu',$text)===1;
    }
}
