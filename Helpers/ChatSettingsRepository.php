<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use PDO;
use InvalidArgumentException;
use RuntimeException;

require_once __DIR__ . '/ChatSettings.php';
require_once __DIR__ . '/ChatMentions.php';
require_once __DIR__ . '/ChatClock.php';
require_once __DIR__ . '/BotProfile.php';
require_once __DIR__ . '/RuntimePolicy.php';
require_once __DIR__ . '/Localization.php';
require_once __DIR__ . '/BotGuardRepository.php';

final class ChatSettingsRepository
{
    public function __construct(private PDO $pdo, private string $prefix, private string $botName, private array $superAdmins = [], private array $profileConfig = [],
        private ?LanguageCatalogue $languages = null)
    {
        if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
            throw new InvalidArgumentException('Invalid database prefix');
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    private function table(string $name): string { return '`' . $this->prefix . $name . '`'; }

    private function query(string $sql, array $args = []): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }

    public function get(int $chatId): array
    {
        $row = $this->query('SELECT config_json,revision FROM ' . $this->table('bot_chat_settings')
            . ' WHERE bot_name=? AND chat_id=?', [$this->botName, $chatId])->fetch(PDO::FETCH_ASSOC);
        $config = $row ? json_decode($row['config_json'], true, 32, JSON_THROW_ON_ERROR) : [];
        if (!is_array($config)) { throw new RuntimeException('Invalid chat configuration'); }
        if (isset($config['mentions']) && (!is_array($config['mentions']) || !ChatMentions::valid($config['mentions']))) {
            throw new RuntimeException('Invalid chat mention settings');
        }
        require_once __DIR__ . '/BotProfile.php';
        $profile=BotProfile::resolve(RuntimePolicy::forChat($this->profileConfig,$chatId),$config['theme']??null);
        $flags = array_replace(ChatSettings::defaults($chatId, $this->superAdmins, $this->profileConfig['profanityChatIds']??[]),$profile['features']);
        if (isset($config['features']) && !is_array($config['features'])) { throw new RuntimeException('Invalid feature configuration'); }
        foreach ($config['features'] ?? [] as $key => $value) {
            if (array_key_exists($key, $flags)) {
                if (!is_bool($value)) { throw new RuntimeException('Invalid feature value'); }
                $flags[$key] = $value;
            }
        }
        if (isset($config['active_since']) && !is_array($config['active_since'])) { throw new RuntimeException('Invalid feature timestamp'); }
        $welcome = $config['welcome_template'] ?? '';
        if (!is_string($welcome) || mb_strlen($welcome)>1000) { throw new RuntimeException('Invalid welcome template'); }
        return ['welcome_key'=>$profile['welcome_key']??'common.welcome', 'theme'=>$profile['id'], 'welcome_template' => $welcome, 'revision' => (int)($row['revision'] ?? 0), 'features' => $flags,
            'timezone' => ChatSettings::validTimezone($config['timezone'] ?? null) ? $config['timezone'] : $this->defaultTimezone(),
            'active_since' => $config['active_since'] ?? [], 'config' => $config, 'locale' => $this->languages()->locale($config['locale'] ?? null)];
    }

    public function languages(): LanguageCatalogue
    {
        return $this->languages ??= new LanguageCatalogue($this->profileConfig);
    }

    public function defaultTimezone(): string
    {
        return $this->profileConfig['timezone'] ?? date_default_timezone_get();
    }

    public function clock(int $chatId, int $timestamp): ChatClock
    {
        // A PHP fallback for the bot clock doesn't establish a historical storage zone.
        return new ChatClock($this->get($chatId)['timezone'], $timestamp, $this->profileConfig['timezone'] ?? null);
    }

    public function enabled(int $chatId, string $feature): bool
    {
        if (!array_key_exists($feature, ChatSettings::features())) {
            throw new InvalidArgumentException('Unknown chat feature');
        }
        return $this->get($chatId)['features'][$feature];
    }

