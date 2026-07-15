<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\Helpers\StringsHelper;
use kirde\KobametalBot\IncomingMessage;

class UserModule extends Module
{

    public function getName(): string
    {
        return 'user';
    }

    public function getCommands(): array
    {
        return ['/user', '/u'];
    }

    public function getDescription(): string
    {
        return 'Анализ сообщений пользователя (только для админов).';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        // Admin restriction check
        if (!in_array($this->bot->userId, $this->bot->adminIds) || !$this->bot->chatId == -1009000000002) {
             // -1009000000002 seems to be a hardcoded admin chat id?
             // Original: !$this->chatId == -1009000000002.
             // This logic seems to imply it returns if NOT admin OR NOT in that chat.
             // Wait, `!A || !B` means if either is false.
             // Logic in original: `if(!in_array(...) || !$this->chatId == ...)`
             // If I am admin but in wrong chat, I return.
             // If I am in right chat but not admin, I return.
             // So I must be admin AND in that chat.
             return;
        }

        $paramStr = implode(' ', $params);
        $user = $this->bot->db->get("bot_users", "*", [
            "AND" => [
                "bot_name" => $this->bot->botName,
                "user_username" => str_replace('@', '', $paramStr)
            ]
        ]);

        if ($user) {
            $messages = $this->bot->db->select("bot_messages", "*", [
                "AND" => [
                    "bot_name"   => $this->bot->botName,
                    "chat_id"    => -1009000000001, // Hardcoded in original
                    "user_id"    => $user['user_id'],
                    "type"       => ["text", "rich_message"]
                ],
                "ORDER" => ["message_id" => "ASC"],
                "LIMIT" => 10000
            ]);

            if ($messages) {
                $formattedMessages = [];
                foreach ($messages as $msg) {
                    $messageText = StringsHelper::getPlainMessageText(
                        (string)($msg['message'] ?? ''),
                        $msg['type'] ?? null
                    );
                    if (trim($messageText) === '') {
                        continue;
                    }
                    $formattedMessages[] = $messageText;
                }
                 $fixed = 'Это все сообщения от одного пользователя. Проанализируй их и составь наиболее подробное его описание. Личные данные (имя, возраст, расположение), увлечения, желания итд.
                    Если информация не доступна напрямую, то предположи исходя из косвенных признаков.
                    Ты пишешь сообщения, которые будут отправляться в Telegram как Rich Message в формате Markdown. Используй стандартную разметку Markdown (жирный, курсив, заголовки #, списки, таблицы, цитаты, спойлеры ||spoiler||, ссылки [text](url), код).
                    ';
                $summary = $this->bot->getModule('ai')->query(implode("\n", $formattedMessages), $fixed);
                $this->bot->sendMessage($summary, ['reply' => true, 'parse_mode' => 'markdown']);
            } else {
                $this->bot->sendMessage('Сообщений от этого пользователя не найдено', ['reply' => true]);
            }
        } else {
            $this->bot->sendMessage('Пользователь не найден', ['reply' => true]);
        }
    }
}
