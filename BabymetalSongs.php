<?php

namespace kirde\KobametalBot;

use kirde\KobametalBot\Helpers\BotProfile;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class BabymetalSongs
{

    const SONGS_FOLDER = 'songs';

    public static function randomSongName(array $profile): ?string
    {
        $songs = self::allSongNames($profile);
        return $songs ? $songs[array_rand($songs)] : null;
    }

    public static function allSongNames(array $profile): array
    {
        return BotProfile::strings($profile['songs'] ?? []);
    }

    public static function songFile()
    {
        $songs = self::songFiles();
        return $songs === [] ? null : $songs[array_rand($songs)];
    }

    public static function songFiles()
    {
        $mp3Files = [];
        // Mutable audio belongs to shared runtime storage, never the code release.
        $folder = self::SONGS_FOLDER;
        if (is_file(Helpers\RuntimeConfig::registryFile())) {
            $root = Helpers\RuntimeConfig::shared()['runtimeRoot'] ?? null;
            if (is_string($root) && str_starts_with($root, '/')) {
                $folder = rtrim($root, '/') . '/songs';
            }
        }
        if (!is_dir($folder) || !is_readable($folder)) {
            return [];
        }
        $directoryIterator = new RecursiveDirectoryIterator($folder, RecursiveDirectoryIterator::SKIP_DOTS);
        $iterator = new RecursiveIteratorIterator($directoryIterator);

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->isReadable() && in_array(strtolower($file->getExtension()), ['mp3', 'flac'])) {
                $mp3Files[] = $file->getPathname();
            }
        }

        return $mp3Files;
    }

}
