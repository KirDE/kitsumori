<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

require_once __DIR__.'/RuntimeConfig.php';

/** Independent platform settings for new downloads, queued jobs and manual retries. */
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

    public static function usesInstagramStoriesRapidApi(): bool
    {
        return (RuntimeConfig::load()['instagramStoriesDownloader'] ?? 'rapidapi') === 'rapidapi';
    }
}
