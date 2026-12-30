<?php

declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

use InvalidArgumentException;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/** One resolved bot's selectable languages, translation resources and fallback order. */
final class LanguageCatalogue
{
    public const BUNDLED = ['ru'=>'Русский', 'en'=>'English', 'es'=>'Español'];
    public const ENGLISH = ['ru'=>'Russian', 'en'=>'English', 'es'=>'Spanish'];
    public readonly array $names;
    public readonly string $default;
    private array $english = self::ENGLISH;
    private array $fallbacks;
    private array $resources;
    private ?string $root;
    private ?Translator $translator = null;

    public function __construct(#[\SensitiveParameter] array $config)
    {
        $names = self::BUNDLED;
        $this->resources = $config['translationCatalogues'] ?? [];
        $this->root = $config['translationRoot'] ?? (getenv('BOT_TRANSLATIONS_ROOT') ?: null);
        foreach ($this->resources as $code => $domains) {
            if (!is_array($domains)) throw new InvalidArgumentException('Invalid language resources');
            // Legacy overrides without metadata remain valid. They never turn
            // an incomplete translation into a new language button by accident.
            if (!array_key_exists('_meta', $domains)) continue;
            $meta = $domains['_meta'];
            if (!is_string($code) || !preg_match('/^[a-z]{2,3}$/D', $code) || !is_array($meta)
                || array_diff(array_keys($meta), ['name','english'])
                || !self::validName($meta['name'] ?? null) || !self::validName($meta['english'] ?? null)) {
                throw new InvalidArgumentException('Invalid language metadata');
            }
            $names[$code] = $meta['name'];
            $this->english[$code] = $meta['english'];
        }
        $policy = array_key_exists('localization', $config) ? $config['localization'] : [];
        if (!is_array($policy) || array_diff(array_keys($policy), ['enabled','default','fallbacks'])
            || in_array(null, $policy, true)) {
            throw new InvalidArgumentException('Invalid localization policy');
        }
        $enabled = self::selection($policy['enabled'] ?? array_keys($names), $names);
        $options = [];
        foreach ($enabled as $code) $options[$code] = $names[$code];
        $this->names = $options;
        $default = $policy['default'] ?? $enabled[0];
        if (!is_string($default) || !isset($this->names[$default])) throw new InvalidArgumentException('Unavailable default locale');
        $this->default = $default;
        $this->fallbacks = self::selection($policy['fallbacks'] ?? array_values(array_unique([$default,'ru'])), $names);
    }

    private static function validName(mixed $name): bool
    {
        return is_string($name) && trim($name) === $name && preg_match("/^\\p{L}[\\p{L}\\p{M} .()'’-]{0,63}$/uD", $name) === 1;
    }

    private static function selection(mixed $codes, array $names): array
    {
        if (!is_array($codes) || !array_is_list($codes) || !$codes) throw new InvalidArgumentException('Expected a language list');
        $seen = [];
        foreach ($codes as $code) {
            if (!is_string($code) || !isset($names[$code]) || isset($seen[$code])) {
                throw new InvalidArgumentException('Unknown or duplicate language');
            }
            $seen[$code] = true;
        }
        return $codes;
    }

    public function locale(mixed $value): string
    {
        return is_string($value) && isset($this->names[$value]) ? $value : $this->default;
    }

    public function englishName(string $locale): string
    {
        return $this->english[$this->locale($locale)];
    }

    public function translator(): Translator
    {
        if ($this->translator !== null) return $this->translator;
        require_once dirname(__DIR__).'/vendor/autoload.php';
        $translator = new Translator($this->default);
        $translator->setFallbackLocales($this->fallbacks);
        $translator->addLoader('array', new ArrayLoader());
        $roots = [dirname(__DIR__).'/translations'];
        if ($this->root !== null) {
            if (!str_starts_with($this->root, '/') || !is_dir($this->root)) {
                throw new \RuntimeException('External translation root unavailable');
            }
            $roots[] = $this->root;
        }
        foreach ($this->english as $code => $_) {
            foreach ($roots as $root) {
                foreach (glob($root.'/'.$code.'/*.php') as $path) {
                    $translator->addResource('array', require $path, $code, basename($path,'.php').'+intl-icu');
                }
            }
            foreach ($this->resources[$code] ?? [] as $domain => $messages) {
                if ($domain !== '_meta') $translator->addResource('array', $messages, $code, $domain.'+intl-icu');
            }
        }
        return $this->translator = $translator;
    }
}
