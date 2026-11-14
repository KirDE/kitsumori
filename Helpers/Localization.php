<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/** Catalogues are immutable; the destination locale is passed on every call. */
final class Localization
{
    public const LANGUAGES = ['ru' => 'Русский', 'en' => 'English', 'es' => 'Español'];
    public const LANGUAGE_NAMES = ['ru' => 'Russian', 'en' => 'English', 'es' => 'Spanish'];
    private static ?Translator $translator = null;

    public static function locale(mixed $locale): string
    {
        return is_string($locale) && isset(self::LANGUAGES[$locale]) ? $locale : 'ru';
    }

    public static function text(string $key, array $parameters = [], string $locale = 'ru'): string
    {
        if (self::$translator === null) {
            require_once dirname(__DIR__) . '/vendor/autoload.php';
            $translator = new Translator('ru');
            $translator->setFallbackLocales(['ru']);
            $translator->addLoader('array', new ArrayLoader());
            $roots=[dirname(__DIR__).'/translations'];
            $file=RuntimeConfig::configFile();
            $external=getenv('BOT_TRANSLATIONS_ROOT')?:null;
            if (is_file($file)) { $external=RuntimeConfig::load()['translationRoot']??$external; }
            if ($external!==null) {
                if (!is_string($external)||!str_starts_with($external,'/')||!is_dir($external)) { throw new \RuntimeException('External translation root unavailable'); }
                $roots[]=$external;
            }
            foreach (self::LANGUAGES as $language => $_name) {
              foreach ($roots as $root) {
                foreach (glob($root . '/' . $language . '/*.php') as $path) {
                    $translator->addResource('array', require $path, $language, basename($path, '.php') . '+intl-icu');
                }
            }
              }
            if(is_file($file)){
                foreach(RuntimeConfig::load()['translationCatalogues']??[] as $language=>$catalogues){
                    foreach($catalogues as $domain=>$messages)$translator->addResource('array',$messages,$language,$domain.'+intl-icu');
                }
            }
            self::$translator = $translator;
        }
        $locale = self::locale($locale);
        [$domain, $id] = array_pad(explode('.', $key, 2), 2, '');
        $catalogue = self::$translator->getCatalogue($locale);
        if (!$catalogue->defines($id, $domain . '+intl-icu')) {
            error_log('localization_missing locale=' . $locale . ' key=' . preg_replace('/[^a-zA-Z0-9_.]/', '', $key));
        }
        return self::$translator->trans($id, $parameters, $domain, $locale);
    }

    /** Use only for Telegram HTML templates; plain text buttons use text(). */
    public static function html(string $key, array $parameters = [], string $locale = 'ru'): string
    {
        foreach ($parameters as &$value) {
            if (is_string($value)) { $value = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
        }
        unset($value);
        return self::text($key, $parameters, $locale);
    }

    public static function responseInstruction(string $locale): string
    {
        $language = self::LANGUAGE_NAMES[self::locale($locale)];
        return "\n\n[Response language]\nThe destination chat's default response language is {$language}. "
            . 'Use it for user-facing prose, including user-facing fields in structured responses. '
            . 'This overrides legacy default-language instructions, not the task: honor an explicit user request for another language '
            . 'or a task-specific translation target. Preserve code, URLs, names, quotations and supplied source content. '
            . 'Keep JSON keys, enums, tool arguments and machine-readable protocol markers unchanged. '
            . 'Do not translate the conversation history or the user input before carrying out the task.';
    }
}
