<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\ImageHelper;
use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Modules\AiModule;

class ImageModule extends Module
{

    public function getName(): string
    {
        return 'image';
    }

    public function getCommands(): array
    {
        return ['/image', '/i', '/ic', '/ig'];
    }

    public function getDescription(): string
    {
        return 'Генерация изображений с помощью ИИ.';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        // Chat restriction check
        if ($this->bot->chatRestriction()) return;

        // --- TOKEN COST CHECK ---
        $costMilli = 10000; // 10.0 tokens per image
        $walletModule = $this->bot->getModule('wallet');

        if ($walletModule) {
            // We use the message_id for idempotency.
            $orderId = (int)$message->data['message']['message_id'];
            
            $spend = $walletModule->spendTokens(
                $this->bot->botName, 
                $this->bot->chatId, 
                $this->bot->userId, 
                $orderId, 
                $costMilli,
                'IMAGE_GEN',
                'ORDER', 
                ['prompt' => implode(' ', $params)]
            );

            if (!$spend['spent']) {
                $error = 'Недостаточно FoxCoins.';
                if ($spend['error'] === 'INSUFFICIENT_FUNDS') {
                    $currentBalance = (int)$this->bot->db->get("bot_wallets", "balance_milli", [
                        "AND" => [
                            "bot_name" => $this->bot->botName,
                            "chat_id" => $this->bot->chatId,
                            "user_id" => $this->bot->userId
                        ]
                    ]) / 1000;
                    $spendEmoji = "<tg-emoji emoji-id=\"5474251756546331691\">💸</tg-emoji>";
                    $error = "Недостаточно FoxCoins. " . $spendEmoji . " Генерация стоит <b>" . ($costMilli / 1000) . "</b> FoxCoins.\nВаш баланс: <b>" . number_format($currentBalance, 2, '.', ' ') . "</b>";
                } elseif ($spend['error'] === 'NO_WALLET') {
                    $error = "У вас ещё нет кошелька. Напишите что-нибудь в чат, чтобы заработать первые FoxCoins!";
                }
                $this->bot->sendMessage($error, ['reply' => true]);
                return;
            }
        }

        $command = $message->data['message']['text'] ?? '';
        $forcedProvider = AiModule::GEMINI; // Default
        
        // Determine provider based on command
        if (stripos($command, '/ic') === 0) {
            $forcedProvider = AiModule::CHATGPT;
        } elseif (stripos($command, '/ig') === 0) {
            $forcedProvider = AiModule::GEMINI;
        }

        $request = !empty($params) ? implode(' ', $params) : 'Случайная картинка о BABYMETAL';
        $fixed = 'Create a prompt for image generator somehow related to BABYMETAL taking in count user request. Output only prompt without any additional text.';
        
        $ai = $this->bot->getModule('ai');
        $prompt = $ai->query($request, $fixed);
        
        $image = $ai->imageCreate($prompt, $forcedProvider);

        // Fallback: if Gemini cannot display the generated image, retry with ChatGPT
        if (!empty($image['error']) && (stripos($image['error'], 'Unable to show the generated image') !== false || stripos($image['error'], 'Internal error encountered') !== false)) {
            $forcedProvider = AiModule::CHATGPT;
            $image = $ai->imageCreate($prompt, $forcedProvider);
        }

        if (!empty($image['data'])) {
            $localPath = 'images/' . time() . '_' . $forcedProvider . '.png';
            file_put_contents($localPath, base64_decode($image['data']));
            ImageHelper::addWatermark($localPath);
            $this->bot->sendPhoto($localPath, ['reply' => true]);
        } else if (!empty($image['error'])) {
            $this->bot->sendMessage($image['error'], ['reply' => true]);
        } else {
            $this->bot->sendMessage('Unknown error', ['reply' => true]);
        }
    }
}
