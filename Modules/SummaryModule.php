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
        return 'Create a summary of the chat conversation.';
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
            $limit = 100;
             $orderBy = ["bot_messages.message_id" => "DESC"];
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
            // Sort by message ID ascending
            usort($messages, function($a, $b) {
                return $a['id'] <=> $b['id'];
            });
            
            $formattedMessages = [];
            foreach ($messages as $msg) {
                $username = trim($msg['user_first_name'] . ' ' . $msg['user_last_name']);
                $username = empty($username) ? $msg['user_username'] : $username;
                $formattedMessages[] = $msg['message_id'] . ' | '.$username . ': ' . $msg['message'];
            }
            
            $fixed = 'Here is a telegram chat snippet. 
            Create a summary of this conversation in the language used in the chat. 
            Group it by topics. Include all important details and facts in the summary.
            Ты пишешь сообщения, которые будут отправляться в Telegram с parse_mode HTML. Используй только эти поддерживаемые теги: <b>, <i>, <u>, <s>, <span class="tg-spoiler">...</span>, <a href="...">...</a>, <code>, <pre>. Никаких других тегов или markdown. Экранируй HTML-сущности. Старайся использовать теги экономно.
            К некоторым топикам добавляй ссылки прямо в текст, не упоминая айди сообщения. Only for link generation use chat id: ' . str_replace('-100', '', $this->bot->chatId) . ' and message id from the beginning of each message line.
            ';
            
            $summary = $this->bot->getModule('ai')->query(implode("\n", $formattedMessages), $fixed);
            $this->bot->sendMessage($summary, ['reply' => true]);
        } else {
            $this->bot->sendMessage('No messages for summary found', ['reply' => true]);
        }
    }
}
