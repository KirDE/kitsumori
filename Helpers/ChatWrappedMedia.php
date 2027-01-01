<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** One ranking per chat, year and kind. Never retain a Telegram file handle in the report. */
final class ChatWrappedMedia
{
    private array $documents = [];
    private int $total = 0;
    private int $identified = 0;

    public function __construct(private string $type) {}

    /** Telegram v4 remote document. Fail closed on web locations and unknown layouts. */
    public static function document(string $type, string $stored): ?string
    {
        $kind = match ($type) { 'animation'=>10, 'sticker'=>8, default=>null };
        $id = StringsHelper::extractStoredFileId($stored);
        if (!$kind || !$id || strlen($id) > 2048 || !preg_match('/^[a-zA-Z0-9_-]+={0,2}$/D', $id)) {
            return null;
        }
        $bytes = base64_decode(strtr($id, '-_', '+/'), true);
        if (!$bytes) { return null; }

        // Zero bytes are run-length encoded as 00 <count>.
        $data = '';
        for ($i = 0, $n = strlen($bytes); $i < $n; ++$i) {
            if ($bytes[$i] !== "\0") {
                $data .= $bytes[$i];
            } else {
                if (++$i >= $n || $bytes[$i] === "\0") { return null; }
                $data .= str_repeat("\0", ord($bytes[$i]));
            }
            if (strlen($data) > 4096) { return null; }
        }
        if (strlen($data) < 26 || ord($data[-1]) !== 4) { return null; }
        $header = unpack('Vtype/Vdc', $data);
        $reference = 1 << 25;
        if (($header['type'] & ~$reference) !== $kind || !$header['dc']) { return null; }
        $offset = 8;
        if ($header['type'] & $reference) {
            // TL bytes, including their length prefix, are padded to a multiple of four.
            $length = ord($data[8]);
            if ($length === 255) { return null; }
            $size = $length === 254 ? 4 + (unpack('V', $data, 8)[1] >> 8) : 1 + $length;
            $offset += ($size + 3) & ~3;
        }
        // Stable 64-bit document ID, rotating access hash, minor and major version.
        if (strlen($data) < $offset + 18) { return null; }
        $document = substr($data, $offset, 8);
        return $document === str_repeat("\0", 8) ? null : bin2hex($document);
    }

    public function add(string $stored, int $user, int $message, string $day): void
    {
        ++$this->total;
        $key = self::document($this->type, $stored);
        if ($key === null) { return; }
        ++$this->identified;
        $item = &$this->documents[$key];
        $item ??= ['count'=>0, 'authors'=>[], 'first'=>$day, 'days'=>0, 'last'=>null, 'start'=>$message];
        ++$item['count'];
        $item['authors'][$user] = true;
        if ($item['last'] !== $day) { ++$item['days']; }
        $item['last'] = $day;
        $item['last_user'] = $user;
        $item['source'] = $message;
    }

    public function result(): array
    {
        $winner = null;
        $ties = 0;
        foreach ($this->documents as $item) {
            if ($item['count'] > ($winner['count'] ?? 0)) {
                $winner = $item;
                $ties = 1;
            } elseif ($item['count'] === $winner['count']) {
                ++$ties;
            }
        }
        if ($winner !== null) {
            $winner['people'] = [array_key_first($winner['authors']), $winner['last_user']];
            unset($winner['last_user']);
            $winner['authors'] = count($winner['authors']);
        }
        return ['total'=>$this->total, 'identified'=>$this->identified, 'unique'=>count($this->documents),
            'ties'=>$ties, 'leader'=>$winner];
    }
}
