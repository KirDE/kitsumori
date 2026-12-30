<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * One authenticated snapshot keeps shared defaults, profiles and bot entries consistent.
 * The caller validates the platform and separates its connection settings before storage.
 * Only the installation/migration command should call install().
 */
final readonly class PlatformSettingsStore
{
    private const FORMAT = 'v1';
    private const CIPHER = 'aes-256-gcm';
    private const IV_BYTES = 12;
    private const TAG_BYTES = 16;
    private const ERROR = 'Platform settings unavailable';

    private string $table;
    private bool $mysql;

    public function __construct(private PDO $db, string $prefix, #[SensitiveParameter] private string $key)
    {
        $table = $prefix . 'bot_platform_config';
        if (strlen($key) !== 32 || strlen($table) > 64 || !preg_match('/^[a-zA-Z0-9_]*$/D', $prefix)) {
            throw new InvalidArgumentException('Invalid platform settings store parameters');
        }
        $this->table = '`' . $table . '`';
        $this->mysql = match ($db->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'mysql' => true,
            'sqlite' => false,
            default => throw new InvalidArgumentException('Unsupported platform settings driver'),
        };
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function __debugInfo(): array
    {
        return ['table' => $this->table];
    }

    public function install(): void
    {
        $storage = $this->mysql ? 'LONGTEXT CHARACTER SET ascii COLLATE ascii_bin' : 'TEXT';
        $engine = $this->mysql ? ' ENGINE=InnoDB' : '';
        try {
            $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->table} (
                id SMALLINT NOT NULL PRIMARY KEY CHECK (id = 1),
                revision BIGINT NOT NULL CHECK (revision > 0),
                payload $storage NOT NULL
            )$engine");
        } catch (PDOException) {
            throw new RuntimeException('Cannot install platform settings store');
        }
    }

    /** Insert only. An existing snapshot survives repeated or concurrent imports. */
    public function initialize(#[SensitiveParameter] array $settings): bool
    {
        try {
            $sql = "INSERT INTO {$this->table} (id, revision, payload) VALUES (1, 1, ?)";
            if (!$this->mysql) {
                $sql .= ' ON CONFLICT(id) DO NOTHING';
            }
            $statement = $this->db->prepare($sql);
            $statement->execute([$this->seal(1, $settings)]);
            return $statement->rowCount() === 1;
        } catch (PDOException $error) {
            // Avoid INSERT IGNORE, which can also hide truncation and other errors.
            if ($this->mysql && ($error->errorInfo[1] ?? null) === 1062) {
                return false;
            }
            throw new RuntimeException(self::ERROR);
        }
    }

    /** @return array{revision: int, settings: array} */
    public function read(): array
    {
        try {
            $row = $this->db->query("SELECT revision, payload FROM {$this->table} WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
            $revision = filter_var($row['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($revision === false) {
                throw new RuntimeException(self::ERROR);
            }
            return ['revision' => $revision, 'settings' => $this->open($revision, $row['payload'])];
        } catch (Throwable) {
            // Deliberately omit SQL, payloads, key material and nested exceptions.
            throw new RuntimeException(self::ERROR);
        }
    }

    /** Lock the platform row before reading or writing any runtime policy rows. */
    public static function lockRevision(PDO $db, string $prefix, int $expected): bool
    {
        if (!$db->inTransaction() || !preg_match('/^[a-zA-Z0-9_]*$/D', $prefix) || $expected < 1) {
            throw new InvalidArgumentException('Invalid platform revision lock');
        }
        $sql = "SELECT revision FROM `{$prefix}bot_platform_config` WHERE id = 1";
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $sql .= ' FOR UPDATE';
        return (int)$db->query($sql)->fetchColumn() === $expected;
    }

    /** Authenticate the old snapshot before writing. The conditional UPDATE fences concurrent editors. */
    public function replace(int $expectedRevision, #[SensitiveParameter] array $settings): bool
    {
        if ($expectedRevision < 1 || $expectedRevision === PHP_INT_MAX) {
            return false;
        }
        try {
            $current = $this->db->prepare("SELECT payload FROM {$this->table} WHERE id = 1 AND revision = ?");
            $current->execute([$expectedRevision]);
            $payload = $current->fetchColumn();
            $current->closeCursor();
            if ($payload === false) {
                return false;
            }
            $this->open($expectedRevision, $payload);
            $statement = $this->db->prepare("UPDATE {$this->table} SET revision = ?, payload = ? WHERE id = 1 AND revision = ?");
            $next = $expectedRevision + 1;
            $statement->execute([$next, $this->seal($next, $settings), $expectedRevision]);
            return $statement->rowCount() === 1;
        } catch (Throwable) {
            throw new RuntimeException(self::ERROR);
        }
    }

    private function context(int $revision): string
    {
        return self::FORMAT . ':' . $this->table . ':1:' . $revision;
    }

    private function seal(int $revision, #[SensitiveParameter] array $settings): string
    {
        try {
            $json = json_encode($settings, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
            // Refuse lossy imports (e.g. objects and a non-roundtrippable float precision).
            if (json_decode($json, true, 512, JSON_THROW_ON_ERROR) !== $settings) {
                throw new RuntimeException(self::ERROR);
            }
            $iv = random_bytes(self::IV_BYTES);
            $ciphertext = openssl_encrypt($json, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag,
                $this->context($revision), self::TAG_BYTES);
            if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) {
                throw new RuntimeException(self::ERROR);
            }
            return self::FORMAT . '.' . base64_encode($iv . $tag . $ciphertext);
        } catch (Throwable) {
            throw new RuntimeException(self::ERROR);
        }
    }

    private function open(int $revision, string $payload): array
    {
        $prefix = self::FORMAT . '.';
        $raw = base64_decode(substr($payload, strlen($prefix)), true);
        if ($raw === false || strlen($raw) <= self::IV_BYTES + self::TAG_BYTES || $prefix . base64_encode($raw) !== $payload) {
            throw new RuntimeException(self::ERROR);
        }
        $json = openssl_decrypt(substr($raw, self::IV_BYTES + self::TAG_BYTES), self::CIPHER, $this->key, OPENSSL_RAW_DATA,
            substr($raw, 0, self::IV_BYTES), substr($raw, self::IV_BYTES, self::TAG_BYTES), $this->context($revision));
        if ($json === false) {
            throw new RuntimeException(self::ERROR);
        }
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }
}
