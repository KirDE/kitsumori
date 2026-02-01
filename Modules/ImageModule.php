<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\ImageHelper;
use kirde\KobametalBot\Bot;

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
        return 'Generate an AI image.';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        // Chat restriction check
        if ($this->bot->chatRestriction()) return;

        // Rate limiting logic
        $messages = $this->bot->db->select("bot_messages", [
            "[>]bot_users" => [
                "user_id" => "user_id",
                "bot_name" => "bot_name"
            ]
        ], "*", [
            "AND" => [
                "bot_messages.user_id" => $this->bot->userId,
                "bot_messages.bot_name" => $this->bot->botName,
                "bot_messages.chat_id" => $this->bot->chatId,
                "bot_messages.date[>=]" => date('Y-m-d H:i:s', strtotime('-6 hours')),
                "bot_messages.message[~]" => "/i"
            ],
            "ORDER" => ["bot_messages.message_id" => "ASC"]
        ]);

        if ($messages && count($messages) > Bot::IMAGE_LIMIT) {
            $this->bot->sendMessage('6 hours limit reached (' . count($messages) . ' / ' . Bot::IMAGE_LIMIT . '), come back in 6 hrs', ['reply' => true]);
            return;
        }

        $command = $message->data['message']['text'] ?? '';
        $forcedProvider = Bot::GEMINI; // Default
        
        // Determine provider based on command
        if (stripos($command, '/ic') === 0) {
            $forcedProvider = Bot::CHATGPT;
        } elseif (stripos($command, '/ig') === 0) {
            $forcedProvider = Bot::GEMINI;
        }

        $request = !empty($params) ? implode(' ', $params) : 'Случайная картинка о BABYMETAL';
        $fixed = 'Create a prompt for image generator somehow related to BABYMETAL taking in count user request. Output only prompt without any additional text.';
        
        $prompt = $this->bot->aiQuery($request, $fixed);
        
        $image = $this->bot->aiImageCreate($prompt, $forcedProvider);

        // Fallback: if Gemini cannot display the generated image, retry with ChatGPT
        if (!empty($image['error']) && stripos($image['error'], 'Unable to show the generated image') !== false) {
            $forcedProvider = Bot::CHATGPT;
            $image = $this->bot->aiImageCreate($prompt, $forcedProvider);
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
