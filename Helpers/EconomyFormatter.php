<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Presentation for one destination. Never store a theme on a long-lived module. */
final readonly class EconomyFormatter
{
    private const ICONS = [
        'wallet' => '💰', 'coin' => '🪙', 'growth' => '📊', 'earn' => '🎁',
        'spend' => '💸', 'reward' => '⭐', 'penalty' => '🚨', 'edit' => '✏️',
        'top' => '🏆', 'debt' => '📉',
    ];

    private array $profile;
    private string $currency;

    public function __construct(private object $bot, private int|string|null $chatId = null)
    {
        // Image error reporting also supports a translation-only client.
        $this->profile = method_exists($bot, 'themeProfile') ? $bot->themeProfile($chatId) : [];
        $label = $this->profile['economy']['currency'] ?? null;
        if (is_array($label)) {
            $label = $label[$bot->chatLocale($chatId)] ?? $label['default'] ?? null;
        }
        if (!is_string($label) || trim($label) === '') {
            $label = $bot->t('wallet.currency', [], $chatId);
        }
        $this->currency = htmlspecialchars(trim($label), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Currency is plain operator text. Other parameters are already Telegram HTML. */
    public function text(string $key, array $parameters = []): string
    {
        return $this->bot->t($key, ['currency' => $this->currency] + $parameters, $this->chatId);
    }

    public function emoji(string $role): string
    {
        $fallback = self::ICONS[$role];
        $id = $this->profile['economy']['emoji'][$role] ?? null;
        if ((!is_string($id) && !is_int($id)) || !preg_match('/^[1-9][0-9]{0,18}$/D', (string)$id)) {
            return $fallback;
        }
        return '<tg-emoji emoji-id="' . $id . '">' . $fallback . '</tg-emoji>';
    }

    /** Only combo rows display a third decimal where rounding would hide a milli-unit. */
    public static function amount(int $milli, bool $precise = false): string
    {
        return number_format($milli / 1000, $precise && $milli % 10 ? 3 : 2, '.', ' ');
    }

    /** Optional style instructions supplement the localized task and moderation contract. */
    public function prompt(string $style, string $key, array $parameters = []): string
    {
        $instructions = BotProfile::choice($this->profile, $style, '');
        return ($instructions === '' ? '' : $instructions . "\n") . $this->bot->t($key, $parameters, $this->chatId);
    }
}
