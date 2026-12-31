<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use InvalidArgumentException;
use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Modules;

/** Only this code-owned catalogue supplies factories. Settings select IDs, never implementations. */
final class ModuleRegistry
{
    public const LONG_RESPONSE = '@long_response';

    public const DEFINITIONS = [
        'ai' => ['class'=>Modules\AiModule::class, 'default'=>true,
            'features'=>['profanity_filter'=>['default'=>false, 'order'=>30]]],
        'chat' => ['class'=>Modules\ChatModule::class, 'default'=>true, 'requires'=>['ai'],
            'commands'=>['/chat', '/c'], 'imagePolicy'=>'image_analysis'],
        'chat_settings' => ['class'=>Modules\ChatSettingsModule::class, 'default'=>true,
            'commands'=>['/chatsettings'], 'callbacks'=>['cs|']],
        'eva' => ['class'=>Modules\EvaModule::class, 'commands'=>['/eva', '/topeva'],
            'callbacks'=>['eva_top|', 'eva_top_noop']],
        'game' => ['class'=>Modules\GameModule::class, 'requires'=>['ai', 'wallet'],
            'commands'=>['/game', '/game_secret'], 'imagePolicy'=>'image_analysis'],
        'join_requests' => ['class'=>Modules\JoinRequestsModule::class, 'commands'=>['/joinrequests'],
            'callbacks'=>['jr|'], 'updates'=>['chat_join_request']],
        'help' => ['class'=>Modules\HelpModule::class, 'default'=>true, 'commands'=>['/help', '/start']],
        'image_edit' => ['class'=>Modules\ImageEditModule::class, 'requires'=>['ai', 'wallet'],
            'commands'=>['/ie', '/imageedit', '/ieg', '/iec', '/ieq'], 'imagePolicy'=>'images'],
        'image_file' => ['class'=>Modules\ImageFileModule::class, 'commands'=>['/if']],
        'image' => ['class'=>Modules\ImageModule::class, 'requires'=>['ai', 'wallet'],
            'commands'=>['/image', '/i', '/ic', '/ig', '/iq'], 'imagePolicy'=>'images'],
        'instagram' => ['class'=>Modules\InstagramModule::class, 'shared'=>true, 'callbacks'=>['retry_insta'],
            'features'=>[
                'media_instagram'=>['default'=>true, 'order'=>100],
                'media_youtube'=>['default'=>true, 'order'=>110],
                'media_tiktok'=>['default'=>true, 'order'=>120],
                'media_facebook'=>['default'=>true, 'order'=>130],
                'media_twitter'=>['default'=>true, 'legacy'=>false, 'order'=>140],
                'media_pinterest'=>['default'=>true, 'legacy'=>false, 'order'=>150],
                'media_threads'=>['default'=>true, 'legacy'=>false, 'order'=>160],
            ]],
        'meme' => ['class'=>Modules\MemeModule::class, 'requires'=>['ai', 'wallet'], 'commands'=>['/meme'],
            'imagePolicy'=>'images', 'callbacks'=>['meme_ai_gen|', 'meme_ai_regen|', 'meme_cancel|']],
        'music' => ['class'=>Modules\MusicModule::class, 'requires'=>['ai'], 'commands'=>['/music', '/m']],
        'psycho' => ['class'=>Modules\PsychoModule::class, 'requires'=>['ai'], 'commands'=>['/psycho', '/p']],
        'question' => ['class'=>Modules\QuestionModule::class, 'default'=>true, 'requires'=>['ai'],
            'commands'=>['/question', '/q', '/lyrics', '/l'], 'imagePolicy'=>'image_analysis',
            'features'=>['ai_chat'=>['default'=>true, 'order'=>10]]],
        'settings' => ['class'=>Modules\SettingsModule::class, 'default'=>true, 'commands'=>['/settings']],
        'song' => ['class'=>Modules\SongModule::class, 'commands'=>['/song']],
        'spam' => ['class'=>Modules\SpamModule::class, 'default'=>true, 'commands'=>['/spam', '/unspam'],
            'callbacks'=>['sp|'], 'inactiveCallbacks'=>['sp|undo|'],
            'features'=>['antispam'=>['default'=>true, 'order'=>70], 'spam_fuzzy'=>['default'=>true, 'order'=>80]]],
        'spotify' => ['class'=>Modules\SpotifyModule::class, 'shared'=>true, 'callbacks'=>['retry_spotify'],
            'features'=>['media_spotify'=>['default'=>true, 'order'=>90]]],
        'summary' => ['class'=>Modules\SummaryModule::class, 'default'=>true, 'requires'=>['ai'],
            'commands'=>['/summary', '/s']],
        'translate' => ['class'=>Modules\TranslateModule::class, 'default'=>true, 'requires'=>['ai'],
            'commands'=>['/translate', '/t']],
        'treat' => ['class'=>Modules\TreatModule::class, 'requires'=>['wallet'],
            'commands'=>['/treat', '/sweetness', '/toptreat']],
        'user' => ['class'=>Modules\UserModule::class, 'requires'=>['ai'], 'commands'=>['/user', '/u']],
        'wallet' => ['class'=>Modules\WalletModule::class,
            'commands'=>['/balance', '/b', '/rebuild_wallets', '/topcoins', '/bottomcoins', '/bd',
                '/balancedetail', '/topspend', '/toppenalty', '/topshit']],
        'wrapped' => ['class'=>Modules\WrappedModule::class, 'commands'=>['/wrapped_me','/wrapped_owner']],
        'welcome' => ['class'=>Modules\WelcomeModule::class, 'commands'=>['/setwelcome'],
            'features'=>['welcome_enabled'=>['default'=>true, 'order'=>40]]],
        'code' => ['class'=>Modules\CodeModule::class, 'commands'=>['/code']],
        'bottle' => ['class'=>Modules\BottleModule::class, 'commands'=>['/бутылка', '/bottle']],
    ];

