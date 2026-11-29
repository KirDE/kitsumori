<?php

namespace kirde\KobametalBot;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class BabymetalSongs
{

    // source: https://genius.com/artists/Babymetal/songs
    const SONGS = [
        'Kingslayer',
        'RATATATA',
        'The End',
        'Karate',
        'PA PA YA!!',
        'ギミチョコ！！ (Gimme Chocolate!!)',
        'Elevator Girl (English Version)',
        'Distortion',
        'ヘドバンギャー!! (Headbangeeeeerrrrr!!!!!)',
        'BABYMETAL DEATH',
        'DA DA DANCE',
        'ヤバッ! (YAVA!)',
        'メギツネ (Megitsune)',
        'BxMxC',
        'Elevator Girl',
        'Amore - 蒼星',
        'あわだまフィーバー (Awadama Fever)',
        'LEAVE IT ALL BEHIND',
        //'THE ONE (English Version)',
        'IN THE NAME OF',
        'メタり！！(METALI!!)',
        'Starlight',
        //'Tattoo',
        'Kagerou',
        'FUTURE METAL',
        'Catch me if you can',
        'おねだり大作戦 (Onedari Daisakusen)',
        'Tales of The Destinies',
        'Oh! MAJINAI',
        'From Dusk Till Dawn',
        'GJ!',
        'イジメ、ダメ、ゼッタイ (Ijime, Dame, Zettai)',
        '君とアニメが見たい〜Answer for Animation With You',
        'Believing',
        'Arkadia',
        '紅月 -アカツキ- (Akatsuki)',
        'Monochrome',
        '神撃 (Divine Attack)',
        'METAL KINGDOM',
        'Road of Resistance',
        'Shanti Shanti Shanti',
        'Shine',
        'Mirror Mirror',
        'いいね！ (Iine!)',
        '悪夢の輪舞曲 (Rondo of Nightmare)',
        'ウ・キ・ウ・キ★ミッドナイト (Uki Uki ★ Midnight)',
        'ド・キ・ド・キ☆モーニング (Doki Doki ☆ Morning)',
        '4の歌 (Song 4)',
        //'Unikitty! Theme',
        'MAYA',
        'Time Wave',
        'Brand New Day',
        'Sis. Anger',
        //'Onedari Daisakusen (English Translation)',
        'METALIZM',
        'Light and Darkness',
        'Night Night Burn!',
        'No Rain, No Rainbow',
        'シンコペーション (Syncopation)',
        'THE LEGEND',
        'META! メタ太郎 (META! Taro)',
        //'Kingslayer (Live in Tokyo)',
        '↑↓←→BBAB',
        'THE ONE',
        //'Megitsune (Air Vocal Ver.)',
        //'Coffin',
        //'Akatsuki (Air Vocal Ver.)',
        //'Arkadia (English Translation)',
        //'BABYMETAL - Gimme Chocolate!! (Swedish Translation)',
        //'Kagerou [English Translation]',
        'The End (feat Lil Uzi Vert)',
        'The End (feat Five Fingers Death Punch)',
        //'Karate/Painkiller/Breaking the Law (Live @ APMAs 2016)'
        'Bekhauf (feat. Bloodywood)',
        'from me to u (feat. Poppy)',
        'Song 3 (with. Slaughter to Prevail)',
        'My Queen (feat. Spiritbox)',
        'KxAxWxAxIxI',
        'White Flame -白炎-',
        'Sunset Kiss',
        'Algorism',
        'Kon! Kon! (feat Bloodywood)',
        'TMG – ETERNAL FLAMES',
        'Get No Satisfied! (with Jam Project)',
        'かすかなはな (Kasukana Hana) (feat. Tatsuya Kitani)',
        //'From me to u (LIVE FROM THE O2)',
    ];

    const SONGS_FOLDER = 'songs';

    public static function randomSongName(): string {
        return self::SONGS[array_rand(self::SONGS)];
    }

    public static function allSongNames(): array
    {
        return self::SONGS;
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

/*
require 'vendor/autoload.php';
include __DIR__ . "/Helpers/Music.php";
use Helpers\Music;

$songs = new BabymetalSongs();
$file = $songs->songFile();
$music = new Music($file);
echo "<pre>";
var_dump($music->getTitle());
var_dump($music->getArtist());
var_dump($music->getDuration());
//var_dump($music->getId3());
*/