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

    public static function names(): array { return ['koba','ingress','prolosos']; }

    public static function resolve(array $config, ?string $chatTheme = null): array
    {
        $default = $config['botProfile'] ?? 'koba';
        $allowed = $config['allowedProfiles'] ?? [$default];
        if (!is_string($default) || !is_array($allowed) || !array_is_list($allowed)
            || !in_array($default, $allowed, true)) { throw new \InvalidArgumentException('Invalid profile configuration'); }
        foreach ($allowed as $theme) {
            if (!is_string($theme) || !in_array($theme,self::names(),true)) { throw new \InvalidArgumentException('Unknown profile'); }
        }
        $selected = $chatTheme ?? $default;
        if (!in_array($selected,$allowed,true)) { throw new \InvalidArgumentException('Profile is not installed for this instance'); }
        $profile = require dirname(__DIR__).'/profiles/'.$selected.'/profile.php';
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
        return trim(file_get_contents(dirname(__DIR__).'/profiles/'.$profile['id'].'/'.$file));
    }

    public static function mentioned(array $profile,string $text,string $username): bool
    {
        if ($profile['mention_pattern']===null) { return false; }
        return preg_match('/(?<![\p{L}\p{N}_])(?:'.$profile['mention_pattern'].'|@'.preg_quote($username,'/').')(?![\p{L}\p{N}_])/iu',$text)===1;
    }
}
