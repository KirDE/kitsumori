<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

require_once __DIR__.'/PlatformDatabase.php';
require_once __DIR__.'/PlatformSettingsStore.php';

/** The external bootstrap contains only connection details and a separate encryption key. */
final class PlatformRegistry
{
    private const CONNECTION = ['dbHost', 'dbPort', 'dbUser', 'dbPass', 'dbName', 'dbPrefix'];
    private PlatformSettingsStore $store;
    private \PDO $connection;
    private array $database;

    public function __construct(array $bootstrap)
    {
        $key = base64_decode($bootstrap['settingsKey'] ?? '', true);
        $db = $bootstrap['database'] ?? [];
        if (($bootstrap['version'] ?? null) !== 3 || $key === false || strlen($key) !== 32
            || !isset($db['dbName'], $db['dbPrefix']) || array_diff(array_keys($db), self::CONNECTION)) {
            throw new \RuntimeException('Invalid settings bootstrap');
        }
        $this->database = $db;
        $this->connection = PlatformDatabase::connect($db);
        $this->store = new PlatformSettingsStore($this->connection, $db['dbPrefix'], $key);
    }

    public static function bootstrap(array $platform): array
    {
        $db = array_intersect_key($platform['shared'], array_flip(self::CONNECTION));
        $connection = PlatformDatabase::connect($platform['shared']);
        // Resolve legacy deployments once, while their original schema is still selected.
        $db['dbName'] ??= $connection->query('SELECT DATABASE()')->fetchColumn();
        return ['version' => 3, 'database' => $db, 'settingsKey' => base64_encode(random_bytes(32))];
    }

    private function split(array $platform): array
    {
        foreach ($this->database as $key => $value) {
            if (array_key_exists($key, $platform['shared'])) {
                if ($platform['shared'][$key] !== $value) throw new \RuntimeException('Database selection changed');
                // Keep the original key order for exact comparisons.
                $platform['shared'][$key] = null;
            }
        }
        return $platform;
    }

    public function read(): array
    {
        $row = $this->store->read();
        $platform = $row['settings'];
        if (($platform['version'] ?? null) !== 2 || !is_array($platform['shared'] ?? null)) {
            throw new \RuntimeException('Malformed settings');
        }
        foreach ($this->database as $key => $value) {
            if (array_key_exists($key, $platform['shared'])) $platform['shared'][$key] = $value;
        }
        return ['revision' => $row['revision'], 'platform' => $platform];
    }

    public function initialize(array $platform): array
    {
        $platform['shared']['dbName'] ??= $this->database['dbName'];
        $this->store->install();
        $created = $this->store->initialize($this->split($platform));
        $row = $this->read();
        if ($created && $row['platform'] !== $platform) throw new \RuntimeException('Settings verification failed');
        return $row;
    }

    public function update(int $revision, array $edits): array
    {
        $previous = $this->read();
        if ($previous['revision'] !== $revision) throw new \RuntimeException('Stale settings revision');
        $platform = PlatformSettingsEditor::patch($previous['platform'], $edits);
        $this->connection->beginTransaction();
        try {
            if (!PlatformSettingsStore::lockRevision($this->connection, $this->database['dbPrefix'], $revision)) {
                throw new \RuntimeException('Stale settings revision');
            }
            $this->checkStoredModels($platform, $edits);
            if (!$this->store->replace($revision, $this->split($platform))) {
                throw new \RuntimeException('Concurrent settings update');
            }
            $this->connection->commit();
        } catch (\Throwable $error) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $error;
        }
        return ['revision' => $revision + 1, 'platform' => $platform];
    }

    private function checkStoredModels(array $platform, array $edits): void
    {
        // A platform edit must not strand an existing bot or chat on a retired model.
        foreach ($edits as $edit) {
            $path = $edit['path'];
            $key = $path[0] === 'shared' ? $path[1] : ($path[2] ?? null);
            if (!in_array($key, ['aiModelCatalogue','allowedAiModels','aiDefaultModel','aiStandardModel'], true)) {
                continue;
            }
            foreach (array_keys($platform['bots']) as $id) {
                $config = PlatformConfig::forBot($platform, (string)$id);
                if (($config['runtimeSettingsSource'] ?? null) !== 'database') continue;
                $policies = new RuntimePolicyRepository($this->connection, $config['dbPrefix'],
                    RuntimeConfig::botName($config), $config);
                if ($policies->get(0)) $policies->all();
            }
            break;
        }
    }
}
