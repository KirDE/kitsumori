<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

require_once __DIR__.'/RuntimeConfig.php';

/** One selection per platform snapshot, including queued jobs and manual retries. */
final class MediaDownloader
{
    public static function usesLibreGet(): bool
    {
        return (RuntimeConfig::load()['mediaDownloader'] ?? 'libreget') !== 'rapidapi';
    }

    public static function usesSpotifyRapidApi(): bool
    {
        return (RuntimeConfig::load()['spotifyDownloader'] ?? 'rapidapi') === 'rapidapi';
    }
}
