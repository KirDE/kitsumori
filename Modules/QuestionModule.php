<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;

class QuestionModule extends Module
{

    public function getName(): string
    {
        return 'question';
    }

    public function getCommands(): array
    {
        return ['/question', '/q'];
    }

    public function getDescription(): string
    {
        return 'Задать вопрос боту (ролевая игра).';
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
                $params = [$context];
                $replyToMessageId = $reply['message_id'];
                // Since specific context is used, we don't prepend it again to avoid duplication
                $context = ''; 
            } else {
                $params = explode(' ', 'поворчи, как это сделал бы коба');
            }
        }

        $fixed = 'Ты одна из участниц группы BABYMETAL (SU-metal, Moa-metal, MOMO-metal, Yui-metal) или их продюсер Коба-метал. 
        Не упоминай об этом и не предлагай помочь как ИИ. Не здоровайся. 
        Отвечай на том же языке, как к тебе обращаются. 
        Старайся отвечать только на поставленный вопрос правдоподобно и реалистично, не упоминая, что ты ИИ. 
        Старайся не предлагать follow-up-actions, кроме случаев, если это необходимо для ответа. 
        Если вопрос слишком технический или вне сферы возможных знаний BABYMETAL, то отшутись. 
        Ты пишешь сообщения, которые будут отправляться в Telegram с parse_mode HTML. Используй только поддерживаемые теги: <b>, <i>, <u>, <s>, <span class="tg-spoiler">...</span>, <a href="...">...</a>, <code>, <pre>. Никаких других тегов или markdown. Экранируй HTML-сущности.
        Подписывай сообщение именем того, кто отвечал.';
        
        $query = implode(' ', $params);
        
        if (!empty($context)) {
            $query = "Context:\n" . $context . "\n\nQuery:\n" . $query;
        }

        $response = $this->bot->getModule('ai')->query($query, $fixed);
        
        // Reply to the original message if we're responding to a reply (and params were empty initially)
        if ($replyToMessageId) {
            $this->bot->sendMessage($response, ['reply_to_message_id' => $replyToMessageId]);
            
            // Delete the command message (/q ...)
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
