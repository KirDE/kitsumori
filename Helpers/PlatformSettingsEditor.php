<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use InvalidArgumentException;
use SensitiveParameter;

// The deployment probe can load the registry before Composer is available.
require_once __DIR__ . '/PlatformConfig.php';
require_once __DIR__ . '/ChatAiPolicy.php';
require_once __DIR__ . '/AiUsageLedger.php';
require_once __DIR__ . '/LanguageCatalogue.php';
require_once __DIR__ . '/MusicCatalogueSync.php';
require_once __DIR__ . '/RuntimeConfig.php';
require_once __DIR__ . '/RuntimePolicy.php';
require_once __DIR__ . '/SharedPlatform.php';
require_once __DIR__ . '/WebhookSubscription.php';

/** Validate a complete installation before publishing any part of an operator's edit. */
final class PlatformSettingsEditor
{
    private const PROTECTED_FIELDS = [
        'dbHost', 'dbName', 'dbUser', 'dbPass', 'dbPort', 'dbPrefix',
        'migrationGate', 'migrationMarker', 'botHost', 'botApiHost', 'instanceId',
        'runtimeRoot', 'profileRoot', 'translationRoot', 'profiles', 'translationCatalogues',
        'runtimePolicies', 'runtimeSettings', 'runtimeSettingsSource', 'storageBotName',
    ];

    // Administrative commands must never become scheduled tasks via a settings edit.
    private const JOB_SCRIPTS = [
        'cli_alert.php', 'cli_apply_decay.php', 'cli_babymetal_feed.php', 'cli_bot_guard.php',
        'cli_memory_dispatch.php', 'cli_memory_worker.php', 'cli_message_cleanup.php',
        'cli_chat_wrapped.php', MusicCatalogueSync::SCRIPT,
    ];

    private static function check(bool $valid): void
    {
        if (!$valid) { throw new InvalidArgumentException('Invalid platform settings'); }
    }

