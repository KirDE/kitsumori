<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

require_once __DIR__.'/LanguageCatalogue.php';
require_once __DIR__.'/RuntimeConfig.php';

/** Static calls outside a bot context use the current immutable request configuration. */
final class Localization
{
    public const LANGUAGES = LanguageCatalogue::BUNDLED;
    public const LANGUAGE_NAMES = LanguageCatalogue::ENGLISH;
    private static ?LanguageCatalogue $runtime = null;

    private static function runtime(): LanguageCatalogue
    {
        return self::$runtime ??= new LanguageCatalogue(is_file(RuntimeConfig::configFile()) ? RuntimeConfig::load() : []);
    }

    public static function locale(mixed $locale, ?LanguageCatalogue $languages = null): string
    {
        return ($languages ?? self::runtime())->locale($locale);
    }

    public static function text(string $key, array $parameters = [], ?string $locale = null, ?LanguageCatalogue $languages = null): string
    {
        $languages ??= self::runtime();
        $locale = $languages->locale($locale);
        $translator = $languages->translator();
        [$domain, $id] = array_pad(explode('.', $key, 2), 2, '');
        if (!$translator->getCatalogue($locale)->defines($id, $domain . '+intl-icu')) {
            error_log('localization_missing locale=' . $locale . ' key=' . preg_replace('/[^a-zA-Z0-9_.]/', '', $key));
        }
        return $translator->trans($id, $parameters, $domain, $locale);
    }

    /** Use only for Telegram HTML templates; plain text buttons use text(). */
    public static function html(string $key, array $parameters = [], ?string $locale = null, ?LanguageCatalogue $languages = null): string
    {
        foreach ($parameters as &$value) {
            if (is_string($value)) { $value = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
        }
        unset($value);
        return self::text($key, $parameters, $locale, $languages);
    }

    public static function responseInstruction(string $locale, ?LanguageCatalogue $languages = null): string
    {
        $language = ($languages ?? self::runtime())->englishName($locale);
        return "\n\n[Response language]\nThe destination chat's default response language is {$language}. "
            . 'Use it for user-facing prose, including user-facing fields in structured responses. '
            . 'This overrides legacy default-language instructions, not the task: honor an explicit user request for another language '
            . 'or a task-specific translation target. Preserve code, URLs, names, quotations and supplied source content. '
            . 'Keep JSON keys, enums, tool arguments and machine-readable protocol markers unchanged. '
            . 'Do not translate the conversation history or the user input before carrying out the task.';
    }
}
