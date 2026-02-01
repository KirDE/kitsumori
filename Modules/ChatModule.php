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
        if (empty($params)) {
             // Fallback to question module logic if implemented, or just ignore?
             // Original code called function_question($param) if empty.
             // We can just ask for a prompt.
             $this->bot->sendMessage('Please provide a prompt.');
             return;
        }

        $fixed = 'You are ChatGPT, a helpful assistant.
        Ты пишешь сообщения, которые будут отправляться в Telegram с parse_mode HTML. Используй только поддерживаемые теги: <b>, <i>, <u>, <s>, <span class="tg-spoiler">...</span>, <a href="...">...</a>, <code>, <pre>. Никаких других тегов или markdown. Экранируй HTML-сущности.';
        
        $response = $this->bot->getModule('ai')->query(implode(' ', $params), $fixed);
        $this->bot->sendMessage($response, ['reply' => true]);
    }
}
