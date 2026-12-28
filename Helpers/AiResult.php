<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Normalize legacy provider error strings and transport failures before delivery. */
final class AiResult
{
    public static function failed(mixed $result): bool
    {
        return !is_string($result) || trim($result) === ''
            || preg_match('/^(?:(?:API )?Error:|No response\.?$)/iu', trim($result)) === 1;
    }

    public static function attempt(callable $request): ?string
    {
        try {
            $result = $request();
        } catch (\Throwable) {
            return null;
        }
        return self::failed($result) ? null : $result;
    }
}
