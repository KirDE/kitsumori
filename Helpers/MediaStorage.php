<?php

namespace kirde\KobametalBot\Helpers;

use RuntimeException;

require_once __DIR__.'/RuntimeConfig.php';

final class MediaStorage
{
    public const VIDEO_LIMIT_BYTES = 10 * 1024 * 1024 * 1024;

    public static function storeDownloadedVideo(string $filename, string $bytes): string
    {
        $path = self::store(self::downloadedVideosDirectory(), $filename, $bytes);
        self::rotateVideoDirectory(self::downloadedVideosDirectory(), self::VIDEO_LIMIT_BYTES);
        return $path;
    }

    public static function storeDownloadedVideoFile(string $filename, string $sourcePath): string
    {
        if (!is_file($sourcePath)) {
            throw new RuntimeException('Downloaded video source does not exist.');
        }

        $directory = self::downloadedVideosDirectory();
        self::ensureDirectory($directory);
        $safeFilename = basename($filename);
        if ($safeFilename === '' || $safeFilename === '.' || $safeFilename === '..') {
            throw new RuntimeException('Invalid media filename.');
        }

        $path = self::reservePath($directory,$safeFilename);
        $managed=realpath(RuntimeConfig::path('images',dirname(__DIR__).'/images'));
        $copyOnly=$managed!==false&&str_starts_with((string)realpath($sourcePath),$managed.'/');
        if ($copyOnly || !rename($sourcePath, $path)) {
            if (!copy($sourcePath, $path) || (!$copyOnly && !unlink($sourcePath))) {
                throw new RuntimeException('Unable to move downloaded video into storage.');
            }
        }
        self::rotateVideoDirectory($directory, self::VIDEO_LIMIT_BYTES);
        return $path;
    }

    public static function storeDownloadedImage(string $filename, string $bytes): string
    {
        return self::store(self::downloadedImagesDirectory(), $filename, $bytes);
    }

    public static function storeGeneratedImage(string $filename, string $bytes): string
    {
        return self::store(self::generatedImagesDirectory(), $filename, $bytes);
    }

    public static function downloadedVideosDirectory(): string
    {
        return RuntimeConfig::path('images',dirname(__DIR__).'/images') . '/downloaded/videos';
    }

    public static function downloadedImagesDirectory(): string
    {
        return RuntimeConfig::path('images',dirname(__DIR__).'/images') . '/downloaded/images';
    }

    public static function generatedImagesDirectory(): string
    {
        return RuntimeConfig::path('images',dirname(__DIR__).'/images') . '/generated';
    }

    /**
     * Delete oldest video files until the directory is within the byte limit.
     *
     * @return array{before_bytes:int, after_bytes:int, deleted_files:int, deleted_bytes:int}
     */
    public static function rotateVideoDirectory(string $directory, int $limitBytes): array
    {
        if ($limitBytes < 0) {
            throw new RuntimeException('Video storage limit cannot be negative.');
        }
        self::ensureDirectory($directory);

        $lockPath = $directory . '/.rotation.lock';
        $lock = fopen($lockPath, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('Unable to lock video storage rotation.');
        }

        try {
            $files = [];
            $total = 0;
            foreach (new \DirectoryIterator($directory) as $entry) {
                if (!$entry->isFile() || $entry->getFilename() === '.rotation.lock') {
                    continue;
                }
                $extension = strtolower($entry->getExtension());
                if (!in_array($extension, ['mp4', 'webm', 'mov', 'mkv'], true)) {
                    continue;
                }
                $size = $entry->getSize();
                $total += $size;
                $files[] = [
                    'path' => $entry->getPathname(),
                    'mtime' => $entry->getMTime(),
                    'size' => $size,
                ];
            }

            $before = $total;
            $deletedFiles = 0;
            $deletedBytes = 0;
            usort($files, static fn(array $a, array $b): int =>
                [$a['mtime'], $a['path']] <=> [$b['mtime'], $b['path']]
            );

            foreach ($files as $file) {
                if ($total <= $limitBytes) {
                    break;
                }
                if (!unlink($file['path'])) {
                    throw new RuntimeException('Unable to delete old video: ' . $file['path']);
                }
                $total -= $file['size'];
                $deletedBytes += $file['size'];
                $deletedFiles++;
            }

            return [
                'before_bytes' => $before,
                'after_bytes' => $total,
                'deleted_files' => $deletedFiles,
                'deleted_bytes' => $deletedBytes,
            ];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function classifyLegacyFile(string $filename): ?string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (in_array($extension, ['mp4', 'webm', 'mov', 'mkv'], true)) {
            return self::downloadedVideosDirectory();
        }
        if (in_array($extension, ['jpg', 'jpeg', 'webp', 'gif'], true)) {
            return self::downloadedImagesDirectory();
        }
        if ($extension === 'png' && basename($filename) !== 'watermark.png') {
            return self::generatedImagesDirectory();
        }
        return null;
    }

    private static function store(string $directory, string $filename, string $bytes): string
    {
        self::ensureDirectory($directory);
        $safeFilename = basename($filename);
        if ($safeFilename === '' || $safeFilename === '.' || $safeFilename === '..') {
            throw new RuntimeException('Invalid media filename.');
        }
        $path = self::reservePath($directory,$safeFilename);
        if (file_put_contents($path, $bytes, LOCK_EX) === false) {
            throw new RuntimeException('Unable to store media file: ' . $path);
        }
        return $path;
    }

    private static function reservePath(string $directory,string $filename):string
    {
        $candidate=$directory.'/'.$filename;
        while(true){
            $handle=@fopen($candidate,'x');
            if(is_resource($handle)){fclose($handle);chmod($candidate,0600);return $candidate;}
            if(!file_exists($candidate))throw new RuntimeException('Cannot reserve shared media path');
            $extension=pathinfo($filename,PATHINFO_EXTENSION);$stem=pathinfo($filename,PATHINFO_FILENAME);
            $candidate=$directory.'/'.$stem.'-'.bin2hex(random_bytes(12)).($extension!==''?'.'.$extension:'');
        }
    }

    private static function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create media directory: ' . $directory);
        }
    }
}