    /** CAS update + audit under the same per-chat lock used by admission enforcement. */
    public function change(int $chatId, string $feature, bool|string|array $value, int $actorId, int $revision, ?int $now = null): bool
    {
        if ($feature==='theme') {
            if (!is_string($value)) { throw new InvalidArgumentException('Invalid theme'); }
            BotProfile::resolve($this->profileConfig,$value);
        }
        $valid = match ($feature) {
            'theme' => true, // Resolved above.
            'mentions' => is_array($value) && ChatMentions::valid($value),
            'timezone' => $value === '' || ChatSettings::validTimezone($value),
            'locale' => is_string($value) && isset($this->languages()->names[$value]),
            'welcome_template' => is_string($value) && mb_strlen($value) <= 1000 && ($value === '' || trim($value) !== ''),
            default => array_key_exists($feature, ChatSettings::features()) && is_bool($value),
        };
        if (!$valid || $actorId <= 0 || $chatId === 0 || $revision < 0) {
            throw new InvalidArgumentException('Invalid settings change');
        }
        $now ??= time();
        $ledger = new BotGuardRepository($this->pdo, $this->prefix, $this->botName);
        return $ledger->locked($chatId, function () use ($chatId, $feature, $value, $actorId, $revision, $now, $ledger): bool {
            $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite';
            if ($mysql) { $this->pdo->beginTransaction(); }
            try {
                $suffix = $mysql ? ' ON DUPLICATE KEY UPDATE bot_name=bot_name' : ' ON CONFLICT DO NOTHING';
                $this->query('INSERT INTO ' . $this->table('bot_chat_settings')
                    . ' (bot_name,chat_id,config_json) VALUES (?,?,?)' . $suffix, [$this->botName, $chatId, '{}']);
                $current = $this->get($chatId);
                if ($current['revision'] !== $revision) {
                    if ($mysql) { $this->pdo->rollBack(); }
                    return false;
                }
                $config = $current['config'];
                if ($feature === 'mentions') {
                    if ($value === []) {
                        unset($config['mentions']);
                    } else {
                        $config['mentions'] = $value;
                    }
                } elseif ($feature === 'timezone' && $value === '') {
                    unset($config['timezone']);
                } elseif (is_string($value)) {
                    $config[$feature] = $value;
                } else {
                    $config['features'][$feature] = $value;
                    $config['active_since'][$feature] = $now;
                }
                $changed = $this->query('UPDATE ' . $this->table('bot_chat_settings')
                    . ' SET config_json=?,revision=revision+1,updated_by=?,updated_at=? WHERE bot_name=? AND chat_id=? AND revision=?',
                    [json_encode((object)$config, JSON_THROW_ON_ERROR), $actorId, $now, $this->botName, $chatId, $revision]);
                if ($changed->rowCount() !== 1) { throw new RuntimeException('Concurrent settings change'); }
                $oldValue = match ($feature) {
                    'mentions' => json_encode((object)($current['config']['mentions'] ?? []), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'timezone' => $current['config']['timezone'] ?? '',
                    default => is_bool($value) ? (int)$current['features'][$feature] : $current[$feature],
                };
                $newValue = is_array($value) ? json_encode((object)$value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
                    : (is_bool($value) ? (int)$value : $value);
                $this->query('INSERT INTO ' . $this->table('bot_chat_settings_audit')
                    . ' (bot_name,chat_id,revision,setting_key,old_value,new_value,actor_id,changed_at) VALUES (?,?,?,?,?,?,?,?)',
                    [$this->botName, $chatId, $revision + 1, $feature, $oldValue, $newValue, $actorId, $now]);
                if ($feature === 'bot_guard' && !$value) { $ledger->disable($chatId); }
                if (in_array($feature, ['antispam','spam_fuzzy'], true) && !$value) {
                    require_once __DIR__ . '/SpamRepository.php';
                    (new SpamRepository($this->pdo,$this->prefix,$this->botName))->cancel($chatId,null,$feature==='spam_fuzzy');
                }
                if ($mysql) { $this->pdo->commit(); }
                return true;
            } catch (\Throwable $error) {
                if ($mysql && $this->pdo->inTransaction()) { $this->pdo->rollBack(); }
                throw $error;
            }
        });
    }
}