    private static ?self $installed = null;
    // Non-boolean controls already occupy these /chatsettings callback names.
    private const PANEL_ACTIONS = ['refresh', 'language', 'locale', 'welcome', 'welcome_reset',
        'timezone', 'timezone_reset', 'theme', 'welcome_template'];
    private array $byClass = [];
    private array $callbacks = ['long_response|' => self::LONG_RESPONSE];
    private array $features = [
        'image_generation'=>['default'=>true, 'legacy'=>true, 'order'=>20],
        'delete_join_messages'=>['default'=>false, 'order'=>50],
        'bot_guard'=>['default'=>true, 'order'=>60],
    ];

    public static function installed(): self
    {
        return self::$installed ??= new self(self::DEFINITIONS);
    }

    /** Compile and check the entire trusted graph before instantiating any module. */
    public function __construct(private readonly array $definitions)
    {
        $commands = [];
        foreach ($definitions as $id => $definition) {
            $class = $definition['class'] ?? null;
            if (!is_string($id) || !preg_match('/^[a-z][a-z0-9_]*$/D', $id)
                || !is_string($class) || $class === '' || isset($this->byClass[$class])) {
                throw new InvalidArgumentException('Invalid or duplicate module factory');
            }
            $this->byClass[$class] = $id;
            foreach ($definition['commands'] ?? [] as $command) {
                if (!preg_match('~^/\p{L}[\p{L}\p{N}_]*$~uD', $command)
                    || mb_strtolower($command) !== $command || isset($commands[$command])) {
                    throw new InvalidArgumentException('Invalid or duplicate module command');
                }
                $commands[$command] = $id;
            }
            foreach ($definition['callbacks'] ?? [] as $prefix) {
                foreach ($this->callbacks as $existing => $_) {
                    if (str_starts_with($existing, $prefix) || str_starts_with($prefix, $existing)) {
                        throw new InvalidArgumentException('Overlapping module callback prefixes');
                    }
                }
                $this->callbacks[$prefix] = $id;
            }
            foreach ($definition['inactiveCallbacks'] ?? [] as $prefix) {
                if ($this->callbackOwner($prefix) !== $id) {
                    throw new InvalidArgumentException('Inactive callback must belong to its module');
                }
            }
            foreach ($definition['features'] ?? [] as $key => $feature) {
                if (!preg_match('/^[a-z][a-z0-9_]*$/D', $key) || isset($this->features[$key])
                    || in_array($key, self::PANEL_ACTIONS, true)
                    || !is_bool($feature['default'] ?? null) || !is_bool($feature['legacy'] ?? false)) {
                    throw new InvalidArgumentException('Invalid or duplicate module feature');
                }
                $this->features[$key] = ['module'=>$id] + $feature;
            }
        }
        uasort($this->features, static fn($a, $b) => ($a['order'] ?? PHP_INT_MAX) <=> ($b['order'] ?? PHP_INT_MAX));
        $visited = [];
        foreach (array_keys($definitions) as $id) { $this->visit($id, $visited); }
    }

