<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;

class ChatModule extends Module
{

    public function getName(): string
    {
        return 'chat';
    }

    public function getCommands(): array
    {
        return ['/chat', '/c'];
    }

    public function getDescription(): string
    {
        return 'Общение с ChatGPT.';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        // Check for reply-to message if params are empty
        $reply = $message->data['message']['reply_to_message'] ?? null;
        $replyToMessageId = null;
        
        if (empty($params)) {
            if ($reply) {
                // Use the replied message text as the chat prompt
                $source = '';
                if (!empty($reply['text'])) {
                    $source = $reply['text'];
                } elseif (!empty($reply['caption'])) {
                    $source = $reply['caption'];
                }
                
                if (!empty($source)) {
                    $params = [$source];
                    $replyToMessageId = $reply['message_id'];
                } else {
                    $this->bot->sendMessage('Please provide a prompt.');
                    return;
                }
            } else {
                $this->bot->sendMessage('Please provide a prompt.');
                return;
            }
        }

        $fixed = 'You are ChatGPT, a helpful assistant.
        Ты пишешь сообщения, которые будут отправляться в Telegram с parse_mode HTML. Используй только поддерживаемые теги: <b>, <i>, <u>, <s>, <span class="tg-spoiler">...</span>, <a href="...">...</a>, <code>, <pre>. Никаких других тегов или markdown. Экранируй HTML-сущности.';
        
        $response = $this->bot->getModule('ai')->query(implode(' ', $params), $fixed);
        
        // Reply to the original message if we're responding to a reply
        if ($replyToMessageId) {
            $this->bot->sendMessage($response, ['reply_to_message_id' => $replyToMessageId]);
            
            // Delete the command message (/c ...)
            try {
                $this->bot->deleteMessage($this->bot->chatId, $this->bot->messageId);
            } catch (\Throwable $e) {
                $this->bot->log('Delete message failed: ' . $e->getMessage());
            }
        } else {
            $this->bot->sendMessage($response, ['reply' => true]);
        }
    }
}
