<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Schema bootstrap and workers must use the same shared database as the webhook. */
final class PlatformDatabase
{
    public static function connect(array $config): \PDO
    {
        $host = $config['dbHost'] ?? 'localhost';
        $database = $config['dbName'] ?? '';
        $port = filter_var($config['dbPort'] ?? 3306, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        if ($port === false || !is_string($host) || trim($host) === '' || !is_string($database)
            || strpbrk($host . $database, ";\0") !== false) {
            throw new \InvalidArgumentException('Invalid shared database connection settings');
        }
        // Older deployed registries could omit dbName. Never guess a database on a new install.
        $legacy = !array_key_exists('dbName', $config) && isset($config['migrationGate'], $config['dbPrefix']);
        if (!$legacy && trim($database) === '') {
            throw new \InvalidArgumentException('Shared dbName is required');
        }
        // PDO uses a Unix socket for localhost and silently ignores non-default ports.
        if ($host === 'localhost' && $port !== 3306) {
            $host = '127.0.0.1';
        }
        $dsn = "mysql:host={$host};port={$port};charset=utf8mb4";
        $db = new \PDO($legacy ? $dsn : $dsn . ';dbname=' . $database,
            $config['dbUser'], $config['dbPass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        if ($legacy) {
            $query = $db->prepare('SELECT TABLE_SCHEMA FROM information_schema.TABLES
                WHERE TABLE_NAME IN (?,?) GROUP BY TABLE_SCHEMA HAVING COUNT(*)=2');
            $query->execute([$config['dbPrefix'].'bot_schema_migrations', $config['dbPrefix'].'bot_messages']);
            $schemas = $query->fetchAll(\PDO::FETCH_COLUMN);
            if (count($schemas) !== 1) {
                throw new \InvalidArgumentException('Shared dbName is required for new or ambiguous installations');
            }
            $db->exec('USE ' . '`' . str_replace('`', '``', $schemas[0]) . '`');
        }

        $zone = new \DateTimeZone($config['timezone'] ?? date_default_timezone_get());
        try {
            $db->exec('SET SESSION time_zone = ' . $db->quote($zone->getName()));
        } catch (\PDOException $error) {
            // Minimal MariaDB installations often have no named time-zone tables.
            if (($error->errorInfo[1] ?? null) !== 1298) throw $error;
            $offset = (new \DateTimeImmutable('now', $zone))->format('P');
            $db->exec('SET SESSION time_zone = ' . $db->quote($offset));
        }
        return $db;
    }
}
