<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

final class CommandRouter
{
    /** Only the leading command target is protocol; never replace mentions in arguments. */
    public static function forBot(string $text, string $username): ?string
    {
        if (preg_match('/^\/(\p{L}[\p{L}\p{N}_]*)@([a-zA-Z0-9_]+)/u',$text,$m)) {
            if (strcasecmp($m[2],ltrim($username,'@'))!==0) { return null; }
            $text='/'.$m[1].substr($text,strlen($m[0]));
        }
        // Telegram treats the whole underscore form as one clickable bot_command.
        // Normalize before the legacy underscore dispatcher splits command parameters.
        return preg_replace('/^\/lyrics_id_([^\s@]+)(?=\s|$)/i','/lyrics id:$1',$text);

    }

    public static function redact(mixed $value): mixed
    {
        if (is_array($value)) { return array_map([self::class,'redact'],$value); }
        if (!is_string($value)) { return $value; }
        $json=json_decode($value,true);
        if (is_array($json)) { return json_encode(self::redact($json),JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE); }
        $value=preg_replace('~(/bot)[0-9]+:[A-Za-z0-9_-]+~','$1[redacted]',$value);
        return preg_replace('~(/code(?:@[A-Za-z0-9_]+)?)(?:\s+|_)[^\s<>"\\\\]+~iu','$1 [redacted]',$value);
    }
}
