<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\ImageHelper;

class ImageEditModule extends Module
{
    public function getName(): string
    {
        return 'image_edit';
    }

    public function getCommands(): array
    {
        return ['/ie', '/imageedit', '/ieg', '/iec'];
    }

    public function getDescription(): string
    {
        return 'Редактирование изображений с помощью ИИ.';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if ($this->bot->chatRestriction()) return;

        $costMilli = 15000;
        $walletModule = $this->bot->getModule('wallet');

        if ($walletModule) {
            $currentBalanceMilli = (int)$this->bot->db->get("bot_wallets", "balance_milli", [
                "AND" => [
                    "bot_name" => $this->bot->botName,
                    "chat_id" => $this->bot->chatId,
                    "user_id" => $this->bot->userId
                ]
            ]);

            if ($currentBalanceMilli < $costMilli) {
                $spendEmoji = "<tg-emoji emoji-id=\"5474251756546331691\">💸</tg-emoji>";
                if ($currentBalanceMilli === 0 && !$this->bot->db->has("bot_wallets", ["AND" => ["bot_name" => $this->bot->botName, "user_id" => $this->bot->userId]])) {
                    $error = "У вас ещё нет кошелька. Напишите что-нибудь в чат, чтобы заработать первые FoxCoins!";
                } else {
                    $error = "Недостаточно FoxCoins. " . $spendEmoji . " Редактирование стоит <b>" . ($costMilli / 1000) . "</b> FoxCoins.\nВаш баланс: <b>" . number_format($currentBalanceMilli / 1000, 2, '.', ' ') . "</b>";
                }
                $this->bot->sendMessage($error, ['reply' => true]);
                return;
            }
        }

        if (!isset($message->data['message']['reply_to_message'])) {
            $this->bot->sendMessage('Пожалуйста, ответьте на сообщение с картинкой для редактирования.', ['reply' => true]);
            return;
        }

        $reply = $message->data['message']['reply_to_message'];
        if (!isset($reply['photo']) && !isset($reply['document'])) {
            $this->bot->sendMessage('В отвеченном сообщении нет картинки.', ['reply' => true]);
            return;
        }

        $photoId = null;
        if (isset($reply['photo']) && is_array($reply['photo'])) {
            // Safe array pointer handling
            $photos = $reply['photo'];
            $best = end($photos);
            $photoId = $best['file_id'] ?? null;
        } elseif (isset($reply['document']) && strpos($reply['document']['mime_type'] ?? '', 'image') !== false) {
            $photoId = $reply['document']['file_id'];
        }

        if (!$photoId) {
            $this->bot->sendMessage('В отвеченном сообщении нет картинки.', ['reply' => true]);
            return;
        }

        $imageBytes = $this->bot->downloadImage($photoId);
        if (!$imageBytes) {
            $this->bot->sendMessage("Не удалось получить картинку. Попробуйте еще раз.", ['reply' => true]);
            return;
        }

        $command = $message->data['message']['text'] ?? '';
        $forcedProvider = null;
        
        if (stripos($command, '/iec') === 0) {
            $forcedProvider = AiModule::CHATGPT;
        } elseif (stripos($command, '/ieg') === 0) {
            $forcedProvider = AiModule::GEMINI;
        }

        $request = !empty($params) ? implode(' ', $params) : 'Изменить картинку на тему BABYMETAL';
        $fixed = 'Create a prompt for an image generator to edit an image, somehow related to BABYMETAL, taking the user request into account.
        If the user asks for a translation, text change, or similar, instruct the image generator to visually draw/overlay that text.
        Try to minimize changes to the original intent. Output ONLY the image generation prompt without any conversational text. Avoid any prohibited words.';
        
        $ai = $this->bot->getModule('ai');
        $prompt = $ai->query($request, $fixed);
        
        $imageResponse = null;
        $usedProvider = null;

        if ($forcedProvider === null || $forcedProvider === AiModule::GEMINI) {
            $imageResponse = $ai->imageEdit($imageBytes, $prompt, AiModule::GEMINI);
            
            /*if ($forcedProvider === null && (!empty($imageResponse['error']))) {
                $imageResponse = $ai->imageEdit($imageBytes, $prompt, AiModule::CHATGPT);
                $usedProvider = AiModule::CHATGPT;
            } else {*/
                $usedProvider = AiModule::GEMINI;
            //}
        } else {
            $imageResponse = $ai->imageEdit($imageBytes, $prompt, AiModule::CHATGPT);
            $usedProvider = AiModule::CHATGPT;
        }

        if (!empty($imageResponse['data'])) {
            if ($walletModule) {
                $orderId = (int)$message->data['message']['message_id'];
                $walletModule->spendTokens(
                    $this->bot->botName, 
                    $this->bot->chatId, 
                    $this->bot->userId, 
                    $orderId, 
                    $costMilli,
                    'IMAGE_EDIT',
                    'ORDER', 
                    ['prompt' => implode(' ', $params)]
                );
            }

            $localPath = 'images/' . time() . '_edit_' . $usedProvider . '.png';
            file_put_contents($localPath, base64_decode($imageResponse['data']));
            ImageHelper::addWatermark($localPath);
            $this->bot->sendPhoto($localPath, ['reply' => true]);
        } else if (!empty($imageResponse['error'])) {
            $this->bot->sendMessage($imageResponse['error'], ['reply' => true]);
        } else {
            $this->bot->sendMessage('Unknown error', ['reply' => true]);
        }
    }
}
