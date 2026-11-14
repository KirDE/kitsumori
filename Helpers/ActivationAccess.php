<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

final class ActivationAccess
{
    public static function isPrivate(array $message): bool { return ($message['chat']['type']??'')==='private'; }
    public static function verify(string $code, array $hashes): ?string
    {
        $hash=hash('sha256',mb_strtolower(trim($code)));
        $label=$hashes[$hash]??null;
        return is_string($label)?$label:null;
    }
    public static function allows(array $profile, bool $private, mixed $activation): bool
    {
        return !$profile['activation_required'] || !$private || (is_string($activation) && $activation!=='');
    }
}
