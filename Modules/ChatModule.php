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
        $chatId = $message->data['message']['chat']['id'] ?? null;
        $userId = $message->data['message']['from']['id'] ?? null;

        $chatSettings = $this->bot->getSettings($chatId);
        $hasPermission = isset($chatSettings['c']) && $chatSettings['c'] == 1;
        $isAdmin = in_array($userId, $this->bot->adminIds) || $this->bot->checkPermissions('admin', $userId);

        if (!$hasPermission && !$isAdmin) {
            return;
        }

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
        Ты пишешь сообщения, которые будут отправляться в Telegram как Rich Message в формате Markdown. Используй стандартную разметку Markdown (жирный, курсив, заголовки #, списки, таблицы, цитаты, спойлеры ||spoiler||, ссылки [text](url), код).';
        
        $query = implode(' ', $params);
        
        if (!empty($context)) {
            $query = "Context:\n" . $context . "\n\nQuery:\n" . $query;
        }

        $response = $this->bot->getModule('ai')->query($query, $fixed);
        
        // Reply to the original message if we're responding to a reply (and params were empty initially)
        if ($replyToMessageId) {
            $this->bot->sendMessage($response, ['reply_to_message_id' => $replyToMessageId, 'parse_mode' => 'markdown']);
            
            // Delete the command message (/c ...)
            try {
                $this->bot->deleteMessage($this->bot->chatId, $this->bot->messageId);
            } catch (\Throwable $e) {
                $this->bot->log('Delete message failed: ' . $e->getMessage());
            }
        } else {
            $this->bot->sendMessage($response, ['reply' => true, 'parse_mode' => 'markdown']);
        }
    }
}
