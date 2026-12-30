<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Append local assets to one explicitly opted-in profile. Never run on a message path. */
final class MusicCatalogueSync
{
    public const SCRIPT = 'cli_music_sync.php';
    public const JOB = 'music_sync';
    private const SETTLE_SECONDS = 60;

    public static function enabled(#[\SensitiveParameter] array $platform, string $botId, string $profile): bool
    {
        $job = $platform['bots'][$botId]['jobs'][self::JOB] ?? null;
        return ($job['script'] ?? null) === self::SCRIPT && ($job['args'] ?? null) === [$profile]
            && isset($platform['profiles'][$profile])
            && (PlatformConfig::forBot($platform, $botId)['botProfile'] ?? 'default') === $profile;
    }

    /** Do not convert a title-only list to a mixed catalogue, which would hide existing titles. */
    public static function structured(mixed $songs): bool
    {
        return is_array($songs) && array_is_list($songs) && array_all($songs, static fn($song) =>
            is_array($song) && is_string($song['asset'] ?? null)
            && is_string($song['id'] ?? null) && is_string($song['title'] ?? null));
    }

    /** @return list<array{id:string,title:string,asset:string}> */
    public static function additions(string $runtime, array $songs, int $now): array
    {
        if (!self::structured($songs)) throw new \InvalidArgumentException('Expected structured music catalogue');
        $root = MusicCatalogue::libraryRoot($runtime);
        if ($root === null || !is_readable($root)) throw new \RuntimeException('Music library unavailable');
        $known = array_fill_keys(array_column($songs, 'asset'), true);
        $ids = array_fill_keys(array_column($songs, 'id'), true);
        $titles = array_fill_keys(array_map(static fn($s) => mb_strtolower(trim($s)), array_column($songs, 'title')), true);

        $tree = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static fn(SplFileInfo $file) => !$file->isLink() && !str_starts_with($file->getFilename(), '.')
        );
        $assets = [];
        foreach (new RecursiveIteratorIterator($tree, RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD) as $file) {
            $asset = substr($file->getPathname(), strlen($root) + 1);
            if (isset($known[$asset]) || !mb_check_encoding($asset, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $asset)) continue;
            $path = MusicCatalogue::assetPath($root, $asset);
            if ($path !== null && self::ready($path, $now)) $assets[] = $asset;
        }
        // Keep the first choice of an unqualified title stable across filesystem enumeration orders.
        sort($assets, SORT_NATURAL);
        $new = [];
        foreach ($assets as $asset) {
            $baseId = 't-'.substr(hash('sha256', $asset), 0, 12);
            $id = $baseId;
            for ($n = 2; isset($ids[$id]); ++$n) $id = $baseId.'-'.$n;
            $title = self::title($asset, $titles);
            if ($title === '') continue;
            $ids[$id] = $titles[mb_strtolower($title)] = true;
            $new[] = compact('id', 'title', 'asset');
        }
        return $new;
    }

    private static function ready(string $path, int $now): bool
    {
        $before = @stat($path);
        if (!$before || $before['mtime'] > $now - self::SETTLE_SECONDS) return false;
        try {
            $info = (new Music($path))->getId3();
        } catch (\Throwable) {
            return false;
        }
        if (($info['fileformat'] ?? '') !== strtolower(pathinfo($path, PATHINFO_EXTENSION))
            || ($info['playtime_seconds'] ?? 0) <= 0 || !empty($info['error'])) return false;
        clearstatcache(true, $path);
        $after = @stat($path);
        return $after && realpath($path) === $path && $before['ino'] === $after['ino']
            && $before['size'] === $after['size'] && $before['mtime'] === $after['mtime'];
    }

    private static function title(string $asset, array $used): string
    {
        $parts = explode('/', $asset);
        $file = array_pop($parts);
        $name = str_replace('_', ' ', pathinfo($file, PATHINFO_FILENAME));
        $name = trim(preg_replace('/^\d{1,3}(?:\.\s+|\s+-\s+)/u', '', trim($name)));
        if ($name === '') return '';
        $name = preg_replace('/\s+/u', ' ', $name);
        $category = strtolower($parts[0] ?? '');
        $edition = array_slice($parts, 2);
        if (in_array($category, ['live', 'eps'], true)) {
            $name .= ' ['.implode(' · ', $parts).']';
        } elseif ($category === 'albums' && $edition && !preg_match('/^CD\d+$/iD', $edition[0])) {
            $name .= ' ['.implode(' · ', $edition).']';
        } elseif ($parts && isset($used[mb_strtolower($name)])) {
            $name .= ' ['.implode(' · ', $parts).']';
        }
        $candidate = $name;
        for ($n = 2; isset($used[mb_strtolower($candidate)]); ++$n) $candidate = $name.' ['.$n.']';
        return $candidate;
    }
}