    public static function validate(#[SensitiveParameter] array $platform): void
    {
        try {
            $shared = $platform['shared'] ?? null;
            $deployment = $platform['deployment'] ?? null;
            self::check(($platform['version'] ?? null) === 2 && !array_key_exists('_registryFile', $platform)
                && is_array($shared) && is_array($deployment) && !isset($deployment['routes'])
                && is_array($platform['bots'] ?? null) && $platform['bots'] !== []);
            self::check(is_string($shared['dbPrefix'] ?? null) && preg_match('/^[a-zA-Z0-9_]*$/D', $shared['dbPrefix']) === 1);
            self::check(is_string($shared['runtimeRoot'] ?? null) && str_starts_with($shared['runtimeRoot'], '/'));
            $url = $deployment['webhookUrl'] ?? null;
            self::check(is_string($url) && str_starts_with($url, 'https://') && !empty(parse_url($url, PHP_URL_HOST)));
            foreach (['profiles', 'translations'] as $key) {
                self::check(!array_key_exists($key, $platform) || is_array($platform[$key]));
            }
            foreach ($platform['translations'] ?? [] as $domains) {
                self::check(is_array($domains));
                foreach ($domains as $messages) { self::check(is_array($messages)); }
            }
            foreach ($platform['profiles'] ?? [] as $name => $profile) {
                self::check(is_string($name) && trim($name) !== '' && is_array($profile)
                    && is_array($profile['modules'] ?? null) && is_array($profile['features'] ?? null)
                    && is_array($profile['prompts'] ?? []));
                RuntimePolicy::validate(array_intersect_key($profile, array_flip(['modules', 'features', 'activation_required'])));
                foreach ($profile['prompts'] ?? [] as $key => $prompt) {
                    self::check(is_string($prompt) || (!str_ends_with((string)$key, '.txt') && is_array($prompt) && array_is_list($prompt)
                        && array_all($prompt, static fn($value) => is_string($value))));
                }
            }
            self::validateOptions($shared);
            new LanguageCatalogue(['translationCatalogues'=>$platform['translations'] ?? []] + $shared);
            $seen = [];
            foreach ($platform['bots'] as $id => $record) {
                $config = PlatformConfig::forBot($platform, (string)$id);
                $models = new AiModelCatalogue($config);
                if (!$models->choices()) throw new InvalidArgumentException('No usable chat model');
                if (isset($config['initialRuntimePolicy'])) {
                    RuntimePolicy::validate($config['initialRuntimePolicy'], true, $config);
                } else {
                    ChatAiPolicy::resolve($config, -1);
                }
                new LanguageCatalogue($config);
                self::validateOptions($record, $config['botProfile'] ?? 'default');
                if (($record['jobs'][MusicCatalogueSync::JOB]['script'] ?? null) === MusicCatalogueSync::SCRIPT) {
                    $target = $config['botProfile'] ?? 'default';
                    self::check(isset($platform['profiles'][$target])
                        && MusicCatalogueSync::structured($platform['profiles'][$target]['songs'] ?? []));
                }
                self::check(!array_intersect(['_platformVersion', 'migrationGate', 'migrationMarker', 'profiles',
                    'translationCatalogues', 'runtimePolicies'], array_keys($record)));
                foreach (['botName', 'botApiToken', 'webhookSecret', 'storageBotName', 'botUsername'] as $field) {
                    if (in_array($field, ['storageBotName', 'botUsername'], true) && !isset($record[$field])) { continue; }
                    $value = $record[$field] ?? null;
                    self::check(is_string($value) && trim($value) !== '' && trim($value) === $value && !preg_match('/[\x00-\x1F]/', $value));
                }
                $storage = RuntimeConfig::botName($config);
                self::check(mb_strlen($storage) <= 100);
                $identities = [
                    'storage' => mb_strtolower($storage),
                    'username' => mb_strtolower(ltrim($config['botUsername'] ?? $config['botName'], '@')),
                    'token' => self::tokenIdentity($config['botApiToken']),
                    'secret' => $config['webhookSecret'],
                ];
                foreach ($identities as $kind => $value) {
                    self::check($value !== '' && !isset($seen[$kind][$value]));
                    $seen[$kind][$value] = true;
                }
                $profile = BotProfile::resolve($config);
                BotProfile::classes($profile);
                if (($config['runtimeSettingsSource'] ?? null) === 'database' && !isset($config['initialRuntimePolicy'])) {
                    self::check(is_bool($profile['activation_required'] ?? null));
                    RuntimePolicy::validate(SharedPlatform::initialPolicy($config), true, $config);
                }
            }
        } catch (\Throwable) {
            // Nested exceptions (for example DateTimeZone) may quote the supplied value.
            throw new InvalidArgumentException('Invalid platform settings');
        }
    }

    private static function tokenIdentity(string $token): string
    {
        return preg_match('/^([0-9]+):/', $token, $match) ? 'id:' . ltrim($match[1], '0') : 'opaque:' . $token;
    }

    private static function validateOptions(array $options, ?string $profile = null): void
    {
        if (array_key_exists('aiUsage', $options)) { AiUsageLedger::validate($options['aiUsage']); }
        if (isset($options['timezone'])) { new \DateTimeZone($options['timezone']); }
        WebhookSubscription::validateOverride($options);
        self::check(is_array($options['jobs'] ?? []));
        foreach ($options['jobs'] ?? [] as $name => $job) {
            if ($job === false) { continue; }
            self::check(is_array($job) && preg_match('/^[a-z0-9_-]+$/D', (string)$name) === 1
                && preg_match('/^cli_[a-z0-9_]+\.php$/D', $job['script'] ?? '') === 1
                && is_array($job['args'] ?? []) && array_is_list($job['args'] ?? []));
            if ($job['script'] === MusicCatalogueSync::SCRIPT) {
                self::check($profile !== null && $name === MusicCatalogueSync::JOB && ($job['args'] ?? []) === [$profile]);
            }
            if ($job['script'] === 'cli_chat_wrapped.php') {
                self::check($name === 'chat_wrapped' && ($job['args'] ?? []) === ['--scheduled']);
            }
            foreach ($job['args'] ?? [] as $arg) {
                self::check(is_scalar($arg) && !str_contains((string)$arg, "\0"));
            }
            $time = new \DateTimeImmutable('now', new \DateTimeZone($job['timezone'] ?? 'UTC'));
            SharedPlatform::scheduled($job['schedule'] ?? '', $time);
        }
    }

    /** A batch can introduce a profile and reference it in the same revision. */
    public static function patch(#[SensitiveParameter] array $platform, #[SensitiveParameter] array $edits): array
    {
        try {
            self::check($edits !== [] && array_is_list($edits));
            $before = $platform;
            foreach ($edits as $edit) {
                $path = $edit['path'] ?? null;
                self::check(is_array($path) && array_is_list($path) && count($path) >= 2 && count($edit) === 2
                    && (array_key_exists('value', $edit) || ($edit['remove'] ?? false) === true)
                    && in_array($path[0], ['shared', 'bots', 'profiles', 'translations'], true));
                foreach ($path as $key) {
                    self::check(is_int($key) || (is_string($key) && $key !== '' && !str_contains($key, "\0")
                        && !in_array($key, ['.', '..', '__proto__', 'prototype', 'constructor'], true)));
                }
                if ($path[0] === 'shared') { self::editable($path[1]); }
                if ($path[0] === 'bots') {
                    if (count($path) === 2) {
                        self::check(!isset($platform['bots'][$path[1]]) && is_array($edit['value'] ?? null));
                        foreach ($edit['value'] as $field => $value) {
                            if ($field === 'storageBotName' || ($field === 'runtimeSettingsSource' && $value === 'database')) { continue; }
                            self::editable($field);
                        }
                    } else {
                        self::check(isset($platform['bots'][$path[1]]));
                        self::editable($path[2]);
                    }
                }
                self::apply($platform, $path, $edit);
            }
            $owners = [];
            foreach ($before['bots'] as $id => $previous) {
                $owners[$previous['webhookSecret']] = $id;
                $next = $platform['bots'][$id];
                // A legacy bot's display name may also be the *implicit* partition key.
                if (!isset($previous['storageBotName']) && ($next['botName'] ?? null) !== $previous['botName']) {
                    $platform['bots'][$id]['storageBotName'] = RuntimeConfig::botName($previous);
                }
                self::check(self::tokenIdentity($previous['botApiToken']) === self::tokenIdentity($next['botApiToken'] ?? ''));
            }
            self::validate($platform);
            self::checkJobs($platform['shared'], $before['shared']);
            foreach ($platform['bots'] as $id => $record) {
                // In-flight deliveries can still carry the previous webhook secret.
                self::check(($owners[$record['webhookSecret']] ?? $id) === $id);
                self::checkJobs($record, $before['bots'][$id] ?? []);
            }
            return $platform;
        } catch (\Throwable) {
            throw new InvalidArgumentException('Invalid platform settings edit');
        }
    }

    private static function editable(string $field): void
    {
        self::check(preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/D', $field) === 1
            && !preg_match('/(?:File|Root|Path|Lock|Gate|Marker|State|Dir)$/D', $field)
            && !in_array($field, self::PROTECTED_FIELDS, true));
    }

    private static function checkJobs(array $record, array $before): void
    {
        foreach ($record['jobs'] ?? [] as $key => $job) {
            if ($job === false || $job === ($before['jobs'][$key] ?? null)) { continue; }
            self::check(in_array($job['script'], self::JOB_SCRIPTS, true));
        }
    }

    private static function apply(array &$platform, array $path, array $edit): void
    {
        $leaf = array_pop($path);
        $node = &$platform;
        foreach ($path as $key) {
            if (!array_key_exists($key, $node)) { $node[$key] = []; }
            self::check(is_array($node[$key]));
            $node = &$node[$key];
        }
        if (array_key_exists('value', $edit)) {
            $node[$leaf] = $edit['value'];
        } else {
            self::check(array_key_exists($leaf, $node));
            if (array_is_list($node)) { array_splice($node, (int)$leaf, 1); }
            else { unset($node[$leaf]); }
        }
    }
}
