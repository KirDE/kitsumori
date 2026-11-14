<?php

declare(strict_types=1);

require_once __DIR__ . '/../Helpers/MediaStorage.php';

use kirde\KobametalBot\Helpers\MediaStorage;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$assert(
    MediaStorage::classifyLegacyFile('clip.mp4') === MediaStorage::downloadedVideosDirectory(),
    'Videos must be classified as downloads.'
);
$assert(
    MediaStorage::classifyLegacyFile('photo.jpg') === MediaStorage::downloadedImagesDirectory(),
    'JPEG images must be classified as downloads.'
);
$assert(
    MediaStorage::classifyLegacyFile('123_gemini.png') === MediaStorage::generatedImagesDirectory(),
    'Generated PNG images must be classified separately.'
);
$assert(MediaStorage::classifyLegacyFile('watermark.png') === null, 'Watermark must stay in place.');
$assert(MediaStorage::classifyLegacyFile('track.mp3') === null, 'Audio must not be migrated.');

$directory = sys_get_temp_dir() . '/koba-media-storage-' . bin2hex(random_bytes(6));
mkdir($directory, 0770, true);
foreach ([1, 2, 3] as $index) {
    $path = $directory . '/video-' . $index . '.mp4';
    file_put_contents($path, str_repeat((string)$index, 4));
    touch($path, 100 + $index);
}

$result = MediaStorage::rotateVideoDirectory($directory, 8);
$assert($result['before_bytes'] === 12, 'Rotation must measure the initial size.');
$assert($result['after_bytes'] === 8, 'Rotation must enforce the byte limit.');
$assert($result['deleted_files'] === 1, 'Rotation must delete only the oldest required file.');
$assert(!file_exists($directory . '/video-1.mp4'), 'The oldest video must be deleted first.');
$assert(file_exists($directory . '/video-2.mp4'), 'Newer videos must be retained.');
$assert(file_exists($directory . '/video-3.mp4'), 'Newest video must be retained.');

foreach (new DirectoryIterator($directory) as $entry) {
    if (!$entry->isDot()) {
        unlink($entry->getPathname());
    }
}
rmdir($directory);

echo "media_storage_tests=ok\n";

$first=MediaStorage::storeDownloadedImage('shared-collision-'.getmypid().'.jpg','first');
$second=MediaStorage::storeDownloadedImage(basename($first),'second');
$assert($first!==$second&&file_get_contents($first)==='first'&&file_get_contents($second)==='second','Shared filenames must never overwrite another original.');
$copy=MediaStorage::storeDownloadedVideoFile('managed-copy-'.getmypid().'.mp4',$first);
$assert(is_file($first)&&file_get_contents($copy)==='first','An already managed original must be copied rather than removed.');
unlink($first);unlink($second);unlink($copy);
echo "shared_media_collision_tests=ok\n";
