<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Schema bootstrap and workers must use the same shared database as the webhook. */
final class PlatformDatabase
{
    public static function connect(array $config): \PDO
    {
        $host = $config['dbHost'] ?? 'localhost';
        $database = $config['dbName'] ?? 'ingress_missions';
        $port = filter_var($config['dbPort'] ?? 3306, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        if ($port === false || $host === '' || $database === '' || strpbrk($host . $database, ";\0") !== false) {
            throw new \InvalidArgumentException('Invalid shared database connection settings');
        }

        return new \PDO(
            "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
            $config['dbUser'], $config['dbPass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
    }
}
