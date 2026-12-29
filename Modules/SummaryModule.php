<?php

namespace kirde\KobametalBot\Modules;
require_once dirname(__DIR__).'/Helpers/AiResult.php';
require_once dirname(__DIR__).'/Helpers/ChatClock.php';
use kirde\KobametalBot\Helpers\AiResult;
use kirde\KobametalBot\Helpers\ChatClock;

use kirde\KobametalBot\Helpers\StringsHelper;
use kirde\KobametalBot\Helpers\MessageArchive;
use kirde\KobametalBot\IncomingMessage;

class SummaryModule extends Module
{
    private const MAX_MESSAGES = 1000;
    private const MAX_CHARACTERS = 200000;
    private const COOLDOWN_SECONDS = 60;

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
            $limit = self::MAX_MESSAGES;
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
                $limit = self::MAX_MESSAGES;
            } else {
                $limit = 200;
            }
        }

        // The newest messages matter most, so an oversized range loses its oldest part.
        $messages = $this->bot->db->select("bot_messages", [
            "[>]bot_users" => [
                "user_id" => "user_id",
                "bot_name" => "bot_name"
            ]
        ], [
            'bot_messages.message_id', 'bot_messages.reply_to_message_id', 'bot_messages.type', 'bot_messages.date',
            'bot_users.user_first_name', 'bot_users.user_last_name', 'bot_users.user_username',
            'message'=>MessageArchive::bodyColumn($this->bot->botName),
        ], array_merge($condition, [
            "ORDER" => ["bot_messages.message_id" => "DESC"],
            "LIMIT" => $limit + 1
        ]));

        if ($messages) {
            if (!$this->bot->claimCooldown('summary', (int)$message->data['message']['from']['id'], self::COOLDOWN_SECONDS)) {
                $this->bot->sendMessage($this->bot->t('common.summary_cooldown'), ['reply' => true]);
                return;
            }
            // Without a starting point, 200 messages are the intended range, not a cut.
            $truncated = count($messages) > $limit && ($replyToMessageId || !empty($lastUserMsgId));
            $messages = array_slice($messages, 0, $limit);
            $characters = 0;
            $formattedMessages = [];
            $clock = ChatClock::forMessage($this->bot, $message->data['message']);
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
                $date = $clock->archiveTime((string)($msg['date'] ?? ''));
                $parent = !empty($msg['reply_to_message_id']) ? ' (→' . $msg['reply_to_message_id'] . ')' : '';
                $line = $msg['message_id'] . ' | ' . $date . ' | ' . $username . $parent . ': ' . $messageText;
                $characters += mb_strlen($line);
                if ($characters > self::MAX_CHARACTERS) {
                    $truncated = true;
                    break;
                }
                $formattedMessages[] = $line;
            }
            $formattedMessages = array_reverse($formattedMessages);
            
            $chatIdForLinks = str_replace('-100', '', $this->bot->chatId);
            $fixed = $clock->context($message->data['message']['reply_to_message']['date'] ?? null)
                . 'Here is a telegram group chat snippet. Each line format: "message_id | date | username: text" or "message_id | date | username (→reply_to_id): text" where →reply_to_id shows which message it replies to.
            Create a brief, highly concise, and easy-to-read summary of this conversation in the language used in the chat.
            Group it by 3 to 5 main topics at most. Under each topic, provide only 1 to 3 short bullet points summarizing the key events or decisions.
            Ты пишешь сообщения, которые будут отправляться в Telegram как Rich Message в формате Markdown. Используй стандартную разметку Markdown (жирный, курсив, заголовки #, списки, ссылки [text](url)).
            К некоторым ключевым топикам добавляй ссылки на сообщения прямо в текст. Ссылка должна быть оформлена в виде Markdown-ссылки, строго: [текст](https://t.me/c/' . $chatIdForLinks . '/MESSAGE_ID) — где MESSAGE_ID берётся из начала строки сообщения. Не упоминай айди отдельно.

            MANDATORY CONSTRAINTS:
            - Do NOT write any conversational prefaces, intros, or descriptions at the very beginning.
            - Do NOT include any closing remarks, questions, prompts, or suggestions at the end (such as "Если хочешь, я могу..." or "Хотите узнать больше?").
            - The output must contain ONLY the formatted summary.
            ';
            
            $summary = AiResult::attempt(fn() => $this->bot->getModule('ai')->query(implode("\n", $formattedMessages), $fixed));
            if ($summary === null) {
                $this->bot->sendMessage($this->bot->t('common.model_failed'), ['reply' => true]);
                return;
            }
            if ($truncated && trim((string)$summary) !== '') {
                $summary .= "\n\n_" . $this->bot->t('common.summary_truncated', ['count' => count($formattedMessages)]) . '_';
            }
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