    private function visit(string $id, array &$visited): void
    {
        if (!isset($this->definitions[$id])) { throw new InvalidArgumentException('Unknown module dependency'); }
        if (isset($visited[$id])) {
            if (!$visited[$id]) { throw new InvalidArgumentException('Module dependency cycle'); }
            return;
        }
        $visited[$id] = false;
        foreach ($this->definitions[$id]['requires'] ?? [] as $dependency) { $this->visit($dependency, $visited); }
        $visited[$id] = true;
    }

    public function classes(array $ids): array
    {
        if (!array_is_list($ids)) { throw new InvalidArgumentException('Expected a module list'); }
        $classes = [];
        foreach ($ids as $id) {
            if (!is_string($id) || !isset($this->definitions[$id]) || isset($classes[$id])) {
                throw new InvalidArgumentException('Unknown or duplicate module');
            }
            $classes[$id] = $this->definitions[$id]['class'];
        }
        foreach ($ids as $id) {
            if (array_diff($this->definitions[$id]['requires'] ?? [], $ids)) {
                throw new InvalidArgumentException('Missing module dependency');
            }
        }
        return $classes;
    }

    public function activate(Bot $bot, array $ids): array
    {
        $classes = $this->classes($ids);
        foreach ($classes as $class) {
            if (!is_subclass_of($class, Modules\Module::class)) {
                throw new InvalidArgumentException('Invalid module factory');
            }
        }
        return array_map(static fn($class) => new $class($bot), array_values($classes));
    }

    public function id(Modules\Module $module): string
    {
        $class = $module::class;
        do {
            if (isset($this->byClass[$class])) { return $this->byClass[$class]; }
        } while ($class = get_parent_class($class));
        throw new InvalidArgumentException('Unregistered module');
    }

    public function commands(string $id): array
    {
        return $this->definitions[$id]['commands'] ?? [];
    }

    public function updates(array $moduleIds): array
    {
        $updates = [];
        foreach ($moduleIds as $id) {
            foreach ($this->definitions[$id]['updates'] ?? [] as $type) { $updates[$type] = true; }
        }
        return array_keys($updates);
    }

    public function defaults(bool $shared = false): array
    {
        $field = $shared ? 'shared' : 'default';
        return array_keys(array_filter($this->definitions, static fn($d) => !empty($d[$field])));
    }

    public function featureDefaults(bool $shared = false): array
    {
        $features = $this->features;
        if ($shared) {
            $features = array_filter($features, fn($f) => !empty($this->definitions[$f['module'] ?? '']['shared']));
        }
        return array_map(static fn($f) => $f['default'], $features);
    }

    /** Omitted keys in older complete policies keep their historical behavior. */
    public function legacyDefaults(): array
    {
        return array_map(static fn($f) => $f['legacy'], array_filter($this->features, static fn($f) => isset($f['legacy'])));
    }

    public function featureAvailable(string $key, array $ids, array $ai): bool
    {
        if ($key === 'image_generation') {
            foreach ($ids as $id) {
                if (!empty($ai[$this->definitions[$id]['imagePolicy'] ?? ''])) { return true; }
            }
            return false;
        }
        $feature = $this->features[$key] ?? null;
        return $feature !== null && (!isset($feature['module']) || in_array($feature['module'], $ids, true));
    }

    public function callbackOwner(string $data): ?string
    {
        foreach ($this->callbacks as $prefix => $id) {
            if (str_starts_with($data, $prefix)) { return $id; }
        }
        return null;
    }

    /** The handler must still authorize the actor and verify the referenced action. */
    public function inactiveCallback(Bot $bot, string $owner, string $data): ?Modules\Module
    {
        foreach ($this->definitions[$owner]['inactiveCallbacks'] ?? [] as $prefix) {
            if (str_starts_with($data, $prefix)) {
                $class = $this->definitions[$owner]['class'];
                return new $class($bot);
            }
        }
        return null;
    }
}
