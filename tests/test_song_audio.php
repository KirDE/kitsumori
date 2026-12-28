<?php

declare(strict_types=1);

namespace kirde\KobametalBot {
    final class ChatGPT
    {
        public static int $analysisCalls = 0;
        public static int $lastAudioBytes = 0;
        public static string $analysis = 'Unknown: the drums alone do not identify the song.';

        public static function transcribeAudio(string $audio, string $mimeType, string $fileName): string
        {
            return ''; // Instrumental audio has no speech transcript.
        }

        public static function analyzeMusic(string $mp3): string
        {
            self::$analysisCalls++;
            self::$lastAudioBytes = strlen($mp3);
            return self::$analysis;
        }
    }
}

namespace {
    require_once __DIR__ . '/../Helpers/QuestionMedia.php';

    use kirde\KobametalBot\ChatGPT;
    use kirde\KobametalBot\Helpers\QuestionMedia;

    function makeFixture(string $path, bool $withAudio): void
    {
        $inputs = '-f lavfi -i ' . escapeshellarg('color=c=black:s=320x240:r=12');
        if ($withAudio) {
            $inputs .= ' -f lavfi -i ' . escapeshellarg('sine=frequency=440:sample_rate=16000');
        }
        $command = 'ffmpeg -nostdin -loglevel error -y ' . $inputs .
            ' -t 2 -c:v mpeg4 ' . ($withAudio ? '-c:a aac -shortest ' : '-an ') .
            escapeshellarg($path) . ' 2>/dev/null';
        exec($command, $output, $status);
        if ($status !== 0 || !is_file($path)) {
            throw new \RuntimeException('Could not generate media fixture');
        }
    }

    $base = tempnam(sys_get_temp_dir(), 'engine_song_test_');
    $videoPath = $base . '.mp4';
    $silentPath = $base . '.silent.mp4';
    $audioPath = $base . '.mp3';
    @unlink($base);
    try {
        makeFixture($videoPath, true);
        makeFixture($silentPath, false);
        exec('ffmpeg -nostdin -loglevel error -y -i ' . escapeshellarg($videoPath) .
            ' -vn -ac 1 -ar 16000 -b:a 48k ' . escapeshellarg($audioPath) . ' 2>/dev/null', $output, $status);
        if ($status !== 0 || !is_file($audioPath)) {
            throw new \RuntimeException('Could not extract audio fixture');
        }
        $video = QuestionMedia::detect(['video' => [
            'file_id' => 'fixture', 'file_size' => filesize($videoPath), 'duration' => 2,
            'mime_type' => 'video/mp4',
        ]]);
        $withSong = QuestionMedia::prepareFile($video, $videoPath, false, true);
        $callsAfterSong = ChatGPT::$analysisCalls;
        $ordinary = QuestionMedia::prepareFile($video, $videoPath, false, false);
        $silent = QuestionMedia::prepareFile($video, $silentPath, false, true);
        $audio = QuestionMedia::detect(['audio' => [
            'file_id' => 'fixture-audio', 'file_size' => filesize($audioPath), 'duration' => 2,
            'mime_type' => 'audio/mpeg', 'file_name' => 'fixture.mp3',
        ]]);
        $audioResult = QuestionMedia::prepare($audio, (string)file_get_contents($audioPath), true, true);
        ChatGPT::$analysis = '';
        $failedAnalysis = QuestionMedia::prepareFile($video, $videoPath, false, true);

        $assertions = [
            'Russian song query requests audio analysis' => QuestionMedia::wantsSongIdentification('Другой что за песня'),
            'English song query requests audio analysis' => QuestionMedia::wantsSongIdentification('What song is this?'),
            'ordinary video question does not request song recognition' => !QuestionMedia::wantsSongIdentification('Что на видео?'),
            'video song question analyzes bounded real audio' => $callsAfterSong === 1 && ChatGPT::$lastAudioBytes > 0 &&
                ChatGPT::$lastAudioBytes < 300000,
            'video note preserves tentative result and contact sheet' => str_contains($withSong['note'], 'Tentative audio-based song analysis') &&
                str_contains($withSong['note'], 'Unknown:') && ($withSong['mime_type'] ?? '') === 'image/jpeg',
            'ordinary video does not spend on song analysis and does not claim silence' =>
                ChatGPT::$analysisCalls === 3 && str_contains($ordinary['note'], 'An audio track exists') &&
                !str_contains($ordinary['note'], 'Tentative audio-based'),
            'silent video does not invent sound' => str_contains($silent['note'], 'No audio track could be extracted'),
            'audio-only song question is analyzed' => str_contains($audioResult['note'], 'Tentative audio-based song analysis'),
            'unavailable analysis is reported without a guessed song' =>
                str_contains($failedAnalysis['note'], 'song analysis was unavailable') &&
                !str_contains($failedAnalysis['note'], 'Unknown:'),
        ];
        foreach ($assertions as $description => $ok) {
            if (!$ok) {
                fwrite(STDERR, "FAIL: $description\n");
                exit(1);
            }
            echo "PASS: $description\n";
        }
    } finally {
        @unlink($videoPath);
        @unlink($silentPath);
        @unlink($audioPath);
    }
}
