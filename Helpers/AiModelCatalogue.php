<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Trusted platform catalogue. Each bot may narrow the usable set. */
final class AiModelCatalogue
{
    public const PRIMARY = 'gpt-6.3-astra';
    public const STANDARD = 'gpt-6-luna';
    private const FLAGS = ['text','web_search','images','image_analysis'];
    private const LEGACY = [
        'models'=>[
            self::PRIMARY=>['text'=>true,'web_search'=>true,'images'=>true,'image_analysis'=>true],
            self::STANDARD=>['text'=>true,'web_search'=>true,'images'=>true,'image_analysis'=>true],
        ],
        'aliases'=>['gpt-6.1-sol'=>self::PRIMARY],
        'default'=>self::PRIMARY,
        'standard'=>self::STANDARD,
    ];

    private array $models;
    private array $aliases;
    private array $allowed;
    private array $defaults;

    public function __construct(#[\SensitiveParameter] array $config)
    {
        $catalogue = array_key_exists('aiModelCatalogue', $config) ? $config['aiModelCatalogue'] : self::LEGACY;
        $models = $catalogue['models'] ?? null;
        $aliases = $catalogue['aliases'] ?? [];
        $allowed = $config['allowedAiModels'] ?? null;
        if (!is_array($catalogue) || array_diff(array_keys($catalogue), ['models','aliases','default','standard'])
            || !is_array($models) || !$models || !is_array($aliases)
            || (array_key_exists('allowedAiModels', $config) && (!is_array($allowed) || !array_is_list($allowed)))) {
            throw new \InvalidArgumentException('Malformed model catalogue');
        }
        foreach ($models as $id=>$model) {
            self::requireId($id);
            if (!is_array($model) || array_diff(array_keys($model), [...self::FLAGS, 'enabled'])
                || array_diff(self::FLAGS, array_keys($model))
                || !array_all($model, static fn($flag) => is_bool($flag))) {
                throw new \InvalidArgumentException('Invalid model capabilities');
            }
        }
        foreach ($aliases as $alias=>$id) {
            self::requireId($alias);
            if (isset($models[$alias]) || !is_string($id) || !isset($models[$id])) {
                throw new \InvalidArgumentException('Invalid model alias');
            }
        }
        $this->models = $models;
        $this->aliases = $aliases;
        $this->allowed = $allowed ?? array_keys($models);
        foreach ($this->allowed as $id) {
            if (!is_string($id) || !isset($models[$id])) throw new \InvalidArgumentException('Unknown permitted model');
        }
        $default = $config['aiDefaultModel'] ?? $catalogue['default'] ?? '';
        $this->defaults = [$default, $config['aiStandardModel'] ?? $catalogue['standard'] ?? $default];
        foreach ($this->defaults as $choice) {
            if (!is_string($choice) || !isset($models[$aliases[$choice] ?? $choice])) {
                throw new \InvalidArgumentException('Unknown default model');
            }
            $this->select($choice);
        }
    }

    private static function requireId(mixed $id): void
    {
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,127}$/D', $id)) {
            throw new \InvalidArgumentException('Invalid model identifier');
        }
    }

    public function select(string $id): string
    {
        $id = $this->aliases[$id] ?? $id;
        if (!isset($this->models[$id])) throw new \InvalidArgumentException('Unknown model');
        if (!($this->models[$id]['enabled'] ?? true)) throw new \InvalidArgumentException('Retired model');
        if (!in_array($id, $this->allowed, true)) throw new \InvalidArgumentException('Model unavailable for this bot');
        if (!$this->models[$id]['text']) throw new \InvalidArgumentException('Model cannot answer chat requests');
        return $id;
    }

    public function preferred(bool $standard = false): string
    {
        return $this->select($this->defaults[(int)$standard]);
    }

    public function choices(): array
    {
        $choices = [];
        foreach ($this->allowed as $id) {
            $model = $this->models[$id];
            if (($model['enabled'] ?? true) && $model['text']) {
                $choices[$id] = array_intersect_key($model, array_flip(self::FLAGS));
            }
        }
        return $choices;
    }

    public function constrain(array $ai): array
    {
        $id = $ai['model'] = $this->select($ai['model']);
        foreach (['web_search','images','image_analysis'] as $feature) {
            $ai[$feature] = $ai[$feature] && $this->models[$id][$feature];
        }
        return $ai;
    }
}
