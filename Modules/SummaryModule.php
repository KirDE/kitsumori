<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\Helpers\StringsHelper;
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
        return $this->bot->t('help.summary');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if (!$this->bot->aiAccessAllowed()) {
            $this->bot->sendMessage($this->bot->t('activation.activation_required'),['reply'=>true]); return;
        }
        $policy=$this->bot->chatAiPolicy();
        if($policy['active']&&!$policy['enabled']) {
            $this->bot->sendMessage($this->bot->t('common.ai_chat_disabled'),['reply'=>true]); return;
        }

        $replyToMessageId = $message->data['message']['reply_to_message']['message_id'] ?? null;

        $condition = [
            "AND" => [
                "bot_messages.bot_name" => $this->bot->botName,
                "bot_messages.chat_id" => $this->bot->chatId,
                "bot_messages.type" => ["text", "rich_message"]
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
                $messageText = StringsHelper::getPlainMessageText(
                    (string)($msg['message'] ?? ''),
                    $msg['type'] ?? null
                );
                if (trim($messageText) === '') {
                    continue;
                }
                $line = $msg['message_id'] . ' | ' . $username . ': ' . $messageText;
                // Show reply context
                if (!empty($msg['reply_to_message_id'])) {
                    $line = $msg['message_id'] . ' | ' . $username . ' (→' . $msg['reply_to_message_id'] . '): ' . $messageText;
                }
                $formattedMessages[] = $line;
            }
            
            $chatIdForLinks = str_replace('-100', '', $this->bot->chatId);
            $fixed = 'Here is a telegram group chat snippet. Each line format: "message_id | username: text" or "message_id | username (→reply_to_id): text" where →reply_to_id shows which message it replies to.
            Create a brief, highly concise, and easy-to-read summary of this conversation in the language used in the chat.
            Group it by 3 to 5 main topics at most. Under each topic, provide only 1 to 3 short bullet points summarizing the key events or decisions.
            Ты пишешь сообщения, которые будут отправляться в Telegram как Rich Message в формате Markdown. Используй стандартную разметку Markdown (жирный, курсив, заголовки #, списки, ссылки [text](url)).
            К некоторым ключевым топикам добавляй ссылки на сообщения прямо в текст. Ссылка должна быть оформлена в виде Markdown-ссылки, строго: [текст](https://t.me/c/' . $chatIdForLinks . '/MESSAGE_ID) — где MESSAGE_ID берётся из начала строки сообщения. Не упоминай айди отдельно.

            MANDATORY CONSTRAINTS:
            - Do NOT write any conversational prefaces, intros, or descriptions at the very beginning.
            - Do NOT include any closing remarks, questions, prompts, or suggestions at the end (such as "Если хочешь, я могу..." or "Хотите узнать больше?").
            - The output must contain ONLY the formatted summary.
            ';
            
            $summary = $this->bot->getModule('ai')->query(implode("\n", $formattedMessages), $fixed);
            $responses = $this->bot->sendMessage($summary, ['reply' => true, 'return_all' => true, 'parse_mode' => 'markdown']);
            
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
            $this->bot->sendMessage($this->bot->t('common.summary_empty'), ['reply' => true]);
        }
    }
}
