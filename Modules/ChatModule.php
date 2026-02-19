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
        // Check for reply-to message
        $reply = $message->data['message']['reply_to_message'] ?? null;
        $replyToMessageId = null;
        $context = '';
        
        if ($reply) {
            if (!empty($reply['text'])) {
                $context = $reply['text'];
            } elseif (!empty($reply['caption'])) {
                $context = $reply['caption'];
            }
        }

        if (empty($params)) {
            if (!empty($context)) {
                // Use the replied message text as the chat prompt
                $params = [$context];
                $replyToMessageId = $reply['message_id'];
                $context = ''; // Clear context so it's not added again below
            } else {
                $this->bot->sendMessage('Please provide a prompt.');
                return;
            }
        }

        $fixed = 'You are ChatGPT, a helpful assistant.
        Ты пишешь сообщения, которые будут отправляться в Telegram с parse_mode HTML. Используй только поддерживаемые теги: <b>, <i>, <u>, <s>, <span class="tg-spoiler">...</span>, <a href="...">...</a>, <code>, <pre>. Никаких других тегов или markdown. Экранируй HTML-сущности.';
        
        $query = implode(' ', $params);
        
        if (!empty($context)) {
            $query = "Context:\n" . $context . "\n\nQuery:\n" . $query;
        }

        $response = $this->bot->getModule('ai')->query($query, $fixed);
        
        // Reply to the original message if we're responding to a reply (and params were empty initially)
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
