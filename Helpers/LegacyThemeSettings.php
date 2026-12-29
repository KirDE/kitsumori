<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use kirde\KobametalBot\BabymetalFeed;
use kirde\KobametalBot\Hanabie;
use RuntimeException;

/** Prepare only the missing settings for collectors already scheduled by the operator. */
final class LegacyThemeSettings
{
    public static function migrate(#[\SensitiveParameter] array $platform): array
    {
        if (($platform['version'] ?? null) !== 2 || !is_array($platform['bots'] ?? null)) {
            throw new RuntimeException('Theme migration requires a shared platform');
        }

        foreach ($platform['bots'] as $id => $bot) {
            $config = PlatformConfig::forBot($platform, (string)$id);
            $jobs = array_replace($platform['shared']['jobs'] ?? [], $bot['jobs'] ?? []);
            $missing = BotProfile::missingJobSettings($config, $jobs);
            if (!$missing) continue;

            $name = $config['botProfile'] ?? 'default';
            $profile = $platform['profiles'][$name] ?? null;
            if (!is_array($profile)) {
                throw new RuntimeException('Scheduled collector requires an existing inline profile');
            }
            if (in_array('feed.terms', $missing, true)) {
                $profile['feed'] = self::fill($profile['feed'] ?? [], 'terms', BabymetalFeed::legacyProfileSettings());
            }
            if (in_array('shop.group_code', $missing, true)) {
                parse_str((string)parse_url(Hanabie::SONY_MUSIC_SHOP_URL, PHP_URL_QUERY), $query);
                $profile['shop'] = self::fill($profile['shop'] ?? [], 'group_code', ['group_code' => $query['cd'] ?? '']);
            }
            $platform['profiles'][$name] = $profile;
            if (BotProfile::missingJobSettings(PlatformConfig::forBot($platform, (string)$id), $jobs)) {
                throw new RuntimeException('Could not resolve scheduled collector settings');
            }
        }
        return $platform;
    }

    /** Existing lists, flags and overrides take precedence over the built-in policy. */
    private static function fill(mixed $section, string $required, array $defaults): array
    {
        if (!is_array($section)) {
            throw new RuntimeException('Invalid collector settings');
        }
        $value = $section[$required] ?? null;
        if ($value !== null && $value !== [] && !(is_string($value) && trim($value) === '')) {
            throw new RuntimeException('Invalid operator setting requires reconciliation');
        }
        $section[$required] = $defaults[$required];
        return $section + $defaults;
    }
}
