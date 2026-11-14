<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;
require_once __DIR__.'/RuntimeConfig.php';

use kirde\KobametalBot\Bot;

/** Download only a selected, scope-checked file; no token-bearing URLs reach the model. */
final class ArchivedMedia
{
    public static function load(Bot $bot, array $media, bool $identifySong): array
    {
        $policy = $bot->chatAiPolicy();
        if (!ChatAiPolicy::permitsMedia($policy, $media)) {
            return ['contents_loaded'=>false, 'reason'=>'image_processing_disabled_for_chat'];
        }
        if (($reason = QuestionMedia::unavailableReason($media)) !== null) {
            return ['contents_loaded' => false, 'reason' => $reason];
        }
        $maxBytes = match ($media['kind']) {
            'video' => QuestionMedia::VIDEO_MAX_BYTES, 'gif' => QuestionMedia::GIF_MAX_BYTES,
            'audio' => QuestionMedia::AUDIO_MAX_BYTES, default => QuestionMedia::DOCUMENT_MAX_BYTES,
        };
        $path = tempnam(\kirde\KobametalBot\Helpers\RuntimeConfig::path('temp',sys_get_temp_dir()), 'engine_archive_');
        if ($path === false) { return ['contents_loaded' => false, 'reason' => 'temporary_storage_unavailable']; }
        try {
            if (!$bot->downloadFileToPath($media['file_id'], $path, $maxBytes)) {
                return ['contents_loaded' => false, 'reason' => 'download_failed_or_size_limit'];
            }
            $actualMime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
            if ($media['kind'] === 'image') {
                if (is_string($actualMime) && str_starts_with($actualMime, 'image/')) { $media['mime_type'] = $actualMime; }
                elseif (in_array($actualMime, ['video/webm', 'video/mp4'], true)) {
                    $media['kind'] = 'video'; $media['mime_type'] = $actualMime;
                } else { return ['contents_loaded' => false, 'reason' => 'unsupported_image_or_animated_sticker']; }
            }
            // Legacy rows retain the Telegram file ID but no duration/MIME. Inspect the actual bounded file.
            if (in_array($media['kind'], ['video', 'gif', 'audio'], true)) {
                $duration = self::duration($path);
                if ($duration === null) { return ['contents_loaded' => false, 'reason' => 'media_duration_could_not_be_verified']; }
                $media['duration'] = (int)ceil($duration);
            }
            if ($media['kind'] === 'document' && $media['mime_type'] === 'application/octet-stream') {
                $mime = $actualMime;
                if (is_string($mime)) { $media['mime_type'] = $mime; }
                if ($media['mime_type'] === 'application/pdf') { $media['file_name'] = 'archive.pdf'; }
                if (str_starts_with($media['mime_type'], 'image/')) { $media['kind'] = 'image'; }
            }
            $prepared = QuestionMedia::prepareFile($media, $path, false, $identifySong);
        } finally { @unlink($path); }
        $note = (string)($prepared['note'] ?? '');
        $note = str_replace('The current question replies to', 'The requested archived message contains', $note);
        $result = ['contents_loaded' => !empty($prepared['bytes']) || str_contains($note, 'transcript:') || str_contains($note, 'Extracted text') || str_contains($note, 'Tentative audio-based song analysis'),
            'kind' => $media['kind'], 'note' => mb_substr($note, 0, 8000), 'note_truncated' => mb_strlen($note) > 8000];
        if (!empty($prepared['bytes'])) {
            if (strlen($prepared['bytes']) > 10 * 1024 * 1024) { return ['contents_loaded' => false, 'reason' => 'prepared_attachment_too_large']; }
            $mime = (string)$prepared['mime_type'];
            $data = 'data:' . $mime . ';base64,' . base64_encode($prepared['bytes']);
            $result['_model_content'] = [str_starts_with($mime, 'image/')
                ? ['type' => 'input_image', 'image_url' => $data]
                : ['type' => 'input_file', 'filename' => basename($prepared['file_name']), 'file_data' => $data]];
        }
        return $result;
    }

    private static function duration(string $path): ?float
    {
        $process = proc_open(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $path],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) { return null; }
        fclose($pipes[0]);
        $text = trim(stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        $exit = proc_close($process);
        return $exit === 0 && is_numeric($text) && (float)$text > 0 ? (float)$text : null;
    }
}
