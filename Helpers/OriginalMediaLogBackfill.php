<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

final class OriginalMediaLogBackfill
{
    /**
     * @return array<int, array{chat_id:int|string,message_id:int,path:string}>
     */
    public static function extract(string $log,?string $botName=null): array
    {
        $entries = preg_split(
            '/(?=^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2};[^\r\n]*;\R)/m',
            $log,
            -1,
            PREG_SPLIT_NO_EMPTY
        ) ?: [];

        $pending = null;
        $mappings = [];
        foreach ($entries as $entry) {
            array_push($mappings, ...self::consumeEntry($entry, $pending,$botName));
        }

        return $mappings;
    }

    /**
     * Stream a log so the backfill does not load a large monthly file into memory.
     *
     * @return \Generator<int, array{chat_id:int|string,message_id:int,path:string}>
     */
    public static function extractFile(string $path,?string $botName=null): \Generator
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return;
        }

        $pending = null;
        $entry = '';
        try {
            while (($line = fgets($handle)) !== false) {
                if ($entry !== '' && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2};[^\r\n]*;\R$/', $line)) {
                    foreach (self::consumeEntry($entry, $pending,$botName) as $mapping) {
                        yield $mapping;
                    }
                    $entry = '';
                }
                $entry .= $line;
            }
            if ($entry !== '') {
                foreach (self::consumeEntry($entry, $pending,$botName) as $mapping) {
                    yield $mapping;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param array{method:string,paths:array<int,string>,chat_id:int|string}|null $pending
     * @return array<int, array{chat_id:int|string,message_id:int,path:string}>
     */
    private static function consumeEntry(string $entry, ?array &$pending,?string $botName=null): array
    {
        if($botName!==null && (!preg_match('/;bot_name=([^;\r\n]+);/',$entry,$identity)||$identity[1]!==$botName))return [];
        if (str_contains($entry, 'Request: ') && preg_match('~/send(Photo|MediaGroup)(?:\?|\s|$)~', $entry, $methodMatch)) {
            preg_match_all('/\[name\]\s*=>\s*([^\r\n]+)/', $entry, $pathMatches);
            $paths = array_values(array_filter(array_map('trim', $pathMatches[1] ?? [])));
            $chatId = null;
            if (preg_match('/\[chat_id\]\s*=>\s*(-?\d+)/', $entry, $chatMatch)) {
                $chatId = $chatMatch[1];
            }
            $pending = $paths !== [] && $chatId !== null
                ? ['method' => $methodMatch[1], 'paths' => $paths, 'chat_id' => $chatId]
                : null;
            return [];
        }

        if ($pending === null || !preg_match('/Response:\s*(\{.*\})\s*$/s', $entry, $responseMatch)) {
            return [];
        }

        $response = json_decode(trim($responseMatch[1]), true);
        if (!is_array($response) || empty($response['ok']) || !isset($response['result'])) {
            $pending = null;
            return [];
        }

        $messages = $pending['method'] === 'Photo'
            ? [$response['result']]
            : (is_array($response['result']) ? $response['result'] : []);
        $mappings = [];
        foreach ($messages as $index => $message) {
            if (!is_array($message) || empty($message['photo']) || empty($message['message_id'])) {
                continue;
            }
            $sourcePath = $pending['paths'][$index] ?? null;
            if (!is_string($sourcePath) || $sourcePath === '') {
                continue;
            }
            $mappings[] = [
                'chat_id' => $message['chat']['id'] ?? $pending['chat_id'],
                'message_id' => (int)$message['message_id'],
                'path' => $sourcePath,
            ];
        }
        $pending = null;
        return $mappings;
    }
}
