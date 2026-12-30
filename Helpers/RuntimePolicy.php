<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

require_once __DIR__.'/BotProfile.php';
require_once __DIR__.'/ChatSettings.php';
require_once __DIR__.'/AiModelCatalogue.php';

/** Validated, non-secret operational settings; theme and credentials are separate. */
final class RuntimePolicy
{
    public static function validate(array $policy, bool $complete = false, array $config = []): void
    {
        if (array_diff(array_keys($policy), ['modules','features','ai','activation_required','downloads_from_channels','spam_debug_recipient'])) {
            throw new \InvalidArgumentException('Unknown runtime setting');
        }
        if ($complete && array_diff(['modules','features','ai','activation_required'],array_keys($policy))) {
            throw new \InvalidArgumentException('Incomplete bot policy');
        }
        if (isset($policy['modules'])) {
            if (!is_array($policy['modules'])) { throw new \InvalidArgumentException('Invalid modules'); }
            ModuleRegistry::installed()->classes($policy['modules']);
        }
        if (array_key_exists('spam_debug_recipient',$policy) && (!is_int($policy['spam_debug_recipient']) || $policy['spam_debug_recipient']<0)) { throw new \InvalidArgumentException('Invalid spam debug recipient'); }
        if (array_key_exists('downloads_from_channels',$policy) && !is_bool($policy['downloads_from_channels'])) { throw new \InvalidArgumentException('Invalid channel download policy'); }
        if (array_key_exists('activation_required',$policy) && !is_bool($policy['activation_required'])) { throw new \InvalidArgumentException('Invalid activation policy'); }
        if (isset($policy['features'])) {
            if (!is_array($policy['features'])) { throw new \InvalidArgumentException('Invalid features'); }
            $features = ChatSettings::features();
            if ($complete && array_diff_key($features, $policy['features'], ModuleRegistry::installed()->legacyDefaults())) { throw new \InvalidArgumentException('Incomplete feature defaults'); }
            foreach ($policy['features'] as $feature=>$enabled) {
                if (!isset($features[$feature]) || !is_bool($enabled)) { throw new \InvalidArgumentException('Invalid feature'); }
            }
        }
        if (isset($policy['ai'])) {
            $ai=$policy['ai'];
            if (!is_array($ai) || array_diff(array_keys($ai),['enabled','model','web_search','images','image_analysis'])) { throw new \InvalidArgumentException('Invalid AI policy'); }
            foreach ($ai as $key=>$value) {
                if ($key === 'model') {
                    if (!is_string($value)) throw new \InvalidArgumentException('Invalid model identifier');
                    (new AiModelCatalogue($config))->select($value);
                } elseif (!is_bool($value)) { throw new \InvalidArgumentException('Invalid AI value'); }
            }
            if ($complete && array_diff(['enabled','model','web_search','images','image_analysis'],array_keys($ai))) { throw new \InvalidArgumentException('Incomplete AI policy'); }
        }
        foreach ($policy as $value) { if ($value===null) { throw new \InvalidArgumentException('Null policy values are not supported'); } }
    }

    public static function merge(array $base,array $override): array
    {
        foreach ($override as $key=>$value) {
            $base[$key]=in_array($key,['features','ai'],true) ? array_replace($base[$key]??[],$value) : $value;
        }
        return $base;
    }

    public static function forChat(array $config,int $chatId): array
    {
        if (!isset($config['runtimePolicies'])) { return $config; }
        $base=$config['runtimePolicies'][0]??null;
        if (!is_array($base)) { throw new \RuntimeException('Missing database bot policy'); }
        $config['runtimeSettings']=self::merge($base,$chatId!==0 ? ($config['runtimePolicies'][$chatId]??[]) : []);
        self::validate($config['runtimeSettings'],true,$config);
        $config['runtimeSettings']['features'] += ModuleRegistry::installed()->legacyDefaults();
        return $config;
    }
}
