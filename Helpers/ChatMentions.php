<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use InvalidArgumentException;

/** Absent names inherit both profile patterns. An empty list turns off natural names. */
final class ChatMentions
{
    public const MAX_NAMES = 12;
    public const MAX_LENGTH = 48;

    public static function valid(array $override): bool
    {
        foreach ($override as $key => $value) {
            if ($key === 'enabled' || $key === 'username') {
                if (!is_bool($value)) return false;
                continue;
            }
            if ($key !== 'names' || !is_array($value) || !array_is_list($value) || count($value) > self::MAX_NAMES) {
                return false;
            }
            foreach ($value as $name) {
                if (!is_string($name) || mb_strlen($name) > self::MAX_LENGTH || trim($name) !== $name
                    || !preg_match("/^[\p{L}\p{N}][\p{L}\p{M}\p{N} ._'’-]*$/uD", $name)) {
                    return false;
                }
            }
        }
        return true;
    }

    /** Both the command and revision-checked buttons update the same sparse override. */
    public static function edit(array $override, array $args): array
    {
        if ($args === ['reset']) return [];
        if ($args === ['on'] || $args === ['off']) {
            $override['enabled'] = $args[0] === 'on';
        } elseif ($args === ['username', 'on'] || $args === ['username', 'off']) {
            $override['username'] = $args[1] === 'on';
        } elseif ($args === ['names', 'reset']) {
            unset($override['names']);
        } elseif ($args === ['names', 'off']) {
            $override['names'] = [];
        } elseif (($args[0] ?? null) === 'names' && count($args) > 1) {
            $names = [];
            foreach (explode(',', implode(' ', array_slice($args, 1))) as $part) {
                $name = trim($part);
                $names[mb_strtolower($name)] ??= $name;
            }
            $override['names'] = array_values($names);
        } else {
            throw new InvalidArgumentException('Invalid mention command');
        }
        if (!self::valid($override)) {
            throw new InvalidArgumentException('Invalid mention settings');
        }
        return $override;
    }

    public static function matches(string $text, string $username, array $profile, bool $aliasesOnly = false): bool
    {
        $text = trim($text);
        $override = $profile['chat_mentions'] ?? [];
        if ($text === '' || str_starts_with($text, '/') || !($override['enabled'] ?? true)) {
            return false;
        }

        $username = ltrim($username, '@');
        if (!$aliasesOnly && ($override['username'] ?? true) && $username !== ''
            && preg_match('/(?<![\p{L}\p{N}_@])@' . preg_quote($username, '/') . '(?![\p{L}\p{N}_])/iu', $text)) {
            return true;
        }

        if (isset($override['names'])) {
            foreach ($override['names'] as $name) {
                // Chat managers supply literal words, never regular expressions or Telegram handles.
                if (preg_match('/(?<![\p{L}\p{M}\p{N}_@])' . preg_quote($name, '/') . '(?![\p{L}\p{M}\p{N}_])/iu', $text)) {
                    return true;
                }
            }
            return false;
        }

        // A profile may use the bot's username as a natural alias. Do not let it
        // restore a disabled @mention through either legacy pattern.
        if (!($override['username'] ?? true)) {
            $text = preg_replace('/@[\p{L}\p{M}\p{N}_]+/u', ' ', $text);
        }
        if (\kirde\KobametalBot\ChatActions::containsAlias($text, $profile['alias_pattern'] ?? null)) {
            return true;
        }
        if ($aliasesOnly || !isset($profile['mention_pattern'])) {
            return false;
        }
        return ($override['username'] ?? true)
            ? BotProfile::mentioned($profile, $text, $username)
            : \kirde\KobametalBot\ChatActions::containsAlias($text, $profile['mention_pattern']);
    }
}
