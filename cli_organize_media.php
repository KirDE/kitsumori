<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use kirde\KobametalBot\Helpers\MediaStorage;

$root = \kirde\KobametalBot\Helpers\RuntimeConfig::path('images',__DIR__.'/images');
$moved = ['videos' => 0, 'downloaded_images' => 0, 'generated_images' => 0];

foreach (new DirectoryIterator($root) as $entry) {
    if (!$entry->isFile()) {
        continue;
    }
    $targetDirectory = MediaStorage::classifyLegacyFile($entry->getFilename());
    if ($targetDirectory === null) {
        continue;
    }
    if (!is_dir($targetDirectory) && !mkdir($targetDirectory, 0770, true) && !is_dir($targetDirectory)) {
        throw new RuntimeException('Unable to create media directory: ' . $targetDirectory);
    }

    $target = $targetDirectory . '/' . $entry->getFilename();
    if (file_exists($target)) {
        throw new RuntimeException('Refusing to overwrite existing media file: ' . $target);
    }
    if (!rename($entry->getPathname(), $target)) {
        throw new RuntimeException('Unable to move media file: ' . $entry->getPathname());
    }

    if ($targetDirectory === MediaStorage::downloadedVideosDirectory()) {
        $moved['videos']++;
    } elseif ($targetDirectory === MediaStorage::downloadedImagesDirectory()) {
        $moved['downloaded_images']++;
    } else {
        $moved['generated_images']++;
    }
}

$rotation = MediaStorage::rotateVideoDirectory(
    MediaStorage::downloadedVideosDirectory(),
    MediaStorage::VIDEO_LIMIT_BYTES
);

echo json_encode(['moved' => $moved, 'rotation' => $rotation], JSON_UNESCAPED_SLASHES) . PHP_EOL;
