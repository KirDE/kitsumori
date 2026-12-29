<?php
declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Redact only the log copy. Never pass masked URLs back to the downloader. */
final class RapidApiLog
{
    private const HIDDEN = '[redacted]';
    private const SECRET = '(?:x[-_])?(?:(?:rapid[-_]?)?api[-_ ]?key|key|(?:proxy[-_])?authorization|auth|bearer'
        .'|(?:set[-_])?cookies?|[a-z_-]{0,40}(?:token|secret)|password|passwd|session(?:[-_]?id)?|credentials?'
        .'|executionUrl|sseStatusUrl|(?:x-amz-|x-goog-)?(?:signature|credential)|l?sig|sign)';

    public static function redact(string $body, array $keys = []): string
    {
        $keys = array_filter($keys, static fn($key) => is_string($key) && $key !== '');
        if (!json_validate($body)) {
            return self::text($body, $keys);
        }
        if (stripos($body, '"value"') !== false && stripos($body, '"name"') !== false) {
            self::collectHeaderValues(json_decode($body, true), $keys);
        }

        // Rewrite only affected tokens. Decoding and re-encoding an entire response
        // changes large numeric IDs, duplicate keys and empty object/array shapes.
        $hideValue = false;
        $depth = 0;
        $tokens = '~"(?:[^"\\\\]++|\\\\.)*+"(\s*:)?|[{}\[\],:]|\s++|[^{}\[\],:"\s]++~s';
        return preg_replace_callback($tokens, static function (array $match) use ($keys, &$hideValue, &$depth): string {
            $token = $match[0];
            if ($depth || ($hideValue && trim($token) !== '')) {
                // A credential can itself be a list of cookies or a credentials object.
                $replacement = $depth ? '' : '"'.self::HIDDEN.'"';
                $depth += match ($token) {
                    '[', '{' => 1,
                    ']', '}' => -1,
                    default => 0,
                };
                $hideValue = false;
                return $replacement;
            }
            if ($token[0] !== '"') {
                return in_array($token, $keys, true) ? '"'.self::HIDDEN.'"' : $token;
            }
            $colon = $match[1] ?? '';
            $value = json_decode(substr($token, 0, strlen($token) - strlen($colon)), flags: JSON_THROW_ON_ERROR);
            $hideValue = $colon !== '' && preg_match('~^'.self::SECRET.'$~iD', $value);
            $safe = self::text($value, $keys);
            return $safe === $value ? $token : json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).$colon;
        }, $body) ?? self::HIDDEN;
    }

    // Some upstreams serialize headers as lists of name/value pairs.
    private static function collectHeaderValues(mixed $node, array &$keys): void
    {
        if (!is_array($node)) { return; }
        if (is_string($node['name'] ?? null) && preg_match('~^'.self::SECRET.'$~iD', $node['name'])
            && is_string($node['value'] ?? null) && $node['value'] !== '') {
            $keys[] = $node['value'];
        }
        foreach ($node as $child) {
            if (is_array($child)) { self::collectHeaderValues($child, $keys); }
        }
    }

    private static function text(string $text, array $keys): string
    {
        $text = str_replace($keys, self::HIDDEN, $text);
        return preg_replace([
            '~(https?://)[^\s/?#@]++(?=@)~i',
            '~\b((?:Bearer|Basic)\s+)[^\s,;"\']+~i',
            '~\b((?:set-cookie|cookie|authorization)\s*:\s*)[^\r\n]+~i',
            '~\b((?:'.self::SECRET.'|oh|__gda__)["\'\]]?\s*(?:=>|[:=]|%3D)\s*)'
                .'(?:"[^"\r\n]*"?|\'[^\'\r\n]*\'?|[^\s&,;"\'<>#]+)~i',
        ], '$1'.self::HIDDEN, $text) ?? self::HIDDEN;
    }
}
