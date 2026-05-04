<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;

class SummaryModule extends Module
{

    public function getName(): string
    {
        return 'summary';
    }

    public function getCommands(): array
    {
        return ['/summary', '/s'];
    }

    public function getDescription(): string
    {
        return 'Создать краткий пересказ чата.';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $replyToMessageId = $message->data['message']['reply_to_message']['message_id'] ?? null;

        $condition = [
            "AND" => [
                "bot_messages.bot_name" => $this->bot->botName,
                "bot_messages.chat_id" => $this->bot->chatId,
                "bot_messages.type" => "text"
            ]
        ];

        if ($replyToMessageId) {
            $condition["AND"]["bot_messages.message_id[>=]"] = $replyToMessageId;
            $limit = 10000;
             $orderBy = ["bot_messages.message_id" => "ASC"];
        } else {
            // Find user's last message in this chat as a "read marker"
            $userId = $message->data['message']['from']['id'];
            $lastUserMsgId = $this->bot->db->get("bot_messages", "message_id", [
                "AND" => [
                    "bot_name" => $this->bot->botName,
                    "chat_id" => $this->bot->chatId,
                    "user_id" => $userId,
                    "message_id[<]" => $message->data['message']['message_id'], // Exclude the /s command itself
                ],
                "ORDER" => ["message_id" => "DESC"]
            ]);

            if ($lastUserMsgId) {
                $condition["AND"]["bot_messages.message_id[>]"] = $lastUserMsgId;
                $limit = 1000;
                $orderBy = ["bot_messages.message_id" => "ASC"];
            } else {
                $limit = 200;
                $orderBy = ["bot_messages.message_id" => "DESC"];
            }
        }

         // Medoo select
        $messages = $this->bot->db->select("bot_messages", [
            "[>]bot_users" => [
                "user_id" => "user_id",
                "bot_name" => "bot_name"
            ]
        ], "*", array_merge($condition, [
            "ORDER" => $orderBy,
            "LIMIT" => $limit
        ]));

        if ($messages) {
            // Sort by message_id ascending (old → new)
            usort($messages, function($a, $b) {
                return $a['message_id'] <=> $b['message_id'];
            });
            
            $formattedMessages = [];
            foreach ($messages as $msg) {
                $username = trim($msg['user_first_name'] . ' ' . $msg['user_last_name']);
                $username = empty($username) ? $msg['user_username'] : $username;
                $line = $msg['message_id'] . ' | ' . $username . ': ' . $msg['message'];
                // Show reply context
                if (!empty($msg['reply_to_message_id'])) {
                    $line = $msg['message_id'] . ' | ' . $username . ' (→' . $msg['reply_to_message_id'] . '): ' . $msg['message'];
                }
                $formattedMessages[] = $line;
            }
            
            $chatIdForLinks = str_replace('-100', '', $this->bot->chatId);
            $fixed = 'Here is a telegram group chat snippet. Each line format: "message_id | username: text" or "message_id | username (→reply_to_id): text" where →reply_to_id shows which message it replies to.
            Create a summary of this conversation in the language used in the chat. 
            Group it by topics. Include all important details and facts in the summary.
            Ты пишешь сообщения, которые будут отправляться в Telegram с parse_mode HTML. Используй только эти поддерживаемые теги: <b>, <i>, <u>, <s>, <span class="tg-spoiler">...</span>, <a href="...">...</a>, <code>, <pre>. Никаких других тегов или markdown. Экранируй HTML-сущности. Старайся использовать теги экономно.
            К некоторым ключевым топикам добавляй ссылки на сообщения прямо в текст. Формат ссылки строго: https://t.me/c/' . $chatIdForLinks . '/MESSAGE_ID — где MESSAGE_ID берётся из начала строки сообщения. Не упоминай айди отдельно.
            ';
            
            $summary = $this->bot->getModule('ai')->query(implode("\n", $formattedMessages), $fixed);
            $responses = $this->bot->sendMessage($summary, ['reply' => true, 'return_all' => true]);
            
            // Schedule summary messages for deletion after 10 minutes
            $chatId = $this->bot->chatId;
            $sentIds = [];
            if (is_array($responses)) {
                foreach ($responses as $resp) {
                    if (!empty($resp['result']['message_id'])) {
                        $sentIds[] = $resp['result']['message_id'];
                    }
                }
            }
            if (!empty($sentIds)) {
                $this->bot->scheduleMessageDeletion($chatId, $sentIds, 600);
            }
        } else {
            $this->bot->sendMessage('No messages for summary found', ['reply' => true]);
        }
    }
}
