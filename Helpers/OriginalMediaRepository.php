<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use PDO;
use RuntimeException;

final class OriginalMediaRepository
{
    private const MANAGED_IMAGE_DIRECTORIES = [
        'images/generated',
        'images/downloaded/images',
    ];

    private string $table;
    private string $projectRoot;

    public function __construct(private PDO $pdo, string $prefix, ?string $projectRoot = null)
    {
        if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
            throw new RuntimeException('Invalid database prefix.');
        }

        $root = realpath($projectRoot ?? dirname(__DIR__));
        if ($root === false) {
            throw new RuntimeException('Project root does not exist.');
        }

        $this->projectRoot = rtrim($root, DIRECTORY_SEPARATOR);
        $this->table = '`' . $prefix . 'bot_outgoing_original_media`';
    }

    public function remember(
        string $botName,
        int|string $chatId,
        int $messageId,
        string $sourcePath,
        string $sourceKind = 'unknown'
    ): bool {
        $metadata = $this->metadata($sourcePath);
        if ($metadata === null || $messageId <= 0) {
            return false;
        }

        $statement = $this->pdo->prepare(
            "INSERT INTO {$this->table}
                (`bot_name`, `chat_id`, `message_id`, `source_path`, `original_name`,
                 `mime_type`, `file_size`, `sha256`, `source_kind`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                `source_path` = VALUES(`source_path`),
                `original_name` = VALUES(`original_name`),
                `mime_type` = VALUES(`mime_type`),
                `file_size` = VALUES(`file_size`),
                `sha256` = VALUES(`sha256`),
                `source_kind` = VALUES(`source_kind`)"
        );

        return $statement->execute([
            $botName,
            (string)$chatId,
            $messageId,
            $metadata['source_path'],
            $metadata['original_name'],
            $metadata['mime_type'],
            $metadata['file_size'],
            $metadata['sha256'],
            substr($sourceKind !== '' ? $sourceKind : 'unknown', 0, 64),
        ]);
    }

    /**
     * @return array{path:string, original_name:string, mime_type:string, file_size:int,
     *               sha256:string, source_kind:string}|null
     */
    public function find(string $botName, int|string $chatId, int $messageId): ?array
    {
        $statement = $this->pdo->prepare(
            "SELECT `source_path`, `original_name`, `mime_type`, `file_size`, `sha256`, `source_kind`
             FROM {$this->table}
             WHERE `bot_name` = ? AND `chat_id` = ? AND `message_id` = ?"
        );
        $statement->execute([$botName, (string)$chatId, $messageId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $path = $this->resolveStoredPath((string)$row['source_path']);
        if ($path === null || !hash_equals((string)$row['sha256'], hash_file('sha256', $path))) {
            return null;
        }

        return [
            'path' => $path,
            'original_name' => (string)$row['original_name'],
            'mime_type' => (string)$row['mime_type'],
            'file_size' => (int)$row['file_size'],
            'sha256' => (string)$row['sha256'],
            'source_kind' => (string)$row['source_kind'],
        ];
    }

    /**
     * @return array{source_path:string, original_name:string, mime_type:string,
     *               file_size:int, sha256:string}|null
     */
    public function metadata(string $sourcePath): ?array
    {
        $path = $this->resolveInputPath($sourcePath);
        if ($path === null) {
            return null;
        }

        $mime = $this->detectMime($path);
        if (!str_starts_with($mime, 'image/')) {
            return null;
        }

        $size = filesize($path);
        $hash = hash_file('sha256', $path);
        if ($size === false || $hash === false) {
            return null;
        }

        return [
            'source_path' => substr($path, strlen($this->projectRoot) + 1),
            'original_name' => basename($path),
            'mime_type' => $mime,
            'file_size' => $size,
            'sha256' => $hash,
        ];
    }

    /**
     * Build a basename index for relocation of legacy log paths. A basename is
     * intentionally kept mapped to every candidate so callers can reject
     * ambiguous matches instead of guessing.
     *
     * @return array<string, list<string>>
     */
    public function buildManagedImageBasenameIndex(): array
    {
        $index = [];
        foreach (self::MANAGED_IMAGE_DIRECTORIES as $relativeDirectory) {
            $directory = realpath($this->projectRoot . DIRECTORY_SEPARATOR . $relativeDirectory);
            if ($directory === false || !is_dir($directory)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $index[$file->getBasename()][] = $file->getPathname();
            }
        }

        return $index;
    }

    /**
     * Resolve a path recorded before the image-storage relocation. Direct
     * managed paths win; otherwise exactly one same-basename candidate is
     * required in managed storage.
     *
     * @param array<string, list<string>> $basenameIndex
     * @return array{status:'direct'|'relocated'|'ambiguous'|'missing', path:?string}
     */
    public function resolveBackfillPath(string $loggedPath, array $basenameIndex): array
    {
        if ($this->metadata($loggedPath) !== null) {
            return ['status' => 'direct', 'path' => $loggedPath];
        }

        $basename = basename(str_replace('\\', '/', $loggedPath));
        $candidates = array_values(array_unique($basenameIndex[$basename] ?? []));
        if (count($candidates) > 1) {
            return ['status' => 'ambiguous', 'path' => null];
        }
        if (count($candidates) !== 1 || $this->metadata($candidates[0]) === null) {
            return ['status' => 'missing', 'path' => null];
        }

        return ['status' => 'relocated', 'path' => $candidates[0]];
    }

    public static function inferSourceKind(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $basename = strtolower(basename($normalized));
        if (str_contains($normalized, '/images/downloaded/images/')) {
            return 'instagram';
        }
        if (str_starts_with($basename, 'meme_')) {
            return 'meme';
        }
        if (str_contains($basename, '_edit_')) {
            return 'ai_edited';
        }
        if (str_contains($normalized, '/images/generated/')) {
            return 'ai_generated';
        }
        return 'unknown';
    }

    private function resolveInputPath(string $sourcePath): ?string
    {
        $candidate = str_starts_with($sourcePath, DIRECTORY_SEPARATOR)
            ? $sourcePath
            : $this->projectRoot . DIRECTORY_SEPARATOR . ltrim($sourcePath, DIRECTORY_SEPARATOR);
        $path = realpath($candidate);
        if ($path === false || !is_file($path) || !$this->isManagedImagePath($path)) {
            return null;
        }
        return $path;
    }

    private function resolveStoredPath(string $storedPath): ?string
    {
        if ($storedPath === '' || str_starts_with($storedPath, DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $this->resolveInputPath($storedPath);
    }

    private function isManagedImagePath(string $path): bool
    {
        foreach (self::MANAGED_IMAGE_DIRECTORIES as $relativeDirectory) {
            $directory = realpath($this->projectRoot . DIRECTORY_SEPARATOR . $relativeDirectory);
            if ($directory !== false && str_starts_with($path, rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }
        return false;
    }

    private function detectMime(string $path): string
    {
        if (class_exists(\finfo::class)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($path);
            if (is_string($mime) && $mime !== '') {
                return $mime;
            }
        }
        $mime = mime_content_type($path);
        return is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream';
    }
}
