<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;
require_once __DIR__.'/EconomyFormatter.php';

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\IncomingMessage;

/**
 * Payment for one generated image. The user is charged before the provider is
 * called and gets the coins back if no image was created.
 */
final class ImageOrder
{
    private bool $open = true;

    private function __construct(private Bot $bot, private int $messageId, private string $suffix)
    {
        // Also return the coins after a fatal error or a timeout.
        register_shutdown_function(fn() => $this->cancel());
    }

    /** Early check before any download. It reserves nothing. */
    public static function affordable(Bot $bot, int $costMilli): bool
    {
        if (!$bot->getModule('wallet') || self::balance($bot) >= $costMilli) { return true; }
        self::sendInsufficient($bot, $costMilli);
        return false;
    }

    /** Returns null if the order cannot be paid or was already processed. */
    public static function open(Bot $bot, IncomingMessage $message, int $costMilli, string $reason, array $meta): ?self
    {
        $source = $message->data['message'];
        $messageId = (int)$source['message_id'];
        // An edited command creates another image, so it is another order.
        $suffix = isset($source['edit_date']) ? ':edit:' . (int)$source['edit_date'] : '';
        $wallet = $bot->getModule('wallet');
        if ($wallet) {
            $result = $wallet->spendTokens($bot->botName, $bot->chatId, $bot->userId, $messageId, $costMilli,
                $reason, 'ORDER', $meta, false, $suffix);
            if (!empty($result['already_processed'])) {
                $bot->log('ImageOrder: duplicate delivery ignored.');
                return null;
            }
            if (empty($result['spent'])) {
                if (($result['error'] ?? null) === 'INSUFFICIENT_FUNDS') {
                    self::sendInsufficient($bot, $costMilli);
                } else {
                    $bot->sendMessage((new EconomyFormatter($bot))->text('images.payment_failed'), ['reply' => true]);
                }
                return null;
            }
        }
        return new self($bot, $messageId, $suffix);
    }

    public function complete(): void
    {
        $this->open = false;
    }

    public function cancel(): void
    {
        if (!$this->open) { return; }
        $this->open = false;
        $this->bot->getModule('wallet')?->voidSpend(
            $this->bot->botName, $this->bot->chatId, $this->bot->userId, $this->messageId, 'ORDER', $this->suffix
        );
    }

    private static function balance(Bot $bot): int
    {
        return (int)$bot->db->get('bot_wallets', 'balance_milli', ['AND' => [
            'bot_name' => $bot->botName, 'chat_id' => $bot->chatId, 'user_id' => $bot->userId,
        ]]);
    }

    private static function sendInsufficient(Bot $bot, int $costMilli): void
    {
        $balance = self::balance($bot);
        $hasWallet = $balance !== 0 || $bot->db->has('bot_wallets', ['AND' => [
            'bot_name' => $bot->botName, 'user_id' => $bot->userId,
        ]]);
        $economy = new EconomyFormatter($bot);
        $bot->sendMessage($hasWallet ? $economy->text('images.insufficient', [
            'emoji' => $economy->emoji('spend'),
            'cost' => $costMilli / 1000,
            'balance' => EconomyFormatter::amount($balance),
        ]) : $economy->text('images.wallet_missing'), ['reply' => true]);
    }
}
